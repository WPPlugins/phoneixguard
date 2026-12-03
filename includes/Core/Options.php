<?php
/**
 * Central registry of plugin-owned option keys and settings defaults.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Core;

defined( 'ABSPATH' ) || exit;

/**
 * All persistent state lives in prefixed options. No custom tables (spec §3).
 */
final class Options {

	const SETTINGS        = 'phoneixguard_settings';
	const CONNECTION      = 'phoneixguard_connection';
	const CREDENTIAL      = 'phoneixguard_credential';
	const QUEUE           = 'phoneixguard_queue';
	const LOG             = 'phoneixguard_log';
	const EVENT_HISTORY   = 'phoneixguard_event_history';
	const BACKOFF         = 'phoneixguard_backoff';
	const INTEGRITY       = 'phoneixguard_integrity_state';
	const POSTURE_LAST    = 'phoneixguard_posture_last';
	const STATS           = 'phoneixguard_stats';
	const DB_VERSION      = 'phoneixguard_db_version';
	const PSEUDONYM_KEY   = 'phoneixguard_pseudonym_key';
	const INTEGRITY_INDEX = 'phoneixguard_fim_'; // Prefix; buckets are phoneixguard_fim_{set}_{n}.
	const LOCK_PREFIX     = 'phoneixguard_lock_';
	const LINE_INDEX      = 'phoneixguard_lines_'; // Prefix; buckets are phoneixguard_lines_{n} (ADR-0008).
	const LINE_META       = 'phoneixguard_lines_meta';
	const CLOUD_MESSAGES  = 'phoneixguard_cloud_messages';
	const DB_WATCH        = 'phoneixguard_db_watch';

	/**
	 * Default settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'collect_inventory'        => true,
			'collect_posture'          => true,
			'collect_events'           => true,
			'integrity_enabled'        => false,
			'integrity_consent_at'     => 0,
			'integrity_schedule'       => 'weekly',
			'integrity_uploads_exec'   => false,
			'integrity_max_file_kb'    => 2048,
			'integrity_exclusions'     => array(),
			'database_watch'           => true,
			'performance_selftest'     => true,
			'delete_data_on_uninstall' => true,
			'debug_logging'            => false,
			'verification_token'       => '',
		);
	}

	/**
	 * Current settings merged over defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function settings(): array {
		$stored = get_option( self::SETTINGS, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return array_merge( self::defaults(), array_intersect_key( $stored, self::defaults() ) );
	}

	/**
	 * Read one setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function setting( string $key ) {
		$settings = self::settings();
		return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
	}

	/**
	 * Merge and persist settings. Unknown keys are discarded.
	 *
	 * @param array<string,mixed> $changes Changes.
	 */
	public static function update_settings( array $changes ): void {
		$merged = array_merge( self::settings(), array_intersect_key( $changes, self::defaults() ) );
		update_option( self::SETTINGS, $merged, true );
	}

	/**
	 * Read a non-autoloaded array option.
	 *
	 * @param string $key Option name.
	 * @return array<mixed>
	 */
	public static function get_array( string $key ): array {
		$value = get_option( $key, array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Store a non-autoloaded option.
	 *
	 * @param string $key   Option name.
	 * @param mixed  $value Value.
	 */
	public static function put( string $key, $value ): void {
		update_option( $key, $value, false );
	}

	/**
	 * Fixed option keys owned by the plugin (bucket/lock keys handled separately).
	 *
	 * @return string[]
	 */
	public static function owned_keys(): array {
		return array(
			self::SETTINGS,
			self::CONNECTION,
			self::CREDENTIAL,
			self::QUEUE,
			self::LOG,
			self::EVENT_HISTORY,
			self::BACKOFF,
			self::INTEGRITY,
			self::POSTURE_LAST,
			self::STATS,
			self::DB_VERSION,
			self::PSEUDONYM_KEY,
			self::LINE_META,
			self::CLOUD_MESSAGES,
			self::DB_WATCH,
			'phoneixguard_vulnerabilities', // Security\Vulnerabilities cache (ADR-0041).
			'phoneixguard_perf_last',       // Latest self-test report (ADR-0041).
		);
	}

	/**
	 * Increment a numeric counter in the stats option.
	 *
	 * @param string $counter Counter name.
	 * @param int    $by      Amount.
	 */
	public static function bump_stat( string $counter, int $by = 1 ): void {
		$stats             = self::get_array( self::STATS );
		$stats[ $counter ] = ( isset( $stats[ $counter ] ) ? (int) $stats[ $counter ] : 0 ) + $by;
		self::put( self::STATS, $stats );
	}

	/**
	 * Read a counter.
	 *
	 * @param string $counter Counter name.
	 */
	public static function stat( string $counter ): int {
		$stats = self::get_array( self::STATS );
		return isset( $stats[ $counter ] ) ? (int) $stats[ $counter ] : 0;
	}
}
