<?php
/**
 * Reading a PDF somebody else made.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Read;

use Cliezoo\Pdf\PdfException;
use Cliezoo\Pdf\Writer\Name;
use Cliezoo\Pdf\Writer\Ref;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The engine's exceptions are caught by its callers and never printed as HTML (decision record 0002).

/**
 * Enough of a PDF to draw on it: the cross-reference data (tables, streams
 * and both at once), object streams, the trailer and the page tree.
 *
 * Content streams are never decoded; what is copied is copied as it was.
 * Only what is needed to find objects is decoded: Flate, with or without
 * PNG predictors, inflated a chunk at a time against a ceiling. A file whose
 * cross-reference data is wrong is read again by finding its objects
 * directly, which is what readers do and what half the PDFs in the world
 * need. An encrypted file is refused: it cannot be changed without its
 * password, and pretending otherwise would make a file nobody can open.
 */
final class Reader {

	/**
	 * The largest file read.
	 */
	public const MOST_BYTES = 64 * 1024 * 1024;

	/**
	 * Most bytes one stream decodes to.
	 */
	private const MOST_DECODED = 64 * 1024 * 1024;

	/**
	 * Most cross-reference sections followed.
	 */
	private const MOST_SECTIONS = 256;

	/**
	 * Most pages.
	 */
	private const MOST_PAGES = 5000;

	/**
	 * Highest object number.
	 */
	private const MOST_OBJECTS = 2000000;

	/**
	 * The file.
	 *
	 * @var string
	 */
	private string $data;

	/**
	 * Its parser.
	 *
	 * @var Parser
	 */
	private Parser $parser;

	/**
	 * Where each object is: [1, offset, generation], [2, object stream,
	 * index], or [0] for a free one.
	 *
	 * @var array<int, array<int, int>>
	 */
	private array $xref = array();

	/**
	 * Objects already read.
	 *
	 * @var array<int, mixed>
	 */
	private array $cache = array();

	/**
	 * Object streams already opened: the stream's number to the offsets of
	 * what it holds, and its decoded bytes.
	 *
	 * @var array<int, array{0: array<int, int>, 1: string, 2: int}>
	 */
	private array $packed = array();

	/**
	 * Objects being read, so one that refers to itself is caught.
	 *
	 * @var array<int, bool>
	 */
	private array $reading = array();

	/**
	 * Whether the cross-reference data was rebuilt from the objects.
	 *
	 * @var bool
	 */
	private bool $rebuilt = false;

	/**
	 * The newest trailer.
	 *
	 * @var Dict
	 */
	public Dict $trailer;

	/**
	 * Where the newest cross-reference section starts (0 when rebuilt).
	 *
	 * @var int
	 */
	public int $startxref = 0;

	/**
	 * Whether the newest section is a cross-reference stream, so an update
	 * is written the same way.
	 *
	 * @var bool
	 */
	public bool $xref_stream = false;

	/**
	 * The pages, once found.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private ?array $pages = null;

	/**
	 * Reads a file.
	 *
	 * @param string $data The PDF's bytes.
	 * @throws PdfException When it is not a PDF, is too large, cannot be read, or is encrypted.
	 */
	public function __construct( string $data ) {
		if ( strlen( $data ) > self::MOST_BYTES ) {
			throw new PdfException( 'The PDF is too large to read.' );
		}
		$head = strpos( substr( $data, 0, 1024 ), '%PDF-' );
		if ( false === $head ) {
			throw new PdfException( 'This is not a PDF.' );
		}
		$this->data    = $data;
		$this->parser  = new Parser( $data );
		$this->trailer = new Dict();

		try {
			$this->sections();
		} catch ( PdfException $damaged ) {
			unset( $damaged );
			$this->rebuild();
		}
		if ( ! $this->trailer->get( 'Root' ) instanceof Ref && ! $this->rebuilt ) {
			$this->rebuild();
		}
		if ( null !== $this->trailer->get( 'Encrypt' ) ) {
			throw new PdfException( 'The PDF is protected with a password, so it cannot be changed. Save a copy without the password and upload that.' );
		}
		if ( ! $this->get( $this->trailer->get( 'Root' ) ) instanceof Dict ) {
			throw new PdfException( 'The PDF has no catalog, so its pages cannot be found.' );
		}
	}

