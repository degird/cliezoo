<?php
/**
 * JPEG and PNG pictures as image XObjects.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Image;

use Cliezoo\Pdf\PdfException;
use Cliezoo\Pdf\Writer\Name;
use Cliezoo\Pdf\Writer\Raw;
use Cliezoo\Pdf\Writer\Ref;
use Cliezoo\Pdf\Writer\Writer;

/**
 * A JPEG goes in as it is (DCTDecode). A PNG goes in as its own
 * compressed data with the PNG predictor when it can; with an alpha
 * channel, a transparent palette, or interlacing, it is decoded and its
 * transparency becomes a soft mask. Everything read is bounded: file
 * size, pixel count, decompressed size.
 */
final class Image {

	/**
	 * The largest file read.
	 */
	public const MOST_BYTES = 20 * 1024 * 1024;

	/**
	 * The most pixels an image may have.
	 */
	public const MOST_PIXELS = 25000000;

	/**
	 * The most pixels decoded in PHP (alpha, transparent palette, interlace).
	 */
	public const MOST_DECODED = 8000000;

	/**
	 * Width in pixels.
	 *
	 * @var int
	 */
	public int $width;

	/**
	 * Height in pixels.
	 *
	 * @var int
	 */
	public int $height;

	/**
	 * Stream data.
	 *
	 * @var string
	 */
	private string $data;

	/**
	 * Stream dictionary (without Length).
	 *
	 * @var array<string, mixed>
	 */
	private array $dict;

	/**
	 * Soft mask, Flate-compressed 8-bit alpha, or null.
	 *
	 * @var string|null
	 */
	private ?string $alpha = null;

	/**
	 * A fingerprint of the source, to write each picture once.
	 *
	 * @var string
	 */
	public string $hash;

	/**
	 * Constructor.
	 *
	 * @param int                  $width  Width.
	 * @param int                  $height Height.
	 * @param string               $data   Encoded data.
	 * @param array<string, mixed> $dict   Dictionary.
	 * @param string|null          $alpha  Compressed alpha.
	 * @param string               $hash   Fingerprint.
	 */
	private function __construct( int $width, int $height, string $data, array $dict, ?string $alpha, string $hash ) {
		$this->width  = $width;
		$this->height = $height;
		$this->data   = $data;
		$this->dict   = $dict;
		$this->alpha  = $alpha;
		$this->hash   = $hash;
	}

	/**
	 * A picture from a file.
	 *
	 * @param string $path Path.
	 * @return self
	 * @throws PdfException When it cannot be read.
	 */
	public static function from_file( string $path ): self {
		if ( ! is_file( $path ) || filesize( $path ) > self::MOST_BYTES ) {
			throw new PdfException( 'The picture cannot be read.' );
		}
		$bytes = file_get_contents( $path );
		if ( false === $bytes ) {
			throw new PdfException( 'The picture cannot be read.' );
		}
		return self::from_string( $bytes );
	}

	/**
	 * A picture from its bytes (JPEG or PNG).
	 *
	 * @param string $bytes Bytes.
	 * @return self
	 * @throws PdfException When it is not a supported picture.
	 */
	public static function from_string( string $bytes ): self {
		if ( strlen( $bytes ) > self::MOST_BYTES ) {
			throw new PdfException( 'The picture is too large.' );
		}
		if ( 0 === strncmp( $bytes, "\xFF\xD8", 2 ) ) {
			return self::jpeg( $bytes );
		}
		if ( 0 === strncmp( $bytes, "\x89PNG\r\n\x1A\n", 8 ) ) {
			return self::png( $bytes );
		}
		throw new PdfException( 'Only JPEG and PNG pictures can be used.' );
	}

	/**
	 * Writes the image XObject.
	 *
	 * @param Writer $writer Writer.
	 * @return Ref
	 */
	public function write( Writer $writer ): Ref {
		$dict = $this->dict + array(
			'Type'    => new Name( 'XObject' ),
			'Subtype' => new Name( 'Image' ),
			'Width'   => $this->width,
			'Height'  => $this->height,
		);
		if ( null !== $this->alpha ) {
			$dict['SMask'] = $writer->stream(
				$this->alpha,
				array(
					'Type'             => new Name( 'XObject' ),
					'Subtype'          => new Name( 'Image' ),
					'Width'            => $this->width,
					'Height'           => $this->height,
					'ColorSpace'       => new Name( 'DeviceGray' ),
					'BitsPerComponent' => 8,
					'Filter'           => new Name( 'FlateDecode' ),
				),
				null,
				true
			);
		}
		return $writer->stream( $this->data, $dict, null, true );
	}

