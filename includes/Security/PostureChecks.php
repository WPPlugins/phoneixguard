<?php
/**
 * WordPress security posture checks, evaluated locally and reported to SiteWatcher.
 *
 * The rule keys, severities and evidence keys mirror the server catalogue
 * (sitewatch/modules/security/rules.py, source "wp_posture"). The server
 * rejects unknown rule keys and any evidence key outside a rule's allowlist,
 * so evidence here is limited to exactly those keys. Each rule is named after
 * the PROBLEM: result "fail" means the problem is present, "pass" means it is not.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Security;

use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only checks: nothing here changes a setting or file, and no personal
 * data (user names, emails) is ever placed in evidence.
 */
final class PostureChecks {

	const PASS           = 'pass';
	const FAIL           = 'fail';
	const UNKNOWN        = 'unknown';
	const NOT_APPLICABLE = 'not_applicable';

	/** Threshold for WP-ADMIN-COUNT-HIGH. */
	const ADMIN_COUNT_THRESHOLD = 5;

	/** PHP branches => end of security support (php.net/supported-versions). */
	const PHP_SECURITY_EOL = array(
		'7.4' => '2022-11-28',
		'8.0' => '2023-11-26',
		'8.1' => '2025-12-31',
		'8.2' => '2026-12-31',
		'8.3' => '2027-12-31',
		'8.4' => '2028-12-31',
		'8.5' => '2029-12-31',
	);

	/**
	 * Reason codes for unknown results (local display only; never transmitted).
	 *
	 * @var array<string,string>
	 */
	private static $reasons = array();

	/**
	 * Rule catalogue: key => [severity, callback]. Severities match the server.
	 *
	 * @return array<string,array{0:string,1:callable}>
	 */
	public static function rules(): array {
		return array(
			'WP-DEBUG-DISPLAY'              => array( 'medium', array( __CLASS__, 'debug_display' ) ),
			'WP-XMLRPC-EXPOSED'             => array( 'low', array( __CLASS__, 'xmlrpc' ) ),
			'WP-FILE-EDIT-ENABLED'          => array( 'medium', array( __CLASS__, 'file_edit' ) ),
			'WP-SSL-ADMIN-NOT-FORCED'       => array( 'medium', array( __CLASS__, 'ssl_admin' ) ),
			'WP-SALTS-DEFAULT'              => array( 'high', array( __CLASS__, 'salts' ) ),
			'WP-REGISTRATION-ADMIN-DEFAULT' => array( 'critical', array( __CLASS__, 'registration' ) ),
			'WP-ADMIN-USERNAME-ADMIN'       => array( 'medium', array( __CLASS__, 'admin_username' ) ),
			'WP-ADMIN-COUNT-HIGH'           => array( 'low', array( __CLASS__, 'admin_count' ) ),
			'WP-ADMIN-2FA-MISSING'          => array( 'medium', array( __CLASS__, 'two_factor' ) ),
			'WP-AUTO-UPDATES-DISABLED'      => array( 'low', array( __CLASS__, 'auto_updates' ) ),
			'WP-PHP-UNSUPPORTED'            => array( 'high', array( __CLASS__, 'php_supported' ) ),
			'WP-INACTIVE-PLUGINS'           => array( 'low', array( __CLASS__, 'inactive_plugins' ) ),
			'WP-CORE-UPDATE-AVAILABLE'      => array( 'medium', array( __CLASS__, 'core_update' ) ),
		);
	}

	/**
	 * Run every rule. Returns payload-ready checks.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function run(): array {
		self::$reasons = array();
		$checks        = array();
		foreach ( self::rules() as $key => $rule ) {
			list( $severity, $callback ) = $rule;
			try {
				list( $result, $evidence ) = call_user_func( $callback );
			} catch ( \Throwable $e ) {
				$result                = self::UNKNOWN;
				$evidence              = array();
				self::$reasons[ $key ] = 'check_error';
			}
			if ( self::UNKNOWN === $result && ! isset( self::$reasons[ $key ] ) ) {
				self::$reasons[ $key ] = 'not_determinable';
			}
			$checks[] = array(
				'rule_key'    => $key,
				'result'      => $result,
				'severity'    => $severity,
				// Unknown results carry no evidence (nothing reliable was observed).
				'evidence'    => (object) ( self::UNKNOWN === $result ? array() : $evidence ),
				'observed_at' => Util::iso(),
			);
		}
		return $checks;
	}

	/**
	 * Reason codes from the last run (rule_key => code), for the admin screen.
	 *
	 * @return array<string,string>
	 */
	public static function reasons(): array {
		return self::$reasons;
	}

