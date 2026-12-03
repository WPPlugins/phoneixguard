<?php
/**
 * Messages from SiteWatcher for the plugin dashboard (ADR-0008).
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Admin;

use PhoneixRise\PhoneixGuard\API\Client;
use PhoneixRise\PhoneixGuard\API\Endpoints;
use PhoneixRise\PhoneixGuard\API\Schema;
use PhoneixRise\PhoneixGuard\Connector\Connection;
use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Integrity\LineIndex;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

/**
 * SiteWatcher staff publish *flash* messages (announcements) and *upgrade*
 * messages (shown until the workspace has a paid plan) in their CMS. The plugin
 * fetches them with a signed request at most once an hour, caches them in a
 * non-autoloaded option, and prints them on the Overview screen.
 *
 * Nothing in a message can run code: titles are plain text, bodies pass wp_kses
 * with a few inline tags, and buttons only link to https URLs.
 */
final class CloudMessages {

	const DEFAULT_REFRESH = 3600;
	const MIN_REFRESH     = 300;
	const USER_META       = 'phoneixguard_dismissed_messages';
	const TONES           = array( 'info', 'success', 'warning', 'critical' );

	/**
	 * Test seam for the transport (same signature as Client::send).
	 *
	 * @var callable|null
	 */
	public static $transport = null;

