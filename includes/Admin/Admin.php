<?php
/**
 * Admin menu, assets and view rendering.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Admin;

use PhoneixRise\PhoneixGuard\Connector\Connection;
use PhoneixRise\PhoneixGuard\Integrity\Scanner;

defined( 'ABSPATH' ) || exit;

/**
 * Native WordPress admin screens, all gated by manage_options.
 */
final class Admin {

	const CAPABILITY = 'manage_options';

	/**
	 * Page slug => [menu label, view, dashicon].
	 *
	 * @return array<string,array{0:string,1:string,2:string}>
	 */
	public static function pages(): array {
		return array(
			'phoneixguard'             => array( __( 'Overview', 'phoneixguard' ), 'overview', 'dashboard' ),
			'phoneixguard-connection'  => array( __( 'Connection', 'phoneixguard' ), 'connection', 'admin-links' ),
			'phoneixguard-security'    => array( __( 'Security', 'phoneixguard' ), 'security', 'shield' ),
			'phoneixguard-integrity'   => array( __( 'File Integrity', 'phoneixguard' ), 'integrity', 'media-code' ),
			'phoneixguard-inventory'   => array( __( 'Inventory', 'phoneixguard' ), 'inventory', 'archive' ),
			'phoneixguard-performance' => array( __( 'Performance', 'phoneixguard' ), 'performance', 'performance' ),
			'phoneixguard-events'      => array( __( 'Events', 'phoneixguard' ), 'events', 'list-view' ),
			'phoneixguard-settings'    => array( __( 'Settings', 'phoneixguard' ), 'settings', 'admin-generic' ),
			'phoneixguard-diagnostics' => array( __( 'Diagnostics', 'phoneixguard' ), 'diagnostics', 'admin-tools' ),
		);
	}

	/**
	 * Register hooks.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_head', array( __CLASS__, 'favicon' ) );
		add_action( 'admin_notices', array( __CLASS__, 'global_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'dashboard_messages' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PHONEIXGUARD_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Menus. A Settings → PhoneixGuard entry is also provided because the
	 * connector specification's customer flow refers to it (§4.1).
	 */
	public static function menu(): void {
		$pages = self::pages();
		add_menu_page(
			__( 'PhoneixGuard', 'phoneixguard' ),
			__( 'PhoneixGuard', 'phoneixguard' ),
			self::CAPABILITY,
			'phoneixguard',
			array( __CLASS__, 'render_current' ),
			self::menu_icon(),
			81
		);
		foreach ( $pages as $slug => $page ) {
			add_submenu_page( 'phoneixguard', $page[0] . ' ‹ PhoneixGuard', $page[0], self::CAPABILITY, $slug, array( __CLASS__, 'render_current' ) );
		}
		add_options_page(
			__( 'PhoneixGuard', 'phoneixguard' ),
			__( 'PhoneixGuard', 'phoneixguard' ),
			self::CAPABILITY,
			'phoneixguard-connect',
			array( __CLASS__, 'render_connect_alias' )
		);
	}

	/**
	 * Admin menu icon: the brand shield/eye/radar mark as a single-colour SVG, which
	 * WordPress recolours to match the admin colour scheme.
	 */
	public static function menu_icon(): string {
		return 'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" fill-rule="evenodd" d="M10 1 17.8 3.6v5.8c0 4.8-3.3 8-7.8 9.6C5.5 17.4 2.2 14.2 2.2 9.4V3.6zM4.6 11.3Q10 6.8 15.4 11.3 10 15.8 4.6 11.3zM10 9.2a2.1 2.1 0 1 0 0 4.2 2.1 2.1 0 0 0 0-4.2zM10 2.9a8.6 8.6 0 0 1 6 2.5l-.9.9A7.3 7.3 0 0 0 10 4.2zM10 5.4a6 6 0 0 1 4.2 1.7l-.9.9A4.7 4.7 0 0 0 10 6.7z"/></svg>' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WP menu icon data URI.
	}