	/**
	 * Record why a rule is unknown.
	 *
	 * @param string $rule   Rule key.
	 * @param string $reason Reason code.
	 * @return array{0:string,1:array<string,mixed>}
	 */
	private static function unknown( string $rule, string $reason ): array {
		self::$reasons[ $rule ] = $reason;
		return array( self::UNKNOWN, array() );
	}

	/**
	 * Admin labels (the problem each rule detects).
	 *
	 * @param string $key Rule key.
	 */
	public static function label( string $key ): string {
		$labels = array(
			'WP-DEBUG-DISPLAY'              => __( 'Debug output is shown to visitors', 'phoneixguard' ),
			'WP-XMLRPC-EXPOSED'             => __( 'XML-RPC is enabled', 'phoneixguard' ),
			'WP-FILE-EDIT-ENABLED'          => __( 'Theme and plugin file editor is enabled', 'phoneixguard' ),
			'WP-SSL-ADMIN-NOT-FORCED'       => __( 'Admin area does not force HTTPS', 'phoneixguard' ),
			'WP-SALTS-DEFAULT'              => __( 'Authentication keys and salts are missing or default', 'phoneixguard' ),
			'WP-REGISTRATION-ADMIN-DEFAULT' => __( 'New registrations get a privileged role', 'phoneixguard' ),
			'WP-ADMIN-USERNAME-ADMIN'       => __( 'An administrator is named "admin"', 'phoneixguard' ),
			'WP-ADMIN-COUNT-HIGH'           => __( 'Many administrator accounts', 'phoneixguard' ),
			'WP-ADMIN-2FA-MISSING'          => __( 'Administrators without two-factor authentication', 'phoneixguard' ),
			'WP-AUTO-UPDATES-DISABLED'      => __( 'Automatic security updates are disabled', 'phoneixguard' ),
			'WP-PHP-UNSUPPORTED'            => __( 'PHP version no longer receives security fixes', 'phoneixguard' ),
			'WP-INACTIVE-PLUGINS'           => __( 'Inactive plugins are installed', 'phoneixguard' ),
			'WP-CORE-UPDATE-AVAILABLE'      => __( 'WordPress core update available', 'phoneixguard' ),
		);
		return isset( $labels[ $key ] ) ? $labels[ $key ] : $key;
	}

	/**
	 * Explanation of an unknown-reason code.
	 *
	 * @param string|null $reason Code.
	 */
	public static function reason_label( ?string $reason ): string {
		$labels = array(
			'update_metadata_unavailable'   => __( 'WordPress has not fetched update information yet.', 'phoneixguard' ),
			'two_factor_plugin_unsupported' => __( 'A two-factor plugin is active, but its per-user status cannot be read.', 'phoneixguard' ),
			'php_branch_unknown'            => __( 'This PHP branch is not in the support table shipped with the plugin.', 'phoneixguard' ),
			'check_error'                   => __( 'The check could not run in this environment.', 'phoneixguard' ),
			'not_determinable'              => __( 'Could not be determined from inside WordPress.', 'phoneixguard' ),
		);
		return ( null !== $reason && isset( $labels[ $reason ] ) ) ? $labels[ $reason ] : '';
	}

	// --- rules -------------------------------------------------------------------------

	/**
	 * WP-DEBUG-DISPLAY: errors displayed to visitors. Evidence: value.
	 *
	 * @return array{0:string,1:array<string,mixed>}
	 */
	public static function debug_display(): array {
		$debug   = defined( 'WP_DEBUG' ) && WP_DEBUG;
		$display = $debug && ( defined( 'WP_DEBUG_DISPLAY' ) ? (bool) WP_DEBUG_DISPLAY : true );
		return array( $display ? self::FAIL : self::PASS, array( 'value' => $display ) );
	}

	/**
	 * WP-XMLRPC-EXPOSED: XML-RPC accepts requests. Evidence: value.
	 * Uses WordPress's own switch; a web-server level block is not visible here.
	 *
	 * @return array{0:string,1:array<string,mixed>}
	 */
	public static function xmlrpc(): array {
		if ( ! file_exists( ABSPATH . 'xmlrpc.php' ) ) {
			return array( self::PASS, array( 'value' => false ) );
		}
		$enabled = (bool) apply_filters( 'xmlrpc_enabled', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- reads the core filter.
		return array( $enabled ? self::FAIL : self::PASS, array( 'value' => $enabled ) );
	}

	/**
	 * WP-FILE-EDIT-ENABLED. Evidence: value.
	 *
	 * @return array{0:string,1:array<string,mixed>}
	 */
	public static function file_edit(): array {
		// Same test core uses for the edit_themes/edit_plugins capabilities;
		// wp_is_file_mod_allowed() covers DISALLOW_FILE_MODS and the file_mod_allowed filter.
		$disabled = ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) || ! wp_is_file_mod_allowed( 'capability_edit_themes' );
		return array( $disabled ? self::PASS : self::FAIL, array( 'value' => ! $disabled ) );
	}

