<?php
/**
 * A doc (the knowledge base's rich text) as a PDF.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Infrastructure\Pdf;

use Cliezoo\Pdf\Document\Document;
use Cliezoo\Pdf\Layout\Flow;
use Cliezoo\Pdf\PdfException;
use Cliezoo\Pdf\Text\Style;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Walks the editor's JSON (only the nodes and marks DocContent allows) onto
 * a flow. Pictures come through a callback the caller controls, so this
 * never decides by itself what a reader may see; embeds and buttons stay
 * links, never frames.
 */
final class DocPdf {

	/**
	 * How deep nesting is followed.
	 */
	private const DEPTH = 12;

	/**
	 * Heading sizes by level, as multiples of the body size (as Flow's).
	 */
	private const SCALE = array(
		1 => 1.8,
		2 => 1.45,
		3 => 1.2,
		4 => 1.05,
	);

	/**
	 * Service.
	 *
	 * @var Pdf
	 */
	private Pdf $pdf;

	/**
	 * Picture bytes for a stored file uid, or null.
	 *
	 * @var callable(string): ?string
	 */
	private $media;

	/**
	 * The document being drawn.
	 *
	 * @var Document|null
	 */
	private ?Document $doc = null;

	/**
	 * Constructor.
	 *
	 * @param Pdf      $pdf   Service.
	 * @param callable $media fn( string $file_uid ): ?string — a picture's bytes when the reader may see it.
	 */
	public function __construct( Pdf $pdf, callable $media ) {
		$this->pdf   = $pdf;
		$this->media = $media;
	}

	/**
	 * The file.
	 *
	 * @param string               $title   The doc's title.
	 * @param array<string, mixed> $content The editor's JSON.
	 * @return string
	 */
	public function render( string $title, array $content ): string {
		$this->doc = $this->pdf->document( $title );
		$flow      = $this->pdf->flow( $this->doc, null, '', array( 'footer_text' => $title ) );
		$flow->heading( $title, 1, array( 'before' => 0 ) );
		$this->toc = $this->headings( $content );
		$this->blocks( $flow, (array) ( $content['content'] ?? array() ), 0 );
		$flow->finish();
		return $this->doc->output();
	}

	/**
	 * Headings, for a table of contents.
	 *
	 * @var array<int, array{0: int, 1: string}>
	 */
	private array $toc = array();

	/**
	 * Every heading's level and text.
	 *
	 * @param array<string, mixed> $node Node.
	 * @param int                  $depth Depth.
	 * @return array<int, array{0: int, 1: string}>
	 */
	private function headings( array $node, int $depth = 0 ): array {
		$out = array();
		if ( 'heading' === ( $node['type'] ?? '' ) ) {
			$out[] = array( (int) ( $node['attrs']['level'] ?? 1 ), self::plain( $node ) );
		}
		if ( $depth < self::DEPTH ) {
			foreach ( (array) ( $node['content'] ?? array() ) as $child ) {
				if ( is_array( $child ) ) {
					$out = array_merge( $out, $this->headings( $child, $depth + 1 ) );
				}
			}
		}
		return $out;
	}

