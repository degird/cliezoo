<?php
/**
 * One engine for every document a studio sends: quotes, proposals, contracts.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Documents;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\Field;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Dashboard\Metrics;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Core\Rest\RouteRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * A quote, a proposal and a contract are one thing with three jobs.
 *
 * Every product in this market builds them separately and a studio pays for
 * it twice: the quote's wording cannot be reused in the proposal, the
 * contract's terms live in a different editor, and the numbers on all three
 * disagree because each was typed. So there is one engine here, with a kind
 * on it — and the kind decides its series, what it asks for and what a client
 * may do with it, not which table it lives in.
 *
 * What a document *is* is a list of blocks. Not HTML somebody pasted: a
 * heading, a paragraph, a priced table, a signature panel, each with its own
 * settings, because a document made of blocks can be re-styled, translated,
 * turned into a template and read out by a screen reader — and one made of
 * pasted markup can only be edited by whoever pasted it.
 *
 * Three rules hold the whole thing together. Nothing is sent until somebody
 * chooses to send it, because an email cannot be taken back. What was sent is
 * frozen at that moment, so a client reading a document sees what was agreed
 * rather than what has been edited since. And a document past its date is
 * expired by arithmetic rather than by a job that might not have run — a quote
 * that quietly stays open for six months is a price a studio no longer
 * charges.
 *
 * Deliberately absent from Free, and named as Pro on the screens rather than
 * offered and refused: real-time co-editing, block comments, version history
 * with compare and restore, advanced approval rules, time-on-section
 * analytics, AI writing, and placing fields on an uploaded PDF.
 */
