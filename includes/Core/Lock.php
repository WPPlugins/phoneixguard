<?php
/**
 * Lightweight mutex built on atomic add_option().
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Uses add_option(), which fails when the row exists, giving us an atomic acquire on MySQL.
 */
final class Lock {

	/**
	 * Try to acquire a named lock.
	 *
	 * @param string $name Lock name.
	 * @param int    $ttl  Seconds before a stale lock may be broken.
	 */
	public static function acquire( string $name, int $ttl = 60 ): bool {
		$key = Options::LOCK_PREFIX . $name;
		if ( add_option( $key, time() + $ttl, '', false ) ) {
			return true;
		}
		$expires = (int) get_option( $key, 0 );
		if ( $expires > 0 && $expires < time() ) {
			delete_option( $key );
			return (bool) add_option( $key, time() + $ttl, '', false );
		}
		return false;
	}

	/**
	 * Acquire with a short bounded wait (for queue writes from page requests).
	 *
	 * @param string $name     Lock name.
	 * @param int    $ttl      TTL.
	 * @param int    $attempts Attempts, 50ms apart.
	 */
	public static function acquire_wait( string $name, int $ttl = 10, int $attempts = 10 ): bool {
		for ( $i = 0; $i < $attempts; $i++ ) {
			if ( self::acquire( $name, $ttl ) ) {
				return true;
			}
			usleep( 50000 );
			wp_cache_delete( Options::LOCK_PREFIX . $name, 'options' );
		}
		return false;
	}

	/**
	 * Release a lock.
	 *
	 * @param string $name Lock name.
	 */
	public static function release( string $name ): void {
		delete_option( Options::LOCK_PREFIX . $name );
	}

	/**
	 * Names of all locks (for cleanup).
	 *
	 * @return string[]
	 */
	public static function names(): array {
		return array( 'queue', 'flush', 'integrity', 'heartbeat', 'database_watch', 'performance' );
	}
}
