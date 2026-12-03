<?php
/**
 * Plugin bootstrap and hook wiring.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Core;

use PhoneixRise\PhoneixGuard\Admin\Actions;
use PhoneixRise\PhoneixGuard\Admin\Admin;
use PhoneixRise\PhoneixGuard\Connector\Verification;
use PhoneixRise\PhoneixGuard\Events\EventHooks;
use PhoneixRise\PhoneixGuard\Scheduler\Scheduler;
use PhoneixRise\PhoneixGuard\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Front-end cost: a handful of add_action() calls; no queries, no network.
 */
final class Plugin {

	/**
	 * Boot once on plugins_loaded.
	 */
	public static function boot(): void {
		static $booted = false;
		if ( $booted ) {
			return;
		}
		$booted = true;

		try {
			Upgrader::maybe_upgrade();
			Scheduler::register();
			EventHooks::register();
			Verification::register();

			if ( is_admin() || wp_doing_cron() ) {
				add_action( 'init', array( Scheduler::class, 'ensure_scheduled' ), 20 );
			}
			if ( is_admin() ) {
				Privacy::register();
				Admin::register();
				\PhoneixRise\PhoneixGuard\Admin\CronNotice::register();
				Actions::register();
			}
		} catch ( \Throwable $e ) {
			// Never break the site because of the connector.
			if ( class_exists( Logger::class ) ) {
				Logger::error( 'boot_failed', 'Connector failed to initialise: ' . get_class( $e ) );
			}
		}
	}
}
