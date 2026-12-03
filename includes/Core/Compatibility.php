<?php
/**
 * Runtime compatibility checks (reported, never fatal).
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Compatibility failures degrade connector status; they never break the site.
 */
final class Compatibility {

	/**
	 * Run checks.
	 *
	 * @return array<int,array{id:string,label:string,ok:bool,value:string}>
	 */
	public static function checks(): array {
		global $wp_version;
		$checks   = array();
		$checks[] = array(
			'id'    => 'php_version',
			'label' => __( 'PHP version', 'phoneixguard' ),
			'ok'    => version_compare( PHP_VERSION, PHONEIXGUARD_MIN_PHP, '>=' ),
			'value' => PHP_VERSION . ' (min ' . PHONEIXGUARD_MIN_PHP . ')',
		);
		$checks[] = array(
			'id'    => 'wp_version',
			'label' => __( 'WordPress version', 'phoneixguard' ),
			'ok'    => version_compare( (string) $wp_version, PHONEIXGUARD_MIN_WP, '>=' ),
			'value' => (string) $wp_version . ' (min ' . PHONEIXGUARD_MIN_WP . ')',
		);
		$checks[] = array(
			'id'    => 'single_site',
			'label' => __( 'Single-site installation', 'phoneixguard' ),
			'ok'    => ! is_multisite(),
			'value' => is_multisite() ? __( 'Multisite (not supported in this release)', 'phoneixguard' ) : __( 'Yes', 'phoneixguard' ),
		);
		$checks[] = array(
			'id'    => 'hash_hmac',
			'label' => __( 'HMAC-SHA256 support', 'phoneixguard' ),
			'ok'    => function_exists( 'hash_hmac' ) && in_array( 'sha256', hash_hmac_algos(), true ),
			'value' => function_exists( 'hash_hmac' ) ? 'hash' : 'missing',
		);
		$checks[] = array(
			'id'    => 'random_bytes',
			'label' => __( 'Cryptographic random source', 'phoneixguard' ),
			'ok'    => function_exists( 'random_bytes' ),
			'value' => function_exists( 'random_bytes' ) ? 'random_bytes' : 'missing',
		);
		$checks[] = array(
			'id'    => 'https_transport',
			'label' => __( 'Outbound HTTPS transport', 'phoneixguard' ),
			'ok'    => (bool) wp_http_supports( array( 'ssl' ) ),
			'value' => wp_http_supports( array( 'ssl' ) ) ? __( 'Available', 'phoneixguard' ) : __( 'Unavailable', 'phoneixguard' ),
		);
		$checks[] = array(
			'id'    => 'api_config',
			'label' => __( 'Trusted API endpoint configured', 'phoneixguard' ),
			'ok'    => '' !== Environment::api_base(),
			'value' => Environment::name() . ' / ' . ( Environment::api_host() ? Environment::api_host() : 'invalid' ),
		);
		$checks[] = array(
			'id'    => 'wp_cron',
			'label' => __( 'WP-Cron enabled', 'phoneixguard' ),
			'ok'    => ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ),
			'value' => ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ? __( 'Disabled (ensure a real cron job runs wp-cron.php)', 'phoneixguard' ) : __( 'Enabled', 'phoneixguard' ),
		);
		return $checks;
	}

	/**
	 * True when the connector can operate.
	 */
	public static function can_operate(): bool {
		foreach ( self::checks() as $check ) {
			if ( in_array( $check['id'], array( 'php_version', 'hash_hmac', 'random_bytes', 'api_config', 'single_site' ), true ) && ! $check['ok'] ) {
				return false;
			}
		}
		return true;
	}
}
