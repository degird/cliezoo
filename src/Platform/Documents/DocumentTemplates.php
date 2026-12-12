<?php
/**
 * Documents a studio can start from.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Documents;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * The library, and starting a document from one of it.
 *
 * The curated templates are code rather than seeded rows. Seeded rows are
 * written once and then diverge: a wording improved in an update reaches
 * nobody who installed last year, and a studio who deleted one gets it back on
 * the next activation. As code they improve for everybody, cannot be broken by
 * a half-finished edit, and a studio's own templates stay plainly theirs — in
 * the same `templates` table every other kind uses, so one screen lists the
 * lot.
 *
 * Nothing here is legal advice, and the contract wording says so on the
 * document itself rather than in a tooltip nobody opens.
 */
final class DocumentTemplates {

	/**
	 * The type these rows carry in the shared templates table.
	 */
	public const TYPE = 'document';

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
	 * The categories the library is filed under.
	 *
	 * @return array<string, string>
	 */
	public static function categories(): array {
		return array(
			'agency'       => __( 'Studios and agencies', 'cliezoo' ),
			'marketing'    => __( 'Marketing', 'cliezoo' ),
			'tech'         => __( 'Technology', 'cliezoo' ),
			'creative'     => __( 'Creative work', 'cliezoo' ),
			'events'       => __( 'Events', 'cliezoo' ),
			'trade'        => __( 'Trades and services', 'cliezoo' ),
			'consulting'   => __( 'Consulting', 'cliezoo' ),
			'professional' => __( 'Professional services', 'cliezoo' ),
		);
	}