final class DocumentsModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'documents';
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies(): array {
		return array( 'clients' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function switchable(): bool {
		return true;
	}

	/**
	 * The kinds of document this engine makes, and the series each numbers in.
	 *
	 * One series per kind rather than one for all of them, because a client
	 * asking about "quote 14" and an accountant asking about "contract 14"
	 * are asking about two different pieces of paper.
	 *
	 * @return array<string, string>
	 */
	public static function kinds(): array {
		return array(
			'quote'    => 'QUO',
			'proposal' => 'PRP',
			'contract' => 'CTR',
			'sow'      => 'SOW',
		);
	}

	/**
	 * Where a document can be in its life.
	 *
	 * `viewed` is kept apart from `sent` because the gap between them is the
	 * most useful thing a studio can know: a proposal sent four days ago and
	 * never opened is a different conversation from one read three times.
	 *
	 * @return array<int, string>
	 */
	public static function statuses(): array {
		return array(
			'draft',
			'awaiting_approval',
			'approved',
			'sent',
			'viewed',
			'accepted',
			'declined',
			'expired',
			'void',
			// A signed agreement brought to an end: it happened, and then it
			// stopped (Documents::terminate).
			'terminated',
			// A contract carried on by its renewal, once the renewal was
			// accepted (Documents::renew).
			'renewed',
		);
	}

	/**
	 * The blocks a document can be made of.
	 *
	 * A closed list on purpose: a block type nothing can draw is a document
	 * that renders as a blank page on the one screen that matters, which is
	 * the client's. Pro adds to this through the same filter rather than by
	 * storing something Free cannot read.
	 *
	 * @return array<int, string>
	 */
	public static function blocks(): array {
		/**
		 * The block types a document may hold.
		 *
		 * @param array $blocks Type names.
		 */
		return (array) apply_filters(
			'cliezoo_document_blocks',
			array(
				'heading',
				'text',
				'divider',
				'spacer',
				'page_break',
				'image',
				'video',
				'columns',
				'table',
				'pricing',
				'schedule',
				'timeline',
				'team',
				'testimonials',
				'terms',
				'signature',
				'attachment',
				'embed',
				'accept',
				'cover',
				'band',
				'field',
			)
		);
	}

	/**
	 * Page sizes a document can be laid out for.
	 *
	 * @return array<int, string>
	 */
	public static function pages(): array {
		return array( 'a4', 'letter', 'legal', 'custom' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function entities(): array {
		return array(
			( new Entity(
				'documents',
				array(
					// Which of the four it is. Asked for once and then fixed:
					// readonly would have meant it could not be given at all,
					// and changing it later would leave a QUO- number on a
					// signed agreement — so the write is refused instead, with
					// the reason.
					'kind'            => Field::enum( array_keys( self::kinds() ) )->required()->filterable()->label( __( 'Kind', 'cliezoo' ) ),
					'number'          => Field::text( 60 )->readonly()->searchable()->sortable()->filterable()->label( __( 'Number', 'cliezoo' ) ),
					'name'            => Field::text( 190 )->required()->searchable()->sortable()->label( __( 'Name', 'cliezoo' ) ),
					'status'          => Field::enum( self::statuses() )->default( 'draft' )->readonly()->filterable()->sortable()->label( __( 'Status', 'cliezoo' ) ),

					// Who it is for and what it belongs to. A document can be
					// for a lead who is not a client yet — which is most
					// proposals — so the client is not required.
					'client_id'       => Field::ref( 'clients' )->filterable()->label( __( 'Client', 'cliezoo' ) ),
					'contact_id'      => Field::ref( 'contacts' )->filterable()->label( __( 'Contact', 'cliezoo' ) ),
					'lead_id'         => Field::ref( 'leads' )->filterable()->label( __( 'Lead', 'cliezoo' ) ),
					'deal_id'         => Field::ref( 'deals' )->filterable()->label( __( 'Deal', 'cliezoo' ) ),
					'project_id'      => Field::ref( 'projects' )->filterable()->label( __( 'Project', 'cliezoo' ) ),

					'currency'        => Field::currency()->filterable(),
					'language'        => Field::text( 12 )->label( __( 'Language', 'cliezoo' ) ),
					'value'           => Field::money()->in( 'currency' )->sortable()->label( __( 'Value', 'cliezoo' ) ),

					// What the document is: a list of blocks with their own
					// settings, not markup somebody pasted.
					'content'         => Field::json()->label( __( 'Content', 'cliezoo' ) ),
					'page'            => Field::json()->label( __( 'Page', 'cliezoo' ) ),
					'footer'          => Field::text( 200 )->label( __( 'Footer', 'cliezoo' ) ),
					'terms_text'      => Field::longtext()->label( __( 'Terms and conditions', 'cliezoo' ) ),
					// A word to the client beside the price — what is not
					// included, what happens next (C-0246).
					'notes'           => Field::longtext()->label( __( 'Notes', 'cliezoo' ) ),

					// A quote with no end is a price a studio no longer
					// charges, still being agreed to.
					'expires_on'      => Field::date()->filterable()->sortable()->label( __( 'Open until', 'cliezoo' ) ),

					// What a quote promises about time, and what it asks for up
					// front. A deposit is a share rather than an amount so it
					// survives the client choosing a different option: half of
					// whatever they picked is still half.
					'delivery_on'     => Field::date()->filterable()->label( __( 'Delivered by', 'cliezoo' ) ),
					// Or a turnaround in working days, from which the delivery date is
					// worked out the day it is accepted — skipping the weekend and the
					// holidays set in Localization.
					'turnaround_days' => Field::int()->range( 0, 365 )->label( __( 'Turnaround (working days)', 'cliezoo' ) ),
					'deposit_percent' => Field::int()->range( 0, 100 )->label( __( 'Deposit (%)', 'cliezoo' ) ),
					// Or a set amount, which wins when both are given.
					'deposit_amount'  => Field::money()->in( 'currency' )->label( __( 'Deposit (amount)', 'cliezoo' ) ),
					// Asked for the moment it is accepted: the deposit invoice
					// is raised then and the client is taken to pay it.
					'deposit_upfront' => Field::bool()->default( false )->label( __( 'Ask for the deposit when it is accepted', 'cliezoo' ) ),
					// Off for a document that is read, or signed, but not
					// accepted on the page — agreed on a call, say.
					'show_accept'     => Field::bool()->default( true )->label( __( 'Let the client accept it on the page', 'cliezoo' ) ),

					// What a contract says about its own life. A renewal
					// nobody is reminded of is a contract that renews itself
					// quietly, which is the thing clients hate most.
					// What sort of proposal or contract it is, from a list the
					// workspace keeps: a second word beside the kind, for
					// sorting and reporting, never instead of it.
					'proposal_type'   => Field::listed( 'proposal_types' )->filterable()->label( __( 'Proposal type', 'cliezoo' ) ),
					'contract_type'   => Field::listed( 'contract_types' )->filterable()->label( __( 'Contract type', 'cliezoo' ) ),
					'starts_on'       => Field::date()->filterable()->sortable()->label( __( 'Starts', 'cliezoo' ) ),
					'ends_on'         => Field::date()->filterable()->sortable()->label( __( 'Ends', 'cliezoo' ) ),
					'auto_renew'      => Field::bool()->filterable()->label( __( 'Renews itself', 'cliezoo' ) ),
					'renewal_days'    => Field::int()->label( __( 'Renews for (days)', 'cliezoo' ) ),
					'notice_days'     => Field::int()->label( __( 'Notice needed (days)', 'cliezoo' ) ),
					// The contract this one renews, when it is a renewal.
					'renews_id'       => Field::ref( 'documents' )->filterable()->label( __( 'Renews', 'cliezoo' ) ),
					// The deal opened for its renewal, so it is opened once.
					'renewal_deal_id' => Field::ref( 'deals' )->readonly()->label( __( 'Renewal deal', 'cliezoo' ) ),

					// Signed somewhere else and kept here: the PDF is an
					// attachment on the record, and this says the agreement
					// did not come from this engine so nobody waits for a
					// signature that already happened on paper.
					'external'        => Field::bool()->filterable()->label( __( 'Signed elsewhere', 'cliezoo' ) ),

					// And the agreement itself when it came from elsewhere.
					// The uploaded file *is* the record rather than something
					// clipped to one: a contract signed on paper has no
					// blocks, and a record that draws as an empty page is a
					// record nobody believes.
					'file_id'         => Field::ref( 'files' )->filterable()->label( __( 'The file', 'cliezoo' ) ),

					'sent_at'         => Field::datetime()->readonly()->filterable()->label( __( 'Sent', 'cliezoo' ) ),
					// Whether each signer confirms who they are with a code sent to
					// their email before they can sign.
					'verify_signers'  => Field::bool()->label( __( 'Signers confirm with a code sent to their email', 'cliezoo' ) ),
					// When it is set to go, while it waits. Set and cleared by
					// the send, never typed.
					'send_at'         => Field::datetime()->readonly()->label( __( 'Goes on', 'cliezoo' ) ),
					'viewed_at'       => Field::datetime()->readonly()->filterable()->label( __( 'First opened', 'cliezoo' ) ),
					'views'           => Field::int()->default( 0 )->readonly()->label( __( 'Times opened', 'cliezoo' ) ),
					'last_viewed_at'  => Field::datetime()->readonly()->filterable()->sortable()->label( __( 'Last opened', 'cliezoo' ) ),
					'accepted_at'     => Field::datetime()->readonly()->filterable()->label( __( 'Accepted', 'cliezoo' ) ),
					'declined_at'     => Field::datetime()->readonly()->filterable()->label( __( 'Declined', 'cliezoo' ) ),
					// Who said yes, in their own words. Not a signature —
					// that is its own thing with its own evidence — but the
					// name and address of whoever pressed the button.
					'decided_name'    => Field::text( 190 )->readonly()->label( __( 'Decided by', 'cliezoo' ) ),
					'decided_email'   => Field::email()->readonly()->label( __( 'Their address', 'cliezoo' ) ),
					'decline_reason'  => Field::text( 400 )->readonly()->label( __( 'Why', 'cliezoo' ) ),

					// One internal approval, which is what a studio of five
					// actually needs: somebody other than the author says the
					// price is right before it leaves the building.
					'approval_needed' => Field::bool()->filterable()->label( __( 'Needs approving', 'cliezoo' ) ),
					'approved_by'     => Field::user()->readonly()->label( __( 'Approved by', 'cliezoo' ) ),
					'approved_at'     => Field::datetime()->readonly()->label( __( 'Approved', 'cliezoo' ) ),
					'approval_note'   => Field::text( 400 )->readonly()->label( __( 'What they said', 'cliezoo' ) ),
					// Each step of the flow has its day (C-0254, A-0146):
					// put up for approval, sent back to change, and turned
					// into what came next (A-0145).
					'submitted_at'    => Field::datetime()->readonly()->label( __( 'Put up for approval', 'cliezoo' ) ),
					'sent_back_at'    => Field::datetime()->readonly()->label( __( 'Sent back', 'cliezoo' ) ),
					'converted_at'    => Field::datetime()->readonly()->filterable()->label( __( 'Converted', 'cliezoo' ) ),
					// The document this one was made from, as a quote turned
					// into a contract names the quote (C-0259).
					'source_id'       => Field::ref( 'documents' )->readonly()->label( __( 'Made from', 'cliezoo' ) ),

					'owner_id'        => Field::ref( 'members' )->filterable()->label( __( 'Owner', 'cliezoo' ) ),
					'template_id'     => Field::ref( 'templates' )->label( __( 'From template', 'cliezoo' ) ),
					'tags'            => Field::json()->label( __( 'Tags', 'cliezoo' ) ),

					// What the client was actually sent, frozen at that
					// moment. A client reading a document sees what was
					// agreed rather than what has been edited since.
					'snapshot'        => Field::json()->readonly(),
					// What was written into its fields, in the act of accepting
					// or signing it (DocumentFields).
					'filled'          => Field::json()->readonly(),

					// The sealed copy made when the last signer signed: the
					// agreement and its audit certificate in one PDF whose
					// digital seal shows any later change. Kept, never remade.
					'signed_file_id'  => Field::ref( 'files' )->readonly()->hidden(),

					// What it turned into: the invoice, the project, the
					// contract that followed the quote. A map rather than a
					// column per kind, because the list grows with the product
					// and a column each would be a migration every time.
					'became'          => Field::json()->readonly()->label( __( 'Became', 'cliezoo' ) ),

					// When the last of the people who had to sign it did.
					'signed_at'       => Field::datetime()->readonly()->filterable()->label( __( 'Signed', 'cliezoo' ) ),
					'terminated_on'   => Field::date()->readonly()->filterable()->label( __( 'Ended on', 'cliezoo' ) ),
					'terminated_why'  => Field::text( 400 )->readonly()->label( __( 'Why it ended', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'    => 'documents',
					'owner_field'   => 'owner_id',
					'client_field'  => 'client_id',
					'searchable'    => true,
					'custom_fields' => true,
					'title_field'   => 'name',
					'default_sort'  => '-created_at',
					'path'          => 'documents/{uid}',
					'icon'          => 'file-text',
					'shareable'     => true,
					'indexes'       => array(
						'kind'   => array( 'kind', 'status' ),
						'client' => array( 'client_id', 'status' ),
						'deal'   => array( 'deal_id' ),
						'expiry' => array( 'status', 'expires_on' ),
					),
					// One document to a number, held by the database too.
					'unique'        => array( 'numbered' => array( 'number' ) ),
					'fulltext'      => array(
						'search' => array( 'name', 'number', 'terms_text' ),
					),
					'label'         => __( 'Document', 'cliezoo' ),
					'plural_label'  => __( 'Documents', 'cliezoo' ),
					'create_toggle' => 'create_quotes',
				)
			),
			// Each opening of a document: when, through which link, whose.
			( new Entity(
				'document_views',
				array(
					'document_id' => Field::ref( 'documents' )->required()->filterable(),
					'link'        => Field::text( 26 ),
					'signer'      => Field::text( 190 ),
					'agent'       => Field::text( 255 ),
				)
			) )->with(
				array(
					'public'      => false,
					'soft_delete' => false,
					'activity'    => false,
					'indexes'     => array( 'document' => array( 'document_id', 'created_at' ) ),
				)
			),
			// Each step of a signing, only ever added to.
			( new Entity(
				'signature_events',
				array(
					'document_id' => Field::ref( 'documents' )->required()->filterable(),
					'signer_id'   => Field::ref( 'document_signers' )->filterable(),
					'event'       => Field::text( 30 )->required()->filterable(),
					'summary'     => Field::text( 255 ),
					'ip'          => Field::text( 45 ),
					'agent'       => Field::text( 255 ),
					'fingerprint' => Field::text( 64 ),
				)
			) )->with(
				array(
					'public'      => false,
					'soft_delete' => false,
					'activity'    => false,
					'indexes'     => array( 'document' => array( 'document_id', 'created_at' ) ),
				)
			),
			( new Entity(
				'document_signers',
				array(
					'document_id'    => Field::ref( 'documents' )->required()->filterable()->label( __( 'Document', 'cliezoo' ) ),
					'name'           => Field::text( 190 )->required()->label( __( 'Who', 'cliezoo' ) ),
					'email'          => Field::email()->required()->label( __( 'Their address', 'cliezoo' ) ),
					// Whose side they are on. A contract with only the
					// client's signature on it is half an agreement, and a
					// studio that cannot countersign has to print it.
					'role'           => Field::enum( array( 'client', 'us' ) )->default( 'client' )->filterable()->label( __( 'Side', 'cliezoo' ) ),
					'position'       => Field::int()->default( 0 )->sortable(),
					// Written by signing and refusing alone: an edit that set it put a
					// signature back to "not yet", or called somebody signed who never was.
					'status'         => Field::enum( array( 'pending', 'signed', 'declined' ) )->default( 'pending' )->readonly()->filterable()->label( __( 'Status', 'cliezoo' ) ),
					'asked_at'       => Field::datetime()->readonly()->label( __( 'Asked', 'cliezoo' ) ),
					'reminded_at'    => Field::datetime()->readonly()->label( __( 'Reminded', 'cliezoo' ) ),
					'signed_at'      => Field::datetime()->readonly()->filterable()->label( __( 'Signed', 'cliezoo' ) ),
					'declined_at'    => Field::datetime()->readonly()->label( __( 'Declined', 'cliezoo' ) ),
					// The name they signed with, which is not always the name
					// the studio typed: people sign as they sign.
					'signed_name'    => Field::text( 190 )->readonly()->label( __( 'Signed as', 'cliezoo' ) ),
					'signature_way'  => Field::enum( array( 'drawn', 'typed', 'uploaded' ) )->readonly()->label( __( 'How', 'cliezoo' ) ),
					// The picture. Hidden, because a signature image belongs
					// to the document it is on and not to any list, and never
					// rendered as markup.
					'signature_data' => Field::longtext()->hidden(),
					// What can be shown afterwards: the address it was sent
					// to, where it was signed from, when, and the fingerprint
					// of what was signed. Hidden for the same reason.
					'evidence'       => Field::json()->hidden(),
					// A code sent to their address, to show the person signing
					// is the one it was sent to. Kept hashed, never shown.
					'code_hash'      => Field::text( 64 )->hidden(),
					'code_sent_at'   => Field::datetime()->hidden(),
					'code_tries'     => Field::int()->default( 0 )->hidden(),
					'said'           => Field::text( 400 )->readonly()->label( __( 'What they said', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'   => 'documents',
					'parent'       => array( 'documents', 'document_id' ),
					'title_field'  => 'name',
					'default_sort' => 'position',
					'soft_delete'  => false,
					'indexes'      => array(
						'document' => array( 'document_id', 'position' ),
					),
					// One address, one signature. The check before saving says
					// so in words; this says so even when two requests a
					// moment apart both read "nobody with that address yet".
					'unique'       => array(
						'one' => array( 'document_id', 'email' ),
					),
					'label'        => __( 'Signer', 'cliezoo' ),
					'plural_label' => __( 'Signers', 'cliezoo' ),
				)
			),
		);
	}

	/**
	 * What a workspace can set about its documents.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function settings(): array {
		return array(
			// How long a quote stays open when nobody said. Nought means it
			// does not expire, which is a choice rather than a default.
			'open_for_days'     => array(
				'type'    => 'integer',
				'default' => 30,
			),
			// The time zone a turnaround is counted in when it becomes a
			// delivery date: '' is the workspace's own. For a studio that
			// delivers on its client's calendar rather than its own.
			'delivery_timezone' => array(
				'type'      => 'string',
				'maxLength' => 64,
				'default'   => '',
			),
			// Whether a document has to be approved by somebody before it can
			// be sent. Off by default: a studio of one would be asking itself
			// for permission.
			'approval_required' => array(
				'type'    => 'boolean',
				'default' => false,
			),
			// Only above this value, in minor units: nought is every one.
			'approval_over'     => array(
				'type'    => 'integer',
				'minimum' => 0,
				'default' => 0,
			),
			// Who approves, by member uid: '' is anybody but its author.
			'approver'          => array(
				'type'      => 'string',
				'maxLength' => 26,
				'default'   => '',
			),
			// A renewal deal opened on the pipeline when a signed contract's
			// notice period begins.
			'renewal_deals'     => array(
				'type'    => 'boolean',
				'default' => false,
			),
			// The page a new document is laid out for.
			'page_size'         => array(
				'type'    => 'string',
				'default' => 'a4',
				'enum'    => self::pages(),
			),
			'page_landscape'    => array(
				'type'    => 'boolean',
				'default' => false,
			),
			// What every document ends with unless it says otherwise.
			'footer'            => array(
				'type'    => 'string',
				'default' => '',
			),
			'terms_text'        => array(
				'type'    => 'string',
				'default' => '',
			),
			// Which template a new document of each kind starts from when
			// nobody picked one: kind => "builtin:key" or a template's uid.
			'default_templates' => array(
				'type'                 => 'object',
				'default'              => array(),
				'additionalProperties' => array(
					'type'      => 'string',
					'maxLength' => 60,
				),
			),
		);
	}

	/**
	 * Registers the service, its settings, its rules and its actions.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		add_filter(
			'cliezoo_lists',
			static function ( array $lists ): array {
				$lists['proposal_types'] = array(
					'label' => __( 'Proposal types', 'cliezoo' ),
					'seeds' => array(
						array( 'branding', __( 'Branding', 'cliezoo' ) ),
						array( 'website', __( 'Website', 'cliezoo' ) ),
						array( 'marketing', __( 'Marketing', 'cliezoo' ) ),
						array( 'development', __( 'Development', 'cliezoo' ) ),
						array( 'consulting', __( 'Consulting', 'cliezoo' ) ),
						array( 'retainer', __( 'Retainer', 'cliezoo' ) ),
						// The rest of the seven the row names (C-0253).
						array( 'maintenance', __( 'Maintenance', 'cliezoo' ) ),
						array( 'project', __( 'Project', 'cliezoo' ) ),
						array( 'renewal', __( 'Renewal', 'cliezoo' ) ),
						array( 'service', __( 'Service', 'cliezoo' ) ),
						array( 'other', __( 'Other', 'cliezoo' ) ),
					),
				);
				$lists['contract_types'] = array(
					'label' => __( 'Contract types', 'cliezoo' ),
					'seeds' => array(
						array( 'services', __( 'Services agreement', 'cliezoo' ) ),
						array( 'retainer', __( 'Retainer', 'cliezoo' ) ),
						array( 'project', __( 'Project agreement', 'cliezoo' ) ),
						array( 'nda', __( 'Non-disclosure', 'cliezoo' ) ),
						array( 'licence', __( 'Licence', 'cliezoo' ) ),
						array( 'subcontract', __( 'Subcontract', 'cliezoo' ) ),
						array( 'other', __( 'Other', 'cliezoo' ) ),
					),
				);
				return $lists;
			}
		);
		$plugin->container()->set( Documents::class, static fn(): Documents => new Documents( $plugin ) );
		$plugin->container()->set( DocumentTrail::class, static fn(): DocumentTrail => new DocumentTrail( $plugin ) );
		$plugin->container()->set( DocumentSending::class, static fn(): DocumentSending => new DocumentSending( $plugin ) );
		// Whether it has to be approved, and whether the person reading may
		// approve it, as the server will hold them: the screen draws its
		// buttons from these rather than guessing from the role.
		add_filter(
			'cliezoo_documents_read',
			static function ( array $out, $actor, array $row ) use ( $plugin ): array {
				$out['needs_approval'] = Documents::needs_approval( $row );
				$out['can_approve']    = $actor instanceof Actor && $out['needs_approval'] && $plugin->get( Documents::class )->may_approve( $actor, $row );
				return $out;
			},
			10,
			3
		);
		// Accepted with a deposit asked upfront and not yet paid: said on the
		// record, so the screen can say what is being waited for.
		add_filter(
			'cliezoo_documents_read',
			static function ( array $out, $actor, array $row ) use ( $plugin ): array {
				unset( $actor );
				$out['awaiting_deposit'] = $plugin->get( DocumentTurns::class )->awaiting_deposit( $row );
				return $out;
			},
			10,
			3
		);

		// Unanswered documents about to close are said to their owners.
		add_action(
			'cliezoo_every_day',
			static function () use ( $plugin ): void {
				if ( $plugin->container()->has( \Cliezoo\Platform\Notifications\Notifier::class ) ) {
					$plugin->get( Documents::class )->alert_expiring();
				}
				// And, where the studio asked, a renewal deal for each contract
				// whose notice period has begun.
				if ( $plugin->settings()->get( 'documents', 'renewal_deals', false ) ) {
					$plugin->get( Documents::class )->renewal_deals_due();
				}
			}
		);

		// A document set to go later goes when its moment comes.
		add_action(
			'cliezoo_job_document_send',
			static function ( array $args ) use ( $plugin ): void {
				$plugin->get( DocumentSending::class )->send_scheduled( $args );
			}
		);
		$plugin->container()->set( DocumentPage::class, static fn(): DocumentPage => new DocumentPage( $plugin ) );
		$plugin->container()->set( DocumentTurns::class, static fn(): DocumentTurns => new DocumentTurns( $plugin ) );
		// A document's page speaks the document's language, labels and all.
		add_action(
			'cliezoo_shell',
			static function ( string $context, string $path ) use ( $plugin ): void {
				$language = 'public' === $context ? $plugin->get( DocumentPage::class )->language_for( $path ) : '';
				if ( '' !== $language ) {
					add_filter( 'determine_locale', static fn(): string => $language, 30 );
				}
			},
			10,
			2
		);
		$plugin->container()->set( Signatures::class, static fn(): Signatures => new Signatures( $plugin ) );
		$plugin->container()->set( DocumentQuestions::class, static fn(): DocumentQuestions => new DocumentQuestions( $plugin ) );
		$plugin->container()->set( DocumentEvents::class, static fn(): DocumentEvents => new DocumentEvents( $plugin ) );
		// Only ever added to: no route changes or removes a row.
		add_filter(
			'cliezoo_entity_verbs',
			static fn( array $verbs, Entity $entity ): array => in_array( $entity->name, array( 'document_views', 'signature_events' ), true ) ? array() : $verbs,
			10,
			2
		);
		$plugin->container()->set( DocumentTemplates::class, static fn(): DocumentTemplates => new DocumentTemplates( $plugin ) );
		$plugin->container()->set( DocumentFile::class, static fn(): DocumentFile => new DocumentFile( $plugin ) );

		// An agreement signed elsewhere, or one written on a PDF, reads with
		// its file on it, so the screen can offer the thing itself rather
		// than a field saying a file exists somewhere.
		add_filter(
			'cliezoo_documents_read',
			static function ( $shown, $actor, $row ) use ( $plugin ) {
				unset( $actor );
				if ( ! is_array( $shown ) || empty( $row['file_id'] ) ) {
					return $shown;
				}
				$shown['file'] = $plugin->get( DocumentFile::class )->shown( (array) $row );
				return $shown;
			},
			10,
			3
		);

		// One file of a document, asked for from the page a client is reading.
		add_action(
			'cliezoo_serve_document_file',
			static function ( string $uid ) use ( $plugin ): void {
				$plugin->get( DocumentFile::class )->serve( $uid );
			}
		);

		// The client's two routes. They carry no session, because a client
		// asked to make a password before reading a quote is a client who
		// rings up instead — so they go through the route registry rather
		// than the action layer, which refuses a guest by design.
		add_action(
			'cliezoo_register_routes',
			static function ( RouteRegistry $routes ) use ( $plugin ): void {
				$plugin->get( DocumentPage::class )->routes( $routes );
			}
		);

		// Quotes, proposals and contracts in the Library, each its own kind,
		// as Kitchen listed them.
		add_filter(
			'cliezoo_library_kinds',
			static function ( array $kinds ): array {
				foreach (
					array(
						'quotes'    => array( 'quote', __( 'Quotes', 'cliezoo' ) ),
						'proposals' => array( 'proposal', __( 'Proposals', 'cliezoo' ) ),
						'contracts' => array( 'contract', __( 'Contracts', 'cliezoo' ) ),
					) as $id => $said
				) {
					$kinds[ $id ] = array(
						'label'  => $said[1],
						'entity' => 'documents',
						'filter' => array(
							array(
								'field' => 'kind',
								'op'    => 'eq',
								'value' => $said[0],
							),
						),
					);
				}
				return $kinds;
			}
		);

		// Once it has gone out, a document is a record of what a client was
		// told (Blueprint §31.1): it is voided, never deleted — not to the
		// trash and not for good — and so is anybody's signature on it. An
		// accepted quote could be thrown away, and a signed contract purged
		// with the evidence of who signed it.
		add_filter(
			'cliezoo_documents_before_delete',
			static function ( $allowed, array $row ) {
				if ( empty( $row['sent_at'] ) ) {
					return $allowed;
				}
				return __( 'This has gone out, so it cannot be deleted. Void it instead, which leaves a record of what happened.', 'cliezoo' );
			},
			10,
			2
		);
		add_filter(
			'cliezoo_document_signers_before_delete',
			static function ( $allowed, array $row ) {
				if ( empty( $row['signed_at'] ) && empty( $row['declined_at'] ) ) {
					return $allowed;
				}
				return __( 'This person has answered, so they stay on the document.', 'cliezoo' );
			},
			10,
			2
		);

		add_action(
			'cliezoo_register_settings',
			static function ( \Cliezoo\Platform\Settings\Settings $settings ): void {
				$settings->register( 'documents', self::settings() );
			}
		);

		// Everything a document works out about itself: its number, which
		// comes from its kind; the blocks it is allowed to hold; how long it
		// stays open; and what it is worth, which for a priced document is
		// the sum of its own table rather than a figure somebody typed beside
		// it.
		add_filter(
			'cliezoo_record_before_save',
			static function ( array $data, Entity $entity, array $input, ?array $existing ) use ( $plugin ): array {
				if ( 'documents' !== $entity->name ) {
					return $data;
				}
				return $plugin->get( Documents::class )->work_out( $data, $input, $existing );
			},
			10,
			4
		);

		// What has been sent is not edited. The words a client read are the
		// words that were agreed, and a studio that can change them
		// afterwards has a document nobody can rely on.
		add_filter(
			'cliezoo_record_before_save',
			static function ( array $data, Entity $entity, array $input, ?array $existing ): array {
				if ( 'documents' !== $entity->name || null === $existing ) {
					return $data;
				}
				Documents::must_be_open( $existing, $input );
				return $data;
			},
			20,
			4
		);

		// The same address twice on one document is a mistake, and an
		// expensive one: two links to one inbox, and afterwards nobody can
		// say which of the two signatures was whose. Refused rather than
		// tidied up, and refused as a conflict so the screen can say why.
		add_filter(
			'cliezoo_record_before_save',
			static function ( array $data, Entity $entity, array $input, ?array $existing ) use ( $plugin ): array {
				if ( 'document_signers' !== $entity->name ) {
					return $data;
				}
				// Who signed is part of what was signed: once somebody has
				// answered, their name and address are the evidence's.
				$answered = null !== $existing && ( ! empty( $existing['signed_at'] ) || ! empty( $existing['declined_at'] ) );
				if ( $answered && array_intersect( array( 'name', 'email', 'document', 'document_id' ), array_keys( $input ) ) ) {
					throw ActionError::conflict( __( 'This person has answered, so who they are is part of the record and cannot be changed.', 'cliezoo' ) );
				}
				$mail = strtolower( trim( (string) ( $data['email'] ?? ( $existing['email'] ?? '' ) ) ) );
				$doc  = (int) ( $data['document_id'] ?? ( $existing['document_id'] ?? 0 ) );
				if ( '' === $mail || $doc <= 0 ) {
					return $data;
				}
				$others = (array) $plugin->service( 'document_signers' )->repository()->where(
					array( 'document_id' => $doc ),
					'id',
					200
				);
				foreach ( $others as $one ) {
					$one = (array) $one;
					if ( null !== $existing && (int) $one['id'] === (int) $existing['id'] ) {
						continue;
					}
					if ( strtolower( trim( (string) $one['email'] ) ) === $mail ) {
						throw ActionError::conflict(
							__( 'Somebody with that address is already down to sign this. One link each, or afterwards nobody can say who signed.', 'cliezoo' )
						);
					}
				}
				// Down the page in the order they were added, so the studio
				// reads its own list back the way it wrote it.
				if ( null === $existing && ! isset( $input['position'] ) ) {
					$data['position'] = count( $others );
				}
				return $data;
			},
			10,
			4
		);

		// The workspace's own document templates belong in the one list that
		// looks after every kind of template, not in a screen of their own.
		add_filter(
			'cliezoo_template_kinds',
			static function ( $kinds ): array {
				$kinds                            = (array) $kinds;
				$kinds[ DocumentTemplates::TYPE ] = array(
					'label' => __( 'Documents', 'cliezoo' ),
					'where' => 'documents',
				);
				return $kinds;
			}
		);

		// A renewal accepted, or signed by everybody, carries the old contract on.
		add_action(
			'cliezoo_document_answered',
			static function ( array $row, string $said ) use ( $plugin ): void {
				$plugin->get( Documents::class )->renewal_answered( $row, $said );
			},
			10,
			2
		);
		add_action(
			'cliezoo_document_signed',
			static function ( array $row ) use ( $plugin ): void {
				$plugin->get( Documents::class )->renewal_answered( $row, 'accepted' );
			}
		);

		// A document expires by arithmetic rather than by a job that might
		// not have run: read it the day after it lapsed and it says so.
		add_filter(
			'cliezoo_present_documents',
			static function ( array $out, Entity $entity, array $rows ): array {
				unset( $entity );
				$signing = Documents::signing_states( array_map( static fn( $row ): int => (int) ( $row['id'] ?? 0 ), $rows ) );
				foreach ( $rows as $at => $row ) {
					if ( ! isset( $out[ $at ] ) ) {
						continue;
					}
					if ( Documents::has_lapsed( (array) $row ) ) {
						$out[ $at ]['status'] = 'expired';
					}
					// Where the signatures stand — waiting, partly signed or
					// signed by everybody — worked out from the signers, so it
					// cannot disagree with them.
					$out[ $at ]['signing'] = $signing[ (int) ( $row['id'] ?? 0 ) ] ?? '';
				}
				return $out;
			},
			10,
			3
		);

		// The dates on a document are worth chasing: a quote about to lapse,
		// a contract about to renew itself. The reminder engine does the
		// chasing, and never chases one that has been answered.
		add_action(
			'cliezoo_register_reminder_targets',
			static function ( $targets ): void {
				$targets->add(
					'documents',
					array(
						'label'        => __( 'Documents', 'cliezoo' ),
						'dates'        => array(
							'expires_on' => __( 'Open until', 'cliezoo' ),
							'ends_on'    => __( 'Contract ends', 'cliezoo' ),
						),
						'stop'         => array( 'accepted', 'declined', 'void', 'expired', 'terminated', 'renewed' ),
						// A contract ends once it is signed: "accepted" stops the chasing
						// of an offer, never the reminder that it is ending.
						'stop_by_date' => array( 'ends_on' => array( 'declined', 'void', 'expired', 'terminated', 'renewed' ) ),
						'status'       => 'status',
						'roles'        => array(
							'owner'          => __( 'Whoever owns it', 'cliezoo' ),
							'client_contact' => __( 'Whoever it was sent to', 'cliezoo' ),
						),
						'recipients'   => static function ( array $row ): array {
							$members = array();
							if ( ! empty( $row['owner_id'] ) ) {
								$members[] = (int) $row['owner_id'];
							}
							return array( 'members' => array_values( array_unique( $members ) ) );
						},
					)
				);
			}
		);

		// What an agent may do with a document: read one, and draft one. Sending it is what reaches a client, and that is a sensitive tool the studio has to turn on itself (MCP plan §4).
		add_filter(
			'cliezoo_entity_action_meta',
			static function ( array $extra, Entity $entity, string $verb ): array {
				if ( ! in_array( $entity->name, array( 'documents' ), true ) ) {
					return $extra;
				}
				if ( in_array( $verb, array( 'list', 'get' ), true ) ) {
					$extra['mcp'] = 'read';
					// A document carries the name somebody accepted under and
					// the reason they gave for declining — their words, typed
					// on a page anybody with the link can open.
					$extra['untrusted'] = true;
				} elseif ( in_array( $verb, array( 'create', 'update' ), true ) ) {
					$extra['mcp'] = 'safe';
				}
				return $extra;
			},
			10,
			3
		);

		// What is waiting on somebody. Both of these are the answer to "what
		// is holding us up", which is the question a dashboard should answer
		// before anybody has to go looking.
		add_filter(
			'cliezoo_dashboard_metrics',
			static function ( array $metrics ) use ( $plugin ): array {
				if ( ! $plugin->entities()->has( 'documents' ) ) {
					return $metrics;
				}
				$numbers = static fn(): Metrics => $plugin->get( Metrics::class );

				$metrics['documents.awaiting_approval'] = array(
					'label' => __( 'Waiting to be approved', 'cliezoo' ),
					'group' => __( 'Documents', 'cliezoo' ),
					'tone'  => 'bad-when-up',
					'count' => static fn( Actor $actor ): ?int => $numbers()->count(
						$actor,
						'documents',
						"t.status = 'awaiting_approval'"
					),
					'drill' => array( 'path' => '/documents' ),
				);

				// Sent, not answered, and not lapsed: the ones where a signature
				// is the thing everybody is waiting for.
				$metrics['documents.awaiting_signature'] = array(
					'label' => __( 'Waiting to be signed', 'cliezoo' ),
					'group' => __( 'Documents', 'cliezoo' ),
					'tone'  => 'bad-when-up',
					'count' => static function ( Actor $actor ) use ( $plugin, $numbers ): ?int {
						$plugin->get( Documents::class )->lapse();
						return $numbers()->count(
							$actor,
							'documents',
							"t.kind IN ('contract','sow') AND t.sent_at IS NOT NULL"
							. ' AND t.signed_at IS NULL'
							. " AND t.status NOT IN ('declined','void','expired')"
						);
					},
					'drill' => array( 'path' => '/documents' ),
				);

				return $metrics;
			}
		);

		// And once a day whether anybody looks or not, so what follows an
		// expiry (an automation, a notice) does not wait for a visit.
		add_action(
			\Cliezoo\Infrastructure\Jobs\Jobs::DAILY,
			static function () use ( $plugin ): void {
				$plugin->get( Documents::class )->lapse();
			}
		);

		// A list filtered or counted by status agrees with what each
		// document says when read: the ones past their date are expired.
		add_action(
			'cliezoo_documents_list_query',
			static function () use ( $plugin ): void {
				$plugin->get( Documents::class )->lapse();
			}
		);

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				DocumentActions::register( $registry, $plugin );
			}
		);

		// Whoever writes it owns it, and a document with no owner is one
		// nobody chases for an answer.
		add_filter(
			'cliezoo_documents_before_create',
			static function ( array $data ) use ( $plugin ): array {
				if ( empty( $data['owner_id'] ) ) {
					$actor = $plugin->actor();
					if ( $actor->member_id ) {
						$data['owner_id'] = $actor->member_id;
					}
				}
				return $data;
			}
		);

		// A client reads their own documents in the portal — the ones that
		// were sent to them. A draft is the studio thinking out loud.
		add_filter(
			'cliezoo_client_scope',
			static function ( $scope, $actor, Entity $entity ) {
				if ( 'documents' !== $entity->name ) {
					return $scope;
				}
				$client = (int) $actor->active_client_id;
				if ( $client <= 0 ) {
					return array( '1=0', array() );
				}
				return array(
					't.client_id = %d AND t.sent_at IS NOT NULL',
					array( $client ),
				);
			},
			10,
			3
		);
	}
}
