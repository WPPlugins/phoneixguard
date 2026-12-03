<?php
/**
 * Scheduled performance self-test (ADR-0041): a few times a day, request the site's
 * own home page with profiling switched on for that one request, and send SiteWatcher
 * what each plugin, the theme and must-use plugins cost it.
 *
 * Real visitors are never profiled: the profiler only runs on a request carrying a
 * one-time token that expires within two minutes.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Performance;

use PhoneixRise\PhoneixGuard\API\Endpoints;
use PhoneixRise\PhoneixGuard\API\Schema;
use PhoneixRise\PhoneixGuard\Connector\Connection;
use PhoneixRise\PhoneixGuard\Connector\Dispatcher;
use PhoneixRise\PhoneixGuard\Core\Lock;
use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Support\Logger;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the self-test and delivers the report.
 */
final class SelfTest {

	const STATE_OPTION  = 'phoneixguard_perf_state';
	const TOKEN_TTL     = 120;
	const TIMEOUT       = 30;
	const RESULT_WAIT   = 5;
	const LAST_OPTION   = 'phoneixguard_perf_last';
	const MAX_REDIRECTS = 2;
	// When a component stands out (same thresholds as the web panel).
	const SLOW_MS    = 200;
	const SLOW_SHARE = 0.25;
	const HTTP_MS    = 300;
	const QUERIES    = 50;
	const QUERY_MS   = 100;
	const ASSET_KB   = 300;

	/**
	 * Whether the site owner allows the self-test.
	 */
	public static function enabled(): bool {
		return (bool) Options::setting( 'performance_selftest' );
	}

	/**
	 * Last run, for the settings screen: time, outcome code.
	 *
	 * @return array{at:int,outcome:string}
	 */
	public static function state(): array {
		$s = get_option( self::STATE_OPTION, array() );
		return array(
			'at'      => is_array( $s ) && isset( $s['at'] ) ? (int) $s['at'] : 0,
			'outcome' => is_array( $s ) && isset( $s['outcome'] ) ? (string) $s['outcome'] : '',
		);
	}

	/**
	 * Run one self-test and send the report. Returns the outcome code.
	 */
	public static function run(): string {
		if ( ! self::enabled() || ! Connection::is_connected() ) {
			return 'disabled';
		}
		if ( ! Lock::acquire( 'performance', 300 ) ) {
			return 'busy';
		}
		try {
			$outcome = self::measure_and_send();
		} catch ( \Throwable $e ) {
			Logger::error( 'performance_selftest_failed', 'Performance self-test failed: ' . get_class( $e ) );
			$outcome = 'error';
		} finally {
			delete_option( Profiler::TOKEN_OPTION );
			delete_option( Profiler::RESULT_OPTION );
			Lock::release( 'performance' );
		}
		update_option(
			self::STATE_OPTION,
			array(
				'at'      => time(),
				'outcome' => $outcome,
			),
			false
		);
		return $outcome;
	}

	/**
	 * The measurement itself.
	 */
	private static function measure_and_send(): string {
		EarlyLoader::install(); // Load times need it; everything else works without.
		$token = Util::uuid4() . bin2hex( random_bytes( 16 ) );
		update_option(
			Profiler::TOKEN_OPTION,
			array(
				'hash'    => hash( 'sha256', $token ),
				'expires' => time() + self::TOKEN_TTL,
			),
			false
		);
		// Measure the page visitors get: when the home page redirects within the site
		// (a theme's "?v=…" redirect, a language or trailing-slash redirect), follow it
		// with the one-time code and measure the page it lands on.
		$target = home_url( '/' );
		$status = 0;
		$result = null;
		$hops   = 0;
		do {
			delete_option( Profiler::RESULT_OPTION );
			$response = self::request( $target, $token );
			if ( is_wp_error( $response ) ) {
				return 'loopback_failed';
			}
			$status   = (int) wp_remote_retrieve_response_code( $response );
			$result   = self::wait_for_result();
			$location = (string) wp_remote_retrieve_header( $response, 'location' );
			$next     = $status >= 300 && $status < 400 ? self::same_site( $location, $target ) : '';
			$target   = $next;
		} while ( '' !== $next && ++$hops <= self::MAX_REDIRECTS );
		if ( null === $result ) {
			// The page came from a cache, or the server stopped PHP early.
			return $status >= 300 && $status < 400 ? 'redirected' : 'not_measured';
		}
		$event_id = Util::uuid4();
		$payload  = Schema::performance( $event_id, max( 100, min( 599, $status ) ), $result );
		update_option( self::LAST_OPTION, $payload, false ); // For the plugin's own screen.
		$sent = Dispatcher::deliver( Endpoints::PERFORMANCE, $payload, $event_id, 'performance' );
		return $sent->is_success() ? 'sent' : 'send_failed';
	}