	/**
	 * The curated templates, keyed by the name they are asked for by.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function curated(): array {
		$courtesy = __( 'This wording is a starting point, not legal advice. Have anything you rely on read by somebody qualified in your own country.', 'cliezoo' );

		return array_merge( self::first_six( $courtesy ), TemplateLibrary::all() );
	}

	/**
	 * The first six, written before the library.
	 *
	 * @param string $courtesy The note under a contract.
	 * @return array<string, array<string, mixed>>
	 */
	private static function first_six( string $courtesy ): array {
		return array(
			'agency-proposal'  => array(
				'name'        => __( 'Design proposal', 'cliezoo' ),
				'kind'        => 'proposal',
				'category'    => 'agency',
				'tags'        => array( 'branding', 'web' ),
				'description' => __( 'What the work is, what it costs, and when it lands — in the order a client reads.', 'cliezoo' ),
				'blocks'      => array(
					array(
						'type'    => 'cover',
						'title'   => '{{document.name}}',
						/* translators: the {{names}} in double braces are filled in when the client reads the document, so leave them as they are. */
						'caption' => __( 'Prepared for {{client.name}} by {{workspace.name}}', 'cliezoo' ),
					),
					array(
						'type' => 'heading',
						'text' => __( 'What you asked for', 'cliezoo' ),
					),
					array(
						'type' => 'text',
						'text' => __( 'Say it back to them in their own words. A client who reads their own problem in the first paragraph reads the rest.', 'cliezoo' ),
					),
					array(
						'type' => 'heading',
						'text' => __( 'What we would do', 'cliezoo' ),
					),
					array(
						'type'    => 'columns',
						'columns' => array(
							array(
								'title' => __( 'You get', 'cliezoo' ),
								'text'  => __( 'The things that exist at the end of it.', 'cliezoo' ),
							),
							array(
								'title' => __( 'We need', 'cliezoo' ),
								'text'  => __( 'What has to come from your side, and when.', 'cliezoo' ),
							),
						),
					),
					array(
						'type' => 'timeline',
						'rows' => array(
							array(
								'when' => __( 'Week one', 'cliezoo' ),
								'what' => __( 'Research and a written direction.', 'cliezoo' ),
							),
							array(
								'when' => __( 'Weeks two to four', 'cliezoo' ),
								'what' => __( 'Design, two rounds of changes.', 'cliezoo' ),
							),
							array(
								'when' => __( 'Week five', 'cliezoo' ),
								'what' => __( 'Files, guidelines and a handover call.', 'cliezoo' ),
							),
						),
					),
					array(
						'type' => 'pricing',
						'rows' => array(
							array(
								'title'    => __( 'Design and direction', 'cliezoo' ),
								'quantity' => 1,
								'rate'     => 0,
							),
							array(
								'title'    => __( 'Extra rounds of changes', 'cliezoo' ),
								'quantity' => 1,
								'rate'     => 0,
								'optional' => true,
							),
						),
					),
					array(
						'type'  => 'schedule',
						'title' => __( 'When it is paid', 'cliezoo' ),
						'rows'  => array(
							array(
								'what'    => __( 'On accepting this', 'cliezoo' ),
								'percent' => 50,
							),
							array(
								'what'    => __( 'On handover', 'cliezoo' ),
								'percent' => 50,
							),
						),
					),
					array(
						'type'   => 'team',
						'people' => array(
							array(
								'name' => __( 'Your name', 'cliezoo' ),
								'role' => __( 'Who is actually doing the work', 'cliezoo' ),
							),
						),
					),
					array(
						'type'  => 'terms',
						'title' => __( 'How we work', 'cliezoo' ),
						'text'  => __( "Two rounds of changes are included at each stage. Anything beyond that is quoted before it starts, never after.\n\nWe invoice as set out above, payable within thirty days. Work pauses on an overdue invoice rather than stopping — nobody loses their place.\n\nThe finished work is yours once it is paid for. The working files stay ours, and you are welcome to them on request.\n\nEither of us can stop this with two weeks' notice in writing. Work done up to then is payable.", 'cliezoo' ),
					),
					array(
						'type' => 'accept',
						'text' => __( 'When you are happy with this, say so at the foot of the page and we will get started.', 'cliezoo' ),
					),
				),
			),
			'agency-retainer'  => array(
				'name'        => __( 'Monthly retainer contract', 'cliezoo' ),
				'kind'        => 'contract',
				'category'    => 'agency',
				'tags'        => array( 'retainer', 'ongoing' ),
				'description' => __( 'Ongoing work by the month, with the two things retainers always argue about spelled out: what unused hours do, and how it ends.', 'cliezoo' ),
				'blocks'      => array(
					array(
						'type' => 'heading',
						/* translators: the {{names}} in double braces are filled in when the client reads the document, so leave them as they are. */
						'text' => __( 'Agreement between {{workspace.name}} and {{client.name}}', 'cliezoo' ),
					),
					array(
						'type' => 'text',
						/* translators: the {{names}} in double braces are filled in when the client reads the document, so leave them as they are. */
						'text' => __( 'Dated {{document.number}}, for ongoing work described below.', 'cliezoo' ),
					),
					array(
						'type'  => 'terms',
						'title' => __( 'The work', 'cliezoo' ),
						'text'  => __( "Each month we set aside an agreed amount of time for you and work on whatever you need within it. What that covers is listed below and can change by agreement in writing.\n\nTime is set aside rather than stored: unused hours do not roll into the next month, because a retainer that banks hours becomes a debt nobody can schedule. Hours beyond the month's amount are agreed first and invoiced at our usual rate.", 'cliezoo' ),
					),
					array(
						'type'  => 'table',
						'title' => __( 'What the month covers', 'cliezoo' ),
						'head'  => array( __( 'What', 'cliezoo' ), __( 'How much', 'cliezoo' ) ),
						'rows'  => array(
							array( __( 'Design and production', 'cliezoo' ), '' ),
							array( __( 'Meetings and calls', 'cliezoo' ), '' ),
						),
					),
					array(
						'type' => 'pricing',
						'rows' => array(
							array(
								'title'    => __( 'Monthly fee', 'cliezoo' ),
								'quantity' => 1,
								'rate'     => 0,
							),
						),
					),
					array(
						'type'  => 'terms',
						'title' => __( 'Paying, and ending it', 'cliezoo' ),
						'text'  => __( "We invoice at the start of each month, payable within thirty days.\n\nThis renews itself each month until one of us ends it. Either of us can end it with one month's notice in writing, and that month is worked and paid for as usual.\n\nWhat we see of your business stays between us, and the same goes the other way.", 'cliezoo' ),
					),
					array(
						'type'  => 'signature',
						/* translators: the {{names}} in double braces are filled in when the client reads the document, so leave them as they are. */
						'title' => __( 'Signed for {{client.name}}', 'cliezoo' ),
						'who'   => __( 'Name, position and date', 'cliezoo' ),
					),
					array(
						'type'  => 'signature',
						/* translators: the {{names}} in double braces are filled in when the client reads the document, so leave them as they are. */
						'title' => __( 'Signed for {{workspace.name}}', 'cliezoo' ),
						'who'   => __( 'Name, position and date', 'cliezoo' ),
					),
					array(
						'type' => 'text',
						'text' => $courtesy,
					),
				),
			),
			'agency-sow'       => array(
				'name'        => __( 'Statement of work', 'cliezoo' ),
				'kind'        => 'sow',
				'category'    => 'agency',
				'tags'        => array( 'scope' ),
				'description' => __( 'What is in, what is out, and what happens when somebody asks for something else.', 'cliezoo' ),
				'blocks'      => array(
					array(
						'type' => 'heading',
						/* translators: the {{names}} in double braces are filled in when the client reads the document, so leave them as they are. */
						'text' => __( 'Statement of work: {{document.name}}', 'cliezoo' ),
					),
					array(
						'type' => 'text',
						/* translators: the {{names}} in double braces are filled in when the client reads the document, so leave them as they are. */
						'text' => __( 'Under our agreement with {{client.name}}. Where the two disagree, the agreement wins.', 'cliezoo' ),
					),
					array(
						'type'    => 'columns',
						'columns' => array(
							array(
								'title' => __( 'In', 'cliezoo' ),
								'text'  => __( 'Everything that is part of this piece of work.', 'cliezoo' ),
							),
							array(
								'title' => __( 'Out', 'cliezoo' ),
								'text'  => __( 'The things people assume are included and are not. This column saves more arguments than the other one.', 'cliezoo' ),
							),
						),
					),
					array(
						'type' => 'timeline',
						'rows' => array(
							array(
								'when' => __( 'Starts', 'cliezoo' ),
								'what' => __( 'On acceptance and the deposit clearing.', 'cliezoo' ),
							),
							array(
								'when' => __( 'Delivered', 'cliezoo' ),
								'what' => __( 'The date on this document, assuming answers come back within two working days.', 'cliezoo' ),
							),
						),
					),
					array(
						'type'  => 'terms',
						'title' => __( 'Changes', 'cliezoo' ),
						'text'  => __( 'Anything not listed above is a change. Changes are quoted and agreed in writing before they are done — which is the only way a delivery date means anything.', 'cliezoo' ),
					),
					array(
						'type' => 'pricing',
						'rows' => array(
							array(
								'title'    => __( 'This piece of work', 'cliezoo' ),
								'quantity' => 1,
								'rate'     => 0,
							),
						),
					),
				),
			),
			'trade-quote'      => array(
				'name'        => __( 'Job quote', 'cliezoo' ),
				'kind'        => 'quote',
				'category'    => 'trade',
				'tags'        => array( 'onsite', 'materials' ),
				'description' => __( 'Labour and materials on one page, with the things that change a price on a job named up front.', 'cliezoo' ),
				'blocks'      => array(
					array(
						'type' => 'heading',
						/* translators: the {{names}} in double braces are filled in when the client reads the document, so leave them as they are. */
						'text' => __( 'Quote for {{client.name}}', 'cliezoo' ),
					),
					array(
						'type' => 'text',
						/* translators: the {{names}} in double braces are filled in when the client reads the document, so leave them as they are. */
						'text' => __( 'For the work at the address below. Open until {{document.until}}.', 'cliezoo' ),
					),
					array(
						'type' => 'pricing',
						'rows' => array(
							array(
								'title'    => __( 'Labour', 'cliezoo' ),
								'quantity' => 1,
								'rate'     => 0,
							),
							array(
								'title'    => __( 'Materials', 'cliezoo' ),
								'quantity' => 1,
								'rate'     => 0,
							),
							array(
								'title'    => __( 'Making good and clearing up', 'cliezoo' ),
								'quantity' => 1,
								'rate'     => 0,
							),
						),
					),
					array(
						'type'  => 'terms',
						'title' => __( 'What could change this price', 'cliezoo' ),
						'text'  => __( "This price assumes clear access during working hours and no surprises behind the walls.\n\nIf we find something that has to be dealt with first, we stop, tell you what it is and what it costs, and wait for your word. We never carry on and put it on the bill.\n\nMaterials are as quoted; if a price has moved by the time we order, we tell you before we do.", 'cliezoo' ),
					),
					array(
						'type'  => 'schedule',
						'title' => __( 'When it is paid', 'cliezoo' ),
						'rows'  => array(
							array(
								'what'    => __( 'Deposit on booking', 'cliezoo' ),
								'percent' => 30,
							),
							array(
								'what'    => __( 'On finishing', 'cliezoo' ),
								'percent' => 70,
							),
						),
					),
					array(
						'type' => 'accept',
						'text' => __( 'Accept this and we will ring you to book a date.', 'cliezoo' ),
					),
				),
			),
			'trade-agreement'  => array(
				'name'        => __( 'Service agreement', 'cliezoo' ),
				'kind'        => 'contract',
				'category'    => 'trade',
				'tags'        => array( 'maintenance' ),
				'description' => __( 'Regular visits, what each one covers, and what counts as a call-out instead.', 'cliezoo' ),
				'blocks'      => array(
					array(
						'type' => 'heading',
						/* translators: the {{names}} in double braces are filled in when the client reads the document, so leave them as they are. */
						'text' => __( 'Service agreement: {{workspace.name}} and {{client.name}}', 'cliezoo' ),
					),
					array(
						'type'  => 'table',
						'title' => __( 'The visits', 'cliezoo' ),
						'head'  => array( __( 'How often', 'cliezoo' ), __( 'What is done', 'cliezoo' ) ),
						'rows'  => array( array( '', '' ) ),
					),
					array(
						'type'  => 'terms',
						'title' => __( 'Visits, and call-outs', 'cliezoo' ),
						'text'  => __( "A visit covers the checks listed above and small parts. Anything that needs a part beyond that, or a visit outside the schedule, is a call-out: quoted first, then done.\n\nWe give you a week's notice of each visit and need someone to let us in.", 'cliezoo' ),
					),
					array(
						'type' => 'pricing',
						'rows' => array(
							array(
								'title'    => __( 'Agreement fee', 'cliezoo' ),
								'quantity' => 1,
								'rate'     => 0,
							),
						),
					),
					array(
						'type'  => 'terms',
						'title' => __( 'How long it runs', 'cliezoo' ),
						'text'  => __( "Twelve months from the start date, renewing unless either of us says otherwise a month before it ends.\n\nWe are insured for this work and will show you the certificate whenever you ask.", 'cliezoo' ),
					),
					array(
						'type'  => 'signature',
						'title' => __( 'Signed', 'cliezoo' ),
						'who'   => __( 'Name and date', 'cliezoo' ),
					),
					array(
						'type' => 'text',
						'text' => $courtesy,
					),
				),
			),
			'consult-proposal' => array(
				'name'        => __( 'Consulting proposal', 'cliezoo' ),
				'kind'        => 'proposal',
				'category'    => 'consulting',
				'tags'        => array( 'advisory' ),
				'description' => __( 'A piece of thinking sold by the outcome rather than by the day.', 'cliezoo' ),
				'blocks'      => array(
					array(
						'type' => 'heading',
						'text' => __( 'The question', 'cliezoo' ),
					),
					array(
						'type' => 'text',
						'text' => __( 'One paragraph. If it takes three, the question is not clear enough to sell yet.', 'cliezoo' ),
					),
					array(
						'type' => 'heading',
						'text' => __( 'How we would answer it', 'cliezoo' ),
					),
					array(
						'type' => 'timeline',
						'rows' => array(
							array(
								'when' => __( 'First', 'cliezoo' ),
								'what' => __( 'What we would read and who we would talk to.', 'cliezoo' ),
							),
							array(
								'when' => __( 'Then', 'cliezoo' ),
								'what' => __( 'The work itself.', 'cliezoo' ),
							),
							array(
								'when' => __( 'At the end', 'cliezoo' ),
								'what' => __( 'What you are left holding.', 'cliezoo' ),
							),
						),
					),
					array(
						'type' => 'pricing',
						'rows' => array(
							array(
								'title'    => __( 'The engagement', 'cliezoo' ),
								'quantity' => 1,
								'rate'     => 0,
							),
						),
					),
					array(
						'type'   => 'testimonials',
						'quotes' => array(
							array(
								'said' => __( 'Something a past client actually said. One real line beats three polished ones.', 'cliezoo' ),
								'who'  => __( 'Their name, their company', 'cliezoo' ),
							),
						),
					),
					array(
						'type'  => 'terms',
						'title' => __( 'The arrangement', 'cliezoo' ),
						'text'  => __( "A fixed fee for the work above, invoiced half on starting and half on delivery, payable within thirty days.\n\nWhat we learn about your business stays between us.", 'cliezoo' ),
					),
				),
			),
		);
	}

