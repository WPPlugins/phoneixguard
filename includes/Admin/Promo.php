<?php
/**
 * Subscription information panel on PhoneixGuard's own screens.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Admin;

use PhoneixRise\PhoneixGuard\Core\Environment;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the SiteWatcher plans in a sidebar on PhoneixGuard screens until the
 * workspace has a paid plan.
 *
 * WordPress.org guidelines: this is information about the external service, not
 * a lock. Every plugin feature works the same whether or not it is shown, it is
 * never shown outside PhoneixGuard's own screens, and administrators can hide it
 * with the `phoneixguard_show_promo` filter.
 */
final class Promo {

	/**
	 * Show the panel on this request?
	 */
	public static function visible(): bool {
		$cache = CloudMessages::cached();
		$show  = empty( $cache['plan']['paid'] );
		/**
		 * Filters whether the SiteWatcher plans panel is shown on PhoneixGuard screens.
		 *
		 * @param bool $show True while the workspace has no paid plan (or the site is not connected).
		 */
		return (bool) apply_filters( 'phoneixguard_show_promo', $show );
	}

	/**
	 * Where "Get started" goes: the upgrade URL from SiteWatcher, else the dashboard.
	 */
	public static function cta_url(): string {
		$url = CloudMessages::upgrade_url();
		return '' !== $url ? $url : Environment::dashboard_url();
	}

	/**
	 * Refund policy page on the SiteWatcher website.
	 */
	public static function refund_url(): string {
		$base = Environment::dashboard_url();
		return '' === $base ? '' : trailingslashit( $base ) . 'refund-policy';
	}
}