	/**
	 * WP-SSL-ADMIN-NOT-FORCED. Evidence: value (true = not forced).
	 *
	 * @return array{0:string,1:array<string,mixed>}
	 */
	public static function ssl_admin(): array {
		$forced = function_exists( 'force_ssl_admin' ) && force_ssl_admin();
		return array( $forced ? self::PASS : self::FAIL, array( 'value' => ! $forced ) );
	}

	/**
	 * WP-SALTS-DEFAULT: any key/salt undefined, empty, short or the sample phrase.
	 * Evidence: value (bool only; key material is never read out).
	 *
	 * @return array{0:string,1:array<string,mixed>}
	 */
	public static function salts(): array {
		$names = array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' );
		$weak  = false;
		foreach ( $names as $name ) {
			$value = defined( $name ) ? (string) constant( $name ) : '';
			if ( strlen( $value ) < 32 || false !== stripos( $value, 'put your unique phrase here' ) ) {
				$weak = true;
				break;
			}
		}
		return array( $weak ? self::FAIL : self::PASS, array( 'value' => $weak ) );
	}

	/**
	 * WP-REGISTRATION-ADMIN-DEFAULT: open registration with a privileged default role.
	 * Evidence: default_role, registration_open.
	 *
	 * @return array{0:string,1:array<string,mixed>}
	 */
	public static function registration(): array {
		$open = (bool) get_option( 'users_can_register' );
		$role = sanitize_key( (string) get_option( 'default_role', 'subscriber' ) );
		$obj  = function_exists( 'get_role' ) ? get_role( $role ) : null;
		$priv = in_array( $role, array( 'administrator', 'editor' ), true );
		if ( $obj && ! $priv ) {
			foreach ( array( 'manage_options', 'edit_others_posts', 'promote_users', 'edit_users', 'activate_plugins' ) as $cap ) {
				if ( $obj->has_cap( $cap ) ) {
					$priv = true;
					break;
				}
			}
		}
		return array(
			( $open && $priv ) ? self::FAIL : self::PASS,
			array(
				'default_role'      => (string) substr( $role, 0, 60 ),
				'registration_open' => $open,
			),
		);
	}

	/**
	 * Administrator user IDs (bounded).
	 *
	 * @return int[]
	 */
	private static function admin_ids(): array {
		return array_map(
			'intval',
			get_users(
				array(
					'role'   => 'administrator',
					'fields' => 'ID',
					'number' => 1000,
				)
			)
		);
	}

	/**
	 * WP-ADMIN-USERNAME-ADMIN. Evidence: present.
	 *
	 * @return array{0:string,1:array<string,mixed>}
	 */
	public static function admin_username(): array {
		$user    = get_user_by( 'login', 'admin' );
		$present = $user && in_array( 'administrator', (array) $user->roles, true );
		return array( $present ? self::FAIL : self::PASS, array( 'present' => $present ) );
	}

	/**
	 * WP-ADMIN-COUNT-HIGH. Evidence: count, threshold.
	 *
	 * @return array{0:string,1:array<string,mixed>}
	 */
	public static function admin_count(): array {
		$count = count( self::admin_ids() );
		return array(
			$count > self::ADMIN_COUNT_THRESHOLD ? self::FAIL : self::PASS,
			array(
				'count'     => $count,
				'threshold' => self::ADMIN_COUNT_THRESHOLD,
			),
		);
	}

	/**
	 * WP-ADMIN-2FA-MISSING. Evidence: admins_without_2fa, admins_total.
	 * Reads per-user status from the "Two Factor" and "WP 2FA" plugins; other
	 * active 2FA plugins give "unknown"; no 2FA plugin means password-only.
	 *
	 * @return array{0:string,1:array<string,mixed>}
	 */
	public static function two_factor(): array {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$admins = self::admin_ids();
		$total  = count( $admins );
		$meta   = array();
		if ( is_plugin_active( 'two-factor/two-factor.php' ) ) {
			$meta[] = '_two_factor_enabled_providers';
		}
		if ( is_plugin_active( 'wp-2fa/wp-2fa.php' ) ) {
			$meta[] = 'wp_2fa_enabled_methods';
		}
		if ( ! $meta ) {
			foreach ( array( 'wordfence/wordfence.php', 'google-authenticator/google-authenticator.php', 'miniorange-2-factor-authentication/miniorange_2_factor_settings.php', 'better-wp-security/better-wp-security.php', 'two-factor-authentication/two-factor-login.php', 'wp-google-authenticator/wp-google-authenticator.php' ) as $other ) {
				if ( is_plugin_active( $other ) ) {
					return self::unknown( 'WP-ADMIN-2FA-MISSING', 'two_factor_plugin_unsupported' );
				}
			}
		}
		$without = 0;
		foreach ( $admins as $id ) {
			$has = false;
			foreach ( $meta as $key ) {
				if ( ! empty( get_user_meta( $id, $key, true ) ) ) {
					$has = true;
					break;
				}
			}
			if ( ! $has ) {
				++$without;
			}
		}
		return array(
			$without > 0 ? self::FAIL : self::PASS,
			array(
				'admins_without_2fa' => $without,
				'admins_total'       => $total,
			),
		);
	}

