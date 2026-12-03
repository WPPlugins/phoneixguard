<?php
/**
 * Structured, deduplicated, privacy-minimised event recording (03 §5.7).
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Events;

use PhoneixRise\PhoneixGuard\API\Endpoints;
use PhoneixRise\PhoneixGuard\API\Schema;
use PhoneixRise\PhoneixGuard\Connector\Connection;
use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Scheduler\Scheduler;
use PhoneixRise\PhoneixGuard\Storage\Queue;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Events are only queued here; delivery happens in a background cron run so
 * page requests never wait on the network.
 */
final class EventRecorder {

	const HISTORY_MAX = 50;

	/**
	 * Server event types (schemas.EVENT_PAYLOADS) => allowed payload keys.
	 *
	 * @return array<string,string[]>
	 */
	public static function schemas(): array {
		$admin     = array( 'actor_ref', 'target_ref' );
		$component = array( 'actor_ref', 'slug', 'version' );
		return array(
			'admin.created'            => $admin,
			'admin.deleted'            => $admin,
			'admin.role_changed'       => array( 'actor_ref', 'target_ref', 'old_roles', 'new_roles' ),
			'plugin.activated'         => $component,
			'plugin.deactivated'       => $component,
			'plugin.installed'         => $component,
			'plugin.deleted'           => $component,
			'theme.activated'          => $component,
			'theme.updated'            => $component,
			'integrity.scan_started'   => array( 'scan_id' ),
			'integrity.scan_completed' => array( 'scan_id' ),
			'connector.notice'         => array( 'code', 'level' ),
		);
	}

	/**
	 * Allowlisted event types.
	 *
	 * @return string[]
	 */
	public static function types(): array {
		return array_keys( self::schemas() );
	}

	/**
	 * Record an event.
	 *
	 * @param string              $type    Allowlisted type.
	 * @param array<string,mixed> $payload Payload (unknown keys are dropped).
	 * @param string              $subject Dedupe subject (e.g. plugin slug).
	 * @return string|null Queued event id.
	 */
	public static function record( string $type, array $payload, string $subject = '' ): ?string {
		$schemas = self::schemas();
		if ( ! isset( $schemas[ $type ] ) || ! Connection::is_paired() ) {
			return null;
		}
		$always = 0 === strpos( $type, 'connector.' ) || 0 === strpos( $type, 'integrity.' );
		if ( ! $always && ! Options::setting( 'collect_events' ) ) {
			return null;
		}
		if ( in_array( 'actor_ref', $schemas[ $type ], true ) && ! isset( $payload['actor_ref'] ) ) {
			$actor = get_current_user_id();
			if ( $actor > 0 ) {
				$payload['actor_ref'] = self::pseudonym( $actor );
			}
		}
		$payload = array_intersect_key( $payload, array_flip( $schemas[ $type ] ) );
		foreach ( $payload as $k => $v ) {
			if ( null === $v ) {
				unset( $payload[ $k ] );
			}
		}

		$event_id = Util::uuid4();
		$id       = Queue::enqueue(
			'event',
			Endpoints::EVENTS,
			Schema::event( $event_id, $type, $payload, time() ),
			Queue::PRIORITY_EVENT,
			array(
				'id'            => $event_id,
				'dedupe_key'    => $type . '|' . $subject,
				'dedupe_window' => 60,
			)
		);
		if ( $id === $event_id ) {
			self::remember( $type, $subject );
			Scheduler::schedule_flush();
		}
		return $id;
	}

	/**
	 * Record a connector.notice event.
	 *
	 * @param string $code  Token, e.g. plugin_paired.
	 * @param string $level info|warning|error.
	 */
	public static function notice( string $code, string $level = 'info' ): ?string {
		$level = in_array( $level, array( 'info', 'warning', 'error' ), true ) ? $level : 'info';
		return self::record(
			'connector.notice',
			array(
				'code'  => Schema::token( $code ),
				'level' => $level,
			),
			'notice|' . $code
		);
	}

	/**
	 * Stable pseudonymous user reference: HMAC of the user ID with a random,
	 * install-local key. Matches the server Ref pattern ^[A-Za-z0-9_:\-]+$.
	 *
	 * @param int $user_id User id.
	 */
	public static function pseudonym( int $user_id ): string {
		$key = (string) get_option( Options::PSEUDONYM_KEY, '' );
		if ( '' === $key ) {
			$key = bin2hex( random_bytes( 32 ) );
			add_option( Options::PSEUDONYM_KEY, $key, '', false );
			$key = (string) get_option( Options::PSEUDONYM_KEY, $key );
		}
		return 'u_' . substr( hash_hmac( 'sha256', 'user:' . $user_id, $key ), 0, 32 );
	}

	/**
	 * Keep a small local history for the Events screen.
	 *
	 * @param string $type    Type.
	 * @param string $subject Subject.
	 */
	private static function remember( string $type, string $subject ): void {
		$history   = Options::get_array( Options::EVENT_HISTORY );
		$history[] = array(
			'time'    => time(),
			'type'    => $type,
			'subject' => (string) substr( $subject, 0, 100 ),
		);
		if ( count( $history ) > self::HISTORY_MAX ) {
			$history = array_slice( $history, -self::HISTORY_MAX );
		}
		Options::put( Options::EVENT_HISTORY, $history );
	}

	/**
	 * Recent history, newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function history(): array {
		return array_reverse( Options::get_array( Options::EVENT_HISTORY ) );
	}
}
