<?php
/**
 * Activation: defaults only. No network calls and no scans (master prompt §7A).
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Core;

use PhoneixRise\PhoneixGuard\Scheduler\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Activation hook.
 */
final class Activator {

	/**
	 * Activate.
	 */
	public static function activate(): void {
		add_option( Options::SETTINGS, Options::defaults(), '', true );
		add_option( Options::PSEUDONYM_KEY, bin2hex( random_bytes( 32 ) ), '', false );
		Upgrader::maybe_upgrade();
		// Re-activation of a still-paired install resumes schedules.
		Scheduler::ensure_scheduled();
	}
}