	/**
	 * Everything a new document can start from: the curated set, then the
	 * studio's own.
	 *
	 * @param Actor                $actor Who is asking.
	 * @param array<string, mixed> $in    kind?, category?, q?.
	 * @return array<string, mixed>
	 */
	public function all( Actor $actor, array $in = array() ): array {
		$kind     = (string) ( $in['kind'] ?? '' );
		$category = (string) ( $in['category'] ?? '' );
		$looking  = trim( (string) ( $in['q'] ?? '' ) );

		$out = array();
		foreach ( self::curated() as $key => $one ) {
			$out[] = array(
				'id'          => 'builtin:' . $key,
				'name'        => (string) $one['name'],
				'kind'        => (string) $one['kind'],
				'category'    => (string) $one['category'],
				'tags'        => (array) $one['tags'],
				'description' => (string) $one['description'],
				'builtin'     => true,
			);
		}

		// Every one of the studio's own: cut at 200 by name before the
		// filters ran, template 201 never appeared and a search for its
		// name found nothing (F-0343).
		$rows = $this->plugin->service( 'templates' )->repository()->where(
			array( 'type' => self::TYPE ),
			'name'
		);
		foreach ( $rows as $row ) {
			$row   = (array) $row;
			$saved = json_decode( (string) ( $row['content'] ?? '' ), true );
			$tags  = json_decode( (string) ( $row['tags'] ?? '' ), true );
			$out[] = array(
				'id'          => (string) $row['uid'],
				'name'        => (string) $row['name'],
				'kind'        => (string) ( is_array( $saved ) ? ( $saved['kind'] ?? '' ) : '' ),
				'category'    => (string) ( $row['category'] ?? '' ),
				'tags'        => is_array( $tags ) ? $tags : array(),
				'description' => (string) ( $row['description'] ?? '' ),
				'builtin'     => false,
			);
		}

		$out = array_values(
			array_filter(
				$out,
				static function ( array $one ) use ( $kind, $category, $looking ): bool {
					if ( '' !== $kind && $kind !== $one['kind'] ) {
						return false;
					}
					if ( '' !== $category && $category !== $one['category'] ) {
						return false;
					}
					if ( '' === $looking ) {
						return true;
					}
					// Name, what it is for, and its tags: somebody searching
					// "retainer" is searching for the idea, not the title.
					$haystack = strtolower(
						$one['name'] . ' ' . $one['description'] . ' ' . implode( ' ', (array) $one['tags'] )
					);
					return str_contains( $haystack, strtolower( $looking ) );
				}
			)
		);

		unset( $actor );

		// The one each kind starts from comes first, and says so.
		$defaults = $this->defaults();
		foreach ( $out as $at => $one ) {
			$out[ $at ]['default'] = ( $defaults[ $one['kind'] ] ?? '' ) === $one['id'];
		}
		usort( $out, static fn( array $a, array $b ): int => (int) $b['default'] <=> (int) $a['default'] );

		return array(
			'templates'  => $out,
			'categories' => self::categories(),
		);
	}

