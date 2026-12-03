<?php
/**
 * Per-user flash notices across the POST/redirect/GET cycle.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Stored in a short-lived per-user transient (never in the URL, so messages
 * cannot be injected via query strings).
 */
final class Notices {

	/**
	 * Store a notice.
	 *
	 * @param string $type    success|error|warning|info.
	 * @param string $message Plain text message.
	 */
	public static function push( string $type, string $message ): void {
		$type = in_array( $type, array( 'success', 'error', 'warning', 'info' ), true ) ? $type : 'info';
		set_transient(
			self::key(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			120
		);
	}

	/**
	 * Read and clear.
	 *
	 * @return array{type:string,message:string}|null
	 */
	public static function pop(): ?array {
		$value = get_transient( self::key() );
		if ( ! is_array( $value ) || ! isset( $value['type'], $value['message'] ) ) {
			return null;
		}
		delete_transient( self::key() );
		return $value;
	}

	/**
	 * Transient key.
	 */
	private static function key(): string {
		return 'phoneixguard_notice_' . get_current_user_id();
	}
}