	/**
	 * Checks a size.
	 *
	 * @param int $width  Width.
	 * @param int $height Height.
	 * @param int $most   Most pixels.
	 * @return void
	 * @throws PdfException When it is empty or too large.
	 */
	private static function check_size( int $width, int $height, int $most ): void {
		if ( $width < 1 || $height < 1 || $width > 30000 || $height > 30000 || $width * $height > $most ) {
			throw new PdfException( 'The picture is empty or too large.' );
		}
	}

	/**
	 * A JPEG, read for its size and colour components.
	 *
	 * @param string $bytes Bytes.
	 * @return self
	 * @throws PdfException When it is not a usable JPEG.
	 */
	private static function jpeg( string $bytes ): self {
		$at     = 2;
		$length = strlen( $bytes );
		$adobe  = false;
		while ( $at + 4 <= $length ) {
			if ( "\xFF" !== $bytes[ $at ] ) {
				throw new PdfException( 'The JPEG is damaged.' );
			}
			$marker = ord( $bytes[ $at + 1 ] );
			if ( 0xFF === $marker ) {
				++$at;
				continue;
			}
			if ( 0xD8 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) || 0x01 === $marker ) {
				$at += 2;
				continue;
			}
			$size = unpack( 'n', substr( $bytes, $at + 2, 2 ) )[1];
			if ( $size < 2 || $at + 2 + $size > $length ) {
				break;
			}
			if ( 0xEE === $marker && 'Adobe' === substr( $bytes, $at + 4, 5 ) ) {
				$adobe = true;
			}
			// Start of frame (not DHT 0xC4, JPG 0xC8, DAC 0xCC).
			if ( $marker >= 0xC0 && $marker <= 0xCF && ! in_array( $marker, array( 0xC4, 0xC8, 0xCC ), true ) ) {
				if ( $size < 8 ) {
					break;
				}
				$info       = unpack( 'Cbits/nheight/nwidth/Ccomponents', substr( $bytes, $at + 4, 6 ) );
				$components = (int) $info['components'];
				self::check_size( (int) $info['width'], (int) $info['height'], self::MOST_PIXELS );
				if ( 8 !== (int) $info['bits'] || ! in_array( $components, array( 1, 3, 4 ), true ) ) {
					throw new PdfException( 'This kind of JPEG cannot be used.' );
				}
				if ( ! in_array( $marker, array( 0xC0, 0xC1, 0xC2 ), true ) ) {
					throw new PdfException( 'This kind of JPEG cannot be used.' );
				}
				$dict = array(
					'ColorSpace'       => new Name( 1 === $components ? 'DeviceGray' : ( 3 === $components ? 'DeviceRGB' : 'DeviceCMYK' ) ),
					'BitsPerComponent' => 8,
					'Filter'           => new Name( 'DCTDecode' ),
				);
				if ( 4 === $components && $adobe ) {
					// Adobe writes CMYK JPEGs inverted.
					$dict['Decode'] = array( 1, 0, 1, 0, 1, 0, 1, 0 );
				}
				return new self( (int) $info['width'], (int) $info['height'], $bytes, $dict, null, sha1( $bytes ) );
			}
			$at += 2 + $size;
		}
		throw new PdfException( 'The JPEG is damaged.' );
	}

	/**
	 * A PNG.
	 *
	 * @param string $bytes Bytes.
	 * @return self
	 * @throws PdfException When it is not a usable PNG.
	 */
	private static function png( string $bytes ): self {
		$at      = 8;
		$length  = strlen( $bytes );
		$header  = null;
		$palette = '';
		$trns    = null;
		$idat    = '';
		while ( $at + 8 <= $length ) {
			$size = unpack( 'N', substr( $bytes, $at, 4 ) )[1];
			$type = substr( $bytes, $at + 4, 4 );
			if ( $size > $length - $at - 12 ) {
				throw new PdfException( 'The PNG is damaged.' );
			}
			$chunk = substr( $bytes, $at + 8, $size );
			if ( 'IHDR' === $type && 13 === $size ) {
				$header = unpack( 'Nwidth/Nheight/Cdepth/Ccolor/Ccompression/Cfilter/Cinterlace', $chunk );
			} elseif ( 'PLTE' === $type ) {
				$palette = $chunk;
			} elseif ( 'tRNS' === $type ) {
				$trns = $chunk;
			} elseif ( 'IDAT' === $type ) {
				$idat .= $chunk;
			} elseif ( 'IEND' === $type ) {
				break;
			}
			$at += 12 + $size;
		}
		if ( ! $header || '' === $idat ) {
			throw new PdfException( 'The PNG is damaged.' );
		}
		$width     = (int) $header['width'];
		$height    = (int) $header['height'];
		$depth     = (int) $header['depth'];
		$color     = (int) $header['color'];
		$interlace = (int) $header['interlace'];
		self::check_size( $width, $height, self::MOST_PIXELS );
		$valid = array(
			0 => array( 1, 2, 4, 8, 16 ),
			2 => array( 8, 16 ),
			3 => array( 1, 2, 4, 8 ),
			4 => array( 8, 16 ),
			6 => array( 8, 16 ),
		);
		if ( ! isset( $valid[ $color ] ) || ! in_array( $depth, $valid[ $color ], true ) || 0 !== (int) $header['compression'] || 0 !== (int) $header['filter'] || $interlace > 1 ) {
			throw new PdfException( 'The PNG is damaged.' );
		}
		if ( 3 === $color && ( '' === $palette || strlen( $palette ) % 3 || strlen( $palette ) > 768 ) ) {
			throw new PdfException( 'The PNG is damaged.' );
		}
		$channels = array(
			0 => 1,
			2 => 3,
			3 => 1,
			4 => 2,
			6 => 4,
		)[ $color ];
		$space    = match ( $color ) {
			0, 4 => new Name( 'DeviceGray' ),
			3 => array( new Name( 'Indexed' ), new Name( 'DeviceRGB' ), intdiv( strlen( $palette ), 3 ) - 1, new Raw( '<' . bin2hex( $palette ) . '>' ) ),
			default => new Name( 'DeviceRGB' ),
		};
		$hash = sha1( $bytes );

		$simple = 0 === $interlace && $color < 4 && ! ( 3 === $color && null !== $trns );
		if ( $simple ) {
			// Passed through, but checked: the data must inflate to exactly
			// its rows (streamed, so a large picture is never held decoded).
			self::check_inflates( $idat, $height * ( 1 + intdiv( $width * $depth * $channels + 7, 8 ) ) );
			$dict = array(
				'ColorSpace'       => $space,
				'BitsPerComponent' => $depth,
				'Filter'           => new Name( 'FlateDecode' ),
				'DecodeParms'      => array(
					'Predictor'        => 15,
					'Colors'           => $channels,
					'BitsPerComponent' => $depth,
					'Columns'          => $width,
				),
			);
			if ( null !== $trns && ( 0 === $color || 2 === $color ) && strlen( $trns ) >= 2 * $channels ) {
				// One transparent colour: a colour key mask.
				$mask = array();
				foreach ( array_values( unpack( 'n' . $channels, $trns ) ) as $sample ) {
					$value  = $sample & ( ( 1 << $depth ) - 1 );
					$mask[] = $value;
					$mask[] = $value;
				}
				$dict['Mask'] = $mask;
			}
			return new self( $width, $height, $idat, $dict, null, $hash );
		}

		// Decoded: 8 bits per sample out, alpha to a soft mask.
		self::check_size( $width, $height, self::MOST_DECODED );
		$rows  = self::decode( $idat, $width, $height, $depth, $channels, 1 === $interlace, 3 === $color );
		$alpha = '';
		$data  = '';
		$table = null;
		if ( 3 === $color && null !== $trns ) {
			$table = array_values( (array) unpack( 'C*', $trns ) );
		}
		foreach ( $rows as $row ) {
			if ( 4 === $color || 6 === $color ) {
				$step       = $channels;
				$len        = strlen( $row );
				$color_part = '';
				$alpha_part = '';
				for ( $i = 0; $i < $len; $i += $step ) {
					$color_part .= substr( $row, $i, $step - 1 );
					$alpha_part .= $row[ $i + $step - 1 ];
				}
				$data  .= $color_part;
				$alpha .= $alpha_part;
			} elseif ( null !== $table ) {
				$data .= $row;
				$len   = strlen( $row );
				for ( $i = 0; $i < $len; $i++ ) {
					$alpha .= chr( $table[ ord( $row[ $i ] ) ] ?? 255 );
				}
			} else {
				$data .= $row;
			}
		}
		$dict   = array(
			'ColorSpace'       => $space,
			'BitsPerComponent' => 8,
			'Filter'           => new Name( 'FlateDecode' ),
		);
		$packed = gzcompress( $data, 6 );
		$mask   = '' === $alpha ? null : gzcompress( $alpha, 6 );
		if ( false === $packed || false === $mask ) {
			throw new PdfException( 'The picture could not be compressed.' );
		}
		return new self( $width, $height, $packed, $dict, $mask, $hash );
	}

	/**
	 * Decodes PNG data to rows of 8-bit samples (one byte per palette
	 * index or grey level; 16-bit samples keep their high byte).
	 *
	 * @param string $idat      Compressed data.
	 * @param int    $width     Width.
	 * @param int    $height    Height.
	 * @param int    $depth     Bits per sample.
	 * @param int    $channels  Samples per pixel.
	 * @param bool   $interlace Adam7.
	 * @param bool   $indexed   Palette indexes (kept, not scaled to 8 bits).
	 * @return array<int, string>
	 * @throws PdfException When the data is damaged.
	 */
	private static function decode( string $idat, int $width, int $height, int $depth, int $channels, bool $interlace, bool $indexed ): array {
		$passes   = $interlace
			? array( array( 0, 0, 8, 8 ), array( 4, 0, 8, 8 ), array( 0, 4, 4, 8 ), array( 2, 0, 4, 4 ), array( 0, 2, 2, 4 ), array( 1, 0, 2, 2 ), array( 0, 1, 1, 2 ) )
			: array( array( 0, 0, 1, 1 ) );
		$bits     = $depth * $channels;
		$expected = 0;
		foreach ( $passes as $pass ) {
			$w = $width > $pass[0] ? intdiv( $width - $pass[0] + $pass[2] - 1, $pass[2] ) : 0;
			$h = $height > $pass[1] ? intdiv( $height - $pass[1] + $pass[3] - 1, $pass[3] ) : 0;
			if ( $w && $h ) {
				$expected += $h * ( 1 + intdiv( $w * $bits + 7, 8 ) );
			}
		}
		$raw = @gzuncompress( $idat, $expected + 1024 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A damaged stream is reported below.
		if ( false === $raw || strlen( $raw ) < $expected ) {
			throw new PdfException( 'The PNG is damaged.' );
		}
		$sample_bytes = $depth > 8 ? 2 : 1;
		$pixel_out    = $channels;
		$image        = array_fill( 0, $height, str_repeat( "\0", $width * $pixel_out ) );
		$at           = 0;
		$bpp          = max( 1, intdiv( $bits, 8 ) );
		$max          = ( 1 << min( 8, $depth ) ) - 1;
		foreach ( $passes as $pass ) {
			$w = $width > $pass[0] ? intdiv( $width - $pass[0] + $pass[2] - 1, $pass[2] ) : 0;
			$h = $height > $pass[1] ? intdiv( $height - $pass[1] + $pass[3] - 1, $pass[3] ) : 0;
			if ( ! $w || ! $h ) {
				continue;
			}
			$stride = intdiv( $w * $bits + 7, 8 );
			$prior  = str_repeat( "\0", $stride );
			for ( $y = 0; $y < $h; $y++ ) {
				$filter = ord( $raw[ $at ] );
				$line   = self::unfilter( $filter, substr( $raw, $at + 1, $stride ), $prior, $bpp );
				$at    += 1 + $stride;
				$prior  = $line;
				$row_y  = $pass[1] + $y * $pass[3];
				$target = &$image[ $row_y ];
				for ( $x = 0; $x < $w; $x++ ) {
					$col = $pass[0] + $x * $pass[2];
					for ( $c = 0; $c < $channels; $c++ ) {
						if ( $depth >= 8 ) {
							$value = ord( $line[ ( $x * $channels + $c ) * $sample_bytes ] );
						} else {
							$bit   = ( $x * $channels + $c ) * $depth;
							$value = ( ord( $line[ $bit >> 3 ] ) >> ( 8 - $depth - ( $bit & 7 ) ) ) & $max;
							if ( ! $indexed ) {
								$value = intdiv( $value * 255, $max );
							}
						}
						$target[ $col * $pixel_out + $c ] = chr( $value );
					}
				}
				unset( $target );
			}
		}
		return $image;
	}

	/**
	 * Checks that zlib data inflates to exactly $expected bytes, a chunk at
	 * a time.
	 *
	 * @param string $data     Compressed data.
	 * @param int    $expected Bytes it must hold.
	 * @return void
	 * @throws PdfException When it is damaged or the wrong size.
	 */
	private static function check_inflates( string $data, int $expected ): void {
		$context = inflate_init( ZLIB_ENCODING_DEFLATE );
		if ( false === $context ) {
			throw new PdfException( 'The PNG could not be read.' );
		}
		$total  = 0;
		$length = strlen( $data );
		for ( $at = 0; $at < $length; $at += 65536 ) {
			$last = $at + 65536 >= $length;
			$out  = @inflate_add( $context, substr( $data, $at, 65536 ), $last ? ZLIB_FINISH : ZLIB_SYNC_FLUSH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Damage is reported below.
			if ( false === $out ) {
				throw new PdfException( 'The PNG is damaged.' );
			}
			$total += strlen( $out );
			if ( $total > $expected ) {
				break;
			}
		}
		if ( $total !== $expected || ZLIB_STREAM_END !== inflate_get_status( $context ) ) {
			throw new PdfException( 'The PNG is damaged.' );
		}
	}

	/**
	 * Reverses a PNG row filter.
	 *
	 * @param int    $filter Filter type.
	 * @param string $line   Filtered bytes.
	 * @param string $prior  The row above (unfiltered).
	 * @param int    $bpp    Bytes per pixel (at least 1).
	 * @return string
	 * @throws PdfException When the filter is unknown.
	 */
	private static function unfilter( int $filter, string $line, string $prior, int $bpp ): string {
		$n = strlen( $line );
		switch ( $filter ) {
			case 0:
				return $line;
			case 1:
				for ( $i = $bpp; $i < $n; $i++ ) {
					$line[ $i ] = chr( ( ord( $line[ $i ] ) + ord( $line[ $i - $bpp ] ) ) & 0xFF );
				}
				return $line;
			case 2:
				for ( $i = 0; $i < $n; $i++ ) {
					$line[ $i ] = chr( ( ord( $line[ $i ] ) + ord( $prior[ $i ] ) ) & 0xFF );
				}
				return $line;
			case 3:
				for ( $i = 0; $i < $n; $i++ ) {
					$left       = $i >= $bpp ? ord( $line[ $i - $bpp ] ) : 0;
					$line[ $i ] = chr( ( ord( $line[ $i ] ) + ( ( $left + ord( $prior[ $i ] ) ) >> 1 ) ) & 0xFF );
				}
				return $line;
			case 4:
				for ( $i = 0; $i < $n; $i++ ) {
					$a          = $i >= $bpp ? ord( $line[ $i - $bpp ] ) : 0;
					$b          = ord( $prior[ $i ] );
					$c          = $i >= $bpp ? ord( $prior[ $i - $bpp ] ) : 0;
					$p          = $a + $b - $c;
					$pa         = abs( $p - $a );
					$pb         = abs( $p - $b );
					$pc         = abs( $p - $c );
					$pr         = ( $pa <= $pb && $pa <= $pc ) ? $a : ( $pb <= $pc ? $b : $c );
					$line[ $i ] = chr( ( ord( $line[ $i ] ) + $pr ) & 0xFF );
				}
				return $line;
		}
		throw new PdfException( 'The PNG is damaged.' );
	}
}
