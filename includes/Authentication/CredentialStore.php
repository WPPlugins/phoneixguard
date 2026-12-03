<?php
/**
 * Secure storage of the per-installation connector credential.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Authentication;

use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Support\Redactor;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

/**
 * One dedicated option, autoload disabled, never exposed through REST, AJAX,
 * script localisation, HTML, logs or diagnostics (spec §5.2).
 */
final class CredentialStore {

	/** Rotation overlap for the previous credential. */
	const ROTATION_OVERLAP = 86400;

	/** Minimum decoded secret entropy: 256 bits. */
	const MIN_SECRET_BYTES = 32;

	/**
	 * Raw stored record or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function get(): ?array {
		$record = get_option( Options::CREDENTIAL, null );
		if ( ! is_array( $record ) || empty( $record['credential_id'] ) || empty( $record['secret'] ) ) {
			return null;
		}
		Redactor::register_literal( (string) $record['secret'] );
		return $record;
	}

	/**
	 * Whether a usable credential exists.
	 */
	public static function has(): bool {
		return null !== self::get();
	}

	/**
	 * Credential public identifier (sent as X-SiteWatch-Key).
	 */
	public static function key_id(): string {
		$r = self::get();
		return $r ? (string) $r['credential_id'] : '';
	}

	/**
	 * Secret for signing. Internal use only.
	 */
	public static function secret(): string {
		$r = self::get();
		return $r ? (string) $r['secret'] : '';
	}

	/**
	 * Validate secret format: base64url, >= 256 bits.
	 *
	 * @param mixed $secret Candidate secret.
	 */
	public static function is_valid_secret( $secret ): bool {
		if ( ! is_string( $secret ) || ! preg_match( '/^[A-Za-z0-9_\-]+={0,2}$/', $secret ) ) {
			return false;
		}
		return strlen( Signer::key_bytes( $secret ) ) >= self::MIN_SECRET_BYTES;
	}

	/**
	 * Persist a fresh credential from pairing.
	 *
	 * @param string $credential_id Credential id.
	 * @param string $secret        Secret.
	 */
	public static function store( string $credential_id, string $secret ): bool {
		if ( ! Util::is_uuid( $credential_id ) || ! self::is_valid_secret( $secret ) ) {
			return false;
		}
		$record = array(
			'credential_id' => $credential_id,
			'secret'        => $secret,
			'stored_at'     => time(),
			'previous'      => null,
		);
		delete_option( Options::CREDENTIAL );
		$ok = add_option( Options::CREDENTIAL, $record, '', false );
		if ( $ok ) {
			Redactor::register_literal( $secret );
		}
		return (bool) $ok;
	}

	/**
	 * Begin rotation: new credential becomes active, previous kept for overlap.
	 *
	 * @param string $credential_id New id.
	 * @param string $secret        New secret.
	 */
	public static function begin_rotation( string $credential_id, string $secret ): bool {
		$current = self::get();
		if ( ! $current || ! Util::is_uuid( $credential_id ) || ! self::is_valid_secret( $secret ) ) {
			return false;
		}
		if ( $credential_id === $current['credential_id'] ) {
			return true; // Already applied (idempotent).
		}
		$record = array(
			'credential_id'  => $credential_id,
			'secret'         => $secret,
			'stored_at'      => time(),
			'previous'       => array(
				'credential_id' => $current['credential_id'],
				'secret'        => $current['secret'],
				'expires_at'    => time() + self::ROTATION_OVERLAP,
			),
			'rotation_acked' => false,
		);
		update_option( Options::CREDENTIAL, $record, false );
		Redactor::register_literal( $secret );
		return true;
	}

	/**
	 * Rotation acknowledged by cloud: drop previous credential.
	 */
	public static function complete_rotation(): void {
		$r = self::get();
		if ( ! $r ) {
			return;
		}
		$r['previous']       = null;
		$r['rotation_acked'] = true;
		update_option( Options::CREDENTIAL, $r, false );
	}

	/**
	 * Whether a rotation acknowledgement is outstanding.
	 */
	public static function rotation_pending(): bool {
		$r = self::get();
		return $r && ! empty( $r['previous'] ) && empty( $r['rotation_acked'] );
	}

	/**
	 * Remove the local secret.
	 */
	public static function delete(): void {
		delete_option( Options::CREDENTIAL );
	}

	/**
	 * Safe status summary for UI/diagnostics. Never includes the secret.
	 *
	 * @return array<string,mixed>
	 */
	public static function status(): array {
		$r = self::get();
		if ( ! $r ) {
			return array(
				'present' => false,
			);
		}
		return array(
			'present'          => true,
			'credential_ref'   => Redactor::mask_id( (string) $r['credential_id'] ),
			'stored_at'        => (int) $r['stored_at'],
			'rotation_pending' => self::rotation_pending(),
		);
	}
}