	/**
	 * WP-AUTO-UPDATES-DISABLED: minor core auto-updates off. Evidence: core_auto_updates.
	 *
	 * @return array{0:string,1:array<string,mixed>}
	 */
	public static function auto_updates(): array {
		$all_off = (bool) apply_filters( 'automatic_updater_disabled', defined( 'AUTOMATIC_UPDATER_DISABLED' ) && AUTOMATIC_UPDATER_DISABLED ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- reads the core filter.
		$setting = defined( 'WP_AUTO_UPDATE_CORE' ) ? WP_AUTO_UPDATE_CORE : 'minor';
		$minor   = ! $all_off && false !== $setting && (bool) apply_filters( 'allow_minor_auto_core_updates', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- reads the core filter.
		if ( $all_off ) {
			$mode = 'disabled';
		} elseif ( true === $setting || 'beta' === $setting || 'rc' === $setting || 'development' === $setting || 'branch-development' === $setting ) {
			$mode = 'all';
		} elseif ( $minor ) {
			$mode = 'minor';
		} else {
			$mode = 'disabled';
		}
		return array( 'disabled' === $mode ? self::FAIL : self::PASS, array( 'core_auto_updates' => $mode ) );
	}

	/**
	 * WP-PHP-UNSUPPORTED. Evidence: php_version, supported_from.
	 *
	 * @param int|null $now Override time (tests).
	 * @return array{0:string,1:array<string,mixed>}
	 */
	public static function php_supported( ?int $now = null ): array {
		$now    = null === $now ? time() : $now;
		$branch = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
		$from   = null;
		foreach ( self::PHP_SECURITY_EOL as $b => $eol ) {
			if ( strtotime( $eol . ' 23:59:59 UTC' ) >= $now ) {
				$from = $b;
				break;
			}
		}
		if ( null === $from || ( ! isset( self::PHP_SECURITY_EOL[ $branch ] ) && version_compare( $branch, '8.5', '>' ) ) ) {
			return self::unknown( 'WP-PHP-UNSUPPORTED', 'php_branch_unknown' );
		}
		$unsupported = version_compare( $branch, $from, '<' );
		return array(
			$unsupported ? self::FAIL : self::PASS,
			array(
				'php_version'    => PHP_VERSION,
				'supported_from' => $from,
			),
		);
	}

	/**
	 * WP-INACTIVE-PLUGINS. Evidence: count.
	 *
	 * @return array{0:string,1:array<string,mixed>}
	 */
	public static function inactive_plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$inactive = 0;
		foreach ( array_keys( get_plugins() ) as $file ) {
			if ( ! is_plugin_active( $file ) ) {
				++$inactive;
			}
		}
		return array( $inactive > 0 ? self::FAIL : self::PASS, array( 'count' => $inactive ) );
	}

	/**
	 * WP-CORE-UPDATE-AVAILABLE. Evidence: current_version, available_version.
	 *
	 * @return array{0:string,1:array<string,mixed>}
	 */
	public static function core_update(): array {
		global $wp_version;
		$updates = get_site_transient( 'update_core' );
		if ( ! is_object( $updates ) || empty( $updates->updates ) || ! is_array( $updates->updates ) ) {
			return self::unknown( 'WP-CORE-UPDATE-AVAILABLE', 'update_metadata_unavailable' );
		}
		$latest = '';
		foreach ( $updates->updates as $offer ) {
			if ( isset( $offer->response, $offer->current ) && 'upgrade' === $offer->response ) {
				$latest = (string) $offer->current;
				break;
			}
		}
		$available = '' !== $latest && version_compare( $latest, (string) $wp_version, '>' );
		return array(
			$available ? self::FAIL : self::PASS,
			array(
				'current_version'   => substr( (string) $wp_version, 0, 40 ),
				'available_version' => $available ? substr( $latest, 0, 40 ) : null,
			),
		);
	}
}