	/**
	 * Brand favicon on SiteWatcher screens only (the site's own favicon elsewhere).
	 */
	public static function favicon(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'phoneixguard' ) ) {
			return;
		}
		echo '<link rel="icon" type="image/svg+xml" href="' . esc_url( PHONEIXGUARD_URL . 'admin/assets/images/favicon.svg' ) . '">' . "\n";
		echo '<link rel="alternate icon" type="image/png" sizes="32x32" href="' . esc_url( PHONEIXGUARD_URL . 'admin/assets/images/favicon-32x32.png' ) . '">' . "\n";
	}

	/**
	 * Plugins-list links.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url( 'phoneixguard-connection' ) ) . '">' . esc_html__( 'Connect', 'phoneixguard' ) . '</a>' );
		return $links;
	}

	/**
	 * Assets only on plugin screens.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ): void {
		if ( false === strpos( (string) $hook, 'phoneixguard' ) ) {
			return;
		}
		wp_enqueue_style( 'phoneixguard-admin', PHONEIXGUARD_URL . 'admin/assets/css/admin.css', array(), self::asset_version( 'admin/assets/css/admin.css' ) );
		wp_enqueue_script( 'phoneixguard-admin', PHONEIXGUARD_URL . 'admin/assets/js/admin.js', array(), self::asset_version( 'admin/assets/js/admin.js' ), true );
		// Only translatable UI strings are passed to JS - never credentials.
		wp_localize_script(
			'phoneixguard-admin',
			'phoneixguardAdmin',
			array(
				'confirmDisconnect' => __( 'Disconnect this site from SiteWatcher? Monitoring stops and the local credential is deleted.', 'phoneixguard' ),
				'confirmBaseline'   => __( 'Create a new integrity baseline? The current state of all monitored files will be accepted as known-good.', 'phoneixguard' ),
				'confirmDisable'    => __( 'Disable file integrity monitoring and delete the local baseline?', 'phoneixguard' ),
				'copied'            => __( 'Copied', 'phoneixguard' ),
				/* translators: 1: hours, 2: minutes. */
				'durHm'             => __( '%1$d h %2$d min', 'phoneixguard' ),
				/* translators: %d: hours. */
				'durH'              => __( '%d h', 'phoneixguard' ),
				/* translators: 1: minutes, 2: seconds. */
				'durMs'             => __( '%1$d min %2$d s', 'phoneixguard' ),
				/* translators: %d: minutes. */
				'durM'              => __( '%d min', 'phoneixguard' ),
				/* translators: %d: seconds. */
				'durS'              => __( '%d s', 'phoneixguard' ),
				'scan'              => array(
					'phases'         => self::scan_phase_labels(),
					/* translators: %s: duration, e.g. "3 min 20 s". */
					'elapsed'        => __( 'Elapsed %s', 'phoneixguard' ),
					/* translators: %s: duration, e.g. "3 min 20 s". */
					'remaining'      => __( '· about %s left', 'phoneixguard' ),
					'lessThanMinute' => __( '· less than a minute left', 'phoneixguard' ),
					'estimating'     => __( '· estimating time remaining…', 'phoneixguard' ),
					'firstScan'      => __( '· first scan: no estimate yet, it becomes the baseline', 'phoneixguard' ),
					'finishing'      => __( '· almost done', 'phoneixguard' ),
					'done'           => __( 'Scan complete', 'phoneixguard' ),
					'loadingResults' => __( 'Loading results…', 'phoneixguard' ),
					'background'     => __( '· live updates paused; the scan continues in the background. Reload to check progress.', 'phoneixguard' ),
				),
				'tz'                => array(
					/* translators: %s: time difference, e.g. "5 h 30 min". */
					'ahead'  => __( 'You are %s ahead of the site', 'phoneixguard' ),
					/* translators: %s: time difference, e.g. "5 h 30 min". */
					'behind' => __( 'You are %s behind the site', 'phoneixguard' ),
					'same'   => __( 'Same time zone as the site', 'phoneixguard' ),
				),
			)
		);
	}

	/**
	 * Cache-busting version: plugin version plus the file's modification time,
	 * so browsers fetch new CSS/JS after an update even when the version
	 * number is unchanged (as with repeated staging builds).
	 *
	 * @param string $relative Path inside the plugin.
	 */
	public static function asset_version( string $relative ): string {
		$mtime = @filemtime( PHONEIXGUARD_DIR . $relative ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file just means no suffix.
		return PHONEIXGUARD_VERSION . ( $mtime ? '.' . $mtime : '' );
	}

	/**
	 * Scan phase => label.
	 *
	 * @return array<string,string>
	 */
	public static function scan_phase_labels(): array {
		return array(
			'walk'      => __( 'Scanning files…', 'phoneixguard' ),
			'deletions' => __( 'Checking for deleted files…', 'phoneixguard' ),
			'final'     => __( 'Finalising results…', 'phoneixguard' ),
		);
	}

	/**
	 * Live scan numbers for the Integrity screen (initial render and AJAX).
	 * Counts only: no paths or file data.
	 *
	 * @param array<string,mixed> $p Scanner::progress().
	 * @return array{status:string,phase:string,files:int,hashed:int,skipped:int,dirs:int,batches:int,started_at:int,now:int,expected:int}
	 */
	public static function scan_live( array $p ): array {
		$counts = is_array( $p['counts'] ?? null ) ? $p['counts'] : array();
		$last   = is_array( $p['last_scan'] ?? null ) && is_array( $p['last_scan']['counts'] ?? null ) ? $p['last_scan']['counts'] : array();
		return array(
			'status'     => (string) ( $p['status'] ?? '' ),
			'phase'      => (string) ( $p['phase'] ?? 'walk' ),
			'files'      => (int) ( $counts['files_seen'] ?? 0 ),
			'hashed'     => (int) ( $counts['hashed'] ?? 0 ),
			'skipped'    => (int) ( $counts['skipped'] ?? 0 ),
			'dirs'       => (int) ( $p['pending_dirs'] ?? 0 ),
			'batches'    => (int) ( $p['batches'] ?? 0 ),
			'started_at' => (int) ( $p['started_at'] ?? 0 ),
			'now'        => time(),
			// The previous complete scan's file count is the best size estimate.
			'expected'   => (int) ( $last['files_seen'] ?? 0 ),
		);
	}

	/**
	 * Percent complete, or null while there is nothing to estimate against
	 * (first scan). Mirrors percent() in admin.js.
	 *
	 * @param array<string,mixed> $live Output of scan_live().
	 */
	public static function scan_percent( array $live ): ?int {
		if ( 'final' === $live['phase'] ) {
			return 100;
		}
		if ( 'deletions' === $live['phase'] ) {
			return 99;
		}
		if ( (int) $live['expected'] <= 0 ) {
			return null;
		}
		return (int) min( 99, floor( (int) $live['files'] / (int) $live['expected'] * 100 ) );
	}

	/**
	 * Running scan summary for the header pill, or null.
	 *
	 * @return array{percent:int|null,phase:string}|null
	 */
	public static function running_scan(): ?array {
		$p = Scanner::progress();
		if ( 'running' !== $p['status'] ) {
			return null;
		}
		$live   = self::scan_live( $p );
		$labels = self::scan_phase_labels();
		return array(
			'percent' => self::scan_percent( $live ),
			'phase'   => $labels[ $live['phase'] ] ?? $labels['walk'],
		);
	}

	/**
	 * Notice on non-plugin admin screens when attention is needed.
	 */
	public static function global_notice(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && false !== strpos( (string) $screen->id, 'phoneixguard' ) ) {
			return;
		}
		if ( Connection::ACTION_REQUIRED === Connection::status() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'PhoneixGuard: the connector needs attention.', 'phoneixguard' ) . ' <a href="' . esc_url( self::url( 'phoneixguard-connection' ) ) . '">' . esc_html__( 'Review connection', 'phoneixguard' ) . '</a></p></div>';
		}
	}

	/**
	 * Flash announcements from SiteWatcher on the main WordPress Dashboard.
	 *
	 * Only dismissible *flash* messages are shown here (never plan or upgrade
	 * prompts), only to users who manage PhoneixGuard, and only from the local
	 * cache: no network request is made while the Dashboard renders.
	 */
	public static function dashboard_messages(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'dashboard' !== $screen->id ) {
			return;
		}
		foreach ( CloudMessages::visible() as $m ) {
			if ( 'flash' !== $m['kind'] || ! $m['dismissible'] ) {
				continue;
			}
			$type = array(
				'info'     => 'info',
				'success'  => 'success',
				'warning'  => 'warning',
				'critical' => 'error',
			);
			echo '<div class="notice notice-' . esc_attr( $type[ $m['tone'] ] ?? 'info' ) . ' phoneixguard-dash-notice"><p><strong>' . esc_html__( 'PhoneixGuard:', 'phoneixguard' ) . ' ' . esc_html( $m['title'] ) . '</strong>';
			if ( '' !== $m['body'] ) {
				echo '<br>' . wp_kses( $m['body'], CloudMessages::allowed_html() );
			}
			echo '</p><div style="display:flex;align-items:center;gap:12px;margin:0 0 10px">';
			if ( '' !== $m['cta_url'] ) {
				echo '<a class="button button-secondary" href="' . esc_url( $m['cta_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $m['cta_label'] ) . '</a> ';
			}
			self::form_open( 'dismiss_message', Actions::RETURN_DASHBOARD, 'phoneixguard-inline-form' );
			echo '<input type="hidden" name="message_id" value="' . esc_attr( $m['id'] ) . '">';
			echo '<button type="submit" class="button-link">' . esc_html__( 'Dismiss', 'phoneixguard' ) . '</button></form>';
			echo '</div></div>';
		}
	}

	/**
	 * Admin URL for a page.
	 *
	 * @param string $slug Page slug.
	 */
	public static function url( string $slug ): string {
		return admin_url( 'admin.php?page=' . rawurlencode( $slug ) );
	}

	/**
	 * Render the page matching ?page=.
	 */
	public static function render_current(): void {
		$slug  = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : 'phoneixguard'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
		$pages = self::pages();
		if ( ! isset( $pages[ $slug ] ) ) {
			$slug = 'phoneixguard';
		}
		self::render( $pages[ $slug ][1], $slug );
	}

	/**
	 * Settings → PhoneixGuard alias renders the connection page.
	 */
	public static function render_connect_alias(): void {
		self::render( 'connection', 'phoneixguard-connection' );
	}

	/**
	 * Render a view inside the common layout.
	 *
	 * @param string $view View name.
	 * @param string $slug Current page slug.
	 */
	public static function render( string $view, string $slug ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'phoneixguard' ), 403 );
		}
		$allowed = array( 'overview', 'connection', 'security', 'integrity', 'inventory', 'performance', 'events', 'settings', 'diagnostics' );
		if ( ! in_array( $view, $allowed, true ) ) {
			return;
		}
		$current_slug = $slug;
		$notice       = Notices::pop();
		echo '<div class="wrap phoneixguard-wrap">';
		include PHONEIXGUARD_DIR . 'admin/views/partials/header.php';
		include PHONEIXGUARD_DIR . 'admin/views/' . $view . '.php';
		echo '</main>';
		if ( Promo::visible() ) {
			include PHONEIXGUARD_DIR . 'admin/views/partials/promo.php';
		}
		echo '</div></div>';
	}

	/**
	 * Opening tag + nonce + action for an admin-post form.
	 *
	 * @param string $action Action name (without prefix).
	 * @param string $return_page Page slug to return to.
	 * @param string $css_class  Form CSS class.
	 */
	public static function form_open( string $action, string $return_page, string $css_class = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="' . esc_attr( trim( 'phoneixguard-form ' . $css_class ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( 'phoneixguard_' . $action ) . '">';
		echo '<input type="hidden" name="phoneixguard_return" value="' . esc_attr( $return_page ) . '">';
		wp_nonce_field( 'phoneixguard_' . $action );
	}

	/**
	 * Status badge.
	 *
	 * @param string $status Status key.
	 * @param string $label  Label.
	 */
	public static function badge( string $status, string $label = '' ): string {
		return '<span class="sw-badge sw-badge--' . esc_attr( self::tone( $status ) ) . '">' . esc_html( '' === $label ? $status : $label ) . '</span>';
	}

	/**
	 * Visual tone (good, warn, bad, info, neutral) for a status value.
	 *
	 * @param string $status Status.
	 */
	public static function tone( string $status ): string {
		$map = array(
			'connected'          => 'good',
			'pass'               => 'good',
			'completed'          => 'good',
			'action_required'    => 'warn',
			'pending_revocation' => 'warn',
			'unknown'            => 'neutral',
			'not_applicable'     => 'neutral',
			'running'            => 'info',
			'fail'               => 'bad',
			'failed'             => 'bad',
			'disconnected'       => 'neutral',
		);
		return isset( $map[ $status ] ) ? $map[ $status ] : 'neutral';
	}
}
