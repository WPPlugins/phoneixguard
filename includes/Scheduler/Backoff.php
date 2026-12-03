<?php
/**
 * Global exponential backoff with jitter, honouring Retry-After.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Scheduler;

use PhoneixRise\PhoneixGuard\Core\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Shared across transport so an outage pauses all non-heartbeat traffic.
 */
final class Backoff {

	const BASE = 60;
	const MAX  = 3600;

	/**
	 * Seconds to wait for a given consecutive failure count (without jitter).
	 *
	 * @param int $failures Consecutive failures (>=1).
	 */
	public static function delay_for( int $failures ): int {
		$failures = max( 1, min( 16, $failures ) );
		return (int) min( self::MAX, self::BASE * ( 2 ** ( $failures - 1 ) ) );
	}

	/**
	 * Register a failure.
	 *
	 * @param int $retry_after Server-requested delay.
	 * @return int Unix time when retries may resume.
	 */
	public static function fail( int $retry_after = 0 ): int {
		$state    = self::state();
		$failures = $state['failures'] + 1;
		$delay    = self::delay_for( $failures );
		$delay    = $delay + wp_rand( 0, (int) ( $delay / 4 ) );
		if ( $retry_after > $delay ) {
			$delay = min( 86400, $retry_after );
		}
		$until = time() + $delay;
		Options::put(
			Options::BACKOFF,
			array(
				'failures' => $failures,
				'until'    => $until,
			)
		);
		return $until;
	}

	/**
	 * Clear after success.
	 */
	public static function reset(): void {
		$state = self::state();
		if ( $state['failures'] > 0 || $state['until'] > 0 ) {
			Options::put(
				Options::BACKOFF,
				array(
					'failures' => 0,
					'until'    => 0,
				)
			);
		}
	}

	/**
	 * Whether traffic is currently paused.
	 */
	public static function active(): bool {
		return self::state()['until'] > time();
	}

	/**
	 * State.
	 *
	 * @return array{failures:int,until:int}
	 */
	public static function state(): array {
		$s = Options::get_array( Options::BACKOFF );
		return array(
			'failures' => isset( $s['failures'] ) ? (int) $s['failures'] : 0,
			'until'    => isset( $s['until'] ) ? (int) $s['until'] : 0,
		);
	}
}
