<?php
/**
 * Indirect objects, streams, the cross-reference table and the trailer.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Writer;

use Cliezoo\Pdf\PdfException;

/**
 * Objects are numbered as they are reserved and written once. The file is
 * PDF 1.7 with a classic cross-reference table, so a signature's byte
 * ranges can be worked out over the finished bytes.
 */
final class Writer {

	/**
	 * The most objects one file holds.
	 */
	private const MOST_OBJECTS = 2000000;

	/**
	 * Object bodies, by number.
	 *
	 * @var array<int, string>
	 */
	private array $objects = array();

	/**
	 * The next number.
	 *
	 * @var int
	 */
	private int $next = 1;

	/**
	 * Whether streams are compressed.
	 *
	 * @var bool
	 */
	private bool $compress;

	/**
	 * Constructor.
	 *
	 * @param bool $compress Compress streams (Flate).
	 */
	public function __construct( bool $compress = true ) {
		$this->compress = $compress && function_exists( 'gzcompress' );
	}

	/**
	 * Reserves an object number to write later.
	 *
	 * @return Ref
	 * @throws PdfException When the file would hold too many objects.
	 */
	public function reserve(): Ref {
		if ( $this->next > self::MOST_OBJECTS ) {
			throw new PdfException( 'The document has too many objects.' );
		}
		return new Ref( $this->next++ );
	}

	/**
	 * Writes an object.
	 *
	 * @param mixed    $value Its value.
	 * @param Ref|null $ref   A reserved number, or a new one.
	 * @return Ref
	 */
	public function add( $value, ?Ref $ref = null ): Ref {
		$ref                       = $ref ?? $this->reserve();
		$this->objects[ $ref->id ] = Value::write( $value );
		return $ref;
	}

	/**
	 * Writes a stream.
	 *
	 * @param string               $data  Its bytes.
	 * @param array<string, mixed> $dict  Its dictionary (without Length).
	 * @param Ref|null             $ref   A reserved number, or a new one.
	 * @param bool                 $raw   Whether the bytes are already encoded (an image's own filter).
	 * @return Ref
	 */
	public function stream( string $data, array $dict = array(), ?Ref $ref = null, bool $raw = false ): Ref {
		if ( ! $raw && $this->compress && strlen( $data ) > 64 ) {
			$packed = gzcompress( $data, 6 );
			if ( false !== $packed && strlen( $packed ) < strlen( $data ) ) {
				$data           = $packed;
				$dict['Filter'] = new Name( 'FlateDecode' );
			}
		}
		$dict['Length']            = strlen( $data );
		$ref                       = $ref ?? $this->reserve();
		$this->objects[ $ref->id ] = Value::write( $dict ) . "\nstream\n" . $data . "\nendstream";
		return $ref;
	}

	/**
	 * The finished file.
	 *
	 * @param Ref      $root    The catalog.
	 * @param Ref|null $info    The information dictionary.
	 * @param string   $id      The file identifier (16 bytes).
	 * @return string
	 * @throws PdfException When an object was reserved and never written.
	 */
	public function output( Ref $root, ?Ref $info, string $id ): string {
		$out     = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array();
		for ( $n = 1; $n < $this->next; $n++ ) {
			if ( ! isset( $this->objects[ $n ] ) ) {
				throw new PdfException( 'An object was reserved and never written.' );
			}
			$offsets[ $n ] = strlen( $out );
			$out          .= $n . " 0 obj\n" . $this->objects[ $n ] . "\nendobj\n";
		}
		$xref = strlen( $out );
		$out .= "xref\n0 " . $this->next . "\n0000000000 65535 f \n";
		for ( $n = 1; $n < $this->next; $n++ ) {
			$out .= sprintf( "%010d 00000 n \n", $offsets[ $n ] );
		}
		$hex     = strtoupper( bin2hex( $id ) );
		$trailer = array(
			'Size' => $this->next,
			'Root' => $root,
			'ID'   => array( new Raw( '<' . $hex . '>' ), new Raw( '<' . $hex . '>' ) ),
		);
		if ( $info ) {
			$trailer['Info'] = $info;
		}
		return $out . 'trailer' . "\n" . Value::write( $trailer ) . "\nstartxref\n" . $xref . "\n%%EOF\n";
	}
}