	/**
	 * Block nodes onto the flow.
	 *
	 * @param Flow                 $flow  Flow.
	 * @param array<int, mixed>    $nodes Nodes.
	 * @param int                  $depth Nesting.
	 * @param array<string, mixed> $opts  Paragraph options from the parent (indent, style).
	 * @return void
	 */
	private function blocks( Flow $flow, array $nodes, int $depth, array $opts = array() ): void {
		if ( $depth > self::DEPTH ) {
			return;
		}
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$type  = (string) ( $node['type'] ?? '' );
			$attrs = (array) ( $node['attrs'] ?? array() );
			$align = (string) ( $attrs['textAlign'] ?? 'start' );
			switch ( $type ) {
				case 'paragraph':
					$base = isset( $opts['style'] ) ? $flow->style->with( (array) $opts['style'] ) : $flow->style;
					$flow->text(
						$this->inline( $node, $base ),
						array(
							'indent' => (float) ( $opts['indent'] ?? 0 ),
							'align'  => 'justify' === $align ? 'justify' : ( 'center' === $align ? 'center' : ( 'right' === $align ? 'right' : 'start' ) ),
							'after'  => 6,
						)
					);
					break;
				case 'heading':
					// One level below the doc's own title, in the heading's size.
					$level = max( 1, min( 4, (int) ( $attrs['level'] ?? 2 ) + 1 ) );
					$look  = $flow->style->with(
						array(
							'size' => $flow->style->size * self::SCALE[ $level ],
							'bold' => true,
						)
					);
					$flow->heading( $this->inline( $node, $look ), $level, array( 'style' => $look ) );
					break;
				case 'blockquote':
					$this->blocks(
						$flow,
						(array) ( $node['content'] ?? array() ),
						$depth + 1,
						array(
							'indent' => (float) ( $opts['indent'] ?? 0 ) + 16,
							'style'  => array(
								'italic' => true,
								'color'  => '#475569',
							),
						)
					);
					break;
				case 'bulletList':
				case 'orderedList':
				case 'taskList':
					$this->list_of( $flow, $node, $depth, (float) ( $opts['indent'] ?? 0 ) );
					break;
				case 'codeBlock':
					$flow->table(
						array( array( 'width' => '*' ) ),
						array(
							array(
								array(
									'text'  => self::plain( $node ),
									'style' => array(
										'family' => 'mono',
										'size'   => 8,
									),
									'fill'  => '#f1f5f9',
								),
							),
						),
						array(
							'border'  => null,
							'padding' => 8,
							'after'   => 8,
						)
					);
					break;
				case 'horizontalRule':
					$flow->rule(
						array(
							'before' => 6,
							'after'  => 8,
						)
					);
					break;
				case 'table':
					$this->table( $flow, $node );
					break;
				case 'details':
					foreach ( (array) ( $node['content'] ?? array() ) as $part ) {
						if ( is_array( $part ) && 'detailsSummary' === ( $part['type'] ?? '' ) ) {
							$flow->text( $this->inline( $part, $flow->style->with( array( 'bold' => true ) ) ), array( 'after' => 2 ) );
						} elseif ( is_array( $part ) ) {
							$this->blocks( $flow, (array) ( $part['content'] ?? array() ), $depth + 1, array( 'indent' => (float) ( $opts['indent'] ?? 0 ) + 12 ) );
						}
					}
					break;
				case 'callout':
					$tone = array(
						'warning' => '#fef3c7',
						'danger'  => '#fee2e2',
						'success' => '#dcfce7',
					)[ (string) ( $attrs['tone'] ?? '' ) ] ?? '#eff6ff';
					$flow->table(
						array( array( 'width' => '*' ) ),
						array(
							array(
								array(
									'text' => $this->flatten( (array) ( $node['content'] ?? array() ), $flow->style, $depth ),
									'fill' => $tone,
								),
							),
						),
						array(
							'border'  => null,
							'padding' => 8,
							'after'   => 8,
						)
					);
					break;
				case 'media':
					$this->media_block( $flow, $attrs );
					break;
				case 'embed':
					$this->link_line( $flow, (string) ( $attrs['url'] ?? '' ), '', __( 'opens on another site', 'cliezoo' ) );
					break;
				case 'button':
					$this->link_line( $flow, (string) ( $attrs['href'] ?? '' ), (string) ( $attrs['label'] ?? '' ), '' );
					break;
				case 'columns':
					$cells = array();
					foreach ( (array) ( $node['content'] ?? array() ) as $column ) {
						if ( is_array( $column ) ) {
							$cells[] = array( 'text' => $this->flatten( (array) ( $column['content'] ?? array() ), $flow->style, $depth ) );
						}
					}
					if ( $cells ) {
						$flow->table(
							array_fill( 0, count( $cells ), array( 'width' => '*' ) ),
							array( $cells ),
							array(
								'border'  => null,
								'padding' => 4,
								'after'   => 6,
							)
						);
					}
					break;
				case 'tableOfContents':
					$entries = array();
					$offsets = array();
					foreach ( $this->toc as $entry ) {
						$entries[] = $entry[1];
						$offsets[] = $entry[0];
					}
					if ( $entries ) {
						$flow->text(
							__( 'Contents', 'cliezoo' ),
							array(
								'style' => array( 'bold' => true ),
								'after' => 2,
							)
						);
						foreach ( $entries as $n => $entry ) {
							$flow->text(
								$entry,
								array(
									'indent' => 12 * max( 0, $offsets[ $n ] - 1 ),
									'after'  => 1,
								)
							);
						}
						$flow->space( 6 );
					}
					break;
				case 'synced':
					$flow->text(
						__( 'A part kept in step with another doc is not included in this copy.', 'cliezoo' ),
						array(
							'style' => array(
								'size'  => 8,
								'color' => '#64748b',
							),
						)
					);
					break;
				default:
					if ( isset( $node['content'] ) ) {
						$this->blocks( $flow, (array) $node['content'], $depth + 1, $opts );
					}
			}
		}
	}

	/**
	 * A list, with its nested lists indented under their items.
	 *
	 * @param Flow                 $flow   Flow.
	 * @param array<string, mixed> $node   The list.
	 * @param int                  $depth  Nesting.
	 * @param float                $offset Start indent.
	 * @return void
	 */
	private function list_of( Flow $flow, array $node, int $depth, float $offset ): void {
		$ordered = 'orderedList' === ( $node['type'] ?? '' );
		$task    = 'taskList' === ( $node['type'] ?? '' );
		$number  = (int) ( $node['attrs']['start'] ?? 1 );
		foreach ( (array) ( $node['content'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$own    = array();
			$nested = array();
			foreach ( (array) ( $item['content'] ?? array() ) as $child ) {
				if ( is_array( $child ) && in_array( $child['type'] ?? '', array( 'bulletList', 'orderedList', 'taskList' ), true ) ) {
					$nested[] = $child;
				} elseif ( is_array( $child ) ) {
					$own[] = $child;
				}
			}
			$marker = $task ? ( ! empty( $item['attrs']['checked'] ) ? '[x]' : '[ ]' ) : ( $ordered ? $number . '.' : ( 0 === $depth % 2 ? '•' : '–' ) );
			$flow->items(
				array( $this->flatten( $own, $flow->style, $depth ) ),
				$ordered,
				array(
					'offset'  => $offset,
					'markers' => array( $marker ),
					'after'   => 1,
				)
			);
			foreach ( $nested as $list ) {
				$this->list_of( $flow, $list, $depth + 1, $offset + $flow->style->size * 1.6 );
			}
			++$number;
		}
		if ( 0 === $depth ) {
			$flow->space( 4 );
		}
	}

	/**
	 * A table: header cells bold, colspans kept.
	 *
	 * @param Flow                 $flow Flow.
	 * @param array<string, mixed> $node Table.
	 * @return void
	 */
	private function table( Flow $flow, array $node ): void {
		$rows   = array();
		$wide   = 0;
		$header = 0;
		foreach ( (array) ( $node['content'] ?? array() ) as $n => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$cells = array();
			$span  = 0;
			$head  = true;
			foreach ( (array) ( $row['content'] ?? array() ) as $cell ) {
				if ( ! is_array( $cell ) ) {
					continue;
				}
				$head    = $head && 'tableHeader' === ( $cell['type'] ?? '' );
				$columns = max( 1, (int) ( $cell['attrs']['colspan'] ?? 1 ) );
				$cells[] = array(
					'text' => $this->flatten( (array) ( $cell['content'] ?? array() ), $flow->style, 1 ),
					'span' => $columns,
				);
				$span   += $columns;
			}
			if ( $head && $n === $header ) {
				++$header;
			}
			$wide   = max( $wide, $span );
			$rows[] = $cells;
		}
		if ( $wide > 0 ) {
			$flow->table(
				array_fill( 0, min( 30, $wide ), array( 'width' => '*' ) ),
				$rows,
				array(
					'header'      => $header,
					'header_fill' => '#f1f5f9',
					'lines'       => 'all',
					'after'       => 8,
				)
			);
		}
	}

	/**
	 * A stored picture, or the file's name when it is not a picture the
	 * reader may see.
	 *
	 * @param Flow                 $flow  Flow.
	 * @param array<string, mixed> $attrs Attributes.
	 * @return void
	 */
	private function media_block( Flow $flow, array $attrs ): void {
		$image = null;
		$file  = (string) ( $attrs['file'] ?? '' );
		if ( '' !== $file && in_array( (string) ( $attrs['kind'] ?? 'image' ), array( 'image', '' ), true ) && $this->doc ) {
			$bytes = ( $this->media )( $file );
			if ( is_string( $bytes ) && '' !== $bytes ) {
				try {
					$image = $this->doc->image( $bytes );
				} catch ( PdfException $e ) {
					$image = null;
				}
			}
		}
		$caption = (string) ( $attrs['caption'] ?? '' );
		if ( $image ) {
			$flow->image( $image, array( 'after' => 2 ) );
		} else {
			$flow->text( '[' . ( '' !== (string) ( $attrs['name'] ?? '' ) ? (string) $attrs['name'] : __( 'A file', 'cliezoo' ) ) . ']', array( 'style' => array( 'color' => '#64748b' ) ) );
		}
		if ( '' !== $caption ) {
			$flow->text(
				$caption,
				array(
					'style' => array(
						'size'  => 8,
						'color' => '#64748b',
					),
					'after' => 8,
				)
			);
		}
	}

	/**
	 * A link on a line of its own.
	 *
	 * @param Flow   $flow  Flow.
	 * @param string $url   Address.
	 * @param string $label Words.
	 * @param string $about What it is.
	 * @return void
	 */
	private function link_line( Flow $flow, string $url, string $label, string $about ): void {
		$url = Style::safe_link( esc_url_raw( $url, array( 'http', 'https', 'mailto' ) ) );
		if ( '' === $url ) {
			return;
		}
		$spans = array(
			array(
				'' !== $label ? $label : $url,
				array(
					'color'     => '#2563eb',
					'underline' => true,
					'link'      => $url,
				),
			),
		);
		if ( '' !== $about ) {
			$spans[] = array(
				' — ' . $about,
				array(
					'size'  => 8,
					'color' => '#64748b',
				),
			);
		}
		$flow->text( $spans, array( 'after' => 6 ) );
	}

	/**
	 * Block nodes as spans, paragraphs on their own lines (for a cell).
	 *
	 * @param array<int, mixed> $nodes Nodes.
	 * @param Style             $style Base style.
	 * @param int               $depth Nesting.
	 * @return array<int, array{0: string, 1: Style}>
	 */
	private function flatten( array $nodes, Style $style, int $depth ): array {
		$spans = array();
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) || $depth > self::DEPTH ) {
				continue;
			}
			if ( $spans ) {
				$spans[] = array( "\n", $style );
			}
			if ( in_array( $node['type'] ?? '', array( 'paragraph', 'heading' ), true ) ) {
				$look = 'heading' === $node['type'] ? $style->with( array( 'bold' => true ) ) : $style;
				foreach ( $this->inline( $node, $look ) as $span ) {
					$spans[] = $span;
				}
			} elseif ( isset( $node['content'] ) ) {
				foreach ( $this->flatten( (array) $node['content'], $style, $depth + 1 ) as $span ) {
					$spans[] = $span;
				}
			}
		}
		return $spans;
	}

	/**
	 * A block's inline content as styled spans.
	 *
	 * @param array<string, mixed> $node  Node.
	 * @param Style                $style Base style.
	 * @return array<int, array{0: string, 1: Style}>
	 */
	private function inline( array $node, Style $style ): array {
		$spans = array();
		foreach ( (array) ( $node['content'] ?? array() ) as $child ) {
			if ( ! is_array( $child ) ) {
				continue;
			}
			$type = (string) ( $child['type'] ?? '' );
			if ( 'hardBreak' === $type ) {
				$spans[] = array( "\n", $style );
				continue;
			}
			if ( 'mention' === $type ) {
				$spans[] = array( '@' . (string) ( $child['attrs']['label'] ?? '' ), $style->with( array( 'color' => '#2563eb' ) ) );
				continue;
			}
			if ( 'text' !== $type ) {
				continue;
			}
			$look = $style;
			foreach ( (array) ( $child['marks'] ?? array() ) as $mark ) {
				$kind = (string) ( $mark['type'] ?? '' );
				$look = match ( $kind ) {
					'bold' => $look->with( array( 'bold' => true ) ),
					'italic' => $look->with( array( 'italic' => true ) ),
					'underline' => $look->with( array( 'underline' => true ) ),
					'strike' => $look->with( array( 'strike' => true ) ),
					'code' => $look->with(
						array(
							'family' => 'mono',
							'size'   => $look->size * 0.92,
						)
					),
					'textStyle' => '' !== (string) ( $mark['attrs']['color'] ?? '' ) && sanitize_hex_color( (string) $mark['attrs']['color'] ) ? $look->with( array( 'color' => (string) $mark['attrs']['color'] ) ) : $look,
					'link' => $look->with(
						array(
							'link'      => (string) ( $mark['attrs']['href'] ?? '' ),
							'color'     => '#2563eb',
							'underline' => true,
						)
					),
					default => $look,
				};
			}
			$spans[] = array( (string) ( $child['text'] ?? '' ), $look );
		}
		return $spans;
	}

	/**
	 * A node's text, no styling.
	 *
	 * @param array<string, mixed> $node Node.
	 * @return string
	 */
	private static function plain( array $node ): string {
		if ( 'text' === ( $node['type'] ?? '' ) ) {
			return (string) ( $node['text'] ?? '' );
		}
		if ( 'hardBreak' === ( $node['type'] ?? '' ) ) {
			return "\n";
		}
		$out = '';
		foreach ( (array) ( $node['content'] ?? array() ) as $child ) {
			if ( is_array( $child ) ) {
				$out .= self::plain( $child );
			}
		}
		return $out;
	}
}