	/**
	 * Which template each kind starts from: kind => template id.
	 *
	 * @return array<string, string>
	 */
	public function defaults(): array {
		$said = $this->plugin->settings()->get( 'documents', 'default_templates', array() );
		return is_array( $said ) ? array_map( 'strval', $said ) : array();
	}

	/**
	 * The template a new document of a kind starts from, when there is one
	 * and it is still there.
	 *
	 * @param string $kind The kind of document.
	 * @return array<string, mixed>|null
	 */
	public function default_for( string $kind ): ?array {
		$id = $this->defaults()[ $kind ] ?? '';
		if ( '' === $id ) {
			return null;
		}
		try {
			$found = $this->one( $this->plugin->actor(), $id );
		} catch ( ActionError $gone ) {
			// Deleted since: a blank page, as if nobody had chosen.
			unset( $gone );
			return null;
		}
		return $kind === $found['kind'] ? $found : null;
	}

	/**
	 * Makes a template the one its kind starts from, or clears it.
	 *
	 * @param Actor  $actor Who is choosing.
	 * @param string $kind  The kind of document.
	 * @param string $id    The template, or '' for a blank page.
	 * @return array<string, string> Every kind's default, after.
	 * @throws ActionError When the kind or the template does not fit.
	 */
	public function set_default( Actor $actor, string $kind, string $id ): array {
		if ( ! isset( DocumentsModule::kinds()[ $kind ] ) ) {
			throw ActionError::validation( __( 'That is not a kind of document.', 'cliezoo' ) );
		}
		$defaults = $this->defaults();
		if ( '' === $id ) {
			unset( $defaults[ $kind ] );
		} else {
			$found = $this->one( $actor, $id );
			if ( $kind !== $found['kind'] ) {
				throw ActionError::validation( __( 'That template is for another kind of document.', 'cliezoo' ) );
			}
			$defaults[ $kind ] = $id;
		}
		$this->plugin->settings()->update( 'documents', array( 'default_templates' => (object) $defaults ) );
		return $this->defaults();
	}

