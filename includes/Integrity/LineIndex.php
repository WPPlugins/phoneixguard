<?php
/**
 * Line-fingerprint baseline for text files (ADR-0008).
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Integrity;

use PhoneixRise\PhoneixGuard\Core\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Same bucketing as HashIndex (64 directory-keyed, non-autoloaded options), one
 * entry per text file: "sha256|base64(2-byte line fingerprints)".
 *
 * The line baseline follows the cloud's integrity baseline: it is built from the
 * first complete scan (the same scan the cloud adopts as baseline 1) and rebuilt
 * from the next scan whenever the cloud reports a newer baseline version (someone
 * re-baselined in the dashboard). Between those points entries are never
 * overwritten, so a changed file keeps reporting the same line ranges until it is
 * accepted, and a new file keeps reporting as new.
 */
final class LineIndex {

	const BUCKETS = 64;
	/** Larger text files are reported without line numbers. */
	const MAX_BYTES = 524288;

	/**
	 * Loaded buckets.
	 *
	 * @var array<int,array<string,string>>
	 */
	private $cache = array();

	/**
	 * Changed buckets.
	 *
	 * @var array<int,bool>
	 */
	private $dirty = array();

	/**
	 * Option key for a bucket.
	 *
	 * @param int $n Bucket.
	 */
	public static function key( int $n ): string {
		return Options::LINE_INDEX . $n;
	}

	/**
	 * Meta: version = cloud baseline version adopted; seeding = this scan builds it.
	 *
	 * @return array{version:int,seeding:bool,pending:int}
	 */
	public static function meta(): array {
		$m = get_option( Options::LINE_META, array() );
		$m = is_array( $m ) ? $m : array();
		return array(
			'version' => isset( $m['version'] ) ? (int) $m['version'] : 0,
			'seeding' => ! empty( $m['seeding'] ),
			'pending' => isset( $m['pending'] ) ? (int) $m['pending'] : 0,
		);
	}

	/**
	 * Save meta.
	 *
	 * @param array{version:int,seeding:bool,pending:int} $meta Meta.
	 */
	private static function save_meta( array $meta ): void {
		update_option( Options::LINE_META, $meta, false );
	}

	/**
	 * The cloud's current integrity baseline version (from the messages endpoint).
	 *
	 * @param int $version Cloud version.
	 */
	public static function observe_cloud_version( int $version ): void {
		$meta = self::meta();
		if ( $version <= 0 || $version === $meta['version'] ) {
			return;
		}
		if ( 0 === $meta['version'] ) {
			// The first local scan seeded the index from the scan the cloud adopted.
			$meta['version'] = $version;
		} else {
			$meta['pending'] = $version; // Re-baselined: rebuild from the next scan.
		}
		self::save_meta( $meta );
	}

	/**
	 * Called when a scan starts: decide whether this scan (re)builds the index.
	 */
	public static function begin_scan(): void {
		$meta  = self::meta();
		$empty = ! get_option( Options::LINE_META );
		if ( $empty ) {
			$meta['seeding'] = true;
		} elseif ( $meta['pending'] > 0 ) {
			( new self() )->clear();
			$meta['version'] = $meta['pending'];
			$meta['pending'] = 0;
			$meta['seeding'] = true;
		}
		self::save_meta( $meta );
	}

	/**
	 * Called when a scan completes.
	 */
	public static function end_scan(): void {
		$meta            = self::meta();
		$meta['seeding'] = false;
		self::save_meta( $meta );
	}

	/**
	 * Load a bucket.
	 *
	 * @param int $n Bucket.
	 * @return array<string,string>
	 */
	private function bucket( int $n ): array {
		if ( ! isset( $this->cache[ $n ] ) ) {
			$value             = get_option( self::key( $n ), array() );
			$this->cache[ $n ] = is_array( $value ) ? $value : array();
		}
		return $this->cache[ $n ];
	}

	/**
	 * Baseline entry for a path.
	 *
	 * @param string $path Path.
	 * @return array{sha256:string,lines:string}|null
	 */
	public function get( string $path ): ?array {
		$bucket = $this->bucket( HashIndex::bucket_for( $path ) );
		if ( ! isset( $bucket[ $path ] ) ) {
			return null;
		}
		$parts = explode( '|', $bucket[ $path ], 2 ) + array( '', '' );
		$lines = base64_decode( $parts[1], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- our own packed fingerprints, not code.
		return array(
			'sha256' => $parts[0],
			'lines'  => false === $lines ? '' : $lines,
		);
	}

	/**
	 * Store a baseline entry.
	 *
	 * @param string $path   Path.
	 * @param string $sha256 File hash.
	 * @param string $lines  Packed fingerprints.
	 */
	public function put( string $path, string $sha256, string $lines ): void {
		$n = HashIndex::bucket_for( $path );
		$this->bucket( $n );
		$this->cache[ $n ][ $path ] = $sha256 . '|' . base64_encode( $lines ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- compact storage of fingerprints.
		$this->dirty[ $n ]          = true;
	}

	/**
	 * Persist and release memory.
	 */
	public function flush(): void {
		foreach ( array_keys( $this->dirty ) as $n ) {
			update_option( self::key( $n ), $this->cache[ $n ], false );
		}
		foreach ( array_keys( $this->cache ) as $n ) {
			wp_cache_delete( self::key( $n ), 'options' );
		}
		$this->dirty = array();
		$this->cache = array();
	}

	/**
	 * Delete everything.
	 */
	public function clear(): void {
		for ( $n = 0; $n < self::BUCKETS; $n++ ) {
			delete_option( self::key( $n ) );
		}
		$this->cache = array();
		$this->dirty = array();
	}

	/**
	 * Line changes for one file, or null when nothing is worth reporting.
	 *
	 * @param string $path    Path.
	 * @param string $abs     Absolute path (already validated by the scanner).
	 * @param string $name    File name.
	 * @param int    $size    Size in bytes.
	 * @param string $sha256  Current hash.
	 * @param bool   $seeding Whether this scan builds the baseline.
	 * @return array<string,mixed>|null
	 */
	public function track( string $path, string $abs, string $name, int $size, string $sha256, bool $seeding ): ?array {
		if ( $size > self::MAX_BYTES || ! LineDiff::is_text( $name ) ) {
			return null;
		}
		$base = $this->get( $path );
		if ( null !== $base && hash_equals( $base['sha256'], $sha256 ) ) {
			return null; // Unchanged since the baseline.
		}
		$content = @file_get_contents( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file, bounded size.
		if ( false === $content ) {
			return null;
		}
		$lines = LineDiff::fingerprint( $content );
		unset( $content ); // Content is only read to fingerprint it; it's never stored or sent.
		if ( null === $lines ) {
			return null;
		}
		if ( null === $base ) {
			if ( $seeding ) {
				$this->put( $path, $sha256, $lines );
				return null;
			}
			$total = (int) ( strlen( $lines ) / 2 );
			return array(
				'added'       => $total > 0 ? array( array( 1, $total ) ) : array(),
				'removed'     => array(),
				'total_lines' => $total,
				'approximate' => false,
				'new_file'    => true,
			);
		}
		if ( $seeding ) {
			$this->put( $path, $sha256, $lines );
			return null;
		}
		$diff = LineDiff::compare( $base['lines'], $lines );
		if ( ! $diff['added'] && ! $diff['removed'] ) {
			return null; // Only fingerprint-invisible changes (e.g. trailing whitespace).
		}
		return $diff;
	}
}
