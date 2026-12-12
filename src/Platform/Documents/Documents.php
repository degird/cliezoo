<?php
/**
 * What a document works out about itself, and what it refuses to do.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Documents;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Notifications\Notifier;
use Cliezoo\Platform\Numbering\Numbering;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;
use Cliezoo\Platform\Settings\WorkingDays;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * The rules of a document, in one place and at the way in to every write.
 */
final class Documents {

	/**
	 * Fields that may still be changed after a document has gone out.
	 *
	 * What the client read is frozen. These are not part of that: who owns
	 * the document, which deal it belongs to, and how it was answered are
	 * facts about the studio's own bookkeeping.
	 */
	private const AFTER_SENDING = array(
		'owner_id',
		'owner',
		'deal_id',
		'deal',
		'project_id',
		'project',
		'tags',
		'status',
		'viewed_at',
		'views',
		'accepted_at',
		'declined_at',
		'decided_name',
		'decided_email',
		'decline_reason',
	);

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin it reads its services from.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Today, where deliveries are counted: the zone set for documents, or
	 * the workspace's own.
	 *
	 * @return string Y-m-d.
	 */
	public function delivery_today(): string {
		$zone = (string) $this->plugin->settings()->get( 'documents', 'delivery_timezone', '' );
		if ( '' !== $zone && in_array( $zone, \DateTimeZone::listIdentifiers( \DateTimeZone::ALL_WITH_BC ), true ) ) {
			return ( new \DateTimeImmutable( 'now', new \DateTimeZone( $zone ) ) )->format( 'Y-m-d' );
		}
		return current_time( 'Y-m-d' );
	}

	/**
	 * Whether a document has run past the day it was open until.
	 *
	 * Worked out rather than stored, so a quote that lapsed at the weekend
	 * says so on Monday without anything having had to run.
	 *
	 * @param array<string, mixed> $row The document.
	 * @return bool
	 */
	public static function has_lapsed( array $row ): bool {
		$until = (string) ( $row['expires_on'] ?? '' );
		if ( '' === $until ) {
			return false;
		}
		// A document that was answered is not waiting for anybody, and a
		// draft has not been offered to anyone yet.
		if ( in_array( (string) ( $row['status'] ?? '' ), array( 'draft', 'accepted', 'declined', 'void', 'terminated', 'renewed' ), true ) ) {
			return false;
		}
		// Nor one approved or waiting for approval that has not gone out:
		// read as expired, it disagreed with a list filtered by status,
		// which only lapses what was sent (F-0156).
		if ( empty( $row['sent_at'] ) ) {
			return false;
		}
		// The studio's day, as everything else about a document's dates is:
		// in UTC a Los Angeles quote closed at five in the afternoon of its
		// last day, and a Sydney one stayed open a day too long.
		return $until < current_time( 'Y-m-d' );
	}