	/**
	 * One profiled request.
	 *
	 * @param string $url   Page URL.
	 * @param string $token One-time code.
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function request( string $url, string $token ) {
		return wp_remote_get(
			add_query_arg(
				array(
					Profiler::QUERY_ARG => $token,
					'nocache'           => (string) wp_rand(), // Past page caches keyed on the URL.
				),
				$url
			),
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- core filter, as WordPress's own loopback checks use it.
				'headers'     => array(
					'Cache-Control' => 'no-cache',
					'Pragma'        => 'no-cache',
				),
				'cookies'     => array(),
			)
		);
	}

	/**
	 * A redirect target on the same site (same host), without our own query arguments,
	 * or '' if it leaves the site.
	 *
	 * @param string $location Location header.
	 * @param string $from     URL that redirected.
	 */
	public static function same_site( string $location, string $from ): string {
		if ( '' === $location ) {
			return '';
		}
		if ( 0 === strpos( $location, '/' ) && 0 !== strpos( $location, '//' ) ) {
			$scheme   = (string) wp_parse_url( $from, PHP_URL_SCHEME );
			$host     = (string) wp_parse_url( $from, PHP_URL_HOST );
			$port     = wp_parse_url( $from, PHP_URL_PORT );
			$location = $scheme . '://' . $host . ( $port ? ':' . $port : '' ) . $location;
		}
		$to_host   = strtolower( (string) wp_parse_url( $location, PHP_URL_HOST ) );
		$from_host = strtolower( (string) wp_parse_url( $from, PHP_URL_HOST ) );
		if ( '' === $to_host || $to_host !== $from_host ) {
			return '';
		}
		return remove_query_arg( array( Profiler::QUERY_ARG, 'nocache' ), $location );
	}

	/**
	 * The latest report, with each component's impact and the reasons it stands out
	 * (the same thresholds as SiteWatcher's web panel).
	 *
	 * @return array<string,mixed>|null
	 */
	public static function latest(): ?array {
		$p = get_option( self::LAST_OPTION, null );
		if ( ! is_array( $p ) || empty( $p['totals'] ) ) {
			return null;
		}
		$server     = (float) ( $p['totals']['server_ms'] ?? 0 );
		$components = array();
		foreach ( isset( $p['components'] ) && is_array( $p['components'] ) ? $p['components'] : array() as $c ) {
			$impact  = round( (float) ( $c['load_ms'] ?? 0 ) + (float) ( $c['hook_ms'] ?? 0 ), 1 );
			$share   = $server > 0 ? $impact / $server : 0.0;
			$flags   = array();
			$http_ms = (float) ( $c['http_ms'] ?? 0 );
			$queries = (int) ( $c['queries'] ?? 0 );
			$q_ms    = isset( $c['query_ms'] ) ? (float) $c['query_ms'] : null;
			$kb      = isset( $c['asset_kb'] ) ? (int) $c['asset_kb'] : 0;
			if ( $impact >= self::SLOW_MS || ( $share >= self::SLOW_SHARE && $impact >= 50 ) ) {
				/* translators: 1: milliseconds, 2: percent of the page. */
				$flags[] = sprintf( __( 'Adds %1$d ms of server time (%2$d%% of the page)', 'phoneixguard' ), (int) round( $impact ), (int) round( $share * 100 ) );
			}
			if ( $http_ms >= self::HTTP_MS ) {
				/* translators: 1: milliseconds, 2: number of calls. */
				$flags[] = sprintf( __( 'Waits %1$d ms on %2$d call(s) to other servers while the page is built', 'phoneixguard' ), (int) round( $http_ms ), (int) ( $c['http_calls'] ?? 0 ) );
			}
			if ( $queries >= self::QUERIES || ( null !== $q_ms && $q_ms >= self::QUERY_MS ) ) {
				/* translators: %d: number of queries. */
				$flags[] = sprintf( __( 'Runs %d database queries', 'phoneixguard' ), $queries );
			}
			if ( $kb >= self::ASSET_KB ) {
				/* translators: %d: kilobytes. */
				$flags[] = sprintf( __( 'Adds %d KB of scripts and styles', 'phoneixguard' ), $kb );
			}
			$components[] = array_merge(
				$c,
				array(
					'impact_ms' => $impact,
					'share'     => $share,
					'flags'     => $flags,
				)
			);
		}
		usort(
			$components,
			static function ( $a, $b ) {
				return $b['impact_ms'] <=> $a['impact_ms'];
			}
		);
		return array(
			'occurred_at' => isset( $p['occurred_at'] ) ? (string) $p['occurred_at'] : '',
			'status_code' => (int) ( $p['status_code'] ?? 0 ),
			'totals'      => $p['totals'],
			'coverage'    => isset( $p['coverage'] ) && is_array( $p['coverage'] ) ? $p['coverage'] : array(),
			'components'  => $components,
		);
	}

	/**
	 * The profiled request stores its result at shutdown, which can finish just after
	 * the response is sent.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function wait_for_result(): ?array {
		global $wpdb;
		$deadline = microtime( true ) + self::RESULT_WAIT;
		do {
			// Read the table directly: another request writes the row, and this request's
			// option caches (including WordPress's "deleted option" memory) are stale.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- fresh read of a row written by another request.
			$raw    = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", Profiler::RESULT_OPTION ) );
			$result = null === $raw ? null : maybe_unserialize( $raw );
			if ( is_array( $result ) && isset( $result['totals'], $result['components'] ) ) {
				return $result;
			}
			usleep( 250000 );
		} while ( microtime( true ) < $deadline );
		return null;
	}

	/**
	 * Turned off, deactivated or uninstalled: remove everything the self-test added.
	 */
	public static function cleanup(): void {
		EarlyLoader::remove();
		delete_option( Profiler::TOKEN_OPTION );
		delete_option( Profiler::RESULT_OPTION );
		delete_option( self::STATE_OPTION );
		delete_option( self::LAST_OPTION );
	}
}
