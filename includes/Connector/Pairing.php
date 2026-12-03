<?php
/**
 * Pairing, credential rotation (re-pairing) and disconnect (03 §5.2; ADR-0024).
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Connector;

use PhoneixRise\PhoneixGuard\API\Client;
use PhoneixRise\PhoneixGuard\API\Endpoints;
use PhoneixRise\PhoneixGuard\API\Response;
use PhoneixRise\PhoneixGuard\API\Schema;
use PhoneixRise\PhoneixGuard\Authentication\CredentialStore;
use PhoneixRise\PhoneixGuard\Core\Compatibility;
use PhoneixRise\PhoneixGuard\Events\EventRecorder;
use PhoneixRise\PhoneixGuard\Integrity\Scanner;
use PhoneixRise\PhoneixGuard\Scheduler\Backoff;
use PhoneixRise\PhoneixGuard\Scheduler\Scheduler;
use PhoneixRise\PhoneixGuard\Storage\Queue;
use PhoneixRise\PhoneixGuard\Support\Logger;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Server model:
 *  - A pairing code is issued in the dashboard (site must be ownership-verified,
 *    the connectors.WordPress flag must be on). 15 min, single use.
 *  - Pairing returns a new credential. It is "unconfirmed" until its first valid
 *    signed request (our heartbeat).
 *  - Pairing again = rotation: the old confirmed credential stays valid <= 24 h
 *    until the new one calls credentials/rotate/ack, which revokes all others.
 *  - Disconnect/revocation is done in the dashboard and is immediate.
 * Callers (admin actions) are responsible for capability and nonce checks.
 */
final class Pairing {

	/**
	 * Test transport override for the unsigned pair call.
	 *
	 * @var callable|null
	 */
	public static $transport = null;

	/**
	 * Pair (or re-pair to rotate the credential) using a one-time code.
	 *
	 * @param string $raw_challenge Pasted pairing code.
	 * @return array{ok:bool,message:string}
	 */
	public static function pair( string $raw_challenge ): array {
		if ( ! Compatibility::can_operate() ) {
			return self::fail( __( 'This environment does not meet the connector requirements. See Diagnostics.', 'phoneixguard' ) );
		}
		$challenge = Schema::normalize_challenge( $raw_challenge );
		if ( null === $challenge ) {
			return self::fail( __( 'The pairing code format is not valid. Copy the code exactly as shown in SiteWatcher (it starts with "swp_").', 'phoneixguard' ) );
		}
		$rotating = Connection::is_paired() && CredentialStore::has();
		// Re-pairing from "Action required" (e.g. after revocation in the
		// dashboard) keeps the safe rotation handshake for the credential, but
		// monitoring was interrupted, so it counts as a new connection.
		$reconnecting   = $rotating && Connection::ACTION_REQUIRED === Connection::status();
		$new_connection = ! $rotating || $reconnecting;

		$payload  = Schema::pair_request( $challenge );
		$args     = array( 'signed' => false );
		$response = self::$transport ? call_user_func( self::$transport, Endpoints::PAIR, $payload, $args ) : Client::send( Endpoints::PAIR, $payload, $args );

		if ( ! $response->is_success() ) {
			$message = self::pair_error_message( $response );
			Connection::record_error( $response->code, $message );
			Logger::warning(
				'pair_failed',
				'Pairing failed',
				array(
					'status'     => $response->status,
					'code'       => $response->code,
					'request_id' => $response->request_id,
				)
			);
			return self::fail( $message );
		}

		$data = Schema::validate_pair_response( $response->data );
		if ( null === $data ) {
			Logger::error(
				'pair_invalid_response',
				'Pair response failed validation',
				array(
					'status'     => $response->status,
					'request_id' => $response->request_id,
				)
			);
			return self::fail( __( 'SiteWatcher returned an unexpected pairing response. Generate a new pairing code and try again.', 'phoneixguard' ) );
		}
		if ( $data['accepted_schema_versions'] && ! in_array( Schema::VERSION, $data['accepted_schema_versions'], true ) ) {
			Logger::error( 'schema_incompatible', 'Cloud does not accept connector schema version ' . Schema::VERSION );
			return self::fail( __( 'This connector version is not compatible with your SiteWatcher account. Update the plugin and pair again.', 'phoneixguard' ) );
		}

		$stored = $rotating
			? CredentialStore::begin_rotation( $data['credential_id'], $data['connector_secret'] )
			: CredentialStore::store( $data['credential_id'], $data['connector_secret'] );
		if ( ! $stored ) {
			Logger::error( 'credential_store_failed', 'Could not persist connector credential' );
			return self::fail( __( 'The connector credential could not be saved. Generate a new pairing code and try again.', 'phoneixguard' ) );
		}

		$changes = array(
			'status'                   => Connection::CONNECTED,
			'connector_id'             => $data['connector_id'],
			'site_id'                  => $data['site_id'],
			'heartbeat_interval'       => $data['heartbeat_interval_seconds'],
			'accepted_schema_versions' => $data['accepted_schema_versions'],
			'clock_offset'             => $data['server_time'] > 0 ? $data['server_time'] - time() : 0,
			'last_success'             => time(),
			'last_error'               => null,
			'auth_failures'            => 0,
		);
		if ( ! $rotating ) {
			Connection::reset();
		}
		if ( $new_connection ) {
			$changes['connected_at'] = time();
		}
		Connection::update( $changes );
		Backoff::reset();
		Scheduler::reschedule_heartbeat();
		if ( $reconnecting ) {
			Logger::info( 'reconnected', 'Site reconnected to SiteWatcher by re-pairing', array( 'site_ref' => substr( $data['site_id'], 0, 8 ) ) );
		} else {
			Logger::info( $rotating ? 'repaired' : 'paired', $rotating ? 'Credential rotated by re-pairing' : 'Site paired with SiteWatcher', array( 'site_ref' => substr( $data['site_id'], 0, 8 ) ) );
		}

		// The first signed request confirms the credential and declares
		// capabilities + consent, which the snapshot routes require.
		$hb = Heartbeat::send();
		if ( $rotating && $hb->is_success() ) {
			Heartbeat::acknowledge_rotation();
		}
		if ( $new_connection ) {
			EventRecorder::notice( 'plugin_paired', 'info' );
		}
		Sync::queue_inventory();
		Sync::queue_posture();
		Sync::flush();

		if ( ! $hb->is_success() ) {
			return array(
				'ok'      => true,
				'message' => __( 'Paired, but the first heartbeat did not go through yet. The connector will retry automatically; check Diagnostics if this persists.', 'phoneixguard' ),
			);
		}
		return array(
			'ok'      => true,
			'message' => $reconnecting
				? __( 'This site is connected to SiteWatcher again.', 'phoneixguard' )
				: ( $rotating
					? __( 'Credential rotated. SiteWatcher has revoked the previous credential.', 'phoneixguard' )
					: __( 'This site is now connected to SiteWatcher.', 'phoneixguard' ) ),
		);
	}

