<?php
/**
 * Upload validation and SVG sanitising.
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

/**
 * Extension allowlist + content sniffing (finfo) + script-type blocking + an
 * allowlist SVG sanitiser + the `cliezoo_file_scan` virus-scan hook
 * (Blueprint §14.4, §31.5).
 *
 * Nothing that is code, a program or an archive is ever written, not even
 * to the private folder, and the checks run before the bytes land:
 *
 * 1. check_name() when an upload starts, before anything is stored: the
 *    type must be on the allowlist (no archives, no code) and no part of
 *    the name may be a code type ("x.php.pdf").
 * 2. check_chunk() on every chunk, before it is written: the first chunk
 *    must look like the type it claims to be (not an archive, a program, a
 *    script or HTML), and no chunk may hold a PHP tag.
 * 3. validate() on the whole file, before it is kept: the same checks over
 *    all of it, and every name inside a ZIP-based document (docx, xlsx…)
 *    is read by ArchiveInspector, which refuses code, macros and archives.
 *
 * A file that fails any of them is deleted at once.
 *
 * phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native DOM API properties.
 */
final class FileValidator {

	/**
	 * Allowed extensions → the content types a file of that kind may sniff
	 * as (a prefix each). Every type has some (G-0438): a ".pdf" that is
	 * really a text file, or a ".mp4" that is really a page of script, is
	 * refused, not only the ones whose extension said "image". Where the
	 * sniffer cannot tell a format apart (Office's older files, design
	 * tools' own formats, fonts) "application/octet-stream" is accepted too,
	 * which still refuses text, markup and scripts. SVG is '' because it is
	 * read and rewritten by its own sanitiser below. Archives (zip, rar,
	 * 7z, gz, tar) are not here and cannot be added: they are never stored.
	 */
	private const ALLOWED = array(
		'jpg'     => 'image/',
		'jpeg'    => 'image/',
		'png'     => 'image/',
		'gif'     => 'image/',
		'webp'    => 'image/',
		'avif'    => 'image/',
		'heic'    => array( 'image/heic', 'image/heif', 'application/octet-stream' ),
		'bmp'     => 'image/',
		'tif'     => 'image/',
		'tiff'    => 'image/',
		'ico'     => array( 'image/', 'application/ico' ),
		'svg'     => '',
		'pdf'     => 'application/pdf',
		'doc'     => array( 'application/msword', 'application/vnd.ms-office', 'application/x-ole-storage', 'application/CDFV2', 'application/octet-stream' ),
		'docx'    => array( 'application/vnd.openxmlformats-officedocument.', 'application/zip', 'application/octet-stream' ),
		'xls'     => array( 'application/vnd.ms-excel', 'application/vnd.ms-office', 'application/x-ole-storage', 'application/CDFV2', 'application/octet-stream' ),
		'xlsx'    => array( 'application/vnd.openxmlformats-officedocument.', 'application/zip', 'application/octet-stream' ),
		'ppt'     => array( 'application/vnd.ms-powerpoint', 'application/vnd.ms-office', 'application/x-ole-storage', 'application/CDFV2', 'application/octet-stream' ),
		'pptx'    => array( 'application/vnd.openxmlformats-officedocument.', 'application/zip', 'application/octet-stream' ),
		'odt'     => array( 'application/vnd.oasis.opendocument.', 'application/zip' ),
		'ods'     => array( 'application/vnd.oasis.opendocument.', 'application/zip' ),
		'odp'     => array( 'application/vnd.oasis.opendocument.', 'application/zip' ),
		'rtf'     => array( 'text/rtf', 'application/rtf', 'text/plain' ),
		'txt'     => 'text/',
		'md'      => 'text/',
		'csv'     => array( 'text/', 'application/csv' ),
		'json'    => array( 'application/json', 'text/' ),
		'xml'     => array( 'text/xml', 'application/xml', 'text/plain' ),
		'mp4'     => array( 'video/', 'application/mp4', 'application/octet-stream' ),
		'mov'     => array( 'video/', 'application/mp4', 'application/octet-stream' ),
		'webm'    => array( 'video/', 'audio/' ),
		'm4v'     => array( 'video/', 'application/mp4', 'application/octet-stream' ),
		'avi'     => array( 'video/', 'application/octet-stream' ),
		'mkv'     => array( 'video/', 'application/x-matroska', 'application/octet-stream' ),
		'mp3'     => array( 'audio/', 'video/', 'application/ogg', 'application/octet-stream' ),
		'wav'     => array( 'audio/', 'video/', 'application/ogg', 'application/octet-stream' ),
		'm4a'     => array( 'audio/', 'video/', 'application/ogg', 'application/octet-stream' ),
		'ogg'     => array( 'audio/', 'video/', 'application/ogg', 'application/octet-stream' ),
		'oga'     => array( 'audio/', 'video/', 'application/ogg', 'application/octet-stream' ),
		'aac'     => array( 'audio/', 'video/', 'application/ogg', 'application/octet-stream' ),
		'flac'    => array( 'audio/', 'video/', 'application/ogg', 'application/octet-stream' ),
		'psd'     => array( 'image/vnd.adobe.photoshop', 'image/x-photoshop', 'application/octet-stream' ),
		'ai'      => array( 'application/pdf', 'application/postscript', 'application/illustrator', 'application/octet-stream' ),
		'eps'     => array( 'application/postscript', 'image/x-eps', 'application/octet-stream' ),
		'xd'      => array( 'application/zip', 'application/octet-stream' ),
		'fig'     => array( 'application/zip', 'application/octet-stream' ),
		'sketch'  => array( 'application/zip', 'application/octet-stream' ),
		'indd'    => array( 'application/x-indesign', 'application/octet-stream' ),
		'ttf'     => array( 'font/', 'application/font', 'application/x-font', 'application/vnd.ms-opentype', 'application/octet-stream' ),
		'otf'     => array( 'font/', 'application/font', 'application/x-font', 'application/vnd.ms-opentype', 'application/octet-stream' ),
		'woff'    => array( 'font/', 'application/font', 'application/x-font', 'application/vnd.ms-opentype', 'application/octet-stream' ),
		'woff2'   => array( 'font/', 'application/font', 'application/x-font', 'application/vnd.ms-opentype', 'application/octet-stream' ),
		'key'     => array( 'application/zip', 'application/octet-stream' ),
		'pages'   => array( 'application/zip', 'application/octet-stream' ),
		'numbers' => array( 'application/zip', 'application/octet-stream' ),
		'vtt'     => 'text/',
		'srt'     => array( 'text/', 'application/x-subrip' ),
	);

