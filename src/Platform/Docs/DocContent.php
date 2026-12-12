<?php
/**
 * What a doc may contain, and what it says.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Docs;

use Cliezoo\Platform\Embeds\Presets;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A doc is a tree of blocks written by the editor in the browser (Tiptap's
 * JSON). The browser is not trusted to write it: this rebuilds every doc
 * from an allowlist of node types, marks and attributes, so what is stored
 * is only ever something the editor could have produced — no script, no
 * `javascript:` link, no attribute the renderer would pass on unexamined.
 *
 * The same walk gives the doc's text (for search, the activity feed and
 * previews) and the people and records it mentions (for notifications).
 */
final class DocContent {

	/**
	 * Most nodes one doc may hold.
	 */
	public const MAX_NODES = 20000;

	/**
	 * Deepest nesting (columns in toggles in lists…).
	 */
	private const MAX_DEPTH = 30;

	/**
	 * Longest stretch of text in one node.
	 */
	private const MAX_TEXT = 100000;

	/**
	 * The node types, and the attributes each may carry.
	 *
	 * @var array<string, array<int, string>>
	 */
	private const NODES = array(
		'doc'             => array(),
		'paragraph'       => array( 'textAlign' ),
		'heading'         => array( 'level', 'textAlign' ),
		'blockquote'      => array(),
		'bulletList'      => array(),
		'orderedList'     => array( 'start' ),
		'listItem'        => array(),
		'taskList'        => array(),
		'taskItem'        => array( 'checked' ),
		'codeBlock'       => array( 'language' ),
		'horizontalRule'  => array(),
		'hardBreak'       => array(),
		'text'            => array(),
		'table'           => array(),
		'tableRow'        => array(),
		'tableCell'       => array( 'colspan', 'rowspan', 'colwidth' ),
		'tableHeader'     => array( 'colspan', 'rowspan', 'colwidth' ),
		'details'         => array( 'open', 'heading' ),
		'detailsSummary'  => array(),
		'detailsContent'  => array(),
		'callout'         => array( 'tone' ),
		'media'           => array( 'file', 'kind', 'caption', 'alt', 'name' ),
		'embed'           => array( 'url', 'height' ),
		'columns'         => array( 'count' ),
		'column'          => array(),
		'mention'         => array( 'id', 'label', 'kind' ),
		'tableOfContents' => array(),
		'button'          => array( 'label', 'href' ),
		'synced'          => array( 'doc', 'block' ),
	);

	/**
	 * The marks, and the attributes each may carry.
	 *
	 * @var array<string, array<int, string>>
	 */
	private const MARKS = array(
		'bold'      => array(),
		'italic'    => array(),
		'underline' => array(),
		'strike'    => array(),
		'code'      => array(),
		'highlight' => array( 'color' ),
		'textStyle' => array( 'color' ),
		'link'      => array( 'href' ),
	);

	/**
	 * Blocks a doc's own ids are kept on, for links to a block and comments
	 * on one.
	 *
	 * @var array<int, string>
	 */
	private const WITH_ID = array( 'paragraph', 'heading', 'blockquote', 'bulletList', 'orderedList', 'taskList', 'codeBlock', 'table', 'details', 'callout', 'media', 'embed', 'columns', 'button', 'synced', 'tableOfContents', 'horizontalRule' );

	/**
	 * What a mention may point at.
	 *
	 * @var array<int, string>
	 */
	public const MENTION_KINDS = array( 'members', 'tasks', 'projects', 'files', 'docs', 'clients' );

	/**
	 * Nodes kept so far, while cleaning.
	 *
	 * @var int
	 */
	private int $count = 0;

	/**
	 * Text gathered while cleaning.
	 *
	 * @var array<int, string>
	 */
	private array $text = array();

	/**
	 * Mentions gathered while cleaning: kind => uids.
	 *
	 * @var array<string, array<int, string>>
	 */
	private array $mentions = array();

	/**
	 * Block ids given so far.
	 *
	 * @var array<string, bool>
	 */
	private array $ids = array();

