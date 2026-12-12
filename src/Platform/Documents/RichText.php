<?php
/**
 * Formatted words in a document's text block.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Documents;

use Cliezoo\Core\Actions\ActionError;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * The editor's document (Tiptap's JSON), kept to what a client's page and
 * the PDF both draw: paragraphs, lists and line breaks; bold, italic,
 * underline, strike, code, superscript, subscript and links; a colour, a size
 * and a family; alignment and indent. Never HTML: the page builds elements
 * from it and the PDF typesets it, so nothing in it is ever run.
 */
final class RichText {

	/** Nodes, and the attributes each may carry. */
	private const NODES = array(
		'doc'         => array(),
		'paragraph'   => array( 'textAlign', 'indent' ),
		'bulletList'  => array(),
		'orderedList' => array( 'start' ),
		'listItem'    => array(),
		'hardBreak'   => array(),
		'text'        => array(),
	);

	/** Marks, and the attributes each may carry. */
	private const MARKS = array(
		'bold'        => array(),
		'italic'      => array(),
		'underline'   => array(),
		'strike'      => array(),
		'code'        => array(),
		'superscript' => array(),
		'subscript'   => array(),
		'link'        => array( 'href' ),
		'textStyle'   => array( 'color', 'fontSize', 'fontFamily' ),
	);

	/** The most nodes one block holds. */
	private const MOST = 4000;

	/**
	 * Nodes kept so far.
	 *
	 * @var int
	 */
	private int $count = 0;

	/**
	 * Cleans one block's document.
	 *
	 * @param mixed $doc What was sent.
	 * @return array<string, mixed>|null The document, or null when it says nothing.
	 * @throws ActionError When it is far too long to be a block of a document.
	 */
	public static function clean( $doc ): ?array {
		if ( is_string( $doc ) ) {
			$doc = json_decode( $doc, true );
		}
		if ( ! is_array( $doc ) || 'doc' !== ( $doc['type'] ?? '' ) ) {
			return null;
		}
		$self = new self();
		$out  = $self->node( $doc, 0 );
		if ( $self->count > self::MOST ) {
			throw ActionError::validation( __( 'That block is too long to keep as one. Split it into several.', 'cliezoo' ) );
		}
		return $out && '' !== trim( self::plain( $out ) ) ? $out : null;
	}

	/**
	 * The words without their formatting, a paragraph a line.
	 *
	 * @param array<string, mixed> $node A node.
	 * @return string
	 */
	public static function plain( array $node ): string {
		$type = (string) ( $node['type'] ?? '' );
		if ( 'text' === $type ) {
			return (string) ( $node['text'] ?? '' );
		}
		if ( 'hardBreak' === $type ) {
			return "\n";
		}
		$out = '';
		foreach ( (array) ( $node['content'] ?? array() ) as $child ) {
			$out .= is_array( $child ) ? self::plain( $child ) : '';
		}
		return in_array( $type, array( 'paragraph', 'listItem' ), true ) ? $out . "\n" : $out;
	}

	/**
	 * Fills the variables in every run of words.
	 *
	 * @param array<string, mixed> $node A node.
	 * @param callable             $fill string → string.
	 * @return array<string, mixed>
	 */
	public static function fill( array $node, callable $fill ): array {
		if ( 'text' === ( $node['type'] ?? '' ) ) {
			$node['text'] = (string) $fill( (string) ( $node['text'] ?? '' ) );
			return $node;
		}
		if ( isset( $node['content'] ) && is_array( $node['content'] ) ) {
			$kept = array();
			foreach ( $node['content'] as $child ) {
				if ( ! is_array( $child ) ) {
					continue;
				}
				$child = self::fill( $child, $fill );
				// A run a condition emptied goes, rather than leaving a node
				// with no words, which an editor will not open.
				if ( 'text' !== ( $child['type'] ?? '' ) || '' !== (string) $child['text'] ) {
					$kept[] = $child;
				}
			}
			$node['content'] = $kept;
		}
		return $node;
	}

