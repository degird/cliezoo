<?php
/**
 * Adding to a PDF without touching what is in it.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Read;

use Cliezoo\Pdf\PdfException;
use Cliezoo\Pdf\Sign\Signer;
use Cliezoo\Pdf\Writer\Name;
use Cliezoo\Pdf\Writer\Raw;
use Cliezoo\Pdf\Writer\Ref;
use Cliezoo\Pdf\Writer\Text;
use Cliezoo\Pdf\Writer\Value;

/**
 * An incremental update: the original bytes, then new and changed objects,
 * then a cross-reference section that points back at the original's.
 *
 * Nothing already in the file changes, so its text stays selectable, a
 * signature already on it stays valid, and what was added can be told
 * apart from what was there. Drawing on a page is done with the engine's
 * own pages: the overlay is made as a PDF of its own, read back, and its
 * page goes onto the original's as a form.
 */
final class Update {

	/**
	 * Most objects one update copies in.
	 */
	private const MOST_IMPORTED = 200000;

	/**
	 * The file being added to.
	 *
	 * @var Reader
	 */
	private Reader $pdf;

	/**
	 * The next free object number.
	 *
	 * @var int
	 */
	private int $next;

	/**
	 * Objects to write: number to [generation, body].
	 *
	 * @var array<int, array{0: int, 1: string}>
	 */
	private array $objects = array();

	/**
	 * Objects copied in already: "reader:number" to the new reference.
	 *
	 * @var array<string, Ref>
	 */
	private array $imported = array();

	/**
	 * Pages changed so far: page index to its new dictionary.
	 *
	 * @var array<int, Dict>
	 */
	private array $edited = array();

	/**
	 * Pages added at the end.
	 *
	 * @var array<int, Ref>
	 */
	private array $added = array();

	/**
	 * Begins an update.
	 *
	 * @param Reader $pdf The file to add to.
	 */
	public function __construct( Reader $pdf ) {
		$this->pdf  = $pdf;
		$this->next = $pdf->size();
	}

	/**
	 * Writes the overlay's page onto one of the file's pages.
	 *
	 * The overlay's page is the page as it is seen (turned the way the
	 * reader shows it, cropped to what shows), so a box placed on the
	 * screen lands where it was placed whatever the page's rotation or
	 * crop.
	 *
	 * @param int    $index   Which page, from 0.
	 * @param Reader $overlay A PDF made for the purpose.
	 * @param int    $from    Which of its pages.
	 * @return void
	 * @throws PdfException When either page is not there.
	 */
	public function stamp( int $index, Reader $overlay, int $from = 0 ): void {
		$pages  = $this->pdf->pages();
		$theirs = $overlay->pages();
		if ( ! isset( $pages[ $index ] ) || ! isset( $theirs[ $from ] ) ) {
			throw new PdfException( 'There is no such page.' );
		}
		$page = $pages[ $index ];
		$over = $theirs[ $from ];

		// The overlay's drawing, as a form with its own resources.
		$body = '';
		foreach ( $this->contents( $overlay, $over['dict']->get( 'Contents' ) ) as $stream ) {
			$body .= $overlay->data( $stream ) . "\n";
		}
		$ow        = $over['box'][2] - $over['box'][0];
		$oh        = $over['box'][3] - $over['box'][1];
		$resources = $this->import( $overlay, $overlay->get( $over['resources'] ) ?? new Dict() );
		$form      = $this->stream(
			$body,
			array(
				'Type'      => new Name( 'XObject' ),
				'Subtype'   => new Name( 'Form' ),
				'BBox'      => $over['box'],
				'Resources' => $resources,
			)
		);

		// Where it goes: the page as seen, back into the page's own space.
		list( $x0, $y0, $x1, $y1 ) = $page['box'];
		$turned                    = 90 === $page['rotate'] || 270 === $page['rotate'];
		$sx                        = ( $turned ? $y1 - $y0 : $x1 - $x0 ) / max( 1.0, $ow );
		$sy                        = ( $turned ? $x1 - $x0 : $y1 - $y0 ) / max( 1.0, $oh );
		switch ( $page['rotate'] ) {
			case 90:
				$m = array( 0, 1, -1, 0, $x1, $y0 );
				break;
			case 180:
				$m = array( -1, 0, 0, -1, $x1, $y1 );
				break;
			case 270:
				$m = array( 0, -1, 1, 0, $x0, $y1 );
				break;
			default:
				$m = array( 1, 0, 0, 1, $x0, $y0 );
		}
		$matrix = array( $m[0] * $sx, $m[1] * $sx, $m[2] * $sy, $m[3] * $sy, $m[4], $m[5] );
		// The overlay's own origin, when its box does not start at nought.
		$matrix[4] -= $matrix[0] * $over['box'][0] + $matrix[2] * $over['box'][1];
		$matrix[5] -= $matrix[1] * $over['box'][0] + $matrix[3] * $over['box'][1];

		$dict = $this->editable( $index );
		$res  = $this->own( $dict->get( 'Resources' ) );
		$xobj = $this->own( $res->get( 'XObject' ) );
		$name = 'CzStamp' . count( $xobj->items );
		while ( isset( $xobj->items[ $name ] ) ) {
			$name .= 'x';
		}
		$xobj->items[ $name ]     = $form;
		$res->items['XObject']    = $xobj;
		$dict->items['Resources'] = $res;

		$draw                    = 'q ' . implode( ' ', array_map( array( Value::class, 'number' ), array_map( 'floatval', $matrix ) ) ) . ' cm /' . $name . " Do Q\n";
		$list                    = $dict->get( 'Contents' );
		$list                    = is_array( $list ) ? $list : array();
		$list[]                  = $this->stream( $draw, array() );
		$dict->items['Contents'] = $list;
	}

