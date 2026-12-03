<?php
/**
 * Uninstall: best-effort cloud notification, then remove plugin-owned data.
 *
 * Never deletes site files, posts, users or any non-plugin data, and never
 * deletes cloud-side records.
 *
 * @package PhoneixRise\PhoneixGuard
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! defined( 'PHONEIXGUARD_VERSION' ) ) {
	define( 'PHONEIXGUARD_VERSION', '1.3.3' );
}
if ( ! defined( 'PHONEIXGUARD_FILE' ) ) {
	define( 'PHONEIXGUARD_FILE', __DIR__ . '/phoneixguard.php' );
}

require_once __DIR__ . '/includes/Autoloader.php';
\PhoneixRise\PhoneixGuard\Autoloader::register();

use PhoneixRise\PhoneixGuard\Authentication\CredentialStore;
use PhoneixRise\PhoneixGuard\Connector\Pairing;
use PhoneixRise\PhoneixGuard\Core\Lock;
use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Integrity\HashIndex;
use PhoneixRise\PhoneixGuard\Integrity\LineIndex;
use PhoneixRise\PhoneixGuard\Scheduler\Scheduler;

try {
	$phoneixguard_delete_all = (bool) Options::setting( 'delete_data_on_uninstall' );

	// Best effort: notify SiteWatcher (bounded by the client timeout).
	if ( CredentialStore::has() ) {
		Pairing::disconnect( 'uninstall' );
	}
} catch ( \Throwable $e ) {
	$phoneixguard_delete_all = true;
}

// Always: the performance self-test's must-use loader and state (ADR-0041).
\PhoneixRise\PhoneixGuard\Performance\SelfTest::cleanup();

// Always: schedules, locks and the local secret.
foreach ( Scheduler::hooks() as $phoneixguard_hook ) {
	wp_clear_scheduled_hook( $phoneixguard_hook );
}
foreach ( Lock::names() as $phoneixguard_lock ) {
	delete_option( Options::LOCK_PREFIX . $phoneixguard_lock );
}
delete_option( Options::CREDENTIAL );

if ( $phoneixguard_delete_all ) {
	foreach ( Options::owned_keys() as $phoneixguard_key ) {
		delete_option( $phoneixguard_key );
	}
	foreach ( array( 'b', 'c' ) as $phoneixguard_set ) {
		( new HashIndex( $phoneixguard_set ) )->clear();
	}
	( new LineIndex() )->clear();
	delete_metadata( 'user', 0, 'phoneixguard_dismissed_messages', '', true );
	global $wpdb;
	// Per-user notice transients created by this plugin only.
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_sitewatcher_notice_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_sitewatcher_notice_' ) . '%'
		)
	);
}
