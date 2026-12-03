<?php
/**
 * Performance screen: what each plugin and the theme cost the home page, from the
 * latest self-test (ADR-0041).
 *
 * @package PhoneixRise\PhoneixGuard
 */

use PhoneixRise\PhoneixGuard\Admin\Admin;
use PhoneixRise\PhoneixGuard\Connector\Connection;
use PhoneixRise\PhoneixGuard\Performance\SelfTest;

defined( 'ABSPATH' ) || exit;

$sw_report = SelfTest::latest();
$sw_state  = SelfTest::state();
$sw_kinds  = array(
	'plugin'    => __( 'Plugin', 'phoneixguard' ),
	'theme'     => __( 'Theme', 'phoneixguard' ),
	'mu_plugin' => __( 'Must-use plugin', 'phoneixguard' ),
	'core'      => __( 'WordPress', 'phoneixguard' ),
);
?>
<div class="sw-card sw-card--wide">
	<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-performance" aria-hidden="true"></span><?php esc_html_e( 'Plugin impact on your home page', 'phoneixguard' ); ?></h2>
	<p class="description"><?php esc_html_e( 'Every six hours the connector loads your home page once with measuring switched on for that request only, and records what each plugin and the theme cost it. Visitors are never measured.', 'phoneixguard' ); ?></p>
	<?php if ( ! SelfTest::enabled() ) : ?>
		<p><span class="sw-badge sw-badge--warn"><?php esc_html_e( 'Off', 'phoneixguard' ); ?></span> <?php esc_html_e( 'The performance self-test is turned off.', 'phoneixguard' ); ?> <a href="<?php echo esc_url( Admin::url( 'phoneixguard-settings' ) ); ?>"><?php esc_html_e( 'Turn it on in Settings', 'phoneixguard' ); ?></a></p>
	<?php elseif ( Connection::is_connected() ) : ?>
		<?php Admin::form_open( 'run_selftest', 'phoneixguard-performance' ); ?>
			<?php submit_button( __( 'Run self-test now', 'phoneixguard' ), 'secondary', 'submit', false ); ?>
			<?php if ( $sw_state['at'] > 0 ) : ?>
				<span class="description">
				<?php
				/* translators: 1: time since the last self-test, 2: outcome code. */
				echo esc_html( sprintf( __( 'Last self-test: %1$s ago (%2$s).', 'phoneixguard' ), human_time_diff( $sw_state['at'] ), str_replace( '_', ' ', $sw_state['outcome'] ) ) );
				?>
				</span>
			<?php endif; ?>
		</form>
	<?php endif; ?>
</div>

<?php if ( null === $sw_report ) : ?>
<div class="sw-card sw-card--wide">
	<p><?php esc_html_e( 'No self-test yet. The first one runs a few minutes after the connector is set up, or click "Run self-test now".', 'phoneixguard' ); ?></p>
</div>
<?php else : ?>
	<?php
	$sw_t       = $sw_report['totals'];
	$sw_flagged = count(
		array_filter(
			$sw_report['components'],
			static function ( $c ) {
				return ! empty( $c['flags'] );
			}
		)
	);
	?>
<div class="sw-kpis">
	<div class="sw-kpi sw-kpi--info"><span class="sw-kpi__icon dashicons dashicons-clock" aria-hidden="true"></span><span class="sw-kpi__value"><?php echo esc_html( (string) round( (float) $sw_t['server_ms'] ) . ' ms' ); ?></span><span class="sw-kpi__label"><?php esc_html_e( 'Server time for the page', 'phoneixguard' ); ?></span></div>
	<div class="sw-kpi sw-kpi--info"><span class="sw-kpi__icon dashicons dashicons-database" aria-hidden="true"></span><span class="sw-kpi__value"><?php echo esc_html( (string) (int) ( $sw_t['queries'] ?? 0 ) ); ?></span><span class="sw-kpi__label"><?php esc_html_e( 'Database queries', 'phoneixguard' ); ?></span></div>
	<div class="sw-kpi sw-kpi--<?php echo esc_attr( ( $sw_t['http_calls'] ?? 0 ) ? 'warn' : 'good' ); ?>"><span class="sw-kpi__icon dashicons dashicons-cloud" aria-hidden="true"></span><span class="sw-kpi__value"><?php echo esc_html( (string) (int) ( $sw_t['http_calls'] ?? 0 ) ); ?></span><span class="sw-kpi__label"><?php esc_html_e( 'Calls to other servers', 'phoneixguard' ); ?></span></div>
	<div class="sw-kpi sw-kpi--<?php echo esc_attr( $sw_flagged ? 'bad' : 'good' ); ?>"><span class="sw-kpi__icon dashicons dashicons-warning" aria-hidden="true"></span><span class="sw-kpi__value"><?php echo esc_html( (string) $sw_flagged ); ?></span><span class="sw-kpi__label"><?php esc_html_e( 'Components that stand out', 'phoneixguard' ); ?></span></div>