	/**
	 * MIME types that are never accepted, whatever the extension says.
	 */
	private const BLOCKED_MIME = array( 'text/html', 'application/xhtml+xml', 'application/x-httpd-php', 'text/x-php', 'application/x-php', 'text/javascript', 'application/javascript', 'application/x-sh', 'text/x-shellscript', 'application/x-msdownload', 'application/x-dosexec', 'application/java-archive' );

	/**
	 * Whether a sniffed type is one a file of this kind may be: one prefix
	 * or several; none means the type is looked at elsewhere (SVG).
	 *
	 * @param string $mime      Sniffed type.
	 * @param string $extension Extension.
	 * @return bool
	 */
	private static function mime_fits( string $mime, string $extension ): bool {
		$expected = array_filter( array_map( 'strval', (array) ( self::allowed()[ $extension ] ?? '' ) ) );
		return ! $expected || (bool) array_filter( $expected, static fn( string $prefix ): bool => str_starts_with( $mime, $prefix ) );
	}

	/**
	 * The allowlist, after the `cliezoo_allowed_extensions` filter. Archive
	 * and code types are taken out again whatever the filter added: they
	 * are never stored.
	 *
	 * @return array<string, string> Extension => expected MIME prefix.
	 */
	private static function allowed(): array {
		/**
		 * Allowed upload extensions. Archives and code types cannot be added.
		 *
		 * @param array $allowed Extension => expected MIME prefix, or a list of them.
		 */
		$allowed = (array) apply_filters( 'cliezoo_allowed_extensions', self::ALLOWED );
		$allowed = array_change_key_case( $allowed, CASE_LOWER );
		return array_diff_key( $allowed, array_flip( array_merge( ArchiveInspector::ARCHIVES, ArchiveInspector::CODE ) ) );
	}

