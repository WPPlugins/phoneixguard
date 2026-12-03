<?php
/**
 * Live integrity scan panel (shown while a scan is running).
 *
 * Server-rendered with current numbers so it is useful without JavaScript;
 * admin.js then drives the scan and animates the counters.
 *
 * @package PhoneixRise\PhoneixGuard
 *
 * @var array<string,mixed> $sw_p Scanner::progress().
 */

use PhoneixRise\PhoneixGuard\Admin\Actions;
use PhoneixRise\PhoneixGuard\Admin\Admin;

defined( 'ABSPATH' ) || exit;

$sw_live    = Admin::scan_live( $sw_p );
$sw_percent = Admin::scan_percent( $sw_live );
$sw_phases  = Admin::scan_phase_labels();
?>
<div class="sw-scan<?php echo null === $sw_percent ? ' sw-scan--estimating' : ''; ?>" id="sw-scan-live"
	data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
	data-action="<?php echo esc_attr( Actions::AJAX_INTEGRITY ); ?>"
	data-nonce="<?php echo esc_attr( wp_create_nonce( Actions::AJAX_INTEGRITY ) ); ?>"
	data-state="<?php echo esc_attr( (string) wp_json_encode( $sw_live ) ); ?>"
	role="status" aria-live="polite">
	<div class="sw-radar" aria-hidden="true">
		<span class="sw-radar__grid"></span>
		<span class="sw-radar__sweep"></span>
		<span class="sw-radar__blip sw-radar__blip--1"></span>
		<span class="sw-radar__blip sw-radar__blip--2"></span>
		<span class="sw-radar__blip sw-radar__blip--3"></span>
		<span class="sw-radar__core"><span class="dashicons dashicons-shield-alt sw-scan__icon"></span></span>
	</div>
	<div class="sw-scan__body">
		<div class="sw-scan__head">
			<span class="sw-scan__phase"><?php echo esc_html( $sw_phases[ (string) $sw_live['phase'] ] ?? $sw_phases['walk'] ); ?></span>
			<span class="sw-scan__pct"><?php echo null === $sw_percent ? '' : esc_html( $sw_percent . '%' ); ?></span>
		</div>
		<div class="sw-progress" aria-hidden="true"><span class="sw-progress__bar" style="width: <?php echo esc_attr( (string) ( $sw_percent ?? 0 ) ); ?>%"></span></div>
		<ul class="sw-scan__stats">
			<li>
				<span class="dashicons dashicons-media-code" aria-hidden="true"></span>
				<strong data-sw-stat="files"><?php echo esc_html( number_format_i18n( (int) $sw_live['files'] ) ); ?></strong>
				<span><?php esc_html_e( 'files checked', 'phoneixguard' ); ?></span>
			</li>
			<li>
				<span class="dashicons dashicons-category" aria-hidden="true"></span>
				<strong data-sw-stat="dirs"><?php echo esc_html( number_format_i18n( (int) $sw_live['dirs'] ) ); ?></strong>
				<span><?php esc_html_e( 'folders queued', 'phoneixguard' ); ?></span>
			</li>
			<li>
				<span class="dashicons dashicons-hidden" aria-hidden="true"></span>
				<strong data-sw-stat="skipped"><?php echo esc_html( number_format_i18n( (int) $sw_live['skipped'] ) ); ?></strong>
				<span><?php esc_html_e( 'skipped', 'phoneixguard' ); ?></span>
			</li>
			<li>
				<span class="dashicons dashicons-cloud-upload" aria-hidden="true"></span>
				<strong data-sw-stat="batches"><?php echo esc_html( number_format_i18n( (int) $sw_live['batches'] ) ); ?></strong>
				<span><?php esc_html_e( 'batches sent', 'phoneixguard' ); ?></span>
			</li>
		</ul>
		<p class="sw-scan__meta">
			<span class="dashicons dashicons-clock" aria-hidden="true"></span>
			<span class="sw-scan__elapsed"></span>
			<span class="sw-scan__eta"><?php esc_html_e( '· estimating time remaining…', 'phoneixguard' ); ?></span>
		</p>
		<p class="description sw-scan__note"><?php esc_html_e( 'Keep this page open to finish fastest. If you leave, the scan continues in the background in small steps.', 'phoneixguard' ); ?></p>
	</div>
</div>
