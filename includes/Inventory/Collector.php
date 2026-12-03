<?php
/**
 * WordPress technical inventory (SW-CON-WP-04 §6.1).
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Inventory;

use PhoneixRise\PhoneixGuard\API\Schema;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Collects only allowlisted metadata. No network calls: update availability
 * comes from WordPress's own cached update transients.
 */
final class Collector {

	const MAX_ITEMS = 1000;

	/**
	 * Collect the transmitted inventory.
	 *
	 * @return array<string,mixed>
	 */
	public static function collect(): array {
		global $wp_version;
		$errors = array();

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		// Server rejects duplicate slugs/stylesheets: keep the first (active wins).
		$plugins           = array();
		$truncated_plugins = false;
		try {
			$updates = get_site_transient( 'update_plugins' );
			$pending = ( is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) ) ? $updates->response : array();
			$known   = is_object( $updates ) && isset( $updates->last_checked );
			foreach ( get_plugins() as $file => $header ) {
				$slug = self::plugin_slug( (string) $file );
				if ( '' === $slug ) {
					continue;
				}
				$active = is_plugin_active( $file );
				if ( isset( $plugins[ $slug ] ) ) {
					if ( $active && ! $plugins[ $slug ]['active'] ) {
						$plugins[ $slug ]['active'] = true;
					}
					continue;
				}
				if ( count( $plugins ) >= Schema::MAX_COMPONENTS ) {
					$truncated_plugins = true;
					break;
				}
				$plugins[ $slug ] = array(
					'slug'             => $slug,
					'version'          => Schema::version_or_null( self::clean_version( isset( $header['Version'] ) ? (string) $header['Version'] : '' ) ),
					'active'           => $active,
					'network_active'   => is_multisite() && is_plugin_active_for_network( $file ),
					'update_available' => $known ? isset( $pending[ $file ] ) : null,
				);
			}
		} catch ( \Throwable $e ) {
			$errors[] = 'plugins_unavailable';
		}

