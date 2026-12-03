<?php
/**
 * Idempotent, rollback-safe version migrations.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the data-format version in phoneixguard_db_version. Migrations only
 * add/normalise plugin-owned options; they never touch WordPress tables.
 */
final class Upgrader {

	/**
	 * Run pending migrations.
	 */
	public static function maybe_upgrade(): void {
		$installed = (string) get_option( Options::DB_VERSION, '' );
		if ( PHONEIXGUARD_VERSION === $installed ) {
			return;
		}
		self::migrate( $installed );
		update_option( Options::DB_VERSION, PHONEIXGUARD_VERSION, true );
	}

	/**
	 * Apply migrations from a previous version.
	 *
	 * @param string $from Previous version ('' for fresh install).
	 */
	public static function migrate( string $from ): void {
		// 1.0.0: normalise settings to the current default key set.
		$settings = get_option( Options::SETTINGS, null );
		if ( ! is_array( $settings ) ) {
			add_option( Options::SETTINGS, Options::defaults(), '', true );
		} else {
			update_option( Options::SETTINGS, array_merge( Options::defaults(), array_intersect_key( $settings, Options::defaults() ) ), true );
		}
		unset( $from );
	}
}
