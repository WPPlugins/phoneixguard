<?php
/**
 * Bucketed local file-hash index stored in non-autoloaded options.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Integrity;

use PhoneixRise\PhoneixGuard\Core\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Buckets are keyed by the file's directory so a scan chunk (which walks one
 * directory at a time) only loads a few buckets, keeping memory bounded on
 * shared hosting. Values: "sha256|size|mtime|classification".
 *
 * Set "b" = accepted baseline, set "c" = scan in progress.
 */
final class HashIndex {

	const BUCKETS = 64;

	/**
	 * Index set name ("b" or "c").
	 *
	 * @var string
	 */
	private $set;

	/**
	 * Loaded buckets: path => hash.
	 *
	 * @var array<int,array<string,string>>
	 */
	private $cache = array();

	/**
	 * Buckets changed since the last flush.
	 *
	 * @var array<int,bool>
	 */
	private $dirty = array();

	/**
	 * Constructor.
	 *
	 * @param string $set "b" or "c".
	 */
	public function __construct( string $set ) {
		$this->set = 'c' === $set ? 'c' : 'b';
	}

	/**
	 * Bucket number for a normalised path.
	 *
	 * @param string $path Path.
	 */
	public static function bucket_for( string $path ): int {
		$dir = dirname( $path );
		return (int) ( sprintf( '%u', crc32( $dir ) ) % self::BUCKETS );
	}

	/**
	 * Option key for a bucket.
	 *
	 * @param int $n Bucket.
	 */
	public function key( int $n ): string {
		return Options::INTEGRITY_INDEX . $this->set . '_' . $n;
	}

	/**
	 * Load a bucket.
	 *
	 * @param int $n Bucket.
	 * @return array<string,string>
	 */
	public function bucket( int $n ): array {
		if ( ! isset( $this->cache[ $n ] ) ) {
			$value             = get_option( $this->key( $n ), array() );
			$this->cache[ $n ] = is_array( $value ) ? $value : array();
		}
		return $this->cache[ $n ];
	}

	/**
	 * Lookup.
	 *
	 * @param string $path Path.
	 * @return array{sha256:?string,size:int,mtime:int,classification:string}|null
	 */
	public function get( string $path ): ?array {
		$bucket = $this->bucket( self::bucket_for( $path ) );
		return isset( $bucket[ $path ] ) ? self::decode( $bucket[ $path ] ) : null;
	}

	/**
	 * Store.
	 *
	 * @param string      $path           Path.
	 * @param string|null $sha256         Hash or null (oversize/unreadable).
	 * @param int         $size           Size.
	 * @param int         $mtime          Mtime.
	 * @param string      $classification Classification.
	 */
	public function put( string $path, ?string $sha256, int $size, int $mtime, string $classification ): void {
		$n = self::bucket_for( $path );
		$this->bucket( $n );
		$this->cache[ $n ][ $path ] = ( null === $sha256 ? '' : $sha256 ) . '|' . $size . '|' . $mtime . '|' . $classification;
		$this->dirty[ $n ]          = true;
	}

	/**
	 * Decode a stored value.
	 *
	 * @param string $value Value.
	 * @return array{sha256:?string,size:int,mtime:int,classification:string}
	 */
	public static function decode( string $value ): array {
		$parts = explode( '|', $value ) + array( '', '0', '0', '' );
		return array(
			'sha256'         => '' === $parts[0] ? null : $parts[0],
			'size'           => (int) $parts[1],
			'mtime'          => (int) $parts[2],
			'classification' => (string) $parts[3],
		);
	}

	/**
	 * Persist dirty buckets and release memory.
	 */
	public function flush(): void {
		foreach ( array_keys( $this->dirty ) as $n ) {
			update_option( $this->key( $n ), $this->cache[ $n ], false );
		}
		// Drop the object-cache copies too, so memory stays bounded per request.
		foreach ( array_keys( $this->cache ) as $n ) {
			wp_cache_delete( $this->key( $n ), 'options' );
		}
		$this->dirty = array();
		$this->cache = array();
	}

	/**
	 * Delete one bucket.
	 *
	 * @param int $n Bucket.
	 */
	public function drop_bucket( int $n ): void {
		delete_option( $this->key( $n ) );
		unset( $this->cache[ $n ], $this->dirty[ $n ] );
	}

	/**
	 * Delete all buckets.
	 */
	public function clear(): void {
		for ( $n = 0; $n < self::BUCKETS; $n++ ) {
			delete_option( $this->key( $n ) );
		}
		$this->cache = array();
		$this->dirty = array();
	}

	/**
	 * Count entries (diagnostics; loads every bucket one at a time).
	 */
	public function count(): int {
		$total = 0;
		for ( $n = 0; $n < self::BUCKETS; $n++ ) {
			$value  = get_option( $this->key( $n ), array() );
			$total += is_array( $value ) ? count( $value ) : 0;
		}
		return $total;
	}
}
