<?php
/**
 * Settings and privacy disclosure.
 *
 * @package PhoneixRise\PhoneixGuard
 */

use PhoneixRise\PhoneixGuard\Admin\Admin;
use PhoneixRise\PhoneixGuard\Core\Environment;
use PhoneixRise\PhoneixGuard\Core\Options;

defined( 'ABSPATH' ) || exit;

$sw_s = Options::settings();
?>
<div class="sw-card sw-card--wide">
	<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-category" aria-hidden="true"></span><?php esc_html_e( 'Data categories', 'phoneixguard' ); ?></h2>
	<?php Admin::form_open( 'save_settings', 'phoneixguard-settings' ); ?>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><?php esc_html_e( 'Inventory', 'phoneixguard' ); ?></th>
				<td><label><input type="checkbox" name="collect_inventory" value="1" <?php checked( $sw_s['collect_inventory'] ); ?>> <?php esc_html_e( 'Send WordPress, PHP, plugin and theme versions (daily and after changes)', 'phoneixguard' ); ?></label></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Security posture', 'phoneixguard' ); ?></th>
				<td><label><input type="checkbox" name="collect_posture" value="1" <?php checked( $sw_s['collect_posture'] ); ?>> <?php esc_html_e( 'Send results of local configuration checks (daily and after changes)', 'phoneixguard' ); ?></label></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Events', 'phoneixguard' ); ?></th>
				<td><label><input type="checkbox" name="collect_events" value="1" <?php checked( $sw_s['collect_events'] ); ?>> <?php esc_html_e( 'Send administrative and security events', 'phoneixguard' ); ?></label></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Performance self-test', 'phoneixguard' ); ?></th>
				<td><label><input type="checkbox" name="performance_selftest" value="1" <?php checked( $sw_s['performance_selftest'] ); ?>> <?php esc_html_e( 'Measure what each plugin and the theme cost your home page, every six hours, and send the numbers', 'phoneixguard' ); ?></label>
				<p class="description"><?php esc_html_e( 'The connector requests your home page with a one-time code that switches measuring on for that request only; visitors are never measured. To time how long each plugin takes to load, it adds a small file to wp-content/mu-plugins that does nothing on other requests and is removed when you turn this off or deactivate the connector.', 'phoneixguard' ); ?></p>
				<?php
				$sw_perf = \PhoneixRise\PhoneixGuard\Performance\SelfTest::state();
				if ( $sw_perf['at'] > 0 ) :
					?>
					<p class="description">
					<?php
					/* translators: 1: time since the last self-test, 2: outcome code. */
					echo esc_html( sprintf( __( 'Last self-test: %1$s ago (%2$s).', 'phoneixguard' ), human_time_diff( $sw_perf['at'] ), str_replace( '_', ' ', $sw_perf['outcome'] ) ) );
					?>
					</p>
				<?php endif; ?>
				</td></tr>
			<tr><th scope="row"><?php esc_html_e( 'File integrity', 'phoneixguard' ); ?></th>
				<td><?php echo $sw_s['integrity_enabled'] ? esc_html__( 'Enabled', 'phoneixguard' ) : esc_html__( 'Disabled', 'phoneixguard' ); ?> — <a href="<?php echo esc_url( Admin::url( 'phoneixguard-integrity' ) ); ?>"><?php esc_html_e( 'Manage separately', 'phoneixguard' ); ?></a></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Diagnostics', 'phoneixguard' ); ?></th>
				<td><label><input type="checkbox" name="debug_logging" value="1" <?php checked( $sw_s['debug_logging'] ); ?>> <?php esc_html_e( 'Verbose local logging (redacted; stays on this site)', 'phoneixguard' ); ?></label></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Uninstall', 'phoneixguard' ); ?></th>
				<td><label><input type="checkbox" name="delete_data_on_uninstall" value="1" <?php checked( $sw_s['delete_data_on_uninstall'] ); ?>> <?php esc_html_e( 'Delete all PhoneixGuard settings and local data when the plugin is deleted', 'phoneixguard' ); ?></label>
				<p class="description"><?php esc_html_e( 'The connector credential is always deleted on uninstall.', 'phoneixguard' ); ?></p></td></tr>
		</table>
		<?php submit_button(); ?>
	</form>
</div>

<div class="sw-card sw-card--wide">
	<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-lock" aria-hidden="true"></span><?php esc_html_e( 'Privacy and data handling', 'phoneixguard' ); ?></h2>
	<h3><?php esc_html_e( 'What is sent, and where', 'phoneixguard' ); ?></h3>
	<p>
		<?php
		/* translators: %s: API host name. */
		echo esc_html( sprintf( __( 'Data is sent only to the SiteWatcher service (operated by PhoneixRise Interactive Pvt. Ltd.) at %s over HTTPS, signed with a credential unique to this installation. No third-party analytics or tracking are used.', 'phoneixguard' ), Environment::api_host() ) );
		?>
	</p>
	<ul class="ul-disc">
		<li><?php esc_html_e( 'Site URL, WordPress/PHP/connector versions and locale — to identify the site and its software.', 'phoneixguard' ); ?></li>
		<li><?php esc_html_e( 'Plugin and theme slugs, versions, active state and update availability — so SiteWatcher can match known vulnerabilities.', 'phoneixguard' ); ?></li>
		<li><?php esc_html_e( 'Security configuration check results — to report posture weaknesses.', 'phoneixguard' ); ?></li>
		<li><?php esc_html_e( 'Administrative events with pseudonymous user references — to detect unexpected changes.', 'phoneixguard' ); ?></li>
		<li><?php esc_html_e( 'If enabled: file paths, SHA-256 checksums, sizes and modification times — to detect file changes.', 'phoneixguard' ); ?></li>
		<li><?php esc_html_e( 'Heartbeat with connector health and queue counters — to detect outages.', 'phoneixguard' ); ?></li>
		<li><?php esc_html_e( 'If enabled: per-plugin timings, query and outgoing-request counts, and script/style sizes from a self-test of your home page — to show which plugins slow the site. No URLs, queries or page content are sent.', 'phoneixguard' ); ?></li>
	</ul>
	<h3><?php esc_html_e( 'What is never collected', 'phoneixguard' ); ?></h3>
	<p><?php esc_html_e( 'Passwords, authentication cookies or tokens, wp-config.php contents, database credentials or contents, post/page content, media files, file contents, customer, order, patient or payment data, user names or email addresses, login IP addresses and failed-login attempts.', 'phoneixguard' ); ?></p>
	<h3><?php esc_html_e( 'Disconnecting and deletion', 'phoneixguard' ); ?></h3>
	<p><?php esc_html_e( 'Use Connection → Disconnect to stop monitoring and delete the local credential. Monitoring history held by SiteWatcher is retained according to your SiteWatcher account\'s retention policy; manage or delete it, and revoke connectors, from the SiteWatcher dashboard. Deleting this plugin removes its local data as configured above.', 'phoneixguard' ); ?></p>
</div>
