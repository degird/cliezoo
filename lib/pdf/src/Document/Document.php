<?php
/**
 * A PDF document: pages, fonts, pictures, metadata, and signing.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Document;

use Cliezoo\Pdf\Font\FontSet;
use Cliezoo\Pdf\Image\Image;
use Cliezoo\Pdf\PdfException;
use Cliezoo\Pdf\Sign\Signer;
use Cliezoo\Pdf\Text\Style;
use Cliezoo\Pdf\Text\Typesetter;
use Cliezoo\Pdf\Text\Unicode;
use Cliezoo\Pdf\Writer\Name;
use Cliezoo\Pdf\Writer\Raw;
use Cliezoo\Pdf\Writer\Ref;
use Cliezoo\Pdf\Writer\Text;
use Cliezoo\Pdf\Writer\Writer;

/**
 * Pages are added and drawn on, then output() writes the file once. With a
 * Signer the file is signed as its last step.
 */
final class Document {

	/**
	 * Paper sizes in points, portrait.
	 */
	public const SIZES = array(
		'A3'     => array( 841.89, 1190.55 ),
		'A4'     => array( 595.28, 841.89 ),
		'A5'     => array( 419.53, 595.28 ),
		'Letter' => array( 612.0, 792.0 ),
		'Legal'  => array( 612.0, 1008.0 ),
	);

	/**
	 * The most pages in one document.
	 */
	public const MOST_PAGES = 5000;

	/**
	 * Pages.
	 *
	 * @var array<int, Page>
	 */
	private array $pages = array();

	/**
	 * Pictures, by fingerprint.
	 *
	 * @var array<string, Image>
	 */
	private array $images = array();

	/**
	 * Typesetter (and its fonts).
	 *
	 * @var Typesetter
	 */
	public Typesetter $typesetter;

	/**
	 * Options.
	 *
	 * @var array<string, mixed>
	 */
	private array $options;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $options size (A4, Letter, Legal, A3, A5 or [w, h] points),
	 *                                      landscape, title, author, subject, keywords, creator, producer,
	 *                                      language (BCP 47), created (Unix time), compress, fonts (FontSet).
	 */
	public function __construct( array $options = array() ) {
		$this->options    = $options;
		$fonts            = $options['fonts'] ?? null;
		$this->typesetter = new Typesetter( $fonts instanceof FontSet ? $fonts : FontSet::standard() );
	}

	/**
	 * A page size in points.
	 *
	 * @param mixed $size      Name or [width, height].
	 * @param bool  $landscape Turned.
	 * @return array{0: float, 1: float}
	 */
	public static function size( $size, bool $landscape = false ): array {
		if ( is_array( $size ) && 2 === count( $size ) ) {
			$wh = array( max( 72.0, min( 14400.0, (float) reset( $size ) ) ), max( 72.0, min( 14400.0, (float) end( $size ) ) ) );
		} else {
			$wh = self::SIZES[ is_string( $size ) && isset( self::SIZES[ $size ] ) ? $size : 'A4' ];
		}
		return $landscape ? array( $wh[1], $wh[0] ) : $wh;
	}

	/**
	 * Adds a page.
	 *
	 * @param mixed     $size      Size, or the document's.
	 * @param bool|null $landscape Turned, or the document's.
	 * @return Page
	 * @throws PdfException When the document has too many pages.
	 */
	public function add_page( $size = null, ?bool $landscape = null ): Page {
		if ( count( $this->pages ) >= self::MOST_PAGES ) {
			throw new PdfException( 'The document has too many pages.' );
		}
		list( $w, $h ) = self::size( $size ?? ( $this->options['size'] ?? 'A4' ), $landscape ?? (bool) ( $this->options['landscape'] ?? false ) );
		$page          = new Page( $w, $h );
		$this->pages[] = $page;
		return $page;
	}

	/**
	 * The pages.
	 *
	 * @return array<int, Page>
	 */
	public function pages(): array {
		return $this->pages;
	}

	/**
	 * A picture from its bytes, read once however often it is drawn.
	 *
	 * @param string $bytes JPEG or PNG.
	 * @return Image
	 */
	public function image( string $bytes ): Image {
		$hash                           = sha1( $bytes );
		return $this->images[ $hash ] ??= Image::from_string( $bytes );
	}

