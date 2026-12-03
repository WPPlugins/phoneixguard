<?php
/**
 * Events screen.
 *
 * @package PhoneixRise\PhoneixGuard
 */

use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Events\EventRecorder;
use PhoneixRise\PhoneixGuard\Storage\Queue;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

$sw_history = EventRecorder::history();
$sw_pending = Queue::counts_by_type();
?>
<div class="sw-card sw-card--wide">
	<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-list-view" aria-hidden="true"></span><?php esc_html_e( 'Administrative and security events', 'phoneixguard' ); ?></h2>
	<p>
		<?php esc_html_e( 'Collection:', 'phoneixguard' ); ?>
		<strong><?php echo Options::setting( 'collect_events' ) ? esc_html__( 'Enabled', 'phoneixguard' ) : esc_html__( 'Disabled', 'phoneixguard' ); ?></strong>
		· <?php esc_html_e( 'Pending delivery:', 'phoneixguard' ); ?> <strong><?php echo esc_html( (string) ( isset( $sw_pending['event'] ) ? $sw_pending['event'] : 0 ) ); ?></strong>
	</p>
	<p class="description"><?php esc_html_e( 'Recorded: plugin and theme activation, deactivation, installation, update and deletion; WordPress core updates; administrator accounts created or deleted; administrator role changes; changes to registration, default role, site URL and admin email settings. Users are referenced by a pseudonymous identifier; no names, emails, passwords, IP addresses or login attempts are collected.', 'phoneixguard' ); ?></p>
	<div class="notice notice-info inline"><p><?php esc_html_e( 'Event coverage is best-effort: changes made directly in the database, while this plugin is inactive, or by the hosting provider may not be observed.', 'phoneixguard' ); ?></p></div>

	<?php if ( $sw_history ) : ?>
		<table class="widefat striped sw-table">
			<thead><tr>
				<th><?php esc_html_e( 'Time', 'phoneixguard' ); ?></th>
				<th><?php esc_html_e( 'Event', 'phoneixguard' ); ?></th>
				<th><?php esc_html_e( 'Subject', 'phoneixguard' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $sw_history as $sw_e ) : ?>
				<tr>
					<td><?php echo esc_html( Util::human_time( (int) $sw_e['time'] ) ); ?></td>
					<td><code><?php echo esc_html( (string) $sw_e['type'] ); ?></code></td>
					<td><?php echo esc_html( 0 === strpos( (string) $sw_e['subject'], 'u' ) && ctype_digit( substr( (string) $sw_e['subject'], 1, 1 ) ) ? __( 'user account', 'phoneixguard' ) : (string) $sw_e['subject'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php else : ?>
		<p><?php esc_html_e( 'No events recorded yet.', 'phoneixguard' ); ?></p>
	<?php endif; ?>
</div>
