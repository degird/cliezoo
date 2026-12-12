<?php
/**
 * Everything about a document that is not a field changing.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Documents;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sending, approving and copying.
 *
 * What a client does with a document — reading it, accepting it, declining it
 * — is not here. Those carry no session, so they are plain routes in
 * DocumentPage rather than actions: the action layer refuses a guest by
 * design, and that is a design worth keeping.
 */
final class DocumentActions {

	/**
	 * The route for one document.
	 */
	private const ONE = '/documents/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * Registers them.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$documents = static fn(): Documents => $plugin->get( Documents::class );
		$sending   = static fn(): DocumentSending => $plugin->get( DocumentSending::class );
		$turns     = static fn(): DocumentTurns => $plugin->get( DocumentTurns::class );
		$signing   = static fn(): Signatures => $plugin->get( Signatures::class );
		$library   = static fn(): DocumentTemplates => $plugin->get( DocumentTemplates::class );
		$filing    = static fn(): DocumentFile => $plugin->get( DocumentFile::class );
		$reader    = static fn( Actor $actor ): bool =>
			$actor->is_staff() && 'none' !== $actor->scope( 'documents' );
		$writer    = static fn( Actor $actor ): bool =>
			$actor->is_staff() && $actor->can_write() && 'none' !== $actor->scope( 'documents' );

