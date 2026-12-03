<?php
/**
 * Line fingerprints and line-level change ranges (ADR-0008).
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Integrity;

defined( 'ABSPATH' ) || exit;

/**
 * Each line of a text file is reduced to a 16-bit fingerprint (crc32 of the line
 * without its line ending). Comparing two fingerprint sequences tells which line
 * numbers changed without keeping or sending any file content. Two different lines
 * collide with probability 1/65536, which only makes a reported range slightly
 * smaller; the file-level sha256 still decides *whether* the file changed.
 *
 * The diff is Myers' O(ND) algorithm, bounded to MAX_EDITS edits after the common
 * prefix and suffix are trimmed; beyond that the changed middle is reported as one
 * approximate range.
 */
final class LineDiff {

	/** Files with more lines are reported without line numbers. */
	const MAX_LINES = 20000;
	/** Edit distance the exact diff will explore before falling back to one range. */
	const MAX_EDITS = 400;
	/** Ranges reported per side; more are merged (approximate). */
	const MAX_SPANS = 50;
	/** Extensions treated as text (code, markup, configuration). */
	const TEXT_EXTENSIONS = array( 'php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'inc', 'js', 'mjs', 'cjs', 'css', 'scss', 'html', 'htm', 'xhtml', 'svg', 'json', 'xml', 'txt', 'md', 'twig', 'tpl', 'ini', 'htaccess', 'user.ini', 'conf', 'sh', 'py', 'pl', 'rb', 'sql', 'yml', 'yaml' );

	/**
	 * Whether a file is tracked line by line.
	 *
	 * @param string $name File name.
	 */
	public static function is_text( string $name ): bool {
		$lower = strtolower( $name );
		if ( '.htaccess' === $lower || '.user.ini' === $lower ) {
			return true;
		}
		$dot = strrpos( $lower, '.' );
		return false !== $dot && in_array( substr( $lower, $dot + 1 ), self::TEXT_EXTENSIONS, true );
	}

	/**
	 * 16-bit fingerprints, one per line, packed as a binary string (2 bytes/line).
	 * Returns null for files with too many lines.
	 *
	 * @param string $content File content.
	 */
	public static function fingerprint( string $content ): ?string {
		if ( '' === $content ) {
			return '';
		}
		$lines = preg_split( '/\r\n|\n|\r/', $content );
		if ( false === $lines ) {
			return null;
		}
		if ( '' === end( $lines ) ) {
			array_pop( $lines ); // A trailing newline doesn't start another line.
		}
		if ( count( $lines ) > self::MAX_LINES ) {
			return null;
		}
		$packed = '';
		foreach ( $lines as $line ) {
			$packed .= pack( 'n', crc32( rtrim( $line ) ) & 0xFFFF );
		}
		return $packed;
	}

	/**
	 * Unpack fingerprints into a 0-based list of ints.
	 *
	 * @param string $packed Packed fingerprints.
	 * @return array<int,int>
	 */
	public static function unpack_lines( string $packed ): array {
		if ( '' === $packed ) {
			return array();
		}
		$values = unpack( 'n*', $packed );
		return false === $values ? array() : array_values( $values );
	}

	/**
	 * Changed line ranges between two packed fingerprint sequences.
	 *
	 * @param string $before Baseline fingerprints.
	 * @param string $after  Current fingerprints.
	 * @return array{added:array<int,array{0:int,1:int}>,removed:array<int,array{0:int,1:int}>,total_lines:int,approximate:bool}
	 */
	public static function compare( string $before, string $after ): array {
		$a = self::unpack_lines( $before );
		$b = self::unpack_lines( $after );
		$n = count( $a );
		$m = count( $b );

		// Trim the common prefix and suffix: most edits are local.
		$start = 0;
		while ( $start < $n && $start < $m && $a[ $start ] === $b[ $start ] ) {
			++$start;
		}
		$end_a = $n;
		$end_b = $m;
		while ( $end_a > $start && $end_b > $start && $a[ $end_a - 1 ] === $b[ $end_b - 1 ] ) {
			--$end_a;
			--$end_b;
		}
		$mid_a = array_slice( $a, $start, $end_a - $start );
		$mid_b = array_slice( $b, $start, $end_b - $start );

		$approximate = false;
		$ops         = self::myers( $mid_a, $mid_b );
		if ( null === $ops ) {
			// Too many separate edits: one range covering the changed middle.
			$approximate = true;
			$added       = $end_b > $start ? array( array( $start + 1, $end_b ) ) : array();
			$removed     = $end_a > $start ? array( array( $start + 1, $end_a ) ) : array();
		} else {
			list( $added, $removed ) = self::spans( $ops, $start );
		}
		$added   = self::cap( $added, $approximate );
		$removed = self::cap( $removed, $approximate );
		return array(
			'added'       => $added,
			'removed'     => $removed,
			'total_lines' => $m,
			'approximate' => $approximate,
		);
	}

	/**
	 * Myers' shortest edit script as a list of operations: '=' (same), '-' (only in
	 * old), '+' (only in new). Null when more than MAX_EDITS edits are needed.
	 *
	 * @param array<int,int> $a Old.
	 * @param array<int,int> $b New.
	 * @return array<int,string>|null
	 */
	private static function myers( array $a, array $b ): ?array {
		$n = count( $a );
		$m = count( $b );
		if ( 0 === $n ) {
			return array_fill( 0, $m, '+' );
		}
		if ( 0 === $m ) {
			return array_fill( 0, $n, '-' );
		}
		$max   = min( $n + $m, self::MAX_EDITS );
		$v     = array( 1 => 0 );
		$trace = array();
		for ( $d = 0; $d <= $max; $d++ ) {
			$trace[] = $v;
			for ( $k = -$d; $k <= $d; $k += 2 ) {
				if ( -$d === $k || ( $d !== $k && ( $v[ $k - 1 ] ?? -1 ) < ( $v[ $k + 1 ] ?? -1 ) ) ) {
					$x = $v[ $k + 1 ] ?? 0;
				} else {
					$x = ( $v[ $k - 1 ] ?? 0 ) + 1;
				}
				$y = $x - $k;
				while ( $x < $n && $y < $m && $a[ $x ] === $b[ $y ] ) {
					++$x;
					++$y;
				}
				$v[ $k ] = $x;
				if ( $x >= $n && $y >= $m ) {
					return self::backtrack( $trace, $n, $m, $d );
				}
			}
		}
		return null;
	}

	/**
	 * Walk the saved frontiers back to the origin.
	 *
	 * @param array<int,array<int,int>> $trace Frontier per edit count.
	 * @param int                       $n     Old length.
	 * @param int                       $m     New length.
	 * @param int                       $dist  Edit distance.
	 * @return array<int,string>
	 */
	private static function backtrack( array $trace, int $n, int $m, int $dist ): array {
		$ops = array();
		$x   = $n;
		$y   = $m;
		for ( $d = $dist; $d > 0; $d-- ) {
			$v = $trace[ $d ];
			$k = $x - $y;
			if ( -$d === $k || ( $d !== $k && ( $v[ $k - 1 ] ?? -1 ) < ( $v[ $k + 1 ] ?? -1 ) ) ) {
				$prev_k = $k + 1;
			} else {
				$prev_k = $k - 1;
			}
			$prev_x = $v[ $prev_k ] ?? 0;
			$prev_y = $prev_x - $prev_k;
			while ( $x > $prev_x && $y > $prev_y ) {
				$ops[] = '=';
				--$x;
				--$y;
			}
			$ops[] = ( $x === $prev_x ) ? '+' : '-';
			$x     = $prev_x;
			$y     = $prev_y;
		}
		while ( $x > 0 && $y > 0 ) {
			$ops[] = '=';
			--$x;
			--$y;
		}
		return array_reverse( $ops );
	}

	/**
	 * Operations -> 1-based line ranges in the new file (added) and old file (removed).
	 *
	 * @param array<int,string> $ops    Edit script of the trimmed middle.
	 * @param int               $offset Lines trimmed from the start.
	 * @return array{0:array<int,array{0:int,1:int}>,1:array<int,array{0:int,1:int}>}
	 */
	private static function spans( array $ops, int $offset ): array {
		$added   = array();
		$removed = array();
		$ia      = $offset; // 0-based position in the old file.
		$ib      = $offset; // 0-based position in the new file.
		foreach ( $ops as $op ) {
			if ( '=' === $op ) {
				++$ia;
				++$ib;
			} elseif ( '+' === $op ) {
				self::extend( $added, $ib + 1 );
				++$ib;
			} else {
				self::extend( $removed, $ia + 1 );
				++$ia;
			}
		}
		return array( $added, $removed );
	}

	/**
	 * Add a line to the last range when contiguous, else start a new range.
	 *
	 * @param array<int,array{0:int,1:int}> $spans Ranges.
	 * @param int                           $line  1-based line.
	 */
	private static function extend( array &$spans, int $line ): void {
		$last = count( $spans ) - 1;
		if ( $last >= 0 && $spans[ $last ][1] + 1 === $line ) {
			$spans[ $last ] = array( $spans[ $last ][0], $line );
			return;
		}
		$spans[] = array( $line, $line );
	}

	/**
	 * At most MAX_SPANS ranges: merge the closest neighbours.
	 *
	 * @param array<int,array{0:int,1:int}> $spans       Ranges.
	 * @param bool                          $approximate Set when merged.
	 * @return array<int,array{0:int,1:int}>
	 */
	private static function cap( array $spans, bool &$approximate ): array {
		$count = count( $spans );
		while ( $count > self::MAX_SPANS ) {
			$best = 0;
			$gap  = PHP_INT_MAX;
			for ( $i = 0; $i < $count - 1; $i++ ) {
				$g = $spans[ $i + 1 ][0] - $spans[ $i ][1];
				if ( $g < $gap ) {
					$gap  = $g;
					$best = $i;
				}
			}
			$spans[ $best ] = array( $spans[ $best ][0], $spans[ $best + 1 ][1] );
			array_splice( $spans, $best + 1, 1 );
			--$count;
			$approximate = true;
		}
		return $spans;
	}
}