	/**
	 * The file as it was read.
	 *
	 * @return string
	 */
	public function bytes(): string {
		return $this->data;
	}

	/**
	 * One more than the highest object number in use.
	 *
	 * @return int
	 */
	public function size(): int {
		$size = $this->trailer->get( 'Size' );
		$most = $this->xref ? max( array_keys( $this->xref ) ) + 1 : 1;
		return max( is_int( $size ) ? $size : 0, $most );
	}

	/**
	 * A value with any reference followed.
	 *
	 * @param mixed $value A value, or a reference to one.
	 * @return mixed
	 */
	public function get( $value ) {
		$hops = 0;
		while ( $value instanceof Ref && $hops++ < 32 ) {
			$value = $this->object( $value->id );
		}
		return $value instanceof Ref ? null : $value;
	}

	/**
	 * A dictionary, whether it is one or is a stream's.
	 *
	 * @param mixed $value A value, or a reference to one.
	 * @return Dict|null
	 */
	public function dict( $value ): ?Dict {
		$value = $this->get( $value );
		if ( $value instanceof Stream ) {
			return $value->dict;
		}
		return $value instanceof Dict ? $value : null;
	}

	/**
	 * An object by number; null when it is not in the file.
	 *
	 * @param int $id Object number.
	 * @return mixed
	 * @throws PdfException When the object cannot be read.
	 */
	public function object( int $id ) {
		if ( array_key_exists( $id, $this->cache ) ) {
			return $this->cache[ $id ];
		}
		$where = $this->xref[ $id ] ?? array( 0 );
		if ( 0 === $where[0] || isset( $this->reading[ $id ] ) ) {
			return null;
		}
		$this->reading[ $id ] = true;
		try {
			$value = 1 === $where[0] ? $this->at( $where[1], $id ) : $this->packed_object( $where[1], $where[2], $id );
		} catch ( PdfException $wrong ) {
			if ( $this->rebuilt ) {
				throw $wrong;
			}
			// The table pointed at the wrong place; find the objects instead.
			unset( $this->reading[ $id ] );
			$this->rebuild();
			return $this->object( $id );
		} finally {
			unset( $this->reading[ $id ] );
		}
		$this->cache[ $id ] = $value;
		return $value;
	}

	/**
	 * A stream's bytes, decoded.
	 *
	 * @param Stream $stream The stream.
	 * @return string
	 * @throws PdfException When it uses a filter this does not read.
	 */
	public function data( Stream $stream ): string {
		$filters = $this->get( $stream->dict->get( 'Filter' ) );
		$params  = $this->get( $stream->dict->get( 'DecodeParms' ) );
		$filters = null === $filters ? array() : ( is_array( $filters ) ? $filters : array( $filters ) );
		$params  = is_array( $params ) ? $params : array( $params );
		$data    = $stream->raw;
		foreach ( array_values( $filters ) as $n => $filter ) {
			$filter = $this->get( $filter );
			$name   = $filter instanceof Name ? $filter->value() : '';
			if ( 'FlateDecode' !== $name && 'Fl' !== $name ) {
				throw new PdfException( sprintf( 'The PDF uses a compression (%s) this cannot read.', '' !== $name ? $name : '?' ) );
			}
			$data  = self::inflate( $data );
			$param = $this->dict( $params[ $n ] ?? null );
			if ( $param ) {
				$data = $this->predict( $data, $param );
			}
		}
		return $data;
	}

	/**
	 * The pages in order, each with what it inherits made its own.
	 *
	 * @return array<int, array<string, mixed>> ref (Ref), dict (Dict), box
	 *                                          ([x0, y0, x1, y1], what is shown),
	 *                                          media, rotate (0, 90, 180 or 270)
	 *                                          and resources (as inherited).
	 * @throws PdfException When there are no pages, or too many.
	 */
	public function pages(): array {
		if ( null !== $this->pages ) {
			return $this->pages;
		}
		$root  = $this->dict( $this->trailer->get( 'Root' ) );
		$top   = $root ? $root->get( 'Pages' ) : null;
		$found = array();
		if ( $top instanceof Ref ) {
			$this->walk( $top, array(), $found, array(), 0 );
		}
		if ( ! $found ) {
			throw new PdfException( 'The PDF has no pages.' );
		}
		$this->pages = $found;
		return $found;
	}