	/**
	 * One template, with its blocks, for a preview or for using.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $id    "builtin:key" or a template's uid.
	 * @return array<string, mixed>
	 * @throws ActionError When there is no such template.
	 */
	public function one( Actor $actor, string $id ): array {
		unset( $actor );

		if ( str_starts_with( $id, 'builtin:' ) ) {
			$found = self::curated()[ substr( $id, 8 ) ] ?? null;
			if ( ! is_array( $found ) ) {
				throw ActionError::not_found();
			}
			return array(
				'id'          => $id,
				'name'        => (string) $found['name'],
				'kind'        => (string) $found['kind'],
				'category'    => (string) $found['category'],
				'description' => (string) $found['description'],
				'type'        => (string) ( $found['type'] ?? '' ),
				'blocks'      => Documents::clean_blocks( $found['blocks'] ),
				'builtin'     => true,
			);
		}

		$row = $this->plugin->service( 'templates' )->repository()->find_by_uid( $id );
		if ( ! is_array( $row ) || self::TYPE !== (string) $row['type'] || ! empty( $row['deleted_at'] ) ) {
			throw ActionError::not_found();
		}
		$saved = json_decode( (string) ( $row['content'] ?? '' ), true );
		$saved = is_array( $saved ) ? $saved : array();

		return array(
			'id'          => (string) $row['uid'],
			'name'        => (string) $row['name'],
			'kind'        => (string) ( $saved['kind'] ?? '' ),
			'category'    => (string) ( $row['category'] ?? '' ),
			'description' => (string) ( $row['description'] ?? '' ),
			'blocks'      => Documents::clean_blocks( $saved['blocks'] ?? array() ),
			'terms'       => (string) ( $saved['terms'] ?? '' ),
			'builtin'     => false,
		);
	}

