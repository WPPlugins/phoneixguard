<?php
/**
 * Overview screen.
 *
 * @package PhoneixRise\PhoneixGuard
 */

use PhoneixRise\PhoneixGuard\Admin\Admin;
use PhoneixRise\PhoneixGuard\Admin\CloudMessages;
use PhoneixRise\PhoneixGuard\Connector\Connection;
use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Integrity\Scanner;
use PhoneixRise\PhoneixGuard\Storage\Queue;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

global $wp_version;

$sw_conn = Connection::get();
if ( ! function_exists( 'get_plugins' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
}
$sw_all_plugins    = get_plugins();
$sw_active_plugins = count( array_filter( array_keys( $sw_all_plugins ), 'is_plugin_active' ) );
$sw_plugin_updates = get_site_transient( 'update_plugins' );
$sw_plugin_upd_n   = ( is_object( $sw_plugin_updates ) && ! empty( $sw_plugin_updates->response ) ) ? count( (array) $sw_plugin_updates->response ) : 0;
$sw_theme_updates  = get_site_transient( 'update_themes' );
$sw_theme_upd_n    = ( is_object( $sw_theme_updates ) && ! empty( $sw_theme_updates->response ) ) ? count( (array) $sw_theme_updates->response ) : 0;
$sw_posture        = Options::get_array( Options::POSTURE_LAST );
$sw_tally          = array(
	'pass'           => 0,
	'fail'           => 0,
	'unknown'        => 0,
	'not_applicable' => 0,
);
foreach ( isset( $sw_posture['checks'] ) ? $sw_posture['checks'] : array() as $sw_rule ) {
	if ( isset( $sw_tally[ $sw_rule['result'] ] ) ) {
		++$sw_tally[ $sw_rule['result'] ];
	}
}
$sw_int = Scanner::progress();
?>
<?php
$sw_tone    = Admin::tone( $sw_conn['status'] );
$sw_updates = $sw_plugin_upd_n + $sw_theme_upd_n;
$sw_queue_n = Queue::count();
$sw_user    = wp_get_current_user();
$sw_hero    = array(
	Connection::CONNECTED          => array( __( 'Your site is being watched', 'phoneixguard' ), __( 'SiteWatcher is connected and receiving inventory, security posture and events from this site.', 'phoneixguard' ), __( 'View connection', 'phoneixguard' ) ),
	Connection::ACTION_REQUIRED    => array( __( 'The connector needs attention', 'phoneixguard' ), __( 'SiteWatcher cannot reach this site with its current credential. Pair it again to resume monitoring.', 'phoneixguard' ), __( 'Fix connection', 'phoneixguard' ) ),
	Connection::PENDING_REVOCATION => array( __( 'Disconnect in progress', 'phoneixguard' ), __( 'This site is being removed from SiteWatcher.', 'phoneixguard' ), __( 'View connection', 'phoneixguard' ) ),
);
$sw_h       = $sw_hero[ $sw_conn['status'] ] ?? array( __( 'Connect this site to SiteWatcher', 'phoneixguard' ), __( 'Add this website in your SiteWatcher dashboard to get a one-time pairing code, then paste it on the Connection screen.', 'phoneixguard' ), __( 'Connect now', 'phoneixguard' ) );
?>
<section class="sw-hero sw-hero--<?php echo esc_attr( $sw_tone ); ?>">
	<div class="sw-hero__text">
		<p class="sw-hero__hello">
			<?php
			/* translators: %s: user display name. */
			echo esc_html( sprintf( __( 'Hi %s,', 'phoneixguard' ), $sw_user->display_name ) );
			?>
		</p>
		<h2 class="sw-hero__title"><?php echo esc_html( $sw_h[0] ); ?></h2>
		<p class="sw-hero__lead"><?php echo esc_html( $sw_h[1] ); ?></p>
		<a class="sw-btn sw-btn--primary" href="<?php echo esc_url( Admin::url( 'phoneixguard-connection' ) ); ?>"><?php echo esc_html( $sw_h[2] ); ?></a>
	</div>
	<div class="sw-hero__art" aria-hidden="true">
		<svg viewBox="0 0 200 160" width="200" height="160">
			<ellipse cx="100" cy="148" rx="70" ry="7" class="sw-art-shadow"/>
			<circle cx="100" cy="76" r="68" class="sw-art-blob"/>
			<rect x="34" y="32" width="124" height="88" rx="10" class="sw-art-window"/>
			<rect x="34" y="32" width="124" height="18" rx="10" class="sw-art-bar"/>
			<circle cx="47" cy="41" r="3" class="sw-art-dot"/><circle cx="57" cy="41" r="3" class="sw-art-dot"/><circle cx="67" cy="41" r="3" class="sw-art-dot"/>
			<rect x="46" y="62" width="48" height="8" rx="4" class="sw-art-line"/><rect x="46" y="78" width="36" height="8" rx="4" class="sw-art-line"/><rect x="46" y="94" width="42" height="8" rx="4" class="sw-art-line"/>
			<path d="M140 62 l26 9 v18 c0 18 -11 29 -26 35 c-15 -6 -26 -17 -26 -35 v-18 z" class="sw-art-shield"/>
			<?php if ( 'good' === $sw_tone ) : ?>
				<path d="M128 92 l8 8 l16 -18" class="sw-art-mark"/>
			<?php else : ?>
				<path d="M140 78 v16 M140 104 v1" class="sw-art-mark"/>
			<?php endif; ?>
		</svg>
	</div>
</section>

<div class="sw-kpis">
	<a class="sw-kpi sw-kpi--<?php echo esc_attr( $sw_tone ); ?>" href="<?php echo esc_url( Admin::url( 'phoneixguard-connection' ) ); ?>">
		<span class="sw-kpi__icon dashicons dashicons-admin-links" aria-hidden="true"></span>
		<span class="sw-kpi__value"><?php echo esc_html( Connection::label( $sw_conn['status'] ) ); ?></span>
		<span class="sw-kpi__label"><?php esc_html_e( 'Connection', 'phoneixguard' ); ?></span>
	</a>
	<a class="sw-kpi sw-kpi--<?php echo esc_attr( empty( $sw_posture['checks'] ) ? 'neutral' : ( $sw_tally['fail'] ? 'bad' : 'good' ) ); ?>" href="<?php echo esc_url( Admin::url( 'phoneixguard-security' ) ); ?>">
		<span class="sw-kpi__icon dashicons dashicons-shield" aria-hidden="true"></span>
		<span class="sw-kpi__value"><?php echo esc_html( empty( $sw_posture['checks'] ) ? '–' : (string) $sw_tally['fail'] ); ?></span>
		<span class="sw-kpi__label"><?php esc_html_e( 'Security issues', 'phoneixguard' ); ?></span>
	</a>
	<?php
	\PhoneixRise\PhoneixGuard\Security\Vulnerabilities::refresh(); // At most hourly.
	$sw_vulns = \PhoneixRise\PhoneixGuard\Security\Vulnerabilities::cached();
	$sw_vul_n = (int) ( $sw_vulns['total'] ?? 0 );
	?>
	<a class="sw-kpi sw-kpi--<?php echo esc_attr( empty( $sw_vulns['ok'] ) ? 'neutral' : ( $sw_vul_n ? 'bad' : 'good' ) ); ?>" href="<?php echo esc_url( Admin::url( 'phoneixguard-security' ) ); ?>">
		<span class="sw-kpi__icon dashicons dashicons-warning" aria-hidden="true"></span>
		<span class="sw-kpi__value"><?php echo esc_html( empty( $sw_vulns['ok'] ) ? '–' : (string) $sw_vul_n ); ?></span>
		<span class="sw-kpi__label"><?php esc_html_e( 'Known vulnerabilities', 'phoneixguard' ); ?></span>
	</a>
	<a class="sw-kpi sw-kpi--<?php echo esc_attr( $sw_updates ? 'warn' : 'good' ); ?>" href="<?php echo esc_url( Admin::url( 'phoneixguard-inventory' ) ); ?>">
		<span class="sw-kpi__icon dashicons dashicons-update" aria-hidden="true"></span>
		<span class="sw-kpi__value"><?php echo esc_html( (string) $sw_updates ); ?></span>
		<span class="sw-kpi__label"><?php esc_html_e( 'Updates available', 'phoneixguard' ); ?></span>
	</a>
	<a class="sw-kpi sw-kpi--info" href="<?php echo esc_url( Admin::url( 'phoneixguard-inventory' ) ); ?>">
		<span class="sw-kpi__icon dashicons dashicons-admin-plugins" aria-hidden="true"></span>
		<span class="sw-kpi__value"><?php echo esc_html( $sw_active_plugins . ' / ' . count( $sw_all_plugins ) ); ?></span>
		<span class="sw-kpi__label"><?php esc_html_e( 'Active plugins', 'phoneixguard' ); ?></span>
	</a>
	<a class="sw-kpi sw-kpi--<?php echo esc_attr( $sw_queue_n ? 'warn' : 'good' ); ?>" href="<?php echo esc_url( Admin::url( 'phoneixguard-diagnostics' ) ); ?>">
		<span class="sw-kpi__icon dashicons dashicons-cloud-upload" aria-hidden="true"></span>
		<span class="sw-kpi__value"><?php echo esc_html( (string) $sw_queue_n ); ?></span>
		<span class="sw-kpi__label"><?php esc_html_e( 'Pending sync items', 'phoneixguard' ); ?></span>
	</a>
</div>

<div class="sw-grid">
	<div class="sw-card">
		<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-admin-links" aria-hidden="true"></span><?php esc_html_e( 'Connection', 'phoneixguard' ); ?></h2>
		<p><?php echo Admin::badge( $sw_conn['status'], Connection::label( $sw_conn['status'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
		<dl class="sw-dl">
			<dt><?php esc_html_e( 'Site registration', 'phoneixguard' ); ?></dt>
			<dd><?php echo $sw_conn['site_id'] ? esc_html__( 'Registered', 'phoneixguard' ) : esc_html__( 'Not registered', 'phoneixguard' ); ?></dd>
			<dt><?php esc_html_e( 'Last heartbeat', 'phoneixguard' ); ?></dt>
			<dd><?php echo esc_html( Util::human_time( (int) $sw_conn['last_heartbeat'] ) ); ?></dd>
			<dt><?php esc_html_e( 'Pending sync items', 'phoneixguard' ); ?></dt>
			<dd><?php echo esc_html( (string) Queue::count() ); ?></dd>
			<?php if ( Connection::is_connected() ) : ?>
				<?php $sw_msg_cache = CloudMessages::cached(); ?>
				<dt><?php esc_html_e( 'Messages last checked', 'phoneixguard' ); ?></dt>
				<dd><?php echo esc_html( Util::human_time( (int) ( $sw_msg_cache['fetched_at'] ?? 0 ) ) ); ?></dd>
			<?php endif; ?>
		</dl>
		<?php if ( Connection::is_connected() ) : ?>
			<?php Admin::form_open( 'refresh_messages', 'phoneixguard', 'sw-inline' ); ?>
				<button type="submit" class="sw-btn sw-btn--ghost"><span class="dashicons dashicons-update" aria-hidden="true"></span> <?php esc_html_e( 'Check for messages now', 'phoneixguard' ); ?></button>
			</form>
		<?php endif; ?>
	</div>

	<div class="sw-card">
		<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-wordpress" aria-hidden="true"></span><?php esc_html_e( 'Platform', 'phoneixguard' ); ?></h2>
		<dl class="sw-dl">
			<dt><?php esc_html_e( 'WordPress', 'phoneixguard' ); ?></dt>
			<dd><?php echo esc_html( (string) $wp_version ); ?></dd>
			<dt><?php esc_html_e( 'PHP', 'phoneixguard' ); ?></dt>
			<dd><?php echo esc_html( PHP_VERSION ); ?></dd>
			<dt><?php esc_html_e( 'Plugins (active / installed)', 'phoneixguard' ); ?></dt>
			<dd><?php echo esc_html( $sw_active_plugins . ' / ' . count( $sw_all_plugins ) ); ?></dd>
			<dt><?php esc_html_e( 'Themes installed', 'phoneixguard' ); ?></dt>
			<dd><?php echo esc_html( (string) count( wp_get_themes() ) ); ?></dd>
			<dt><?php esc_html_e( 'Updates available', 'phoneixguard' ); ?></dt>
			<dd>
			<?php
			/* translators: 1: plugin updates, 2: theme updates. */
			echo esc_html( sprintf( __( '%1$d plugin(s), %2$d theme(s)', 'phoneixguard' ), $sw_plugin_upd_n, $sw_theme_upd_n ) );
			?>
			</dd>
		</dl>
	</div>

	<div class="sw-card">
		<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-shield" aria-hidden="true"></span><?php esc_html_e( 'Security posture', 'phoneixguard' ); ?></h2>
		<?php if ( empty( $sw_posture['checks'] ) ) : ?>
			<p><?php esc_html_e( 'Checks have not run yet.', 'phoneixguard' ); ?></p>
		<?php else : ?>
			<p class="sw-tally">
				<?php echo Admin::badge( 'pass', sprintf( /* translators: %d count */ __( '%d OK', 'phoneixguard' ), $sw_tally['pass'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php echo Admin::badge( 'fail', sprintf( /* translators: %d count */ __( '%d issues', 'phoneixguard' ), $sw_tally['fail'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php echo Admin::badge( 'unknown', sprintf( /* translators: %d count */ __( '%d unknown', 'phoneixguard' ), $sw_tally['unknown'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</p>
			<p class="description"><?php echo esc_html( Util::human_time( (int) $sw_posture['ran_at'] ) ); ?></p>
		<?php endif; ?>
		<a href="<?php echo esc_url( Admin::url( 'phoneixguard-security' ) ); ?>"><?php esc_html_e( 'View checks', 'phoneixguard' ); ?></a>
	</div>

	<div class="sw-card">
		<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-backup" aria-hidden="true"></span><?php esc_html_e( 'Last scans', 'phoneixguard' ); ?></h2>
		<dl class="sw-dl">
			<dt><?php esc_html_e( 'Inventory sync', 'phoneixguard' ); ?></dt>
			<dd><?php echo esc_html( Util::human_time( (int) $sw_conn['last_inventory'] ) ); ?></dd>
			<dt><?php esc_html_e( 'Security posture sync', 'phoneixguard' ); ?></dt>
			<dd><?php echo esc_html( Util::human_time( (int) $sw_conn['last_posture'] ) ); ?></dd>
			<dt><?php esc_html_e( 'File integrity', 'phoneixguard' ); ?></dt>
			<dd>
				<?php
				if ( ! Options::setting( 'integrity_enabled' ) ) {
					esc_html_e( 'Not enabled', 'phoneixguard' );
				} else {
					echo esc_html( Util::human_time( (int) $sw_conn['last_integrity'] ) );
				}
				?>
			</dd>
		</dl>
	</div>
</div>
<p class="description"><?php esc_html_e( 'Findings, incidents, alerts and reports are managed in the SiteWatcher cloud dashboard.', 'phoneixguard' ); ?></p>