	/**
	 * One node, cleaned, or null when it is not one this keeps.
	 *
	 * @param array<string, mixed> $node  The node.
	 * @param int                  $depth How deep it is.
	 * @return array<string, mixed>|null
	 */
	private function node( array $node, int $depth ): ?array {
		$type = (string) ( $node['type'] ?? '' );
		if ( ! isset( self::NODES[ $type ] ) || $depth > 12 || ++$this->count > self::MOST ) {
			return null;
		}
		$out = array( 'type' => $type );

		if ( 'text' === $type ) {
			$text = (string) ( $node['text'] ?? '' );
			if ( '' === $text ) {
				return null;
			}
			$out['text'] = mb_substr( wp_check_invalid_utf8( $text, true ), 0, 20000 );
			$marks       = $this->marks( (array) ( $node['marks'] ?? array() ) );
			if ( $marks ) {
				$out['marks'] = $marks;
			}
			return $out;
		}

		$attrs = array();
		foreach ( self::NODES[ $type ] as $name ) {
			$value = $node['attrs'][ $name ] ?? null;
			if ( 'textAlign' === $name && in_array( $value, array( 'center', 'right', 'justify' ), true ) ) {
				$attrs['textAlign'] = $value;
			}
			if ( 'indent' === $name && is_numeric( $value ) && (int) $value > 0 ) {
				$attrs['indent'] = min( 6, (int) $value );
			}
			if ( 'start' === $name && is_numeric( $value ) && (int) $value > 1 ) {
				$attrs['start'] = min( 9999, (int) $value );
			}
		}
		if ( $attrs ) {
			$out['attrs'] = $attrs;
		}

		$children = array();
		foreach ( (array) ( $node['content'] ?? array() ) as $child ) {
			$kept = is_array( $child ) ? $this->node( $child, $depth + 1 ) : null;
			if ( $kept ) {
				$children[] = $kept;
			}
		}
		if ( $children ) {
			$out['content'] = $children;
		}
		return $out;
	}

	/**
	 * A run's marks, cleaned.
	 *
	 * @param array<int, mixed> $marks The marks.
	 * @return array<int, array<string, mixed>>
	 */
	private function marks( array $marks ): array {
		$out  = array();
		$seen = array();
		foreach ( $marks as $mark ) {
			$type = (string) ( $mark['type'] ?? '' );
			if ( ! is_array( $mark ) || ! isset( self::MARKS[ $type ] ) || isset( $seen[ $type ] ) ) {
				continue;
			}
			$seen[ $type ] = true;
			$attrs         = (array) ( $mark['attrs'] ?? array() );
			$one           = array( 'type' => $type );
			if ( 'link' === $type ) {
				$href = (string) ( $attrs['href'] ?? '' );
				$safe = esc_url_raw( $href, array( 'http', 'https', 'mailto' ) );
				if ( '' === $safe ) {
					continue;
				}
				$one['attrs'] = array( 'href' => $safe );
			}
			if ( 'textStyle' === $type ) {
				$kept = array();
				if ( 1 === preg_match( '/^#[0-9a-fA-F]{6}$/', (string) ( $attrs['color'] ?? '' ) ) ) {
					$kept['color'] = strtolower( (string) $attrs['color'] );
				}
				if ( 1 === preg_match( '/^(\d{1,2})px$/', (string) ( $attrs['fontSize'] ?? '' ), $m ) && (int) $m[1] >= 8 && (int) $m[1] <= 72 ) {
					$kept['fontSize'] = (int) $m[1] . 'px';
				}
				if ( in_array( $attrs['fontFamily'] ?? '', array( 'mono', 'monospace' ), true ) ) {
					$kept['fontFamily'] = 'monospace';
				}
				if ( ! $kept ) {
					continue;
				}
				$one['attrs'] = $kept;
			}
			$out[] = $one;
		}
		return $out;
	}
}
