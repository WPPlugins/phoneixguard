<?php
/**
 * Removes secrets and sensitive values from log/diagnostic data.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Key-based and value-based redaction.
 */
final class Redactor {

	const MASK = '[redacted]';

	/**
	 * Keys whose values are never emitted.
	 */
	const SENSITIVE_KEY_PATTERN = '/(secret|signature|challenge|pairing|password|passwd|token|authorization|cookie|nonce|x-sitewatch-key|api[_-]?key|salt|email)/i';

	/**
	 * Literal values that must be scrubbed wherever they appear (e.g. current secret).
	 *
	 * @var string[]
	 */
	private static $literals = array();

	/**
	 * Register a literal value to scrub (min 8 chars to avoid over-redaction).
	 *
	 * @param string $value Value.
	 */
	public static function register_literal( string $value ): void {
		if ( strlen( $value ) >= 8 && ! in_array( $value, self::$literals, true ) ) {
			self::$literals[] = $value;
		}
	}

	/**
	 * Clear registered literals (tests).
	 */
	public static function reset(): void {
		self::$literals = array();
	}

	/**
	 * Redact a value recursively.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Recursion depth.
	 * @return mixed
	 */
	public static function redact( $value, int $depth = 0 ) {
		if ( $depth > 8 ) {
			return '[depth-limit]';
		}
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				if ( is_string( $k ) && preg_match( self::SENSITIVE_KEY_PATTERN, $k ) ) {
					$out[ $k ] = self::MASK;
					continue;
				}
				$out[ $k ] = self::redact( $v, $depth + 1 );
			}
			return $out;
		}
		if ( is_string( $value ) ) {
			return self::scrub_string( $value );
		}
		if ( is_scalar( $value ) || null === $value ) {
			return $value;
		}
		return '[object]';
	}

	/**
	 * Scrub registered literals and control characters (log injection) from a string.
	 *
	 * @param string $value String.
	 * @param int    $max   Max length.
	 */
	public static function scrub_string( string $value, int $max = 500 ): string {
		foreach ( self::$literals as $literal ) {
			$value = str_replace( $literal, self::MASK, $value );
		}
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $value );
		if ( strlen( $value ) > $max ) {
			$value = substr( $value, 0, $max ) . '…';
		}
		return $value;
	}

	/**
	 * Mask an identifier for display: first 8 characters only.
	 *
	 * @param string $id Identifier.
	 */
	public static function mask_id( string $id ): string {
		if ( '' === $id ) {
			return '';
		}
		return substr( $id, 0, 8 ) . '…';
	}
}