	/**
	 * Writes down that sent documents past their date have expired, so a
	 * list filtered or counted by status, and the numbers on the dashboard,
	 * agree with what each one says when read. A sent document's date cannot
	 * move, so nothing written here has to be taken back. Run before
	 * documents are listed or counted.
	 *
	 * @return void
	 */
	public function lapse(): void {
		global $wpdb;
		$table = $this->plugin->service( 'documents' )->entity()->table();
		// The ones about to lapse, so each can be said to have (E-0009).
		$going = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table comes from the entity definition.
				"SELECT * FROM {$table} WHERE sent_at IS NOT NULL AND status IN ('sent','viewed') AND expires_on IS NOT NULL AND expires_on < %s LIMIT 500",
				current_time( 'Y-m-d' )
			),
			ARRAY_A
		);
		if ( ! $going ) {
			return;
		}
		$ids = array_map( 'intval', array_column( $going, 'id' ) );
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The table comes from the entity definition; one placeholder per id.
				"UPDATE {$table} SET status = 'expired' WHERE id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ") AND status IN ('sent','viewed')",
				$ids
			)
		);
		foreach ( $going as $before ) {
			/**
			 * A sent document passed its date without an answer, and is now
			 * expired. Written straight to the record, so no update hook
			 * hears it; this does.
			 *
			 * @param array $before The document as it was.
			 */
			do_action( 'cliezoo_document_expired', $before );
		}
	}

	/**
	 * Refuses a change to what a client has already read.
	 *
	 * @param array<string, mixed> $row   The document as it stands.
	 * @param array<string, mixed> $input What is being changed.
	 * @return void
	 * @throws ActionError When the document has gone out.
	 */
	public static function must_be_open( array $row, array $input ): void {
		if ( empty( $row['sent_at'] ) ) {
			return;
		}
		$wanted = array_diff_key( $input, array_flip( self::AFTER_SENDING ) );
		if ( ! $wanted ) {
			return;
		}
		throw ActionError::conflict(
			__(
				'This has been sent, so what it says cannot change. Copy it and send the new one — the client agreed to the words they read.',
				'cliezoo'
			)
		);
	}

	/**
	 * Everything a document decides about itself before it is written.
	 *
	 * @param array<string, mixed>      $data     What is about to be saved.
	 * @param array<string, mixed>      $input    What was asked for.
	 * @param array<string, mixed>|null $existing The row as it stands.
	 * @return array<string, mixed>
	 * @throws ActionError When the content is not blocks this engine knows.
	 */
	public function work_out( array $data, array $input, ?array $existing ): array {
		$row  = is_array( $existing ) ? array_merge( $existing, $data ) : $data;
		$kind = (string) ( $row['kind'] ?? 'quote' );

		// Its people and its work are its client's. A quote for one client
		// addressed to somebody at another was sent to them, prices and all.
		$client = (int) ( $row['client_id'] ?? 0 );
		if ( $client > 0 ) {
			foreach (
				array(
					'contact_id' => array( 'contacts', __( 'That person is not one of this client’s contacts.', 'cliezoo' ) ),
					'project_id' => array( 'projects', __( 'That project is another client’s.', 'cliezoo' ) ),
					'deal_id'    => array( 'deals', __( 'That deal is another client’s.', 'cliezoo' ) ),
				) as $column => $about
			) {
				$changed = array_key_exists( $column, $data ) || array_key_exists( 'client_id', $data );
				$id      = (int) ( $row[ $column ] ?? 0 );
				if ( ! $changed || $id <= 0 || ! $this->plugin->entities()->has( $about[0] ) ) {
					continue;
				}
				$linked = $this->plugin->service( $about[0] )->repository()->find( $id );
				$owner  = is_array( $linked ) ? (int) ( $linked['client_id'] ?? 0 ) : 0;
				// A project or deal of nobody's is anybody's; a contact is
				// always somebody's.
				if ( ( $owner > 0 || 'contacts' === $about[0] ) && $owner !== $client ) {
					throw ActionError::validation( $about[1] );
				}
			}
		}

		// What it is was decided when it was numbered. A quote turned into a
		// contract would carry a QUO- number on a signed agreement, and the
		// two are different pieces of paper to everybody who reads them.
		if ( null !== $existing
			&& array_key_exists( 'kind', $input )
			&& (string) $input['kind'] !== (string) $existing['kind'] ) {
			throw ActionError::validation(
				__( 'A document keeps the kind it was numbered as. Copy it as the other kind instead.', 'cliezoo' )
			);
		}

		// Its number comes from its kind, allocated once. A quote and a
		// contract are two different pieces of paper and an accountant asking
		// about "14" means one of them.
		if ( null === $existing && empty( $row['number'] ) ) {
			$series         = DocumentsModule::kinds()[ $kind ] ?? 'QUO';
			$data['number'] = $this->plugin->get( Numbering::class )->next( $series );
		}

		// A kind with a default template starts from its words rather than
		// from a blank page, unless the words were given.
		if ( null === $existing && ! array_key_exists( 'content', $input ) ) {
			$start = $this->plugin->get( DocumentTemplates::class )->default_for( $kind );
			if ( $start ) {
				$input['content'] = $start['blocks'];
				if ( '' !== (string) ( $start['terms'] ?? '' ) && ! array_key_exists( 'terms_text', $input ) ) {
					$data['terms_text'] = (string) $start['terms'];
				}
			}
		}

		// Blocks this engine can draw, or none. A block type nothing can
		// render is a blank page on the one screen that matters.
		//
		// Written back as JSON rather than as an array: what reaches the
		// repository reaches the database, and a column handed a PHP array is
		// a write the database cannot make sense of.
		$blocks = null;
		if ( array_key_exists( 'content', $input ) ) {
			$blocks          = self::clean_blocks( $input['content'] );
			$data['content'] = (string) wp_json_encode( $blocks );
		}

		// The page it is laid out for, from the workspace unless it says.
		if ( null === $existing && empty( $row['page'] ) ) {
			$data['page'] = (string) wp_json_encode(
				array(
					'size'      => (string) $this->plugin->settings()->get( 'documents', 'page_size', 'a4' ),
					'landscape' => (bool) $this->plugin->settings()->get( 'documents', 'page_landscape', false ),
				)
			);
		}

		// A page somebody chose: kept to the sizes this engine can lay out,
		// and written as JSON for the same reason the blocks are. An unknown
		// size would be a document drawn at a width nothing can print.
		if ( array_key_exists( 'page', $input ) ) {
			$said = $input['page'];
			if ( is_string( $said ) ) {
				$said = json_decode( $said, true );
			}
			if ( ! is_array( $said ) ) {
				throw ActionError::validation( __( 'A page has a size and a direction.', 'cliezoo' ) );
			}
			$size = (string) ( $said['size'] ?? 'a4' );
			if ( ! in_array( $size, DocumentsModule::pages(), true ) ) {
				throw ActionError::validation(
					sprintf(
						/* translators: %s: a page size that was sent. */
						__( 'This site cannot lay a document out on "%s".', 'cliezoo' ),
						$size
					)
				);
			}
			$page = array(
				'size'      => $size,
				'landscape' => ! empty( $said['landscape'] ),
			);
			// A size of the studio's own, in millimetres, within what a
			// printer or a screen can still make sense of.
			if ( 'custom' === $size ) {
				foreach ( array( 'width', 'height' ) as $side ) {
					$mm = (int) ( $said[ $side ] ?? 0 );
					if ( $mm < 50 || $mm > 1200 ) {
						throw ActionError::validation( __( 'A page of your own is between 50 and 1,200 millimetres each way.', 'cliezoo' ) );
					}
					$page[ $side ] = $mm;
				}
			}
			$data['page'] = (string) wp_json_encode( $page );
		}

		// How long it stays open. A studio that set nought means documents do
		// not expire, which is a choice; a studio that set thirty means this
		// one lapses in thirty days unless somebody says otherwise.
		if ( null === $existing && empty( $row['expires_on'] ) ) {
			$days = (int) $this->plugin->settings()->get( 'documents', 'open_for_days', 30 );
			if ( $days > 0 ) {
				$data['expires_on'] = wp_date( 'Y-m-d', time() + $days * DAY_IN_SECONDS );
			}
		}

		// What it says at the bottom, and what it is agreed under, from the
		// workspace's own defaults — copied onto the document rather than read
		// from settings later, so changing the default does not change what
		// somebody already sent.
		if ( null === $existing ) {
			foreach ( array( 'footer', 'terms_text' ) as $part ) {
				// $data first: a default template's terms were set on it
				// after $row was read, and must not be written over.
				if ( '' === (string) ( $data[ $part ] ?? $row[ $part ] ?? '' ) ) {
					$said = (string) $this->plugin->settings()->get( 'documents', $part, '' );
					if ( '' !== $said ) {
						$data[ $part ] = $said;
					}
				}
			}
			if ( ! array_key_exists( 'approval_needed', $input ) ) {
				$data['approval_needed'] = (bool) $this->plugin->settings()->get( 'documents', 'approval_required', false );
			}
		}

		// What it is worth. For a document with a priced table, the sum of
		// that table — never a figure typed beside it, because two numbers
		// for one price is how a client is quoted one thing and invoiced
		// another.
		// The blocks as they will be stored, whether they arrived in this
		// write or were already there.
		if ( null === $blocks ) {
			$blocks = $this->blocks_of( $row );
		}
		$priced = self::priced_total( $this->priced_blocks( $row, (array) $blocks ) );
		if ( null !== $priced ) {
			$data['value'] = $priced;
		}

		if ( empty( $row['currency'] ) ) {
			$data['currency'] = $this->currency_for( $row );
		}

		// An approval is of the price that was approved. Changed after that,
		// it is asked for again: otherwise a quote approved at five thousand
		// goes out at fifty on the strength of it.
		if ( null !== $existing && ! empty( $existing['approved_at'] ) && empty( $existing['sent_at'] ) ) {
			foreach ( array( 'value', 'currency', 'content' ) as $column ) {
				if ( array_key_exists( $column, $data ) && strval( $data[ $column ] ) !== strval( $existing[ $column ] ?? '' ) ) {
					$data['approved_at'] = null;
					$data['approved_by'] = null;
					if ( 'approved' === (string) $existing['status'] ) {
						$data['status'] = 'draft';
					}
					break;
				}
			}
		}

		return $data;
	}

	/**
	 * The blocks, checked and tidied.
	 *
	 * @param mixed $content What was sent.
	 * @return array<int, array<string, mixed>>
	 * @throws ActionError When a block is not one this engine knows.
	 */
	public static function clean_blocks( $content ): array {
		if ( null === $content || '' === $content ) {
			return array();
		}
		// A list either way: the browser sends one, and anything that has
		// already been through a json column sends the same list as text.
		if ( is_string( $content ) ) {
			$content = json_decode( $content, true );
		}
		if ( ! is_array( $content ) ) {
			throw ActionError::validation( __( 'A document is a list of blocks.', 'cliezoo' ) );
		}

		$allowed    = DocumentsModule::blocks();
		$signatures = 0;
		$fields     = 0;
		$out        = array();
		foreach ( $content as $block ) {
			if ( ! is_array( $block ) ) {
				throw ActionError::validation( __( 'Every block has a type and its own settings.', 'cliezoo' ) );
			}
			$type = (string) ( $block['type'] ?? '' );
			if ( ! in_array( $type, $allowed, true ) ) {
				throw ActionError::validation(
					sprintf(
						/* translators: %s: a block type that was sent. */
						__( 'This site cannot draw a "%s" block, so it will not store one: a client would be shown a blank page.', 'cliezoo' ),
						$type
					)
				);
			}
			// How it looks, where it differs from the page: checked here
			// rather than trusted, since it is drawn for a client and printed.
			$style = self::clean_style( is_array( $block['style'] ?? null ) ? $block['style'] : array() );
			unset( $block['style'] );
			if ( $style ) {
				$block['style'] = $style;
			}
			if ( 'text' === $type ) {
				// Formatted words, where the block has them: the plain text
				// beside them is what search, emails and the AI read.
				$doc = RichText::clean( $block['doc'] ?? null );
				unset( $block['doc'] );
				if ( $doc ) {
					$block['doc']  = $doc;
					$block['text'] = trim( RichText::plain( $doc ) );
				}
			}
			// Shown only when something is known — a purchase-order number,
			// a contact — or only when it is not.
			$when   = (string) ( $block['show_if'] ?? '' );
			$unless = ! empty( $block['show_unless'] );
			unset( $block['show_if'], $block['show_unless'] );
			if ( 1 === preg_match( '/^[a-z_]+(?:\.[a-z0-9_]+){1,3}$/', $when ) ) {
				$block['show_if'] = $when;
				if ( $unless ) {
					$block['show_unless'] = true;
				}
			}
			if ( 'band' === $type ) {
				// What the band names: the time it takes, when it is done,
				// and what it comes to — the last two worked out, never typed.
				$block['show']      = array_values( array_intersect( array( 'timeframe', 'delivery', 'total' ), array_map( 'strval', (array) ( $block['show'] ?? array( 'timeframe', 'delivery', 'total' ) ) ) ) );
				$block['timeframe'] = mb_substr( wp_strip_all_tags( (string) ( $block['timeframe'] ?? '' ) ), 0, 120 );
				unset( $block['facts'] );
			}
			if ( 'signature' === $type ) {
				// Numbered in the order they appear, so "Signature 2" means the
				// same block on the screen, the client's page and the PDF; and
				// for whom, the studio or the client, when the studio says.
				$block['number'] = ++$signatures;
				$block['role']   = in_array( (string) ( $block['role'] ?? '' ), array( 'client', 'us' ), true ) ? (string) $block['role'] : '';
				// What a signer writes beside their signature.
				$block['ask'] = array_values( array_intersect( array( 'title', 'company' ), array_map( 'strval', (array) ( $block['ask'] ?? array() ) ) ) );
			}
			if ( 'field' === $type ) {
				$block = DocumentFields::clean_block( $block, ++$fields );
			}
			// A link or a picture goes to a web address, never a script.
			if ( in_array( $type, array( 'video', 'embed', 'attachment', 'image' ), true ) && array_key_exists( 'url', $block ) ) {
				$block['url'] = is_scalar( $block['url'] ) ? esc_url_raw( (string) $block['url'], array( 'http', 'https' ) ) : '';
			}
			$out[] = $block;
		}
		return $out;
	}

	/**
	 * A block's look, checked: only what the page and the PDF both draw.
	 *
	 * @param array<string, mixed> $style What was sent.
	 * @return array<string, mixed> Only the parts that were set.
	 */
	public static function clean_style( array $style ): array {
		$out    = array();
		$colour = static fn( $value ): string => 1 === preg_match( '/^#[0-9a-fA-F]{6}$/', (string) $value ) ? strtolower( (string) $value ) : '';
		$within = static fn( $value, int $low, int $high ): ?int => is_numeric( $value ) ? max( $low, min( $high, (int) $value ) ) : null;

		if ( in_array( (string) ( $style['align'] ?? '' ), array( 'start', 'center', 'end', 'justify' ), true ) ) {
			$out['align'] = (string) $style['align'];
		}
		foreach ( array( 'color', 'background' ) as $part ) {
			if ( '' !== $colour( $style[ $part ] ?? '' ) ) {
				$out[ $part ] = $colour( $style[ $part ] );
				$opacity      = $within( $style[ $part . '_opacity' ] ?? null, 0, 100 );
				if ( null !== $opacity && 100 !== $opacity ) {
					$out[ $part . '_opacity' ] = $opacity;
				}
			}
		}
		foreach ( array(
			'size'    => array( 8, 72 ),
			'width'   => array( 25, 100 ),
			'padding' => array( 0, 48 ),
		) as $part => $range ) {
			$value = $within( $style[ $part ] ?? null, $range[0], $range[1] );
			if ( null !== $value ) {
				$out[ $part ] = $value;
			}
		}
		if ( isset( $out['width'] ) && 100 === $out['width'] ) {
			unset( $out['width'] );
		}
		// The families the page and the PDF both carry: the workspace's own
		// type, and a fixed-width one. More come through cliezoo_pdf_fonts.
		if ( 'mono' === (string) ( $style['font'] ?? '' ) ) {
			$out['font'] = 'mono';
		}
		if ( 'bold' === (string) ( $style['weight'] ?? '' ) ) {
			$out['weight'] = 'bold';
		}
		if ( ! empty( $style['border'] ) ) {
			$out['border'] = true;
		}
		return $out;
	}

	/**
	 * What a document's priced tables come to, or null when it has none.
	 *
	 * Worked out in one place and in this order: each line, less its own
	 * discount, plus its own tax; then the block's discount; then the block's
	 * tax. The order matters and is the ordinary one — a tax charged on a
	 * discount nobody gave is a bill a client is right to argue with.
	 *
	 * @param mixed $content The blocks.
	 * @return int|null In minor units.
	 */
	public static function priced_total( $content ): ?int {
		if ( ! is_array( $content ) ) {
			return null;
		}
		$found = false;
		$total = 0;
		foreach ( $content as $block ) {
			if ( ! is_array( $block ) || 'pricing' !== (string) ( $block['type'] ?? '' ) ) {
				continue;
			}
			$found  = true;
			$total += self::block_total( $block );
		}
		return $found ? $total : null;
	}

	/**
	 * The lines of a priced block that count towards its price.
	 *
	 * @param array<string, mixed> $block The block.
	 * @return array<int, array<string, mixed>>
	 */
	public static function counted_rows( array $block ): array {
		$rows   = array_values( array_filter( (array) ( $block['rows'] ?? array() ), 'is_array' ) );
		$choose = ! empty( $block['choose_one'] );
		// Of alternatives, the one per group the client chose — or, until they
		// have, the first. Counting two would quote for something nobody asked.
		$picked = array();
		if ( $choose ) {
			foreach ( $rows as $at => $line ) {
				$group = (string) ( $line['group'] ?? 'default' );
				if ( ! isset( $picked[ $group ] ) || ( ! empty( $line['chosen'] ) && empty( $rows[ $picked[ $group ] ]['chosen'] ) ) ) {
					$picked[ $group ] = $at;
				}
			}
		}
		$out = array();
		foreach ( $rows as $at => $line ) {
			if ( $choose ) {
				if ( $picked[ (string) ( $line['group'] ?? 'default' ) ] === $at ) {
					$out[] = $line;
				}
				continue;
			}
			// An optional extra is not a price anybody agreed until the
			// client puts it in.
			if ( ! empty( $line['optional'] ) && empty( $line['chosen'] ) ) {
				continue;
			}
			$out[] = $line;
		}
		return $out;
	}

	/**
	 * The blocks with what the client chose written in: the extras they put
	 * in, and of alternatives the one they took.
	 *
	 * @param array<int, mixed>        $blocks  The blocks as sent.
	 * @param array<int|string, mixed> $choices Block position => the rows chosen, by position.
	 * @return array<int, mixed>
	 * @throws ActionError When a choice is not one the document offered.
	 */
	public static function with_choices( array $blocks, array $choices ): array {
		$wrong = static fn(): ActionError => ActionError::validation(
			__( 'That is not one of the choices this offers. Reload the page and choose again.', 'cliezoo' )
		);
		foreach ( $choices as $at => $picks ) {
			$at = (int) $at;
			if ( ! is_array( $blocks[ $at ] ?? null ) || 'pricing' !== (string) ( $blocks[ $at ]['type'] ?? '' ) || ! is_array( $picks ) ) {
				throw $wrong();
			}
			$rows  = (array) ( $blocks[ $at ]['rows'] ?? array() );
			$picks = array_values( array_unique( array_map( 'intval', $picks ) ) );
			foreach ( $picks as $pick ) {
				if ( ! is_array( $rows[ $pick ] ?? null ) ) {
					throw $wrong();
				}
			}
			if ( ! empty( $blocks[ $at ]['choose_one'] ) ) {
				// One pick in each group of alternatives, no more and no fewer.
				$groups = array();
				foreach ( $rows as $line ) {
					if ( is_array( $line ) ) {
						$groups[ (string) ( $line['group'] ?? 'default' ) ] = 0;
					}
				}
				foreach ( $picks as $pick ) {
					++$groups[ (string) ( $rows[ $pick ]['group'] ?? 'default' ) ];
				}
				if ( array( 1 ) !== array_values( array_unique( $groups ) ) ) {
					throw ActionError::validation( __( 'Choose one of the options — one, not more.', 'cliezoo' ) );
				}
				foreach ( $rows as $index => $line ) {
					if ( is_array( $line ) ) {
						$rows[ $index ]['chosen'] = in_array( $index, $picks, true );
					}
				}
			} else {
				foreach ( $picks as $pick ) {
					if ( empty( $rows[ $pick ]['optional'] ) ) {
						throw $wrong();
					}
				}
				foreach ( $rows as $index => $line ) {
					if ( is_array( $line ) && ! empty( $line['optional'] ) ) {
						$rows[ $index ]['chosen'] = in_array( $index, $picks, true );
					}
				}
			}
			$blocks[ $at ]['rows'] = $rows;
		}
		return $blocks;
	}

	/**
	 * What one priced block comes to.
	 *
	 * @param array<string, mixed> $block The block.
	 * @return int In minor units.
	 */
	public static function block_total( array $block ): int {
		return self::block_parts( $block )['total'];
	}

	/**
	 * What one priced line comes to: quantity times rate, less its own
	 * discount, plus its own tax.
	 *
	 * @param array<string, mixed> $line The line.
	 * @return int In minor units.
	 */
	public static function line_total( array $line ): int {
		$quantity = (float) ( $line['quantity'] ?? 1 );
		$rate     = (int) ( $line['rate'] ?? 0 );
		$sum      = (int) round( $quantity * $rate );
		$sum      = self::less( $sum, $line['discount'] ?? null, (string) ( $line['discount_type'] ?? 'percent' ) );
		return $sum + self::plus_tax( $sum, $line['tax'] ?? null );
	}

	/**
	 * A priced block worked out in its parts, for a page that shows them:
	 * the counted lines' sum, the block's discount and tax, and the total.
	 *
	 * @param array<string, mixed> $block The block.
	 * @return array{subtotal: int, discount: int, tax: int, total: int}
	 */
	public static function block_parts( array $block ): array {
		$sum = 0;
		foreach ( self::counted_rows( $block ) as $line ) {
			$sum += self::line_total( $line );
		}
		$less = self::less( $sum, $block['discount'] ?? null, (string) ( $block['discount_type'] ?? 'percent' ) );
		$tax  = self::plus_tax( $less, $block['tax'] ?? null );
		return array(
			'subtotal' => $sum,
			'discount' => $sum - $less,
			'tax'      => $tax,
			// Never below nothing. A discount larger than the price is
			// somebody's typing mistake, and a negative quote is not a thing.
			'total'    => max( 0, $less + $tax ),
		);
	}

	/**
	 * An amount with a discount taken off it.
	 *
	 * @param int    $amount What it was, in minor units.
	 * @param mixed  $off    How much off: a percentage, or an amount.
	 * @param string $how    percent or fixed.
	 * @return int
	 */
	private static function less( int $amount, $off, string $how = 'percent' ): int {
		if ( null === $off || '' === $off ) {
			return $amount;
		}
		$off = (float) $off;
		if ( $off <= 0 ) {
			return $amount;
		}
		if ( 'fixed' === $how ) {
			return (int) max( 0, $amount - (int) round( $off ) );
		}
		return (int) max( 0, $amount - (int) round( $amount * min( 100, $off ) / 100 ) );
	}

	/**
	 * The tax on an amount.
	 *
	 * @param int   $amount The amount, in minor units.
	 * @param mixed $rate   The rate, as a percentage.
	 * @return int
	 */
	private static function plus_tax( int $amount, $rate ): int {
		if ( null === $rate || '' === $rate ) {
			return 0;
		}
		$rate = (float) $rate;
		if ( $rate <= 0 ) {
			return 0;
		}
		return (int) round( $amount * $rate / 100 );
	}

	/**
	 * The priced lines of a document, as invoice lines.
	 *
	 * Used when an accepted document becomes an invoice: the client agreed to
	 * these lines at these prices, and typing them again into an invoice is
	 * how the bill stops matching the quote.
	 *
	 * @param array<int, array<string, mixed>> $blocks The blocks.
	 * @return array<int, array<string, mixed>>
	 */
	public static function priced_lines( array $blocks ): array {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || 'pricing' !== (string) ( $block['type'] ?? '' ) ) {
				continue;
			}
			foreach ( self::counted_rows( $block ) as $line ) {
				$out[] = array(
					'title'          => (string) ( $line['title'] ?? '' ),
					'quantity'       => (float) ( $line['quantity'] ?? 1 ),
					'rate'           => (int) ( $line['rate'] ?? 0 ),
					'product'        => is_string( $line['product'] ?? null ) && preg_match( '/^[0-9A-HJKMNP-TV-Z]{26}$/', $line['product'] ) ? $line['product'] : '',
					'discount_value' => (float) ( $line['discount'] ?? 0 ),
					'discount_type'  => 'fixed' === (string) ( $line['discount_type'] ?? 'percent' )
						? 'fixed'
						: 'percent',
				);
			}
		}
		return $out;
	}

	/**
	 * The blocks that are priced: those its reader sees. A table shown only
	 * when something is known about the client was left out of the page and
	 * of the price band, and counted in the value, the email and the invoice.
	 *
	 * @param array<string, mixed>             $row    The document.
	 * @param array<int, array<string, mixed>> $blocks Its blocks.
	 * @return array<int, array<string, mixed>>
	 */
	public function priced_blocks( array $row, array $blocks ): array {
		foreach ( $blocks as $block ) {
			if ( is_array( $block ) && '' !== (string) ( $block['show_if'] ?? '' ) ) {
				return DocumentSending::shown( $blocks, $this->plugin->get( DocumentSending::class )->variables( $row ) );
			}
		}
		return $blocks;
	}

	/**
	 * What a document's priced blocks add to their lines, for the invoice
	 * made from it: the blocks' discounts, and the taxes (each line's own
	 * and each block's), by rate. Carried as amounts, so the invoice comes
	 * to what the client agreed to; the lines alone came to less.
	 *
	 * @param array<int, array<string, mixed>> $blocks The blocks.
	 * @return array{discount: int, taxes: array<string, int>}
	 */
	public static function priced_extras( array $blocks ): array {
		$discount = 0;
		$taxes    = array();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || 'pricing' !== (string) ( $block['type'] ?? '' ) ) {
				continue;
			}
			foreach ( self::counted_rows( $block ) as $line ) {
				$net = (int) round( (float) ( $line['quantity'] ?? 1 ) * (int) ( $line['rate'] ?? 0 ) );
				$net = self::less( $net, $line['discount'] ?? null, (string) ( $line['discount_type'] ?? 'percent' ) );
				$tax = self::plus_tax( $net, $line['tax'] ?? null );
				if ( $tax > 0 ) {
					$rate           = (string) (float) $line['tax'];
					$taxes[ $rate ] = ( $taxes[ $rate ] ?? 0 ) + $tax;
				}
			}
			$parts     = self::block_parts( $block );
			$discount += $parts['discount'];
			if ( $parts['tax'] > 0 ) {
				$rate           = (string) (float) $block['tax'];
				$taxes[ $rate ] = ( $taxes[ $rate ] ?? 0 ) + $parts['tax'];
			}
		}
		return array(
			'discount' => $discount,
			'taxes'    => $taxes,
		);
	}

	/**
	 * Which currency a document is in.
	 *
	 * @param array<string, mixed> $row The document.
	 * @return string
	 */
	private function currency_for( array $row ): string {
		$client = (int) ( $row['client_id'] ?? 0 );
		if ( $client > 0 ) {
			$found = $this->plugin->service( 'clients' )->repository()->find( $client );
			if ( is_array( $found ) && ! empty( $found['currency'] ) ) {
				return (string) $found['currency'];
			}
		}
		return (string) $this->plugin->settings()->get( 'workspace', 'currency', 'USD' );
	}

	/**
	 * Tells each owner about the documents out with a client that close in
	 * the next three days and have not been answered, once for each date.
	 *
	 * A quote that lapses unanswered is a sale that quietly went; three days
	 * is time to ring. Run daily.
	 *
	 * @param string $today The day, as Y-m-d; today when empty.
	 * @return int How many documents were told about.
	 */
	public function alert_expiring( string $today = '' ): int {
		$today = '' !== $today ? $today : current_time( 'Y-m-d' );
		$until = gmdate( 'Y-m-d', (int) strtotime( $today . ' +3 days' ) );
		$docs  = $this->plugin->service( 'documents' );
		global $wpdb;
		$table = $docs->entity()->table();
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table comes from the entity definition.
				"SELECT * FROM {$table} WHERE deleted_at IS NULL AND sent_at IS NOT NULL AND status IN ('sent','viewed') AND expires_on IS NOT NULL AND expires_on >= %s AND expires_on <= %s LIMIT 500",
				$today,
				$until
			),
			ARRAY_A
		);
		$notifier = $this->plugin->get( \Cliezoo\Platform\Notifications\Notifier::class );
		foreach ( $rows as $row ) {
			$owner = (int) ( $row['owner_id'] ?? 0 );
			do_action(
				'cliezoo_notify',
				'document.expiring',
				$owner > 0 ? array( $owner ) : $notifier->admins(),
				array(
					'title'  => sprintf(
						/* translators: 1: a document, 2: a date. */
						__( '%1$s closes on %2$s, unanswered', 'cliezoo' ),
						(string) $row['name'],
						(string) $row['expires_on']
					),
					'entity' => $docs->entity(),
					'row'    => $row,
					'dedupe' => 'document.expiring:' . (string) $row['uid'] . ':' . (string) $row['expires_on'],
				)
			);
		}
		return count( $rows );
	}

	/**
	 * Says somebody read it, once for the record and once for the count.
	 *
	 * The first time is the fact that matters — "sent four days ago, never
	 * opened" is a different conversation from "read three times" — so it is
	 * kept separately from the tally.
	 *
	 * @param array<string, mixed> $row  The document row.
	 * @param string               $who  Whose link it was, where that is known.
	 * @param string               $link The link's uid it was opened through.
	 * @return void
	 */
	public function was_read( array $row, string $who = '', string $link = '' ): void {
		$this->plugin->get( DocumentEvents::class )->viewed( $row, $link, $who );
		$service = $this->plugin->service( 'documents' );
		$now     = gmdate( 'Y-m-d H:i:s' );
		$values  = array(
			'views'          => (int) ( $row['views'] ?? 0 ) + 1,
			'last_viewed_at' => $now,
		);
		if ( empty( $row['viewed_at'] ) ) {
			$values['viewed_at'] = $now;
		}
		// Read before the stamp moves, so "the same reading" is measured
		// from the open before this one.
		$this->plugin->get( DocumentTrail::class )->opened( $row, $who );
		// Sent and then read: the status follows, unless it has already been
		// answered, in which case reading it again changes nothing.
		if ( 'sent' === (string) ( $row['status'] ?? '' ) ) {
			$values['status'] = 'viewed';
		}
		$service->repository()->update( (int) $row['id'], $values );

		/**
		 * A client opened a document.
		 *
		 * @param array $row The document row as it was.
		 */
		do_action( 'cliezoo_document_viewed', $row );
	}

	/**
	 * Records the answer a client gave.
	 *
	 * @param array<string, mixed> $row  The document row.
	 * @param string               $said accepted or declined.
	 * @param array<string, mixed> $by   name, email, reason.
	 * @return array<string, mixed> The document row as it now is.
	 * @throws ActionError When it cannot be answered.
	 */
	public function was_answered( array $row, string $said, array $by = array() ): array {
		if ( ! in_array( $said, array( 'accepted', 'declined' ), true ) ) {
			throw ActionError::validation( __( 'A document is accepted or declined.', 'cliezoo' ) );
		}
		if ( empty( $row['sent_at'] ) ) {
			throw ActionError::validation(
				__( 'This has not been sent to anybody yet, so nobody can have answered it.', 'cliezoo' )
			);
		}
		// The page offers no accept button, and the answer is not taken by
		// another way in either.
		if ( array_key_exists( 'show_accept', $row ) && null !== $row['show_accept'] && ! (bool) $row['show_accept'] ) {
			throw ActionError::validation(
				__( 'This one is not answered on the page. Reply to whoever sent it.', 'cliezoo' )
			);
		}
		if ( in_array( (string) $row['status'], array( 'accepted', 'declined', 'void', 'terminated', 'renewed' ), true ) ) {
			throw ActionError::conflict(
				__( 'This has already been answered. Copy it if the conversation has moved on.', 'cliezoo' )
			);
		}
		if ( self::has_lapsed( $row ) ) {
			throw ActionError::conflict(
				__( 'This closed on its expiry date. Reopen it or send a new one — a price nobody still offers is not a price to agree to.', 'cliezoo' )
			);
		}

		$now    = gmdate( 'Y-m-d H:i:s' );
		$values = array(
			'status'         => $said,
			'decided_name'   => mb_substr( trim( (string) ( $by['name'] ?? '' ) ), 0, 190 ),
			'decided_email'  => sanitize_email( (string) ( $by['email'] ?? '' ) ),
			'accepted_at'    => 'accepted' === $said ? $now : null,
			'declined_at'    => 'declined' === $said ? $now : null,
			'decline_reason' => 'declined' === $said
				? mb_substr( trim( (string) ( $by['reason'] ?? '' ) ), 0, 400 )
				: '',
		);
		// A turnaround becomes a date the day it is agreed: counted in the
		// studio's working days, from the studio's today.
		$turnaround = (int) ( $row['turnaround_days'] ?? 0 );
		if ( 'accepted' === $said && $turnaround > 0 ) {
			$values['delivery_on'] = ( new WorkingDays( $this->plugin ) )->add( $this->delivery_today(), $turnaround );
		}

		// What they wrote into the fields, in the act of accepting: against
		// the frozen copy, which is what they read.
		if ( 'accepted' === $said ) {
			$values['filled'] = (string) wp_json_encode(
				DocumentFields::take(
					self::frozen_blocks( $row, $this->blocks_of( $row ) ),
					DocumentFields::filled_of( $row ),
					is_array( $by['fields'] ?? null ) ? $by['fields'] : array(),
					'client',
					(string) ( $by['name'] ?? '' )
				)
			);
		}

		// What the client chose is what they agreed to: written into the
		// document's blocks, which an invoice is made from, and its value.
		// Not into the snapshot, which is what they read and what any
		// signature is fingerprinted against.
		if ( 'accepted' === $said ) {
			$working = $this->blocks_of( $row );
			$blocks  = ! empty( $by['choices'] ) && is_array( $by['choices'] ) ? self::with_choices( $working, $by['choices'] ) : $working;
			/**
			 * The blocks as accepted, after the client's choices: an add-on
			 * may write in more of what the client decided (quantities they
			 * were allowed to change, say), checked against what was offered.
			 * It throws an ActionError to refuse.
			 *
			 * @param array $blocks The blocks with the client's choices.
			 * @param array $row    The document.
			 * @param array $by     What the client sent with the answer.
			 */
			$blocks = (array) apply_filters( 'cliezoo_document_accepted_blocks', $blocks, $row, $by );
			if ( $blocks !== $working ) {
				$values['content'] = (string) wp_json_encode( $blocks );
				$priced            = self::priced_total( $this->priced_blocks( $row, $blocks ) );
				if ( null !== $priced ) {
					$values['value'] = $priced;
				}
			}
		}

		// Claimed once: two presses arriving together both passed the look
		// above, and both wrote the answer and set off everything that
		// follows it (G-0269). Only the one that moves the status from what
		// was read goes on.
		global $wpdb;
		$table   = $this->plugin->entities()->get( 'documents' )->table();
		$claimed = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the entity registry.
			$wpdb->prepare( "UPDATE {$table} SET status = %s WHERE id = %d AND status = %s", $said, (int) $row['id'], (string) $row['status'] )
		);
		if ( 1 !== $claimed ) {
			throw ActionError::conflict(
				__( 'This has already been answered. Copy it if the conversation has moved on.', 'cliezoo' )
			);
		}
		$this->plugin->service( 'documents' )->repository()->update( (int) $row['id'], $values );
		$fresh = (array) $this->plugin->service( 'documents' )->repository()->find( (int) $row['id'] );

		/**
		 * A client answered a document.
		 *
		 * @param array  $document The document row.
		 * @param string $said     accepted or declined.
		 * @param array  $by       What they gave with it.
		 * @param array  $before   The row as it was before the answer.
		 */
		do_action( 'cliezoo_document_answered', $fresh, $said, $by, $row );

		$who = trim( (string) ( $by['name'] ?? '' ) );
		$this->plugin->get( DocumentTrail::class )->add(
			$fresh,
			$said,
			'accepted' === $said
				/* translators: %s: who accepted it. */
				? sprintf( __( 'Accepted by %s', 'cliezoo' ), '' !== $who ? $who : __( 'the client', 'cliezoo' ) )
				/* translators: %s: who declined it. */
				: sprintf( __( 'Declined by %s', 'cliezoo' ), '' !== $who ? $who : __( 'the client', 'cliezoo' ) )
		);

		return $fresh;
	}

	/**
	 * Calls a document off for good.
	 *
	 * `void` was in the status enum from the start and four separate guards
	 * honoured it — a void document cannot be signed, cannot be answered, and
	 * stops its reminders — and **nothing ever set it**. The guards were
	 * protecting a state nothing could reach, and no ledger row admitted that
	 * while one listed void among the statuses and read done.
	 *
	 * A quote sent by mistake, or a contract superseded by another, should be
	 * put beyond use rather than left sitting in "sent" for ever. It keeps its
	 * number, because a gap in a numbered series is a question from somebody who
	 * audits things.
	 *
	 * What it is not is a way out of an agreement: a document that has been
	 * accepted or signed is a thing that happened, and unhappening it here would
	 * be rewriting what a client agreed to. Terminating a live contract is its
	 * own act and is not this.
	 *
	 * @param Actor  $actor Who is calling it off.
	 * @param string $uid   The document.
	 * @param string $why   What they said.
	 * @return array<string, mixed> The document.
	 * @throws ActionError When it has been agreed to already.
	 */
	public function void( Actor $actor, string $uid, string $why = '' ): array {
		$service = $this->plugin->service( 'documents' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );

		if ( 'void' === (string) $row['status'] ) {
			throw ActionError::conflict( __( 'This one has already been called off.', 'cliezoo' ) );
		}
		if ( in_array( (string) $row['status'], array( 'accepted', 'declined', 'terminated', 'renewed' ), true ) ) {
			throw ActionError::conflict(
				__( 'This has been answered, so it cannot be called off. What a client agreed to is a thing that happened.', 'cliezoo' )
			);
		}
		if ( ! empty( $row['signed_at'] ) ) {
			throw ActionError::conflict(
				__( 'This has been signed. Ending a live agreement is its own act, not this one.', 'cliezoo' )
			);
		}

		$service->repository()->update(
			(int) $row['id'],
			array(
				'status'         => 'void',
				'decline_reason' => mb_substr( trim( wp_strip_all_tags( $why ) ), 0, 400 ),
			)
		);
		$this->plugin->get( DocumentTrail::class )->add( $row, 'voided', __( 'Called off', 'cliezoo' ), $actor );

		return $service->present( $actor, (array) $service->repository()->find( (int) $row['id'] ) );
	}

	/**
	 * Brings a signed agreement to an end.
	 *
	 * Not a void: a void says it should never have existed, and a signed
	 * contract existed — it was agreed, it ran, and now it stops. So it keeps
	 * everything that happened, says when it ended and why, and nothing about
	 * its signatures changes.
	 *
	 * @param Actor  $actor Who is ending it.
	 * @param string $uid   The document.
	 * @param string $why   Why it ended.
	 * @param string $on    The day it ends (today, if not said).
	 * @return array<string, mixed> The document.
	 * @throws ActionError When it is not a live agreement.
	 */
	public function terminate( Actor $actor, string $uid, string $why = '', string $on = '' ): array {
		$service = $this->plugin->service( 'documents' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );

		if ( 'terminated' === (string) $row['status'] ) {
			throw ActionError::conflict( __( 'This agreement has already ended.', 'cliezoo' ) );
		}
		if ( 'accepted' !== (string) $row['status'] ) {
			throw ActionError::conflict(
				__( 'Only an agreement that was signed or accepted can be ended. One still waiting can be called off instead.', 'cliezoo' )
			);
		}
		$on = '' === trim( $on ) ? current_time( 'Y-m-d' ) : trim( $on );
		$is = \DateTimeImmutable::createFromFormat( '!Y-m-d', $on );
		if ( ! $is || $is->format( 'Y-m-d' ) !== $on ) {
			throw ActionError::validation( __( 'The day it ends is a date, as 2026-10-31.', 'cliezoo' ) );
		}

		$service->repository()->update(
			(int) $row['id'],
			array(
				'status'         => 'terminated',
				'terminated_on'  => $on,
				'terminated_why' => mb_substr( trim( wp_strip_all_tags( $why ) ), 0, 400 ),
			)
		);
		$this->plugin->get( DocumentTrail::class )->add(
			$row,
			'terminated',
			/* translators: %s: a date. */
			sprintf( __( 'Ended, on %s', 'cliezoo' ), $on ),
			$actor,
			array( 'why' => mb_substr( trim( $why ), 0, 400 ) )
		);

		return $service->present( $actor, (array) $service->repository()->find( (int) $row['id'] ) );
	}

	/**
	 * Puts a document up for approval.
	 *
	 * The step that was missing: `awaiting_approval` existed in the status enum
	 * and as a label on the screen, and nothing ever set it — so there was no
	 * Pending-review state and no way to ask, although two ledger rows said
	 * there was. Sending was refused until somebody had approved, which meant
	 * the only way through was to approve it, which is not a gate.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   The document.
	 * @return array<string, mixed> The document.
	 * @throws ActionError When it has gone out, needs no approval, or is not a draft.
	 */
	public function submit( Actor $actor, string $uid ): array {
		$service = $this->plugin->service( 'documents' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );

		if ( ! empty( $row['sent_at'] ) ) {
			throw ActionError::conflict( __( 'This has already gone out.', 'cliezoo' ) );
		}
		if ( empty( $row['approval_needed'] ) && ! self::needs_approval( $row ) ) {
			throw ActionError::validation(
				__( 'This one does not need approving. Turn that on first, or just send it.', 'cliezoo' )
			);
		}
		if ( 'draft' !== (string) $row['status'] ) {
			throw ActionError::conflict(
				__( 'Only a draft can be put up for approval.', 'cliezoo' )
			);
		}

		$service->repository()->update(
			(int) $row['id'],
			array(
				'status'       => 'awaiting_approval',
				'submitted_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		/**
		 * A document was put up for approval (again): whatever was approved
		 * before was of another.
		 *
		 * @param array $row   The document.
		 * @param Actor $actor Who put it up.
		 */
		do_action( 'cliezoo_document_submitted', $row, $actor );

		// The people who may approve it are told there is something to
		// approve; a gate nobody hears about is a document stuck behind it.
		/**
		 * Filters who is asked to approve a document: the owners and admins,
		 * or (Pro) the approvers a rule names.
		 *
		 * @param int[] $members Member ids.
		 * @param array $row     The document.
		 */
		$asked = array_values( array_map( 'intval', (array) apply_filters( 'cliezoo_document_approvers', $this->plugin->get( Notifier::class )->admins(), $row ) ) );
		do_action(
			'cliezoo_notify',
			'approval.requested',
			$asked,
			array(
				'title'  => sprintf(
					/* translators: %s: the document's name. */
					__( 'Waiting for your approval: %s', 'cliezoo' ),
					(string) $row['name']
				),
				'entity' => $this->plugin->entities()->get( 'documents' ),
				'row'    => $row,
				'actor'  => $actor->member_id,
			)
		);

		return $service->present( $actor, (array) $service->repository()->find( (int) $row['id'] ) );
	}

	/**
	 * Records somebody's answer to that.
	 *
	 * @param Actor  $actor Who is answering.
	 * @param string $uid   The document.
	 * @param bool   $yes   Whether they approve it.
	 * @param string $note  What they said.
	 * @return array<string, mixed> The document.
	 * @throws ActionError When it has gone out already.
	 */
	public function approve( Actor $actor, string $uid, bool $yes, string $note = '' ): array {
		$service = $this->plugin->service( 'documents' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );

		if ( ! empty( $row['sent_at'] ) ) {
			throw ActionError::conflict( __( 'This has already gone out.', 'cliezoo' ) );
		}
		$this->must_be_the_approver( $actor, $row, $yes );

		/**
		 * Whether this approval completes it, or (Pro) another approver is
		 * still to come. The approval is the extension's to record.
		 *
		 * @param bool   $complete Whether it is approved now.
		 * @param Actor  $actor    Who approved.
		 * @param array  $row      The document.
		 * @param string $note     What they said.
		 */
		if ( $yes && ! apply_filters( 'cliezoo_document_approval_complete', true, $actor, $row, $note ) ) {
			if ( 'awaiting_approval' !== (string) $row['status'] ) {
				$service->repository()->update( (int) $row['id'], array( 'status' => 'awaiting_approval' ) );
			}
			return $service->present( $actor, (array) $service->repository()->find( (int) $row['id'] ) );
		}

		// Who approved it is a member, as the field says: the WordPress user
		// id was stored, so "Approved by" named whoever had that number
		// (F-0146).
		$service->repository()->update(
			(int) $row['id'],
			array(
				'status'        => $yes ? 'approved' : 'draft',
				'approved_by'   => $yes && $actor->member_id ? $actor->member_id : null,
				'approved_at'   => $yes ? gmdate( 'Y-m-d H:i:s' ) : null,
				'approval_note' => mb_substr( trim( $note ), 0, 400 ),
				// Sent back is a step of its own, with its day (A-0146).
				'sent_back_at'  => $yes ? ( $row['sent_back_at'] ?? null ) : gmdate( 'Y-m-d H:i:s' ),
			)
		);

		// Whoever wrote it hears the answer, either way: approved and ready to
		// send, or back with them to change.
		$author = array_filter( array( (int) ( $row['owner_id'] ?? 0 ), (int) ( $row['created_by'] ?? 0 ) ) );
		if ( $author ) {
			do_action(
				'cliezoo_notify',
				'approval.given',
				array_values( array_unique( $author ) ),
				array(
					'title'  => $yes
						/* translators: %s: the document's name. */
						? sprintf( __( 'Approved, and ready to send: %s', 'cliezoo' ), (string) $row['name'] )
						/* translators: %s: the document's name. */
						: sprintf( __( 'Sent back to change: %s', 'cliezoo' ), (string) $row['name'] ),
					'body'   => trim( $note ),
					'entity' => $this->plugin->entities()->get( 'documents' ),
					'row'    => $row,
					'actor'  => $actor->member_id,
				)
			);
		}

		return $service->present( $actor, (array) $service->repository()->find( (int) $row['id'] ) );
	}

	/**
	 * Whether a document has to be approved before it goes: it was marked
	 * so, and it is worth more than the amount approval starts at.
	 *
	 * @param array<string, mixed> $row The document.
	 * @return bool
	 */
	public static function needs_approval( array $row ): bool {
		$over = (int) cliezoo()->settings()->get( 'documents', 'approval_over', 0 );
		// What the studio requires is required: a document's own switch can
		// ask for approval where none is required, never waive it where it
		// is. Read from the switch alone, its author turned it off and sent.
		$asked = ! empty( $row['approval_needed'] ) || (bool) cliezoo()->settings()->get( 'documents', 'approval_required', false );
		$base  = $asked && ( $over <= 0 || (int) ( $row['value'] ?? 0 ) > $over );
		/**
		 * Filters whether a document has to be approved before it goes
		 * (Pro's approval rules make more need it, never fewer).
		 *
		 * @param bool  $needs Whether it does.
		 * @param array $row   The document.
		 */
		return $base || (bool) apply_filters( 'cliezoo_document_needs_approval', $base, $row );
	}

	/**
	 * Whether somebody may approve (or send back) a document now.
	 *
	 * @param Actor                $actor Who.
	 * @param array<string, mixed> $row   The document.
	 * @return bool
	 */
	public function may_approve( Actor $actor, array $row ): bool {
		try {
			$this->must_be_the_approver( $actor, $row, true );
			return empty( $row['sent_at'] );
		} catch ( ActionError $no ) {
			return false;
		}
	}

	/**
	 * Refuses an approval that would be a formality: by anybody but an owner
	 * or admin; by its own author while another owner or admin could give
	 * it; or by anybody but the approver the studio named, while that person
	 * is still here. Sending it back needs an owner or admin only. Pro's
	 * approval rules decide instead for the documents they match.
	 *
	 * @param Actor                $actor Who is approving.
	 * @param array<string, mixed> $row   The document.
	 * @param bool                 $yes   Approving, rather than sending back.
	 * @return void
	 * @throws ActionError When it is not theirs to approve.
	 */
	private function must_be_the_approver( Actor $actor, array $row, bool $yes ): void {
		/**
		 * Filters who may approve a document: null for Free's own rule, or
		 * (Pro) whether this person is an approver its rule is waiting on.
		 *
		 * @param bool|null $may   The decision, or null.
		 * @param Actor     $actor Who.
		 * @param array     $row   The document.
		 */
		$may = apply_filters( 'cliezoo_document_may_approve', null, $actor, $row );
		if ( null !== $may ) {
			if ( ! $may ) {
				throw new ActionError( 'cliezoo_forbidden', __( 'This is approved by the people its approval rule names.', 'cliezoo' ), 403 );
			}
			return;
		}
		if ( ! $actor->is_admin() ) {
			throw ActionError::forbidden();
		}
		if ( ! $yes ) {
			return;
		}
		$members  = $this->plugin->service( 'members' )->repository();
		$named    = (string) $this->plugin->settings()->get( 'documents', 'approver', '' );
		$approver = '' !== $named ? $members->find_by_uid( $named ) : null;
		if ( is_array( $approver ) && 'active' === (string) $approver['status'] ) {
			if ( (int) $approver['id'] !== $actor->member_id ) {
				throw new ActionError( 'cliezoo_forbidden', __( 'This is approved by the person the studio named for it.', 'cliezoo' ), 403 );
			}
			return;
		}
		if ( $actor->member_id > 0 && (int) ( $row['created_by'] ?? 0 ) === $actor->member_id ) {
			global $wpdb;
			$table  = $this->plugin->entities()->get( 'members' )->table();
			$others = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'active' AND kind = 'staff' AND role IN ('owner', 'admin') AND id <> %d", $actor->member_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table from code.
			if ( $others > 0 ) {
				throw new ActionError( 'cliezoo_forbidden', __( 'Somebody other than whoever wrote it approves it.', 'cliezoo' ), 403 );
			}
		}
	}

	/**
	 * The copy that was sent, with the options the client picked when they
	 * accepted it: the picks are written into the working blocks, never the
	 * snapshot, which is what any signature is fingerprinted against.
	 *
	 * @param array<int, mixed> $frozen  The blocks as sent.
	 * @param array<int, mixed> $working The blocks as accepted.
	 * @return array<int, mixed>
	 */
	public static function chosen_onto( array $frozen, array $working ): array {
		foreach ( $frozen as $at => $block ) {
			if ( ! is_array( $block ) || 'pricing' !== ( $block['type'] ?? '' ) || ! is_array( $block['rows'] ?? null ) ) {
				continue;
			}
			$picked = $working[ $at ]['rows'] ?? null;
			if ( 'pricing' !== ( $working[ $at ]['type'] ?? '' ) || ! is_array( $picked ) ) {
				continue;
			}
			foreach ( $block['rows'] as $index => $line ) {
				if ( is_array( $line ) && is_array( $picked[ $index ] ?? null ) && array_key_exists( 'chosen', $picked[ $index ] ) ) {
					$frozen[ $at ]['rows'][ $index ]['chosen'] = (bool) $picked[ $index ]['chosen'];
				}
			}
		}
		return $frozen;
	}

	/**
	 * The blocks of the copy that was sent, or the working ones before then.
	 *
	 * @param array<string, mixed>             $row     The document.
	 * @param array<int, array<string, mixed>> $working Its working blocks.
	 * @return array<int, array<string, mixed>>
	 */
	public static function frozen_blocks( array $row, array $working ): array {
		$snapshot = $row['snapshot'] ?? null;
		if ( is_string( $snapshot ) ) {
			$snapshot = json_decode( $snapshot, true );
		}
		return is_array( $snapshot ) && is_array( $snapshot['blocks'] ?? null ) ? $snapshot['blocks'] : $working;
	}

	/**
	 * Where each document's signatures stand: waiting (nobody has signed),
	 * partly (some have), all (everybody has), or declined (somebody said
	 * no). Documents nobody was asked to sign are left out.
	 *
	 * @param array<int, int> $ids Document row ids.
	 * @return array<int, string>
	 */
	public static function signing_states( array $ids ): array {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids || ! cliezoo()->entities()->has( 'document_signers' ) ) {
			return array();
		}
		global $wpdb;
		$table = cliezoo()->entities()->get( 'document_signers' )->table();
		$rows  = (array) $wpdb->get_results( 'SELECT document_id, status, COUNT(*) AS n FROM ' . $table . ' WHERE document_id IN (' . implode( ',', $ids ) . ') GROUP BY document_id, status', ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table from code; ids are integers.
		$by    = array();
		foreach ( $rows as $one ) {
			$by[ (int) $one['document_id'] ][ (string) $one['status'] ] = (int) $one['n'];
		}
		$out = array();
		foreach ( $by as $id => $counts ) {
			if ( ! empty( $counts['declined'] ) ) {
				$out[ $id ] = 'declined';
			} elseif ( empty( $counts['pending'] ) ) {
				$out[ $id ] = 'all';
			} else {
				$out[ $id ] = empty( $counts['signed'] ) ? 'waiting' : 'partly';
			}
		}
		return $out;
	}

	/**
	 * A renewal of an accepted contract: a draft copy whose term starts the
	 * day after this one ends and runs as long again (or for its renewal
	 * term). Once the renewal is accepted this one reads renewed.
	 *
	 * @param Actor  $actor Who is renewing it.
	 * @param string $uid   The contract.
	 * @return array<string, mixed> The renewal.
	 * @throws ActionError When it is not an accepted contract.
	 */
	public function renew( Actor $actor, string $uid ): array {
		$service = $this->plugin->service( 'documents' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );
		if ( 'contract' !== (string) $row['kind'] || 'accepted' !== (string) $row['status'] ) {
			throw ActionError::conflict( __( 'Only a contract that was signed or accepted can be renewed.', 'cliezoo' ) );
		}
		$copy = $this->copy( $actor, $uid );

		$ends   = (string) ( $row['ends_on'] ?? '' );
		$start  = '' !== $ends ? gmdate( 'Y-m-d', (int) strtotime( $ends . ' +1 day' ) ) : current_time( 'Y-m-d' );
		$length = (int) ( $row['renewal_days'] ?? 0 );
		if ( $length <= 0 && '' !== (string) ( $row['starts_on'] ?? '' ) && '' !== $ends ) {
			$length = (int) round( ( strtotime( $ends ) - strtotime( (string) $row['starts_on'] ) ) / DAY_IN_SECONDS ) + 1;
		}
		$service->repository()->update(
			(int) $service->repository()->find_by_uid( (string) $copy['uid'] )['id'],
			array_filter(
				array(
					'name'          => (string) $row['name'],
					'renews_id'     => (int) $row['id'],
					'contract_type' => (string) ( $row['contract_type'] ?? '' ),
					'starts_on'     => $start,
					'ends_on'       => $length > 0 ? gmdate( 'Y-m-d', (int) strtotime( $start . ' +' . ( $length - 1 ) . ' days' ) ) : null,
					'auto_renew'    => (int) ! empty( $row['auto_renew'] ),
					'renewal_days'  => (int) ( $row['renewal_days'] ?? 0 ),
					'notice_days'   => (int) ( $row['notice_days'] ?? 0 ),
				),
				static fn( $value ): bool => null !== $value && '' !== $value
			)
		);
		$this->plugin->get( DocumentTrail::class )->add( $row, 'renewal_drafted', __( 'A renewal was drafted', 'cliezoo' ), $actor );
		return $service->present( $actor, (array) $service->repository()->find_by_uid( (string) $copy['uid'] ) );
	}

	/**
	 * A deal in the pipeline for a signed contract's renewal, or for more
	 * work with the same client: its client and contact, its value, expected
	 * to close the day the contract ends. Opened once per contract.
	 *
	 * @param Actor  $actor Who is opening it.
	 * @param string $uid   The contract.
	 * @param string $kind  renewal or upsell.
	 * @return array<string, mixed> The deal.
	 * @throws ActionError When it is not a signed contract.
	 */
	public function renewal_deal( Actor $actor, string $uid, string $kind = 'renewal' ): array {
		$row = $this->plugin->service( 'documents' )->load( $actor, $uid, Policy::UPDATE );
		return $this->deal_for( $actor, $row, $kind );
	}

	/**
	 * The renewal deal for one contract, made or already there.
	 *
	 * @param Actor                $actor Who it is made as.
	 * @param array<string, mixed> $row   The contract.
	 * @param string               $kind  renewal or upsell.
	 * @return array<string, mixed>
	 * @throws ActionError When it is not a signed contract.
	 */
	private function deal_for( Actor $actor, array $row, string $kind ): array {
		$deals = $this->plugin->service( 'deals' );
		if ( 'contract' !== (string) $row['kind'] || 'accepted' !== (string) $row['status'] ) {
			throw ActionError::conflict( __( 'A renewal deal is opened for a contract that was signed or accepted.', 'cliezoo' ) );
		}
		if ( (int) ( $row['renewal_deal_id'] ?? 0 ) > 0 ) {
			$there = $deals->repository()->find( (int) $row['renewal_deal_id'] );
			if ( is_array( $there ) && empty( $there['deleted_at'] ) ) {
				return $deals->present( $actor, $there );
			}
		}
		$made = $deals->create(
			$actor,
			array_filter(
				array(
					'name'           => sprintf(
						/* translators: %s: a contract's name. */
						'upsell' === $kind ? __( 'More work: %s', 'cliezoo' ) : __( 'Renewal: %s', 'cliezoo' ),
						(string) $row['name']
					),
					'type'           => 'upsell' === $kind ? 'upsell' : 'renewal',
					'client'         => $this->uid_of( 'clients', (int) ( $row['client_id'] ?? 0 ) ),
					'contact'        => $this->uid_of( 'contacts', (int) ( $row['contact_id'] ?? 0 ) ),
					'currency'       => (string) ( $row['currency'] ?? '' ),
					'value'          => (int) ( $row['value'] ?? 0 ),
					'expected_close' => (string) ( $row['ends_on'] ?? '' ),
					'owner'          => $this->uid_of( 'members', (int) ( $row['owner_id'] ?? 0 ) ),
				),
				static fn( $value ): bool => '' !== $value && 0 !== $value
			)
		);
		$this->plugin->service( 'documents' )->repository()->update( (int) $row['id'], array( 'renewal_deal_id' => (int) $deals->repository()->find_by_uid( (string) $made['uid'] )['id'] ) );
		$this->plugin->get( DocumentTrail::class )->add( $row, 'renewal_deal', __( 'A renewal deal was opened', 'cliezoo' ), $actor );
		return $made;
	}

	/**
	 * Opens a renewal deal for each signed contract whose notice period has
	 * begun and has none yet — the contract-end alert turned into something
	 * on the pipeline. Run daily, where the studio asked for it.
	 *
	 * @param string $today The day, as Y-m-d; today when empty.
	 * @return int How many were opened.
	 */
	public function renewal_deals_due( string $today = '' ): int {
		$today = '' !== $today ? $today : current_time( 'Y-m-d' );
		global $wpdb;
		$table = $this->plugin->service( 'documents' )->entity()->table();
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table comes from the entity definition.
				"SELECT * FROM {$table} WHERE deleted_at IS NULL AND kind = 'contract' AND status = 'accepted' AND renewal_deal_id IS NULL AND ends_on IS NOT NULL AND ends_on >= %s AND DATE_SUB(ends_on, INTERVAL GREATEST(COALESCE(notice_days, 0), 30) DAY) <= %s LIMIT 200",
				$today,
				$today
			),
			ARRAY_A
		);
		$made     = 0;
		$notifier = $this->plugin->get( Notifier::class );
		foreach ( $rows as $row ) {
			try {
				$this->deal_for( Actor::system(), (array) $row, 'renewal' );
				++$made;
			} catch ( ActionError $error ) {
				unset( $error );
				continue;
			}
			// Whoever looks after it is told, so the deal is not found by chance.
			$owner = (int) ( $row['owner_id'] ?? 0 );
			do_action(
				'cliezoo_notify',
				'contract.ending',
				$owner > 0 ? array( $owner ) : $notifier->admins(),
				array(
					'title'  => sprintf(
						/* translators: 1: a contract, 2: a date. */
						__( '%1$s ends on %2$s: a renewal deal is open', 'cliezoo' ),
						(string) $row['name'],
						(string) $row['ends_on']
					),
					'entity' => $this->plugin->service( 'documents' )->entity(),
					'row'    => $row,
					'dedupe' => 'contract.ending:' . (string) $row['uid'] . ':' . (string) $row['ends_on'],
				)
			);
		}
		return $made;
	}

	/**
	 * When a renewal is accepted, the contract it renews reads renewed.
	 *
	 * @param array<string, mixed> $row  The document that was answered.
	 * @param string               $said accepted or declined.
	 * @return void
	 */
	public function renewal_answered( array $row, string $said ): void {
		$renews = (int) ( $row['renews_id'] ?? 0 );
		if ( 'accepted' !== $said || $renews <= 0 ) {
			return;
		}
		$old = $this->plugin->service( 'documents' )->repository()->find( $renews );
		if ( ! is_array( $old ) || 'accepted' !== (string) $old['status'] ) {
			return;
		}
		$this->plugin->service( 'documents' )->repository()->update( $renews, array( 'status' => 'renewed' ) );
		$this->plugin->get( DocumentTrail::class )->add(
			$old,
			'renewed',
			/* translators: %s: the renewal's number. */
			sprintf( __( 'Renewed by %s', 'cliezoo' ), (string) ( $row['number'] ?? '' ) )
		);
	}

	/**
	 * Moves a document to another client, until it is sent. Once sent, the
	 * frozen copy says who it went to, and the way to change that is a copy
	 * for the new client.
	 *
	 * @param Actor  $actor   Who is moving it.
	 * @param string $uid     The document.
	 * @param string $client  The client it moves to.
	 * @param string $contact One of that client's contacts, or ''.
	 * @return array<string, mixed> The document.
	 * @throws ActionError When it has been sent, or the contact is not the client's.
	 */
	public function move( Actor $actor, string $uid, string $client, string $contact = '' ): array {
		$service = $this->plugin->service( 'documents' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );
		if ( ! in_array( (string) $row['status'], array( 'draft', 'awaiting_approval', 'approved' ), true ) ) {
			throw ActionError::conflict( __( 'This has been sent, so it stays with the client it was sent to. Copy it to make one for another client.', 'cliezoo' ) );
		}
		$to     = $this->plugin->service( 'clients' )->load( $actor, $client, Policy::VIEW );
		$person = null;
		if ( '' !== $contact ) {
			$person = $this->plugin->service( 'contacts' )->load( $actor, $contact, Policy::VIEW );
			if ( (int) ( $person['client_id'] ?? 0 ) !== (int) $to['id'] ) {
				throw ActionError::validation( __( 'That person is not one of this client’s contacts.', 'cliezoo' ) );
			}
		}
		$service->repository()->update(
			(int) $row['id'],
			array(
				'client_id'  => (int) $to['id'],
				'contact_id' => $person ? (int) $person['id'] : null,
				// The deal and the project were the other client's.
				'deal_id'    => null,
				'project_id' => null,
				'lead_id'    => null,
			)
		);
		$this->plugin->get( DocumentTrail::class )->add(
			$row,
			'moved',
			/* translators: %s: a client's name. */
			sprintf( __( 'Moved to %s', 'cliezoo' ), (string) $to['name'] ),
			$actor
		);
		return $service->present( $actor, (array) $service->repository()->find( (int) $row['id'] ) );
	}

	/**
	 * Copies a document, as a draft with its own number.
	 *
	 * @param Actor  $actor Who is copying it.
	 * @param string $uid   The document.
	 * @return array<string, mixed> The copy.
	 */
	public function copy( Actor $actor, string $uid ): array {
		$service = $this->plugin->service( 'documents' );
		$row     = $service->load( $actor, $uid, Policy::VIEW );

		$made = $service->create_row(
			$actor,
			array_filter(
				array(
					'kind'       => (string) $row['kind'],
					'name'       => sprintf(
						/* translators: %s: the document's name. */
						__( '%s (copy)', 'cliezoo' ),
						(string) $row['name']
					),
					'client'     => $this->uid_of( 'clients', (int) ( $row['client_id'] ?? 0 ) ),
					'contact'    => $this->uid_of( 'contacts', (int) ( $row['contact_id'] ?? 0 ) ),
					'deal'       => $this->uid_of( 'deals', (int) ( $row['deal_id'] ?? 0 ) ),
					'currency'   => (string) ( $row['currency'] ?? '' ),
					'language'   => (string) ( $row['language'] ?? '' ),
					'content'    => (string) wp_json_encode( $this->blocks_of( $row ) ),
					'footer'     => (string) ( $row['footer'] ?? '' ),
					'terms_text' => (string) ( $row['terms_text'] ?? '' ),
					'notes'      => (string) ( $row['notes'] ?? '' ),
					// Everything else it was written with, none of what
					// happened to it: a copy of a lead's quote kept no lead,
					// and could not be sent to anybody.
					'lead'       => $this->uid_of( 'leads', (int) ( $row['lead_id'] ?? 0 ) ),
					'project'    => $this->uid_of( 'projects', (int) ( $row['project_id'] ?? 0 ) ),
					'owner'      => $this->uid_of( 'members', (int) ( $row['owner_id'] ?? 0 ) ),
				),
				static fn( $value ): bool => '' !== $value
			) + array_filter(
				array(
					'page'            => is_string( $row['page'] ?? null ) ? json_decode( (string) $row['page'], true ) : ( $row['page'] ?? null ),
					'tags'            => is_string( $row['tags'] ?? null ) ? json_decode( (string) $row['tags'], true ) : ( $row['tags'] ?? null ),
					'turnaround_days' => $row['turnaround_days'] ?? null,
					'deposit_percent' => $row['deposit_percent'] ?? null,
					'deposit_amount'  => $row['deposit_amount'] ?? null,
					'deposit_upfront' => isset( $row['deposit_upfront'] ) ? (bool) $row['deposit_upfront'] : null,
					'show_accept'     => isset( $row['show_accept'] ) ? (bool) $row['show_accept'] : null,
					'verify_signers'  => isset( $row['verify_signers'] ) ? (bool) $row['verify_signers'] : null,
					'approval_needed' => isset( $row['approval_needed'] ) ? (bool) $row['approval_needed'] : null,
					'proposal_type'   => $row['proposal_type'] ?? null,
					'contract_type'   => $row['contract_type'] ?? null,
					'auto_renew'      => isset( $row['auto_renew'] ) ? (bool) $row['auto_renew'] : null,
					'renewal_days'    => $row['renewal_days'] ?? null,
					'notice_days'     => $row['notice_days'] ?? null,
				),
				static fn( $value ): bool => null !== $value && '' !== $value
			)
		);

		return $service->present( $actor, (array) $made );
	}

	/**
	 * A record's uid, for a create that takes uids.
	 *
	 * @param string $entity Entity name.
	 * @param int    $id     Row id.
	 * @return string
	 */
	private function uid_of( string $entity, int $id ): string {
		if ( $id <= 0 || ! $this->plugin->entities()->has( $entity ) ) {
			return '';
		}
		$found = $this->plugin->service( $entity )->repository()->find( $id );
		return is_array( $found ) ? (string) $found['uid'] : '';
	}

	/**
	 * The blocks of a stored document.
	 *
	 * @param array<string, mixed> $row The document row.
	 * @return array<int, array<string, mixed>>
	 */
	public function blocks_of( array $row ): array {
		$content = $row['content'] ?? null;
		if ( is_string( $content ) ) {
			$content = json_decode( $content, true );
		}
		return is_array( $content ) ? $content : array();
	}
}