		$registry->add(
			Op::make( 'documents.send_preview', __( 'See the email a document is sent with', 'cliezoo' ) )
				->describe( __( 'The email as the client will get it, with its subject and message, without sending anything or making a link; and whether they can already open the portal.', 'cliezoo' ) )
				->input(
					array(
						'uid'     => Op::uid(),
						'to'      => Op::str( 190 ),
						'subject' => Op::str( 190 ),
						// Who it says it is from: the workspace, or the person sending it.
						'from'    => array(
							'type' => 'string',
							'enum' => array( 'workspace', 'me' ),
						),
						'message' => Op::str( 2000 ),
					)
				)
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $plugin->get( DocumentSending::class )->preview( $actor, (string) $in['uid'], $in ) )
				->rest( 'POST', self::ONE . '/send/preview' )
				->readonly()
		);

		$registry->add(
			Op::make( 'documents.send', __( 'Send a document', 'cliezoo' ) )
				->describe(
					__(
						'Freezes what the document says and sends the client a link to read and answer it. Frozen because a client agreed to the words they read: if those can change afterwards, nothing was agreed.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid'     => Op::uid(),
						'to'      => Op::str( 190 ),
						'cc'      => array(
							'type'    => 'array',
							'items'   => array( 'type' => 'string' ),
							'default' => array(),
						),
						'message' => Op::str( 2000 ),
						// Later rather than now, at this moment.
						'at'      => Op::str( 40 ),
						// This one's own subject, instead of the template's.
						'subject' => Op::str( 190 ),
						// Who it says it is from: the workspace, or the person sending it.
						'from'    => array(
							'type' => 'string',
							'enum' => array( 'workspace', 'me' ),
						),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $sending()->send(
						$actor,
						(string) $in['uid'],
						$in
					)
				)
				->rest( 'POST', self::ONE . '/send' )
				// Reaches a client, and cannot be taken back once it has.
				->with( array( 'mcp' => 'sensitive' ) )
		);

		$registry->add(
			Op::make( 'documents.call_back', __( 'Stop a document that is set to go', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $sending()->call_back( $actor, (string) $in['uid'] ) )
				->rest( 'POST', self::ONE . '/call-back' )
		);

		$registry->add(
			Op::make( 'documents.void', __( 'Call a document off', 'cliezoo' ) )
				->describe(
					__(
						'Puts a document beyond use — one sent by mistake, or superseded by another. It keeps its number, because a gap in a numbered series is a question from whoever audits things. One that has been accepted or signed cannot be called off: that is a thing that happened.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid' => Op::uid(),
						'why' => Op::str( 400 ),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $documents()->void(
						$actor,
						(string) $in['uid'],
						(string) ( $in['why'] ?? '' )
					)
				)
				->rest( 'POST', self::ONE . '/void' )
				->with( array( 'destructive' => true ) )
		);

		$registry->add(
			Op::make( 'documents.move', __( 'Move to another client', 'cliezoo' ) )
				->describe( __( 'Gives a document that has not been sent to another client, and optionally one of their contacts. The deal and project, which were the other client’s, are cleared.', 'cliezoo' ) )
				->input(
					array(
						'uid'     => Op::uid(),
						'client'  => Op::uid(),
						'contact' => Op::uid( false ),
					)
				)
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $documents()->move( $actor, (string) $in['uid'], (string) $in['client'], (string) ( $in['contact'] ?? '' ) ) )
				->rest( 'POST', self::ONE . '/move' )
		);

		$registry->add(
			Op::make( 'documents.renewal_deal', __( 'Open a renewal deal', 'cliezoo' ) )
				->describe( __( 'A deal on the pipeline for a signed contract’s renewal, or for more work with the same client: its client, its value, expected to close the day the contract ends. Opened once per contract.', 'cliezoo' ) )
				->input(
					array(
						'uid'  => Op::uid(),
						'kind' => array(
							'type' => 'string',
							'enum' => array( 'renewal', 'upsell' ),
						),
					)
				)
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $documents()->renewal_deal( $actor, (string) $in['uid'], (string) ( $in['kind'] ?? 'renewal' ) ) )
				->rest( 'POST', self::ONE . '/renewal-deal' )
		);

		$registry->add(
			Op::make( 'documents.renew', __( 'Renew a contract', 'cliezoo' ) )
				->describe( __( 'Drafts the next term of a signed contract: its words, client and type, starting the day after this one ends. Once the renewal is accepted, this one reads renewed.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $documents()->renew( $actor, (string) $in['uid'] ) )
				->rest( 'POST', self::ONE . '/renew' )
		);

		$registry->add(
			Op::make( 'documents.terminate', __( 'End a signed agreement', 'cliezoo' ) )
				->describe(
					__(
						'Brings a contract that was signed or accepted to an end, on a day and for a reason. Not a void: it happened, and everything about its signatures is kept.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid' => Op::uid(),
						'why' => Op::str( 400 ),
						'on'  => Op::str( 10 ),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $documents()->terminate(
						$actor,
						(string) $in['uid'],
						(string) ( $in['why'] ?? '' ),
						(string) ( $in['on'] ?? '' )
					)
				)
				->rest( 'POST', self::ONE . '/terminate' )
				->with( array( 'destructive' => true ) )
		);

		$registry->add(
			Op::make( 'documents.submit', __( 'Put it up for approval', 'cliezoo' ) )
				->describe(
					__(
						'Asks for a second pair of eyes on the price before it leaves the building. The document waits, and sending stays refused until somebody has answered.',
						'cliezoo'
					)
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $documents()->submit(
						$actor,
						(string) $in['uid']
					)
				)
				->rest( 'POST', self::ONE . '/submit' )
		);

		$registry->add(
			Op::make( 'documents.approve', __( 'Approve a document', 'cliezoo' ) )
				->describe(
					__( 'Says the price is right, so it can go out. One approval by somebody other than whoever wrote it; chains of approvers in order are Cliezoo Pro.', 'cliezoo' )
				)
				->input(
					array(
						'uid'  => Op::uid(),
						'yes'  => array(
							'type'    => 'boolean',
							'default' => true,
						),
						'note' => Op::str( 400 ),
					)
				)
				// An Owner or an Admin, which is what the specification says and what
				// makes this a gate: any staff writer approving is the author
				// approving their own price, and that is not a second pair of eyes.
				// Checked in Documents::approve, where Pro's approval rules can
				// name other people for the documents they match.
				->allow(
					static fn( Actor $actor ): bool => $actor->is_staff() && $actor->can_write()
				)
				->run(
					static fn( Actor $actor, array $in ): array => $documents()->approve(
						$actor,
						(string) $in['uid'],
						(bool) ( $in['yes'] ?? true ),
						(string) ( $in['note'] ?? '' )
					)
				)
				->rest( 'POST', self::ONE . '/approve' )
		);

		$registry->add(
			Op::make( 'documents.invoice', __( 'Invoice an accepted document', 'cliezoo' ) )
				->describe(
					__(
						'Makes the invoice for a document the client accepted, with the lines they agreed to — including the extras they chose. Typing them again is how the bill stops matching the quote.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid'     => Op::uid(),
						'deposit' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $turns()->to_invoice(
						$actor,
						(string) $in['uid'],
						$in
					)
				)
				->rest( 'POST', self::ONE . '/invoice' )
		);

		$registry->add(
			Op::make( 'documents.project', __( 'Start the project', 'cliezoo' ) )
				->describe(
					__( 'Turns an accepted document into the project that delivers it, carrying what was agreed as the job’s value.', 'cliezoo' )
				)
				->input(
					array(
						'uid'      => Op::uid(),
						// A project template to start from, and a welcome to
						// open a conversation with the client; both optional.
						'template' => Op::uid( false ),
						'welcome'  => Op::str( 5000 ),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $turns()->to_project( $actor, (string) $in['uid'], (string) ( $in['template'] ?? '' ), (string) ( $in['welcome'] ?? '' ) )
				)
				->rest( 'POST', self::ONE . '/project' )
		);

		$registry->add(
			Op::make( 'documents.turn', __( 'Make the next document', 'cliezoo' ) )
				->describe(
					__( 'Makes a proposal from a quote, or a contract from a proposal: the same words with their own number, which is how the conversation actually goes.', 'cliezoo' )
				)
				->input(
					array(
						'uid'  => Op::uid(),
						'kind' => array(
							'type'     => 'string',
							'enum'     => array( 'quote', 'proposal', 'contract', 'sow' ),
							'required' => true,
						),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $turns()->to_kind(
						$actor,
						(string) $in['uid'],
						(string) $in['kind']
					)
				)
				->rest( 'POST', self::ONE . '/turn' )
		);

		$registry->add(
			Op::make( 'documents.ask_to_sign', __( 'Ask for signatures', 'cliezoo' ) )
				->describe(
					__(
						'Sends everybody named on the document their own link to sign it. Their own, because a shared link cannot tell who used it — and who used it is the whole of what a signature proves.',
						'cliezoo'
					)
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $signing()->ask( $actor, (string) $in['uid'] )
				)
				->rest( 'POST', self::ONE . '/sign-requests' )
				// Emails everybody who has to sign.
				->with( array( 'mcp' => 'sensitive' ) )
		);

		// A member's saved signature and signing with it. Neither is offered
		// to an agent: one hands back a picture of somebody's signature, and
		// the other is a signature, which is only ever a person's own act.
		$member = static fn( Actor $actor ): bool => $actor->is_staff() && $actor->user_id > 0;
		$registry->add(
			Op::make( 'account.signature', __( 'Your saved signature', 'cliezoo' ) )
				->allow( $member )
				->run( static fn( Actor $actor ): array => $signing()->saved( $actor ) )
				->rest( 'GET', '/account/signature' )
				->readonly()
				->with( array( 'ability' => false ) )
		);
		$registry->add(
			Op::make( 'account.signature_save', __( 'Save your signature', 'cliezoo' ) )
				->input(
					array(
						'name' => Op::str( 190, true ),
						'way'  => array(
							'type' => 'string',
							'enum' => array( 'typed', 'drawn', 'uploaded' ),
						),
						'data' => Op::str( 400000 ),
					)
				)
				->allow( $member )
				->run( static fn( Actor $actor, array $in ): array => $signing()->save_mine( $actor, $in ) )
				->rest( 'PUT', '/account/signature' )
				->with( array( 'ability' => false ) )
		);
		$registry->add(
			Op::make( 'account.signature_forget', __( 'Forget your signature', 'cliezoo' ) )
				->allow( $member )
				->run( static fn( Actor $actor ): array => $signing()->forget_mine( $actor ) )
				->rest( 'DELETE', '/account/signature' )
				->with( array( 'ability' => false ) )
		);
		$registry->add(
			Op::make( 'documents.sign_as_me', __( 'Countersign with your saved signature', 'cliezoo' ) )
				->describe(
					__(
						'Signs a sent document in your own place on the studio’s side, with the signature you saved, recorded with the same evidence as any other.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid'     => Op::uid(),
						'title'   => Op::str( 190 ),
						'company' => Op::str( 190 ),
						'fields'  => array(
							'type'    => 'object',
							'default' => array(),
						),
					)
				)
				->allow( $member )
				->run( static fn( Actor $actor, array $in ): array => $signing()->sign_as_me( $actor, (string) $in['uid'], $in ) )
				->rest( 'POST', '/document_signers/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/sign' )
				->with( array( 'ability' => false ) )
		);

		$registry->add(
			Op::make( 'documents.remind_signers', __( 'Remind the people still to sign', 'cliezoo' ) )
				->describe( __( 'Emails each person who was asked and has not signed, with the link they already have. Nobody is reminded twice in a day.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $signing()->remind( $actor, (string) $in['uid'] ) )
				->rest( 'POST', self::ONE . '/sign-reminders' )
		);

		$questions = static fn(): DocumentQuestions => $plugin->get( DocumentQuestions::class );
		$registry->add(
			Op::make( 'documents.questions', __( 'What the client asked', 'cliezoo' ) )
				->describe( __( 'The questions a client asked on the document’s page and the studio’s answers, in the order they were said — the same list the client sees.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $reader )
				->run( static fn( Actor $actor, array $in ): array => $questions()->for_studio( $actor, (string) $in['uid'] ) )
				->rest( 'GET', self::ONE . '/questions' )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);
		$registry->add(
			Op::make( 'documents.answer_question', __( 'Answer the client', 'cliezoo' ) )
				->describe( __( 'An answer shown to the client on the document’s page, under their question.', 'cliezoo' ) )
				->input(
					array(
						'uid'  => Op::uid(),
						'text' => Op::str( 5000, true ),
					)
				)
				->allow( $writer )
				->run( static fn( Actor $actor, array $in ): array => $questions()->answer( $actor, (string) $in['uid'], (string) $in['text'] ) )
				->rest( 'POST', self::ONE . '/questions' )
		);

		$registry->add(
			Op::make( 'documents.events', __( 'Every opening and every signing step', 'cliezoo' ) )
				->describe( __( 'Each time the document was opened (when, whose link), and each step of its signing with where it came from and the fingerprint of the words — rows that are only ever added to.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $reader )
				->run( static fn( Actor $actor, array $in ): array => $plugin->get( DocumentEvents::class )->of( $actor, (string) $in['uid'] ) )
				->rest( 'GET', self::ONE . '/events' )
				->readonly()
		);

		$registry->add(
			Op::make( 'documents.evidence', __( 'What the signatures prove', 'cliezoo' ) )
				->describe(
					__(
						'Who signed, as what, from where and when — and the fingerprint of the words they signed, which anybody can check against the frozen copy. The certificate itself is a PDF made from this (documents.certificate).',
						'cliezoo'
					)
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow( $reader )
				->run(
					static fn( Actor $actor, array $in ): array => $signing()->evidence( $actor, (string) $in['uid'] )
				)
				->rest( 'GET', self::ONE . '/evidence' )
				->readonly()
		);

		$registry->add(
			Op::make( 'documents.signature_mark', __( 'The mark a signer made', 'cliezoo' ) )
				->describe(
					__(
						'The drawing or the image one signer signed with, for whoever may read the document. A typed signature has no picture: the name is the signature.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid'    => Op::uid(),
						'signer' => Op::uid(),
					)
				)
				->allow( $reader )
				->run(
					static fn( Actor $actor, array $in ): array => $signing()->mark_of(
						$actor,
						(string) $in['uid'],
						(string) $in['signer']
					)
				)
				->rest( 'GET', self::ONE . '/signers/(?P<signer>[0-9A-HJKMNP-TV-Z]{26})/mark' )
				->readonly()
		);

		$registry->add(
			Op::make( 'documents.variables', __( 'What a document can mention', 'cliezoo' ) )
				->describe(
					__(
						'The names that can be written in double braces, and — for a document that is named — what each one would say on it. Given a document rather than guessed, because "{{client.name}}" is only useful if a studio can see it will read "Bluedot Studio".',
						'cliezoo'
					)
				)
				->input( array( 'uid' => Op::str( 26 ) ) )
				->allow( $reader )
				->run(
					static fn( Actor $actor, array $in ): array => $sending()->offered(
						$actor,
						(string) ( $in['uid'] ?? '' )
					)
				)
				->rest( 'GET', '/documents/variables' )
				->readonly()
		);

		$registry->add(
			Op::make( 'documents.templates', __( 'Documents to start from', 'cliezoo' ) )
				->describe(
					__(
						'The curated templates and the studio’s own, searchable by what they are for as well as by name. The curated ones are part of the plugin rather than rows in the database, so a wording improved in an update improves for everybody and nothing a studio deleted comes back on the next activation.',
						'cliezoo'
					)
				)
				->input(
					array(
						'kind'     => Op::str( 20 ),
						'category' => Op::str( 40 ),
						'q'        => Op::str( 120 ),
					)
				)
				->allow( $reader )
				->run(
					static fn( Actor $actor, array $in ): array => $library()->all( $actor, $in )
				)
				->rest( 'GET', '/documents/templates' )
				->readonly()
		);

		$registry->add(
			Op::make( 'documents.template', __( 'One document template', 'cliezoo' ) )
				->describe(
					__( 'A template’s own words, for reading before using it. Nobody starts a document from a name.', 'cliezoo' )
				)
				->input( array( 'id' => Op::str( 60, true ) ) )
				->allow( $reader )
				->run(
					static fn( Actor $actor, array $in ): array => $library()->one( $actor, (string) $in['id'] )
				)
				->rest( 'GET', '/documents/templates/(?P<id>[A-Za-z0-9:_-]{1,60})' )
				->readonly()
		);

		$registry->add(
			Op::make( 'documents.from_template', __( 'Start a document from a template', 'cliezoo' ) )
				->describe(
					__(
						'A draft with the template’s words and the studio’s own client, currency and dates. The template never carries a client: one that did would be a template for one client.',
						'cliezoo'
					)
				)
				->input(
					array(
						'template' => Op::str( 60, true ),
						'kind'     => Op::str( 20 ),
						'name'     => Op::str( 190 ),
						'client'   => Op::str( 26 ),
						'contact'  => Op::str( 26 ),
						'lead'     => Op::str( 26 ),
						'deal'     => Op::str( 26 ),
						'project'  => Op::str( 26 ),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $library()->from_template(
						$actor,
						(string) $in['template'],
						$in
					)
				)
				->rest( 'POST', '/documents/from-template' )
		);

		$registry->add(
			Op::make( 'documents.save_as_template', __( 'Keep this as a template', 'cliezoo' ) )
				->describe(
					__(
						'Keeps the wording as it stands — not the frozen copy, because a template is for writing the next one and the next one is not going to this client. Lands in the same template list as every other kind.',
						'cliezoo'
					)
				)
				->input(
					array(
						'uid'         => Op::uid(),
						'name'        => Op::str( 190 ),
						'description' => Op::str( 400 ),
						'category'    => Op::str( 40 ),
						'tags'        => array(
							'type'    => 'array',
							'items'   => array( 'type' => 'string' ),
							'default' => array(),
						),
					)
				)
				->allow(
					static fn( Actor $actor ): bool => $actor->is_staff()
						&& $actor->can_write()
						&& ( $actor->is_admin() || $actor->allows( 'templates_manage' ) )
				)
				->run(
					static fn( Actor $actor, array $in ): array => $library()->save_as_template(
						$actor,
						(string) $in['uid'],
						$in
					)
				)
				->rest( 'POST', self::ONE . '/template' )
		);

		$registry->add(
			Op::make( 'documents.duplicate_template', __( 'Copy a template', 'cliezoo' ) )
				->describe( __( 'Makes one of your templates from another, built-in or yours, to change without touching the first.', 'cliezoo' ) )
				->input(
					array(
						'id'   => array(
							'type'     => 'string',
							'pattern'  => '^[A-Za-z0-9:_-]{1,60}$',
							'required' => true,
						),
						'name' => Op::str( 190 ),
					)
				)
				->allow(
					static fn( Actor $actor ): bool => $actor->is_staff()
						&& $actor->can_write()
						&& ( $actor->is_admin() || $actor->allows( 'templates_manage' ) )
				)
				->run(
					static fn( Actor $actor, array $in ): array => $library()->duplicate(
						$actor,
						(string) $in['id'],
						(string) ( $in['name'] ?? '' )
					)
				)
				->rest( 'POST', '/documents/templates/(?P<id>[A-Za-z0-9:_-]{1,60})/copy' )
		);

		$registry->add(
			Op::make( 'documents.default_template', __( 'Choose the template a kind starts from', 'cliezoo' ) )
				->describe(
					__(
						'Makes a template the one every new document of its kind starts from when nobody picks another, or clears it for a blank page. Documents already written are not touched.',
						'cliezoo'
					)
				)
				->input(
					array(
						'kind'     => Op::str( 20, true ),
						'template' => Op::str( 60 ),
					)
				)
				->allow(
					static fn( Actor $actor ): bool => $actor->is_staff()
						&& $actor->can_write()
						&& ( $actor->is_admin() || $actor->allows( 'templates_manage' ) )
				)
				->run(
					static fn( Actor $actor, array $in ): array => array(
						'defaults' => $library()->set_default(
							$actor,
							(string) $in['kind'],
							(string) ( $in['template'] ?? '' )
						),
					)
				)
				->rest( 'POST', '/documents/templates/default' )
		);

		$registry->add(
			Op::make( 'documents.upload', __( 'File an agreement signed elsewhere', 'cliezoo' ) )
				->describe(
					__(
						'Turns an uploaded PDF or Word document into the record itself, marked as signed elsewhere on the day it was signed. Most of what a studio has agreed was agreed before it had this, and an agreement nothing here knows about is a renewal nobody is reminded of.',
						'cliezoo'
					)
				)
				->input(
					array(
						'file'      => Op::str( 26, true ),
						'kind'      => Op::str( 20 ),
						'name'      => Op::str( 190 ),
						'client'    => Op::str( 26 ),
						'contact'   => Op::str( 26 ),
						'lead'      => Op::str( 26 ),
						'deal'      => Op::str( 26 ),
						'project'   => Op::str( 26 ),
						'currency'  => Op::str( 3 ),
						'value'     => array( 'type' => array( 'integer', 'string', 'null' ) ),
						'signed_on' => Op::str( 10 ),
						'starts_on' => Op::str( 10 ),
						'ends_on'   => Op::str( 10 ),
					)
				)
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $filing()->upload( $actor, $in )
				)
				->rest( 'POST', '/documents/upload' )
		);

		$registry->add(
			Op::make( 'documents.copy', __( 'Copy a document', 'cliezoo' ) )
				->describe(
					__( 'Makes a draft with its own number and the same blocks — which is how a sent document is changed, since what was sent cannot be.', 'cliezoo' )
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow( $writer )
				->run(
					static fn( Actor $actor, array $in ): array => $documents()->copy( $actor, (string) $in['uid'] )
				)
				->rest( 'POST', self::ONE . '/copy' )
		);
	}
}
