<?php
/**
 * Handlers for admin-post.php. Every mutation: capability check + nonce + sanitisation.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Admin;

use PhoneixRise\PhoneixGuard\Connector\Connection;
use PhoneixRise\PhoneixGuard\Connector\Heartbeat;
use PhoneixRise\PhoneixGuard\Connector\Pairing;
use PhoneixRise\PhoneixGuard\Connector\Sync;
use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Integrity\PathGuard;
use PhoneixRise\PhoneixGuard\Integrity\Scanner;
use PhoneixRise\PhoneixGuard\Monitoring\Diagnostics;
use PhoneixRise\PhoneixGuard\Scheduler\Scheduler;
use PhoneixRise\PhoneixGuard\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Handlers are registered only for logged-in users (admin_post_*), never nopriv.
 */
final class Actions {

	/** Nonce action and wp_ajax_ suffix for the integrity continuation. */
	const AJAX_INTEGRITY = 'phoneixguard_integrity_continue';

	/** Return target meaning "back to the WordPress Dashboard". */
	const RETURN_DASHBOARD = 'wp-dashboard';

	/**
	 * Action => handler method.
	 *
	 * @return array<string,string>
	 */
	public static function map(): array {
		return array(
			'pair'               => 'pair',
			'disconnect'         => 'disconnect',
			'test_connection'    => 'test_connection',
			'sync_now'           => 'sync_now',
			'save_settings'      => 'save_settings',
			'run_posture'        => 'run_posture',
			'integrity_consent'  => 'integrity_consent',
			'integrity_settings' => 'integrity_settings',
			'save_verification'  => 'save_verification',
			'integrity_scan'     => 'integrity_scan',
			'integrity_cancel'   => 'integrity_cancel',
			'diag_download'      => 'diag_download',
			'diag_send'          => 'diag_send',
			'clear_log'          => 'clear_log',
			'dismiss_message'    => 'dismiss_message',
			'refresh_messages'   => 'refresh_messages',
			'run_selftest'       => 'run_selftest',
			'refresh_vulns'      => 'refresh_vulns',
			'hide_cron_notice'   => 'hide_cron_notice',
		);
	}

	/**
	 * Register handlers.
	 */
	public static function register(): void {
		add_action( 'wp_ajax_' . self::AJAX_INTEGRITY, array( __CLASS__, 'ajax_integrity_continue' ) );
		foreach ( self::map() as $action => $method ) {
			add_action(
				'admin_post_phoneixguard_' . $action,
				static function () use ( $action, $method ) {
					Actions::guard( $action );
					try {
						call_user_func( array( Actions::class, $method ) );
					} catch ( \Throwable $e ) {
						Logger::error( 'admin_action_failed', 'Admin action failed: ' . $action . ' (' . get_class( $e ) . ')' );
						Notices::push( 'error', __( 'The action could not be completed. See Diagnostics for details.', 'phoneixguard' ) );
					}
					Actions::redirect();
				}
			);
		}
	}

	/**
	 * Logged-in only (wp_ajax_, never nopriv): while an administrator keeps
	 * the Integrity screen open, it calls this to run the next bounded scan
	 * step and get progress, so the scan does not wait for WP-Cron traffic.
	 */
	public static function ajax_integrity_continue(): void {
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( self::AJAX_INTEGRITY, 'nonce' );
		if ( 'running' === Scanner::state()['status'] ) {
			Scheduler::run_integrity_step( Scanner::STEP_BUDGET_SECONDS );
		}
		wp_send_json_success( Admin::scan_live( Scanner::progress() ) );
	}

