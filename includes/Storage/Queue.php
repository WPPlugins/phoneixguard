<?php
/**
 * Bounded local outbound queue (spec §7): max 500 items or 10 MiB, 72 h TTL, priority ordered.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Storage;

use PhoneixRise\PhoneixGuard\Core\Lock;
use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Support\Logger;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Items: id (UUID, reused as X-SiteWatch-Event-Id), type, endpoint, payload,
 * priority, created_at, attempts, next_attempt_at, bytes, dedupe_key.
 */
final class Queue {

	const MAX_ITEMS = 500;
	const MAX_BYTES = 10485760;
	const TTL       = 259200;

	/** Lower number = higher priority: integrity completion / posture / admin events / heartbeat. */
	const PRIORITY_INTEGRITY   = 1;
	const PRIORITY_POSTURE     = 2;
	const PRIORITY_EVENT       = 3;
	const PRIORITY_INVENTORY   = 4;
	const PRIORITY_DIAGNOSTICS = 5;

	/**
	 * Add an item.
	 *
	 * @param string              $type     Item type (event|inventory|posture|diagnostics).
	 * @param string              $endpoint Endpoint key.
	 * @param array<string,mixed> $payload  Payload.
	 * @param int                 $priority Priority.
	 * @param array<string,mixed> $opts     id, replace_type (bool), dedupe_key, dedupe_window.
	 * @return string|null Item id, or null if not queued.
	 */
	public static function enqueue( string $type, string $endpoint, array $payload, int $priority, array $opts = array() ): ?string {
		$json = wp_json_encode( $payload );
		if ( false === $json ) {
			return null;
		}
		$bytes = strlen( $json );
		if ( $bytes > self::MAX_BYTES ) {
			Options::bump_stat( 'dropped_items' );
			return null;
		}
		if ( ! Lock::acquire_wait( 'queue' ) ) {
			Options::bump_stat( 'dropped_items' );
			Logger::warning( 'queue_lock', 'Queue busy; item dropped', array( 'type' => $type ) );
			return null;
		}
		try {
			$items = self::load();
			$now   = time();

			$dedupe = isset( $opts['dedupe_key'] ) ? (string) $opts['dedupe_key'] : '';
			$window = isset( $opts['dedupe_window'] ) ? (int) $opts['dedupe_window'] : 60;
			if ( '' !== $dedupe ) {
				foreach ( $items as $item ) {
					if ( $item['dedupe_key'] === $dedupe && ( $now - $item['created_at'] ) <= $window ) {
						Options::bump_stat( 'deduplicated_items' );
						return $item['id'];
					}
				}
			}

			if ( ! empty( $opts['replace_type'] ) ) {
				foreach ( $items as $id => $item ) {
					if ( $item['type'] === $type ) {
						unset( $items[ $id ] );
					}
				}
			}

			$id           = isset( $opts['id'] ) && Util::is_uuid( $opts['id'] ) ? (string) $opts['id'] : Util::uuid4();
			$items[ $id ] = array(
				'id'              => $id,
				'type'            => $type,
				'endpoint'        => $endpoint,
				'payload'         => $payload,
				'priority'        => $priority,
				'created_at'      => $now,
				'attempts'        => 0,
				'next_attempt_at' => 0,
				'bytes'           => $bytes,
				'dedupe_key'      => $dedupe,
			);

			$items = self::enforce_limits( $items );
			self::save( $items );
			return isset( $items[ $id ] ) ? $id : null;
		} finally {
			Lock::release( 'queue' );
		}
	}

	/**
	 * Items due for delivery in priority order.
	 *
	 * @param int $limit Max items.
	 * @return array<int,array<string,mixed>>
	 */
	public static function due( int $limit = 50 ): array {
		self::purge_expired();
		$now   = time();
		$items = array_filter(
			self::load(),
			static function ( $item ) use ( $now ) {
				return (int) $item['next_attempt_at'] <= $now;
			}
		);
		uasort( $items, array( __CLASS__, 'compare' ) );
		return array_slice( array_values( $items ), 0, $limit );
	}

	/**
	 * Remove undelivered items whose payload contains a string (privacy erasure).
	 *
	 * @param string $needle Exact substring of the JSON payload, e.g. a pseudonymous user reference.
	 * @return int Items removed.
	 */
	public static function remove_containing( string $needle ): int {
		if ( '' === $needle ) {
			return 0;
		}
		$removed = 0;
		self::mutate(
			static function ( array $items ) use ( $needle, &$removed ) {
				foreach ( $items as $id => $item ) {
					$json = wp_json_encode( $item['payload'] );
					if ( is_string( $json ) && false !== strpos( $json, $needle ) ) {
						unset( $items[ $id ] );
						++$removed;
					}
				}
				return $items;
			}
		);
		return $removed;
	}

