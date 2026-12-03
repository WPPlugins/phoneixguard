<?php
/**
 * Database watch (ADR-0008): read-only checks for foreign database entries.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Integrity;

use PhoneixRise\PhoneixGuard\API\Endpoints;
use PhoneixRise\PhoneixGuard\API\Response;
use PhoneixRise\PhoneixGuard\API\Schema;
use PhoneixRise\PhoneixGuard\Connector\Connection;
use PhoneixRise\PhoneixGuard\Connector\Dispatcher;
use PhoneixRise\PhoneixGuard\Core\Lock;
use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Support\Logger;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Sends a snapshot of *names, fingerprints and line numbers* (never content):
 *
 * - script-like code in posts, pages, widgets and options (location + line);
 * - key settings (values, except the admin email which is sent as a hash);
 * - names of auto-loaded options, WP-Cron hooks and database tables.
 *
 * SiteWatcher compares it with the database baseline and reports what's new.
 * Runs after each completed integrity scan and daily, only with the site owner's
 * integrity-monitoring consent.
 */
final class DatabaseWatch {

	const MAX_SCRIPTS  = 500;
	const MAX_OPTIONS  = 3000;
	const MAX_CRON     = 1000;
	const MAX_TABLES   = 1000;
	const MAX_ROWS     = 300;
	const KEY_SETTINGS = array( 'siteurl', 'home', 'admin_email', 'users_can_register', 'default_role', 'active_plugins', 'template', 'stylesheet' );
	/** Never sent as a value: personal data. */
	const HASH_ONLY = array( 'admin_email' );

	/**
	 * Pattern => regex. Matched case-insensitively against stored content.
	 */
	const PATTERNS = array(
		'script_tag'     => '/<script\b/i',
		'iframe'         => '/<iframe\b[^>]*>/i',
		'eval'           => '/\beval\s*\(/i',
		'base64_decode'  => '/\bbase64_decode\s*\(/i',
		'document_write' => '/\bdocument\s*\.\s*write(ln)?\s*\(/i',
		'atob'           => '/\batob\s*\(/i',
		'char_codes'     => '/\bString\s*\.\s*fromCharCode\s*\(/i',
		'js_url'         => '/(href|src)\s*=\s*["\']?\s*javascript:/i',
	);

	/** SQL LIKE fragments that pre-select candidate rows (cheap; regexes decide). */
	const LIKE = array( '<script', '<iframe', 'eval(', 'base64_decode', 'document.write', 'atob(', 'fromCharCode', 'javascript:' );

	/** Embeds editors add every day; an iframe from these hosts isn't reported. */
	const TRUSTED_IFRAME_HOSTS = array( 'youtube.com', 'www.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com', 'player.vimeo.com', 'www.google.com', 'maps.google.com', 'open.spotify.com', 'w.soundcloud.com', 'www.facebook.com', 'platform.twitter.com', 'player.twitch.tv', 'embed.ted.com', 'www.loom.com', 'calendar.google.com', 'docs.google.com' );

	/**
	 * Test seam: callable( string $what ): array returning raw rows.
	 *
	 * @var callable|null
	 */
	public static $source = null;

	/**
	 * Whether the site owner allowed it (integrity consent + setting).
	 */
	public static function enabled(): bool {
		return (bool) Options::setting( 'integrity_enabled' )
			&& (int) Options::setting( 'integrity_consent_at' ) > 0
			&& (bool) Options::setting( 'database_watch' );
	}

	/**
	 * Build and send a snapshot (best effort; failures retry on the next run).
	 */
	public static function run(): ?Response {
		if ( ! self::enabled() || ! Connection::is_connected() || ! Lock::acquire( 'database_watch', 120 ) ) {
			return null;
		}
		try {
			$event_id = Util::uuid4();
			$response = Dispatcher::deliver( Endpoints::DATABASE, Schema::database_snapshot( $event_id, self::snapshot() ), $event_id, 'database' );
			$state    = array(
				'at'      => time(),
				'ok'      => $response->is_success(),
				'code'    => $response->code,
				'scripts' => 0,
			);
			update_option( Options::DB_WATCH, $state, false );
			return $response;
		} catch ( \Throwable $e ) {
			Logger::error( 'database_watch_failed', 'Database check failed: ' . get_class( $e ) );
			return null;
		} finally {
			Lock::release( 'database_watch' );
		}
	}