	/**
	 * Walks the page tree.
	 *
	 * @param Ref                              $node     This node.
	 * @param array<string, mixed>             $inherits What it inherits.
	 * @param array<int, array<string, mixed>> $found    Pages so far.
	 * @param array<int, bool>                 $seen     Nodes already walked.
	 * @param int                              $depth    How deep.
	 * @return void
	 * @throws PdfException When there are too many pages.
	 */
	private function walk( Ref $node, array $inherits, array &$found, array $seen, int $depth ): void {
		if ( isset( $seen[ $node->id ] ) || $depth > 64 ) {
			return;
		}
		$seen[ $node->id ] = true;
		$dict              = $this->dict( $node );
		if ( ! $dict ) {
			return;
		}
		foreach ( array( 'Resources', 'MediaBox', 'CropBox', 'Rotate' ) as $key ) {
			if ( null !== $dict->get( $key ) ) {
				$inherits[ $key ] = $dict->get( $key );
			}
		}
		$kids = $this->get( $dict->get( 'Kids' ) );
		if ( $dict->is( 'Type', 'Pages' ) || ( is_array( $kids ) && ! $dict->is( 'Type', 'Page' ) ) ) {
			foreach ( is_array( $kids ) ? $kids : array() as $kid ) {
				if ( $kid instanceof Ref ) {
					$this->walk( $kid, $inherits, $found, $seen, $depth + 1 );
				}
			}
			return;
		}
		if ( count( $found ) >= self::MOST_PAGES ) {
			throw new PdfException( 'The PDF has too many pages.' );
		}
		$media   = $this->box( $inherits['MediaBox'] ?? null ) ?? array( 0.0, 0.0, 612.0, 792.0 );
		$crop    = $this->box( $inherits['CropBox'] ?? null );
		$box     = $crop
			? array( max( $media[0], $crop[0] ), max( $media[1], $crop[1] ), min( $media[2], $crop[2] ), min( $media[3], $crop[3] ) )
			: $media;
		$box     = $box[2] - $box[0] < 1 || $box[3] - $box[1] < 1 ? $media : $box;
		$rotate  = $this->get( $inherits['Rotate'] ?? 0 );
		$rotate  = ( ( (int) ( is_numeric( $rotate ) ? $rotate : 0 ) % 360 ) + 360 ) % 360;
		$found[] = array(
			'ref'       => $node,
			'dict'      => $dict,
			'box'       => $box,
			'media'     => $media,
			'rotate'    => 0 === $rotate % 90 ? $rotate : 0,
			'resources' => $inherits['Resources'] ?? null,
		);
	}

	/**
	 * A rectangle, corners in order.
	 *
	 * @param mixed $value [x0 y0 x1 y1] or a reference to it.
	 * @return array<int, float>|null
	 */
	private function box( $value ): ?array {
		$value = $this->get( $value );
		if ( ! is_array( $value ) || 4 !== count( $value ) ) {
			return null;
		}
		$n = array();
		foreach ( $value as $one ) {
			$one = $this->get( $one );
			if ( ! is_int( $one ) && ! is_float( $one ) ) {
				return null;
			}
			$n[] = (float) $one;
		}
		return array( min( $n[0], $n[2] ), min( $n[1], $n[3] ), max( $n[0], $n[2] ), max( $n[1], $n[3] ) );
	}

