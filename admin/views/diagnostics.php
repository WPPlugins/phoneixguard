<?php
/**
 * Diagnostics screen.
 *
 * @package PhoneixRise\PhoneixGuard
 */

use PhoneixRise\PhoneixGuard\Admin\Admin;
use PhoneixRise\PhoneixGuard\Connector\Connection;
use PhoneixRise\PhoneixGuard\Core\Compatibility;
use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Scheduler\Backoff;
use PhoneixRise\PhoneixGuard\Storage\Queue;
use PhoneixRise\PhoneixGuard\Support\Logger;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

$sw_conn    = Connection::get();
$sw_backoff = Backoff::state();
$sw_return  = 'phoneixguard-diagnostics';
?>
<div class="sw-grid">
	<div class="sw-card">
		<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-admin-plugins" aria-hidden="true"></span><?php esc_html_e( 'Connector', 'phoneixguard' ); ?></h2>
		<dl class="sw-dl">
			<dt><?php esc_html_e( 'Status', 'phoneixguard' ); ?></dt><dd><?php echo esc_html( Connection::label( $sw_conn['status'] ) ); ?></dd>
			<dt><?php esc_html_e( 'Version', 'phoneixguard' ); ?></dt><dd><?php echo esc_html( PHONEIXGUARD_VERSION ); ?></dd>
			<dt><?php esc_html_e( 'Last heartbeat', 'phoneixguard' ); ?></dt><dd><?php echo esc_html( Util::human_time( (int) $sw_conn['last_heartbeat'] ) ); ?></dd>
			<dt><?php esc_html_e( 'Last inventory sync', 'phoneixguard' ); ?></dt><dd><?php echo esc_html( Util::human_time( (int) $sw_conn['last_inventory'] ) ); ?></dd>
			<dt><?php esc_html_e( 'Last security scan sync', 'phoneixguard' ); ?></dt><dd><?php echo esc_html( Util::human_time( (int) $sw_conn['last_posture'] ) ); ?></dd>
			<dt><?php esc_html_e( 'Last integrity sync', 'phoneixguard' ); ?></dt><dd><?php echo esc_html( Util::human_time( (int) $sw_conn['last_integrity'] ) ); ?></dd>
		</dl>
	</div>
	<div class="sw-card">
		<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-database" aria-hidden="true"></span><?php esc_html_e( 'Queue', 'phoneixguard' ); ?></h2>
		<dl class="sw-dl">
			<dt><?php esc_html_e( 'Pending items', 'phoneixguard' ); ?></dt><dd><?php echo esc_html( Queue::count() . ' (' . size_format( Queue::bytes() ) . ')' ); ?></dd>
			<dt><?php esc_html_e( 'Dropped / expired / rejected', 'phoneixguard' ); ?></dt><dd><?php echo esc_html( Options::stat( 'dropped_items' ) . ' / ' . Options::stat( 'expired_items' ) . ' / ' . Options::stat( 'rejected_items' ) ); ?></dd>
			<dt><?php esc_html_e( 'Retry backoff', 'phoneixguard' ); ?></dt><dd>
				<?php
				if ( $sw_backoff['until'] > time() ) {
					/* translators: 1: failures, 2: time. */
					echo esc_html( sprintf( __( '%1$d consecutive failure(s); next attempt %2$s', 'phoneixguard' ), $sw_backoff['failures'], wp_date( (string) get_option( 'time_format' ), $sw_backoff['until'] ) . ' ' . Util::tz_abbr( (int) $sw_backoff['until'] ) ) );
				} else {
					esc_html_e( 'None', 'phoneixguard' );
				}
				?>
			</dd>
		</dl>
	</div>
</div>

<div class="sw-card sw-card--wide">
	<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-yes-alt" aria-hidden="true"></span><?php esc_html_e( 'Compatibility', 'phoneixguard' ); ?></h2>
	<table class="widefat striped sw-table"><tbody>
	<?php foreach ( Compatibility::checks() as $sw_check ) : ?>
		<tr>
			<th><?php echo esc_html( $sw_check['label'] ); ?></th>
			<td><?php echo Admin::badge( $sw_check['ok'] ? 'pass' : 'fail', $sw_check['ok'] ? __( 'OK', 'phoneixguard' ) : __( 'Problem', 'phoneixguard' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php echo esc_html( $sw_check['value'] ); ?></td>
		</tr>
	<?php endforeach; ?>
	</tbody></table>
	<h3><?php esc_html_e( 'Low-traffic sites', 'phoneixguard' ); ?></h3>
	<p><?php esc_html_e( 'WP-Cron only runs when the site receives visits. For reliable monitoring, ask your host to run WordPress cron every 5 minutes, for example:', 'phoneixguard' ); ?></p>
	<pre class="sw-pre"><code>*/5 * * * * curl -fsS <?php echo esc_html( site_url( 'wp-cron.php?doing_wp_cron' ) ); ?> &gt;/dev/null 2&gt;&amp;1</code></pre>
	<p class="description"><?php esc_html_e( 'With WP-CLI: wp cron event run --due-now', 'phoneixguard' ); ?></p>
</div>

<div class="sw-card sw-card--wide">
	<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-media-text" aria-hidden="true"></span><?php esc_html_e( 'Recent log', 'phoneixguard' ); ?></h2>
	<p class="description"><?php esc_html_e( 'Secrets, signatures, pairing codes and authentication headers are never logged.', 'phoneixguard' ); ?></p>
	<?php $sw_log = Logger::recent( 50 ); ?>
	<?php if ( $sw_log ) : ?>
		<table class="widefat striped sw-table">
			<thead><tr><th><?php esc_html_e( 'Time', 'phoneixguard' ); ?></th><th><?php esc_html_e( 'Level', 'phoneixguard' ); ?></th><th><?php esc_html_e( 'Code', 'phoneixguard' ); ?></th><th><?php esc_html_e( 'Message', 'phoneixguard' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( $sw_log as $sw_entry ) : ?>
				<tr class="sw-log-<?php echo esc_attr( (string) $sw_entry['level'] ); ?>">
					<td><?php echo esc_html( wp_date( 'Y-m-d H:i:s', (int) $sw_entry['time'] ) . ' ' . Util::tz_abbr( (int) $sw_entry['time'] ) ); ?></td>
					<td><?php echo esc_html( (string) $sw_entry['level'] ); ?></td>
					<td><code><?php echo esc_html( (string) $sw_entry['code'] ); ?></code></td>
					<td><?php echo esc_html( (string) $sw_entry['message'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php else : ?>
		<p><?php esc_html_e( 'The log is empty.', 'phoneixguard' ); ?></p>
	<?php endif; ?>

	<div class="sw-actions">
		<?php Admin::form_open( 'diag_download', $sw_return, 'sw-inline' ); ?>
			<?php submit_button( __( 'Download diagnostic report', 'phoneixguard' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php if ( Connection::is_paired() ) : ?>
			<?php Admin::form_open( 'diag_send', $sw_return, 'sw-inline' ); ?>
				<?php submit_button( __( 'Send report to SiteWatcher support', 'phoneixguard' ), 'secondary', 'submit', false ); ?>
			</form>
		<?php endif; ?>
		<?php Admin::form_open( 'clear_log', $sw_return, 'sw-inline' ); ?>
			<?php submit_button( __( 'Clear log', 'phoneixguard' ), 'link-delete', 'submit', false ); ?>
		</form>
	</div>
</div>