	/**
	 * Local disconnect: stop monitoring and delete the local credential.
	 *
	 * Server-side revocation is a dashboard action (Site → Connector → Disconnect),
	 * which revokes every credential immediately. A best-effort signed notice is
	 * sent so the activity log shows the plugin side disconnecting.
	 *
	 * @param string $reason user|uninstall.
	 * @return array{ok:bool,message:string,pending:bool}
	 */
	public static function disconnect( string $reason = 'user' ): array {
		$notified = false;
		if ( CredentialStore::has() ) {
			$id       = Util::uuid4();
			$payload  = Schema::event(
				$id,
				'connector.notice',
				array(
					'code'  => 'uninstall' === $reason ? 'plugin_uninstalled' : 'plugin_disconnected',
					'level' => 'warning',
				),
				time()
			);
			$notified = Dispatcher::deliver( Endpoints::EVENTS, $payload, $id, 'events' )->is_success();
		}

		Scheduler::clear_all();
		Scanner::cancel_and_clear();
		Queue::clear();
		Backoff::reset();
		CredentialStore::delete();
		Connection::reset();
		Logger::info( 'disconnected', 'Connector disconnected locally', array( 'cloud_notified' => $notified ) );

		return array(
			'ok'      => true,
			'pending' => false,
			'message' => __( 'Disconnected: monitoring stopped and the local credential was deleted. To revoke the credential in SiteWatcher as well, open the site in the SiteWatcher dashboard → Connector → Disconnect.', 'phoneixguard' ),
		);
	}

	/**
	 * Map pair errors to actionable messages.
	 *
	 * @param Response $r Response.
	 */
	public static function pair_error_message( Response $r ): string {
		switch ( $r->code ) {
			case 'PAIRING_CODE_INVALID':
				return __( 'The pairing code is invalid or has expired (codes are single-use and valid for 15 minutes). Also check that the site is ownership-verified in SiteWatcher and that WordPress connectors are enabled for your workspace. Then generate a new code.', 'phoneixguard' );
			case 'RATE_LIMITED':
				return __( 'Too many pairing attempts. Wait a few minutes, then try again with a fresh code.', 'phoneixguard' );
			case 'VALIDATION_ERROR':
				if ( false !== stripos( $r->detail, 'site_url' ) ) {
					/* translators: %s: this site's URL. */
					return sprintf( __( 'This WordPress address (%s) does not match the website URL registered in SiteWatcher. The scheme (http/https), host and port must be identical.', 'phoneixguard' ), home_url( '/' ) );
				}
				return __( 'SiteWatcher rejected the pairing request format. Make sure the plugin is up to date.', 'phoneixguard' );
			case 'network_error':
				return __( 'Could not reach SiteWatcher. Check that this server can make outbound HTTPS connections, then try again.', 'phoneixguard' );
			default:
				return $r->message();
		}
	}

	/**
	 * Failure result.
	 *
	 * @param string $message Message.
	 * @return array{ok:bool,message:string}
	 */
	private static function fail( string $message ): array {
		return array(
			'ok'      => false,
			'message' => $message,
		);
	}
}
