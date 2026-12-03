<?php
/**
 * Single source of truth for outbound payload shapes and inbound response validation.
 *
 * Mirrors the SiteWatcher server contract exactly:
 *   - requirements/03_API_Specification.md §5.2–5.8
 *   - src/sitewatch/modules/integrations/wordpress/schemas.py (strict Pydantic:
 *     unknown fields rejected, no coercion, bounded lists/strings)
 *   - src/sitewatch/modules/security/rules.py (posture rule + evidence allowlist)
 * Every payload is verified against those models by tests/Contract.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\API;

use PhoneixRise\PhoneixGuard\Authentication\CredentialStore;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Payload builders and validators.
 */
final class Schema {

	const VERSION = '1';

	/** Server: PairRequest.challenge 10..100 chars; issued as "swp_" + token_urlsafe(24). */
	const CHALLENGE_PATTERN = '/^[A-Za-z0-9._~\-]{10,100}$/';

	/** Server limits. */
	const MAX_COMPONENTS        = 2000;
	const MAX_PERF_COMPONENTS   = 1000; // Server Performance.components cap.
	const MAX_INTEGRITY_ENTRIES = 500;
	const MAX_PATH              = 512;

	/** Heartbeat capability tokens (server CAPABILITIES). */
	const CAP_INVENTORY = 'inventory_v1';
	const CAP_POSTURE   = 'posture_v1';
	const CAP_INTEGRITY = 'integrity_sha256_v1';
	const CAP_EVENTS    = 'events_v1';
	const CAP_LINES     = 'integrity_lines_v1';
	const CAP_DATABASE  = 'database_watch_v1';
	const CAP_PERF      = 'performance_v1';

	/** Integrity classification and state enums (server IntegrityEntryIn). */
	const CLASSIFICATIONS = array( 'core_file', 'plugin_file', 'theme_file', 'sensitive_config_metadata', 'upload_executable', 'other' );
	const SKIP_REASONS    = array( 'size_limit', 'excluded_path', 'permission_denied', 'symlink', 'timeout' );

	/** Web server family enum (server Runtime). */
	const WEB_SERVERS = array( 'apache', 'nginx', 'litespeed', 'iis', 'other', 'unknown' );

	/**
	 * Validate and normalise a pasted pairing challenge.
	 *
	 * @param string $challenge Raw input.
	 * @return string|null Normalised challenge or null if invalid.
	 */
	public static function normalize_challenge( string $challenge ): ?string {
		$challenge = trim( $challenge );
		return preg_match( self::CHALLENGE_PATTERN, $challenge ) ? $challenge : null;
	}

	/**
	 * Pair request (§5.2). Exactly these five fields.
	 *
	 * @param string $challenge Challenge.
	 * @return array<string,string>
	 */
	public static function pair_request( string $challenge ): array {
		return array(
			'challenge'         => $challenge,
			'site_url'          => home_url( '/' ),
			'plugin_version'    => PHONEIXGUARD_VERSION,
			'wordpress_version' => self::short( self::wp_version() ),
			'php_version'       => self::short( PHP_VERSION ),
		);
	}

	/**
	 * Validate the pair 201 response (§5.2).
	 *
	 * @param array<string,mixed>|null $data Response data member.
	 * @return array<string,mixed>|null Validated data or null.
	 */
	public static function validate_pair_response( ?array $data ): ?array {
		if ( ! is_array( $data ) ) {
			return null;
		}
		foreach ( array( 'connector_id', 'credential_id', 'site_id' ) as $id ) {
			if ( ! isset( $data[ $id ] ) || ! Util::is_uuid( $data[ $id ] ) ) {
				return null;
			}
		}
		if ( ! isset( $data['connector_secret'] ) || ! CredentialStore::is_valid_secret( $data['connector_secret'] ) ) {
			return null;
		}
		$interval = isset( $data['heartbeat_interval_seconds'] ) ? (int) $data['heartbeat_interval_seconds'] : 900;
		$versions = isset( $data['accepted_schema_versions'] ) && is_array( $data['accepted_schema_versions'] ) ? array_map( 'strval', $data['accepted_schema_versions'] ) : array();
		$server   = isset( $data['server_time'] ) && is_string( $data['server_time'] ) ? strtotime( $data['server_time'] ) : false;
		return array(
			'connector_id'               => strtolower( $data['connector_id'] ),
			'credential_id'              => strtolower( $data['credential_id'] ),
			'connector_secret'           => $data['connector_secret'],
			'site_id'                    => strtolower( $data['site_id'] ),
			'server_time'                => false === $server ? 0 : (int) $server,
			'heartbeat_interval_seconds' => self::clamp_interval( $interval ),
			'accepted_schema_versions'   => $versions,
		);
	}