	/**
	 * Adds another PDF's pages at the end.
	 *
	 * @param Reader $from The PDF whose pages are added.
	 * @return void
	 * @throws PdfException When the file's page tree cannot take them.
	 */
	public function append( Reader $from ): void {
		$root = $this->pdf->dict( $this->pdf->trailer->get( 'Root' ) );
		$tree = $root ? $root->get( 'Pages' ) : null;
		if ( ! $tree instanceof Ref ) {
			throw new PdfException( 'The PDF has no page tree to add pages to.' );
		}
		foreach ( $from->pages() as $page ) {
			$items = $page['dict']->items;
			unset( $items['Parent'] );
			// What it inherited in its own file, it has to say itself here.
			$items['Resources'] = $page['resources'] ?? new Dict();
			$items['MediaBox']  = $page['media'];
			if ( 0 !== $page['rotate'] ) {
				$items['Rotate'] = $page['rotate'];
			}
			$copied                  = $this->import( $from, new Dict( $items ) );
			$copied->items['Parent'] = $tree;
			$this->added[]           = $this->add( $copied );
		}
	}

	/**
	 * The finished file: the original, and what was added.
	 *
	 * @param Signer|null $signer Signs the whole file, as it now is, when given.
	 * @return string
	 * @throws PdfException When it cannot be written or signed.
	 */
	public function output( ?Signer $signer = null ): string {
		$pages = $this->pdf->pages();
		$root  = $this->pdf->trailer->get( 'Root' );
		if ( ! $root instanceof Ref ) {
			throw new PdfException( 'The PDF has no catalog.' );
		}

		if ( $this->added ) {
			$top                  = $this->pdf->dict( $root )->get( 'Pages' );
			$tree                 = $this->own( $top );
			$kids                 = $this->pdf->get( $tree->get( 'Kids' ) );
			$kids                 = is_array( $kids ) ? array_values( $kids ) : array();
			$count                = $this->pdf->get( $tree->get( 'Count' ) );
			$tree->items['Kids']  = array_merge( $kids, $this->added );
			$tree->items['Count'] = ( is_int( $count ) ? $count : count( $pages ) ) + count( $this->added );
			$this->put( $top, $tree );
		}

		$catalog = null;
		if ( $signer ) {
			$value  = $this->add(
				array(
					'Type'      => new Name( 'Sig' ),
					'Filter'    => new Name( 'Adobe.PPKLite' ),
					'SubFilter' => new Name( 'adbe.pkcs7.detached' ),
					'ByteRange' => new Raw( Signer::BYTE_RANGE ),
					'Contents'  => new Raw( '<' . str_repeat( '0', 2 * Signer::RESERVE ) . '>' ),
					'M'         => new Text( 'D:' . gmdate( 'YmdHis' ) . "+00'00'" ),
				) + $this->signer_info( $signer )
			);
			$widget = $this->reserve();
			// On the last page, invisible: the signature is the file's, not a mark.
			$last = $this->added ? end( $this->added ) : $pages[ count( $pages ) - 1 ]['ref'];
			if ( $this->added ) {
				$dict = $this->read_own( $last );
				$this->annotate( $dict, $widget );
				$this->put( $last, $dict );
			} else {
				$this->annotate( $this->editable( count( $pages ) - 1 ), $widget );
			}
			$catalog                    = $this->own( $root );
			$form                       = $this->own( $catalog->get( 'AcroForm' ) );
			$fields                     = $this->pdf->get( $form->get( 'Fields' ) );
			$fields                     = is_array( $fields ) ? array_values( $fields ) : array();
			$fields[]                   = $widget;
			$form->items['Fields']      = $fields;
			$form->items['SigFlags']    = 3;
			$catalog->items['AcroForm'] = $form;
			$this->put(
				$widget,
				array(
					'Type'    => new Name( 'Annot' ),
					'Subtype' => new Name( 'Widget' ),
					'FT'      => new Name( 'Sig' ),
					'T'       => new Text( 'Signature' . ( count( $fields ) ) ),
					'V'       => $value,
					'P'       => $last,
					'Rect'    => array( 0, 0, 0, 0 ),
					'F'       => 132,
				)
			);
			$this->put( $root, $catalog );
		}

		foreach ( $this->edited as $index => $dict ) {
			$this->put( $pages[ $index ]['ref'], $dict );
		}

		$file = $this->pdf->bytes();
		$file = "\n" === substr( $file, -1 ) || "\r" === substr( $file, -1 ) ? $file : $file . "\n";
		$from = strlen( $file );

		ksort( $this->objects );
		$offsets = array();
		foreach ( $this->objects as $id => list( $gen, $body ) ) {
			$offsets[ $id ] = array( strlen( $file ), $gen );
			$file          .= $id . ' ' . $gen . " obj\n" . $body . "\nendobj\n";
		}

		$old     = $this->pdf->get( $this->pdf->trailer->get( 'ID' ) );
		$new     = new Raw( '<' . strtoupper( bin2hex( md5( $file, true ) ) ) . '>' );
		$trailer = array(
			'Size' => $this->next,
			'Root' => $root,
			'ID'   => array( is_array( $old ) && isset( $old[0] ) ? $old[0] : $new, $new ),
		);
		$info    = $this->pdf->trailer->get( 'Info' );
		if ( $info instanceof Ref ) {
			$trailer['Info'] = $info;
		}
		if ( $this->pdf->startxref > 0 ) {
			$trailer['Prev'] = $this->pdf->startxref;
		}

		$xref = strlen( $file );
		if ( $this->pdf->xref_stream ) {
			// The same way the file was written: a reader that found a
			// stream there before finds one now.
			$self             = $this->next++;
			$trailer['Size']  = $this->next;
			$offsets[ $self ] = array( $xref, 0 );
			ksort( $offsets );
			$rows  = '';
			$index = array();
			foreach ( self::runs( array_keys( $offsets ) ) as list( $start, $count ) ) {
				$index[] = $start;
				$index[] = $count;
				for ( $id = $start; $id < $start + $count; $id++ ) {
					$rows .= chr( 1 ) . pack( 'N', $offsets[ $id ][0] ) . pack( 'n', $offsets[ $id ][1] );
				}
			}
			$dict  = $trailer + array(
				'Type'   => new Name( 'XRef' ),
				'W'      => array( 1, 4, 2 ),
				'Index'  => $index,
				'Length' => strlen( $rows ),
			);
			$file .= $self . " 0 obj\n" . self::write( $dict ) . "\nstream\n" . $rows . "\nendstream\nendobj\n";
		} else {
			$file .= "xref\n";
			foreach ( self::runs( array_keys( $offsets ) ) as list( $start, $count ) ) {
				$file .= $start . ' ' . $count . "\n";
				for ( $id = $start; $id < $start + $count; $id++ ) {
					$file .= sprintf( "%010d %05d n \n", $offsets[ $id ][0], $offsets[ $id ][1] );
				}
			}
			$file .= "trailer\n" . self::write( $trailer ) . "\n";
		}
		$file .= 'startxref' . "\n" . $xref . "\n%%EOF\n";

		return $signer ? $signer->place( $file, $from ) : $file;
	}

