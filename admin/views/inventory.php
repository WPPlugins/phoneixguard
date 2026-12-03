<?php
/**
 * Inventory screen (local view; transmitted payload is a subset).
 *
 * @package PhoneixRise\PhoneixGuard
 */

use PhoneixRise\PhoneixGuard\Admin\Admin;
use PhoneixRise\PhoneixGuard\Connector\Connection;
use PhoneixRise\PhoneixGuard\Inventory\Collector;
use PhoneixRise\PhoneixGuard\Security\Vulnerabilities;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

$sw_inv = Collector::local_view();
Vulnerabilities::refresh(); // At most hourly.
$sw_conn = Connection::get();
?>
<div class="sw-card sw-card--wide">
	<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-wordpress" aria-hidden="true"></span><?php esc_html_e( 'Platform', 'phoneixguard' ); ?></h2>
	<table class="widefat striped sw-table">
		<tbody>
			<tr><th><?php esc_html_e( 'WordPress', 'phoneixguard' ); ?></th><td><?php echo esc_html( $sw_inv['wordpress'] ); ?>
				<?php if ( $sw_inv['core_update'] ) : ?>
					<span class="sw-badge sw-badge--warn">
					<?php
					/* translators: %s: version. */
					echo esc_html( sprintf( __( 'Update available: %s', 'phoneixguard' ), $sw_inv['core_update'] ) );
					?>
					</span>
				<?php endif; ?>
			</td></tr>
			<tr><th><?php esc_html_e( 'Locale', 'phoneixguard' ); ?></th><td><?php echo esc_html( $sw_inv['locale'] ); ?></td></tr>
			<tr><th><?php esc_html_e( 'PHP', 'phoneixguard' ); ?></th><td><?php echo esc_html( $sw_inv['php'] . ' (memory_limit ' . $sw_inv['php_memory'] . ', WP_MEMORY_LIMIT ' . $sw_inv['memory'] . ')' ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Web server', 'phoneixguard' ); ?></th><td><?php echo esc_html( $sw_inv['web_server'] ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Database', 'phoneixguard' ); ?></th><td><?php echo esc_html( $sw_inv['db_engine'] . ' ' . $sw_inv['db_version'] ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Multisite', 'phoneixguard' ); ?></th><td><?php echo $sw_inv['multisite'] ? esc_html__( 'Yes (not supported in this release)', 'phoneixguard' ) : esc_html__( 'No', 'phoneixguard' ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Last sent to SiteWatcher', 'phoneixguard' ); ?></th><td><?php echo esc_html( Util::human_time( (int) $sw_conn['last_inventory'] ) ); ?></td></tr>
		</tbody>
	</table>
	<p class="description"><?php esc_html_e( 'SiteWatcher receives WordPress and PHP versions, locale, web-server family, and the slug, version, active state and update availability of each plugin and theme. Database details and memory settings are shown here only.', 'phoneixguard' ); ?></p>
</div>

<?php
$sw_sections = array(
	array( __( 'Plugins', 'phoneixguard' ), $sw_inv['plugins'], 'plugin' ),
	array( __( 'Themes', 'phoneixguard' ), $sw_inv['themes'], 'theme' ),
);
foreach ( $sw_sections as $sw_section ) :
	?>
	<div class="sw-card sw-card--wide">
		<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-admin-plugins" aria-hidden="true"></span><?php echo esc_html( $sw_section[0] . ' (' . count( $sw_section[1] ) . ')' ); ?></h2>
		<table class="widefat striped sw-table">
			<thead><tr>
				<th><?php esc_html_e( 'Name', 'phoneixguard' ); ?></th>
				<th><?php esc_html_e( 'Slug', 'phoneixguard' ); ?></th>
				<th><?php esc_html_e( 'Version', 'phoneixguard' ); ?></th>
				<th><?php esc_html_e( 'Status', 'phoneixguard' ); ?></th>
				<th><?php esc_html_e( 'Update', 'phoneixguard' ); ?></th>
				<th><?php esc_html_e( 'Security', 'phoneixguard' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $sw_section[1] as $sw_item ) : ?>
				<tr>
					<td><?php echo esc_html( $sw_item['name'] ); ?></td>
					<td><code><?php echo esc_html( $sw_item['slug'] ); ?></code></td>
					<td><?php echo esc_html( $sw_item['version'] ); ?></td>
					<td><?php echo $sw_item['active'] ? esc_html__( 'Active', 'phoneixguard' ) : esc_html__( 'Inactive', 'phoneixguard' ); ?></td>
					<td>
						<?php if ( $sw_item['new_version'] ) : ?>
							<span class="sw-badge sw-badge--warn"><?php echo esc_html( $sw_item['new_version'] ); ?></span>
						<?php else : ?>
							—
						<?php endif; ?>
					</td>
					<td>
						<?php
						$sw_found = Vulnerabilities::for_component( $sw_section[2], (string) $sw_item['slug'] );
						foreach ( $sw_found as $sw_v ) :
							?>
							<span class="sw-badge sw-badge--<?php echo esc_attr( in_array( $sw_v['severity'], array( 'critical', 'high' ), true ) ? 'bad' : 'warn' ); ?>" title="<?php echo esc_attr( $sw_v['title'] ); ?>"><?php echo esc_html( '' !== $sw_v['cve'] ? $sw_v['cve'] : $sw_v['title'] ); ?></span>
						<?php endforeach; ?>
						<?php if ( $sw_found ) : ?>
							<a href="<?php echo esc_url( Admin::url( 'phoneixguard-security' ) ); ?>"><?php esc_html_e( 'Details', 'phoneixguard' ); ?></a>
						<?php else : ?>
							—
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
<?php endforeach; ?>
