<?php
/**
 * WP-Cron registration with jitter and safe callbacks (SW-CON-WP-04 §7).
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Scheduler;

use PhoneixRise\PhoneixGuard\Admin\CloudMessages;
use PhoneixRise\PhoneixGuard\Connector\Connection;
use PhoneixRise\PhoneixGuard\Connector\Heartbeat;
use PhoneixRise\PhoneixGuard\Connector\Sync;
use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Integrity\Scanner;
use PhoneixRise\PhoneixGuard\Performance\SelfTest;
use PhoneixRise\PhoneixGuard\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron is traffic dependent; the cloud detects missed heartbeats. A real
 * cron job hitting wp-cron.php is recommended for low-traffic sites.
 */
final class Scheduler {

	const HOOK_HEARTBEAT = 'phoneixguard_heartbeat';
	const HOOK_DAILY     = 'phoneixguard_daily';
	const HOOK_FLUSH     = 'phoneixguard_flush';
	const HOOK_RESYNC    = 'phoneixguard_resync';
	const HOOK_INTEGRITY = 'phoneixguard_integrity_scheduled';
	const HOOK_INT_STEP  = 'phoneixguard_integrity_step';
	/** Legacy hook from earlier builds; still cleared on upgrade/uninstall. */
	const HOOK_REVOCATION = 'phoneixguard_revocation_retry';
	const INTERVAL_NAME   = 'phoneixguard_heartbeat_interval';
	const HOOK_PERF       = 'phoneixguard_performance_selftest';
	const PERF_INTERVAL   = 'phoneixguard_six_hours';
	const CRON_LATE_AFTER = 1800; // A task this overdue means WP-Cron isn't running on its own.

	/**
	 * Seconds of integrity scanning per WP-Cron run. Cron runs in a background
	 * request, so several bounded steps can run back to back; on quiet sites
	 * cron may only run every few minutes.
	 */
	const CRON_SCAN_BUDGET = 15;
	/** Seconds between cron-driven integrity runs while a scan is running. */
	const INT_STEP_DELAY = 10;

	/**
	 * Register hooks.
	 */
	public static function register(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- interval is >= 300s.
		add_action( self::HOOK_HEARTBEAT, self::safe( array( __CLASS__, 'run_heartbeat' ) ) );
		add_action( self::HOOK_DAILY, self::safe( array( Sync::class, 'daily' ) ) );
		add_action( self::HOOK_FLUSH, self::safe( array( __CLASS__, 'run_flush' ) ) );
		add_action( self::HOOK_RESYNC, self::safe( array( __CLASS__, 'run_resync' ) ) );
		add_action( self::HOOK_INTEGRITY, self::safe( array( __CLASS__, 'run_scheduled_integrity' ) ) );
		add_action( self::HOOK_INT_STEP, self::safe( array( __CLASS__, 'run_integrity_step' ) ) );
		add_action( self::HOOK_PERF, self::safe( array( SelfTest::class, 'run' ) ) );
	}

	/**
	 * Wrap a callback so a failure never surfaces as a fatal error.
	 *
	 * @param callable $callback Callback.
	 */
	private static function safe( callable $callback ): callable {
		return static function () use ( $callback ) {
			try {
				call_user_func( $callback );
			} catch ( \Throwable $e ) {
				Logger::error( 'cron_exception', 'Scheduled task failed: ' . get_class( $e ) );
			}
		};
	}

	/**
	 * Custom heartbeat interval.
	 *
	 * @param array<string,array<string,mixed>> $schedules Schedules.
	 * @return array<string,array<string,mixed>>
	 */
	public static function schedules( $schedules ) {
		$conn                             = Connection::get();
		$schedules[ self::INTERVAL_NAME ] = array(
			'interval' => max( 300, (int) $conn['heartbeat_interval'] ),
			'display'  => __( 'SiteWatcher heartbeat', 'phoneixguard' ),
		);
		$schedules[ self::PERF_INTERVAL ] = array(
			'interval' => 6 * HOUR_IN_SECONDS,
			'display'  => __( 'SiteWatcher performance self-test', 'phoneixguard' ),
		);
		return $schedules;
	}

