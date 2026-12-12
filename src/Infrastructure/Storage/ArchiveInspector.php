<?php
/**
 * Looks inside ZIP-based documents before they are kept.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Infrastructure\Storage;

use Cliezoo\Core\Actions\ActionError;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Reads a local upload in pieces; the WordPress Filesystem API has no seek or partial read.

/**
 * Cliezoo never accepts archives (zip, rar, 7z, tar, gz…). Some ordinary
 * documents are ZIP files inside, though — Word, Excel and PowerPoint
 * (docx, xlsx, pptx), OpenDocument, Keynote, Pages, Numbers, Sketch, XD and
 * Figma files — so those are opened and every name in them is read before
 * the file is kept. One is refused when it holds:
 *
 * - code or a program (php, phtml, phar, js, sh, exe, dll, jar, …) or a
 *   server configuration file (.htaccess, .user.ini);
 * - an archive of any kind;
 * - Office macros (vbaProject.bin);
 * - a path that climbs out of the document ("../") or starts at the root;
 * - an encrypted entry, which cannot be looked into;
 * - PHP code inside any entry, under any name: every entry is decompressed
 *   (a piece at a time, within a limit) and read.
 *
 * Such documents are checked whole, in memory, before any byte of them is
 * written (Uploads takes them in one piece; inspect_bytes()), and again on
 * disk before they are kept (inspect_file()). Every chunk of every other
 * file is also searched for ZIP entry headers naming code or an archive
 * (assert_no_hidden_entries()), so a ZIP stuck onto a PDF or a video is
 * refused before it is written as well.
 *
 * A document embedded in another (a chart's spreadsheet inside a slide
 * deck) is opened and checked the same way, one level deep; anything nested
 * deeper is refused.
 *
 * The reader is plain PHP over the ZIP central directory, so it works the
 * same on servers without the zip extension.
 */
final class ArchiveInspector {

	/**
	 * Document types that are ZIP containers.
	 */
	public const CONTAINERS = array( 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'key', 'pages', 'numbers', 'sketch', 'xd', 'fig' );

