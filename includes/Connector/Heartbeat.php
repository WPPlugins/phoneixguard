<?php
/**
 * Periodic liveness / capability / consent heartbeat (03 §5.3).
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Connector;

use PhoneixRise\PhoneixGuard\API\Endpoints;
use PhoneixRise\PhoneixGuard\API\Response;
use PhoneixRise\PhoneixGuard\API\Schema;
use PhoneixRise\PhoneixGuard\Authentication\CredentialStore;
use PhoneixRise\PhoneixGuard\Core\Lock;
use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Storage\Queue;
use PhoneixRise\PhoneixGuard\Support\Logger;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

/**
 * The heartbeat declares capabilities and the site owner's consent; the server
 * gates the inventory, posture and integrity routes on them. It is sent before
 * the first snapshot after pairing and whenever consent changes. It is never
 * queued, and is also sent in action_required state so the connector can recover.
 */
final class Heartbeat {

	/**
	 * Current consent derived from settings.
	 *
	 * @return array<string,bool>
	 */
	public static function consent(): array {
		$s = Options::settings();
		return array(
			'inventory'   => (bool) $s['collect_inventory'],
			'posture'     => (bool) $s['collect_posture'],
			'events'      => (bool) $s['collect_events'],
			'integrity'   => (bool) $s['integrity_enabled'],
			'database'    => (bool) $s['integrity_enabled'] && (bool) $s['database_watch'],
			'performance' => (bool) $s['performance_selftest'],
		);
	}

	/**
	 * Build the heartbeat body.
	 *
	 * @param string $event_id UUID.
	 * @return array<string,mixed>
	 */
	public static function payload( string $event_id ): array {
		$conn  = Connection::get();
		$error = is_array( $conn['last_error'] ) && isset( $conn['last_error']['code'] ) ? (string) $conn['last_error']['code'] : '';
		return Schema::heartbeat(
			$event_id,
			self::consent(),
			array(
				'last_scan_at'    => max( (int) $conn['last_posture'], (int) $conn['last_integrity'] ),
				'queue_depth'     => Queue::count(),
				'last_error_code' => $error,
			)
		);
	}

	/**
	 * Send a heartbeat now.
	 */
	public static function send(): Response {
		if ( ! Connection::is_paired() ) {
			return Response::local_error( 'not_connected', __( 'The connector is not paired.', 'phoneixguard' ) );
		}
		if ( ! Lock::acquire( 'heartbeat', 60 ) ) {
			return Response::local_error( 'busy', __( 'A heartbeat is already in progress.', 'phoneixguard' ) );
		}
		try {
			$event_id = Util::uuid4();
			return Dispatcher::deliver( Endpoints::HEARTBEAT, self::payload( $event_id ), $event_id, 'heartbeat' );
		} finally {
			Lock::release( 'heartbeat' );
		}
	}

	/**
	 * Confirm a rotated credential (re-pairing, GAP-065): the server then revokes
	 * every other credential of this connector. Must be signed by the NEW credential.
	 */
	public static function acknowledge_rotation(): bool {
		if ( ! CredentialStore::rotation_pending() ) {
			return true;
		}
		$ack = Dispatcher::deliver( Endpoints::ROTATE_ACK, Schema::rotate_ack( CredentialStore::key_id() ), Util::uuid4(), 'other' );
		if ( $ack->is_success() ) {
			CredentialStore::complete_rotation();
			Logger::info( 'rotation_complete', 'Connector credential rotated; previous credential revoked by SiteWatcher' );
			return true;
		}
		Logger::warning( 'rotation_ack_pending', 'Rotation acknowledgement not yet accepted; will retry', array( 'code' => $ack->code ) );
		return false;
	}
}