	/**
	 * The snapshot body (without the envelope).
	 *
	 * @return array<string,mixed>
	 */
	public static function snapshot(): array {
		$truncated = array();
		$scripts   = self::scripts();
		if ( count( $scripts ) > self::MAX_SCRIPTS ) {
			$scripts     = array_slice( $scripts, 0, self::MAX_SCRIPTS );
			$truncated[] = 'scripts';
		}
		$lists = array(
			'autoload_options' => array( self::names( self::rows( 'autoload_options' ), 191 ), self::MAX_OPTIONS ),
			'cron_hooks'       => array( self::names( self::rows( 'cron_hooks' ), 191 ), self::MAX_CRON ),
			'tables'           => array( self::names( self::rows( 'tables' ), 64, '/^[A-Za-z0-9_$]+$/' ), self::MAX_TABLES ),
		);
		$out   = array(
			'scripts'  => $scripts,
			'settings' => self::settings(),
		);
		foreach ( $lists as $key => $pair ) {
			list( $names, $max ) = $pair;
			if ( count( $names ) > $max ) {
				$names       = array_slice( $names, 0, $max );
				$truncated[] = $key;
			}
			$out[ $key ] = $names;
		}
		$out['truncated'] = $truncated;
		return $out;
	}

	/**
	 * Raw data from WordPress, or the test seam.
	 *
	 * @param string $what posts|options|settings|autoload_options|cron_hooks|tables.
	 * @return array<int|string,mixed>
	 */
	private static function rows( string $what ): array {
		if ( null !== self::$source ) {
			return (array) call_user_func( self::$source, $what );
		}
		global $wpdb;
		switch ( $what ) {
			case 'posts':
				$where = array();
				$args  = array();
				foreach ( self::LIKE as $needle ) {
					$where[] = 'post_content LIKE %s';
					$args[]  = '%' . $wpdb->esc_like( $needle ) . '%';
				}
				$sql = "SELECT ID, post_type, post_title, post_excerpt, post_content FROM {$wpdb->posts}
					WHERE post_status NOT IN ('trash','auto-draft','inherit')
					AND post_type NOT IN ('revision','nav_menu_item','customize_changeset','oembed_cache','user_request','wp_global_styles')
					AND (" . implode( ' OR ', $where ) . ') ORDER BY ID LIMIT ' . (int) self::MAX_ROWS;
				return (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- placeholders only; read-only scan.
			case 'options':
				$where = array();
				$args  = array( $wpdb->esc_like( '_transient' ) . '%', $wpdb->esc_like( '_site_transient' ) . '%' );
				foreach ( self::LIKE as $needle ) {
					$where[] = 'option_value LIKE %s';
					$args[]  = '%' . $wpdb->esc_like( $needle ) . '%';
				}
				$sql = "SELECT option_name, option_value FROM {$wpdb->options}
					WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE 'phoneixguard\\_%'
					AND (" . implode( ' OR ', $where ) . ') ORDER BY option_name LIMIT ' . (int) self::MAX_ROWS;
				return (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- placeholders only; read-only scan.
			case 'autoload_options':
				return (array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT option_name FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto','auto-on') AND option_name NOT LIKE %s AND option_name NOT LIKE %s ORDER BY option_name LIMIT %d",
						$wpdb->esc_like( '_transient' ) . '%',
						$wpdb->esc_like( '_site_transient' ) . '%',
						self::MAX_OPTIONS + 1
					)
				);
			case 'cron_hooks':
				$cron  = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
				$hooks = array();
				foreach ( $cron as $events ) {
					foreach ( array_keys( $events ) as $hook ) {
						$hooks[ (string) $hook ] = true;
					}
				}
				return array_keys( $hooks );
			case 'tables':
				return (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			case 'settings':
				$out = array();
				foreach ( self::KEY_SETTINGS as $name ) {
					$out[ $name ] = get_option( $name );
				}
				return $out;
		}
		return array();
	}

	/**
	 * Script indicators in posts and options.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function scripts(): array {
		$out = array();
		foreach ( self::rows( 'posts' ) as $row ) {
			$id   = (int) ( $row['ID'] ?? 0 );
			$type = sanitize_key( (string) ( $row['post_type'] ?? 'post' ) );
			foreach ( array( 'post_content', 'post_excerpt', 'post_title' ) as $field ) {
				foreach ( self::find( (string) ( $row[ $field ] ?? '' ) ) as $hit ) {
					$out[] = array_merge(
						array(
							'location'    => 'post',
							'ref'         => 'post:' . $id,
							'object_type' => '' === $type ? null : substr( $type, 0, 40 ),
							'field'       => $field,
						),
						$hit
					);
				}
			}
		}
		foreach ( self::rows( 'options' ) as $row ) {
			$name = (string) ( $row['option_name'] ?? '' );
			if ( '' === $name || ! preg_match( '/^[\x21-\x7e]{1,190}$/', $name ) ) {
				continue;
			}
			$value = $row['option_value'] ?? '';
			foreach ( self::find( is_string( $value ) ? $value : (string) wp_json_encode( $value ) ) as $hit ) {
				$out[] = array_merge(
					array(
						'location'    => 0 === strpos( $name, 'widget_' ) ? 'widget' : 'option',
						'ref'         => 'option:' . $name,
						'object_type' => null,
						'field'       => 'option_value',
					),
					$hit
				);
			}
		}
		return $out;
	}

	/**
	 * Every pattern occurrence: line number + fingerprint of the matched code.
	 *
	 * @param string $content Stored content.
	 * @return array<int,array{line:int,pattern:string,fingerprint:string}>
	 */
	public static function find( string $content ): array {
		if ( '' === $content ) {
			return array();
		}
		$hits = array();
		foreach ( self::PATTERNS as $pattern => $regex ) {
			if ( ! preg_match_all( $regex, $content, $matches, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( $matches[0] as $match ) {
				$offset = (int) $match[1];
				if ( 'iframe' === $pattern && self::trusted_iframe( (string) $match[0] ) ) {
					continue;
				}
				// The fingerprint identifies this piece of code across snapshots; the
				// code itself never leaves the site.
				$snippet = preg_replace( '/\s+/', ' ', substr( $content, $offset, 200 ) );
				$hits[]  = array(
					'line'        => substr_count( substr( $content, 0, $offset ), "\n" ) + 1,
					'pattern'     => $pattern,
					'fingerprint' => hash( 'sha256', $pattern . '|' . $snippet ),
				);
				if ( count( $hits ) >= 20 ) {
					return $hits; // Per field: enough to locate the problem.
				}
			}
		}
		return $hits;
	}

	/**
	 * Whether an <iframe> tag embeds a well-known video/map/social provider.
	 *
	 * @param string $tag Opening iframe tag.
	 */
	private static function trusted_iframe( string $tag ): bool {
		if ( ! preg_match( '/\bsrc\s*=\s*["\']?(https:)?\/\/([^\/"\'\s>]+)/i', $tag, $m ) ) {
			return false;
		}
		return in_array( strtolower( $m[2] ), self::TRUSTED_IFRAME_HOSTS, true );
	}

	/**
	 * Key settings: value (when not personal data) + sha256 of the value.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function settings(): array {
		$out = array();
		foreach ( self::rows( 'settings' ) as $name => $value ) {
			if ( ! in_array( $name, self::KEY_SETTINGS, true ) ) {
				continue;
			}
			if ( is_array( $value ) ) {
				$value = array_values( array_map( 'strval', $value ) );
				sort( $value );
				$value = (string) wp_json_encode( $value );
			} else {
				$value = (string) $value;
			}
			$out[] = array(
				'name'         => $name,
				'value'        => in_array( $name, self::HASH_ONLY, true ) ? null : substr( $value, 0, 2000 ),
				'value_sha256' => hash( 'sha256', $value ),
			);
		}
		return $out;
	}

	/**
	 * Clean, unique, sorted names.
	 *
	 * @param array<int|string,mixed> $raw     Names.
	 * @param int                     $max_len Maximum length.
	 * @param string                  $pattern Allowed shape.
	 * @return array<int,string>
	 */
	private static function names( array $raw, int $max_len, string $pattern = '/^[\x21-\x7e]+$/' ): array {
		$out = array();
		foreach ( $raw as $name ) {
			$name = (string) $name;
			if ( '' !== $name && strlen( $name ) <= $max_len && preg_match( $pattern, $name ) ) {
				$out[ $name ] = true;
			}
		}
		$names = array_keys( $out );
		sort( $names, SORT_STRING );
		return $names;
	}
}