	/**
	 * Whether files of a type may be stored at all.
	 *
	 * @param string $extension Extension.
	 * @return bool
	 */
	public static function extension_allowed( string $extension ): bool {
		$extension = strtolower( $extension );
		return '' !== $extension && array_key_exists( $extension, self::allowed() );
	}

	/**
	 * Checks a file's name before anything of it is stored.
	 *
	 * @param string $name File name.
	 * @return string The extension.
	 * @throws ActionError When the type is not allowed.
	 */
	public static function check_name( string $name ): string {
		$extension = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! self::extension_allowed( $extension ) ) {
			throw ActionError::validation( __( 'This type of file is not allowed.', 'cliezoo' ) );
		}
		// "invoice.php.pdf" is refused: some servers run a file by any
		// part of its name, not only the last. ("acme.com.pdf" is fine.)
		$parts = array_slice( explode( '.', strtolower( (string) wp_basename( $name ) ) ), 1, -1 );
		if ( array_intersect( $parts, ArchiveInspector::SERVER_CODE ) ) {
			throw ActionError::validation( __( 'This file name contains a code file type and cannot be uploaded.', 'cliezoo' ) );
		}
		return $extension;
	}

	/**
	 * Checks one chunk of an upload before it is written.
	 *
	 * @param string $bytes     The chunk.
	 * @param string $extension The type the upload says it is.
	 * @param bool   $first     Whether it is the first chunk (the file's start).
	 * @param string $before    The last bytes of the chunk before it, so that
	 *                          nothing can hide across the boundary.
	 * @return void
	 * @throws ActionError When the chunk may not be stored.
	 */
	public static function check_chunk( string $bytes, string $extension, bool $first, string $before = '' ): void {
		$extension = strtolower( $extension );
		if ( ! self::extension_allowed( $extension ) ) {
			throw ActionError::validation( __( 'This type of file is not allowed.', 'cliezoo' ) );
		}
		$seen = $before . $bytes;
		self::assert_no_code( $seen, in_array( $extension, self::TEXT, true ) );
		// A ZIP-based document is checked whole, by check_document(); in any
		// other file, a ZIP entry naming code or an archive is refused here.
		if ( ! self::is_document( $extension ) ) {
			ArchiveInspector::assert_no_hidden_entries( $seen );
		}
		if ( ! $first ) {
			return;
		}
		$head = substr( $bytes, 0, 8192 );
		self::check_head( $head, $extension );
		if ( function_exists( 'finfo_open' ) && 'svg' !== $extension ) {
			$finfo = finfo_open( FILEINFO_MIME_TYPE );
			$mime  = $finfo ? (string) finfo_buffer( $finfo, $bytes ) : '';
			if ( $finfo ) {
				finfo_close( $finfo );
			}
			if ( in_array( $mime, self::BLOCKED_MIME, true ) ) {
				throw ActionError::validation( __( 'This file looks like a script and cannot be uploaded.', 'cliezoo' ) );
			}
			if ( '' !== $mime && ! self::mime_fits( $mime, $extension ) ) {
				throw ActionError::validation( __( 'The file content does not match its extension.', 'cliezoo' ) );
			}
		}
	}

	/**
	 * Whether a type is a ZIP-based document (docx, xlsx, pptx, odt…).
	 *
	 * These are uploaded in one piece and checked whole, in memory, before
	 * anything of them is written: their contents are compressed, so a chunk
	 * on its own cannot show what is inside.
	 *
	 * @param string $extension Extension.
	 * @return bool
	 */
	public static function is_document( string $extension ): bool {
		return in_array( strtolower( $extension ), ArchiveInspector::CONTAINERS, true );
	}

	/**
	 * Checks a complete ZIP-based document held in memory, before any of it
	 * is written: every name in it, and every entry decompressed and read.
	 *
	 * @param string $bytes     The whole file.
	 * @param string $extension Its type.
	 * @return void
	 * @throws ActionError When it holds code, macros or an archive, or cannot be read.
	 */
	public static function check_document( string $bytes, string $extension ): void {
		// A ZIP from the start, or one with something put in front of it
		// (its end record is still there): opened and checked either way.
		if ( ArchiveInspector::is_zip( $bytes ) || false !== strpos( $bytes, "PK\x05\x06" ) ) {
			ArchiveInspector::inspect_bytes( $bytes, $extension );
			return;
		}
		// Named like a document but not a ZIP (Figma's own binary format,
		// say): nothing compressed in it to hide behind, but a ZIP stuck on
		// further along is still looked for.
		ArchiveInspector::assert_no_hidden_entries( $bytes );
	}

	/**
	 * Refuses bytes holding a PHP opening tag.
	 *
	 * @param string $bytes Bytes.
	 * @param bool   $text  Whether they are a text file's, read for the short tags too.
	 * @return void
	 * @throws ActionError When they do.
	 */
	public static function assert_no_code( string $bytes, bool $text = false ): void {
		if ( false !== stripos( $bytes, '<?php' ) ) {
			throw self::contains_code();
		}
		// In a text file the short tags are looked for everywhere too; in
		// binary data three bytes like "<?=" turn up by chance.
		if ( $text && 1 === preg_match( '/<\?=|<script\s+language\s*=\s*["\']?php/i', $bytes ) ) {
			throw self::contains_code();
		}
	}

	/**
	 * Types that are text, read for every kind of PHP tag.
	 */
	private const TEXT = array( 'txt', 'md', 'csv', 'json', 'xml', 'srt', 'vtt', 'svg', 'rtf' );

	/**
	 * Whether a type is taken in one piece and checked whole, in memory,
	 * before any of it is written: ZIP-based documents (their contents are
	 * compressed) and SVG (sanitised before it is written).
	 *
	 * @param string $extension Extension.
	 * @return bool
	 */
	public static function is_whole( string $extension ): bool {
		return self::is_document( $extension ) || 'svg' === strtolower( $extension );
	}

	/**
	 * Every check that can run before a file is written, on the whole file
	 * held in memory: its type, that its content is that type, no code, no
	 * archive, and for a ZIP-based document every entry opened and read.
	 * For a file a visitor sends (a form, a receipt), before any copy of it
	 * is made.
	 *
	 * @param string $bytes The whole file.
	 * @param string $name  Its name.
	 * @return string The extension.
	 * @throws ActionError When it may not be stored.
	 */
	public static function check_whole( string $bytes, string $name ): string {
		$extension = self::check_name( $name );
		self::check_chunk( $bytes, $extension, true );
		if ( self::is_document( $extension ) ) {
			self::check_document( $bytes, $extension );
		}
		if ( 'svg' === $extension && null === self::sanitize_svg( $bytes ) ) {
			throw ActionError::validation( __( 'The SVG file could not be read safely.', 'cliezoo' ) );
		}
		return $extension;
	}

	/**
	 * Checks the first bytes of a file against the type it claims to be.
	 *
	 * @param string $head      The first bytes (up to 8 KB).
	 * @param string $extension Its type.
	 * @return void
	 * @throws ActionError When it is an archive, a program or a script.
	 */
	private static function check_head( string $head, string $extension ): void {
		$kind = ArchiveInspector::kind( $head );
		if ( 'zip' === $kind && ! in_array( $extension, ArchiveInspector::CONTAINERS, true ) ) {
			throw ActionError::validation( __( 'Archives (zip, rar, 7z, tar…) cannot be uploaded. Upload the files themselves instead.', 'cliezoo' ) );
		}
		if ( null !== $kind && 'zip' !== $kind ) {
			throw ActionError::validation( __( 'Archives and programs cannot be uploaded.', 'cliezoo' ) );
		}
		if ( 1 === preg_match( '/<\?php|<\?=|<script\s+language\s*=\s*["\']?php/i', $head ) ) {
			throw ActionError::validation( __( 'This file contains code and cannot be uploaded.', 'cliezoo' ) );
		}
	}

	/**
	 * The refusal for a file holding code.
	 *
	 * @return ActionError
	 */
	private static function contains_code(): ActionError {
		return ActionError::validation( __( 'This file contains code and cannot be uploaded.', 'cliezoo' ) );
	}

	/**
	 * Validates a stored upload. Sanitises SVG in place.
	 *
	 * @param string $path Local path of the assembled file.
	 * @param string $name Original file name.
	 * @return array{mime: string, extension: string}
	 * @throws ActionError When the file is not allowed.
	 */
	public static function validate( string $path, string $name ): array {
		$extension = self::check_name( $name );
		$head      = (string) file_get_contents( $path, false, null, 0, 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file header check.
		self::check_head( $head, $extension );
		$mime = self::sniff( $path );
		if ( in_array( $mime, self::BLOCKED_MIME, true ) && 'svg' !== $extension ) {
			throw ActionError::validation( __( 'This file looks like a script and cannot be uploaded.', 'cliezoo' ) );
		}
		if ( ! self::mime_fits( $mime, $extension ) ) {
			throw ActionError::validation( __( 'The file content does not match its extension.', 'cliezoo' ) );
		}
		if ( 'svg' === $extension ) {
			self::sanitize_svg_file( $path );
			$mime = 'image/svg+xml';
		}
		if ( self::looks_like_php( $path ) ) {
			throw ActionError::validation( __( 'This file contains code and cannot be uploaded.', 'cliezoo' ) );
		}
		// A Word, Excel, OpenDocument… file is a ZIP inside: every name in it
		// is read, and code, macros or archives refuse it.
		if ( ArchiveInspector::is_zip( $head ) ) {
			ArchiveInspector::inspect_file( $path, $extension );
		}
		/**
		 * Virus-scan hook (e.g. ClamAV). Return false to reject.
		 *
		 * @param bool   $clean True when clean.
		 * @param string $path  File path.
		 * @param string $name  Original name.
		 */
		if ( ! apply_filters( 'cliezoo_file_scan', true, $path, $name ) ) {
			throw ActionError::validation( __( 'The file did not pass the security scan.', 'cliezoo' ) );
		}
		return array(
			'mime'      => $mime,
			'extension' => $extension,
		);
	}

	/**
	 * Detects the real MIME type.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function sniff( string $path ): string {
		if ( function_exists( 'finfo_open' ) ) {
			$finfo = finfo_open( FILEINFO_MIME_TYPE );
			if ( $finfo ) {
				$mime = (string) finfo_file( $finfo, $path );
				finfo_close( $finfo );
				return $mime;
			}
		}
		return 'application/octet-stream';
	}

	/**
	 * Detects PHP code in a file: any of the opening tags near the start
	 * (polyglot uploads), and `<?php` anywhere in it.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	private static function looks_like_php( string $path ): bool {
		$head = (string) file_get_contents( $path, false, null, 0, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file header check.
		if ( 1 === preg_match( '/<\?php|<\?=|<script\s+language\s*=\s*["\']?php/i', $head ) ) {
			return true;
		}
		// The whole file, a megabyte at a time; each piece overlaps the last
		// by a few bytes so a tag split between two is still found.
		$handle = fopen( LocalDriver::local( $path ), 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams a local upload; it may be gigabytes.
		if ( false === $handle ) {
			return true;
		}
		$carry = '';
		$found = false;
		while ( ! feof( $handle ) ) {
			$piece = fread( $handle, 1048576 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- See above.
			if ( false === $piece || '' === $piece ) {
				break;
			}
			if ( false !== stripos( $carry . $piece, '<?php' ) ) {
				$found = true;
				break;
			}
			$carry = substr( $piece, -4 );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
		return $found;
	}

	/**
	 * Sanitises an SVG file in place.
	 *
	 * @param string $path Path.
	 * @return void
	 * @throws ActionError When the SVG cannot be parsed.
	 */
	public static function sanitize_svg_file( string $path ): void {
		$clean = self::sanitize_svg( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		if ( null === $clean ) {
			throw ActionError::validation( __( 'The SVG file could not be read safely.', 'cliezoo' ) );
		}
		file_put_contents( $path, $clean ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Rewrites the sanitised upload in the private folder.
	}

	/**
	 * Allowlist SVG sanitiser: removes scripts, event handlers, foreign
	 * objects, external references and javascript: URLs.
	 *
	 * @param string $svg SVG markup.
	 * @return string|null Clean markup, or null when unparsable.
	 */
	public static function sanitize_svg( string $svg ): ?string {
		$elements   = array( 'svg', 'g', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'textpath', 'defs', 'lineargradient', 'radialgradient', 'stop', 'clippath', 'mask', 'pattern', 'title', 'desc', 'symbol', 'use', 'marker', 'filter', 'fegaussianblur', 'feoffset', 'feblend', 'fecolormatrix', 'femerge', 'femergenode', 'feflood', 'fecomposite', 'metadata' );
		$attributes = array( 'id', 'class', 'd', 'x', 'y', 'x1', 'x2', 'y1', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'width', 'height', 'viewbox', 'preserveaspectratio', 'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity', 'opacity', 'transform', 'points', 'offset', 'stop-color', 'stop-opacity', 'gradientunits', 'gradienttransform', 'spreadmethod', 'fx', 'fy', 'clip-path', 'clip-rule', 'mask', 'font-family', 'font-size', 'font-weight', 'font-style', 'text-anchor', 'dominant-baseline', 'letter-spacing', 'xmlns', 'xmlns:xlink', 'version', 'href', 'xlink:href', 'patternunits', 'patterncontentunits', 'markerwidth', 'markerheight', 'refx', 'refy', 'orient', 'stddeviation', 'dx', 'dy', 'in', 'in2', 'result', 'mode', 'values', 'type', 'operator', 'flood-color', 'flood-opacity', 'style', 'display', 'visibility', 'color' );
		if ( ! class_exists( '\DOMDocument' ) || '' === trim( $svg ) || str_contains( strtolower( $svg ), '<!entity' ) ) {
			return null;
		}
		$previous = libxml_use_internal_errors( true );
		$dom      = new \DOMDocument();
		$loaded   = $dom->loadXML( $svg, LIBXML_NONET | LIBXML_NOBLANKS );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded || ! $dom->documentElement || 'svg' !== strtolower( $dom->documentElement->localName ) ) {
			return null;
		}
		$remove = array();
		foreach ( $dom->getElementsByTagName( '*' ) as $node ) {
			if ( ! in_array( strtolower( $node->localName ), $elements, true ) ) {
				$remove[] = $node;
				continue;
			}
			$drop = array();
			foreach ( $node->attributes as $attribute ) {
				$name  = strtolower( $attribute->nodeName );
				$value = strtolower( preg_replace( '/[\s\x00-\x1f]+/', '', (string) $attribute->nodeValue ) );
				$bad   = ! in_array( $name, $attributes, true )
					|| str_starts_with( $name, 'on' )
					|| str_contains( $value, 'javascript:' )
					|| str_contains( $value, 'expression(' )
					|| ( in_array( $name, array( 'href', 'xlink:href' ), true ) && ! str_starts_with( $value, '#' ) )
					|| ( 'style' === $name && ( str_contains( $value, 'url(' ) || str_contains( $value, '@import' ) ) );
				if ( $bad ) {
					$drop[] = $attribute->nodeName;
				}
			}
			foreach ( $drop as $name ) {
				$node->removeAttribute( $name );
			}
		}
		foreach ( $remove as $node ) {
			if ( $node->parentNode ) {
				$node->parentNode->removeChild( $node );
			}
		}
		$out = $dom->saveXML( $dom->documentElement );
		return false === $out ? null : $out;
	}

	/**
	 * Safe display name: no paths, control characters or dangerous suffixes (§31.5).
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function display_name( string $name ): string {
		$name = wp_basename( str_replace( '\\', '/', $name ) );
		$name = (string) preg_replace( '/[\x00-\x1f\x7f]/u', '', $name );
		$name = trim( sanitize_text_field( $name ) );
		// "." and ".." are not names, they are places. Left alone they walk
		// into a stored path, a zip entry and a Content-Disposition.
		if ( '' === $name || '.' === $name || '..' === $name ) {
			$name = 'file';
		}
		return mb_substr( $name, 0, 200 );
	}
}
