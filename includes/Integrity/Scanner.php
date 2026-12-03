<?php
/**
 * Opt-in, bounded, resumable SHA-256 file integrity scanner (03 §5.6; ADR-0024).
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Integrity;

use PhoneixRise\PhoneixGuard\API\Endpoints;
use PhoneixRise\PhoneixGuard\API\Schema;
use PhoneixRise\PhoneixGuard\Connector\Connection;
use PhoneixRise\PhoneixGuard\Connector\Dispatcher;
use PhoneixRise\PhoneixGuard\Connector\Heartbeat;
use PhoneixRise\PhoneixGuard\Core\Lock;
use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Events\EventRecorder;
use PhoneixRise\PhoneixGuard\Scheduler\Backoff;
use PhoneixRise\PhoneixGuard\Support\Logger;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Server model: SiteWatcher owns the baseline. The first complete scan becomes
 * the baseline; later scans are compared with it server-side; re-baselining is
 * a dashboard action. A file missing from a scan is "unknown", never "deleted",
 * so every scan reports every monitored file ("present") and the connector
 * reports files that disappeared since its previous scan as "deleted".
 *
 * Transmits path, SHA-256, size, mtime and classification only. Never transmits
 * contents, never executes, modifies or deletes files. Signal, not proof.
 */
final class Scanner {

	const MAX_FILES_PER_STEP    = 2000;
	const MAX_ENTRIES_BATCH     = 500;
	const STEP_BUDGET_SECONDS   = 5;
	const MAX_DEPTH             = 25;
	const MAX_FILES_PER_SCAN    = 200000;
	const EXEC_PATTERN          = '/\.(php[0-9]?|phtml|phar|pht|phps)$/i';
	const ALWAYS_SKIP_NAMES     = array( '.git', '.svn', '.hg', 'node_modules' );
	const VOLATILE_FILE_PATTERN = '/(\.log|^error_log|\.tmp|\.swp)$/i';
	const SENSITIVE_NAMES       = array( 'wp-config.php', '.htaccess', '.user.ini', 'php.ini', 'web.config' );

	/**
	 * Line-fingerprint baseline used during a step (ADR-0008).
	 *
	 * @var LineIndex|null
	 */
	private static $lines = null;

	/**
	 * Whether the current scan builds the line baseline.
	 *
	 * @var bool
	 */
	private static $seeding = false;

	/**
	 * Test override for scan roots.
	 *
	 * @var array<string,array<string,mixed>>|null
	 */
	public static $roots_override = null;

	/**
	 * Default state.
	 *
	 * @return array<string,mixed>
	 */
	public static function default_state(): array {
		return array(
			'status'          => 'idle', // idle|running|completed|failed|cancelled.
			'scan_id'         => '',
			'phase'           => '',
			'started_at'      => 0,
			'finished_at'     => 0,
			'sequence'        => 0,      // Last batch sequence accepted (server sequences start at 1).
			'stack'           => array(),
			'cur'             => null,
			'del_bucket'      => 0,
			'outbox'          => array(),
			'batch_event_id'  => '',
			'counts'          => self::empty_counts(),
			'truncated'       => false,
			'last_error'      => '',
			'prev_set'        => '',     // Local index of the previous complete scan ('b'|'c'|'').
			'cur_set'         => '',
			'scans_completed' => 0,
			'last_scan'       => null,
		);
	}

	/**
	 * Zeroed counters.
	 *
	 * @return array<string,int>
	 */
	public static function empty_counts(): array {
		return array(
			'files_seen'        => 0,
			'hashed'            => 0,
			'skipped'           => 0,
			'size_limit'        => 0,
			'excluded_path'     => 0,
			'permission_denied' => 0,
			'symlink'           => 0,
			'timeout'           => 0,
			'added'             => 0,
			'changed'           => 0,
			'deleted'           => 0,
			'upload_executable' => 0,
		);
	}