</div>

<div class="sw-card sw-card--wide">
	<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-admin-plugins" aria-hidden="true"></span><?php esc_html_e( 'By component, heaviest first', 'phoneixguard' ); ?></h2>
	<?php if ( empty( $sw_report['coverage']['load_timing'] ) ) : ?>
		<p class="description"><?php esc_html_e( "Load times weren't measured: the connector couldn't add its small loader to wp-content/mu-plugins (the folder isn't writable). Everything else is measured.", 'phoneixguard' ); ?></p>
	<?php endif; ?>
	<table class="widefat striped sw-table">
		<thead><tr>
			<th><?php esc_html_e( 'Component', 'phoneixguard' ); ?></th>
			<th><?php esc_html_e( 'Server time', 'phoneixguard' ); ?></th>
			<th><?php esc_html_e( 'Load', 'phoneixguard' ); ?></th>
			<th><?php esc_html_e( 'Hooks', 'phoneixguard' ); ?></th>
			<th><?php esc_html_e( 'Queries', 'phoneixguard' ); ?></th>
			<th><?php esc_html_e( 'External calls', 'phoneixguard' ); ?></th>
			<th><?php esc_html_e( 'Scripts / styles', 'phoneixguard' ); ?></th>
			<th><?php esc_html_e( 'Why it stands out', 'phoneixguard' ); ?></th>
		</tr></thead>
		<tbody>
		<?php foreach ( array_slice( $sw_report['components'], 0, 60 ) as $sw_c ) : ?>
			<tr>
				<td><code><?php echo esc_html( (string) $sw_c['slug'] ); ?></code> <span class="description"><?php echo esc_html( isset( $sw_kinds[ $sw_c['kind'] ] ) ? $sw_kinds[ $sw_c['kind'] ] : (string) $sw_c['kind'] ); ?></span></td>
				<td><strong><?php echo esc_html( (string) round( $sw_c['impact_ms'] ) . ' ms' ); ?></strong> <span class="description"><?php echo esc_html( (string) round( $sw_c['share'] * 100 ) . '%' ); ?></span></td>
				<td><?php echo null === $sw_c['load_ms'] ? '—' : esc_html( (string) round( (float) $sw_c['load_ms'] ) . ' ms' ); ?></td>
				<td><?php echo esc_html( (string) round( (float) $sw_c['hook_ms'] ) . ' ms' ); ?></td>
				<td><?php echo esc_html( (string) (int) $sw_c['queries'] ); ?></td>
				<td><?php echo esc_html( (string) (int) $sw_c['http_calls'] ); ?><?php echo $sw_c['http_calls'] ? esc_html( ' · ' . round( (float) $sw_c['http_ms'] ) . ' ms' ) : ''; ?></td>
				<td><?php echo esc_html( (int) $sw_c['scripts'] . ' / ' . (int) $sw_c['styles'] ); ?><?php echo $sw_c['asset_kb'] ? esc_html( ' · ' . (int) $sw_c['asset_kb'] . ' KB' ) : ''; ?></td>
				<td>
				<?php foreach ( $sw_c['flags'] as $sw_f ) : ?>
					<span class="sw-badge sw-badge--warn"><?php esc_html_e( 'Slow', 'phoneixguard' ); ?></span> <?php echo esc_html( $sw_f ); ?><br>
				<?php endforeach; ?>
				<?php echo $sw_c['flags'] ? '' : '—'; ?>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<p class="description"><?php esc_html_e( "Server time is the time spent loading each component's code plus running its hooks; database queries and calls to other servers made from its hooks are part of that time. Measured on one uncached view of the home page, so numbers vary between runs.", 'phoneixguard' ); ?></p>
</div>
<?php endif; ?>
