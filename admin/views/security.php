<?php
/**
 * Security posture screen.
 *
 * @package PhoneixRise\PhoneixGuard
 */

use PhoneixRise\PhoneixGuard\Admin\Admin;
use PhoneixRise\PhoneixGuard\Connector\Connection;
use PhoneixRise\PhoneixGuard\Core\Environment;
use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Security\PostureChecks;
use PhoneixRise\PhoneixGuard\Security\Vulnerabilities;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

$sw_posture       = Options::get_array( Options::POSTURE_LAST );
$sw_rules         = isset( $sw_posture['checks'] ) ? $sw_posture['checks'] : array();
$sw_reasons       = isset( $sw_posture['reasons'] ) ? (array) $sw_posture['reasons'] : array();
$sw_conn          = Connection::get();
$sw_status_labels = array(
	'pass'           => __( 'OK', 'phoneixguard' ),
	'fail'           => __( 'Issue found', 'phoneixguard' ),
	'unknown'        => __( 'Unknown', 'phoneixguard' ),
	'not_applicable' => __( 'Not applicable', 'phoneixguard' ),
);
Vulnerabilities::refresh(); // At most hourly; keeps the last answer if SiteWatcher is unreachable.
$sw_vulns     = Vulnerabilities::cached();
$sw_sev_label = array(
	'critical' => __( 'Critical', 'phoneixguard' ),
	'high'     => __( 'High', 'phoneixguard' ),
	'medium'   => __( 'Medium', 'phoneixguard' ),
	'low'      => __( 'Low', 'phoneixguard' ),
);
$sw_sev_badge = array(
	'critical' => 'bad',
	'high'     => 'bad',
	'medium'   => 'warn',
	'low'      => 'info',
);
?>
<div class="sw-card sw-card--wide">
	<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-warning" aria-hidden="true"></span><?php esc_html_e( 'Known vulnerabilities in your plugins and themes', 'phoneixguard' ); ?></h2>
	<p class="description"><?php esc_html_e( 'SiteWatcher matches the plugin and theme versions this connector reports against its vulnerability database (built from the public CVE list) and WordPress.org, and lists what affects this site, with the reason and how to fix it.', 'phoneixguard' ); ?></p>
	<?php if ( ! Connection::is_connected() ) : ?>
		<p><?php esc_html_e( 'Connect to SiteWatcher to see known vulnerabilities.', 'phoneixguard' ); ?></p>
	<?php elseif ( empty( $sw_vulns['ok'] ) ) : ?>
		<p><?php esc_html_e( 'Not loaded yet.', 'phoneixguard' ); ?></p>
	<?php elseif ( 0 === (int) $sw_vulns['total'] ) : ?>
		<p><span class="sw-badge sw-badge--good"><?php esc_html_e( 'None known', 'phoneixguard' ); ?></span> <?php esc_html_e( 'No known vulnerabilities affect the installed versions.', 'phoneixguard' ); ?></p>
	<?php else : ?>
		<p>
		<?php foreach ( $sw_sev_label as $sw_sev => $sw_label ) : ?>
			<?php if ( ! empty( $sw_vulns['counts'][ $sw_sev ] ) ) : ?>
				<span class="sw-badge sw-badge--<?php echo esc_attr( $sw_sev_badge[ $sw_sev ] ); ?>"><?php echo esc_html( $sw_label . ': ' . (int) $sw_vulns['counts'][ $sw_sev ] ); ?></span>
			<?php endif; ?>
		<?php endforeach; ?>
		</p>
		<table class="widefat striped sw-table">
			<thead><tr>
				<th><?php esc_html_e( 'Severity', 'phoneixguard' ); ?></th>
				<th><?php esc_html_e( 'Plugin or theme', 'phoneixguard' ); ?></th>
				<th><?php esc_html_e( 'Problem', 'phoneixguard' ); ?></th>
				<th><?php esc_html_e( 'How to fix', 'phoneixguard' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $sw_vulns['items'] as $sw_v ) : ?>
				<tr>
					<td><span class="sw-badge sw-badge--<?php echo esc_attr( $sw_sev_badge[ $sw_v['severity'] ] ); ?>"><?php echo esc_html( $sw_sev_label[ $sw_v['severity'] ] ); ?></span><?php echo '' !== $sw_v['cvss'] ? '<br><span class="description">CVSS ' . esc_html( strtok( $sw_v['cvss'], ' ' ) ) . '</span>' : ''; ?></td>
					<td><code><?php echo esc_html( $sw_v['slug'] ); ?></code><?php echo '' !== $sw_v['installed_version'] ? '<br><span class="description">' . esc_html( $sw_v['installed_version'] ) . '</span>' : ''; ?></td>
					<td>
						<strong><?php echo esc_html( '' !== $sw_v['cve'] ? $sw_v['cve'] : $sw_v['title'] ); ?></strong>
						<details><summary><?php echo esc_html( $sw_v['title'] ); ?></summary><p><?php echo esc_html( $sw_v['reason'] ); ?></p></details>
					</td>
					<td>
						<?php echo esc_html( $sw_v['fix'] ); ?>
						<?php if ( '' !== $sw_v['url'] ) : ?>
							<br><a href="<?php echo esc_url( $sw_v['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Details in SiteWatcher', 'phoneixguard' ); ?></a>
						<?php endif; ?>
						<?php if ( '' !== $sw_v['advisory'] ) : ?>
							· <a href="<?php echo esc_url( $sw_v['advisory'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Advisory', 'phoneixguard' ); ?></a>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
	<?php if ( Connection::is_connected() ) : ?>
		<?php Admin::form_open( 'refresh_vulns', 'phoneixguard-security' ); ?>
			<p>
				<?php submit_button( __( 'Refresh from SiteWatcher', 'phoneixguard' ), 'secondary', 'submit', false ); ?>
				<?php if ( ! empty( $sw_vulns['fetched_at'] ) ) : ?>
					<span class="description"><?php esc_html_e( 'Last checked:', 'phoneixguard' ); ?> <?php echo esc_html( Util::human_time( (int) $sw_vulns['fetched_at'] ) ); ?></span>
				<?php endif; ?>
			</p>
		</form>
	<?php endif; ?>
