<?php
/**
 * Optional helper for SiteWatcher's "HTML meta" ownership verification.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Connector;

use PhoneixRise\PhoneixGuard\Core\Options;

defined( 'ABSPATH' ) || exit;

/**
 * SiteWatcher only issues pairing codes for sites whose ownership is verified
 * (DNS TXT, HTTP file or HTML meta; ADR-0024). The administrator can paste the
 * meta-tag token here and the plugin prints
 *   <meta name="sitewatch-verify" content="TOKEN">
 * on the home page. The token is public by design (it is served in HTML) and
 * proves control of the site, not of the SiteWatcher account.
 */
final class Verification {

	const META_NAME = 'sitewatch-verify';

	/** Server tokens are secrets.token_urlsafe(32) (43 chars); allow some slack. */
	const TOKEN_PATTERN = '/^[A-Za-z0-9_\-]{20,128}$/';

	/**
	 * Hook the meta tag (front end, only when a token is set).
	 */
	public static function register(): void {
		if ( '' !== self::token() ) {
			add_action( 'wp_head', array( __CLASS__, 'print_meta' ), 1 );
		}
	}

	/**
	 * Stored token.
	 */
	public static function token(): string {
		$t = (string) Options::setting( 'verification_token' );
		return preg_match( self::TOKEN_PATTERN, $t ) ? $t : '';
	}

	/**
	 * Accept a token from the pasted value or the full meta tag.
	 *
	 * @param string $raw Pasted value.
	 * @return string|null Token, '' to clear, or null if invalid.
	 */
	public static function parse( string $raw ): ?string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}
		if ( preg_match( '/content\s*=\s*["\']([^"\']+)["\']/i', $raw, $m ) ) {
			$raw = $m[1];
		}
		return preg_match( self::TOKEN_PATTERN, $raw ) ? $raw : null;
	}

	/**
	 * Print the tag on the home page only (that is the URL SiteWatcher fetches).
	 */
	public static function print_meta(): void {
		if ( ! ( is_front_page() || is_home() ) ) {
			return;
		}
		$token = self::token();
		if ( '' !== $token ) {
			echo '<meta name="' . esc_attr( self::META_NAME ) . '" content="' . esc_attr( $token ) . '">' . "\n";
		}
	}
}