	/**
	 * Copies a value from another PDF into this one, with everything it
	 * refers to, under new numbers. A page's parent is left behind: it
	 * belongs to the other file's page tree.
	 *
	 * @param Reader $from  The other PDF.
	 * @param mixed  $value What to copy.
	 * @return mixed The copy.
	 * @throws PdfException When too much is copied.
	 */
	public function import( Reader $from, $value ) {
		if ( $value instanceof Ref ) {
			$key = spl_object_id( $from ) . ':' . $value->id;
			if ( isset( $this->imported[ $key ] ) ) {
				return $this->imported[ $key ];
			}
			if ( count( $this->imported ) >= self::MOST_IMPORTED ) {
				throw new PdfException( 'Too much to copy from the other PDF.' );
			}
			$ref                    = $this->reserve();
			$this->imported[ $key ] = $ref;
			$target                 = $from->object( $value->id );
			if ( $target instanceof Stream ) {
				$dict = $this->import( $from, $target->dict );
				unset( $dict->items['Length'] );
				$this->raw_stream( $ref, $target->raw, $dict );
			} else {
				$this->put( $ref, $this->import( $from, $target ) );
			}
			return $ref;
		}
		if ( $value instanceof Dict ) {
			$out = new Dict();
			foreach ( $value->items as $key => $item ) {
				if ( 'Parent' === (string) $key ) {
					continue;
				}
				$out->items[ $key ] = $this->import( $from, $item );
			}
			return $out;
		}
		if ( is_array( $value ) ) {
			return array_map( fn( $item ) => $this->import( $from, $item ), $value );
		}
		return $value;
	}

