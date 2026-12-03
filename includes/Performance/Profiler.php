<?php
/**
 * Per-plugin cost of one page view, measured only on SiteWatcher's own self-test
 * request (ADR-0041).
 *
 * Self-contained: the must-use loader includes this file before regular plugins load,
 * when the plugin's autoloader isn't available yet. On any request without a valid
 * one-time self-test token it returns immediately and changes nothing.
 *
 * What it measures, per plugin / theme / must-use plugin:
 * - load: time and memory to include its main file (WordPress's plugin_loaded action);
 * - hooks: exclusive time spent in its hook callbacks (nested callbacks of other
 *   components are subtracted), and how many times they ran;
 * - queries: database queries it caused, with their time when query logging is on;
 * - external calls: outgoing HTTP requests and how long the page waited for them;
 * - assets: scripts and styles it added to the page, and their size on disk;
 * - cron: scheduled events whose callbacks belong to it.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Performance;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/TimedCallback.php';

/**
 * Collects the measurements; the result is stored for the self-test runner.
 */
final class Profiler {

	const QUERY_ARG      = 'phoneixguard_perf';
	const TOKEN_OPTION   = 'phoneixguard_perf_token';
	const RESULT_OPTION  = 'phoneixguard_perf_result';
	const MAX_COMPONENTS = 1000;
	const LOADER_SLUG    = '000-sitewatcher-profiler';

	/**
	 * Whether this request is being profiled.
	 *
	 * @var bool
	 */
	private static $active = false;

	/**
	 * 'mu' when started by the must-use loader (load times are measured).
	 *
	 * @var string
	 */
	private static $started_by = '';

	/**
	 * Start of the current timed phase.
	 *
	 * @var float
	 */
	private static $last_mark = 0.0;

	/**
	 * Memory at the start of the current timed phase.
	 *
	 * @var int
	 */
	private static $last_memory = 0;

	/**
	 * Per-component counters, keyed "kind:slug".
	 *
	 * @var array<string,array<string,float|int|string|null>>
	 */
	private static $components = array();

	/**
	 * Running hook callbacks: [owner key, start, time spent in nested callbacks].
	 *
	 * @var array<int,array{0:string,1:float,2:float}>
	 */
	private static $stack = array();

	/**
	 * Outgoing requests in flight: [owner key, start].
	 *
	 * @var array<int,array{0:string,1:float}>
	 */
	private static $http = array();

	/**
	 * Owner cache by file path.
	 *
	 * @var array<string,string>
	 */
	private static $file_owner = array();

	/**
	 * Whether query durations are logged (SAVEQUERIES).
	 *
	 * @var bool
	 */
	private static $query_timing = false;

	/**
	 * Queries counted through the query filter (fallback without timing).
	 *
	 * @var int
	 */
	private static $queries_seen = 0;

	/**
	 * This plugin's own directory, excluded from backtrace attribution.
	 *
	 * @var string
	 */
	private static $own_dir = '';

	/**
	 * Start profiling if this request carries the valid one-time token.
	 *
	 * @param string $by 'mu' (must-use loader, before plugins) or 'plugin'.
	 */
	public static function maybe_start( string $by ): void {
		if ( self::$active || ! self::authorised() ) {
			return;
		}
		self::$active      = true;
		self::$started_by  = $by;
		self::$own_dir     = self::norm( dirname( __DIR__, 2 ) ) . '/';
		self::$last_mark   = microtime( true );
		self::$last_memory = memory_get_usage();

		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own switch, this request only.
		}
		self::$query_timing = defined( 'SAVEQUERIES' ) && SAVEQUERIES;

