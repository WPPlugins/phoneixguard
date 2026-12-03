<?php
/**
 * Small helpers: UUIDs, timestamps.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Stateless helpers.
 */
final class Util {

	/**
	 * RFC 4122 version-4 UUID from a CSPRNG.
	 */
	public static function uuid4(): string {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
	}

	/**
	 * Validate a UUID string.
	 *
	 * @param mixed $value Value.
	 */
	public static function is_uuid( $value ): bool {
		return is_string( $value ) && (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value );
	}

	/**
	 * ISO-8601 UTC timestamp, e.g. 2026-11-10T02:00:00Z.
	 *
	 * @param int|null $time Unix time.
	 */
	public static function iso( ?int $time = null ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', null === $time ? time() : $time );
	}

	/**
	 * Human-readable local date for admin screens.
	 *
	 * @param int $time Unix time (0 = never).
	 */
	public static function human_time( int $time ): string {
		if ( $time <= 0 ) {
			return __( 'Never', 'phoneixguard' );
		}
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		/* translators: 1: date, 2: relative time. */
		return sprintf( __( '%1$s (%2$s ago)', 'phoneixguard' ), wp_date( $format, $time ) . ' ' . self::tz_abbr( $time ), human_time_diff( $time, time() ) );
	}

	/**
	 * Site time zone offset from UTC, in seconds, right now.
	 */
	public static function site_tz_offset(): int {
		return (int) wp_timezone()->getOffset( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) );
	}

	/**
	 * Site zone name for the inventory payload, or null for a manual offset.
	 * Mirrors the server's ZoneName rule (ADR-0035) so a name the server would
	 * reject is sent as null instead of costing the whole snapshot.
	 */
	public static function site_tz_name(): ?string {
		$name = (string) wp_timezone_string();
		if ( strlen( $name ) > 64 || 1 !== preg_match( '#^[A-Za-z][A-Za-z0-9_+\-]*(/[A-Za-z0-9_+\-]+){0,2}$#', $name ) ) {
			return null;
		}
		return $name;
	}

	/**
	 * Current site offset in minutes, or null outside the server's -720..840 range.
	 */
	public static function site_tz_offset_minutes(): ?int {
		$minutes = intdiv( self::site_tz_offset(), 60 );
		return ( $minutes < -720 || $minutes > 840 ) ? null : $minutes;
	}

	/**
	 * Site time zone for display: the city name (Asia/Kolkata), or UTC+5:30
	 * when Settings > General uses a manual offset.
	 */
	public static function site_tz_label(): string {
		$name = (string) wp_timezone_string();
		if ( '' === $name || 1 === preg_match( '/^[+-]\d{2}:\d{2}$/', $name ) ) {
			return self::utc_offset_label( self::site_tz_offset() );
		}
		return $name;
	}

	/**
	 * Short zone name for a moment in the site time zone (IST, CET, UTC+5:30).
	 * PHP formats manual offsets as "+05:30" or, since 8.2, "GMT+0530".
	 *
	 * @param int $time Unix time.
	 */
	public static function tz_abbr( int $time ): string {
		$abbr = (string) wp_date( 'T', $time );
		if ( '' === $abbr || 1 === preg_match( '/^(GMT|UTC)?[+-]\d{2}(:?\d{2})?$/', $abbr ) ) {
			return self::utc_offset_label( (int) wp_timezone()->getOffset( new \DateTimeImmutable( '@' . $time ) ) );
		}
		return $abbr;
	}

	/**
	 * Offset in seconds as "UTC", "UTC+5:30" or "UTC-3".
	 *
	 * @param int $seconds Offset from UTC.
	 */
	public static function utc_offset_label( int $seconds ): string {
		if ( 0 === $seconds ) {
			return 'UTC';
		}
		$abs     = abs( $seconds );
		$hours   = intdiv( $abs, 3600 );
		$minutes = intdiv( $abs % 3600, 60 );
		return 'UTC' . ( $seconds < 0 ? '-' : '+' ) . $hours . ( $minutes ? ':' . str_pad( (string) $minutes, 2, '0', STR_PAD_LEFT ) : '' );
	}
}
