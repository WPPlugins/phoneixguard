<?php
/**
 * Sanitised diagnostic report (download or user-initiated send).
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Monitoring;

use PhoneixRise\PhoneixGuard\API\Endpoints;
use PhoneixRise\PhoneixGuard\API\Response;
use PhoneixRise\PhoneixGuard\API\Schema;
use PhoneixRise\PhoneixGuard\Authentication\CredentialStore;
use PhoneixRise\PhoneixGuard\Connector\Connection;
use PhoneixRise\PhoneixGuard\Connector\Dispatcher;
use PhoneixRise\PhoneixGuard\Core\Compatibility;
use PhoneixRise\PhoneixGuard\Core\Environment;
use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Integrity\Scanner;
use PhoneixRise\PhoneixGuard\Scheduler\Backoff;
use PhoneixRise\PhoneixGuard\Scheduler\Scheduler;
use PhoneixRise\PhoneixGuard\Storage\Queue;
use PhoneixRise\PhoneixGuard\Support\Logger;
use PhoneixRise\PhoneixGuard\Support\Redactor;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Contains no secrets, signatures, challenges, user data, file contents or site content.
 */
final class Diagnostics {

	/**
	 * Build the report.
	 *
	 * @return array<string,mixed>
	 */
	public static function report(): array {
		global $wp_version;
		$conn = Connection::get();
		$int  = Scanner::progress();
		$runs = array();
		foreach ( Scheduler::next_runs() as $hook => $time ) {
			$runs[ $hook ] = $time ? Util::iso( $time ) : null;
		}
		$checks = array();
		foreach ( Compatibility::checks() as $c ) {
			$checks[ $c['id'] ] = array(
				'ok'    => $c['ok'],
				'value' => $c['value'],
			);
		}
		$report = array(
			'schema_version' => '1',
			'generated_at'   => Util::iso(),
			'connector'      => array(
				'version'     => PHONEIXGUARD_VERSION,
				'environment' => Environment::name(),
				'api_host'    => Environment::api_host(),
			),
			'platform'       => array(
				'wordpress_version' => (string) $wp_version,
				'php_version'       => PHP_VERSION,
				'multisite'         => is_multisite(),
				'wp_cron_disabled'  => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				'memory_limit'      => (string) ini_get( 'memory_limit' ),
				'max_execution'     => (int) ini_get( 'max_execution_time' ),
			),
			'connection'     => array(
				'status'             => $conn['status'],
				'connector_ref'      => Redactor::mask_id( (string) $conn['connector_id'] ),
				'site_ref'           => Redactor::mask_id( (string) $conn['site_id'] ),
				'credential'         => CredentialStore::status(),
				'heartbeat_interval' => (int) $conn['heartbeat_interval'],
				'clock_offset'       => (int) $conn['clock_offset'],
				'connected_at'       => $conn['connected_at'] ? Util::iso( (int) $conn['connected_at'] ) : null,
				'last_success'       => $conn['last_success'] ? Util::iso( (int) $conn['last_success'] ) : null,
				'last_heartbeat'     => $conn['last_heartbeat'] ? Util::iso( (int) $conn['last_heartbeat'] ) : null,
				'last_inventory'     => $conn['last_inventory'] ? Util::iso( (int) $conn['last_inventory'] ) : null,
				'last_posture'       => $conn['last_posture'] ? Util::iso( (int) $conn['last_posture'] ) : null,
				'last_integrity'     => $conn['last_integrity'] ? Util::iso( (int) $conn['last_integrity'] ) : null,
				'last_error'         => $conn['last_error'],
			),
			'queue'          => array(
				'pending'      => Queue::count(),
				'bytes'        => Queue::bytes(),
				'by_type'      => Queue::counts_by_type(),
				'dropped'      => Options::stat( 'dropped_items' ),
				'expired'      => Options::stat( 'expired_items' ),
				'rejected'     => Options::stat( 'rejected_items' ),
				'deduplicated' => Options::stat( 'deduplicated_items' ),
				'backoff'      => Backoff::state(),
			),
			'settings'       => array_intersect_key( Options::settings(), array_flip( array( 'collect_inventory', 'collect_posture', 'collect_events', 'integrity_enabled', 'integrity_schedule', 'integrity_uploads_exec', 'integrity_max_file_kb' ) ) ),
			'integrity'      => array(
				'status'          => $int['status'],
				'phase'           => $int['phase'],
				'counts'          => $int['counts'],
				'scans_completed' => $int['scans_completed'],
				'exclusions'      => count( (array) Options::setting( 'integrity_exclusions' ) ),
			),
			'schedules'      => $runs,
			'compatibility'  => $checks,
			'recent_log'     => Logger::recent( 30 ),
		);
		return Redactor::redact( $report );
	}

	/**
	 * JSON for download.
	 */
	public static function json(): string {
		return (string) wp_json_encode( self::report(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * User-initiated send to SiteWatcher support.
	 */
	public static function send(): Response {
		if ( ! Connection::is_paired() ) {
			return Response::local_error( 'not_connected', __( 'Connect to SiteWatcher first.', 'phoneixguard' ) );
		}
		$id = Util::uuid4();
		return Dispatcher::deliver( Endpoints::DIAGNOSTICS, Schema::diagnostics( $id, self::counters(), self::error_codes() ), $id, 'other' );
	}

	/**
	 * Redacted numeric counters for the cloud diagnostics route (no paths, URLs,
	 * hosts or messages: the server accepts counters and codes only).
	 *
	 * @return array<string,int>
	 */
	public static function counters(): array {
		$conn    = Connection::get();
		$backoff = Backoff::state();
		$int     = Scanner::progress();
		$runs    = Scheduler::next_runs();
		return array(
			'queue_pending'           => Queue::count(),
			'queue_bytes'             => Queue::bytes(),
			'dropped_items'           => Options::stat( 'dropped_items' ),
			'expired_items'           => Options::stat( 'expired_items' ),
			'rejected_items'          => Options::stat( 'rejected_items' ),
			'deduplicated_items'      => Options::stat( 'deduplicated_items' ),
			'backoff_failures'        => (int) $backoff['failures'],
			'auth_failures'           => (int) $conn['auth_failures'],
			'clock_offset_abs'        => abs( (int) $conn['clock_offset'] ),
			'seconds_since_success'   => $conn['last_success'] ? max( 0, time() - (int) $conn['last_success'] ) : 0,
			'wp_cron_disabled'        => ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ? 1 : 0,
			'heartbeat_scheduled'     => $runs[ Scheduler::HOOK_HEARTBEAT ] ? 1 : 0,
			'integrity_enabled'       => Options::setting( 'integrity_enabled' ) ? 1 : 0,
			'integrity_scans'         => (int) $int['scans_completed'],
			'integrity_files_seen'    => (int) $int['counts']['files_seen'],
			'integrity_files_skipped' => (int) $int['counts']['skipped'],
			'memory_limit_mb'         => (int) ( wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) / 1048576 ),
			'max_execution_time'      => (int) ini_get( 'max_execution_time' ),
		);
	}

	/**
	 * Recent error codes from the local log.
	 *
	 * @return string[]
	 */
	public static function error_codes(): array {
		$codes = array();
		foreach ( Logger::recent_errors( 50 ) as $entry ) {
			$codes[] = (string) $entry['code'];
			if ( isset( $entry['context']['code'] ) && is_string( $entry['context']['code'] ) ) {
				$codes[] = $entry['context']['code'];
			}
		}
		return $codes;
	}
}
