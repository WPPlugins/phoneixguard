<?php
/**
 * Messages from SiteWatcher (flash announcements and plan upgrade prompts), ADR-0008.
 *
 * @package PhoneixRise\PhoneixGuard
 *
 * @var string $current_slug Current PhoneixGuard page slug (set by Admin::render).
 */

use PhoneixRise\PhoneixGuard\Admin\Admin;
use PhoneixRise\PhoneixGuard\Admin\CloudMessages;

defined( 'ABSPATH' ) || exit;

$sw_messages = CloudMessages::visible();
if ( ! $sw_messages ) {
	return;
}
?>
<div class="sw-cloud-messages" role="region" aria-label="<?php esc_attr_e( 'Messages from SiteWatcher', 'phoneixguard' ); ?>">
	<?php foreach ( $sw_messages as $sw_m ) : ?>
		<?php if ( 'upgrade' === $sw_m['kind'] ) : ?>
			<section class="sw-upgrade sw-upgrade--<?php echo esc_attr( $sw_m['tone'] ); ?>">
				<span class="sw-upgrade__icon dashicons dashicons-star-filled" aria-hidden="true"></span>
				<div class="sw-upgrade__text">
					<p class="sw-upgrade__eyebrow"><?php esc_html_e( 'Upgrade your plan', 'phoneixguard' ); ?></p>
					<h2 class="sw-upgrade__title"><?php echo esc_html( $sw_m['title'] ); ?></h2>
					<?php if ( '' !== $sw_m['body'] ) : ?>
						<p class="sw-upgrade__body"><?php echo wp_kses( $sw_m['body'], CloudMessages::allowed_html() ); ?></p>
					<?php endif; ?>
				</div>
				<div class="sw-upgrade__actions">
					<?php $sw_url = '' !== $sw_m['cta_url'] ? $sw_m['cta_url'] : CloudMessages::upgrade_url(); ?>
					<?php if ( '' !== $sw_url ) : ?>
						<a class="sw-btn sw-btn--primary" href="<?php echo esc_url( $sw_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( '' !== $sw_m['cta_label'] ? $sw_m['cta_label'] : __( 'See plans', 'phoneixguard' ) ); ?> <span class="dashicons dashicons-external" aria-hidden="true"></span></a>
					<?php endif; ?>
					<?php if ( $sw_m['dismissible'] ) : ?>
						<?php Admin::form_open( 'dismiss_message', $current_slug, 'sw-inline' ); ?>
							<input type="hidden" name="message_id" value="<?php echo esc_attr( $sw_m['id'] ); ?>">
							<button type="submit" class="sw-btn sw-btn--ghost"><?php esc_html_e( 'Not now', 'phoneixguard' ); ?></button>
						</form>
					<?php endif; ?>
				</div>
			</section>
		<?php else : ?>
			<section class="sw-flash sw-flash--<?php echo esc_attr( $sw_m['tone'] ); ?>">
				<div class="sw-flash__text">
					<h2 class="sw-flash__title"><?php echo esc_html( $sw_m['title'] ); ?></h2>
					<?php if ( '' !== $sw_m['body'] ) : ?>
						<p class="sw-flash__body"><?php echo wp_kses( $sw_m['body'], CloudMessages::allowed_html() ); ?></p>
					<?php endif; ?>
					<?php if ( '' !== $sw_m['cta_url'] ) : ?>
						<a class="sw-btn sw-btn--ghost sw-flash__cta" href="<?php echo esc_url( $sw_m['cta_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $sw_m['cta_label'] ); ?> <span class="dashicons dashicons-external" aria-hidden="true"></span></a>
					<?php endif; ?>
				</div>
				<?php if ( $sw_m['dismissible'] ) : ?>
					<?php Admin::form_open( 'dismiss_message', $current_slug, 'sw-inline' ); ?>
						<input type="hidden" name="message_id" value="<?php echo esc_attr( $sw_m['id'] ); ?>">
						<button type="submit" class="sw-flash__close" aria-label="<?php esc_attr_e( 'Dismiss this message', 'phoneixguard' ); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
					</form>
				<?php endif; ?>
			</section>
		<?php endif; ?>
	<?php endforeach; ?>
</div>
