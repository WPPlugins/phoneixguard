<?php
/**
 * "Scheduled tasks are running late" notice, with step-by-step instructions for a
 * real cron job in a popup (ADR-0041 follow-up).
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Admin;

use PhoneixRise\PhoneixGuard\Scheduler\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Shown at the top of PhoneixGuard screens, the Dashboard and the Plugins screen
 * while the connector's scheduled tasks are overdue.
 */
final class CronNotice {

	const USER_META   = 'phoneixguard_cron_notice_hidden_until';
	const HIDE_FOR    = 7 * DAY_IN_SECONDS;
	const SCREENS     = array( 'dashboard', 'plugins' );
	const DIALOG_ID   = 'phoneixguard-cron-help';
	const ASSET_STYLE = 'admin/assets/css/cron-help.css';
	const ASSET_JS    = 'admin/assets/js/cron-help.js';

	/**
	 * Register hooks.
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( __CLASS__, 'render' ), 5 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Whether to show the notice on this screen for this user.
	 */
	public static function visible(): bool {
		if ( ! current_user_can( Admin::CAPABILITY ) || ! Scheduler::cron_health()['late'] ) {
			return false;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		if ( ! in_array( $id, self::SCREENS, true ) && false === strpos( $id, 'phoneixguard' ) ) {
			return false;
		}
		return (int) get_user_meta( get_current_user_id(), self::USER_META, true ) < time();
	}

	/**
	 * Popup script and style, only when the notice shows.
	 */
	public static function assets(): void {
		if ( ! self::visible() ) {
			return;
		}
		wp_enqueue_style( 'phoneixguard-cron-help', PHONEIXGUARD_URL . self::ASSET_STYLE, array(), Admin::asset_version( self::ASSET_STYLE ) );
		wp_enqueue_script( 'phoneixguard-cron-help', PHONEIXGUARD_URL . self::ASSET_JS, array(), Admin::asset_version( self::ASSET_JS ), true );
		wp_localize_script(
			'phoneixguard-cron-help',
			'phoneixguardCronHelp',
			array(
				'copied' => __( 'Copied', 'phoneixguard' ),
				'copy'   => __( 'Copy', 'phoneixguard' ),
			)
		);
	}

	/**
	 * Hide the notice for a week ("Remind me later").
	 */
	public static function hide(): void {
		update_user_meta( get_current_user_id(), self::USER_META, time() + self::HIDE_FOR );
	}

	/**
	 * The commands a cron job can run, for this site.
	 *
	 * @return array{url:string,wget:string,curl:string,php:string}
	 */
	public static function commands(): array {
		$url  = site_url( 'wp-cron.php?doing_wp_cron' );
		$root = rtrim( str_replace( '\\', '/', ABSPATH ), '/' );
		return array(
			'url'  => $url,
			'wget' => 'wget -q -O - "' . $url . '" >/dev/null 2>&1',
			'curl' => 'curl -s "' . $url . '" >/dev/null 2>&1',
			'php'  => 'cd "' . $root . '" && php -q wp-cron.php >/dev/null 2>&1',
		);
	}

	/**
	 * Notice + popup.
	 */
	public static function render(): void {
		if ( ! self::visible() ) {
			return;
		}
		$health  = Scheduler::cron_health();
		$minutes = (int) floor( $health['overdue_s'] / 60 );
		$cmd     = self::commands();
		?>
		<div class="notice notice-warning phoneixguard-cron-notice">
			<p>
				<strong><?php esc_html_e( 'PhoneixGuard: scheduled tasks on this site are running late.', 'phoneixguard' ); ?></strong>
				<?php
				/* translators: %d: minutes overdue. */
				echo esc_html( sprintf( _n( 'They are %d minute overdue.', 'They are %d minutes overdue.', $minutes, 'phoneixguard' ), $minutes ) );
				?>
				<?php esc_html_e( 'SiteWatcher heartbeats, daily reports, vulnerability checks and the performance self-test depend on them. A cron job on your hosting fixes this.', 'phoneixguard' ); ?>
			</p>
			<p>
				<button type="button" class="button button-primary" data-phoneixguard-open="<?php echo esc_attr( self::DIALOG_ID ); ?>"><?php esc_html_e( 'How to fix it', 'phoneixguard' ); ?></button>
				<?php Admin::form_open( 'hide_cron_notice', self::return_slug(), 'phoneixguard-inline-form' ); ?>
					<button type="submit" class="button button-link"><?php esc_html_e( 'Remind me in a week', 'phoneixguard' ); ?></button>
				</form>
			</p>
		</div>

		<dialog id="<?php echo esc_attr( self::DIALOG_ID ); ?>" class="phoneixguard-dialog" aria-labelledby="<?php echo esc_attr( self::DIALOG_ID ); ?>-title">
			<div class="phoneixguard-dialog__head">
				<h2 id="<?php echo esc_attr( self::DIALOG_ID ); ?>-title"><?php esc_html_e( 'Set up a real cron job for this site', 'phoneixguard' ); ?></h2>
				<button type="button" class="phoneixguard-dialog__close" data-phoneixguard-close aria-label="<?php esc_attr_e( 'Close', 'phoneixguard' ); ?>">&times;</button>
			</div>
			<div class="phoneixguard-dialog__body">
				<p><?php esc_html_e( 'WordPress runs scheduled tasks ("WP-Cron") only when someone opens a page and PHP runs. On sites with few visitors, or where a page cache (LiteSpeed, Cloudflare, a caching plugin) serves pages without PHP, tasks run late or not at all. A cron job on your hosting server calls WordPress every 15 minutes, so tasks always run on time.', 'phoneixguard' ); ?></p>
				<?php if ( $health['disabled'] ) : ?>
					<p class="phoneixguard-dialog__warn"><?php esc_html_e( 'DISABLE_WP_CRON is set in wp-config.php, so visits never run scheduled tasks on this site. A cron job is required.', 'phoneixguard' ); ?></p>
				<?php endif; ?>

				<h3><?php esc_html_e( '1. Copy the command for this site', 'phoneixguard' ); ?></h3>
				<?php self::copy_row( $cmd['wget'] ); ?>
				<p class="description"><?php esc_html_e( 'If your host has no wget, use one of these instead:', 'phoneixguard' ); ?></p>
				<?php self::copy_row( $cmd['curl'] ); ?>
				<?php self::copy_row( $cmd['php'] ); ?>

				<h3><?php esc_html_e( '2. Add it in your hosting control panel, to run every 15 minutes', 'phoneixguard' ); ?></h3>
				<details open>
					<summary><?php esc_html_e( 'cPanel', 'phoneixguard' ); ?></summary>
					<ol>
						<li><?php esc_html_e( 'Log in to cPanel and open Advanced → Cron Jobs.', 'phoneixguard' ); ?></li>
						<li><?php esc_html_e( 'Under "Add New Cron Job", choose Common Settings → "Once Per Fifteen Minutes (*/15 * * * *)".', 'phoneixguard' ); ?></li>
						<li><?php esc_html_e( 'Paste the command into "Command" and click "Add New Cron Job".', 'phoneixguard' ); ?></li>
					</ol>
				</details>
				<details>
					<summary><?php esc_html_e( 'Hostinger hPanel', 'phoneixguard' ); ?></summary>
					<ol>
						<li><?php esc_html_e( 'Open Websites → Manage for this site, then Advanced → Cron Jobs.', 'phoneixguard' ); ?></li>
						<li><?php esc_html_e( 'Choose "Custom", paste the command, and set it to run every 15 minutes (*/15 for minute, * for the rest).', 'phoneixguard' ); ?></li>
						<li><?php esc_html_e( 'Click Save.', 'phoneixguard' ); ?></li>
					</ol>
				</details>
				<details>
					<summary><?php esc_html_e( 'Plesk', 'phoneixguard' ); ?></summary>
					<ol>
						<li><?php esc_html_e( 'Open Websites & Domains → Scheduled Tasks (Cron jobs) → Add Task.', 'phoneixguard' ); ?></li>
						<li><?php esc_html_e( 'Task type: "Fetch a URL", and enter this URL:', 'phoneixguard' ); ?></li>
					</ol>
					<?php self::copy_row( $cmd['url'] ); ?>
					<ol start="3">
						<li><?php esc_html_e( 'Run: "Cron style" with */15 * * * *, then click OK.', 'phoneixguard' ); ?></li>
					</ol>
				</details>
				<details>
					<summary><?php esc_html_e( 'DirectAdmin', 'phoneixguard' ); ?></summary>
					<ol>
						<li><?php esc_html_e( 'Open Advanced Features → Cron Jobs.', 'phoneixguard' ); ?></li>
						<li><?php esc_html_e( 'Minute: */15; Hour, Day of Month, Month and Day of Week: *.', 'phoneixguard' ); ?></li>
						<li><?php esc_html_e( 'Paste the command and click Add.', 'phoneixguard' ); ?></li>
					</ol>
				</details>
				<details>
					<summary><?php esc_html_e( 'Server with SSH access', 'phoneixguard' ); ?></summary>
					<p><?php esc_html_e( 'Run "crontab -e" and add this line:', 'phoneixguard' ); ?></p>
					<?php self::copy_row( '*/15 * * * * ' . $cmd['wget'] ); ?>
				</details>
				<details>
					<summary><?php esc_html_e( 'No cron jobs in your hosting plan', 'phoneixguard' ); ?></summary>
					<p><?php esc_html_e( 'Use an online cron service (many are free) and have it open this URL every 15 minutes:', 'phoneixguard' ); ?></p>
					<?php self::copy_row( $cmd['url'] ); ?>
				</details>

				<h3><?php esc_html_e( '3. Optional: stop visitors from running scheduled tasks', 'phoneixguard' ); ?></h3>
				<p><?php esc_html_e( 'Once the cron job works, you can add this line to wp-config.php, above "That\'s all, stop editing!", so page views no longer start WP-Cron:', 'phoneixguard' ); ?></p>
				<?php self::copy_row( "define( 'DISABLE_WP_CRON', true );" ); ?>

				<h3><?php esc_html_e( '4. Check', 'phoneixguard' ); ?></h3>
				<p><?php esc_html_e( 'This notice disappears by itself once scheduled tasks run on time, usually within 15 minutes of adding the cron job.', 'phoneixguard' ); ?></p>
			</div>
			<div class="phoneixguard-dialog__foot">
				<button type="button" class="button button-primary" data-phoneixguard-close><?php esc_html_e( 'Done', 'phoneixguard' ); ?></button>
			</div>
		</dialog>
		<?php
	}

	/**
	 * A read-only value with a Copy button.
	 *
	 * @param string $value Text to copy.
	 */
	private static function copy_row( string $value ): void {
		?>
		<div class="phoneixguard-copy">
			<code><?php echo esc_html( $value ); ?></code>
			<button type="button" class="button" data-phoneixguard-copy="<?php echo esc_attr( $value ); ?>"><?php esc_html_e( 'Copy', 'phoneixguard' ); ?></button>
		</div>
		<?php
	}

	/**
	 * Where "Remind me in a week" returns to.
	 */
	private static function return_slug(): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		if ( false !== strpos( $id, 'phoneixguard' ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
			$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : 'phoneixguard';
			return array_key_exists( $page, Admin::pages() ) ? $page : 'phoneixguard';
		}
		return Actions::RETURN_DASHBOARD;
	}
}
