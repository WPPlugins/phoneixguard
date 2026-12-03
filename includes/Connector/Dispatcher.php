<?php
/**
 * Sends signed payloads and applies consistent side effects (backoff, status, logging).
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Connector;

use PhoneixRise\PhoneixGuard\API\Client;
use PhoneixRise\PhoneixGuard\API\Endpoints;
use PhoneixRise\PhoneixGuard\API\Response;
use PhoneixRise\PhoneixGuard\Scheduler\Backoff;
use PhoneixRise\PhoneixGuard\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Response handling per 03 §5.8:
 *   2xx  accepted (202 may be duplicate:true; rotate/ack is 204)
 *   401  invalid/revoked credential, clock skew or replay  -> action_required + backoff
 *   403  capability/consent not declared                   -> heartbeat, retry once
 *   409/413/422 and other 4xx                              -> drop, never retry
 *   429/5xx/network                                        -> exponential backoff, Retry-After
 */
final class Dispatcher {

	/**
	 * Optional transport override for tests: callable(string $endpoint, array $payload, array $args): Response.
	 *
	 * @var callable|null
	 */
	public static $transport = null;

	/**
	 * Deliver a signed payload.
	 *
	 * @param string              $endpoint Endpoint key.
	 * @param array<string,mixed> $payload  Payload (contains event_id where the route requires it).
	 * @param string              $event_id Idempotency id (same as payload event_id; reused on retry).
	 * @param string              $what     Sync category for last_* timestamps.
	 * @param bool                $retried  Internal: already retried after a 403.
	 */
	public static function deliver( string $endpoint, array $payload, string $event_id, string $what, bool $retried = false ): Response {
		$args     = array( 'event_id' => $event_id );
		$response = self::$transport ? call_user_func( self::$transport, $endpoint, $payload, $args ) : Client::send( $endpoint, $payload, $args );

		self::learn_clock( $response );

		if ( $response->is_success() ) {
			Backoff::reset();
			Connection::record_success( $what );
			Logger::debug(
				'delivered',
				'Delivered ' . $endpoint,
				array(
					'status'    => $response->status,
					'duplicate' => $response->is_duplicate(),
				)
			);
			return $response;
		}

		if ( $response->is_capability_denied() && ! $retried && Endpoints::HEARTBEAT !== $endpoint ) {
			// The server only accepts inventory/posture/integrity after a heartbeat
			// has declared the capability and consent. Declare, then retry once.
			Logger::info( 'capability_redeclare', 'Capability not yet declared for ' . $endpoint . '; sending heartbeat' );
			$hb = Heartbeat::send();
			if ( $hb->is_success() ) {
				return self::deliver( $endpoint, $payload, $event_id, $what, true );
			}
		}

		if ( $response->is_auth_failure() ) {
			$conn = Connection::get();
			Connection::update(
				array(
					'status'        => Connection::ACTION_REQUIRED,
					'auth_failures' => (int) $conn['auth_failures'] + 1,
				)
			);
			Connection::record_error( $response->code, __( 'SiteWatcher rejected the connector credential. It may have been disconnected or revoked in the dashboard. Check the server clock, or generate a new pairing code and connect again.', 'phoneixguard' ) );
			Backoff::fail( $response->retry_after );
			Logger::error(
				'auth_failed',
				'Credential rejected on ' . $endpoint,
				array(
					'status'     => $response->status,
					'code'       => $response->code,
					'request_id' => $response->request_id,
				)
			);
			return $response;
		}

		if ( $response->is_retryable() ) {
			$until = Backoff::fail( $response->retry_after );
			Connection::record_error( $response->code, $response->message() );
			Logger::warning(
				'retry_scheduled',
				'Temporary failure on ' . $endpoint . '; retry after ' . gmdate( 'H:i:s', $until ) . ' UTC',
				array(
					'status'     => $response->status,
					'code'       => $response->code,
					'request_id' => $response->request_id,
				)
			);
			return $response;
		}

		Connection::record_error( $response->code, $response->message() );
		Logger::error(
			'rejected',
			'Non-retryable failure on ' . $endpoint . ': ' . $response->detail,
			array(
				'status'     => $response->status,
				'code'       => $response->code,
				'request_id' => $response->request_id,
			)
		);
		return $response;
	}

	/**
	 * Track server clock offset from the HTTP Date header, so signatures stay
	 * inside the ±300 s window on hosts with a drifting clock.
	 *
	 * @param Response $response Response.
	 */
	private static function learn_clock( Response $response ): void {
		if ( $response->server_time <= 0 ) {
			return;
		}
		$offset  = $response->server_time - time();
		$current = Connection::get();
		if ( abs( $offset - (int) $current['clock_offset'] ) >= 5 ) {
			Connection::update( array( 'clock_offset' => $offset ) );
		}
	}
}