	/**
	 * The finished file.
	 *
	 * @param Signer|null $signer Signs the file when given.
	 * @return string
	 * @throws PdfException When the document has no pages or cannot be signed.
	 */
	public function output( ?Signer $signer = null ): string {
		if ( ! $this->pages ) {
			throw new PdfException( 'The document has no pages.' );
		}
		$writer  = new Writer( (bool) ( $this->options['compress'] ?? true ) );
		$catalog = $writer->reserve();
		$tree    = $writer->reserve();
		$created = (int) ( $this->options['created'] ?? time() );

		$stamp = null;
		$sign  = null;
		if ( $signer ) {
			$sign = $this->prepare_signature( $writer, $signer, $created );
			if ( $signer->stamp ) {
				$stamp = $signer->stamp;
			}
		}

		// Page contents first: drawing records which glyphs each font needs.
		$contents = array();
		foreach ( $this->pages as $n => $page ) {
			$contents[ $n ] = $page->content();
		}
		$stamp_form = null;
		$stamp_page = null;
		if ( $stamp ) {
			$stamp_page = $stamp['page'] < 0 ? count( $this->pages ) - 1 : min( $stamp['page'], count( $this->pages ) - 1 );
			$stamp_form = $this->stamp_canvas( $stamp );
		}

		$fonts     = array();
		$images    = array();
		$opacities = array();
		$canvases  = $this->pages;
		if ( $stamp_form ) {
			$canvases[] = $stamp_form;
		}
		foreach ( $canvases as $page ) {
			$fonts     += $page->fonts;
			$images    += $page->images;
			$opacities += $page->opacities;
		}
		$font_refs = array();
		foreach ( $fonts as $name => $font ) {
			$font_refs[ $name ] = $font->write( $writer );
		}
		$image_refs = array();
		foreach ( $images as $name => $image ) {
			$image_refs[ $name ] = $image->write( $writer );
		}
		$states = array();
		foreach ( $opacities as $name => $alpha ) {
			$states[ $name ] = array(
				'Type' => new Name( 'ExtGState' ),
				'ca'   => $alpha,
				'CA'   => $alpha,
			);
		}
		$resources = array( 'ProcSet' => array( new Name( 'PDF' ), new Name( 'Text' ), new Name( 'ImageB' ), new Name( 'ImageC' ), new Name( 'ImageI' ) ) );
		if ( $font_refs ) {
			$resources['Font'] = $font_refs;
		}
		if ( $image_refs ) {
			$resources['XObject'] = $image_refs;
		}
		if ( $states ) {
			$resources['ExtGState'] = $states;
		}
		$resources = $writer->add( $resources );

		$kids = array();
		foreach ( $this->pages as $n => $page ) {
			$ref    = $writer->reserve();
			$kids[] = $ref;
			$annots = array();
			foreach ( $page->links as $link ) {
				list( $x, $y, $w, $h, $address ) = $link;
				$annots[]                        = $writer->add(
					array(
						'Type'    => new Name( 'Annot' ),
						'Subtype' => new Name( 'Link' ),
						'Rect'    => array( $x, $page->height - $y - $h, $x + $w, $page->height - $y ),
						'Border'  => array( 0, 0, 0 ),
						'F'       => 4,
						'A'       => array(
							'S'   => new Name( 'URI' ),
							'URI' => new Raw(
								'(' . strtr(
									$address,
									array(
										'\\' => '\\\\',
										'('  => '\\(',
										')'  => '\\)',
									)
								) . ')'
							),
						),
					)
				);
			}
			if ( $sign && ( null === $stamp_page ? count( $this->pages ) - 1 : $stamp_page ) === $n ) {
				$annots[]       = $sign['widget'];
				$sign['page']   = $ref;
				$sign['height'] = $page->height;
			}
			$dict = array(
				'Type'      => new Name( 'Page' ),
				'Parent'    => $tree,
				'MediaBox'  => array( 0, 0, $page->width, $page->height ),
				'Resources' => $resources,
				'Contents'  => $writer->stream( $contents[ $n ] ),
			);
			if ( $annots ) {
				$dict['Annots'] = $annots;
			}
			$writer->add( $dict, $ref );
		}
		$writer->add(
			array(
				'Type'  => new Name( 'Pages' ),
				'Kids'  => $kids,
				'Count' => count( $kids ),
			),
			$tree
		);

		$root     = array(
			'Type'              => new Name( 'Catalog' ),
			'Pages'             => $tree,
			'ViewerPreferences' => array( 'DisplayDocTitle' => true ),
		);
		$language = (string) ( $this->options['language'] ?? '' );
		if ( 1 === preg_match( '/^[A-Za-z]{2,3}(-[A-Za-z0-9]{1,8})*$/', $language ) ) {
			$root['Lang'] = new Text( $language );
		}
		if ( $sign ) {
			$this->write_signature( $writer, $sign, $stamp, $stamp_form, $resources );
			$root['AcroForm'] = array(
				'Fields'   => array( $sign['widget'] ),
				'SigFlags' => 3,
			);
		}
		$writer->add( $root, $catalog );

		$info = array(
			// What made it, unless the caller names something else (a studio
			// that keeps the vendor's name off what its clients read).
			'Producer'     => new Text( (string) ( $this->options['producer'] ?? 'Cliezoo PDF' ) ),
			'CreationDate' => new Text( self::date( $created ) ),
			'ModDate'      => new Text( self::date( $created ) ),
		);
		foreach ( array(
			'title'    => 'Title',
			'author'   => 'Author',
			'subject'  => 'Subject',
			'keywords' => 'Keywords',
			'creator'  => 'Creator',
		) as $key => $field ) {
			if ( isset( $this->options[ $key ] ) && '' !== (string) $this->options[ $key ] ) {
				$info[ $field ] = new Text( Unicode::utf8( array_slice( Unicode::code_points( (string) $this->options[ $key ] ), 0, 2000 ) ) );
			}
		}
		$id   = md5( implode( "\n", $contents ) . $created . ( $this->options['title'] ?? '' ), true );
		$file = $writer->output( $catalog, $writer->add( $info ), $id );
		return $sign ? $signer->place( $file ) : $file;
	}