</div>

<div class="sw-card sw-card--wide">
	<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-shield-alt" aria-hidden="true"></span><?php esc_html_e( 'Local security checks', 'phoneixguard' ); ?></h2>
	<p class="description">
		<?php esc_html_e( 'Each check looks for a specific problem; "Issue found" means the problem is present. These are configuration signals observed inside WordPress, not proof of compromise or of safety. SiteWatcher turns them into findings and also evaluates plugin, theme and core updates from your inventory.', 'phoneixguard' ); ?>
	</p>
	<p>
		<?php esc_html_e( 'Last run:', 'phoneixguard' ); ?> <?php echo esc_html( Util::human_time( isset( $sw_posture['ran_at'] ) ? (int) $sw_posture['ran_at'] : 0 ) ); ?> ·
		<?php esc_html_e( 'Last sent to SiteWatcher:', 'phoneixguard' ); ?> <?php echo esc_html( Util::human_time( (int) $sw_conn['last_posture'] ) ); ?>
	</p>
	<?php Admin::form_open( 'run_posture', 'phoneixguard-security' ); ?>
		<?php submit_button( __( 'Run checks now', 'phoneixguard' ), 'secondary', 'submit', false ); ?>
	</form>

	<?php if ( $sw_rules ) : ?>
		<table class="widefat striped sw-table">
			<thead><tr>
				<th><?php esc_html_e( 'Check', 'phoneixguard' ); ?></th>
				<th><?php esc_html_e( 'Status', 'phoneixguard' ); ?></th>
				<th><?php esc_html_e( 'Severity', 'phoneixguard' ); ?></th>
				<th><?php esc_html_e( 'Details', 'phoneixguard' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $sw_rules as $sw_rule ) : ?>
				<tr>
					<td><strong><?php echo esc_html( PostureChecks::label( (string) $sw_rule['rule_key'] ) ); ?></strong><br><code><?php echo esc_html( (string) $sw_rule['rule_key'] ); ?></code></td>
					<td><?php echo Admin::badge( (string) $sw_rule['result'], isset( $sw_status_labels[ $sw_rule['result'] ] ) ? $sw_status_labels[ $sw_rule['result'] ] : (string) $sw_rule['result'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
					<td><?php echo esc_html( ucfirst( (string) $sw_rule['severity'] ) ); ?></td>
					<td>
						<?php if ( ! empty( $sw_reasons[ $sw_rule['rule_key'] ] ) ) : ?>
							<p><?php echo esc_html( PostureChecks::reason_label( (string) $sw_reasons[ $sw_rule['rule_key'] ] ) ); ?></p>
						<?php endif; ?>
						<?php
						$sw_evidence = (array) $sw_rule['evidence'];
						if ( $sw_evidence ) {
							echo '<ul class="sw-evidence">';
							foreach ( $sw_evidence as $sw_k => $sw_v ) {
								if ( is_bool( $sw_v ) ) {
									$sw_v = $sw_v ? 'yes' : 'no';
								} elseif ( null === $sw_v ) {
									$sw_v = 'n/a';
								}
								echo '<li><code>' . esc_html( (string) $sw_k ) . '</code>: ' . esc_html( is_scalar( $sw_v ) ? (string) $sw_v : wp_json_encode( $sw_v ) ) . '</li>';
							}
							echo '</ul>';
						}
						?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php else : ?>
		<p><?php esc_html_e( 'No checks have run yet.', 'phoneixguard' ); ?></p>
	<?php endif; ?>
</div>

<div class="sw-card sw-card--wide">
	<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-flag" aria-hidden="true"></span><?php esc_html_e( 'Findings', 'phoneixguard' ); ?></h2>
	<p><?php esc_html_e( 'Security findings, vulnerability matches and incidents are produced and tracked by SiteWatcher.', 'phoneixguard' ); ?></p>
	<?php if ( Environment::dashboard_url() ) : ?>
		<a class="button" href="<?php echo esc_url( Environment::dashboard_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View findings in SiteWatcher', 'phoneixguard' ); ?></a>
	<?php endif; ?>
</div>
