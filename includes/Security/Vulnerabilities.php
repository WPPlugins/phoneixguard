<?php
/**
 * Known vulnerabilities of this site's plugins and themes, as found by SiteWatcher
 * (server ADR-0041), for the plugin's own screens.
 *
 * SiteWatcher matches the inventory this plugin sends against its vulnerability
 * database; this class fetches the result with a signed request and caches it. The
 * matching itself never runs here.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Security;

use PhoneixRise\PhoneixGuard\API\Client;
use PhoneixRise\PhoneixGuard\API\Endpoints;
use PhoneixRise\PhoneixGuard\API\Schema;
use PhoneixRise\PhoneixGuard\Connector\Connection;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Fetch, cache and look up vulnerability findings.
 */
final class Vulnerabilities {

	const OPTION     = 'phoneixguard_vulnerabilities';
	const REFRESH    = 3600;
	const SEVERITIES = array( 'critical', 'high', 'medium', 'low' );
	const MAX_ITEMS  = 500;

	/**
	 * Test seam for the transport (same signature as Client::send).
	 *
	 * @var callable|null
	 */
	public static $transport = null;

	/**
	 * Cached result: fetched_at, ok, counts, total, items, site_url.
	 *
	 * @return array<string,mixed>
	 */
	public static function cached(): array {
		$value = get_option( self::OPTION, array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Fetch when the cache is older than an hour (or forced). Returns whether
	 * SiteWatcher answered.
	 *
	 * @param bool $force Ignore the cache age ("Refresh").
	 */
	public static function refresh( bool $force = false ): bool {
		if ( ! Connection::is_connected() ) {
			return false;
		}
		$cache = self::cached();
		if ( ! $force && isset( $cache['fetched_at'] ) && time() - (int) $cache['fetched_at'] < self::REFRESH ) {
			return false;
		}
		$event_id = Util::uuid4();
		$payload  = Schema::messages_request( $event_id );
		$args     = array(
			'event_id' => $event_id,
			'timeout'  => 5, // Called while an admin screen renders: keep it short.
		);
		$response = self::$transport ? call_user_func( self::$transport, Endpoints::SECURITY, $payload, $args ) : Client::send( Endpoints::SECURITY, $payload, $args );
		if ( ! $response->is_success() || ! is_array( $response->data ) ) {
			$cache['fetched_at'] = time(); // Keep the previous result; retry after the interval.
			update_option( self::OPTION, $cache, false );
			return false;
		}
		update_option( self::OPTION, self::clean( $response->data ), false );
		return true;
	}

	/**
	 * Validate and sanitise the server's answer.
	 *
	 * @param array<string,mixed> $data Response data.
	 * @return array<string,mixed>
	 */
	public static function clean( array $data ): array {
		$items = array();
		$raw   = isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array();
		foreach ( array_slice( $raw, 0, self::MAX_ITEMS ) as $i ) {
			if ( ! is_array( $i ) ) {
				continue;
			}
			$severity = isset( $i['severity'] ) && in_array( $i['severity'], self::SEVERITIES, true ) ? $i['severity'] : 'medium';
			$items[]  = array(
				'kind'              => self::text( $i, 'kind', 20 ),
				'slug'              => self::text( $i, 'slug', 200 ),
				'severity'          => $severity,
				'title'             => self::text( $i, 'title', 300 ),
				'reason'            => self::text( $i, 'reason', 2000 ),
				'fix'               => self::text( $i, 'fix', 600 ),
				'cve'               => self::text( $i, 'cve', 32 ),
				'cvss'              => self::text( $i, 'cvss', 120 ),
				'installed_version' => self::text( $i, 'installed_version', 60 ),
				'fixed_in'          => self::text( $i, 'fixed_in', 80 ),
				'advisory'          => self::https( $i, 'advisory' ),
				'url'               => self::https( $i, 'url' ),
			);
		}
		$counts = array_fill_keys( self::SEVERITIES, 0 );
		foreach ( $items as $i ) {
			++$counts[ $i['severity'] ];
		}
		return array(
			'fetched_at' => time(),
			'ok'         => true,
			'counts'     => $counts,
			'total'      => count( $items ),
			'items'      => $items,
			'site_url'   => self::https( $data, 'site_url' ),
		);
	}

	/**
	 * Findings for one plugin or theme.
	 *
	 * @param string $kind 'plugin' or 'theme'.
	 * @param string $slug Slug (folder name).
	 * @return array<int,array<string,string>>
	 */
	public static function for_component( string $kind, string $slug ): array {
		$cache = self::cached();
		$out   = array();
		foreach ( isset( $cache['items'] ) && is_array( $cache['items'] ) ? $cache['items'] : array() as $i ) {
			if ( $i['kind'] === $kind && $i['slug'] === $slug ) {
				$out[] = $i;
			}
		}
		return $out;
	}

	/**
	 * Plain text field, bounded.
	 *
	 * @param array<string,mixed> $a   Source.
	 * @param string              $key Key.
	 * @param int                 $max Maximum length.
	 */
	private static function text( array $a, string $key, int $max ): string {
		$v = isset( $a[ $key ] ) && is_scalar( $a[ $key ] ) ? (string) $a[ $key ] : '';
		$v = sanitize_text_field( $v );
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max ) : substr( $v, 0, $max );
	}

	/**
	 * An https URL or ''.
	 *
	 * @param array<string,mixed> $a   Source.
	 * @param string              $key Key.
	 */
	private static function https( array $a, string $key ): string {
		$v = isset( $a[ $key ] ) && is_string( $a[ $key ] ) ? trim( $a[ $key ] ) : '';
		return 0 === strpos( $v, 'https://' ) ? esc_url_raw( $v ) : '';
	}
}
