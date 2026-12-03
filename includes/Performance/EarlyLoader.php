<?php
/**
 * The must-use loader that starts the profiler before regular plugins load, so each
 * plugin's load time can be measured (ADR-0041).
 *
 * It is a tiny file in wp-content/mu-plugins that does nothing unless the request
 * carries the self-test query argument; the profiler then checks the one-time token.
 * If the folder isn't writable the self-test still runs, without load times.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Performance;

defined( 'ABSPATH' ) || exit;

/**
 * Installs, updates and removes the loader.
 */
final class EarlyLoader {

	const FILE    = Profiler::LOADER_SLUG . '.php';
	const VERSION = '1';

	/**
	 * Absolute path of the loader.
	 */
	public static function path(): string {
		return rtrim( str_replace( '\\', '/', WPMU_PLUGIN_DIR ), '/' ) . '/' . self::FILE;
	}

	/**
	 * The loader's source, pointing at this installation's profiler.
	 */
	public static function source(): string {
		$profiler = rtrim( str_replace( '\\', '/', PHONEIXGUARD_DIR ), '/' ) . '/includes/Performance/Profiler.php';
		return "<?php\n"
			. "/**\n"
			. " * Plugin Name: SiteWatcher performance self-test loader\n"
			. " * Description: Added by the SiteWatcher Connector. Does nothing except on SiteWatcher's own self-test requests, where it measures what each plugin costs the page. Removed when the self-test is turned off or the connector is deactivated.\n"
			. ' * Version: ' . self::VERSION . "\n"
			. " */\n\n"
			. "defined( 'ABSPATH' ) || exit;\n\n"
			. "if ( isset( \$_GET['" . Profiler::QUERY_ARG . "'] ) && is_readable( " . var_export( $profiler, true ) . " ) ) { // phpcs:ignore\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- quoting a path literal.
			. "\trequire_once " . var_export( $profiler, true ) . ";\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- quoting a path literal.
			. "\t\\PhoneixRise\\PhoneixGuard\\Performance\\Profiler::maybe_start( 'mu' );\n"
			. "}\n";
	}

	/**
	 * Whether the current loader is in place.
	 */
	public static function installed(): bool {
		$path = self::path();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		return is_readable( $path ) && (string) file_get_contents( $path ) === self::source();
	}

	/**
	 * Write (or refresh) the loader. Returns whether it is in place afterwards.
	 */
	public static function install(): bool {
		if ( self::installed() ) {
			return true;
		}
		$fs = self::filesystem();
		if ( null === $fs ) {
			return false;
		}
		$dir = dirname( self::path() );
		if ( ! $fs->is_dir( $dir ) && ! $fs->mkdir( $dir, FS_CHMOD_DIR ) ) {
			return false;
		}
		if ( ! $fs->is_writable( $dir ) ) {
			return false;
		}
		$fs->put_contents( self::path(), self::source(), FS_CHMOD_FILE );
		return self::installed();
	}

	/**
	 * Remove the loader if it is ours.
	 */
	public static function remove(): void {
		$path = self::path();
		if ( ! file_exists( $path ) ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		$body = (string) file_get_contents( $path );
		if ( false === strpos( $body, 'SiteWatcher performance self-test loader' ) ) {
			return; // Not ours: never delete someone else's file.
		}
		$fs = self::filesystem();
		if ( null !== $fs ) {
			$fs->delete( $path );
		} else {
			wp_delete_file( $path );
		}
	}

	/**
	 * Direct filesystem access only: no credentials prompt from a background task.
	 *
	 * @return \WP_Filesystem_Base|null
	 */
	private static function filesystem() {
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			$file = ABSPATH . 'wp-admin/includes/file.php';
			if ( ! is_readable( $file ) ) {
				return null;
			}
			require_once $file;
		}
		// Test the folder the loader is written to (or, before it exists, the one it is created in).
		$dir     = dirname( self::path() );
		$context = is_dir( $dir ) ? $dir : dirname( $dir );
		if ( 'direct' !== get_filesystem_method( array(), $context ) ) {
			return null;
		}
		// WP_Filesystem() sets FS_CHMOD_DIR and FS_CHMOD_FILE from the installation itself.
		global $wp_filesystem;
		if ( ! WP_Filesystem() || ! is_object( $wp_filesystem ) ) {
			return null;
		}
		return $wp_filesystem;
	}
}
