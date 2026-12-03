<?php
/**
 * Deactivation: stop scheduled tasks, preserve configuration and credential.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Core;

use PhoneixRise\PhoneixGuard\Scheduler\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Deactivation hook. The cloud will mark the connector stale after missed heartbeats.
 */
final class Deactivator {

	/**
	 * Deactivate.
	 */
	public static function deactivate(): void {
		Scheduler::clear_all();
		\PhoneixRise\PhoneixGuard\Performance\SelfTest::cleanup(); // The must-use loader goes too.
		foreach ( Lock::names() as $lock ) {
			Lock::release( $lock );
		}
	}
}
