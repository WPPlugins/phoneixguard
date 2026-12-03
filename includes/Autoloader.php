<?php
/**
 * PSR-4 style autoloader for the PhoneixRise\PhoneixGuard namespace.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Maps PhoneixRise\PhoneixGuard\Foo\Bar to includes/Foo/Bar.php.
 */
final class Autoloader {

	const PREFIX = 'PhoneixRise\\PhoneixGuard\\';

	/**
	 * Register the autoloader once.
	 */
	public static function register(): void {
		static $registered = false;
		if ( $registered ) {
			return;
		}
		$registered = true;
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Load a class file.
	 *
	 * @param string $class_name Fully qualified class name.
	 */
	public static function load( string $class_name ): void {
		if ( 0 !== strpos( $class_name, self::PREFIX ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( self::PREFIX ) );
		// Only allow plain identifier segments; blocks path tricks.
		if ( ! preg_match( '/^[A-Za-z0-9_\\\\]+$/', $relative ) ) {
			return;
		}
		$file = __DIR__ . '/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
}
