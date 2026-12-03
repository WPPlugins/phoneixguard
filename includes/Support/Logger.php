<?php
/**
 * Bounded, redacted local log.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Support;

use PhoneixRise\PhoneixGuard\Core\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Ring buffer stored in a non-autoloaded option. Never logs secrets,
 * signature inputs, challenges or auth headers.
 */
final class Logger {

	const MAX_ENTRIES = 200;

	/**
	 * Log an error.
	 *
	 * @param string              $code    Machine code.
	 * @param string              $message Human message.
	 * @param array<string,mixed> $context Context (redacted).
	 */
	public static function error( string $code, string $message, array $context = array() ): void {
		self::write( 'error', $code, $message, $context );
	}

	/**
	 * Log a warning.
	 *
	 * @param string              $code    Machine code.
	 * @param string              $message Human message.
	 * @param array<string,mixed> $context Context (redacted).
	 */
	public static function warning( string $code, string $message, array $context = array() ): void {
		self::write( 'warning', $code, $message, $context );
	}

	/**
	 * Log an informational message.
	 *
	 * @param string              $code    Machine code.
	 * @param string              $message Human message.
	 * @param array<string,mixed> $context Context (redacted).
	 */
	public static function info( string $code, string $message, array $context = array() ): void {
		self::write( 'info', $code, $message, $context );
	}

	/**
	 * Debug message, only when debug logging is enabled.
	 *
	 * @param string              $code    Machine code.
	 * @param string              $message Human message.
	 * @param array<string,mixed> $context Context (redacted).
	 */
	public static function debug( string $code, string $message, array $context = array() ): void {
		if ( Options::setting( 'debug_logging' ) ) {
			self::write( 'debug', $code, $message, $context );
		}
	}

	/**
	 * Recent entries, newest first.
	 *
	 * @param int $limit Limit.
	 * @return array<int,array<string,mixed>>
	 */
	public static function recent( int $limit = 50 ): array {
		$entries = Options::get_array( Options::LOG );
		return array_slice( array_reverse( $entries ), 0, $limit );
	}

	/**
	 * Recent errors only.
	 *
	 * @param int $limit Limit.
	 * @return array<int,array<string,mixed>>
	 */
	public static function recent_errors( int $limit = 10 ): array {
		$out = array();
		foreach ( self::recent( self::MAX_ENTRIES ) as $entry ) {
			if ( 'error' === $entry['level'] ) {
				$out[] = $entry;
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Clear the log.
	 */
	public static function clear(): void {
		Options::put( Options::LOG, array() );
	}

	/**
	 * Append an entry.
	 *
	 * @param string              $level   Level.
	 * @param string              $code    Code.
	 * @param string              $message Message.
	 * @param array<string,mixed> $context Context.
	 */
	private static function write( string $level, string $code, string $message, array $context ): void {
		$entries   = Options::get_array( Options::LOG );
		$entries[] = array(
			'time'    => time(),
			'level'   => $level,
			'code'    => Redactor::scrub_string( preg_replace( '/[^A-Za-z0-9_.\-]/', '', $code ), 64 ),
			'message' => Redactor::scrub_string( $message ),
			'context' => Redactor::redact( $context ),
		);
		if ( count( $entries ) > self::MAX_ENTRIES ) {
			$entries = array_slice( $entries, -self::MAX_ENTRIES );
		}
		Options::put( Options::LOG, $entries );
	}
}