	/**
	 * Capability + nonce gate. Dies on failure.
	 *
	 * @param string $action Action.
	 */
	public static function guard( string $action ): void {
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'phoneixguard' ), 403 );
		}
		check_admin_referer( 'phoneixguard_' . $action );
	}

	/**
	 * Redirect back to an allowlisted plugin page.
	 */
	public static function redirect(): void {
		$slug = isset( $_POST['phoneixguard_return'] ) ? sanitize_key( wp_unslash( $_POST['phoneixguard_return'] ) ) : 'phoneixguard'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		if ( self::RETURN_DASHBOARD === $slug ) {
			wp_safe_redirect( admin_url( 'index.php' ) );
			exit;
		}
		if ( ! array_key_exists( $slug, Admin::pages() ) ) {
			$slug = 'phoneixguard';
		}
		wp_safe_redirect( Admin::url( $slug ) );
		exit;
	}

	/**
	 * Checkbox helper.
	 *
	 * @param string $key Field.
	 */
	private static function checked( string $key ): bool {
		return ! empty( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
	}

	/**
	 * Pair with a challenge.
	 */
	public static function pair(): void {
		$challenge = isset( $_POST['challenge'] ) ? sanitize_text_field( wp_unslash( $_POST['challenge'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$result    = Pairing::pair( $challenge );
		Notices::push( $result['ok'] ? 'success' : 'error', $result['message'] );
	}

	/**
	 * Disconnect (requires explicit confirmation checkbox).
	 */
	public static function disconnect(): void {
		if ( ! self::checked( 'confirm_disconnect' ) ) {
			Notices::push( 'warning', __( 'Tick the confirmation box to disconnect.', 'phoneixguard' ) );
			return;
		}
		$result = Pairing::disconnect( 'user' );
		Notices::push( $result['pending'] ? 'warning' : 'success', $result['message'] );
	}

	/**
	 * Connectivity test = heartbeat now.
	 */
	public static function test_connection(): void {
		$response = Heartbeat::send();
		if ( $response->is_success() ) {
			Notices::push( 'success', __( 'Connection test succeeded: SiteWatcher accepted a signed heartbeat.', 'phoneixguard' ) );
		} else {
			Notices::push( 'error', __( 'Connection test failed:', 'phoneixguard' ) . ' ' . $response->message() );
		}
	}

	/**
	 * Manual sync.
	 */
	public static function sync_now(): void {
		if ( ! Connection::is_paired() ) {
			Notices::push( 'error', __( 'Connect to SiteWatcher first.', 'phoneixguard' ) );
			return;
		}
		$r = Sync::sync_now();
		/* translators: 1: delivered count, 2: pending count. */
		$msg = sprintf( __( 'Synchronisation finished: %1$d item(s) delivered, %2$d still pending.', 'phoneixguard' ), $r['sent'], \PhoneixRise\PhoneixGuard\Storage\Queue::count() );
		Notices::push( $r['heartbeat'] && 0 === $r['failed'] ? 'success' : 'warning', $msg );
	}

	/**
	 * General settings.
	 */
	public static function save_settings(): void {
		Options::update_settings(
			array(
				'collect_inventory'        => self::checked( 'collect_inventory' ),
				'collect_posture'          => self::checked( 'collect_posture' ),
				'collect_events'           => self::checked( 'collect_events' ),
				'performance_selftest'     => self::checked( 'performance_selftest' ),
				'debug_logging'            => self::checked( 'debug_logging' ),
				'delete_data_on_uninstall' => self::checked( 'delete_data_on_uninstall' ),
			)
		);
		if ( ! \PhoneixRise\PhoneixGuard\Performance\SelfTest::enabled() ) {
			\PhoneixRise\PhoneixGuard\Performance\SelfTest::cleanup(); // Removes the must-use loader.
		}
		\PhoneixRise\PhoneixGuard\Scheduler\Scheduler::ensure_performance();
		self::declare_consent();
		Notices::push( 'success', __( 'Settings saved.', 'phoneixguard' ) );
	}

	/**
	 * Hide a SiteWatcher dashboard message for the current user (ADR-0008).
	 */
	public static function dismiss_message(): void {
		$id = isset( $_POST['message_id'] ) ? sanitize_key( wp_unslash( $_POST['message_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		CloudMessages::dismiss( $id );
	}

	/**
	 * "Check for messages now": fetch SiteWatcher messages without waiting for
	 * the hourly cache to expire.
	 */
	public static function refresh_messages(): void {
		if ( ! Connection::is_connected() ) {
			Notices::push( 'error', __( 'Connect to SiteWatcher first.', 'phoneixguard' ) );
			return;
		}
		if ( ! CloudMessages::refresh( true ) ) {
			Notices::push( 'error', __( 'Could not check for messages. See Diagnostics for details.', 'phoneixguard' ) );
			return;
		}
		/* translators: %d: number of messages now shown. */
		Notices::push( 'success', sprintf( __( 'Checked SiteWatcher for messages. Messages to show: %d', 'phoneixguard' ), count( CloudMessages::visible() ) ) );
	}

	/**
	 * Performance screen: run the self-test now (ADR-0041).
	 */
	public static function run_selftest(): void {
		if ( ! Connection::is_connected() ) {
			Notices::push( 'error', __( 'Connect to SiteWatcher first.', 'phoneixguard' ) );
			return;
		}
		if ( ! \PhoneixRise\PhoneixGuard\Performance\SelfTest::enabled() ) {
			Notices::push( 'error', __( 'The performance self-test is turned off in Settings.', 'phoneixguard' ) );
			return;
		}
		$outcome = \PhoneixRise\PhoneixGuard\Performance\SelfTest::run();
		if ( 'sent' === $outcome ) {
			Notices::push( 'success', __( 'Self-test finished and sent to SiteWatcher.', 'phoneixguard' ) );
			return;
		}
		$why = array(
			'loopback_failed' => __( 'This site could not request its own home page (loopback request failed). Your host or a security plugin may block it.', 'phoneixguard' ),
			'redirected'      => __( 'The home page redirects to another site, so it could not be measured.', 'phoneixguard' ),
			'not_measured'    => __( 'The home page was served from a cache, so nothing could be measured. Exclude the query argument phoneixguard_perf from your page cache.', 'phoneixguard' ),
			'send_failed'     => __( 'The self-test ran but could not be sent to SiteWatcher. It will be retried later.', 'phoneixguard' ),
			'busy'            => __( 'A self-test is already running.', 'phoneixguard' ),
		);
		Notices::push( 'warning', isset( $why[ $outcome ] ) ? $why[ $outcome ] : __( 'The self-test could not run. See Diagnostics for details.', 'phoneixguard' ) );
	}

	/**
	 * Cron notice: "Remind me in a week".
	 */
	public static function hide_cron_notice(): void {
		CronNotice::hide();
	}

	/**
	 * Security screen: fetch the latest vulnerability findings now (ADR-0041).
	 */
	public static function refresh_vulns(): void {
		if ( ! Connection::is_connected() ) {
			Notices::push( 'error', __( 'Connect to SiteWatcher first.', 'phoneixguard' ) );
			return;
		}
		if ( ! \PhoneixRise\PhoneixGuard\Security\Vulnerabilities::refresh( true ) ) {
			Notices::push( 'error', __( 'Could not reach SiteWatcher. See Diagnostics for details.', 'phoneixguard' ) );
			return;
		}
		Notices::push( 'success', __( 'Vulnerability list updated from SiteWatcher.', 'phoneixguard' ) );
	}

	/**
	 * Re-declare capabilities/consent to SiteWatcher after a consent change.
	 */
	private static function declare_consent(): void {
		if ( Connection::is_paired() ) {
			Heartbeat::send();
		}
	}

	/**
	 * Save the SiteWatcher HTML-meta ownership verification token.
	 */
	public static function save_verification(): void {
		$raw   = isset( $_POST['verification_token'] ) ? wp_unslash( (string) $_POST['verification_token'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified in guard(); strictly validated by Verification::parse().
		$token = \PhoneixRise\PhoneixGuard\Connector\Verification::parse( $raw );
		if ( null === $token ) {
			Notices::push( 'error', __( 'That does not look like a SiteWatcher verification token. Paste the token or the whole meta tag from the SiteWatcher verification screen.', 'phoneixguard' ) );
			return;
		}
		Options::update_settings( array( 'verification_token' => $token ) );
		Notices::push(
			'success',
			'' === $token
				? __( 'Verification tag removed.', 'phoneixguard' )
				: __( 'Verification tag added to your home page. Clear any page cache, then select Verify in SiteWatcher.', 'phoneixguard' )
		);
	}

	/**
	 * Run local posture checks and queue them.
	 */
	public static function run_posture(): void {
		if ( ! Options::setting( 'collect_posture' ) ) {
			Notices::push( 'warning', __( 'Security posture collection is disabled in Settings.', 'phoneixguard' ) );
			return;
		}
		Sync::queue_posture();
		if ( Connection::is_connected() ) {
			Sync::flush();
		}
		Notices::push( 'success', __( 'Security checks completed.', 'phoneixguard' ) );
	}

	/**
	 * Enable/disable integrity monitoring (separate, revocable consent).
	 */
	public static function integrity_consent(): void {
		$enable = isset( $_POST['enable'] ) && '1' === $_POST['enable']; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		if ( $enable ) {
			if ( ! self::checked( 'consent' ) ) {
				Notices::push( 'warning', __( 'Please confirm that you consent to file integrity monitoring.', 'phoneixguard' ) );
				return;
			}
			Options::update_settings(
				array(
					'integrity_enabled'    => true,
					'integrity_consent_at' => time(),
				)
			);
			Logger::info( 'integrity_consent', 'File integrity monitoring enabled by administrator' );
			Notices::push( 'success', __( 'File integrity monitoring enabled. Run the first scan: SiteWatcher uses it as the baseline.', 'phoneixguard' ) );
		} else {
			Scanner::cancel_and_clear();
			Options::update_settings(
				array(
					'integrity_enabled'    => false,
					'integrity_consent_at' => 0,
				)
			);
			Logger::info( 'integrity_consent_withdrawn', 'File integrity monitoring disabled; local scan data deleted' );
			Notices::push( 'success', __( 'File integrity monitoring disabled and local scan data deleted. SiteWatcher stops accepting integrity data from this site.', 'phoneixguard' ) );
		}
		self::declare_consent();
		Scheduler::ensure_scheduled();
	}

	/**
	 * Integrity scope.
	 */
	public static function integrity_settings(): void {
		$raw   = isset( $_POST['exclusions'] ) ? sanitize_textarea_field( wp_unslash( $_POST['exclusions'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$lines = array_slice( preg_split( '/\r\n|\r|\n/', $raw ), 0, 50 );
		$clean = array();
		foreach ( $lines as $line ) {
			$prefix = PathGuard::clean_exclusion( (string) $line );
			if ( '' !== $prefix ) {
				$clean[] = $prefix;
			}
		}
		$max_kb   = isset( $_POST['max_file_kb'] ) ? absint( $_POST['max_file_kb'] ) : 2048; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$schedule = isset( $_POST['schedule'] ) && 'manual' === $_POST['schedule'] ? 'manual' : 'weekly'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		Options::update_settings(
			array(
				'integrity_exclusions'   => array_values( array_unique( $clean ) ),
				'integrity_max_file_kb'  => max( 64, min( 10240, $max_kb ) ),
				'integrity_uploads_exec' => self::checked( 'uploads_exec' ),
				'integrity_schedule'     => $schedule,
				'database_watch'         => self::checked( 'database_watch' ),
			)
		);
		self::declare_consent();
		Logger::info(
			'integrity_scope_changed',
			'Integrity scope updated',
			array(
				'exclusions' => count( $clean ),
				'schedule'   => $schedule,
			)
		);
		Scheduler::ensure_scheduled();
		Notices::push( 'success', __( 'Integrity scope saved. Changes apply to the next scan; files newly excluded are reported as skipped, not deleted.', 'phoneixguard' ) );
	}

	/**
	 * Start a scan and run the first bounded step inline.
	 */
	public static function integrity_scan(): void {
		$result = Scanner::start();
		if ( $result['ok'] ) {
			Scheduler::run_integrity_step( Scanner::STEP_BUDGET_SECONDS );
		}
		Notices::push( $result['ok'] ? 'success' : 'error', $result['message'] );
	}

	/**
	 * Cancel scan.
	 */
	public static function integrity_cancel(): void {
		Scanner::cancel();
		wp_clear_scheduled_hook( Scheduler::HOOK_INT_STEP );
		Notices::push( 'success', __( 'Scan cancelled.', 'phoneixguard' ) );
	}

	/**
	 * Download sanitised diagnostics.
	 */
	public static function diag_download(): void {
		$json = Diagnostics::json();
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="phoneixguard-diagnostics-' . gmdate( 'Ymd-His' ) . '.json"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download, redacted.
		exit;
	}

	/**
	 * Send diagnostics to SiteWatcher support (user-initiated).
	 */
	public static function diag_send(): void {
		$response = Diagnostics::send();
		if ( $response->is_success() ) {
			Notices::push( 'success', __( 'Diagnostic report sent to SiteWatcher.', 'phoneixguard' ) );
		} else {
			Notices::push( 'error', __( 'Diagnostic report could not be sent:', 'phoneixguard' ) . ' ' . $response->message() );
		}
	}

	/**
	 * Clear local log.
	 */
	public static function clear_log(): void {
		Logger::clear();
		Notices::push( 'success', __( 'Local log cleared.', 'phoneixguard' ) );
	}
}