	/**
	 * Reserves the signature's objects.
	 *
	 * @param Writer $writer  Writer.
	 * @param Signer $signer  Signer.
	 * @param int    $created When.
	 * @return array<string, mixed>
	 */
	private function prepare_signature( Writer $writer, Signer $signer, int $created ): array {
		$dict = array(
			'Type'      => new Name( 'Sig' ),
			'Filter'    => new Name( 'Adobe.PPKLite' ),
			'SubFilter' => new Name( 'adbe.pkcs7.detached' ),
			'ByteRange' => new Raw( Signer::BYTE_RANGE ),
			'Contents'  => new Raw( '<' . str_repeat( '0', 2 * Signer::RESERVE ) . '>' ),
			'M'         => new Text( self::date( $created ) ),
		);
		foreach ( array(
			'name'     => 'Name',
			'reason'   => 'Reason',
			'location' => 'Location',
			'contact'  => 'ContactInfo',
		) as $key => $field ) {
			if ( '' !== $signer->info[ $key ] ) {
				$dict[ $field ] = new Text( $signer->info[ $key ] );
			}
		}
		return array(
			'value'  => $writer->add( $dict ),
			'widget' => $writer->reserve(),
			'page'   => null,
			'height' => 0.0,
		);
	}

	/**
	 * A canvas with the signature's visible stamp drawn on it.
	 *
	 * @param array{page: int, box: array<int, float>, lines: array<int, string>} $stamp Stamp.
	 * @return Page
	 */
	private function stamp_canvas( array $stamp ): Page {
		list( , , $w, $h ) = array_pad( $stamp['box'], 4, 0.0 );
		$w                 = max( 20.0, $w );
		$h                 = max( 10.0, $h );
		$canvas            = new Page( $w, $h );
		$canvas->rect( 0.5, 0.5, $w - 1, $h - 1, array( 0.97, 0.98, 1.0 ), array( 0.2, 0.35, 0.6 ), 0.8, 3 );
		$style = Style::make(
			array(
				'size'  => 7.5,
				'color' => array( 0.1, 0.15, 0.3 ),
			)
		);
		$spans = array();
		foreach ( $stamp['lines'] as $n => $text ) {
			$spans[] = array( ( $n ? "\n" : '' ) . $text, 0 === $n ? $style->with( array( 'bold' => true ) ) : $style );
		}
		$lines = $this->typesetter->lines( $spans, $w - 8 );
		$top   = max( 3.0, ( $h - Typesetter::height( $lines ) ) / 2 );
		$canvas->lines( $lines, 4, $top );
		return $canvas;
	}

	/**
	 * Writes the signature field and its appearance.
	 *
	 * @param Writer                    $writer    Writer.
	 * @param array<string, mixed>      $sign      Reserved signature objects.
	 * @param array<string, mixed>|null $stamp Stamp.
	 * @param Page|null                 $form      Stamp canvas.
	 * @param Ref                       $resources Shared resources.
	 * @return void
	 */
	private function write_signature( Writer $writer, array $sign, ?array $stamp, ?Page $form, Ref $resources ): void {
		$rect = array( 0, 0, 0, 0 );
		$bbox = array( 0, 0, 0, 0 );
		$body = '';
		if ( $stamp && $form ) {
			list( $x, $y ) = array_pad( $stamp['box'], 2, 0.0 );
			$rect          = array( $x, $sign['height'] - $y - $form->height, $x + $form->width, $sign['height'] - $y );
			$bbox          = array( 0, 0, $form->width, $form->height );
			$body          = $form->content();
		}
		$appearance = $writer->stream(
			$body,
			array(
				'Type'      => new Name( 'XObject' ),
				'Subtype'   => new Name( 'Form' ),
				'BBox'      => $bbox,
				'Resources' => $resources,
			)
		);
		$writer->add(
			array(
				'Type'    => new Name( 'Annot' ),
				'Subtype' => new Name( 'Widget' ),
				'FT'      => new Name( 'Sig' ),
				'T'       => new Text( 'Signature1' ),
				'V'       => $sign['value'],
				'P'       => $sign['page'],
				'Rect'    => $rect,
				'F'       => 132,
				'AP'      => array( 'N' => $appearance ),
			),
			$sign['widget']
		);
	}

	/**
	 * A PDF date (UTC).
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	private static function date( int $time ): string {
		return 'D:' . gmdate( 'YmdHis', $time ) . "+00'00'";
	}
}