	/**
	 * A document made for a deal starts from what the deal sells.
	 *
	 * The deal's products become the template's pricing table — the first
	 * one it has, or a new one at the end — in the deal's money, so a quote
	 * is not the deal's lines typed out again. The deal's own discount stays
	 * on the deal and the invoice made from it: a pricing table discounts
	 * line by line and has no discount of its own to carry it.
	 *
	 * @param Actor                $actor  Who is making it.
	 * @param string               $deal   The deal's uid.
	 * @param array<string, mixed> $values What the document is being made with.
	 * @return array<string, mixed> The same, priced from the deal where it has products.
	 */
	private function priced_from_deal( Actor $actor, string $deal, array $values ): array {
		if ( ! $this->plugin->entities()->has( 'deal_lines' ) ) {
			return $values;
		}
		$row   = $this->plugin->service( 'deals' )->load( $actor, $deal );
		$lines = $this->plugin->service( 'deal_lines' )->repository()->where( array( 'deal_id' => (int) $row['id'] ), 'position', 500 );
		if ( ! $lines ) {
			return $values;
		}
		$rows     = array();
		$products = $this->plugin->entities()->has( 'products' ) ? $this->plugin->service( 'products' )->repository() : null;
		foreach ( $lines as $line ) {
			// The catalogue item it is, kept: dropped here, the invoice made
			// from the quote was no longer that product in any report.
			$product = ( $products && ! empty( $line['product_id'] ) ) ? $products->find( (int) $line['product_id'] ) : null;
			$rows[]  = array_filter(
				array(
					'product'       => is_array( $product ) ? (string) $product['uid'] : '',
					'title'         => (string) $line['title'],
					'quantity'      => (float) $line['quantity'],
					'rate'          => (int) $line['rate'],
					'discount'      => (float) ( $line['discount_value'] ?? 0 ),
					'discount_type' => (string) ( $line['discount_type'] ?? '' ),
				),
				static fn( $value ): bool => '' !== $value && 0.0 !== $value
			);
		}
		$blocks = (array) ( $values['content'] ?? array() );
		$at     = null;
		foreach ( $blocks as $index => $block ) {
			if ( is_array( $block ) && 'pricing' === (string) ( $block['type'] ?? '' ) ) {
				$at = $index;
				break;
			}
		}
		if ( null === $at ) {
			$blocks[] = array(
				'type' => 'pricing',
				'rows' => $rows,
			);
		} else {
			$blocks[ $at ]['rows'] = $rows;
		}
		$values['content'] = array_values( $blocks );
		if ( empty( $values['currency'] ) && ! empty( $row['currency'] ) ) {
			$values['currency'] = (string) $row['currency'];
		}
		return $values;
	}