		$themes           = array();
		$truncated_themes = false;
		try {
			$updates    = get_site_transient( 'update_themes' );
			$pending    = ( is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) ) ? $updates->response : array();
			$known      = is_object( $updates ) && isset( $updates->last_checked );
			$stylesheet = get_stylesheet();
			$template   = get_template();
			foreach ( wp_get_themes() as $slug => $theme ) {
				$slug = (string) substr( (string) preg_replace( '/[\x00-\x1F]/', '', (string) $slug ), 0, 200 );
				if ( '' === $slug || isset( $themes[ $slug ] ) ) {
					continue;
				}
				if ( count( $themes ) >= Schema::MAX_COMPONENTS ) {
					$truncated_themes = true;
					break;
				}
				$themes[ $slug ] = array(
					'stylesheet'       => $slug,
					'version'          => Schema::version_or_null( self::clean_version( (string) $theme->get( 'Version' ) ) ),
					'active'           => ( $slug === $stylesheet || $slug === $template ),
					'update_available' => $known ? isset( $pending[ $slug ] ) : null,
				);
			}
		} catch ( \Throwable $e ) {
			$errors[] = 'themes_unavailable';
		}

		$locale = (string) substr( (string) get_locale(), 0, 20 );
		return array(
			'wordpress' => array(
				'version'            => Schema::version_or_null( (string) $wp_version ) ?? 'unknown',
				'locale'             => '' === $locale ? null : $locale,
				'multisite'          => is_multisite(),
				// Site time zone (server ADR-0035): lets the dashboard show the site's
				// zone next to the workspace's. Configuration, not personal data.
				'timezone'           => Util::site_tz_name(),
				'utc_offset_minutes' => Util::site_tz_offset_minutes(),
			),
			'runtime'   => array(
				'php_version'       => PHP_VERSION,
				'web_server_family' => self::web_server_family(),
			),
			'plugins'   => array_values( $plugins ),
			'themes'    => array_values( $themes ),
			'truncated' => array(
				'plugins' => $truncated_plugins || in_array( 'plugins_unavailable', $errors, true ),
				'themes'  => $truncated_themes || in_array( 'themes_unavailable', $errors, true ),
			),
			'errors'    => $errors,
		);
	}

	/**
	 * Richer local-only view for the Inventory admin screen (names, db info, memory).
	 * Never transmitted.
	 *
	 * @return array<string,mixed>
	 */
	public static function local_view(): array {
		global $wpdb, $wp_version;
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugin_updates = get_site_transient( 'update_plugins' );
		$theme_updates  = get_site_transient( 'update_themes' );
		$core_updates   = get_site_transient( 'update_core' );

		$plugins = array();
		foreach ( get_plugins() as $file => $h ) {
			$plugins[] = array(
				'name'        => isset( $h['Name'] ) ? $h['Name'] : $file,
				'slug'        => self::plugin_slug( (string) $file ),
				'version'     => isset( $h['Version'] ) ? $h['Version'] : '',
				'active'      => is_plugin_active( $file ),
				'new_version' => ( is_object( $plugin_updates ) && isset( $plugin_updates->response[ $file ]->new_version ) ) ? (string) $plugin_updates->response[ $file ]->new_version : '',
			);
		}
		$themes = array();
		foreach ( wp_get_themes() as $slug => $t ) {
			$themes[] = array(
				'name'        => (string) $t->get( 'Name' ),
				'slug'        => (string) $slug,
				'version'     => (string) $t->get( 'Version' ),
				'active'      => ( get_stylesheet() === $slug || get_template() === $slug ),
				'new_version' => ( is_object( $theme_updates ) && isset( $theme_updates->response[ $slug ]['new_version'] ) ) ? (string) $theme_updates->response[ $slug ]['new_version'] : '',
			);
		}

		$core_update = '';
		if ( is_object( $core_updates ) && ! empty( $core_updates->updates ) && is_array( $core_updates->updates ) ) {
			foreach ( $core_updates->updates as $offer ) {
				if ( isset( $offer->response, $offer->current ) && 'upgrade' === $offer->response ) {
					$core_update = (string) $offer->current;
					break;
				}
			}
		}

		$db_server = method_exists( $wpdb, 'db_server_info' ) ? (string) $wpdb->db_server_info() : '';
		return array(
			'wordpress'   => (string) $wp_version,
			'core_update' => $core_update,
			'locale'      => get_locale(),
			'php'         => PHP_VERSION,
			'web_server'  => self::web_server_family(),
			'db_engine'   => false !== stripos( $db_server, 'mariadb' ) ? 'MariaDB' : 'MySQL',
			'db_version'  => method_exists( $wpdb, 'db_version' ) ? (string) $wpdb->db_version() : '',
			'memory'      => defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : '',
			'php_memory'  => (string) ini_get( 'memory_limit' ),
			'multisite'   => is_multisite(),
			'plugins'     => $plugins,
			'themes'      => $themes,
		);
	}

	/**
	 * "akismet/akismet.php" => "akismet"; "hello.php" => "hello".
	 *
	 * @param string $file Plugin basename.
	 */
	public static function plugin_slug( string $file ): string {
		$file = str_replace( '\\', '/', $file );
		$dir  = dirname( $file );
		$slug = ( '.' === $dir || '' === $dir ) ? basename( $file, '.php' ) : $dir;
		return substr( (string) preg_replace( '/[^A-Za-z0-9._\-]/', '', $slug ), 0, 200 );
	}

	/**
	 * Version strings are header text; keep them bounded and plain.
	 *
	 * @param string $version Raw version.
	 */
	public static function clean_version( string $version ): string {
		return substr( (string) preg_replace( '/[^A-Za-z0-9.+\-_]/', '', $version ), 0, 64 );
	}

	/**
	 * Coarse web-server family only (never full banner).
	 */
	public static function web_server_family(): string {
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) ) : '';
		if ( '' === $software ) {
			return 'unknown';
		}
		// Server enum: apache | nginx | litespeed | iis | other | unknown.
		foreach ( array(
			'litespeed'     => 'litespeed',
			'nginx'         => 'nginx',
			'apache'        => 'apache',
			'microsoft-iis' => 'iis',
		) as $needle => $family ) {
			if ( false !== strpos( $software, $needle ) ) {
				return $family;
			}
		}
		return 'other';
	}
}
