<?php
/**
 * WordPress hooks that produce connector events (03 §5.7) or trigger re-syncs.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Events;

use PhoneixRise\PhoneixGuard\API\Schema;
use PhoneixRise\PhoneixGuard\Inventory\Collector;
use PhoneixRise\PhoneixGuard\Scheduler\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Coverage is best-effort: direct DB edits, changes while the plugin is
 * inactive, mu-plugin ordering and host-level actions may not be observed.
 * No passwords, cookies, names, emails, login IPs or failed logins.
 *
 * Changes the server has no event type for (plugin/core updates, theme
 * install/delete, security-relevant settings) are reflected through the
 * inventory and posture re-sync they schedule.
 */
final class EventHooks {

	/** Settings that affect posture rules; a change triggers a posture re-sync. */
	const WATCHED_OPTIONS = array( 'users_can_register', 'default_role', 'siteurl', 'home' );

	/**
	 * Register hooks.
	 */
	public static function register(): void {
		add_action( 'activated_plugin', array( __CLASS__, 'plugin_activated' ) );
		add_action( 'deactivated_plugin', array( __CLASS__, 'plugin_deactivated' ) );
		add_action( 'deleted_plugin', array( __CLASS__, 'plugin_deleted' ), 10, 2 );
		add_filter( 'upgrader_pre_install', array( __CLASS__, 'before_install' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'upgrader_complete' ), 10, 2 );
		add_action( 'switch_theme', array( __CLASS__, 'theme_switched' ), 10, 2 );
		add_action( 'deleted_theme', array( __CLASS__, 'resync' ) );
		add_action( '_core_updated_successfully', array( __CLASS__, 'resync' ) );
		add_action( 'user_register', array( __CLASS__, 'user_registered' ), 10, 1 );
		add_action( 'delete_user', array( __CLASS__, 'user_deleting' ), 10, 1 );
		add_action( 'set_user_role', array( __CLASS__, 'user_role_set' ), 10, 3 );
		add_action( 'add_user_role', array( __CLASS__, 'user_role_added' ), 10, 2 );
		add_action( 'remove_user_role', array( __CLASS__, 'user_role_removed' ), 10, 2 );
		foreach ( self::WATCHED_OPTIONS as $option ) {
			add_action( 'update_option_' . $option, array( __CLASS__, 'resync' ) );
		}
	}

	/**
	 * Schedule an inventory + posture refresh.
	 */
	public static function resync(): void {
		Scheduler::schedule_resync();
	}

	/**
	 * Plugin activated.
	 *
	 * @param string $plugin Basename.
	 */
	public static function plugin_activated( $plugin ): void {
		self::plugin_event( 'plugin.activated', (string) $plugin );
	}

	/**
	 * Plugin deactivated.
	 *
	 * @param string $plugin Basename.
	 */
	public static function plugin_deactivated( $plugin ): void {
		if ( plugin_basename( PHONEIXGUARD_FILE ) === $plugin ) {
			return; // Our own deactivation stops the connector.
		}
		self::plugin_event( 'plugin.deactivated', (string) $plugin );
	}

	/**
	 * Plugin deleted.
	 *
	 * @param string $plugin  Basename.
	 * @param bool   $deleted Success.
	 */
	public static function plugin_deleted( $plugin, $deleted = true ): void {
		if ( $deleted ) {
			EventRecorder::record( 'plugin.deleted', array( 'slug' => Collector::plugin_slug( (string) $plugin ) ), (string) $plugin );
			self::resync();
		}
	}

	/**
	 * Plugin slugs present before an upgrader "install" ran, or null when
	 * none is in progress. Lets a ZIP upload that replaces an existing plugin
	 * ("Replace current with uploaded", `wp plugin install --force`) be told
	 * apart from a new install: WordPress reports both as action "install".
	 *
	 * @var array<string,true>|null
	 */
	private static $plugins_before_install = null;

