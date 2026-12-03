<?php
/**
 * Frozen connector endpoint map (SW-CON-WP-04 §8).
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\API;

defined( 'ABSPATH' ) || exit;

/**
 * The only paths the transport will call. Nothing from a cloud response can add to this list.
 */
final class Endpoints {

	const PAIR        = 'pair';
	const HEARTBEAT   = 'heartbeat';
	const EVENTS      = 'events';
	const INVENTORY   = 'inventory';
	const POSTURE     = 'posture';
	const INTEGRITY   = 'integrity';
	const DIAGNOSTICS = 'diagnostics';
	const ROTATE_ACK  = 'rotate_ack';
	const MESSAGES    = 'messages';
	const DATABASE    = 'database';
	const PERFORMANCE = 'performance';
	const SECURITY    = 'security';

	/**
	 * Key => path.
	 *
	 * @return array<string,string>
	 */
	public static function map(): array {
		return array(
			self::PAIR        => '/api/v1/connectors/wordpress/pair',
			self::HEARTBEAT   => '/api/v1/connectors/wordpress/heartbeat',
			self::EVENTS      => '/api/v1/connectors/wordpress/events',
			self::INVENTORY   => '/api/v1/connectors/wordpress/inventory/snapshots',
			self::POSTURE     => '/api/v1/connectors/wordpress/posture/snapshots',
			self::INTEGRITY   => '/api/v1/connectors/wordpress/integrity/batches',
			self::DIAGNOSTICS => '/api/v1/connectors/wordpress/diagnostics',
			self::ROTATE_ACK  => '/api/v1/connectors/wordpress/credentials/rotate/ack',
			self::MESSAGES    => '/api/v1/connectors/wordpress/messages',
			self::DATABASE    => '/api/v1/connectors/wordpress/database/snapshots',
			self::PERFORMANCE => '/api/v1/connectors/wordpress/performance/snapshots',
			self::SECURITY    => '/api/v1/connectors/wordpress/security',
		);
	}

	/**
	 * Path for a key, or '' if unknown.
	 *
	 * @param string $key Endpoint key.
	 */
	public static function path( string $key ): string {
		$map = self::map();
		return isset( $map[ $key ] ) ? $map[ $key ] : '';
	}
}
