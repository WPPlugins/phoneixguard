<?php
/**
 * Queue flushing and snapshot scheduling.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Connector;

use PhoneixRise\PhoneixGuard\API\Endpoints;
use PhoneixRise\PhoneixGuard\API\Schema;
use PhoneixRise\PhoneixGuard\Core\Lock;
use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Integrity\DatabaseWatch;
use PhoneixRise\PhoneixGuard\Inventory\Collector;
use PhoneixRise\PhoneixGuard\Scheduler\Backoff;
use PhoneixRise\PhoneixGuard\Security\PostureChecks;
use PhoneixRise\PhoneixGuard\Storage\Queue;
use PhoneixRise\PhoneixGuard\Support\Logger;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Background synchronisation. Never runs during front-end rendering.
 */
final class Sync {

	const BUDGET_SECONDS = 5;

	/**
	 * Deliver due queue items within the wall-clock budget.
	 *
	 * @param int $budget Seconds.
	 * @return array{sent:int,failed:int,rejected:int}
	 */
	public static function flush( int $budget = self::BUDGET_SECONDS ): array {
		$result = array(
			'sent'     => 0,
			'failed'   => 0,
			'rejected' => 0,
		);
		if ( ! Connection::is_connected() || Backoff::active() ) {
			return $result;
		}
		if ( ! Lock::acquire( 'flush', 120 ) ) {
			return $result;
		}
		$start = microtime( true );
		try {
			foreach ( Queue::due( 100 ) as $item ) {
				if ( ( microtime( true ) - $start ) >= $budget ) {
					break;
				}
				$response = Dispatcher::deliver( $item['endpoint'], $item['payload'], $item['id'], self::category( $item['type'] ) );
				if ( $response->is_success() ) {
					Queue::remove( $item['id'] );
					++$result['sent'];
					continue;
				}
				if ( $response->is_retryable() || $response->is_auth_failure() ) {
					$state = Backoff::state();
					Queue::defer( $item['id'], $state['until'] );
					++$result['failed'];
					break; // Stop on outage; whole queue backs off.
				}
				// Schema/permission rejection: never retry, count as dropped.
				Queue::remove( $item['id'] );
				Options::bump_stat( 'rejected_items' );
				++$result['rejected'];
			}
		} finally {
			Lock::release( 'flush' );
		}
		return $result;
	}

	/**
	 * Map queue type to a last_* category.
	 *
	 * @param string $type Item type.
	 */
	private static function category( string $type ): string {
		switch ( $type ) {
			case 'inventory':
				return 'inventory';
			case 'posture':
				return 'posture';
			case 'event':
				return 'events';
			default:
				return 'other';
		}
	}

	/**
	 * Collect and queue an inventory snapshot (latest replaces pending).
	 */
	public static function queue_inventory(): ?string {
		if ( ! Options::setting( 'collect_inventory' ) ) {
			return null;
		}
		// The queue item id IS the body event_id (the server's idempotency key).
		$id = Util::uuid4();
		return Queue::enqueue(
			'inventory',
			Endpoints::INVENTORY,
			Schema::inventory( $id, Collector::collect() ),
			Queue::PRIORITY_INVENTORY,
			array(
				'id'           => $id,
				'replace_type' => true,
			)
		);
	}

	/**
	 * Run posture checks, store results locally and queue a snapshot.
	 */
	public static function queue_posture(): ?string {
		if ( ! Options::setting( 'collect_posture' ) ) {
			return null;
		}
		$checks = PostureChecks::run();
		Options::put(
			Options::POSTURE_LAST,
			array(
				'ran_at'  => time(),
				'checks'  => $checks,
				'reasons' => PostureChecks::reasons(),
			)
		);
		$id = Util::uuid4();
		return Queue::enqueue(
			'posture',
			Endpoints::POSTURE,
			Schema::posture( $id, $checks ),
			Queue::PRIORITY_POSTURE,
			array(
				'id'           => $id,
				'replace_type' => true,
			)
		);
	}

	/**
	 * Daily job: inventory + posture, then flush.
	 */
	public static function daily(): void {
		if ( ! Connection::is_paired() ) {
			return;
		}
		self::queue_inventory();
		self::queue_posture();
		self::flush();
		DatabaseWatch::run(); // Only with integrity consent and the setting on.
	}

	/**
	 * Admin "Sync now": heartbeat, snapshots and flush.
	 *
	 * @return array{heartbeat:bool,sent:int,failed:int,rejected:int}
	 */
	public static function sync_now(): array {
		$hb = Heartbeat::send();
		self::queue_inventory();
		self::queue_posture();
		$flush = self::flush();
		Logger::info( 'manual_sync', 'Manual synchronisation run', $flush );
		return array_merge( array( 'heartbeat' => $hb->is_success() ), $flush );
	}
}
