<?php
/**
 * Build environment: API base URL, dashboard URL and host allowlist.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Reads includes/environment.php (generated per release channel).
 */
final class Environment {

	/**
	 * Cached configuration.
	 *
	 * @var array<string,mixed>|null
	 */
	private static $config = null;

	/**
	 * Load configuration.
	 *
	 * @return array<string,mixed>
	 */
	public static function config(): array {
		if ( null === self::$config ) {
			$file         = dirname( __DIR__ ) . '/environment.php';
			$loaded       = is_readable( $file ) ? include $file : array();
			self::$config = is_array( $loaded ) ? $loaded : array();
		}
		return self::$config;
	}

	/**
	 * Override configuration (tests only).
	 *
	 * @param array<string,mixed>|null $config Config.
	 */
	public static function set_config( ?array $config ): void {
		self::$config = $config;
	}

	/**
	 * Environment name, e.g. "staging" or "production".
	 */
	public static function name(): string {
		$c = self::config();
		return isset( $c['name'] ) ? (string) $c['name'] : 'unknown';
	}

	/**
	 * Hosts that credential-bearing requests may be sent to.
	 *
	 * @return string[]
	 */
	public static function allowed_hosts(): array {
		$c = self::config();
		return isset( $c['allowed_hosts'] ) && is_array( $c['allowed_hosts'] ) ? array_map( 'strtolower', $c['allowed_hosts'] ) : array();
	}

	/**
	 * Validated HTTPS API base URL without trailing slash, or '' if misconfigured.
	 */
	public static function api_base(): string {
		$c    = self::config();
		$base = isset( $c['api_base'] ) ? rtrim( (string) $c['api_base'], '/' ) : '';
		return self::is_trusted_url( $base ) ? $base : '';
	}

	/**
	 * Dashboard URL (navigation only, never used for API traffic).
	 */
	public static function dashboard_url(): string {
		$c   = self::config();
		$url = isset( $c['dashboard_url'] ) ? (string) $c['dashboard_url'] : '';
		return 0 === strpos( $url, 'https://' ) ? $url : '';
	}

	/**
	 * True when the URL is HTTPS and its host is on the allowlist.
	 *
	 * @param string $url URL.
	 */
	public static function is_trusted_url( string $url ): bool {
		if ( '' === $url ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( 'https' !== strtolower( $parts['scheme'] ) ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		return in_array( strtolower( $parts['host'] ), self::allowed_hosts(), true );
	}

	/**
	 * API host for display/diagnostics.
	 */
	public static function api_host(): string {
		$parts = wp_parse_url( self::api_base() );
		return is_array( $parts ) && isset( $parts['host'] ) ? (string) $parts['host'] : '';
	}
}