	/**
	 * Reads the cross-reference sections, newest first.
	 *
	 * @return void
	 * @throws PdfException When they cannot be read.
	 */
	private function sections(): void {
		$tail = substr( $this->data, -2048 );
		$mark = strrpos( $tail, 'startxref' );
		if ( false === $mark ) {
			throw new PdfException( 'The PDF has no cross-reference data.' );
		}
		$at     = strlen( $this->data ) - strlen( $tail ) + $mark + 9;
		$offset = $this->parser->word( $at );
		if ( 1 !== preg_match( '/^\d+$/', $offset ) ) {
			throw new PdfException( 'The PDF has no cross-reference data.' );
		}
		$this->startxref = (int) $offset;

		$next  = $this->startxref;
		$seen  = array();
		$first = true;
		while ( null !== $next ) {
			if ( isset( $seen[ $next ] ) || count( $seen ) >= self::MOST_SECTIONS ) {
				break;
			}
			$seen[ $next ] = true;
			$trailer       = $this->section( $next, $first );
			if ( $first ) {
				$this->trailer = $trailer;
				$first         = false;
			}
			$prev = $this->get( $trailer->get( 'Prev' ) );
			$next = is_int( $prev ) && $prev >= 0 ? $prev : null;
		}
	}

	/**
	 * Reads one section: a table and its trailer, or a stream.
	 *
	 * @param int  $offset Where it starts.
	 * @param bool $newest Whether it is the newest.
	 * @return Dict Its trailer.
	 * @throws PdfException When it is not a cross-reference section.
	 */
	private function section( int $offset, bool $newest ): Dict {
		$at = $this->parser->skip( $offset );
		if ( 'xref' === substr( $this->data, $at, 4 ) ) {
			$at += 4;
			while ( true ) {
				$mark  = $at;
				$start = $this->parser->word( $at );
				if ( 'trailer' === $start ) {
					break;
				}
				$count = $this->parser->word( $at );
				if ( 1 !== preg_match( '/^\d+$/', $start ) || 1 !== preg_match( '/^\d+$/', $count ) || (int) $start + (int) $count > self::MOST_OBJECTS ) {
					throw new PdfException( sprintf( 'The PDF has a damaged cross-reference table at byte %d.', $mark ) );
				}
				for ( $n = 0; $n < (int) $count; $n++ ) {
					$where = $this->parser->word( $at );
					$gen   = $this->parser->word( $at );
					$kind  = $this->parser->word( $at );
					if ( 1 !== preg_match( '/^\d+$/', $where ) || 1 !== preg_match( '/^\d+$/', $gen ) || ( 'n' !== $kind && 'f' !== $kind ) ) {
						throw new PdfException( 'The PDF has a damaged cross-reference table.' );
					}
					$id = (int) $start + $n;
					if ( ! isset( $this->xref[ $id ] ) ) {
						$this->xref[ $id ] = 'n' === $kind && $id > 0 ? array( 1, (int) $where, (int) $gen ) : array( 0 );
					}
				}
			}
			$trailer = $this->parser->value( $at );
			if ( ! $trailer instanceof Dict ) {
				throw new PdfException( 'The PDF has a damaged trailer.' );
			}
			// A file written for old readers and new: the stream holds
			// what the table leaves out, and comes before older sections.
			$hybrid = $trailer->get( 'XRefStm' );
			if ( is_int( $hybrid ) ) {
				$this->section( $hybrid, false );
			}
			return $trailer;
		}

		$stream = $this->at( $offset, null );
		if ( ! $stream instanceof Stream || ! $stream->dict->is( 'Type', 'XRef' ) ) {
			throw new PdfException( 'The PDF has no cross-reference data where it says.' );
		}
		if ( $newest ) {
			$this->xref_stream = true;
		}
		$widths = $this->get( $stream->dict->get( 'W' ) );
		$size   = $this->get( $stream->dict->get( 'Size' ) );
		$index  = $this->get( $stream->dict->get( 'Index' ) );
		$index  = is_array( $index ) ? array_values( $index ) : array( 0, is_int( $size ) ? $size : 0 );
		if ( ! is_array( $widths ) || 3 !== count( $widths ) ) {
			throw new PdfException( 'The PDF has a damaged cross-reference stream.' );
		}
		$widths = array_map( static fn( $w ): int => max( 0, min( 8, (int) $w ) ), array_values( $widths ) );
		$row    = array_sum( $widths );
		$bytes  = $this->data( $stream );
		$at     = 0;
		$total  = strlen( $bytes );
		$pairs  = count( $index );
		for ( $i = 0; $i + 1 < $pairs; $i += 2 ) {
			$start = (int) $index[ $i ];
			$count = (int) $index[ $i + 1 ];
			if ( $start < 0 || $count < 0 || $start + $count > self::MOST_OBJECTS ) {
				throw new PdfException( 'The PDF has a damaged cross-reference stream.' );
			}
			for ( $n = 0; $n < $count && $at + $row <= $total; $n++ ) {
				$fields = array();
				$pos    = $at;
				foreach ( $widths as $w ) {
					$value = 0;
					for ( $b = 0; $b < $w; $b++ ) {
						$value = ( $value << 8 ) | ord( $bytes[ $pos++ ] );
					}
					$fields[] = $value;
				}
				$at += $row;
				// A missing type field means "in use at an offset".
				$type = 0 === $widths[0] ? 1 : $fields[0];
				$id   = $start + $n;
				if ( isset( $this->xref[ $id ] ) ) {
					continue;
				}
				if ( 1 === $type && $id > 0 ) {
					$this->xref[ $id ] = array( 1, $fields[1], $fields[2] );
				} elseif ( 2 === $type ) {
					$this->xref[ $id ] = array( 2, $fields[1], $fields[2] );
				} else {
					$this->xref[ $id ] = array( 0 );
				}
			}
		}
		return $stream->dict;
	}

