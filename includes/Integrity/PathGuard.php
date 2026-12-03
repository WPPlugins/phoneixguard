<?php
/**
 * Path canonicalisation and root confinement.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Integrity;

defined( 'ABSPATH' ) || exit;

/**
 * Rejects symlink/path traversal outside approved roots (spec §6.4).
 */
final class PathGuard {

	/**
	 * Use forward slashes and strip trailing slash.
	 *
	 * @param string $path Path.
	 */
	public static function normalize( string $path ): string {
		$path = str_replace( '\\', '/', $path );
		return '/' === $path ? $path : rtrim( $path, '/' );
	}

	/**
	 * Canonical real path or null.
	 *
	 * @param string $path Path.
	 */
	public static function real( string $path ): ?string {
		$real = realpath( $path );
		return false === $real ? null : self::normalize( $real );
	}

	/**
	 * True when $candidate (canonical) equals or is inside $root (canonical).
	 *
	 * @param string $root      Canonical root.
	 * @param string $candidate Canonical candidate.
	 */
	public static function within( string $root, string $candidate ): bool {
		$root      = self::normalize( $root );
		$candidate = self::normalize( $candidate );
		if ( self::is_windows() ) {
			$root      = strtolower( $root );
			$candidate = strtolower( $candidate );
		}
		return $candidate === $root || 0 === strpos( $candidate, $root . '/' );
	}

	/**
	 * Relative path contains no traversal segments.
	 *
	 * @param string $relative Relative path.
	 */
	public static function is_safe_relative( string $relative ): bool {
		if ( '' === $relative ) {
			return true;
		}
		if ( '/' === $relative[0] || preg_match( '#^[A-Za-z]:#', $relative ) ) {
			return false;
		}
		foreach ( explode( '/', str_replace( '\\', '/', $relative ) ) as $segment ) {
			if ( '..' === $segment || "\0" === $segment ) {
				return false;
			}
		}
		return false === strpos( $relative, "\0" );
	}

	/**
	 * Sanitise a user-supplied exclusion prefix. Returns '' if unusable.
	 *
	 * @param string $prefix Raw.
	 */
	public static function clean_exclusion( string $prefix ): string {
		$prefix = trim( str_replace( '\\', '/', $prefix ) );
		$prefix = trim( $prefix, '/' );
		$prefix = (string) preg_replace( '#/+#', '/', $prefix );
		if ( '' === $prefix || strlen( $prefix ) > 255 || ! self::is_safe_relative( $prefix ) || preg_match( '/[\x00-\x1F\x7F*?<>|"]/', $prefix ) ) {
			return '';
		}
		return $prefix;
	}

	/**
	 * Windows host.
	 */
	private static function is_windows(): bool {
		return '\\' === DIRECTORY_SEPARATOR;
	}
}