	/**
	 * Cached data: fetched_at, messages, plan, upgrade_url, refresh_after_s.
	 *
	 * @return array<string,mixed>
	 */
	public static function cached(): array {
		$value = get_option( Options::CLOUD_MESSAGES, array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Fetch when the cache is older than the server's refresh interval (or forced).
	 *
	 * @param bool $force Ignore the cache age ("Check for messages now").
	 * @return bool True when SiteWatcher answered and the cache was replaced.
	 */
	public static function refresh( bool $force = false ): bool {
		if ( ! Connection::is_connected() ) {
			return false;
		}
		$cache   = self::cached();
		$refresh = max( self::MIN_REFRESH, (int) ( $cache['refresh_after_s'] ?? self::DEFAULT_REFRESH ) );
		if ( ! $force && isset( $cache['fetched_at'] ) && time() - (int) $cache['fetched_at'] < $refresh ) {
			return false;
		}
		$event_id = Util::uuid4();
		$payload  = Schema::messages_request( $event_id );
		$args     = array(
			'event_id' => $event_id,
			'timeout'  => 5, // Called while an admin screen renders: keep it short.
		);
		$response = self::$transport ? call_user_func( self::$transport, Endpoints::MESSAGES, $payload, $args ) : Client::send( Endpoints::MESSAGES, $payload, $args );
		if ( ! $response->is_success() || ! is_array( $response->data ) ) {
			// Keep showing the previous messages; try again after the interval.
			$cache['fetched_at'] = time();
			update_option( Options::CLOUD_MESSAGES, $cache, false );
			return false;
		}
		$data = $response->data;
		if ( isset( $data['integrity_baseline_version'] ) ) {
			LineIndex::observe_cloud_version( (int) $data['integrity_baseline_version'] );
		}
		update_option(
			Options::CLOUD_MESSAGES,
			array(
				'fetched_at'      => time(),
				'messages'        => self::clean_all( isset( $data['messages'] ) && is_array( $data['messages'] ) ? $data['messages'] : array() ),
				'plan'            => array(
					'paid' => ! empty( $data['plan']['paid'] ),
					'name' => isset( $data['plan']['plan'] ) ? sanitize_text_field( (string) $data['plan']['plan'] ) : '',
				),
				'upgrade_url'     => self::https_url( (string) ( $data['upgrade_url'] ?? '' ) ),
				'refresh_after_s' => max( self::MIN_REFRESH, min( 86400, (int) ( $data['refresh_after_s'] ?? self::DEFAULT_REFRESH ) ) ),
			),
			false
		);
		return true;
	}

	/**
	 * Validate and sanitise messages from the cloud.
	 *
	 * @param array<int,mixed> $raw Messages.
	 * @return array<int,array<string,mixed>>
	 */
	public static function clean_all( array $raw ): array {
		$out = array();
		foreach ( array_slice( $raw, 0, 10 ) as $m ) {
			if ( ! is_array( $m ) || empty( $m['id'] ) || empty( $m['title'] ) ) {
				continue;
			}
			$id = (string) $m['id'];
			if ( ! preg_match( '/^[0-9a-f-]{36}$/', $id ) ) {
				continue;
			}
			$label = isset( $m['cta_label'] ) ? sanitize_text_field( (string) $m['cta_label'] ) : '';
			$url   = isset( $m['cta_url'] ) ? self::https_url( (string) $m['cta_url'] ) : '';
			$out[] = array(
				'id'          => $id,
				'kind'        => 'upgrade' === ( $m['kind'] ?? '' ) ? 'upgrade' : 'flash',
				'tone'        => in_array( $m['tone'] ?? '', self::TONES, true ) ? $m['tone'] : 'info',
				'title'       => substr( sanitize_text_field( (string) $m['title'] ), 0, 120 ),
				'body'        => wp_kses( (string) ( $m['body_html'] ?? '' ), self::allowed_html() ),
				'cta_label'   => '' !== $url ? substr( $label, 0, 40 ) : '',
				'cta_url'     => '' !== $label ? $url : '',
				'dismissible' => ! empty( $m['dismissible'] ),
				'version'     => (int) ( $m['version'] ?? 0 ),
			);
		}
		return $out;
	}

	/**
	 * Tags a message body may use.
	 *
	 * @return array<string,array<string,bool>>
	 */
	public static function allowed_html(): array {
		return array(
			'a'      => array( 'href' => true ),
			'b'      => array(),
			'strong' => array(),
			'em'     => array(),
			'i'      => array(),
			'br'     => array(),
		);
	}

	/**
	 * An https URL, or ''.
	 *
	 * @param string $url URL.
	 */
	private static function https_url( string $url ): string {
		$url = trim( $url );
		return 0 === strpos( $url, 'https://' ) && strlen( $url ) <= 500 ? esc_url_raw( $url, array( 'https' ) ) : '';
	}

	/**
	 * Messages to show the current user now.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function visible(): array {
		$cache     = self::cached();
		$dismissed = self::dismissed();
		$out       = array();
		foreach ( isset( $cache['messages'] ) && is_array( $cache['messages'] ) ? $cache['messages'] : array() as $m ) {
			if ( 'upgrade' === $m['kind'] && ! empty( $cache['plan']['paid'] ) ) {
				continue;
			}
			if ( $m['dismissible'] && isset( $dismissed[ $m['id'] ] ) && (int) $dismissed[ $m['id'] ] >= (int) $m['version'] ) {
				continue;
			}
			$out[] = $m;
		}
		return $out;
	}

	/**
	 * Dismissed message versions for the current user.
	 *
	 * @return array<string,int>
	 */
	private static function dismissed(): array {
		$value = get_user_meta( get_current_user_id(), self::USER_META, true );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Hide a message for the current user until it is edited again.
	 *
	 * @param string $id Message ID.
	 */
	public static function dismiss( string $id ): bool {
		foreach ( self::visible() as $m ) {
			if ( $m['id'] === $id && $m['dismissible'] ) {
				$dismissed        = self::dismissed();
				$dismissed[ $id ] = (int) $m['version'];
				update_user_meta( get_current_user_id(), self::USER_META, array_slice( $dismissed, -50, null, true ) );
				return true;
			}
		}
		return false;
	}

	/**
	 * Upgrade link (from the cloud, else the dashboard billing page).
	 */
	public static function upgrade_url(): string {
		$cache = self::cached();
		return isset( $cache['upgrade_url'] ) ? (string) $cache['upgrade_url'] : '';
	}
}