	/**
	 * Make sure recurring jobs exist when connected and are cleared otherwise.
	 */
	public static function ensure_scheduled(): void {
		if ( ! Connection::is_paired() ) {
			self::clear_recurring();
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK_HEARTBEAT ) ) {
			wp_schedule_event( time() + wp_rand( 30, 300 ), self::INTERVAL_NAME, self::HOOK_HEARTBEAT );
		}
		if ( ! wp_next_scheduled( self::HOOK_DAILY ) ) {
			wp_schedule_event( time() + wp_rand( 600, 3600 ), 'daily', self::HOOK_DAILY );
		}
		$integrity_on = Options::setting( 'integrity_enabled' ) && 'weekly' === Options::setting( 'integrity_schedule' );
		$next         = wp_next_scheduled( self::HOOK_INTEGRITY );
		if ( $integrity_on && ! $next ) {
			wp_schedule_event( time() + WEEK_IN_SECONDS + wp_rand( 0, 6 * HOUR_IN_SECONDS ), 'weekly', self::HOOK_INTEGRITY );
		} elseif ( ! $integrity_on && $next ) {
			wp_clear_scheduled_hook( self::HOOK_INTEGRITY );
		}
		self::ensure_performance();
	}

	/**
	 * Whether WP-Cron runs this plugin's tasks on time. WordPress runs scheduled tasks
	 * only when the site gets a PHP request; on sites with few visitors or full-page
	 * caching (LiteSpeed, Cloudflare) they run late or not at all, and heartbeats,
	 * reports and the performance self-test stop.
	 *
	 * @return array{late:bool,overdue_s:int,disabled:bool}
	 */
	public static function cron_health(): array {
		$out = array(
			'late'      => false,
			'overdue_s' => 0,
			'disabled'  => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
		);
		if ( ! Connection::is_paired() ) {
			return $out;
		}
		$now = time();
		foreach ( array( self::HOOK_HEARTBEAT, self::HOOK_DAILY, self::HOOK_PERF ) as $hook ) {
			$next = wp_next_scheduled( $hook );
			if ( $next && $now - (int) $next > $out['overdue_s'] ) {
				$out['overdue_s'] = $now - (int) $next;
			}
		}
		$out['late'] = $out['overdue_s'] >= self::CRON_LATE_AFTER;
		return $out;
	}

	/**
	 * The performance self-test runs every six hours while allowed (ADR-0041); the
	 * first run comes a few minutes after it is switched on.
	 */
	public static function ensure_performance(): void {
		$on   = Connection::is_paired() && SelfTest::enabled();
		$next = wp_next_scheduled( self::HOOK_PERF );
		if ( $on && ! $next ) {
			wp_schedule_event( time() + wp_rand( 300, 900 ), self::PERF_INTERVAL, self::HOOK_PERF );
		} elseif ( ! $on && $next ) {
			wp_clear_scheduled_hook( self::HOOK_PERF );
		}
	}

	/**
	 * Re-register heartbeat after an interval change.
	 */
	public static function reschedule_heartbeat(): void {
		wp_clear_scheduled_hook( self::HOOK_HEARTBEAT );
		self::ensure_scheduled();
	}

	/**
	 * Debounced background queue flush.
	 *
	 * @param int $delay Seconds.
	 */
	public static function schedule_flush( int $delay = 60 ): void {
		if ( ! wp_next_scheduled( self::HOOK_FLUSH ) ) {
			wp_schedule_single_event( time() + $delay, self::HOOK_FLUSH );
		}
	}

	/**
	 * Debounced inventory/posture refresh after a relevant change.
	 */
	public static function schedule_resync(): void {
		if ( Connection::is_paired() && ! wp_next_scheduled( self::HOOK_RESYNC ) ) {
			wp_schedule_single_event( time() + 120, self::HOOK_RESYNC );
		}
	}

	/**
	 * Next integrity step.
	 *
	 * @param int $delay Seconds.
	 */
	public static function schedule_integrity_step( int $delay = 30 ): void {
		if ( ! wp_next_scheduled( self::HOOK_INT_STEP ) ) {
			wp_schedule_single_event( time() + $delay, self::HOOK_INT_STEP );
		}
	}

	/**
	 * Heartbeat job.
	 */
	public static function run_heartbeat(): void {
		Heartbeat::send();
		Heartbeat::acknowledge_rotation();
		CloudMessages::refresh(); // At most hourly (the cache decides).
		Sync::flush();
	}

	/**
	 * Flush job.
	 */
	public static function run_flush(): void {
		$result = Sync::flush();
		if ( $result['failed'] > 0 ) {
			$state = Backoff::state();
			self::schedule_flush( max( 60, $state['until'] - time() ) );
		}
	}

	/**
	 * Resync job.
	 */
	public static function run_resync(): void {
		if ( ! Connection::is_paired() ) {
			return;
		}
		Sync::queue_inventory();
		Sync::queue_posture();
		Sync::flush();
	}

	/**
	 * Weekly integrity comparison.
	 */
	public static function run_scheduled_integrity(): void {
		$result = Scanner::start();
		if ( $result['ok'] ) {
			self::run_integrity_step();
		}
	}

	/**
	 * Integrity continuation: run bounded steps until the budget is used,
	 * the scan finishes, sending backs off, or no progress is made (another
	 * request holds the scan lock).
	 *
	 * @param float $total_budget Seconds of scanning for this request.
	 */
	public static function run_integrity_step( float $total_budget = self::CRON_SCAN_BUDGET ): void {
		$deadline = microtime( true ) + $total_budget;
		do {
			$before = self::scan_fingerprint( Scanner::state() );
			$state  = Scanner::step( min( (float) Scanner::STEP_BUDGET_SECONDS, max( 1.0, $deadline - microtime( true ) ) ) );
			$moved  = self::scan_fingerprint( $state ) !== $before;
		} while ( $moved && 'running' === $state['status'] && ! Backoff::active() && ( $deadline - microtime( true ) ) >= 1 );

		if ( 'running' === $state['status'] ) {
			$backoff = Backoff::state();
			self::schedule_integrity_step( Backoff::active() ? max( 60, $backoff['until'] - time() ) : self::INT_STEP_DELAY );
		} elseif ( 'completed' === $state['status'] ) {
			self::ensure_scheduled();
		}
	}

	/**
	 * Cheap progress marker for a scan state.
	 *
	 * @param array<string,mixed> $state Scanner state.
	 */
	private static function scan_fingerprint( array $state ): string {
		return md5(
			(string) wp_json_encode(
				array(
					$state['status'] ?? '',
					$state['phase'] ?? '',
					$state['counts']['files_seen'] ?? 0,
					$state['sequence'] ?? 0,
					is_array( $state['outbox'] ?? null ) ? count( $state['outbox'] ) : 0,
					$state['cur'] ?? null,
					$state['del_bucket'] ?? 0,
				)
			)
		);
	}

	/**
	 * Clear recurring hooks only.
	 */
	public static function clear_recurring(): void {
		foreach ( array( self::HOOK_HEARTBEAT, self::HOOK_DAILY, self::HOOK_INTEGRITY, self::HOOK_PERF ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/**
	 * Clear every plugin-owned hook.
	 */
	public static function clear_all(): void {
		foreach ( self::hooks() as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/**
	 * All hooks.
	 *
	 * @return string[]
	 */
	public static function hooks(): array {
		return array( self::HOOK_HEARTBEAT, self::HOOK_DAILY, self::HOOK_FLUSH, self::HOOK_RESYNC, self::HOOK_INTEGRITY, self::HOOK_INT_STEP, self::HOOK_REVOCATION, self::HOOK_PERF );
	}

	/**
	 * Next run times for diagnostics.
	 *
	 * @return array<string,int>
	 */
	public static function next_runs(): array {
		$out = array();
		foreach ( self::hooks() as $hook ) {
			$out[ $hook ] = (int) wp_next_scheduled( $hook );
		}
		return $out;
	}
}