	/**
	 * A new document from a template.
	 *
	 * The template decides the words and the kind; everything else is the
	 * studio's, because a template that carried a client would be a template
	 * for one client.
	 *
	 * @param Actor                $actor Who is making it.
	 * @param string               $id    The template.
	 * @param array<string, mixed> $in    name?, client?, contact?, lead?, deal?, project?, kind?.
	 * @return array<string, mixed>
	 */
	public function from_template( Actor $actor, string $id, array $in ): array {
		$template = $this->one( $actor, $id );

		$values = array(
			'kind'        => (string) ( $in['kind'] ?? '' ) !== ''
				? (string) $in['kind']
				: (string) $template['kind'],
			'name'        => '' !== trim( (string) ( $in['name'] ?? '' ) )
				? trim( (string) $in['name'] )
				: (string) $template['name'],
			'content'     => $template['blocks'],
			'template_id' => $template['builtin'] ? null : $id,
		);
		if ( ! empty( $template['terms'] ) ) {
			$values['terms_text'] = (string) $template['terms'];
		}
		// What kind of proposal or contract it is, from the editable list.
		if ( '' !== (string) ( $template['type'] ?? '' ) && in_array( $values['kind'], array( 'proposal', 'contract' ), true ) ) {
			$values[ $values['kind'] . '_type' ] = (string) $template['type'];
		}
		foreach ( array( 'client', 'contact', 'lead', 'deal', 'project', 'currency', 'expires_on' ) as $carried ) {
			if ( ! empty( $in[ $carried ] ) ) {
				$values[ $carried ] = $in[ $carried ];
			}
		}
		if ( ! empty( $in['deal'] ) ) {
			$values = $this->priced_from_deal( $actor, (string) $in['deal'], $values );
		}

		return (array) $this->plugin->service( 'documents' )->create(
			$actor,
			array_filter( $values, static fn( $value ): bool => null !== $value )
		);
	}