	/**
	 * Remove a delivered/rejected item.
	 *
	 * @param string $id Id.
	 */
	public static function remove( string $id ): void {
		self::mutate(
			static function ( array $items ) use ( $id ) {
				unset( $items[ $id ] );
				return $items;
			}
		);
	}

	/**
	 * Record a failed attempt.
	 *
	 * @param string $id      Id.
	 * @param int    $next_at Next attempt time.
	 */
	public static function defer( string $id, int $next_at ): void {
		self::mutate(
			static function ( array $items ) use ( $id, $next_at ) {
				if ( isset( $items[ $id ] ) ) {
					++$items[ $id ]['attempts'];
					$items[ $id ]['next_attempt_at'] = $next_at;
				}
				return $items;
			}
		);
	}

	/**
	 * Drop expired items (72 h TTL) and count them.
	 */
	public static function purge_expired(): void {
		$cutoff = time() - self::TTL;
		self::mutate(
			static function ( array $items ) use ( $cutoff ) {
				foreach ( $items as $id => $item ) {
					if ( (int) $item['created_at'] < $cutoff ) {
						unset( $items[ $id ] );
						Options::bump_stat( 'expired_items' );
					}
				}
				return $items;
			}
		);
	}

	/**
	 * Pending item count.
	 */
	public static function count(): int {
		return count( self::load() );
	}

	/**
	 * Pending counts per type.
	 *
	 * @return array<string,int>
	 */
	public static function counts_by_type(): array {
		$out = array();
		foreach ( self::load() as $item ) {
			$out[ $item['type'] ] = ( isset( $out[ $item['type'] ] ) ? $out[ $item['type'] ] : 0 ) + 1;
		}
		return $out;
	}

	/**
	 * Total bytes queued.
	 */
	public static function bytes(): int {
		$total = 0;
		foreach ( self::load() as $item ) {
			$total += (int) $item['bytes'];
		}
		return $total;
	}

	/**
	 * Empty the queue.
	 */
	public static function clear(): void {
		Options::put( Options::QUEUE, array() );
	}

	/**
	 * Evict lowest-priority, oldest items until within item and byte caps.
	 *
	 * @param array<string,array<string,mixed>> $items Items.
	 * @return array<string,array<string,mixed>>
	 */
	private static function enforce_limits( array $items ): array {
		$bytes = 0;
		foreach ( $items as $item ) {
			$bytes += (int) $item['bytes'];
		}
		if ( count( $items ) <= self::MAX_ITEMS && $bytes <= self::MAX_BYTES ) {
			return $items;
		}
		// Eviction order: worst priority first, then oldest.
		$order = $items;
		uasort(
			$order,
			static function ( $a, $b ) {
				if ( $a['priority'] !== $b['priority'] ) {
					return $b['priority'] <=> $a['priority'];
				}
				return $a['created_at'] <=> $b['created_at'];
			}
		);
		foreach ( $order as $id => $item ) {
			if ( count( $items ) <= self::MAX_ITEMS && $bytes <= self::MAX_BYTES ) {
				break;
			}
			$bytes -= (int) $item['bytes'];
			unset( $items[ $id ] );
			Options::bump_stat( 'dropped_items' );
		}
		return $items;
	}

	/**
	 * Sort comparator: priority then age.
	 *
	 * @param array<string,mixed> $a A.
	 * @param array<string,mixed> $b B.
	 */
	private static function compare( array $a, array $b ): int {
		if ( $a['priority'] !== $b['priority'] ) {
			return $a['priority'] <=> $b['priority'];
		}
		return $a['created_at'] <=> $b['created_at'];
	}

	/**
	 * Locked read-modify-write.
	 *
	 * @param callable $mutator Mutator.
	 */
	private static function mutate( callable $mutator ): void {
		if ( ! Lock::acquire_wait( 'queue' ) ) {
			return;
		}
		try {
			self::save( $mutator( self::load() ) );
		} finally {
			Lock::release( 'queue' );
		}
	}

	/**
	 * Load items.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function load(): array {
		wp_cache_delete( Options::QUEUE, 'options' );
		return Options::get_array( Options::QUEUE );
	}

	/**
	 * Save items.
	 *
	 * @param array<string,array<string,mixed>> $items Items.
	 */
	private static function save( array $items ): void {
		Options::put( Options::QUEUE, $items );
	}
}