	/**
	 * Files the doc shows, by uid.
	 *
	 * @var array<int, string>
	 */
	private array $files = array();

	/**
	 * Cleans a doc.
	 *
	 * @param mixed $content Whatever was sent.
	 * @return array{content: array<string, mixed>, text: string, mentions: array<string, array<int, string>>, files: array<int, string>}
	 */
	public static function clean( $content ): array {
		if ( is_string( $content ) ) {
			$content = json_decode( $content, true );
		}
		$self = new self();
		$doc  = is_array( $content ) && 'doc' === ( $content['type'] ?? '' )
			? $self->node( $content, 0 )
			: null;
		if ( ! $doc ) {
			$doc = array(
				'type'    => 'doc',
				'content' => array( array( 'type' => 'paragraph' ) ),
			);
		}
		$text = trim( (string) preg_replace( '/[ \t]+/', ' ', (string) preg_replace( "/\n{3,}/", "\n\n", implode( '', $self->text ) ) ) );
		return array(
			'content'  => $doc,
			'text'     => $text,
			'mentions' => array_map( static fn( array $uids ): array => array_values( array_unique( $uids ) ), $self->mentions ),
			'files'    => array_values( array_unique( $self->files ) ),
		);
	}

	/**
	 * One node, cleaned; null when it is not one a doc may hold.
	 *
	 * @param mixed $node  The node.
	 * @param int   $depth How deep it is.
	 * @return array<string, mixed>|null
	 */
	private function node( $node, int $depth ): ?array {
		if ( ! is_array( $node ) || $depth > self::MAX_DEPTH || $this->count >= self::MAX_NODES ) {
			return null;
		}
		$type = (string) ( $node['type'] ?? '' );
		if ( ! isset( self::NODES[ $type ] ) ) {
			return null;
		}
		++$this->count;
		$out = array( 'type' => $type );

		if ( 'text' === $type ) {
			$text = mb_substr( (string) ( $node['text'] ?? '' ), 0, self::MAX_TEXT );
			if ( '' === $text ) {
				return null;
			}
			$out['text']  = $text;
			$this->text[] = $text;
			$marks        = $this->marks( $node['marks'] ?? array() );
			if ( $marks ) {
				$out['marks'] = $marks;
			}
			return $out;
		}

		$attrs = $this->attrs( $type, is_array( $node['attrs'] ?? null ) ? $node['attrs'] : array() );
		if ( null === $attrs ) {
			return null;
		}
		if ( $attrs ) {
			$out['attrs'] = $attrs;
		}
		if ( 'mention' === $type ) {
			$this->mentions[ $attrs['kind'] ][] = $attrs['id'];
			$this->text[]                       = '@' . ( $attrs['label'] ?? '' );
		}
		if ( 'media' === $type ) {
			$this->files[] = $attrs['file'];
			if ( ! empty( $attrs['caption'] ) ) {
				$this->text[] = "\n" . $attrs['caption'] . "\n";
			}
		}
		if ( 'hardBreak' === $type ) {
			$this->text[] = "\n";
		}

		$children = array();
		foreach ( is_array( $node['content'] ?? null ) ? $node['content'] : array() as $child ) {
			$clean = $this->node( $child, $depth + 1 );
			if ( null !== $clean ) {
				$children[] = $clean;
			}
		}
		if ( $children ) {
			$out['content'] = $children;
		}
		if ( in_array( $type, array( 'paragraph', 'heading', 'codeBlock', 'listItem', 'taskItem', 'tableCell', 'tableHeader', 'detailsSummary' ), true ) ) {
			$this->text[] = "\n";
		}
		return $out;
	}

