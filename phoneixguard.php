<?php
/**
 * Plugin Name:       PhoneixGuard – Website Security and Monitoring
 * Plugin URI:        https://sitewatcher.app/
 * Description:       Website Security & Protection. Connects your site to the SiteWatcher platform for security posture checks, vulnerability alerts, file integrity and uptime monitoring.
 * Version:           1.3.3
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            PhoneixRise Plugins
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       phoneixguard
 * Domain Path:       /languages
 *
 * @package PhoneixRise\PhoneixGuard
 */

defined( 'ABSPATH' ) || exit;

define( 'PHONEIXGUARD_VERSION', '1.3.3' );
define( 'PHONEIXGUARD_FILE', __FILE__ );
define( 'PHONEIXGUARD_DIR', plugin_dir_path( __FILE__ ) );
define( 'PHONEIXGUARD_URL', plugin_dir_url( __FILE__ ) );
define( 'PHONEIXGUARD_MIN_PHP', '7.4' );
define( 'PHONEIXGUARD_MIN_WP', '6.0' );

if ( version_compare( PHP_VERSION, PHONEIXGUARD_MIN_PHP, '<' ) ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>' . esc_html(
				sprintf(
					/* translators: %s: minimum PHP version. */
					__( 'PhoneixGuard requires PHP %s or later. The connector is inactive.', 'phoneixguard' ),
					PHONEIXGUARD_MIN_PHP
				)
			) . '</p></div>';
		}
	);
	return;
}

require_once PHONEIXGUARD_DIR . 'includes/Autoloader.php';
\PhoneixRise\PhoneixGuard\Autoloader::register();

register_activation_hook( __FILE__, array( \PhoneixRise\PhoneixGuard\Core\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \PhoneixRise\PhoneixGuard\Core\Deactivator::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( \PhoneixRise\PhoneixGuard\Core\Plugin::class, 'boot' ) );

// Performance self-test request (ADR-0041): start profiling now if the must-use loader
// didn't (no-op on every other request).
if ( isset( $_GET['phoneixguard_perf'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- one-time token checked by the profiler.
	\PhoneixRise\PhoneixGuard\Performance\Profiler::maybe_start( 'plugin' );
}