	/**
	 * Keeps a document's wording as a template.
	 *
	 * The blocks as they stand, not the snapshot: a template is for writing
	 * the next one, and the next one is not being sent to this client.
	 *
	 * @param Actor                $actor Who is keeping it.
	 * @param string               $uid   The document.
	 * @param array<string, mixed> $in    name?, description?, category?, tags?.
	 * @return array<string, mixed>
	 */
	public function save_as_template( Actor $actor, string $uid, array $in ): array {
		$row  = (array) $this->plugin->service( 'documents' )->load( $actor, $uid, Policy::VIEW );
		$name = trim( wp_strip_all_tags( (string) ( $in['name'] ?? '' ) ) );
		$tags = $in['tags'] ?? array();

		// insert() hands back the row it wrote, uid and all.
		$made = $this->plugin->service( 'templates' )->repository()->insert(
			array(
				'type'        => self::TYPE,
				'name'        => mb_substr( '' !== $name ? $name : (string) $row['name'], 0, 190 ),
				'description' => mb_substr( trim( wp_strip_all_tags( (string) ( $in['description'] ?? '' ) ) ), 0, 400 ),
				'category'    => mb_substr( (string) ( $in['category'] ?? '' ), 0, 80 ),
				'tags'        => (string) wp_json_encode( is_array( $tags ) ? array_values( $tags ) : array() ),
				'content'     => (string) wp_json_encode(
					array(
						'kind'   => (string) $row['kind'],
						'blocks' => $this->plugin->get( Documents::class )->blocks_of( $row ),
						'terms'  => (string) ( $row['terms_text'] ?? '' ),
					)
				),
				'is_builtin'  => 0,
			)
		);

		return array(
			'id'   => (string) ( $made['uid'] ?? '' ),
			'name' => (string) ( $made['name'] ?? '' ),
		);
	}

	/**
	 * A copy of a template, built-in or the studio's own, kept as one of
	 * the studio's (C-0230): the way to start a new template from one that
	 * is nearly right.
	 *
	 * @param Actor  $actor Who is copying it.
	 * @param string $id    The template: a uid, or "builtin:key".
	 * @param string $name  What to call the copy; empty for "… (copy)".
	 * @return array{id: string, name: string}
	 */
	public function duplicate( Actor $actor, string $id, string $name = '' ): array {
		$from = $this->one( $actor, $id );
		$name = trim( wp_strip_all_tags( $name ) );
		$made = $this->plugin->service( 'templates' )->repository()->insert(
			array(
				'type'        => self::TYPE,
				/* translators: %s: a template's name. */
				'name'        => mb_substr( '' !== $name ? $name : sprintf( __( '%s (copy)', 'cliezoo' ), (string) $from['name'] ), 0, 190 ),
				'description' => mb_substr( (string) $from['description'], 0, 400 ),
				'category'    => mb_substr( (string) $from['category'], 0, 80 ),
				'tags'        => (string) wp_json_encode( array() ),
				'content'     => (string) wp_json_encode(
					array(
						'kind'   => (string) $from['kind'],
						'blocks' => (array) $from['blocks'],
						'terms'  => (string) ( $from['terms'] ?? '' ),
					)
				),
				'is_builtin'  => 0,
			)
		);
		return array(
			'id'   => (string) ( $made['uid'] ?? '' ),
			'name' => (string) ( $made['name'] ?? '' ),
		);
	}
}