	/**
	 * Current state.
	 *
	 * @return array<string,mixed>
	 */
	public static function state(): array {
		wp_cache_delete( Options::INTEGRITY, 'options' );
		return array_merge( self::default_state(), Options::get_array( Options::INTEGRITY ) );
	}

	/**
	 * Persist state.
	 *
	 * @param array<string,mixed> $state State.
	 */
	private static function save( array $state ): void {
		Options::put( Options::INTEGRITY, $state );
	}

	/**
	 * Whether at least one scan completed (the first one is SiteWatcher's baseline).
	 */
	public static function has_completed_scan(): bool {
		return (int) self::state()['scans_completed'] > 0;
	}

	/**
	 * Start a scan.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public static function start(): array {
		if ( ! Options::setting( 'integrity_enabled' ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'File integrity monitoring is not enabled.', 'phoneixguard' ),
			);
		}
		if ( ! Connection::is_connected() ) {
			return array(
				'ok'      => false,
				'message' => __( 'Connect to SiteWatcher before running integrity scans.', 'phoneixguard' ),
			);
		}
		$state = self::state();
		if ( 'running' === $state['status'] ) {
			return array(
				'ok'      => false,
				'message' => __( 'A scan is already running.', 'phoneixguard' ),
			);
		}

		$stack = array();
		foreach ( array_reverse( array_keys( self::roots() ) ) as $key ) {
			$stack[] = array( $key, '' );
		}
		$cur_set = 'b' === $state['prev_set'] ? 'c' : 'b';
		( new HashIndex( $cur_set ) )->clear();
		LineIndex::begin_scan();

		$state = array_merge(
			$state,
			array(
				'status'         => 'running',
				'scan_id'        => Util::uuid4(),
				'phase'          => 'walk',
				'started_at'     => time(),
				'finished_at'    => 0,
				'sequence'       => 0,
				'stack'          => $stack,
				'cur'            => null,
				'del_bucket'     => 0,
				'outbox'         => array(),
				'batch_event_id' => '',
				'counts'         => self::empty_counts(),
				'truncated'      => false,
				'last_error'     => '',
				'cur_set'        => $cur_set,
			)
		);
		self::save( $state );
		Logger::info( 'integrity_started', 'Integrity scan started' );
		EventRecorder::record( 'integrity.scan_started', array( 'scan_id' => $state['scan_id'] ), $state['scan_id'] );
		return array(
			'ok'      => true,
			'message' => __( 'Scan started. It runs in small background batches to protect site performance.', 'phoneixguard' ),
		);
	}

	/**
	 * Run one bounded step.
	 *
	 * @param float $budget Seconds.
	 * @return array<string,mixed> State after step.
	 */
	public static function step( float $budget = self::STEP_BUDGET_SECONDS ): array {
		$state = self::state();
		if ( 'running' !== $state['status'] || ! Lock::acquire( 'integrity', 120 ) ) {
			return $state;
		}
		$start         = microtime( true );
		$previous      = '' === $state['prev_set'] ? null : new HashIndex( $state['prev_set'] );
		$current       = new HashIndex( $state['cur_set'] );
		self::$lines   = new LineIndex();
		self::$seeding = LineIndex::meta()['seeding'];
		try {
			if ( ! Connection::is_connected() ) {
				return $state;
			}
			if ( count( $state['outbox'] ) >= self::MAX_ENTRIES_BATCH && ! self::send_outbox( $state, false ) ) {
				self::save( $state );
				return $state;
			}

			$roots     = self::roots();
			$processed = 0;
			$guard     = 0;
			while ( ( microtime( true ) - $start ) < $budget && $processed < self::MAX_FILES_PER_STEP && $guard++ < 10000 ) {
				if ( 'walk' === $state['phase'] ) {
					if ( (int) $state['counts']['files_seen'] >= self::MAX_FILES_PER_SCAN ) {
						$state['truncated'] = true;
						$state['stack']     = array();
						$state['cur']       = null;
					}
					if ( null === $state['cur'] ) {
						if ( ! $state['stack'] ) {
							$state['phase'] = null === $previous ? 'final' : 'deletions';
							continue;
						}
						$next         = array_pop( $state['stack'] );
						$state['cur'] = array( $next[0], $next[1], 0 );
					}
					$processed += self::walk_dir( $state, $roots, $previous, $current, $start, $budget, self::MAX_FILES_PER_STEP - $processed );
				} elseif ( 'deletions' === $state['phase'] ) {
					self::detect_deletions( $state, $previous, $current );
				} elseif ( 'final' === $state['phase'] ) {
					$current->flush();
					self::finish( $state );
					break;
				}

				if ( count( $state['outbox'] ) >= self::MAX_ENTRIES_BATCH && ! self::send_outbox( $state, false ) ) {
					break;
				}
			}
			$current->flush();
			if ( $previous ) {
				$previous->flush();
			}
			self::$lines->flush();
			self::save( $state );
		} catch ( \Throwable $e ) {
			$state['status']     = 'failed';
			$state['last_error'] = 'scanner_exception';
			self::save( $state );
			Logger::error( 'integrity_failed', 'Integrity scan failed: ' . get_class( $e ) );
		} finally {
			Lock::release( 'integrity' );
		}
		return $state;
	}

