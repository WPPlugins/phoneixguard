<?php
/**
 * HMAC-SHA256 request signing per SW-CON-WP-04 §5.1.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Authentication;

use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Request signature: lowercase_hex(HMAC_SHA256(secret, timestamp + "." + nonce + "." + raw_body))
 *
 * The HMAC key is the RAW 32-byte secret: the base64url-decoded value of the
 * connector_secret returned by the pair endpoint (server: secrets.token_bytes(32),
 * signing.signature(secret: bytes, ...)). See docs/adr/0003-hmac-key-encoding.md.
 */
final class Signer {

	/**
	 * Compute the signature over the exact transmitted body bytes.
	 *
	 * @param string $secret    Connector secret (base64url, as delivered).
	 * @param string $timestamp Unix seconds as string.
	 * @param string $nonce     Random nonce.
	 * @param string $raw_body  Exact request body.
	 */
	public static function sign( string $secret, string $timestamp, string $nonce, string $raw_body ): string {
		return strtolower( hash_hmac( 'sha256', $timestamp . '.' . $nonce . '.' . $raw_body, self::key_bytes( $secret ) ) );
	}

	/**
	 * Decode a base64url secret (padding optional) to the raw HMAC key bytes.
	 *
	 * @param string $secret base64url secret.
	 */
	public static function key_bytes( string $secret ): string {
		$b64 = strtr( $secret, '-_', '+/' );
		$pad = strlen( $b64 ) % 4;
		if ( $pad ) {
			$b64 .= str_repeat( '=', 4 - $pad );
		}
		$raw = base64_decode( $b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes the connector secret (base64url), not code.
		return false === $raw ? '' : $raw;
	}

	/**
	 * Constant-time verification (used by tests and contract checks).
	 *
	 * @param string $secret    Secret.
	 * @param string $timestamp Timestamp.
	 * @param string $nonce     Nonce.
	 * @param string $raw_body  Body.
	 * @param string $signature Presented signature.
	 */
	public static function verify( string $secret, string $timestamp, string $nonce, string $raw_body, string $signature ): bool {
		return hash_equals( self::sign( $secret, $timestamp, $nonce, $raw_body ), strtolower( $signature ) );
	}

	/**
	 * Fresh 128-bit nonce, hex encoded.
	 */
	public static function nonce(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * True when a timestamp is within the ±300 s skew window.
	 *
	 * @param int $timestamp Timestamp.
	 * @param int $now       Now.
	 * @param int $skew      Allowed skew.
	 */
	public static function timestamp_valid( int $timestamp, int $now, int $skew = 300 ): bool {
		return abs( $now - $timestamp ) <= $skew;
	}

	/**
	 * Build the full signed header set.
	 *
	 * @param string      $key_id    Credential public identifier.
	 * @param string      $secret    Secret.
	 * @param string      $raw_body  Body.
	 * @param string      $event_id  Idempotency UUID.
	 * @param int|null    $timestamp Override timestamp.
	 * @param string|null $nonce     Override nonce.
	 * @return array<string,string>
	 */
	public static function headers( string $key_id, string $secret, string $raw_body, string $event_id, ?int $timestamp = null, ?string $nonce = null ): array {
		$timestamp = null === $timestamp ? time() : $timestamp;
		$nonce     = null === $nonce ? self::nonce() : $nonce;
		$ts        = (string) $timestamp;
		return array(
			'X-SiteWatch-Key'       => $key_id,
			'X-SiteWatch-Timestamp' => $ts,
			'X-SiteWatch-Nonce'     => $nonce,
			'X-SiteWatch-Signature' => self::sign( $secret, $ts, $nonce, $raw_body ),
			'X-Connector-Version'   => PHONEIXGUARD_VERSION,
			'X-SiteWatch-Event-Id'  => Util::is_uuid( $event_id ) ? $event_id : Util::uuid4(),
			'Content-Type'          => 'application/json',
		);
	}
}
