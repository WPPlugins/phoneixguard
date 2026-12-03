<?php
/**
 * Local connection state.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Connector;

use PhoneixRise\PhoneixGuard\Authentication\CredentialStore;
use PhoneixRise\PhoneixGuard\Core\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Connection states: disconnected | connected | action_required | pending_revocation
 */
final class Connection {

	const DISCONNECTED       = 'disconnected';
	const CONNECTED          = 'connected';
	const ACTION_REQUIRED    = 'action_required';
	const PENDING_REVOCATION = 'pending_revocation';

	/**
	 * Defaults.
	 *
	 * @return array<string,mixed>
	 */
	private static function defaults(): array {
		return array(
			'status'                   => self::DISCONNECTED,
			'connector_id'             => '',
			'site_id'                  => '',
			'connected_at'             => 0,
			'heartbeat_interval'       => 900,
			'accepted_schema_versions' => array(),
			'clock_offset'             => 0,
			'last_success'             => 0,
			'last_heartbeat'           => 0,
			'last_inventory'           => 0,
			'last_posture'             => 0,
			'last_integrity'           => 0,
			'last_events'              => 0,
			'last_error'               => null,
			'auth_failures'            => 0,
		);
	}

	/**
	 * Current state.
	 *
	 * @return array<string,mixed>
	 */
	public static function get(): array {
		return array_merge( self::defaults(), Options::get_array( Options::CONNECTION ) );
	}

	/**
	 * Merge changes.
	 *
	 * @param array<string,mixed> $changes Changes.
	 */
	public static function update( array $changes ): void {
		// Autoloaded: small, secret-free, read on every admin screen and by the cron schedule filter.
		update_option( Options::CONNECTION, array_merge( self::get(), $changes ), true );
	}

	/**
	 * Status string.
	 */
	public static function status(): string {
		$s = self::get();
		return (string) $s['status'];
	}

	/**
	 * Whether a credential exists and the connector should communicate.
	 */
	public static function is_paired(): bool {
		return CredentialStore::has() && in_array( self::status(), array( self::CONNECTED, self::ACTION_REQUIRED ), true );
	}

	/**
	 * Fully healthy.
	 */
	public static function is_connected(): bool {
		return CredentialStore::has() && self::CONNECTED === self::status();
	}

	/**
	 * Record a successful exchange.
	 *
	 * @param string $what heartbeat|inventory|posture|integrity|events.
	 */
	public static function record_success( string $what ): void {
		$changes = array(
			'last_success'  => time(),
			'last_error'    => null,
			'auth_failures' => 0,
		);
		if ( in_array( $what, array( 'heartbeat', 'inventory', 'posture', 'integrity', 'events' ), true ) ) {
			$changes[ 'last_' . $what ] = time();
		}
		if ( self::ACTION_REQUIRED === self::status() ) {
			$changes['status'] = self::CONNECTED;
		}
		self::update( $changes );
	}

	/**
	 * Record a safe, actionable error.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 */
	public static function record_error( string $code, string $message ): void {
		self::update(
			array(
				'last_error' => array(
					'code'    => $code,
					'message' => $message,
					'at'      => time(),
				),
			)
		);
	}

	/**
	 * Reset to disconnected (secret handled by caller).
	 */
	public static function reset(): void {
		$keep = self::get();
		update_option(
			Options::CONNECTION,
			array_merge(
				self::defaults(),
				array(
					'last_error' => $keep['last_error'],
				)
			),
			true
		);
	}

	/**
	 * Human label for a status.
	 *
	 * @param string $status Status.
	 */
	public static function label( string $status ): string {
		switch ( $status ) {
			case self::CONNECTED:
				return __( 'Connected', 'phoneixguard' );
			case self::ACTION_REQUIRED:
				return __( 'Action required', 'phoneixguard' );
			case self::PENDING_REVOCATION:
				return __( 'Disconnect pending', 'phoneixguard' );
			default:
				return __( 'Disconnected', 'phoneixguard' );
		}
	}
}
