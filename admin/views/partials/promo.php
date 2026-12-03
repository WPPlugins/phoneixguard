<?php
/**
 * Sidebar: SiteWatcher plans (shown until the workspace has a paid plan).
 *
 * @package PhoneixRise\PhoneixGuard
 */

use PhoneixRise\PhoneixGuard\Admin\Promo;

defined( 'ABSPATH' ) || exit;

$sw_cta    = Promo::cta_url();
$sw_refund = Promo::refund_url();
?>
<aside class="sw-promo" aria-labelledby="sw-promo-title">
	<div class="sw-promo__card">
		<span class="sw-promo__logo"><img src="<?php echo esc_url( PHONEIXGUARD_URL . 'admin/assets/images/phoneixguard-icon.svg' ); ?>" width="56" height="56" alt=""></span>
		<h2 class="sw-promo__title" id="sw-promo-title"><?php esc_html_e( 'PhoneixGuard + SiteWatcher', 'phoneixguard' ); ?></h2>
		<p class="sw-promo__lead"><?php esc_html_e( 'Your website, always watched.', 'phoneixguard' ); ?></p>
		<p class="sw-promo__sub"><?php esc_html_e( 'Get alerts, findings and history for this site in your SiteWatcher dashboard.', 'phoneixguard' ); ?></p>
		<ul class="sw-promo__list">
			<li><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><?php esc_html_e( 'Vulnerability alerts for your plugins, themes and core', 'phoneixguard' ); ?></li>
			<li><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><?php esc_html_e( 'File integrity and database change reports', 'phoneixguard' ); ?></li>
			<li><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><?php esc_html_e( 'Uptime and connector health monitoring', 'phoneixguard' ); ?></li>
			<li><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><?php esc_html_e( 'Security posture checks with clear fixes', 'phoneixguard' ); ?></li>
		</ul>
		<div class="sw-promo__plans">
			<p><strong><?php esc_html_e( '$29 / year', 'phoneixguard' ); ?></strong> <?php esc_html_e( '1 website', 'phoneixguard' ); ?></p>
			<p><strong><?php esc_html_e( '$25 / website / year', 'phoneixguard' ); ?></strong> <?php esc_html_e( '2 to 10 websites', 'phoneixguard' ); ?></p>
			<p><strong><?php esc_html_e( '$350 / year', 'phoneixguard' ); ?></strong> <?php esc_html_e( 'Unlimited websites', 'phoneixguard' ); ?></p>
			<p class="sw-promo__more"><?php esc_html_e( 'Need a custom plan? Contact us.', 'phoneixguard' ); ?></p>
		</div>
		<?php if ( '' !== $sw_cta ) : ?>
			<a class="sw-promo__btn" href="<?php echo esc_url( $sw_cta ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Get started', 'phoneixguard' ); ?> <span aria-hidden="true">&rarr;</span></a>
		<?php endif; ?>
		<p class="sw-promo__note"><?php esc_html_e( 'Launch offer: the first 100 WordPress websites get 12 months free. Every plan also starts with a 14-day free trial, no credit card required.', 'phoneixguard' ); ?></p>
		<div class="sw-promo__foot">
			<?php if ( '' !== $sw_refund ) : ?>
				<a href="<?php echo esc_url( $sw_refund ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Refund policy', 'phoneixguard' ); ?></a>
			<?php endif; ?>
		</div>
	</div>
</aside>
