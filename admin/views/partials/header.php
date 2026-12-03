<?php
/**
 * Common page header.
 *
 * @package PhoneixRise\PhoneixGuard
 *
 * @var string     $current_slug
 * @var array{type:string,message:string}|null $notice
 */

use PhoneixRise\PhoneixGuard\Admin\Admin;
use PhoneixRise\PhoneixGuard\Admin\CloudMessages;
use PhoneixRise\PhoneixGuard\Admin\Promo;
use PhoneixRise\PhoneixGuard\Connector\Connection;
use PhoneixRise\PhoneixGuard\Core\Environment;
use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

$sw_pages     = Admin::pages();
$sw_status    = Connection::status();
$sw_scan      = Options::setting( 'integrity_enabled' ) && 'phoneixguard-integrity' !== $current_slug ? Admin::running_scan() : null;
$sw_tz_offset = Util::site_tz_offset();
$sw_tz_label  = Util::site_tz_label();
CloudMessages::refresh(); // Cached; asks SiteWatcher at most once an hour.
?>
<div class="sw-brandbar">
	<div class="sw-brand">
		<span class="sw-brand__logo"><img src="<?php echo esc_url( PHONEIXGUARD_URL . 'admin/assets/images/phoneixguard-icon.svg' ); ?>" width="44" height="44" alt=""></span>
		<span class="sw-brand__text">
			<span class="sw-brand__name">Web<em>Fortify</em> <span class="sw-brand__by"><?php esc_html_e( 'by PhoneixRise Plugins', 'phoneixguard' ); ?></span></span>
			<span class="sw-tagline"><?php esc_html_e( 'Website Security & Protection', 'phoneixguard' ); ?></span>
		</span>
	</div>
	<h1 class="screen-reader-text"><?php echo esc_html( $sw_pages[ $current_slug ][0] ?? 'PhoneixGuard' ); ?></h1>
	<div class="sw-brandbar__end">
		<?php if ( $sw_scan ) : ?>
			<a class="sw-scan-pill" href="<?php echo esc_url( Admin::url( 'phoneixguard-integrity' ) ); ?>">
				<span class="sw-scan-pill__dot" aria-hidden="true"></span>
				<?php echo esc_html( $sw_scan['phase'] . ( null === $sw_scan['percent'] ? '' : ' ' . $sw_scan['percent'] . '%' ) ); ?>
			</a>
		<?php endif; ?>
		<span class="sw-status sw-status--<?php echo esc_attr( Admin::tone( $sw_status ) ); ?>"><span class="sw-status__dot" aria-hidden="true"></span><?php echo esc_html( Connection::label( $sw_status ) ); ?></span>
		<?php if ( Environment::dashboard_url() ) : ?>
			<a class="sw-btn sw-btn--ghost" href="<?php echo esc_url( Environment::dashboard_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open dashboard', 'phoneixguard' ); ?> <span class="dashicons dashicons-external" aria-hidden="true"></span></a>
		<?php endif; ?>
	</div>
</div>

<div class="sw-shell<?php echo Promo::visible() ? ' sw-shell--promo' : ''; ?>">
<nav class="sw-side" aria-label="<?php esc_attr_e( 'PhoneixGuard sections', 'phoneixguard' ); ?>">
	<?php foreach ( $sw_pages as $sw_slug => $sw_page ) : ?>
		<a href="<?php echo esc_url( Admin::url( $sw_slug ) ); ?>" class="sw-side__link<?php echo $sw_slug === $current_slug ? ' is-active' : ''; ?>"<?php echo $sw_slug === $current_slug ? ' aria-current="page"' : ''; ?>>
			<span class="dashicons dashicons-<?php echo esc_attr( $sw_page[2] ); ?>" aria-hidden="true"></span><?php echo esc_html( $sw_page[0] ); ?>
		</a>
	<?php endforeach; ?>
</nav>
<main class="sw-main">
<div class="sw-tz" id="sw-tz" data-site-offset="<?php echo esc_attr( (string) $sw_tz_offset ); ?>">
	<span class="dashicons dashicons-clock" aria-hidden="true"></span>
	<span class="sw-tz__part">
		<?php esc_html_e( 'Site time', 'phoneixguard' ); ?>
		<strong class="sw-tz__site"><?php echo esc_html( wp_date( (string) get_option( 'time_format' ) ) ); ?></strong>
		<span class="sw-tz__zone"><?php echo esc_html( $sw_tz_label . ( Util::utc_offset_label( $sw_tz_offset ) === $sw_tz_label ? '' : ' · ' . Util::utc_offset_label( $sw_tz_offset ) ) ); ?></span>
	</span>
	<span class="sw-tz__part sw-tz__you" hidden>
		<?php esc_html_e( 'Your time', 'phoneixguard' ); ?>
		<strong class="sw-tz__you-time"></strong>
		<span class="sw-tz__zone sw-tz__you-zone"></span>
	</span>
	<span class="sw-badge sw-badge--info sw-tz__diff" hidden></span>
	<span class="sw-tz__note"><?php esc_html_e( 'Times on these pages use the site time zone.', 'phoneixguard' ); ?>
		<a href="<?php echo esc_url( admin_url( 'options-general.php#timezone_string' ) ); ?>"><?php esc_html_e( 'Change', 'phoneixguard' ); ?></a>
	</span>
</div>


<?php if ( $notice ) : ?>
	<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible sw-notice"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
<?php endif; ?>

<?php if ( 'staging' === Environment::name() ) : ?>
	<div class="notice notice-info inline"><p><?php esc_html_e( 'This is a staging build of the connector. It communicates with the SiteWatcher staging environment.', 'phoneixguard' ); ?></p></div>
<?php endif; ?>

<?php
require PHONEIXGUARD_DIR . 'admin/views/partials/cloud-messages.php';
?>