	/**
	 * File types that are code, programs or server configuration.
	 */
	public const CODE = array( 'php', 'php2', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phtml', 'pht', 'phpt', 'phps', 'phar', 'inc', 'cgi', 'fcgi', 'pl', 'pm', 'py', 'pyc', 'rb', 'sh', 'bash', 'zsh', 'ksh', 'csh', 'asp', 'aspx', 'ascx', 'ashx', 'asmx', 'axd', 'cer', 'jsp', 'jspx', 'cfm', 'cfml', 'shtml', 'html', 'htm', 'xhtml', 'js', 'mjs', 'cjs', 'vbs', 'vbe', 'wsf', 'wsh', 'hta', 'ps1', 'psm1', 'bat', 'cmd', 'com', 'exe', 'dll', 'so', 'dylib', 'msi', 'scr', 'class', 'jar', 'war', 'ear', 'htaccess', 'htpasswd', 'ini', 'swf', 'docm', 'dotm', 'xlsm', 'xltm', 'xlam', 'pptm', 'potm', 'ppam' );

	/**
	 * Types a web server may run, refused anywhere in a name
	 * ("x.php.xml"), not only at its end.
	 */
	public const SERVER_CODE = array( 'php', 'php2', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phtml', 'pht', 'phpt', 'phps', 'phar', 'cgi', 'fcgi', 'pl', 'py', 'asp', 'aspx', 'jsp', 'jspx', 'shtml', 'htaccess' );

	/**
	 * File types that are archives.
	 */
	public const ARCHIVES = array( 'zip', 'zipx', 'rar', '7z', 'gz', 'tgz', 'tar', 'bz2', 'tbz2', 'xz', 'txz', 'zst', 'lz', 'lzma', 'cab', 'arj', 'ace', 'iso', 'dmg', 'apk', 'ipa', 'xpi', 'crx', 'phar', 'jar', 'war', 'ear' );

	/**
	 * Most entries one document may have.
	 */
	private const MOST_ENTRIES = 100000;

	/**
	 * Largest central directory read, in bytes.
	 */
	private const MOST_DIRECTORY = 67108864;

	/**
	 * Largest embedded document opened to be checked, in bytes.
	 */
	private const MOST_EMBEDDED = 67108864;

	/**
	 * Most bytes decompressed while checking one document (a "zip bomb"
	 * stops here, refused).
	 */
	private const MOST_INFLATED = 536870912;

	/**
	 * Bytes decompressed so far for the document being checked.
	 *
	 * @var int
	 */
	private static int $inflated = 0;

	/**
	 * Whether bytes start like a ZIP file.
	 *
	 * @param string $head The first bytes.
	 * @return bool
	 */
	public static function is_zip( string $head ): bool {
		$sig = substr( $head, 0, 4 );
		return "PK\x03\x04" === $sig || "PK\x05\x06" === $sig || "PK\x07\x08" === $sig;
	}

	/**
	 * What kind of archive or program bytes start like, if any (ZIP is
	 * reported as 'zip').
	 *
	 * @param string $head The first bytes (at least 262 for tar).
	 * @return string|null
	 */
	public static function kind( string $head ): ?string {
		if ( self::is_zip( $head ) ) {
			return 'zip';
		}
		// Signatures long enough that a text file (a CSV whose first cell
		// happens to start "MZ") does not match by chance.
		$signatures = array(
			'rar'    => "Rar!\x1A\x07",
			'7z'     => "7z\xBC\xAF\x27\x1C",
			'gzip'   => "\x1F\x8B\x08",
			'xz'     => "\xFD7zXZ\x00",
			'zstd'   => "\x28\xB5\x2F\xFD",
			'cab'    => "MSCF\x00\x00\x00\x00",
			'lzip'   => "LZIP\x01",
			'elf'    => "\x7FELF",
			'macho'  => "\xCF\xFA\xED\xFE",
			'macho3' => "\xCE\xFA\xED\xFE",
			'script' => '#!/',
		);
		foreach ( $signatures as $kind => $signature ) {
			if ( str_starts_with( $head, $signature ) ) {
				return $kind;
			}
		}
		if ( 1 === preg_match( '/^BZh[1-9]1AY&SY/', $head ) ) {
			return 'bzip2';
		}
		// A Windows program: "MZ", and the PE header where it says it is.
		if ( str_starts_with( $head, 'MZ' ) && strlen( $head ) >= 64 ) {
			$pe = unpack( 'V', substr( $head, 60, 4 ) );
			$pe = is_array( $pe ) ? (int) $pe[1] : 0;
			if ( $pe > 0 && "PE\x00\x00" === substr( $head, $pe, 4 ) ) {
				return 'exe';
			}
		}
		if ( 'ustar' === substr( $head, 257, 5 ) ) {
			return 'tar';
		}
		return null;
	}

	/**
	 * Checks every name inside a ZIP-based document on disk.
	 *
	 * @param string $path      Local path.
	 * @param string $extension The document's type (docx, key…).
	 * @return void
	 * @throws ActionError When the document holds something not allowed, or cannot be read.
	 */
	public static function inspect_file( string $path, string $extension ): void {
		self::$inflated = 0;
		$size           = (int) filesize( $path );
		$handle         = fopen( LocalDriver::local( $path ), 'rb' );
		if ( false === $handle ) {
			throw self::unreadable();
		}
		try {
			$read = static function ( int $offset, int $length ) use ( $handle, $size ): string {
				if ( $offset < 0 || $length <= 0 || $offset >= $size ) {
					return '';
				}
				fseek( $handle, $offset );
				$out  = '';
				$left = $length;
				while ( $left > 0 && ! feof( $handle ) ) {
					$piece = fread( $handle, $left );
					if ( false === $piece || '' === $piece ) {
						break;
					}
					$out  .= $piece;
					$left -= strlen( $piece );
				}
				return $out;
			};
			self::inspect( $read, $size, 0, in_array( strtolower( $extension ), array( 'key', 'pages', 'numbers' ), true ) );
		} finally {
			fclose( $handle );
		}
	}

	/**
	 * Checks every name in one ZIP (and, one level down, in documents inside it).
	 *
	 * @param callable $read  fn( int $offset, int $length ): string.
	 * @param int      $size  Total size in bytes.
	 * @param int      $depth 0 for the upload itself, 1 for a document inside it.
	 * @param bool     $iwork Keynote, Pages or Numbers, which may keep their
	 *                        document in an inner Index.zip.
	 * @return void
	 * @throws ActionError When something is not allowed.
	 */
	private static function inspect( callable $read, int $size, int $depth, bool $iwork = false ): void {
		foreach ( self::entries( $read, $size ) as $entry ) {
			$name = str_replace( '\\', '/', (string) $entry['name'] );
			if ( str_contains( $name, "\0" ) || str_starts_with( $name, '/' ) || 1 === preg_match( '#(^|/)\.\.(/|$)#', $name ) || 1 === preg_match( '#^[A-Za-z]:#', $name ) ) {
				throw self::refused();
			}
			if ( str_ends_with( $name, '/' ) ) {
				continue;
			}
			$base = strtolower( (string) wp_basename( $name ) );
			if ( in_array( $base, array( '.htaccess', '.htpasswd', '.user.ini', 'web.config', 'vbaproject.bin', 'vbaprojectsignature.bin' ), true ) ) {
				throw self::refused();
			}
			if ( ( (int) $entry['flags'] & 1 ) === 1 ) {
				throw self::unreadable();
			}
			// iWork's own inner index is opened and checked, not refused.
			if ( $iwork && 0 === $depth && 'index.zip' === $base ) {
				if ( ! self::inspect_embedded( $read, $entry ) ) {
					self::scan_entry( $read, $entry );
				}
				continue;
			}
			// The type, and every dotted part before it, so "x.php.xml" is
			// caught as well as "x.php".
			$parts     = array_slice( explode( '.', $base ), 1 );
			$extension = (string) end( $parts );
			if ( in_array( $extension, self::CODE, true ) || in_array( $extension, self::ARCHIVES, true ) || array_intersect( array_slice( $parts, 0, -1 ), self::SERVER_CODE ) ) {
				throw self::refused();
			}
			if ( in_array( $extension, self::CONTAINERS, true ) ) {
				if ( $depth > 0 ) {
					throw self::refused();
				}
				// An inner document is opened and every entry of it checked;
				// anything else named like one is scanned as data below.
				if ( self::inspect_embedded( $read, $entry ) ) {
					continue;
				}
			}
			// Its content too, decompressed: code is refused under any name.
			self::scan_entry( $read, $entry );
		}
	}

	/**
	 * Checks a whole ZIP-based document held in memory, before any of it is
	 * written anywhere.
	 *
	 * @param string $bytes     The complete file.
	 * @param string $extension The document's type (docx, key…).
	 * @return void
	 * @throws ActionError When the document holds something not allowed, or cannot be read.
	 */
	public static function inspect_bytes( string $bytes, string $extension ): void {
		self::$inflated = 0;
		self::inspect(
			static fn( int $offset, int $count ): string => ( $offset < 0 || $count <= 0 ) ? '' : (string) substr( $bytes, $offset, $count ),
			strlen( $bytes ),
			0,
			in_array( strtolower( $extension ), array( 'key', 'pages', 'numbers' ), true )
		);
	}

	/**
	 * Decompresses one entry, a piece at a time, and refuses it when it holds
	 * a PHP opening tag.
	 *
	 * @param callable             $read  Reader of the ZIP.
	 * @param array<string, mixed> $entry Its central directory entry.
	 * @return void
	 * @throws ActionError When it holds code, or cannot be read.
	 */
	private static function scan_entry( callable $read, array $entry ): void {
		$compressed = (int) $entry['csize'];
		$method     = (int) $entry['method'];
		if ( 0 === $compressed ) {
			return;
		}
		if ( 0xFFFFFFFF === $compressed || ( 0 !== $method && 8 !== $method ) || ( 8 === $method && ! function_exists( 'inflate_init' ) ) ) {
			throw self::unreadable();
		}
		$start   = self::data_start( $read, $entry );
		$context = 8 === $method ? inflate_init( ZLIB_ENCODING_RAW ) : null;
		if ( false === $context ) {
			throw self::unreadable();
		}
		$carry = '';
		for ( $at = 0; $at < $compressed; $at += 32768 ) {
			$piece = (string) $read( $start + $at, (int) min( 32768, $compressed - $at ) );
			if ( '' === $piece ) {
				throw self::unreadable();
			}
			if ( null !== $context ) {
				$piece = @inflate_add( $context, $piece, ZLIB_SYNC_FLUSH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Corrupt data answers false, which is handled.
				if ( ! is_string( $piece ) ) {
					throw self::unreadable();
				}
			}
			self::$inflated += strlen( $piece );
			if ( self::$inflated > self::MOST_INFLATED ) {
				throw self::unreadable();
			}
			if ( false !== stripos( $carry . $piece, '<?php' ) ) {
				throw self::refused();
			}
			$carry = substr( $carry . $piece, -4 );
		}
	}

	/**
	 * Where an entry's data starts (after its local header).
	 *
	 * @param callable             $read  Reader of the ZIP.
	 * @param array<string, mixed> $entry Its central directory entry.
	 * @return int
	 * @throws ActionError When the local header is not there.
	 */
	private static function data_start( callable $read, array $entry ): int {
		$local = (string) $read( (int) $entry['offset'], 30 );
		if ( 30 !== strlen( $local ) || "PK\x03\x04" !== substr( $local, 0, 4 ) ) {
			throw self::unreadable();
		}
		$header = unpack( 'vname/vextra', substr( $local, 26, 4 ) );
		if ( ! is_array( $header ) ) {
			throw self::unreadable();
		}
		return (int) $entry['offset'] + 30 + (int) $header['name'] + (int) $header['extra'];
	}

	/**
	 * Refuses bytes of any file that carry ZIP entry headers naming code or
	 * an archive — a ZIP stuck onto a PDF or a video, say — before they are
	 * written. Named entries only: a header is believed when its name looks
	 * like a file name, so random binary data does not trip it.
	 *
	 * @param string $bytes One chunk.
	 * @return void
	 * @throws ActionError When it does.
	 */
	public static function assert_no_hidden_entries( string $bytes ): void {
		foreach ( array(
			"PK\x03\x04" => array( 26, 30 ),
			"PK\x01\x02" => array( 28, 46 ),
		) as $signature => $where ) {
			$at = strpos( $bytes, $signature );
			while ( false !== $at ) {
				$length = unpack( 'v', (string) substr( $bytes, $at + $where[0], 2 ) );
				$length = is_array( $length ) ? (int) $length[1] : 0;
				if ( $length > 0 && $length <= 512 ) {
					$name = (string) substr( $bytes, $at + $where[1], $length );
					if ( strlen( $name ) === $length && 1 === preg_match( '#^[\x20-\x7E]+$#', $name ) ) {
						$base  = strtolower( (string) wp_basename( str_replace( '\\', '/', $name ) ) );
						$parts = array_slice( explode( '.', $base ), 1 );
						$last  = (string) end( $parts );
						if ( '' !== $last && ( in_array( $last, self::CODE, true ) || in_array( $last, self::ARCHIVES, true ) || array_intersect( $parts, self::SERVER_CODE ) || in_array( $base, array( '.htaccess', '.user.ini' ), true ) ) ) {
							throw self::refused();
						}
					}
				}
				$at = strpos( $bytes, $signature, $at + 4 );
			}
		}
	}

	/**
	 * Opens a document stored inside another and checks it too.
	 *
	 * @param callable             $read  Reader of the outer file.
	 * @param array<string, mixed> $entry Its central directory entry.
	 * @return bool Whether it was a ZIP and was checked (false: ordinary data).
	 * @throws ActionError When it cannot be opened or holds something not allowed.
	 */
	private static function inspect_embedded( callable $read, array $entry ): bool {
		$compressed = (int) $entry['csize'];
		$plain      = (int) $entry['usize'];
		$method     = (int) $entry['method'];
		if ( 0 !== $method && 8 !== $method ) {
			throw self::unreadable();
		}
		if ( 8 === $method && ! function_exists( 'inflate_init' ) ) {
			throw self::unreadable();
		}
		$start = self::data_start( $read, $entry );

		// A look at its first bytes: only an inner ZIP is opened further.
		// Anything else (Figma's canvas.fig, say) is ordinary data, whose
		// name has already passed the checks above.
		$first = (string) $read( $start, (int) min( 1024, max( 0, $compressed ) ) );
		$peek  = 8 === $method ? self::inflate( $first, false ) : $first;
		if ( null === $peek ) {
			throw self::unreadable();
		}
		if ( ! self::is_zip( $peek ) ) {
			return false;
		}

		if ( 0xFFFFFFFF === $compressed || 0xFFFFFFFF === $plain || $plain > self::MOST_EMBEDDED || $compressed > self::MOST_EMBEDDED ) {
			throw self::unreadable();
		}
		$data = (string) $read( $start, $compressed );
		if ( strlen( $data ) !== $compressed ) {
			throw self::unreadable();
		}
		$data = 8 === $method ? self::inflate( $data, true ) : $data;
		if ( null === $data || strlen( $data ) > self::MOST_EMBEDDED ) {
			throw self::unreadable();
		}
		self::inspect(
			static fn( int $offset, int $count ): string => ( $offset < 0 || $count <= 0 ) ? '' : (string) substr( $data, $offset, $count ),
			strlen( $data ),
			1
		);
		return true;
	}

	/**
	 * Inflates raw DEFLATE data.
	 *
	 * @param string $data  Compressed bytes.
	 * @param bool   $whole Whether this is all of it (false: just the start).
	 * @return string|null Null when it is not valid DEFLATE data.
	 */
	private static function inflate( string $data, bool $whole ): ?string {
		$context = inflate_init( ZLIB_ENCODING_RAW );
		if ( false === $context ) {
			return null;
		}
		// In small pieces, so a "zip bomb" stops at the limit instead of
		// filling the memory: DEFLATE grows at most about 1000 times.
		$out    = '';
		$length = strlen( $data );
		for ( $at = 0; $at < $length; $at += 32768 ) {
			$piece = @inflate_add( $context, substr( $data, $at, 32768 ), ZLIB_SYNC_FLUSH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Corrupt data answers false, which is handled.
			if ( ! is_string( $piece ) ) {
				// The start of a stream read on its own may stop mid-block;
				// what came out so far is still the start.
				return ( ! $whole && '' !== $out ) ? $out : null;
			}
			$out .= $piece;
			if ( strlen( $out ) > self::MOST_EMBEDDED ) {
				return null;
			}
		}
		if ( $whole ) {
			$rest = @inflate_add( $context, '', ZLIB_FINISH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Corrupt data answers false, which is handled.
			if ( ! is_string( $rest ) ) {
				return null;
			}
			$out .= $rest;
		}
		return $out;
	}

	/**
	 * The central directory entries of a ZIP (ZIP64 included).
	 *
	 * @param callable $read Reader.
	 * @param int      $size Size in bytes.
	 * @return array<int, array<string, mixed>>
	 * @throws ActionError When it is not a readable ZIP.
	 */
	private static function entries( callable $read, int $size ): array {
		if ( $size < 22 ) {
			throw self::unreadable();
		}
		$tail_length = (int) min( $size, 65557 );
		$tail        = (string) $read( $size - $tail_length, $tail_length );
		$at          = strrpos( $tail, "PK\x05\x06" );
		if ( false === $at || strlen( $tail ) < $at + 22 ) {
			throw self::unreadable();
		}
		$end = unpack( 'vdisk/vcd_disk/vdisk_entries/ventries/Vcd_size/Vcd_offset', substr( $tail, $at + 4, 16 ) );
		if ( ! is_array( $end ) ) {
			throw self::unreadable();
		}
		$count     = (int) $end['entries'];
		$cd_size   = (int) $end['cd_size'];
		$cd_offset = (int) $end['cd_offset'];
		if ( 0xFFFF === $count || 0xFFFFFFFF === $cd_size || 0xFFFFFFFF === $cd_offset ) {
			// ZIP64: the real numbers are in the ZIP64 end record.
			$locator = substr( $tail, max( 0, $at - 20 ), 20 );
			if ( $at < 20 || "PK\x06\x07" !== substr( $locator, 0, 4 ) ) {
				throw self::unreadable();
			}
			$where = unpack( 'Vdisk/Poffset', substr( $locator, 4, 12 ) );
			$z64   = is_array( $where ) ? (string) $read( (int) $where['offset'], 56 ) : '';
			if ( 56 !== strlen( $z64 ) || "PK\x06\x06" !== substr( $z64, 0, 4 ) ) {
				throw self::unreadable();
			}
			$big = unpack( 'Psize/vmade/vneed/Vdisk/Vcd_disk/Pdisk_entries/Pentries/Pcd_size/Pcd_offset', substr( $z64, 4, 52 ) );
			if ( ! is_array( $big ) ) {
				throw self::unreadable();
			}
			$count     = (int) $big['entries'];
			$cd_size   = (int) $big['cd_size'];
			$cd_offset = (int) $big['cd_offset'];
		}
		if ( $count > self::MOST_ENTRIES || $cd_size > self::MOST_DIRECTORY || $cd_offset < 0 || $cd_offset + $cd_size > $size ) {
			throw self::unreadable();
		}
		$directory = $cd_size > 0 ? (string) $read( $cd_offset, $cd_size ) : '';
		if ( strlen( $directory ) !== $cd_size ) {
			throw self::unreadable();
		}
		$entries = array();
		$p       = 0;
		while ( $p + 46 <= $cd_size ) {
			if ( "PK\x01\x02" !== substr( $directory, $p, 4 ) ) {
				throw self::unreadable();
			}
			$row = unpack( 'vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vname/vextra/vcomment/vdisk/vinternal/Vexternal/Voffset', substr( $directory, $p + 4, 42 ) );
			if ( ! is_array( $row ) ) {
				throw self::unreadable();
			}
			$entries[] = array(
				'name'   => substr( $directory, $p + 46, (int) $row['name'] ),
				'flags'  => (int) $row['flags'],
				'method' => (int) $row['method'],
				'csize'  => (int) $row['csize'],
				'usize'  => (int) $row['usize'],
				'offset' => (int) $row['offset'],
			);
			$p        += 46 + (int) $row['name'] + (int) $row['extra'] + (int) $row['comment'];
			if ( count( $entries ) > self::MOST_ENTRIES ) {
				throw self::unreadable();
			}
		}
		if ( count( $entries ) !== $count ) {
			throw self::unreadable();
		}
		return $entries;
	}

	/**
	 * The refusal for a document holding code or an archive.
	 *
	 * @return ActionError
	 */
	private static function refused(): ActionError {
		return ActionError::validation( __( 'This document contains code, macros or another archive, so it cannot be uploaded.', 'cliezoo' ) );
	}

	/**
	 * The refusal for a document that cannot be looked into.
	 *
	 * @return ActionError
	 */
	private static function unreadable(): ActionError {
		return ActionError::validation( __( 'This document could not be checked safely (it may be damaged or password-protected), so it cannot be uploaded.', 'cliezoo' ) );
	}
}