	/**
	 * A node's attributes, each checked; null when a required one is wrong.
	 *
	 * @param string               $type  Node type.
	 * @param array<string, mixed> $attrs What was sent.
	 * @return array<string, mixed>|null
	 */
	private function attrs( string $type, array $attrs ): ?array {
		$out = array();
		// Every block that can be linked to has an id, and each only once:
		// given here rather than by the editor as a doc opens, which would
		// save a change nobody made.
		if ( in_array( $type, self::WITH_ID, true ) ) {
			$id = is_string( $attrs['id'] ?? null ) && preg_match( '/^[A-Za-z0-9_-]{1,40}$/', $attrs['id'] ) ? $attrs['id'] : '';
			if ( '' === $id || isset( $this->ids[ $id ] ) ) {
				$id = 'b' . substr( bin2hex( random_bytes( 5 ) ), 0, 9 );
			}
			$this->ids[ $id ] = true;
			$out['id']        = $id;
		}
		foreach ( self::NODES[ $type ] as $name ) {
			if ( ! array_key_exists( $name, $attrs ) || null === $attrs[ $name ] ) {
				continue;
			}
			$value = $attrs[ $name ];
			switch ( $name ) {
				case 'level':
					$out['level'] = max( 1, min( 6, (int) $value ) );
					break;
				case 'heading':
					$level = (int) $value;
					if ( $level >= 1 && $level <= 3 ) {
						$out['heading'] = $level;
					}
					break;
				case 'start':
					$out['start'] = max( 1, min( 100000, (int) $value ) );
					break;
				case 'checked':
				case 'open':
					$out[ $name ] = (bool) $value;
					break;
				case 'textAlign':
					if ( in_array( $value, array( 'left', 'center', 'right', 'justify' ), true ) ) {
						$out['textAlign'] = $value;
					}
					break;
				case 'language':
					if ( is_string( $value ) && preg_match( '/^[a-z0-9+#-]{1,20}$/', $value ) ) {
						$out['language'] = $value;
					}
					break;
				case 'colspan':
				case 'rowspan':
					$out[ $name ] = max( 1, min( 50, (int) $value ) );
					break;
				case 'colwidth':
					if ( is_array( $value ) ) {
						$out['colwidth'] = array_map( static fn( $one ): int => max( 20, min( 2000, (int) $one ) ), array_slice( $value, 0, 50 ) );
					}
					break;
				case 'tone':
					$out['tone'] = in_array( $value, array( 'info', 'warning', 'success', 'danger', 'note' ), true ) ? $value : 'info';
					break;
				case 'file':
				case 'doc':
					if ( ! is_string( $value ) || ! preg_match( '/^[0-9A-HJKMNP-TV-Z]{26}$/', $value ) ) {
						return null;
					}
					$out[ $name ] = $value;
					break;
				case 'block':
					if ( ! is_string( $value ) || ! preg_match( '/^[A-Za-z0-9_-]{1,40}$/', $value ) ) {
						return null;
					}
					$out['block'] = $value;
					break;
				case 'kind':
					$kinds = 'media' === $type ? array( 'image', 'video', 'audio', 'file' ) : self::MENTION_KINDS;
					if ( ! in_array( $value, $kinds, true ) ) {
						return null;
					}
					$out['kind'] = $value;
					break;
				case 'id':
					if ( ! is_string( $value ) || ! preg_match( '/^[0-9A-HJKMNP-TV-Z]{26}$/', $value ) ) {
						return null;
					}
					$out['id'] = $value;
					break;
				case 'caption':
				case 'alt':
				case 'label':
				case 'name':
					$out[ $name ] = mb_substr( sanitize_text_field( (string) $value ), 0, 300 );
					break;
				case 'count':
					$out['count'] = max( 2, min( 4, (int) $value ) );
					break;
				case 'height':
					$out['height'] = max( 120, min( 2000, (int) $value ) );
					break;
				case 'url':
					$url = self::address( (string) $value, true );
					// A share link pasted into a doc is framed the way the
					// Embeds area frames it.
					if ( '' !== $url ) {
						$url = self::address( Presets::convert( $url )['url'], true );
					}
					if ( '' === $url ) {
						return null;
					}
					$out['url'] = $url;
					break;
				case 'href':
					$url = self::address( (string) $value, false );
					if ( '' !== $url ) {
						$out['href'] = $url;
					}
					break;
			}
		}
		// What cannot mean anything without its attribute is dropped whole.
		foreach ( array(
			'media'   => 'file',
			'mention' => 'id',
			'embed'   => 'url',
			'synced'  => 'doc',
		) as $needs => $attr ) {
			if ( $type === $needs && ! isset( $out[ $attr ] ) ) {
				return null;
			}
		}
		if ( 'media' === $type && ! isset( $out['kind'] ) ) {
			$out['kind'] = 'file';
		}
		if ( 'mention' === $type && ! isset( $out['kind'] ) ) {
			return null;
		}
		return $out;
	}