	/**
	 * Clamp the heartbeat interval into a safe range.
	 *
	 * @param int $seconds Seconds.
	 */
	public static function clamp_interval( int $seconds ): int {
		if ( $seconds <= 0 ) {
			return 900;
		}
		return max( 300, min( 86400, $seconds ) );
	}

	/**
	 * Heartbeat (§5.3). Capabilities + consent declared here gate the inventory,
	 * posture and integrity routes server-side (403 CONNECTOR_CAPABILITY_DENIED otherwise).
	 *
	 * @param string              $event_id    UUID.
	 * @param array<string,bool>  $consent     inventory|posture|integrity|events.
	 * @param array<string,mixed> $health     last_scan_at (int|0), queue_depth (int), last_error_code (?string).
	 * @return array<string,mixed>
	 */
	public static function heartbeat( string $event_id, array $consent, array $health ): array {
		$caps = array();
		if ( ! empty( $consent['inventory'] ) ) {
			$caps[] = self::CAP_INVENTORY;
		}
		if ( ! empty( $consent['posture'] ) ) {
			$caps[] = self::CAP_POSTURE;
		}
		if ( ! empty( $consent['integrity'] ) ) {
			$caps[] = self::CAP_INTEGRITY;
			$caps[] = self::CAP_LINES;
		}
		if ( ! empty( $consent['database'] ) ) {
			$caps[] = self::CAP_DATABASE;
		}
		if ( ! empty( $consent['performance'] ) ) {
			$caps[] = self::CAP_PERF;
		}
		if ( ! empty( $consent['events'] ) ) {
			$caps[] = self::CAP_EVENTS;
		}
		$error = isset( $health['last_error_code'] ) ? self::token( (string) $health['last_error_code'] ) : '';
		return array(
			'event_id'          => $event_id,
			'schema_version'    => self::VERSION,
			'occurred_at'       => Util::iso(),
			'plugin_version'    => PHONEIXGUARD_VERSION,
			'wordpress_version' => self::short( self::wp_version() ),
			'php_version'       => self::short( PHP_VERSION ),
			'capabilities'      => $caps,
			'health'            => array(
				'last_scan_at'    => ! empty( $health['last_scan_at'] ) ? Util::iso( (int) $health['last_scan_at'] ) : null,
				'queue_depth'     => max( 0, min( 1000000, (int) ( isset( $health['queue_depth'] ) ? $health['queue_depth'] : 0 ) ) ),
				'last_error_code' => '' === $error ? null : $error,
			),
			'consent'           => array(
				'inventory'   => ! empty( $consent['inventory'] ),
				'posture'     => ! empty( $consent['posture'] ),
				'integrity'   => ! empty( $consent['integrity'] ),
				'backups'     => false,
				'database'    => ! empty( $consent['database'] ),
				'performance' => ! empty( $consent['performance'] ),
			),
		);
	}

	/**
	 * Signed request for the dashboard messages (ADR-0008).
	 *
	 * @param string $event_id UUID (signature nonce).
	 * @return array<string,mixed>
	 */
	public static function messages_request( string $event_id ): array {
		return array(
			'event_id'       => $event_id,
			'schema_version' => self::VERSION,
			'occurred_at'    => Util::iso(),
		);
	}