	/**
	 * The page's dictionary as this update will write it.
	 *
	 * @param int $index Page index.
	 * @return Dict
	 */
	private function editable( int $index ): Dict {
		if ( isset( $this->edited[ $index ] ) ) {
			return $this->edited[ $index ];
		}
		$page  = $this->pdf->pages()[ $index ];
		$items = $page['dict']->items;
		// Inherited resources are written on the page itself, so changing
		// them changes this page and no other.
		$items['Resources'] = $page['resources'] ?? new Dict();

		// What was drawn before is kept apart, so whatever state it leaves
		// behind does not move what is drawn on top.
		$list = $this->pdf->get( $items['Contents'] ?? null );
		$list = null === $list ? array() : ( is_array( $list ) ? $list : array( $items['Contents'] ) );
		if ( $list ) {
			$list = array_merge(
				array( $this->stream( "q\n", array() ) ),
				$list,
				array( $this->stream( "Q\n", array() ) )
			);
		}
		$items['Contents'] = $list;

		$this->edited[ $index ] = new Dict( $items );
		return $this->edited[ $index ];
	}

	/**
	 * A dictionary of the file's that this update may change: a copy.
	 *
	 * @param mixed $value A dictionary, a reference to one, or nothing.
	 * @return Dict
	 */
	private function own( $value ): Dict {
		$dict = $this->pdf->dict( $value );
		return new Dict( $dict ? $dict->items : array() );
	}

	/**
	 * A dictionary this update already wrote, read back to change it.
	 *
	 * @param Ref $ref The object.
	 * @return Dict
	 * @throws PdfException When it is not one this update wrote.
	 */
	private function read_own( Ref $ref ): Dict {
		if ( ! isset( $this->objects[ $ref->id ] ) ) {
			throw new PdfException( 'The page to sign on was not written.' );
		}
		$at    = 0;
		$value = ( new Parser( $this->objects[ $ref->id ][1] ) )->value( $at );
		if ( ! $value instanceof Dict ) {
			throw new PdfException( 'The page to sign on was not written.' );
		}
		return $value;
	}

	/**
	 * Adds an annotation to a page's list.
	 *
	 * @param Dict $page   The page.
	 * @param Ref  $annot  The annotation.
	 * @return void
	 */
	private function annotate( Dict $page, Ref $annot ): void {
		$list                  = $this->pdf->get( $page->get( 'Annots' ) );
		$list                  = is_array( $list ) ? array_values( $list ) : array();
		$list[]                = $annot;
		$page->items['Annots'] = $list;
	}

