<?php
/**
 * HTTPS transport to the SiteWatcher connector API via the WordPress HTTP API.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\API;

use PhoneixRise\PhoneixGuard\Authentication\CredentialStore;
use PhoneixRise\PhoneixGuard\Authentication\Signer;
use PhoneixRise\PhoneixGuard\Core\Environment;
use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Enforces: HTTPS, host allowlist, TLS verification, no redirects, strict
 * timeouts, bounded request and response sizes, JSON depth limits.
 */
final class Client {

	const MAX_REQUEST_BYTES   = 262144;  // 256 KiB: server cap for ordinary routes (03 §5.1).
	const MAX_INTEGRITY_BYTES = 1048576; // 1 MiB: server cap for integrity batches.
	const MAX_RESPONSE_BYTES  = 262144; // 256 KiB.
	const TIMEOUT             = 10;
	const MAX_JSON_DEPTH      = 16;

	/**
	 * Send a request.
	 *
	 * @param string              $endpoint Endpoint key (Endpoints::*).
	 * @param array<string,mixed> $payload  JSON payload.
	 * @param array<string,mixed> $args     signed (bool, default true), event_id (string), timeout (int).
	 */
	public static function send( string $endpoint, array $payload, array $args = array() ): Response {
		$signed  = ! isset( $args['signed'] ) || (bool) $args['signed'];
		$timeout = isset( $args['timeout'] ) ? max( 1, min( self::TIMEOUT, (int) $args['timeout'] ) ) : self::TIMEOUT;

		$path = Endpoints::path( $endpoint );
		$base = Environment::api_base();
		if ( '' === $path || '' === $base ) {
			return Response::local_error( 'config_error', __( 'The SiteWatcher API endpoint is not configured in this build.', 'phoneixguard' ) );
		}
		$url = $base . $path;
		if ( ! Environment::is_trusted_url( $url ) ) {
			return Response::local_error( 'untrusted_endpoint', __( 'Refusing to contact an untrusted endpoint.', 'phoneixguard' ) );
		}

		$body = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES );
		if ( false === $body ) {
			return Response::local_error( 'encode_error', __( 'Payload could not be encoded as JSON.', 'phoneixguard' ) );
		}
		$limit = Endpoints::INTEGRITY === $endpoint ? self::MAX_INTEGRITY_BYTES : self::MAX_REQUEST_BYTES;
		if ( strlen( $body ) > $limit ) {
			return Response::local_error( 'payload_too_large', __( 'Payload exceeds the connector request size limit.', 'phoneixguard' ) );
		}

		$headers = array(
			'Content-Type'        => 'application/json',
			'Accept'              => 'application/json, application/problem+json',
			'X-Connector-Version' => PHONEIXGUARD_VERSION,
		);
		if ( $signed ) {
			$key_id = CredentialStore::key_id();
			$secret = CredentialStore::secret();
			if ( '' === $key_id || '' === $secret ) {
				return Response::local_error( 'not_connected', __( 'No connector credential is stored.', 'phoneixguard' ) );
			}
			$event_id = isset( $args['event_id'] ) ? (string) $args['event_id'] : Util::uuid4();
			$headers  = array_merge( $headers, Signer::headers( $key_id, $secret, $body, $event_id, self::now() ) );
		}

		$raw = wp_remote_post(
			$url,
			array(
				'timeout'             => $timeout,
				'redirection'         => 0,
				'sslverify'           => true,
				'reject_unsafe_urls'  => true,
				'limit_response_size' => self::MAX_RESPONSE_BYTES,
				'user-agent'          => 'SiteWatcherConnector/' . PHONEIXGUARD_VERSION . ' (WordPress)',
				'headers'             => $headers,
				'body'                => $body,
				'data_format'         => 'body',
			)
		);

		return self::parse( $raw );
	}

	/**
	 * Signing timestamp corrected by the server clock offset learned at pairing/heartbeat.
	 */
	public static function now(): int {
		$conn   = Options::get_array( Options::CONNECTION );
		$offset = isset( $conn['clock_offset'] ) ? (int) $conn['clock_offset'] : 0;
		// Only apply a meaningful, bounded correction.
		if ( abs( $offset ) < 30 || abs( $offset ) > 86400 ) {
			$offset = 0;
		}
		return time() + $offset;
	}

	/**
	 * Convert a wp_remote_* result into a Response.
	 *
	 * @param array<string,mixed>|\WP_Error $raw Raw result.
	 */
	public static function parse( $raw ): Response {
		if ( is_wp_error( $raw ) ) {
			return new Response( 0, null, 'network_error', __( 'Could not reach SiteWatcher. The site will keep working; the connector will retry automatically.', 'phoneixguard' ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $raw );
		if ( $status >= 300 && $status < 400 ) {
			return new Response( $status, null, 'unexpected_redirect', __( 'SiteWatcher responded with a redirect, which is not allowed for connector traffic.', 'phoneixguard' ) );
		}
		$body    = (string) wp_remote_retrieve_body( $raw );
		$decoded = '' === $body ? array() : json_decode( $body, true, self::MAX_JSON_DEPTH );
		if ( '' !== $body && ! is_array( $decoded ) ) {
			$decoded = array();
			if ( $status >= 200 && $status < 300 ) {
				return new Response( $status, null, 'invalid_response', __( 'SiteWatcher returned a response that is not valid JSON.', 'phoneixguard' ) );
			}
		}

		$retry_after = 0;
		$retry_raw   = wp_remote_retrieve_header( $raw, 'retry-after' );
		if ( is_string( $retry_raw ) && '' !== $retry_raw ) {
			$retry_after = ctype_digit( $retry_raw ) ? (int) $retry_raw : max( 0, (int) strtotime( $retry_raw ) - time() );
			$retry_after = min( $retry_after, 86400 );
		}

		$request_id = '';
		if ( isset( $decoded['request_id'] ) && is_string( $decoded['request_id'] ) ) {
			$request_id = preg_replace( '/[^A-Za-z0-9\-]/', '', substr( $decoded['request_id'], 0, 64 ) );
		} else {
			$hdr = wp_remote_retrieve_header( $raw, 'x-request-id' );
			if ( is_string( $hdr ) ) {
				$request_id = preg_replace( '/[^A-Za-z0-9\-]/', '', substr( $hdr, 0, 64 ) );
			}
		}

		$server_time = 0;
		$date        = wp_remote_retrieve_header( $raw, 'date' );
		if ( is_string( $date ) && '' !== $date ) {
			$parsed      = strtotime( $date );
			$server_time = false === $parsed ? 0 : (int) $parsed;
		}

		if ( $status >= 200 && $status < 300 ) {
			$data             = isset( $decoded['data'] ) && is_array( $decoded['data'] ) ? $decoded['data'] : array();
			$out              = new Response( $status, $data, '', '', (string) $request_id, $retry_after );
			$out->server_time = $server_time;
			return $out;
		}

		$code             = isset( $decoded['code'] ) && is_string( $decoded['code'] ) ? preg_replace( '/[^A-Z0-9_]/', '', strtoupper( substr( $decoded['code'], 0, 64 ) ) ) : 'HTTP_' . $status;
		$detail           = isset( $decoded['detail'] ) && is_string( $decoded['detail'] ) ? sanitize_text_field( substr( $decoded['detail'], 0, 300 ) ) : '';
		$out              = new Response( $status, null, (string) $code, $detail, (string) $request_id, $retry_after );
		$out->server_time = $server_time;
		return $out;
	}
}