	/**
	 * Process entries of the current directory. Returns files processed.
	 *
	 * @param array<string,mixed>               $state    State (by ref).
	 * @param array<string,array<string,mixed>> $roots    Roots.
	 * @param HashIndex|null                    $previous Previous scan index.
	 * @param HashIndex                         $current  Current scan index.
	 * @param float                             $start    Step start.
	 * @param float                             $budget   Budget.
	 * @param int                               $limit    File limit.
	 */
	private static function walk_dir( array &$state, array $roots, ?HashIndex $previous, HashIndex $current, float $start, float $budget, int $limit ): int {
		list( $root_key, $rel_dir, $offset ) = $state['cur'];
		if ( ! isset( $roots[ $root_key ] ) || ! PathGuard::is_safe_relative( $rel_dir ) ) {
			$state['cur'] = null;
			return 0;
		}
		$root     = $roots[ $root_key ];
		$abs_dir  = '' === $rel_dir ? $root['path'] : $root['path'] . '/' . $rel_dir;
		$real_dir = PathGuard::real( $abs_dir );
		if ( null === $real_dir || ! PathGuard::within( $root['real'], $real_dir ) ) {
			$state['cur'] = null;
			return 0;
		}

		$entries = @scandir( $real_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable dirs are counted, not fatal.
		if ( false === $entries ) {
			self::skip( $state, 'permission_denied' );
			$state['cur'] = null;
			return 0;
		}
		$entries   = array_values( array_diff( $entries, array( '.', '..' ) ) );
		$total     = count( $entries );
		$processed = 0;
		$depth     = '' === $rel_dir ? 0 : substr_count( $rel_dir, '/' ) + 1;
		$max_bytes = max( 1, (int) Options::setting( 'integrity_max_file_kb' ) ) * 1024;

		for ( $i = (int) $offset; $i < $total; $i++ ) {
			if ( $processed >= $limit || ( microtime( true ) - $start ) >= $budget || count( $state['outbox'] ) >= self::MAX_ENTRIES_BATCH ) {
				$state['cur'] = array( $root_key, $rel_dir, $i );
				return $processed;
			}
			$name = (string) $entries[ $i ];
			if ( ! empty( $root['only_names'] ) && ! in_array( $name, $root['only_names'], true ) ) {
				continue;
			}
			if ( in_array( $name, self::ALWAYS_SKIP_NAMES, true ) ) {
				continue;
			}
			$rel     = '' === $rel_dir ? $name : $rel_dir . '/' . $name;
			$abs     = $real_dir . '/' . $name;
			$path    = '' === $root['prefix'] ? $rel : $root['prefix'] . '/' . $rel;
			$is_link = is_link( $abs );
			if ( $is_link ) {
				$target = PathGuard::real( $abs );
				if ( null === $target || ! PathGuard::within( $root['real'], $target ) ) {
					if ( is_file( $abs ) ) {
						self::skip( $state, 'symlink' );
					}
					continue;
				}
			}
			if ( is_dir( $abs ) ) {
				if ( $root['recursive'] && $depth < self::MAX_DEPTH && ! self::is_excluded( $path ) ) {
					$state['stack'][] = array( $root_key, $rel );
				}
				continue;
			}
			if ( ! is_file( $abs ) ) {
				continue;
			}
			$is_exec = (bool) preg_match( self::EXEC_PATTERN, $name );
			if ( ! empty( $root['exec_only'] ) && ! $is_exec ) {
				continue; // Media in uploads is never looked at.
			}
			++$processed;
			if ( preg_match( self::VOLATILE_FILE_PATTERN, $name ) || self::is_excluded( $path ) || ! self::valid_token( $path ) ) {
				self::skip( $state, 'excluded_path' );
				continue;
			}
			self::process_file( $state, $root, $abs, $path, $name, $max_bytes, $previous, $current );
		}
		$state['cur'] = null;
		return $processed;
	}

	/**
	 * Hash one file and queue a "present" entry.
	 *
	 * @param array<string,mixed> $state     State.
	 * @param array<string,mixed> $root      Root.
	 * @param string              $abs       Absolute path.
	 * @param string              $path      path_token.
	 * @param string              $name      File name.
	 * @param int                 $max_bytes Max size to hash.
	 * @param HashIndex|null      $previous  Previous scan.
	 * @param HashIndex           $current   Current scan.
	 */
	private static function process_file( array &$state, array $root, string $abs, string $path, string $name, int $max_bytes, ?HashIndex $previous, HashIndex $current ): void {
		$size  = @filesize( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$mtime = @filemtime( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $size || false === $mtime ) {
			self::skip( $state, 'permission_denied' );
			return;
		}
		if ( $size > $max_bytes ) {
			self::skip( $state, 'size_limit' ); // sha256 is mandatory for "present" entries.
			return;
		}
		$sha = @hash_file( 'sha256', $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $sha ) {
			self::skip( $state, 'permission_denied' );
			return;
		}
		++$state['counts']['files_seen'];
		++$state['counts']['hashed'];

		$classification = self::classify( $root, $name );
		if ( 'upload_executable' === $classification ) {
			++$state['counts']['upload_executable'];
		}
		$current->put( $path, $sha, (int) $size, (int) $mtime, $classification );
		$lines = null;
		if ( self::$lines && 'sensitive_config_metadata' !== $classification ) {
			// Which lines changed against the line baseline: line numbers only (ADR-0008).
			// Sensitive configuration (wp-config.php, .htaccess...) stays metadata-only.
			$lines = self::$lines->track( $path, $abs, $name, (int) $size, $sha, self::$seeding );
		}
		if ( $previous ) {
			$old = $previous->get( $path );
			if ( null === $old ) {
				++$state['counts']['added'];
			} elseif ( null === $old['sha256'] || ! hash_equals( $old['sha256'], $sha ) ) {
				++$state['counts']['changed'];
			}
		}
		$state['outbox'][] = array(
			'path_token'     => $path,
			'sha256'         => $sha,
			'size_bytes'     => (int) $size,
			'mtime'          => Util::iso( (int) $mtime ),
			'classification' => $classification,
			'state'          => 'present',
		);
		if ( null !== $lines ) {
			$last                              = count( $state['outbox'] ) - 1;
			$state['outbox'][ $last ]['lines'] = $lines;
		}
	}

	/**
	 * Count a skipped file.
	 *
	 * @param array<string,mixed> $state  State.
	 * @param string              $reason Server skip reason.
	 */
	private static function skip( array &$state, string $reason ): void {
		++$state['counts']['files_seen'];
		++$state['counts']['skipped'];
		++$state['counts'][ $reason ];
	}

	/**
	 * Server classification for a file.
	 *
	 * @param array<string,mixed> $root Root.
	 * @param string              $name File name.
	 */
	private static function classify( array $root, string $name ): string {
		$type = (string) $root['classification'];
		if ( 'uploads' === $type ) {
			return 'upload_executable';
		}
		if ( empty( $root['recursive'] ) && in_array( strtolower( $name ), self::SENSITIVE_NAMES, true ) ) {
			return 'sensitive_config_metadata';
		}
		switch ( $type ) {
			case 'core':
				return 'core_file';
			case 'plugin':
				return 'plugin_file';
			case 'theme':
				return 'theme_file';
			default:
				return 'other';
		}
	}

	/**
	 * Server path_token rules: relative, no "..", no drive prefix, no backslash,
	 * no "//", no leading "~", no control chars, max 512.
	 *
	 * @param string $path Path.
	 */
	private static function valid_token( string $path ): bool {
		return '' !== $path
			&& strlen( $path ) <= Schema::MAX_PATH
			&& ! preg_match( '#(^|/)\.\.(/|$)|^[/\\\\]|^[A-Za-z]:|\\\\|//|^~|[\x00-\x1F]#', $path );
	}

	/**
	 * Report files present in the previous scan but not in this one (one bucket per call).
	 *
	 * @param array<string,mixed> $state    State.
	 * @param HashIndex           $previous Previous.
	 * @param HashIndex           $current  Current.
	 */
	private static function detect_deletions( array &$state, HashIndex $previous, HashIndex $current ): void {
		$n = (int) $state['del_bucket'];
		if ( $n >= HashIndex::BUCKETS ) {
			$state['phase'] = 'final';
			return;
		}
		$seen = $current->bucket( $n );
		foreach ( $previous->bucket( $n ) as $path => $value ) {
			if ( isset( $seen[ $path ] ) || self::is_excluded( (string) $path ) ) {
				continue; // Newly excluded paths are "unknown", not deleted.
			}
			$old = HashIndex::decode( $value );
			if ( ! in_array( $old['classification'], Schema::CLASSIFICATIONS, true ) ) {
				continue;
			}
			// Only claim deletion when we can confirm the file is gone.
			if ( self::still_exists( (string) $path ) ) {
				continue;
			}
			++$state['counts']['deleted'];
			$state['outbox'][] = array(
				'path_token'     => (string) $path,
				'sha256'         => $old['sha256'],
				'size_bytes'     => $old['size'],
				'mtime'          => Util::iso( $old['mtime'] ),
				'classification' => $old['classification'],
				'state'          => 'deleted',
			);
		}
		$state['del_bucket'] = $n + 1;
	}

	/**
	 * Resolve a path_token back to disk to confirm a deletion.
	 *
	 * @param string $path Token.
	 */
	private static function still_exists( string $path ): bool {
		foreach ( self::roots() as $root ) {
			$prefix = (string) $root['prefix'];
			if ( '' === $prefix || 0 === strpos( $path, $prefix . '/' ) ) {
				$rel = '' === $prefix ? $path : substr( $path, strlen( $prefix ) + 1 );
				if ( file_exists( $root['path'] . '/' . $rel ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Send the remaining entries with the final batch.
	 *
	 * @param array<string,mixed> $state State.
	 */
	private static function finish( array &$state ): void {
		if ( ! self::send_outbox( $state, true ) ) {
			return;
		}
		$state['status']      = 'completed';
		$state['phase']       = '';
		$state['finished_at'] = time();
		LineIndex::end_scan();
		if ( '' !== $state['prev_set'] ) {
			( new HashIndex( $state['prev_set'] ) )->clear();
		}
		$state['prev_set'] = $state['cur_set'];
		$state['cur_set']  = '';
		++$state['scans_completed'];
		$state['last_scan'] = array(
			'scan_id'     => $state['scan_id'],
			'finished_at' => $state['finished_at'],
			'counts'      => $state['counts'],
			'truncated'   => $state['truncated'],
			'baseline'    => 1 === (int) $state['scans_completed'],
		);
		Logger::info( 'integrity_completed', 'Integrity scan completed', $state['counts'] );
		EventRecorder::record( 'integrity.scan_completed', array( 'scan_id' => $state['scan_id'] ), $state['scan_id'] );
		DatabaseWatch::run(); // The database check rides along with each completed scan.
	}

	/**
	 * Send outbox batches (<= 500 entries). With $is_final, the last batch is
	 * is_final with scan_summary (sent even when empty). Returns false on failure.
	 *
	 * @param array<string,mixed> $state State.
	 * @param bool                $is_final Close the scan.
	 */
	private static function send_outbox( array &$state, bool $is_final ): bool {
		if ( Backoff::active() ) {
			return false;
		}
		do {
			$slice   = array_slice( $state['outbox'], 0, self::MAX_ENTRIES_BATCH );
			$is_last = $is_final && count( $state['outbox'] ) <= self::MAX_ENTRIES_BATCH;
			if ( ! $slice && ! $is_last ) {
				return true;
			}
			if ( '' === $state['batch_event_id'] ) {
				$state['batch_event_id'] = Util::uuid4(); // Reused on retry for idempotency.
			}
			$summary = null;
			if ( $is_last ) {
				$c       = $state['counts'];
				$summary = array(
					'files_seen'    => (int) $c['files_seen'],
					'files_skipped' => (int) $c['skipped'],
					'skip_reasons'  => array_intersect_key( $c, array_flip( Schema::SKIP_REASONS ) ),
				);
			}
			$payload  = Schema::integrity_batch( $state['batch_event_id'], $state['scan_id'], (int) $state['sequence'] + 1, $slice, $summary );
			$response = Dispatcher::deliver( Endpoints::INTEGRITY, $payload, $state['batch_event_id'], 'integrity' );
			if ( ! $response->is_success() ) {
				if ( ! $response->is_retryable() && ! $response->is_auth_failure() ) {
					$state['status']     = 'failed';
					$state['last_error'] = $response->code;
				}
				return false;
			}
			$state['outbox']         = array_slice( $state['outbox'], count( $slice ) );
			$state['batch_event_id'] = '';
			++$state['sequence'];
		} while ( $state['outbox'] || ( $is_final && ! $is_last ) );
		return true;
	}

	/**
	 * Scan roots. Core is limited to wp-admin, wp-includes and the WordPress
	 * root's top-level files so unrelated applications in the document root
	 * are never walked. Uploads (executables only) are opt-in.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function roots(): array {
		if ( null !== self::$roots_override ) {
			$roots = self::$roots_override;
		} else {
			$abs   = PathGuard::normalize( ABSPATH );
			$roots = array(
				'core-root'    => array(
					'path'           => $abs,
					'recursive'      => false,
					'classification' => 'core',
				),
				'wp-admin'     => array(
					'path'           => $abs . '/wp-admin',
					'recursive'      => true,
					'classification' => 'core',
				),
				'wp-includes'  => array(
					'path'           => $abs . '/' . WPINC,
					'recursive'      => true,
					'classification' => 'core',
				),
				'content-root' => array(
					'path'           => PathGuard::normalize( WP_CONTENT_DIR ),
					'recursive'      => false,
					'classification' => 'content',
				),
				'mu-plugins'   => array(
					'path'           => PathGuard::normalize( WPMU_PLUGIN_DIR ),
					'recursive'      => true,
					'classification' => 'plugin',
				),
				'plugins'      => array(
					'path'           => PathGuard::normalize( WP_PLUGIN_DIR ),
					'recursive'      => true,
					'classification' => 'plugin',
				),
				'themes'       => array(
					'path'           => PathGuard::normalize( get_theme_root() ),
					'recursive'      => true,
					'classification' => 'theme',
				),
			);
			// wp-config.php one level above the WordPress root (supported by WordPress).
			if ( ! file_exists( $abs . '/wp-config.php' ) && file_exists( dirname( $abs ) . '/wp-config.php' ) ) {
				$roots['config-parent'] = array(
					'path'           => dirname( $abs ),
					'recursive'      => false,
					'classification' => 'core',
					'only_names'     => array( 'wp-config.php' ),
					'prefix'         => '',
				);
			}
			if ( Options::setting( 'integrity_uploads_exec' ) ) {
				$uploads = wp_upload_dir( null, false );
				if ( ! empty( $uploads['basedir'] ) ) {
					$roots['uploads'] = array(
						'path'           => PathGuard::normalize( $uploads['basedir'] ),
						'recursive'      => true,
						'classification' => 'uploads',
						'exec_only'      => true,
					);
				}
			}
		}
		$abs_root = PathGuard::real( ABSPATH );
		$out      = array();
		foreach ( $roots as $key => $root ) {
			$real = PathGuard::real( $root['path'] );
			if ( null === $real || ! is_dir( $real ) ) {
				continue;
			}
			$root['real'] = $real;
			$root['path'] = $real;
			if ( ! isset( $root['prefix'] ) ) {
				if ( null !== $abs_root && PathGuard::within( $abs_root, $real ) ) {
					$root['prefix'] = ltrim( substr( $real, strlen( $abs_root ) ), '/' );
				} else {
					$root['prefix'] = (string) $key;
				}
			}
			$out[ $key ] = $root;
		}
		return $out;
	}

	/**
	 * User exclusions (path_token prefixes).
	 *
	 * @param string $path path_token.
	 */
	private static function is_excluded( string $path ): bool {
		foreach ( (array) Options::setting( 'integrity_exclusions' ) as $prefix ) {
			if ( '' !== $prefix && ( $path === $prefix || 0 === strpos( $path, rtrim( $prefix, '/' ) . '/' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Cancel a running scan (SiteWatcher abandons incomplete scans after 24 h).
	 */
	public static function cancel(): void {
		$state = self::state();
		if ( 'running' === $state['status'] ) {
			if ( '' !== $state['cur_set'] ) {
				( new HashIndex( $state['cur_set'] ) )->clear();
			}
			$state['status']      = 'cancelled';
			$state['outbox']      = array();
			$state['stack']       = array();
			$state['cur']         = null;
			$state['cur_set']     = '';
			$state['finished_at'] = time();
			self::save( $state );
		}
	}

	/**
	 * Cancel and delete all local integrity data (consent withdrawn / disconnect):
	 * file hash indexes, the line-fingerprint index and its metadata, the
	 * database-check status and the scan state.
	 */
	public static function cancel_and_clear(): void {
		( new HashIndex( 'b' ) )->clear();
		( new HashIndex( 'c' ) )->clear();
		( new LineIndex() )->clear();
		delete_option( Options::LINE_META );
		delete_option( Options::DB_WATCH );
		delete_option( Options::INTEGRITY );
		wp_cache_delete( Options::INTEGRITY, 'options' );
	}

	/**
	 * Progress summary for admin UI.
	 *
	 * @return array<string,mixed>
	 */
	public static function progress(): array {
		$s = self::state();
		return array(
			'status'          => $s['status'],
			'phase'           => $s['phase'],
			'started_at'      => (int) $s['started_at'],
			'counts'          => $s['counts'],
			'pending_dirs'    => is_array( $s['stack'] ) ? count( $s['stack'] ) : 0,
			'batches'         => (int) $s['sequence'],
			'scans_completed' => (int) $s['scans_completed'],
			'last_scan'       => $s['last_scan'],
			'last_error'      => $s['last_error'],
			'truncated'       => (bool) $s['truncated'],
		);
	}
}