	/**
	 * Marks, each checked.
	 *
	 * @param mixed $marks What was sent.
	 * @return array<int, array<string, mixed>>
	 */
	private function marks( $marks ): array {
		$out  = array();
		$seen = array();
		foreach ( is_array( $marks ) ? array_slice( $marks, 0, 10 ) : array() as $mark ) {
			$type = is_array( $mark ) ? (string) ( $mark['type'] ?? '' ) : '';
			if ( ! isset( self::MARKS[ $type ] ) || isset( $seen[ $type ] ) ) {
				continue;
			}
			$seen[ $type ] = true;
			$clean         = array( 'type' => $type );
			$attrs         = is_array( $mark['attrs'] ?? null ) ? $mark['attrs'] : array();
			if ( in_array( 'color', self::MARKS[ $type ], true ) && isset( $attrs['color'] ) ) {
				$color = self::color( (string) $attrs['color'] );
				if ( '' !== $color ) {
					$clean['attrs'] = array( 'color' => $color );
				}
			}
			if ( 'link' === $type ) {
				$href = self::address( (string) ( $attrs['href'] ?? '' ), false );
				if ( '' === $href ) {
					continue;
				}
				$clean['attrs'] = array( 'href' => $href );
			}
			if ( 'textStyle' === $type && empty( $clean['attrs'] ) ) {
				continue;
			}
			$out[] = $clean;
		}
		return $out;
	}

	/**
	 * A colour, as a hex code or one of the palette's names.
	 *
	 * @param string $value What was sent.
	 * @return string '' when it is not one.
	 */
	public static function color( string $value ): string {
		$value = strtolower( trim( $value ) );
		if ( preg_match( '/^#[0-9a-f]{3}([0-9a-f]{3})?$/', $value ) ) {
			return $value;
		}
		return in_array( $value, array( 'gray', 'red', 'orange', 'yellow', 'green', 'blue', 'purple', 'pink' ), true ) ? $value : '';
	}

	/**
	 * An address a doc may link to or show.
	 *
	 * @param string $value   What was sent.
	 * @param bool   $embed   Whether it will be shown in a frame (web only).
	 * @return string '' when it may not.
	 */
	public static function address( string $value, bool $embed ): string {
		$value = trim( $value );
		if ( '' === $value || strlen( $value ) > 2000 ) {
			return '';
		}
		// A place in the app or in the doc itself: a path or an anchor, never
		// a protocol-relative address that would leave the site.
		if ( ! $embed && preg_match( '~^(/(?!/)|#)[^\s<>"\'\\\\]*$~', $value ) ) {
			return $value;
		}
		// Anything else names its scheme, and the scheme is one of these:
		// esc_url_raw() alone lets "//elsewhere.example" through.
		$protocols = $embed ? array( 'https' ) : array( 'http', 'https', 'mailto', 'tel' );
		$scheme    = strtolower( (string) wp_parse_url( $value, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, $protocols, true ) ) {
			return '';
		}
		// A frame of this site would put its own pages — and whoever is
		// signed in to them — inside a doc anybody on the team can write.
		if ( $embed && strtolower( (string) wp_parse_url( $value, PHP_URL_HOST ) ) === strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
			return '';
		}
		return esc_url_raw( $value, $protocols );
	}
}
