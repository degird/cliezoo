<?php
/**
 * Reads big-endian numbers out of a font file, never past its end.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Font;

use Cliezoo\Pdf\PdfException;

/**
 * Every read is bounds-checked: a truncated or hostile font throws rather
 * than reading garbage or looping. Offsets are absolute in the file.
 */
final class Reader {

	/**
	 * The bytes.
	 *
	 * @var string
	 */
	private string $data;

	/**
	 * Their length.
	 *
	 * @var int
	 */
	private int $length;

	/**
	 * Constructor.
	 *
	 * @param string $data The font file's bytes.
	 */
	public function __construct( string $data ) {
		$this->data   = $data;
		$this->length = strlen( $data );
	}

	/**
	 * The whole file.
	 *
	 * @return string
	 */
	public function data(): string {
		return $this->data;
	}

	/**
	 * Its length.
	 *
	 * @return int
	 */
	public function length(): int {
		return $this->length;
	}

	/**
	 * Throws unless [offset, offset + size) is inside the file.
	 *
	 * @param int $offset Offset.
	 * @param int $size   Bytes.
	 * @return void
	 * @throws PdfException When it is not.
	 */
	public function check( int $offset, int $size ): void {
		if ( $offset < 0 || $size < 0 || $offset + $size > $this->length ) {
			throw new PdfException( 'The font file is damaged: a read ran past its end.' );
		}
	}

	/**
	 * Some bytes.
	 *
	 * @param int $offset Offset.
	 * @param int $size   Bytes.
	 * @return string
	 */
	public function bytes( int $offset, int $size ): string {
		$this->check( $offset, $size );
		return substr( $this->data, $offset, $size );
	}

	/**
	 * An unsigned byte.
	 *
	 * @param int $offset Offset.
	 * @return int
	 */
	public function u8( int $offset ): int {
		$this->check( $offset, 1 );
		return ord( $this->data[ $offset ] );
	}

	/**
	 * An unsigned 16-bit number.
	 *
	 * @param int $offset Offset.
	 * @return int
	 */
	public function u16( int $offset ): int {
		$this->check( $offset, 2 );
		return ( ord( $this->data[ $offset ] ) << 8 ) | ord( $this->data[ $offset + 1 ] );
	}

	/**
	 * A signed 16-bit number.
	 *
	 * @param int $offset Offset.
	 * @return int
	 */
	public function i16( int $offset ): int {
		$value = $this->u16( $offset );
		return $value >= 0x8000 ? $value - 0x10000 : $value;
	}

	/**
	 * An unsigned 32-bit number.
	 *
	 * @param int $offset Offset.
	 * @return int
	 */
	public function u32( int $offset ): int {
		$this->check( $offset, 4 );
		return ( ord( $this->data[ $offset ] ) << 24 ) | ( ord( $this->data[ $offset + 1 ] ) << 16 ) | ( ord( $this->data[ $offset + 2 ] ) << 8 ) | ord( $this->data[ $offset + 3 ] );
	}

	/**
	 * A 16.16 fixed-point number.
	 *
	 * @param int $offset Offset.
	 * @return float
	 */
	public function fixed( int $offset ): float {
		$value = $this->u32( $offset );
		if ( $value >= 0x80000000 ) {
			$value -= 0x100000000;
		}
		return $value / 65536;
	}

	/**
	 * A list of unsigned 16-bit numbers.
	 *
	 * @param int $offset Offset.
	 * @param int $count  How many.
	 * @return array<int, int>
	 */
	public function u16s( int $offset, int $count ): array {
		if ( $count <= 0 ) {
			return array();
		}
		$this->check( $offset, $count * 2 );
		return array_values( (array) unpack( 'n' . $count, $this->data, $offset ) );
	}
}