	/**
	 * The streams of a page's contents.
	 *
	 * @param Reader $from     The PDF.
	 * @param mixed  $contents The page's Contents.
	 * @return array<int, Stream>
	 */
	private function contents( Reader $from, $contents ): array {
		$list = $from->get( $contents );
		$list = is_array( $list ) ? $list : array( $contents );
		$out  = array();
		foreach ( $list as $one ) {
			$one = $from->get( $one );
			if ( $one instanceof Stream ) {
				$out[] = $one;
			}
		}
		return $out;
	}

	/**
	 * Signer details for the signature dictionary.
	 *
	 * @param Signer $signer Signer.
	 * @return array<string, Text>
	 */
	private function signer_info( Signer $signer ): array {
		$out = array();
		foreach ( array(
			'name'     => 'Name',
			'reason'   => 'Reason',
			'location' => 'Location',
			'contact'  => 'ContactInfo',
		) as $key => $field ) {
			if ( '' !== $signer->info[ $key ] ) {
				$out[ $field ] = new Text( $signer->info[ $key ] );
			}
		}
		return $out;
	}

	/**
	 * A new object number.
	 *
	 * @return Ref
	 * @throws PdfException When there are too many.
	 */
	private function reserve(): Ref {
		if ( $this->next > 8000000 ) {
			throw new PdfException( 'The document has too many objects.' );
		}
		return new Ref( $this->next++ );
	}

	/**
	 * Adds an object.
	 *
	 * @param mixed $value The value.
	 * @return Ref
	 */
	private function add( $value ): Ref {
		$ref = $this->reserve();
		$this->put( $ref, $value );
		return $ref;
	}

	/**
	 * Writes an object under a number, new or the file's own.
	 *
	 * @param Ref   $ref   The number.
	 * @param mixed $value The value.
	 * @return void
	 */
	private function put( Ref $ref, $value ): void {
		$this->objects[ $ref->id ] = array( $ref->gen, self::write( $value ) );
	}

	/**
	 * Adds a stream, compressed when that helps.
	 *
	 * @param string                    $data Its bytes.
	 * @param array<string, mixed>|Dict $dict Its dictionary.
	 * @return Ref
	 */
	private function stream( string $data, $dict ): Ref {
		$dict = $dict instanceof Dict ? $dict : new Dict( $dict );
		if ( strlen( $data ) > 64 && function_exists( 'gzcompress' ) ) {
			$packed = gzcompress( $data, 6 );
			if ( false !== $packed && strlen( $packed ) < strlen( $data ) ) {
				$data                  = $packed;
				$dict->items['Filter'] = new Name( 'FlateDecode' );
			}
		}
		$ref = $this->reserve();
		$this->raw_stream( $ref, $data, $dict );
		return $ref;
	}

	/**
	 * Writes a stream's bytes as they are.
	 *
	 * @param Ref    $ref  The number.
	 * @param string $data Encoded bytes.
	 * @param Dict   $dict Dictionary, saying how they are encoded.
	 * @return void
	 */
	private function raw_stream( Ref $ref, string $data, Dict $dict ): void {
		$dict->items['Length']     = strlen( $data );
		$this->objects[ $ref->id ] = array( $ref->gen, self::write( $dict ) . "\nstream\n" . $data . "\nendstream" );
	}

	/**
	 * Runs of consecutive numbers.
	 *
	 * @param array<int, int> $ids Sorted numbers.
	 * @return array<int, array{0: int, 1: int}> Start and count of each run.
	 */
	private static function runs( array $ids ): array {
		$runs = array();
		foreach ( $ids as $id ) {
			$last = count( $runs ) - 1;
			if ( $last >= 0 && $runs[ $last ][0] + $runs[ $last ][1] === $id ) {
				++$runs[ $last ][1];
			} else {
				$runs[] = array( $id, 1 );
			}
		}
		return $runs;
	}

	/**
	 * PDF syntax for a value, read or new.
	 *
	 * @param mixed $value The value.
	 * @return string
	 */
	public static function write( $value ): string {
		if ( $value instanceof Dict ) {
			$out = '<<';
			foreach ( $value->items as $key => $item ) {
				$out .= ' ' . new Name( (string) $key ) . ' ' . self::write( $item );
			}
			return $out . ' >>';
		}
		if ( is_array( $value ) ) {
			if ( array_is_list( $value ) ) {
				return '[' . implode( ' ', array_map( array( self::class, 'write' ), $value ) ) . ']';
			}
			return self::write( new Dict( $value ) );
		}
		return Value::write( $value );
	}
}