	/**
	 * Remember which plugins exist before an upgrader install starts.
	 *
	 * @param mixed $response   Filter value (passed through).
	 * @param mixed $hook_extra Hook extra (array from core; other callers may pass anything).
	 * @return mixed
	 */
	public static function before_install( $response, $hook_extra = array() ) {
		if ( is_array( $hook_extra ) && 'plugin' === ( $hook_extra['type'] ?? '' ) && 'install' === ( $hook_extra['action'] ?? '' ) ) {
			if ( ! function_exists( 'get_plugins' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			if ( function_exists( 'get_plugins' ) ) {
				self::$plugins_before_install = array();
				foreach ( array_keys( get_plugins() ) as $file ) {
					self::$plugins_before_install[ Collector::plugin_slug( (string) $file ) ] = true;
				}
			}
		}
		return $response;
	}

	/**
	 * Install/update via the upgrader.
	 *
	 * @param mixed $upgrader Upgrader instance (checked before use).
	 * @param mixed $extra    Hook extra (array from core; other callers may pass anything).
	 */
	public static function upgrader_complete( $upgrader, $extra ): void {
		if ( ! is_array( $extra ) || empty( $extra['type'] ) || empty( $extra['action'] ) ) {
			return;
		}
		$type   = (string) $extra['type'];
		$action = (string) $extra['action'];
		if ( 'plugin' === $type && 'install' === $action ) {
			$plugin = '';
			if ( ! empty( $extra['plugin'] ) ) {
				$plugin = (string) $extra['plugin'];
			} elseif ( is_object( $upgrader ) && method_exists( $upgrader, 'plugin_info' ) ) {
				$plugin = (string) $upgrader->plugin_info();
			}
			$before                       = self::$plugins_before_install;
			self::$plugins_before_install = null;
			$replaced                     = null !== $before && '' !== $plugin && isset( $before[ Collector::plugin_slug( $plugin ) ] );
			// A replaced plugin is an update. The server has no event type for
			// that, so the re-sync below reports the new version instead.
			if ( '' !== $plugin && ! $replaced ) {
				self::plugin_event( 'plugin.installed', $plugin );
			}
		} elseif ( 'theme' === $type && 'update' === $action ) {
			$themes = ! empty( $extra['themes'] ) && is_array( $extra['themes'] ) ? $extra['themes'] : ( ! empty( $extra['theme'] ) ? array( $extra['theme'] ) : array() );
			foreach ( array_slice( $themes, 0, 50 ) as $slug ) {
				$theme = wp_get_theme( (string) $slug );
				EventRecorder::record(
					'theme.updated',
					array(
						'slug'    => self::slug( (string) $slug ),
						'version' => Schema::version_or_null( Collector::clean_version( (string) $theme->get( 'Version' ) ) ),
					),
					(string) $slug
				);
			}
		}
		self::resync();
	}

	/**
	 * Theme switched.
	 *
	 * @param string    $new_name  Name.
	 * @param \WP_Theme $new_theme New.
	 */
	public static function theme_switched( $new_name, $new_theme = null ): void {
		$slug = is_object( $new_theme ) ? (string) $new_theme->get_stylesheet() : (string) get_stylesheet();
		$ver  = is_object( $new_theme ) ? (string) $new_theme->get( 'Version' ) : '';
		EventRecorder::record(
			'theme.activated',
			array(
				'slug'    => self::slug( $slug ),
				'version' => Schema::version_or_null( Collector::clean_version( $ver ) ),
			),
			$slug
		);
		self::resync();
	}

	/**
	 * New administrator account.
	 *
	 * @param int $user_id User id.
	 */
	public static function user_registered( $user_id ): void {
		$user = get_userdata( (int) $user_id );
		if ( $user && in_array( 'administrator', (array) $user->roles, true ) ) {
			EventRecorder::record( 'admin.created', array( 'target_ref' => EventRecorder::pseudonym( (int) $user_id ) ), 'u' . (int) $user_id );
			self::resync();
		}
	}

	/**
	 * Administrator account about to be deleted.
	 *
	 * @param int $user_id User id.
	 */
	public static function user_deleting( $user_id ): void {
		$user = get_userdata( (int) $user_id );
		if ( $user && in_array( 'administrator', (array) $user->roles, true ) ) {
			EventRecorder::record( 'admin.deleted', array( 'target_ref' => EventRecorder::pseudonym( (int) $user_id ) ), 'u' . (int) $user_id );
			self::resync();
		}
	}

	/**
	 * Role set (only when the administrator role is involved).
	 *
	 * @param int      $user_id   User.
	 * @param string   $role      New role.
	 * @param string[] $old_roles Old roles.
	 */
	public static function user_role_set( $user_id, $role, $old_roles = array() ): void {
		self::$set_role_seen[ (int) $user_id ] = true;
		$old_roles                             = array_values( array_filter( array_map( 'sanitize_key', (array) $old_roles ) ) );
		$role                                  = sanitize_key( (string) $role );
		if ( 'administrator' !== $role && ! in_array( 'administrator', $old_roles, true ) ) {
			return;
		}
		if ( array( $role ) === $old_roles ) {
			return;
		}
		// wp_insert_user() calls set_role() BEFORE firing user_register, so a
		// brand-new account arrives here with no old roles: admin.created covers it.
		if ( ! $old_roles && self::is_new_user( (int) $user_id ) ) {
			return;
		}
		self::role_event( (int) $user_id, '' === $role ? array() : array( $role ), $old_roles );
	}

	/**
	 * Role added.
	 *
	 * @param int    $user_id User.
	 * @param string $role    Role.
	 */
	public static function user_role_added( $user_id, $role ): void {
		if ( 'administrator' === $role && ! self::is_new_user( (int) $user_id ) ) {
			self::defer_role_change( (int) $user_id, array( 'administrator' ), array() );
		}
	}

	/**
	 * Role removed.
	 *
	 * @param int    $user_id User.
	 * @param string $role    Role.
	 */
	public static function user_role_removed( $user_id, $role ): void {
		if ( 'administrator' === $role ) {
			self::defer_role_change( (int) $user_id, array(), array( 'administrator' ) );
		}
	}

	/**
	 * Users whose role change was already reported via set_user_role this request.
	 *
	 * @var array<int,bool>
	 */
	private static $set_role_seen = array();

	/**
	 * Role changes from add_role()/remove_role() waiting for the end of the request.
	 *
	 * @var array<int,array{0:string[],1:string[]}>
	 */
	private static $pending_roles = array();

	/**
	 * WP_User::set_role() fires add_user_role/remove_user_role BEFORE
	 * set_user_role, so these hooks can't tell a standalone add_role() call
	 * from part of set_role(). Defer to shutdown and drop users that
	 * set_user_role already reported.
	 *
	 * @param int      $user_id   User.
	 * @param string[] $new_roles Added.
	 * @param string[] $old_roles Removed.
	 */
	private static function defer_role_change( int $user_id, array $new_roles, array $old_roles ): void {
		if ( ! self::$pending_roles ) {
			add_action( 'shutdown', array( __CLASS__, 'flush_role_changes' ), 1 );
		}
		$prev                            = isset( self::$pending_roles[ $user_id ] ) ? self::$pending_roles[ $user_id ] : array( array(), array() );
		self::$pending_roles[ $user_id ] = array( array_unique( array_merge( $prev[0], $new_roles ) ), array_unique( array_merge( $prev[1], $old_roles ) ) );
	}

	/**
	 * Emit deferred add_role()/remove_role() changes.
	 */
	public static function flush_role_changes(): void {
		foreach ( self::$pending_roles as $user_id => $change ) {
			if ( empty( self::$set_role_seen[ $user_id ] ) ) {
				self::role_event( $user_id, array_values( $change[0] ), array_values( $change[1] ) );
			}
		}
		self::$pending_roles = array();
	}

	/**
	 * Plugin event helper.
	 *
	 * @param string $type   Type.
	 * @param string $plugin Basename.
	 */
	private static function plugin_event( string $type, string $plugin ): void {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$version = '';
		$file    = WP_PLUGIN_DIR . '/' . $plugin;
		if ( '' !== $plugin && false === strpos( $plugin, '..' ) && is_readable( $file ) ) {
			$data    = get_plugin_data( $file, false, false );
			$version = Collector::clean_version( (string) $data['Version'] );
		}
		$slug = Collector::plugin_slug( $plugin );
		if ( '' === $slug ) {
			return;
		}
		EventRecorder::record(
			$type,
			array(
				'slug'    => $slug,
				'version' => Schema::version_or_null( $version ),
			),
			$plugin
		);
		self::resync();
	}

	/**
	 * Role change helper.
	 *
	 * @param int      $user_id   User.
	 * @param string[] $new_roles New roles.
	 * @param string[] $old_roles Old roles.
	 */
	private static function role_event( int $user_id, array $new_roles, array $old_roles ): void {
		EventRecorder::record(
			'admin.role_changed',
			array(
				'target_ref' => EventRecorder::pseudonym( $user_id ),
				'old_roles'  => array_slice( array_values( $old_roles ), 0, 20 ),
				'new_roles'  => array_slice( array_values( $new_roles ), 0, 20 ),
			),
			'u' . $user_id . '|' . implode( ',', $new_roles )
		);
		self::resync();
	}

	/**
	 * Account created during this request (or within the last minute).
	 *
	 * @param int $user_id User.
	 */
	private static function is_new_user( int $user_id ): bool {
		if ( doing_action( 'user_register' ) ) {
			return true;
		}
		$user = get_userdata( $user_id );
		if ( ! $user || empty( $user->user_registered ) ) {
			return true; // Not persisted yet: part of the insert.
		}
		$registered = strtotime( $user->user_registered . ' UTC' );
		return false !== $registered && ( time() - $registered ) < 60;
	}

	/**
	 * Server Slug: 1..200 chars, no control characters.
	 *
	 * @param string $slug Slug.
	 */
	private static function slug( string $slug ): string {
		$slug = substr( (string) preg_replace( '/[\x00-\x1F]/', '', $slug ), 0, 200 );
		return '' === $slug ? 'unknown' : $slug;
	}
}
