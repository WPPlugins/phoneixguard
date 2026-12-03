<?php
/**
 * Timer around one hook callback during the performance self-test (ADR-0041).
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Performance;

defined( 'ABSPATH' ) || exit;

/**
 * A hook callback with a timer around it. Invoked by WP_Hook exactly like the
 * original; the arguments and return value pass through unchanged.
 */
final class TimedCallback {

	/**
	 * The original callback.
	 *
	 * @var callable
	 */
	public $inner;

	/**
	 * Owner key, e.g. "plugin:slider".
	 *
	 * @var string
	 */
	public $owner;

	/**
	 * Wrap a callback.
	 *
	 * @param callable $inner Original callback.
	 * @param string   $owner Owner key.
	 */
	public function __construct( $inner, string $owner ) {
		$this->inner = $inner;
		$this->owner = $owner;
	}

	/**
	 * Run the callback inside the timer.
	 *
	 * @param mixed ...$args Hook arguments.
	 * @return mixed
	 */
	public function __invoke( ...$args ) {
		Profiler::enter( $this->owner );
		try {
			return call_user_func_array( $this->inner, $args );
		} finally {
			Profiler::leave();
		}
	}
}