	/**
	 * Finds every object by looking for "N G obj", when the cross-reference
	 * data cannot be trusted, and a trailer to go with them.
	 *
	 * @return void
	 * @throws PdfException When there is nothing to find.
	 */
	private function rebuild(): void {
		$this->rebuilt     = true;
		$this->xref        = array();
		$this->cache       = array();
		$this->packed      = array();
		$this->pages       = null;
		$this->startxref   = 0;
		$this->xref_stream = false;
		if ( ! preg_match_all( '/(?<![0-9])(\d{1,7})[\x00\t\n\f\r ]+(\d{1,5})[\x00\t\n\f\r ]+obj(?![A-Za-z])/', $this->data, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			throw new PdfException( 'The PDF is too damaged to read.' );
		}
		foreach ( $found as $one ) {
			// Later in the file is newer.
			$this->xref[ (int) $one[1][0] ] = array( 1, (int) $one[0][1], (int) $one[2][0] );
		}

		$trailer = null;
		$mark    = strpos( $this->data, 'trailer' );
		while ( false !== $mark ) {
			$offset = $mark + 7;
			$mark   = strpos( $this->data, 'trailer', $offset );
			try {
				$at    = $offset;
				$value = $this->parser->value( $at );
			} catch ( PdfException $not ) {
				unset( $not );
				continue;
			}
			if ( $value instanceof Dict && $value->get( 'Root' ) instanceof Ref ) {
				$trailer = $value;
			}
		}

		// What object streams hold, and a trailer from a cross-reference
		// stream or the catalog itself when there was none.
		foreach ( array_keys( $this->xref ) as $id ) {
			try {
				$value = $this->object( $id );
			} catch ( PdfException $skip ) {
				unset( $skip );
				continue;
			}
			$dict = $value instanceof Stream ? $value->dict : ( $value instanceof Dict ? $value : null );
			if ( ! $dict ) {
				continue;
			}
			if ( $value instanceof Stream && $dict->is( 'Type', 'ObjStm' ) ) {
				try {
					foreach ( array_keys( $this->open_packed( $id )[0] ) as $n => $inside ) {
						if ( ! isset( $this->xref[ $inside ] ) ) {
							$this->xref[ $inside ] = array( 2, $id, $n );
						}
					}
				} catch ( PdfException $skip ) {
					unset( $skip );
				}
			}
			if ( null === $trailer && $dict->is( 'Type', 'XRef' ) && $dict->get( 'Root' ) instanceof Ref ) {
				$trailer = $dict;
			}
		}
		if ( null === $trailer ) {
			foreach ( array_keys( $this->xref ) as $id ) {
				$value = $this->dict( new Ref( $id ) );
				if ( $value && $value->is( 'Type', 'Catalog' ) ) {
					$trailer = new Dict( array( 'Root' => new Ref( $id, 1 === $this->xref[ $id ][0] ? (int) $this->xref[ $id ][2] : 0 ) ) );
				}
			}
		}
		if ( null === $trailer ) {
			throw new PdfException( 'The PDF is too damaged to read.' );
		}
		$this->trailer = $trailer;
	}

	/**
	 * The object written at an offset.
	 *
	 * @param int      $offset Where "N G obj" starts.
	 * @param int|null $id     The number it should have, or null for any.
	 * @return mixed
	 * @throws PdfException When there is no such object there.
	 */
	private function at( int $offset, ?int $id ) {
		$at   = $offset;
		$num  = $this->parser->word( $at );
		$gen  = $this->parser->word( $at );
		$word = $this->parser->word( $at );
		if ( 1 !== preg_match( '/^\d+$/', $num ) || 1 !== preg_match( '/^\d+$/', $gen ) || 'obj' !== $word || ( null !== $id && (int) $num !== $id ) ) {
			throw new PdfException( sprintf( 'The PDF has no object %s where its table says.', null === $id ? '' : (string) $id ) );
		}
		$value = $this->parser->value( $at );
		$at    = $this->parser->skip( $at );
		if ( ! $value instanceof Dict || 'stream' !== substr( $this->data, $at, 6 ) ) {
			return $value;
		}

		$at += 6;
		if ( "\r\n" === substr( $this->data, $at, 2 ) ) {
			$at += 2;
		} elseif ( "\n" === ( $this->data[ $at ] ?? '' ) || "\r" === ( $this->data[ $at ] ?? '' ) ) {
			++$at;
		}
		$length = $value->get( 'Length' );
		if ( $length instanceof Ref ) {
			$length = (int) $num === $length->id ? null : $this->object( $length->id );
		}
		$length = is_int( $length ) && $length >= 0 ? $length : -1;
		$check  = $length >= 0 ? $this->parser->skip( $at + $length ) : -1;
		if ( $length < 0 || 'endstream' !== substr( $this->data, $check, 9 ) ) {
			// The length is wrong or not known: the stream runs to "endstream".
			$end = strpos( $this->data, 'endstream', $at );
			if ( false === $end ) {
				throw new PdfException( 'The PDF has a stream that never ends.' );
			}
			if ( "\n" === ( $this->data[ $end - 1 ] ?? '' ) ) {
				--$end;
				if ( "\r" === ( $this->data[ $end - 1 ] ?? '' ) ) {
					--$end;
				}
			} elseif ( "\r" === ( $this->data[ $end - 1 ] ?? '' ) ) {
				--$end;
			}
			$length = max( 0, $end - $at );
		}
		return new Stream( $value, (string) substr( $this->data, $at, $length ) );
	}

	/**
	 * An object kept in an object stream.
	 *
	 * @param int $holder The object stream's number.
	 * @param int $index  Its place in that stream.
	 * @param int $id     The number it should have.
	 * @return mixed
	 * @throws PdfException When it is not there.
	 */
	private function packed_object( int $holder, int $index, int $id ) {
		list( $offsets, $bytes, $first ) = $this->open_packed( $holder );
		if ( ! isset( $offsets[ $id ] ) ) {
			throw new PdfException( sprintf( 'The PDF has no object %d where its table says.', $id ) );
		}
		unset( $index );
		$at = $first + $offsets[ $id ];
		return ( new Parser( $bytes ) )->value( $at );
	}

	/**
	 * Opens an object stream.
	 *
	 * @param int $holder Its number.
	 * @return array{0: array<int, int>, 1: string, 2: int} Offsets by object number, bytes, where the objects start.
	 * @throws PdfException When it is not an object stream.
	 */
	private function open_packed( int $holder ): array {
		if ( isset( $this->packed[ $holder ] ) ) {
			return $this->packed[ $holder ];
		}
		$stream = $this->object( $holder );
		if ( ! $stream instanceof Stream || ! $stream->dict->is( 'Type', 'ObjStm' ) ) {
			throw new PdfException( 'The PDF has a damaged object stream.' );
		}
		$count = $this->get( $stream->dict->get( 'N' ) );
		$first = $this->get( $stream->dict->get( 'First' ) );
		if ( ! is_int( $count ) || ! is_int( $first ) || $count < 0 || $count > 100000 || $first < 0 ) {
			throw new PdfException( 'The PDF has a damaged object stream.' );
		}
		$bytes   = $this->data( $stream );
		$head    = new Parser( substr( $bytes, 0, $first ) );
		$at      = 0;
		$offsets = array();
		for ( $n = 0; $n < $count; $n++ ) {
			$num    = $head->word( $at );
			$offset = $head->word( $at );
			if ( 1 !== preg_match( '/^\d+$/', $num ) || 1 !== preg_match( '/^\d+$/', $offset ) ) {
				break;
			}
			$offsets[ (int) $num ] = (int) $offset;
		}
		$this->packed[ $holder ] = array( $offsets, $bytes, $first );
		return $this->packed[ $holder ];
	}

	/**
	 * Inflates zlib data a chunk at a time, up to the ceiling.
	 *
	 * @param string $data Compressed bytes.
	 * @return string
	 * @throws PdfException When it is damaged or too large.
	 */
	private static function inflate( string $data ): string {
		$context = inflate_init( ZLIB_ENCODING_DEFLATE );
		if ( false === $context ) {
			throw new PdfException( 'The PDF has a stream that cannot be read.' );
		}
		$out    = '';
		$length = strlen( $data );
		for ( $at = 0; $at < $length; $at += 65536 ) {
			$last  = $at + 65536 >= $length;
			$chunk = @inflate_add( $context, substr( $data, $at, 65536 ), $last ? ZLIB_FINISH : ZLIB_SYNC_FLUSH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Damage is reported below.
			if ( false === $chunk ) {
				// Many writers leave the end off; what came out so far stands.
				if ( '' !== $out ) {
					break;
				}
				throw new PdfException( 'The PDF has a damaged stream.' );
			}
			$out .= $chunk;
			if ( strlen( $out ) > self::MOST_DECODED ) {
				throw new PdfException( 'The PDF has a stream too large to read.' );
			}
		}
		return $out;
	}

	/**
	 * Undoes a PNG predictor.
	 *
	 * @param string $data   Inflated bytes.
	 * @param Dict   $params DecodeParms.
	 * @return string
	 * @throws PdfException When the predictor is not one this reads.
	 */
	private function predict( string $data, Dict $params ): string {
		$predictor = $this->get( $params->get( 'Predictor' ) );
		$predictor = is_int( $predictor ) ? $predictor : 1;
		if ( $predictor < 10 ) {
			if ( 1 === $predictor ) {
				return $data;
			}
			throw new PdfException( 'The PDF uses a predictor this cannot read.' );
		}
		$columns = $this->get( $params->get( 'Columns' ) );
		$colors  = $this->get( $params->get( 'Colors' ) );
		$bits    = $this->get( $params->get( 'BitsPerComponent' ) );
		$columns = is_int( $columns ) && $columns > 0 ? $columns : 1;
		$colors  = is_int( $colors ) && $colors > 0 ? $colors : 1;
		$bits    = is_int( $bits ) && $bits > 0 ? $bits : 8;
		$bpp     = max( 1, intdiv( $colors * $bits + 7, 8 ) );
		$width   = intdiv( $columns * $colors * $bits + 7, 8 );
		if ( $width > 1 << 20 ) {
			throw new PdfException( 'The PDF uses a predictor this cannot read.' );
		}
		$out   = '';
		$prior = str_repeat( "\0", $width );
		$total = strlen( $data );
		for ( $at = 0; $at + 1 + $width <= $total; $at += 1 + $width ) {
			$line  = self::unfilter( ord( $data[ $at ] ), substr( $data, $at + 1, $width ), $prior, $bpp );
			$out  .= $line;
			$prior = $line;
		}
		return $out;
	}

	/**
	 * Reverses one PNG row filter.
	 *
	 * @param int    $filter Filter type.
	 * @param string $line   Filtered bytes.
	 * @param string $prior  The row above, unfiltered.
	 * @param int    $bpp    Bytes per pixel.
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
		throw new PdfException( 'The PDF has a damaged cross-reference stream.' );
	}
}