	/**
	 * Database-watch snapshot envelope (ADR-0008).
	 *
	 * @param string              $event_id UUID.
	 * @param array<string,mixed> $body     DatabaseWatch::snapshot().
	 * @return array<string,mixed>
	 */
	public static function database_snapshot( string $event_id, array $body ): array {
		return array_merge(
			array(
				'event_id'       => $event_id,
				'schema_version' => self::VERSION,
				'occurred_at'    => Util::iso(),
			),
			$body
		);
	}

	/**
	 * Performance self-test report (ADR-0041).
	 *
	 * @param string              $event_id UUID.
	 * @param int                 $status   HTTP status of the profiled home page.
	 * @param array<string,mixed> $result   Profiler result: totals, coverage, components.
	 * @return array<string,mixed>
	 */
	public static function performance( string $event_id, int $status, array $result ): array {
		$components = isset( $result['components'] ) && is_array( $result['components'] ) ? $result['components'] : array();
		$seen       = array();
		$clean      = array();
		foreach ( $components as $c ) {
			if ( ! is_array( $c ) || empty( $c['kind'] ) || empty( $c['slug'] ) ) {
				continue;
			}
			$key = $c['kind'] . ':' . $c['slug'];
			if ( isset( $seen[ $key ] ) || ! in_array( $c['kind'], array( 'plugin', 'theme', 'mu_plugin', 'core' ), true ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$clean[]      = $c;
			if ( count( $clean ) >= self::MAX_PERF_COMPONENTS ) {
				break;
			}
		}
		return array(
			'event_id'       => $event_id,
			'schema_version' => self::VERSION,
			'occurred_at'    => Util::iso(),
			'page'           => 'home',
			'status_code'    => $status,
			'totals'         => isset( $result['totals'] ) && is_array( $result['totals'] ) ? $result['totals'] : array( 'server_ms' => 0 ),
			'coverage'       => isset( $result['coverage'] ) && is_array( $result['coverage'] ) ? $result['coverage'] : array(),
			'components'     => $clean,
		);
	}

	/**
	 * Inventory snapshot (§5.4).
	 *
	 * @param string              $event_id  UUID.
	 * @param array<string,mixed> $inventory Collector::collect() output.
	 * @return array<string,mixed>
	 */
	public static function inventory( string $event_id, array $inventory ): array {
		return array(
			'event_id'       => $event_id,
			'schema_version' => self::VERSION,
			'occurred_at'    => Util::iso(),
			'snapshot_id'    => Util::uuid4(),
			'wordpress'      => $inventory['wordpress'],
			'runtime'        => $inventory['runtime'],
			'plugins'        => array_values( $inventory['plugins'] ),
			'themes'         => array_values( $inventory['themes'] ),
			'limits'         => array(
				'plugins_truncated' => (bool) $inventory['truncated']['plugins'],
				'themes_truncated'  => (bool) $inventory['truncated']['themes'],
			),
		);
	}

	/**
	 * Posture snapshot (§5.5).
	 *
	 * @param string                         $event_id UUID.
	 * @param array<int,array<string,mixed>> $checks   PostureChecks::run() output.
	 * @return array<string,mixed>
	 */
	public static function posture( string $event_id, array $checks ): array {
		$unknown = 0;
		foreach ( $checks as $c ) {
			if ( 'unknown' === $c['result'] ) {
				++$unknown;
			}
		}
		return array(
			'event_id'       => $event_id,
			'schema_version' => self::VERSION,
			'occurred_at'    => Util::iso(),
			'checks'         => array_values( $checks ),
			'coverage'       => array(
				'checks_total'     => count( $checks ),
				'checks_completed' => count( $checks ) - $unknown,
				'checks_unknown'   => $unknown,
			),
		);
	}

	/**
	 * Event envelope (§5.7).
	 *
	 * @param string              $event_id UUID.
	 * @param string              $type     One of EventRecorder::types().
	 * @param array<string,mixed> $payload  Event-specific allowlisted payload.
	 * @param int                 $occurred Unix time.
	 * @return array<string,mixed>
	 */
	public static function event( string $event_id, string $type, array $payload, int $occurred ): array {
		return array(
			'event_id'       => $event_id,
			'schema_version' => self::VERSION,
			'event_type'     => $type,
			'occurred_at'    => Util::iso( $occurred ),
			'payload'        => (object) $payload,
		);
	}

	/**
	 * Integrity batch (§5.6). Sequences start at 1; the final batch carries scan_summary.
	 *
	 * @param string                         $event_id UUID.
	 * @param string                         $scan_id  UUID.
	 * @param int                            $sequence >= 1.
	 * @param array<int,array<string,mixed>> $entries  Entries.
	 * @param array<string,mixed>|null       $summary  files_seen, files_skipped, skip_reasons (final only).
	 * @return array<string,mixed>
	 */
	public static function integrity_batch( string $event_id, string $scan_id, int $sequence, array $entries, ?array $summary ): array {
		$batch = array(
			'event_id'       => $event_id,
			'schema_version' => self::VERSION,
			'scan_id'        => $scan_id,
			'sequence'       => $sequence,
			'is_final'       => null !== $summary,
			'entries'        => array_values( $entries ),
		);
		if ( null !== $summary ) {
			$reasons = array();
			foreach ( self::SKIP_REASONS as $r ) {
				if ( ! empty( $summary['skip_reasons'][ $r ] ) ) {
					$reasons[ $r ] = (int) $summary['skip_reasons'][ $r ];
				}
			}
			$batch['scan_summary'] = array(
				'files_seen'    => (int) $summary['files_seen'],
				'files_skipped' => (int) $summary['files_skipped'],
				'skip_reasons'  => (object) $reasons,
			);
		}
		return $batch;
	}

	/**
	 * Diagnostics (opt-in, user initiated): redacted counters and codes only.
	 *
	 * @param string            $event_id    UUID.
	 * @param array<string,int> $counters    Token => int (max 50).
	 * @param string[]          $error_codes Tokens (max 50).
	 * @return array<string,mixed>
	 */
	public static function diagnostics( string $event_id, array $counters, array $error_codes ): array {
		$c = array();
		foreach ( $counters as $k => $v ) {
			$key = self::token( (string) $k );
			if ( '' !== $key && count( $c ) < 50 ) {
				$c[ $key ] = max( 0, min( 1000000000, (int) $v ) );
			}
		}
		$codes = array();
		foreach ( $error_codes as $code ) {
			$t = self::token( (string) $code );
			if ( '' !== $t && ! in_array( $t, $codes, true ) && count( $codes ) < 50 ) {
				$codes[] = $t;
			}
		}
		return array(
			'event_id'       => $event_id,
			'schema_version' => self::VERSION,
			'occurred_at'    => Util::iso(),
			'counters'       => (object) $c,
			'error_codes'    => $codes,
		);
	}

	/**
	 * Rotation acknowledgement (§5, 204 No Content).
	 *
	 * @param string $credential_id The NEW credential id (must be the signing credential).
	 * @return array<string,string>
	 */
	public static function rotate_ack( string $credential_id ): array {
		return array( 'credential_id' => $credential_id );
	}

	/**
	 * Server Token pattern ^[a-z0-9_.\-]+$, max 60.
	 *
	 * @param string $value Raw.
	 */
	public static function token( string $value ): string {
		return (string) substr( (string) preg_replace( '/[^a-z0-9_.\-]/', '_', strtolower( $value ) ), 0, 60 );
	}

	/**
	 * Server ShortVersion: 1..40 chars.
	 *
	 * @param string $version Version.
	 */
	public static function short( string $version ): string {
		$version = (string) substr( trim( $version ), 0, 40 ); // PHP 7.4: substr('') is false.
		return '' === $version ? 'unknown' : $version;
	}

	/**
	 * Server Version (1..80) or null.
	 *
	 * @param string $version Version.
	 */
	public static function version_or_null( string $version ): ?string {
		$version = (string) substr( trim( $version ), 0, 80 ); // PHP 7.4: substr('') is false.
		return '' === $version ? null : $version;
	}

	/**
	 * Running WordPress version.
	 */
	private static function wp_version(): string {
		global $wp_version;
		return (string) $wp_version;
	}
}