		// Never serve or store this view from a page cache.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- cache plugins' shared switch.
		}

		add_action( 'plugin_loaded', array( __CLASS__, 'plugin_loaded' ), PHP_INT_MIN );
		add_action( 'mu_plugin_loaded', array( __CLASS__, 'mu_plugin_loaded' ), PHP_INT_MIN );
		add_action( 'setup_theme', array( __CLASS__, 'mark' ), PHP_INT_MIN );
		add_action( 'after_setup_theme', array( __CLASS__, 'theme_loaded' ), PHP_INT_MIN );
		foreach ( array( 'plugins_loaded', 'after_setup_theme', 'init', 'wp_loaded', 'template_redirect', 'wp_head' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'wrap_hooks' ), PHP_INT_MIN );
		}
		if ( self::$query_timing ) {
			add_filter( 'log_query_custom_data', array( __CLASS__, 'query_logged' ), PHP_INT_MAX, 5 );
		} else {
			add_filter( 'query', array( __CLASS__, 'query_seen' ), PHP_INT_MAX );
		}
		add_filter( 'pre_http_request', array( __CLASS__, 'http_start' ), PHP_INT_MAX, 3 );
		add_action( 'http_api_debug', array( __CLASS__, 'http_end' ), PHP_INT_MIN, 5 );
		add_action( 'shutdown', array( __CLASS__, 'finish' ), PHP_INT_MAX );
	}

	/**
	 * Whether profiling is on for this request.
	 */
	public static function active(): bool {
		return self::$active;
	}

	/**
	 * The query argument carries a one-time token whose hash and expiry the self-test
	 * runner stored a moment ago.
	 */
	private static function authorised(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- one-time token, verified below.
		$given = isset( $_GET[ self::QUERY_ARG ] ) ? (string) wp_unslash( $_GET[ self::QUERY_ARG ] ) : '';
		if ( '' === $given || strlen( $given ) > 128 || ! function_exists( 'get_option' ) ) {
			return false;
		}
		$stored = get_option( self::TOKEN_OPTION, array() );
		if ( ! is_array( $stored ) || empty( $stored['hash'] ) || empty( $stored['expires'] ) || (int) $stored['expires'] < time() ) {
			return false;
		}
		return hash_equals( (string) $stored['hash'], hash( 'sha256', $given ) );
	}

	// --- load timing ------------------------------------------------------------------

	/**
	 * Reset the mark (start of a timed phase).
	 */
	public static function mark(): void {
		self::$last_mark   = microtime( true );
		self::$last_memory = memory_get_usage();
	}

	/**
	 * A regular plugin's main file was just included.
	 *
	 * @param string $file Absolute path of the plugin's main file.
	 */
	public static function plugin_loaded( $file ): void {
		self::record_load( self::owner_of_file( (string) $file ) );
	}

	/**
	 * A must-use plugin was just included.
	 *
	 * @param string $file Absolute path.
	 */
	public static function mu_plugin_loaded( $file ): void {
		self::record_load( self::owner_of_file( (string) $file ) );
	}

	/**
	 * The theme's functions.php files were included (between setup_theme and
	 * after_setup_theme).
	 */
	public static function theme_loaded(): void {
		if ( function_exists( 'get_stylesheet' ) ) {
			self::record_load( 'theme:' . get_stylesheet() );
		}
	}

	/**
	 * Attribute the time since the last mark to a component's loading.
	 *
	 * @param string $owner Owner key.
	 */
	private static function record_load( string $owner ): void {
		$now    = microtime( true );
		$memory = memory_get_usage();
		if ( '' !== $owner && 'mu' === self::$started_by ) {
			$c                   = &self::component( $owner );
			$c['load_ms']        = (float) $c['load_ms'] + ( $now - self::$last_mark ) * 1000;
			$c['load_memory_kb'] = (int) $c['load_memory_kb'] + (int) max( 0, ( $memory - self::$last_memory ) / 1024 );
		}
		self::$last_mark   = $now;
		self::$last_memory = $memory;
	}

	// --- hook timing --------------------------------------------------------------------

	/**
	 * Wrap every callback that belongs to a plugin, theme or must-use plugin in a timer.
	 * Runs at a few points of the request so callbacks added later are covered too. The
	 * callback's array key is kept, so remove_action()/remove_filter() still work.
	 */
	public static function wrap_hooks(): void {
		global $wp_filter;
		if ( ! is_array( $wp_filter ) ) {
			return;
		}
		$running = function_exists( 'current_filter' ) ? current_filter() : '';
		foreach ( $wp_filter as $hook_name => $hook ) {
			if ( $hook_name === $running || ! is_object( $hook ) || ! isset( $hook->callbacks ) || ! is_array( $hook->callbacks ) ) {
				continue;
			}
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $idx => $cb ) {
					if ( ! isset( $cb['function'] ) || $cb['function'] instanceof TimedCallback ) {
						continue;
					}
					$owner = self::owner_of_callable( $cb['function'] );
					if ( '' === $owner || 0 === strpos( $owner, 'core:' ) ) {
						continue; // WordPress itself: not a component's cost.
					}
					$hook->callbacks[ $priority ][ $idx ]['function'] = new TimedCallback( $cb['function'], $owner );
				}
			}
		}
	}

	/**
	 * A wrapped callback starts.
	 *
	 * @param string $owner Owner key.
	 */
	public static function enter( string $owner ): void {
		self::$stack[] = array( $owner, microtime( true ), 0.0 );
	}

	/**
	 * A wrapped callback ended: its exclusive time goes to its owner; its whole time is
	 * subtracted from the callback that called it.
	 */
	public static function leave(): void {
		$frame = array_pop( self::$stack );
		if ( null === $frame ) {
			return;
		}
		$elapsed         = microtime( true ) - $frame[1];
		$c               = &self::component( $frame[0] );
		$c['hook_ms']    = (float) $c['hook_ms'] + max( 0.0, $elapsed - $frame[2] ) * 1000;
		$c['hook_calls'] = (int) $c['hook_calls'] + 1;
		$depth           = count( self::$stack );
		if ( $depth > 0 ) {
			self::$stack[ $depth - 1 ][2] += $elapsed;
		}
	}

	// --- queries --------------------------------------------------------------------------

	/**
	 * Called by wpdb as each query is logged (SAVEQUERIES), with its duration.
	 *
	 * @param array<mixed> $data       Custom data (returned unchanged).
	 * @param string       $query      SQL (never stored).
	 * @param float        $query_time Seconds.
	 * @param string       $callstack  Unused.
	 * @param float        $start      Unused.
	 * @return array<mixed>
	 */
	public static function query_logged( $data, $query, $query_time, $callstack, $start ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- filter signature.
		$owner = self::owner_of_backtrace();
		if ( '' !== $owner ) {
			$c             = &self::component( $owner );
			$c['queries']  = (int) $c['queries'] + 1;
			$c['query_ms'] = (float) $c['query_ms'] + (float) $query_time * 1000;
		}
		return $data;
	}

	/**
	 * Fallback without query logging: count queries per component, no timing.
	 *
	 * @param string $query SQL (returned unchanged, never stored).
	 * @return string
	 */
	public static function query_seen( $query ) {
		++self::$queries_seen;
		$owner = self::owner_of_backtrace();
		if ( '' !== $owner ) {
			$c            = &self::component( $owner );
			$c['queries'] = (int) $c['queries'] + 1;
		}
		return $query;
	}

	// --- outgoing HTTP ------------------------------------------------------------------

	/**
	 * An outgoing request is about to be made.
	 *
	 * @param mixed  $pre  Short-circuit value (returned unchanged).
	 * @param mixed  $args Request arguments.
	 * @param string $url  URL (never stored).
	 * @return mixed
	 */
	public static function http_start( $pre, $args, $url ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- filter signature.
		if ( false === $pre ) {
			self::$http[] = array( self::owner_of_backtrace(), microtime( true ) );
		}
		return $pre;
	}

	/**
	 * The outgoing request finished.
	 *
	 * @param mixed $response Response.
	 * @param mixed $context  'response'.
	 * @param mixed $transport Transport class.
	 * @param mixed $args     Arguments.
	 * @param mixed $url      URL.
	 */
	public static function http_end( $response, $context = '', $transport = '', $args = array(), $url = '' ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- action signature.
		$call = array_pop( self::$http );
		if ( null === $call || '' === $call[0] ) {
			return;
		}
		$c               = &self::component( $call[0] );
		$c['http_calls'] = (int) $c['http_calls'] + 1;
		$c['http_ms']    = (float) $c['http_ms'] + ( microtime( true ) - $call[1] ) * 1000;
	}

	// --- result ---------------------------------------------------------------------------

	/**
	 * End of the request: collect assets and cron events, store the result.
	 */
	public static function finish(): void {
		if ( ! self::$active ) {
			return;
		}
		$server_ms = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? ( microtime( true ) - (float) $_SERVER['REQUEST_TIME_FLOAT'] ) * 1000 : 0.0;
		self::collect_assets();
		self::collect_cron();
		global $wpdb;
		$total_queries = isset( $wpdb->num_queries ) ? (int) $wpdb->num_queries : self::$queries_seen;
		$query_ms      = null;
		if ( self::$query_timing && isset( $wpdb->queries ) && is_array( $wpdb->queries ) ) {
			$query_ms = 0.0;
			foreach ( $wpdb->queries as $q ) {
				$query_ms += isset( $q[1] ) ? (float) $q[1] * 1000 : 0.0;
			}
		}
		$totals     = array(
			'server_ms'      => round( min( 600000.0, $server_ms ), 1 ),
			'hook_ms'        => 0.0,
			'queries'        => $total_queries,
			'query_ms'       => null === $query_ms ? null : round( $query_ms, 1 ),
			'http_calls'     => 0,
			'http_ms'        => 0.0,
			'peak_memory_kb' => (int) ( memory_get_peak_usage() / 1024 ),
			'scripts'        => 0,
			'styles'         => 0,
			'asset_kb'       => 0,
		);
		$components = array();
		foreach ( self::$components as $key => $c ) {
			if ( 'mu_plugin:' . self::LOADER_SLUG === $key ) {
				continue; // The profiler's own loader isn't part of the site.
			}
			$totals['hook_ms']    += (float) $c['hook_ms'];
			$totals['http_calls'] += (int) $c['http_calls'];
			$totals['http_ms']    += (float) $c['http_ms'];
			$totals['scripts']    += (int) $c['scripts'];
			$totals['styles']     += (int) $c['styles'];
			$totals['asset_kb']   += (int) $c['asset_kb'];
			$components[]          = self::export( $c );
			if ( count( $components ) >= self::MAX_COMPONENTS ) {
				break;
			}
		}
		$totals['hook_ms'] = round( (float) $totals['hook_ms'], 1 );
		$totals['http_ms'] = round( (float) $totals['http_ms'], 1 );
		update_option(
			self::RESULT_OPTION,
			array(
				'finished'   => time(),
				'totals'     => $totals,
				'coverage'   => array(
					'load_timing'  => 'mu' === self::$started_by,
					'query_timing' => self::$query_timing,
					'hook_timing'  => true,
				),
				'components' => $components,
			),
			false
		);
	}

	/**
	 * Wire format of one component (server PerfComponent).
	 *
	 * @param array<string,float|int|string|null> $c Counters.
	 * @return array<string,mixed>
	 */
	private static function export( array $c ): array {
		return array(
			'kind'           => (string) $c['kind'],
			'slug'           => (string) $c['slug'],
			'load_ms'        => 'mu' === self::$started_by && null !== $c['load_ms'] ? round( (float) $c['load_ms'], 1 ) : null,
			'load_memory_kb' => 'mu' === self::$started_by && null !== $c['load_ms'] ? (int) $c['load_memory_kb'] : null,
			'hook_ms'        => round( (float) $c['hook_ms'], 1 ),
			'hook_calls'     => (int) $c['hook_calls'],
			'queries'        => (int) $c['queries'],
			'query_ms'       => self::$query_timing ? round( (float) $c['query_ms'], 1 ) : null,
			'http_calls'     => (int) $c['http_calls'],
			'http_ms'        => round( (float) $c['http_ms'], 1 ),
			'scripts'        => (int) $c['scripts'],
			'styles'         => (int) $c['styles'],
			'asset_kb'       => (int) $c['asset_kb'],
			'cron_events'    => (int) $c['cron_events'],
		);
	}

	/**
	 * Scripts and styles printed on the page, by the component whose folder serves them.
	 */
	private static function collect_assets(): void {
		$sets = array();
		if ( function_exists( 'wp_scripts' ) ) {
			$sets['scripts'] = wp_scripts();
		}
		if ( function_exists( 'wp_styles' ) ) {
			$sets['styles'] = wp_styles();
		}
		$content_url = function_exists( 'content_url' ) ? untrailingslashit( content_url() ) : '';
		foreach ( $sets as $field => $deps ) {
			foreach ( (array) $deps->done as $handle ) {
				if ( ! isset( $deps->registered[ $handle ] ) || empty( $deps->registered[ $handle ]->src ) ) {
					continue;
				}
				$src  = (string) $deps->registered[ $handle ]->src;
				$path = self::local_path( $src, $content_url );
				if ( '' === $path ) {
					continue;
				}
				$owner = self::owner_of_file( $path );
				if ( '' === $owner || 0 === strpos( $owner, 'core:' ) ) {
					continue;
				}
				$c           = &self::component( $owner );
				$c[ $field ] = (int) $c[ $field ] + 1;
				if ( is_readable( $path ) ) {
					$c['asset_kb'] = (int) $c['asset_kb'] + (int) ceil( (int) filesize( $path ) / 1024 );
				}
			}
		}
	}

	/**
	 * Map an asset URL to its file under wp-content, or '' if it isn't local.
	 *
	 * @param string $src         Asset URL (absolute, protocol-relative or root-relative).
	 * @param string $content_url Site's wp-content URL.
	 */
	public static function local_path( string $src, string $content_url ): string {
		$src          = (string) preg_replace( '/[?#].*$/', '', $src );
		$rel          = '';
		$content_path = (string) wp_parse_url( $content_url, PHP_URL_PATH );
		$src_path     = (string) wp_parse_url( $src, PHP_URL_PATH );
		if ( '' !== $content_path && 0 === strpos( $src_path, $content_path . '/' ) ) {
			$rel = substr( $src_path, strlen( $content_path ) );
		}
		if ( '' === $rel || false !== strpos( $rel, '..' ) ) {
			return '';
		}
		return self::norm( WP_CONTENT_DIR ) . $rel;
	}

	/**
	 * Scheduled events whose callbacks belong to a component.
	 */
	private static function collect_cron(): void {
		if ( ! function_exists( '_get_cron_array' ) ) {
			return;
		}
		global $wp_filter;
		// Casts: another plugin can leave the stored cron array malformed.
		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( (array) $events as $hook => $instances ) {
				if ( ! isset( $wp_filter[ $hook ] ) || ! is_object( $wp_filter[ $hook ] ) ) {
					continue;
				}
				$owner = '';
				foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
					foreach ( $callbacks as $cb ) {
						$fn    = $cb['function'] instanceof TimedCallback ? $cb['function']->owner : self::owner_of_callable( $cb['function'] );
						$owner = 0 === strpos( $fn, 'core:' ) ? '' : $fn;
						if ( '' !== $owner ) {
							break 2;
						}
					}
				}
				if ( '' !== $owner ) {
					$c                = &self::component( $owner );
					$c['cron_events'] = (int) $c['cron_events'] + count( (array) $instances );
				}
			}
		}
	}

	// --- attribution ----------------------------------------------------------------------

	/**
	 * Counters for a component, created on first use.
	 *
	 * @param string $key "kind:slug".
	 * @return array<string,float|int|string|null>
	 */
	private static function &component( string $key ): array {
		if ( ! isset( self::$components[ $key ] ) ) {
			list( $kind, $slug )      = array_pad( explode( ':', $key, 2 ), 2, '' );
			self::$components[ $key ] = array(
				'kind'           => $kind,
				'slug'           => substr( $slug, 0, 200 ),
				'load_ms'        => null,
				'load_memory_kb' => 0,
				'hook_ms'        => 0.0,
				'hook_calls'     => 0,
				'queries'        => 0,
				'query_ms'       => 0.0,
				'http_calls'     => 0,
				'http_ms'        => 0.0,
				'scripts'        => 0,
				'styles'         => 0,
				'asset_kb'       => 0,
				'cron_events'    => 0,
			);
		}
		return self::$components[ $key ];
	}

	/**
	 * Which component a file belongs to: "plugin:<folder>", "mu_plugin:<name>",
	 * "theme:<folder>", "core:wp", or '' (somewhere else).
	 *
	 * @param string $file Absolute path.
	 */
	public static function owner_of_file( string $file ): string {
		if ( '' === $file ) {
			return '';
		}
		if ( isset( self::$file_owner[ $file ] ) ) {
			return self::$file_owner[ $file ];
		}
		$path  = self::norm( $file );
		$owner = '';
		$roots = array(
			'plugin'    => defined( 'WP_PLUGIN_DIR' ) ? self::norm( WP_PLUGIN_DIR ) . '/' : '',
			'mu_plugin' => defined( 'WPMU_PLUGIN_DIR' ) ? self::norm( WPMU_PLUGIN_DIR ) . '/' : '',
			'theme'     => function_exists( 'get_theme_root' ) ? self::norm( get_theme_root() ) . '/' : ( defined( 'WP_CONTENT_DIR' ) ? self::norm( WP_CONTENT_DIR ) . '/themes/' : '' ),
		);
		foreach ( $roots as $kind => $root ) {
			if ( '/' !== $root && '' !== $root && 0 === strpos( $path, $root ) ) {
				$first = (string) strtok( substr( $path, strlen( $root ) ), '/' );
				$name  = 'mu_plugin' === $kind || ( 'plugin' === $kind && false === strpos( substr( $path, strlen( $root ) ), '/' ) )
					? (string) preg_replace( '/\.php$/i', '', $first )
					: $first;
				$owner = '' === $name ? '' : $kind . ':' . $name;
				break;
			}
		}
		if ( '' === $owner && defined( 'ABSPATH' ) && 0 === strpos( $path, self::norm( ABSPATH ) ) ) {
			$owner = 'core:wp';
		}
		self::$file_owner[ $file ] = $owner;
		return $owner;
	}

	/**
	 * Which component a callable is defined in.
	 *
	 * @param mixed $callback Callable.
	 */
	public static function owner_of_callable( $callback ): string {
		$fn = $callback;
		try {
			if ( $fn instanceof \Closure || ( is_string( $fn ) && false === strpos( $fn, '::' ) && function_exists( $fn ) ) ) {
				$ref = new \ReflectionFunction( $fn );
			} elseif ( is_string( $fn ) && false !== strpos( $fn, '::' ) ) {
				$ref = new \ReflectionMethod( $fn );
			} elseif ( is_array( $fn ) && 2 === count( $fn ) && is_string( $fn[1] ) ) {
				$class = is_object( $fn[0] ) ? get_class( $fn[0] ) : (string) $fn[0];
				$ref   = method_exists( $class, $fn[1] ) ? new \ReflectionMethod( $class, $fn[1] ) : new \ReflectionClass( $class );
			} elseif ( is_object( $fn ) && method_exists( $fn, '__invoke' ) ) {
				$ref = new \ReflectionMethod( $fn, '__invoke' );
			} else {
				return '';
			}
			$file = $ref->getFileName();
		} catch ( \ReflectionException $e ) {
			return '';
		}
		return false === $file ? '' : self::owner_of_file( $file );
	}

	/**
	 * The component closest to the top of the call stack (WordPress core and this
	 * profiler skipped).
	 */
	public static function owner_of_backtrace(): string {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- attribution on the self-test request only.
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 60 );
		// Start above the database layer: a database driver or drop-in can live in the
		// plugins folder (SQLite integration, HyperDB), but the query belongs to whoever
		// called $wpdb. A frame's 'file' is where its function was called from.
		$from = 0;
		foreach ( $frames as $i => $frame ) {
			if ( isset( $frame['class'] ) && is_a( (string) $frame['class'], 'wpdb', true ) ) {
				$from = $i;
			}
		}
		foreach ( array_slice( $frames, $from ) as $frame ) {
			if ( empty( $frame['file'] ) ) {
				continue;
			}
			$file = self::norm( (string) $frame['file'] );
			if ( '' !== self::$own_dir && 0 === strpos( $file, self::$own_dir . 'includes/Performance/' ) ) {
				continue;
			}
			$owner = self::owner_of_file( $file );
			if ( '' !== $owner && 0 !== strpos( $owner, 'core:' ) ) {
				return $owner;
			}
		}
		return '';
	}

	/**
	 * Forward slashes, no trailing slash.
	 *
	 * @param string $path Path.
	 */
	private static function norm( string $path ): string {
		return rtrim( str_replace( '\\', '/', $path ), '/' );
	}

	/**
	 * Test helper: forget everything.
	 */
	public static function reset(): void {
		self::$active       = false;
		self::$started_by   = '';
		self::$components   = array();
		self::$stack        = array();
		self::$http         = array();
		self::$file_owner   = array();
		self::$queries_seen = 0;
	}

	/**
	 * Test helper: counters collected so far, in wire format.
	 *
	 * @param string $started_by Pretend the profiler was started this way.
	 * @return array<int,array<string,mixed>>
	 */
	public static function snapshot( string $started_by = 'mu' ): array {
		self::$started_by = $started_by;
		return array_values( array_map( array( __CLASS__, 'export' ), self::$components ) );
	}
}
