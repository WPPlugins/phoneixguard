<?php
/**
 * Normalised cloud response (RFC 7807 problem+json aware).
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\API;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable value object.
 */
final class Response {

	/**
	 * HTTP status (0 = transport failure).
	 *
	 * @var int
	 */
	public $status;

	/**
	 * Decoded "data" member for success responses.
	 *
	 * @var array<string,mixed>|null
	 */
	public $data;

	/**
	 * Problem code, e.g. PAIRING_CODE_INVALID, or local transport code.
	 *
	 * @var string
	 */
	public $code;

	/**
	 * Safe human detail.
	 *
	 * @var string
	 */
	public $detail;

	/**
	 * Cloud request id for support correlation.
	 *
	 * @var string
	 */
	public $request_id;

	/**
	 * Retry-After seconds (0 if absent).
	 *
	 * @var int
	 */
	public $retry_after;

	/**
	 * Server clock from the HTTP Date header (0 if absent).
	 *
	 * @var int
	 */
	public $server_time = 0;

	/**
	 * Constructor.
	 *
	 * @param int                      $status      Status.
	 * @param array<string,mixed>|null $data        Data.
	 * @param string                   $code        Code.
	 * @param string                   $detail      Detail.
	 * @param string                   $request_id  Request id.
	 * @param int                      $retry_after Retry-After.
	 */
	public function __construct( int $status, ?array $data, string $code = '', string $detail = '', string $request_id = '', int $retry_after = 0 ) {
		$this->status      = $status;
		$this->data        = $data;
		$this->code        = $code;
		$this->detail      = $detail;
		$this->request_id  = $request_id;
		$this->retry_after = $retry_after;
	}

	/**
	 * Local (pre-network) failure.
	 *
	 * @param string $code   Code.
	 * @param string $detail Detail.
	 */
	public static function local_error( string $code, string $detail ): self {
		return new self( 0, null, $code, $detail );
	}

	/**
	 * 2xx.
	 */
	public function is_success(): bool {
		return $this->status >= 200 && $this->status < 300;
	}

	/**
	 * Duplicate acknowledgement (202 with duplicate:true) - still success.
	 */
	public function is_duplicate(): bool {
		return $this->is_success() && is_array( $this->data ) && ! empty( $this->data['duplicate'] );
	}

	/**
	 * Network errors, 408, 425, 429 and 5xx are retryable (spec §7). Local
	 * configuration/validation errors are not.
	 */
	public function is_retryable(): bool {
		if ( 0 === $this->status ) {
			return 'network_error' === $this->code;
		}
		return in_array( $this->status, array( 408, 425, 429 ), true ) || $this->status >= 500;
	}

	/**
	 * Credential invalid, revoked or expired (03 §5.8: 401). Also returned for
	 * clock skew > 300 s and replayed nonces.
	 */
	public function is_auth_failure(): bool {
		return 401 === $this->status;
	}

	/**
	 * 403: credential valid but the route/capability is not allowed, typically
	 * CONNECTOR_CAPABILITY_DENIED until a heartbeat declares the capability + consent.
	 */
	public function is_capability_denied(): bool {
		return 403 === $this->status;
	}

	/**
	 * Admin-safe message.
	 */
	public function message(): string {
		$msg = '' !== $this->detail ? $this->detail : $this->code;
		if ( '' !== $this->request_id ) {
			/* translators: 1: message, 2: request id. */
			$msg = sprintf( __( '%1$s (request %2$s)', 'phoneixguard' ), $msg, $this->request_id );
		}
		return $msg;
	}
}
