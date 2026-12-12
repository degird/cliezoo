<?php
/**
 * Putting a document in front of the person who has to answer it.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Documents;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\CustomFields\CustomFields;
use Cliezoo\Infrastructure\Mail\Mailer;
use Cliezoo\Infrastructure\Mail\TemplateEngine;
use Cliezoo\Platform\Money\Currencies;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;
use Cliezoo\Platform\Records\PublicLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * Sending freezes the document, and freezing is the point.
 *
 * A client agreed to the words they read. If those words can change
 * afterwards — a price edited, a paragraph softened, a clause added — then
 * nothing was agreed at all, and the argument six weeks later is about what
 * the document used to say. So sending takes a copy of everything the
 * document depended on and keeps it: the blocks as they were, the client's
 * name that day, what it came to, the terms underneath.
 *
 * What goes out is a link rather than a file. A PDF in an inbox cannot be
 * tracked, cannot be answered with a button, and is out of date the moment an
 * option is chosen. The client can download a PDF of what they read from the
 * page itself (documents.pdf, /public/documents/pdf).
 */
final class DocumentSending {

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
	 * Sends a document, or says why it cannot go.
	 *
	 * @param Actor                $actor Who is sending it.
	 * @param string               $uid   The document.
	 * @param array<string, mixed> $in    to, cc, message.
	 * @return array<string, mixed> What happened.
	 * @throws ActionError When it is not ready, or there is nobody to send it to.
	 */
	public function send( Actor $actor, string $uid, array $in = array() ): array {
		if ( '' !== trim( (string) ( $in['at'] ?? '' ) ) ) {
			return $this->schedule( $actor, $uid, $in );
		}
		$service = $this->plugin->service( 'documents' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );
		$this->must_be_ready( $row );

		$to = (string) ( $in['to'] ?? '' );
		if ( '' === $to ) {
			$to = $this->default_recipient( $row );
		}
		return $this->send_ready( $actor, $row, $to, $in );
	}

	/**
	 * Sends it later, at a moment somebody chose: a proposal written on a
	 * Sunday goes on Monday morning. Checked now for everything that would
	 * stop it going then, and sent then as the person who scheduled it.
	 *
	 * @param Actor                $actor Who is scheduling it.
	 * @param string               $uid   The document.
	 * @param array<string, mixed> $in    to, cc, message, at.
	 * @return array<string, mixed> The document, and when it goes.
	 * @throws ActionError When it is not ready, already waiting, or the moment is wrong.
	 */
	public function schedule( Actor $actor, string $uid, array $in ): array {
		$service = $this->plugin->service( 'documents' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );
		$this->must_be_ready( $row );
		if ( ! empty( $row['send_at'] ) ) {
			throw ActionError::conflict(
				__( 'This is already set to go. Call that back first to choose another moment.', 'cliezoo' )
			);
		}
		$when = strtotime( (string) $in['at'] );
		if ( ! $when ) {
			throw ActionError::validation( __( 'That is not a moment this can be sent at.', 'cliezoo' ) );
		}
		$delay = $when - time();
		if ( $delay <= 0 ) {
			throw ActionError::validation( __( 'That moment has passed. Pick one still to come.', 'cliezoo' ) );
		}
		if ( $delay > 365 * DAY_IN_SECONDS ) {
			throw ActionError::validation( __( 'That is further ahead than a document can be scheduled.', 'cliezoo' ) );
		}
		$to = (string) ( $in['to'] ?? '' );
		if ( '' === $to ) {
			$to = $this->default_recipient( $row );
		}
		if ( '' === $to || ! is_email( $to ) ) {
			throw ActionError::validation(
				__( 'There is no email address to send this to. Add one to the contact, or type one here.', 'cliezoo' )
			);
		}

		$service->repository()->update( (int) $row['id'], array( 'send_at' => gmdate( 'Y-m-d H:i:s', $when ) ) );
		$this->plugin->get( \Cliezoo\Infrastructure\Jobs\Jobs::class )->queue(
			'document_send',
			array(
				'uid'     => (string) $row['uid'],
				'member'  => (int) $actor->member_id,
				'to'      => $to,
				'cc'      => array_values( array_map( 'strval', (array) ( $in['cc'] ?? array() ) ) ),
				'message' => (string) ( $in['message'] ?? '' ),
				'subject' => (string) ( $in['subject'] ?? '' ),
				'from'    => (string) ( $in['from'] ?? '' ),
			),
			$delay
		);
		return array(
			'scheduled_for' => gmdate( 'c', $when ),
			'to'            => $to,
		);
	}

	/**
	 * Takes a scheduled send back before it goes.
	 *
	 * @param Actor  $actor Who is taking it back.
	 * @param string $uid   The document.
	 * @return array<string, mixed>
	 * @throws ActionError When nothing is waiting to go.
	 */
	public function call_back( Actor $actor, string $uid ): array {
		$service = $this->plugin->service( 'documents' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );
		if ( empty( $row['send_at'] ) || ! empty( $row['sent_at'] ) ) {
			throw ActionError::conflict( __( 'Nothing is waiting to go.', 'cliezoo' ) );
		}
		// The job still runs at its moment, finds nothing waiting and stops.
		$service->repository()->update( (int) $row['id'], array( 'send_at' => null ) );
		return array( 'called_back' => true );
	}

	/**
	 * Sends a scheduled document when its moment comes, as the person who
	 * scheduled it — so their permissions still apply, and a document they
	 * could no longer send does not go.
	 *
	 * @param array<string, mixed> $args uid, member, to, cc, message.
	 * @return void
	 */
	public function send_scheduled( array $args ): void {
		$service = $this->plugin->service( 'documents' );
		$row     = $service->repository()->find_by_uid( (string) ( $args['uid'] ?? '' ) );
		// Called back, sent by hand since, or gone: nothing to do.
		if ( ! is_array( $row ) || empty( $row['send_at'] ) || ! empty( $row['sent_at'] ) || ! empty( $row['deleted_at'] ) ) {
			return;
		}
		$service->repository()->update( (int) $row['id'], array( 'send_at' => null ) );
		$member = $this->plugin->service( 'members' )->repository()->find( (int) ( $args['member'] ?? 0 ) );
		if ( ! is_array( $member ) || empty( $member['user_id'] ) ) {
			return;
		}
		$actor = $this->plugin->get( \Cliezoo\Platform\Members\Members::class )->actor_for( (int) $member['user_id'] );
		try {
			$ready = $service->load( $actor, (string) $row['uid'], Policy::UPDATE );
			$this->must_be_ready( $ready );
			$this->send_ready( $actor, $ready, (string) ( $args['to'] ?? '' ), $args );
		} catch ( ActionError $refused ) {
			/**
			 * A scheduled document could not go when its moment came.
			 *
			 * @param array  $row    The document.
			 * @param string $reason Why.
			 */
			do_action( 'cliezoo_document_schedule_failed', $row, $refused->getMessage() );
		}
	}

	/**
	 * What has to be true before a document can go.
	 *
	 * @param array<string, mixed> $row The document.
	 * @return void
	 * @throws ActionError When it cannot go.
	 */
	private function must_be_ready( array $row ): void {
		if ( ! empty( $row['sent_at'] ) ) {
			throw ActionError::conflict(
				__( 'This has already been sent. Copy it to send a new one.', 'cliezoo' )
			);
		}
		// Nothing in it yet. An agreement signed elsewhere has no blocks and
		// never will: the file is what is in it.
		if ( empty( $row['external'] )
			&& ! $this->plugin->get( Documents::class )->blocks_of( $row ) ) {
			throw ActionError::validation(
				__( 'There is nothing in this document yet.', 'cliezoo' )
			);
		}
		// Its closing day is still to come. Sent after it, it reached the
		// client already expired, its date could no longer be moved, and
		// accepting it was refused (F-0156).
		$until = (string) ( $row['expires_on'] ?? '' );
		if ( '' !== $until && $until < current_time( 'Y-m-d' ) ) {
			throw ActionError::validation(
				__( 'The day this closes has passed. Give it a later one before it goes.', 'cliezoo' )
			);
		}
		// The one guard a studio asked for: somebody other than the author
		// says the price is right before it leaves the building.
		if ( Documents::needs_approval( $row ) && empty( $row['approved_at'] ) ) {
			throw ActionError::conflict(
				__( 'This is waiting to be approved. Somebody else has to say the price is right before it goes.', 'cliezoo' )
			);
		}
	}

	/**
	 * The email as the client will get it, without sending anything.
	 *
	 * The same template, words and language as sending — so what is looked
	 * at is what goes — but no link is made and nothing about the document
	 * changes: the button points nowhere until it is really sent.
	 *
	 * @param Actor                $actor Who is looking.
	 * @param string               $uid   The document.
	 * @param array<string, mixed> $in    to, subject, message.
	 * @return array{subject: string, html: string, to: string, contact: string, portal: string}
	 */
	public function preview( Actor $actor, string $uid, array $in ): array {
		$row = (array) $this->plugin->service( 'documents' )->load( $actor, $uid, Policy::UPDATE );
		$to  = trim( (string) ( $in['to'] ?? '' ) );
		if ( '' === $to ) {
			$to = $this->default_recipient( $row );
		}
		$person = '' !== $to && $this->plugin->entities()->has( 'contacts' )
			? $this->plugin->service( 'contacts' )->repository()->first( array( 'email' => $to ) )
			: null;
		// Only somebody this person may see: an address typed in is not a
		// way to learn who is behind it.
		if ( is_array( $person ) && ! $this->plugin->policy()->can( $actor, Policy::VIEW, $this->plugin->entities()->get( 'contacts' ), $person ) ) {
			$person = null;
		}

		$language = (string) ( $row['language'] ?? '' );
		$switched = '' !== $language && determine_locale() !== $language && in_array( $language, get_available_languages(), true ) && switch_to_locale( $language );
		$word     = $this->kind_word( (string) $row['kind'] );
		if ( $switched ) {
			restore_previous_locale();
		}

		$said = $this->plugin->get( Mailer::class )->render(
			$this->sent_template( (string) $row['kind'] ),
			array(
				'recipient_name' => is_array( $person ) ? (string) ( $person['name'] ?? '' ) : '',
				'is_client'      => true,
				'kind'           => $word,
				'number'         => (string) ( $row['number'] ?? '' ),
				'name'           => (string) $row['name'],
				'value'          => (int) ( $row['value'] ?? 0 ) > 0
					? Currencies::format( (int) $row['value'], (string) ( $row['currency'] ?? '' ) )
					: '',
				'until'          => (string) ( $row['expires_on'] ?? '' ),
				'message'        => (string) ( $in['message'] ?? '' ),
				'url'            => '#',
			),
			array(
				'locale'           => $language,
				'override_subject' => (string) ( $in['subject'] ?? '' ),
			)
		);
		$whom = $this->from_whom( $actor, (string) ( $in['from'] ?? '' ) );
		return array(
			'subject' => (string) $said['subject'],
			'html'    => (string) $said['html'],
			'to'      => $to,
			// Who it will say it is from.
			'from'    => (string) ( $whom['from_name'] ?? $this->plugin->settings()->get( 'email', 'sender_name', '' ) ),
			// Whether they can open it in the portal as well, so a studio can
			// invite them on the way out rather than find out later.
			'contact' => is_array( $person ) ? (string) $person['uid'] : '',
			'portal'  => is_array( $person ) ? (string) ( $person['portal_status'] ?? 'none' ) : '',
		);
	}

	/**
	 * Sends a document that is ready, to an address.
	 *
	 * @param Actor                $actor Who is sending it.
	 * @param array<string, mixed> $row   The document.
	 * @param string               $to    Where it goes.
	 * @param array<string, mixed> $in    cc, message.
	 * @return array<string, mixed> What happened.
	 * @throws ActionError When there is nobody to send it to.
	 */
	private function send_ready( Actor $actor, array $row, string $to, array $in ): array {
		$service = $this->plugin->service( 'documents' );
		if ( '' === $to || ! is_email( $to ) ) {
			throw ActionError::validation(
				__( 'There is no email address to send this to. Add one to the contact, or type one here.', 'cliezoo' )
			);
		}

		$cc = array_values(
			array_filter(
				array_map( 'trim', (array) ( $in['cc'] ?? array() ) ),
				static fn( $one ): bool => false !== is_email( (string) $one )
			)
		);

		// The address the client opens, made once and kept, so chasing an
		// answer twice does not send two different links.
		$link = $this->link( $actor, $row );

		// Frozen here, in one act with the sending. A snapshot taken later
		// would be a snapshot of something else.
		// An agreement signed elsewhere keeps the status it was filed with:
		// sending a client the copy they already signed does not un-accept it.
		$service->repository()->update(
			(int) $row['id'],
			array(
				'status'   => empty( $row['external'] ) ? 'sent' : (string) $row['status'],
				'sent_at'  => gmdate( 'Y-m-d H:i:s' ),
				// JSON rather than an array: what reaches the repository
				// reaches the database.
				'snapshot' => (string) wp_json_encode( $this->snapshot( $row ) ),
			)
		);

		// In the document's own language, where it has one: the email and the
		// word for what it is.
		$language = (string) ( $row['language'] ?? '' );
		$switched = '' !== $language && determine_locale() !== $language && in_array( $language, get_available_languages(), true ) && switch_to_locale( $language );
		$word     = $this->kind_word( (string) $row['kind'] );
		if ( $switched ) {
			restore_previous_locale();
		}

		// Named as the preview names them: the preview read "Hi Ada," and
		// the email that went read "Hi ," (F-0338).
		$person = $this->plugin->entities()->has( 'contacts' )
			? $this->plugin->service( 'contacts' )->repository()->first( array( 'email' => $to ) )
			: null;
		$this->plugin->get( Mailer::class )->queue(
			$this->sent_template( (string) $row['kind'] ),
			$to,
			array(
				'recipient_name' => is_array( $person ) ? (string) ( $person['name'] ?? '' ) : '',
				// It goes to the client, so the client's subject and words
				// are the ones used, as the preview "as a client" shows (F-0336).
				'is_client'      => true,
				'kind'           => $word,
				'number'         => (string) ( $row['number'] ?? '' ),
				'name'           => (string) $row['name'],
				'value'          => (int) ( $row['value'] ?? 0 ) > 0
					? Currencies::format( (int) $row['value'], (string) ( $row['currency'] ?? '' ) )
					: '',
				'until'          => (string) ( $row['expires_on'] ?? '' ),
				'message'        => (string) ( $in['message'] ?? '' ),
				'url'            => $link,
			),
			array(
				'object_type'      => 'documents',
				'object_id'        => (int) $row['id'],
				'client_id'        => (int) ( $row['client_id'] ?? 0 ),
				'category'         => 'document',
				'cc'               => $cc,
				'locale'           => $language,
				'override_subject' => (string) ( $in['subject'] ?? '' ),
			) + $this->from_whom( $actor, (string) ( $in['from'] ?? '' ) )
		);

		/**
		 * A document was sent.
		 *
		 * @param array  $row   The document row as it was.
		 * @param string $to    Recipient.
		 * @param Actor  $actor Who sent it.
		 */
		do_action( 'cliezoo_document_sent', $row, $to, $actor );

		$this->plugin->get( DocumentTrail::class )->add(
			$row,
			'sent',
			/* translators: %s: an email address. */
			sprintf( __( 'Sent to %s', 'cliezoo' ), $to ),
			$actor,
			array( 'to' => $to )
		);

		return array(
			'sent_at' => gmdate( 'c' ),
			'to'      => $to,
			'cc'      => $cc,
			'url'     => $link,
		);
	}

	/**
	 * Which email a document goes out with: the kind's own ("Proposal sent",
	 * "Contract sent") when the studio has worded it, or when it has not
	 * reworded the shared "Document sent" — a studio that already wrote its
	 * own Document sent keeps getting it until it writes the kind's.
	 *
	 * @param string $kind The document's kind.
	 * @return string
	 */
	private function sent_template( string $kind ): string {
		$templates = $this->plugin->get( \Cliezoo\Infrastructure\Mail\EmailTemplates::class );
		$own       = array(
			'proposal' => 'proposal_sent',
			'contract' => 'contract_sent',
		)[ $kind ] ?? '';
		if ( '' === $own || ! isset( $templates->defaults()[ $own ] ) ) {
			return 'document_sent';
		}
		return $templates->is_edited( $own ) || ! $templates->is_edited( 'document_sent' ) ? $own : 'document_sent';
	}

	/**
	 * What the document depended on, kept as it was.
	 *
	 * @param array<string, mixed> $row The document.
	 * @return array<string, mixed>
	 */
	private function snapshot( array $row ): array {
		$client = (int) ( $row['client_id'] ?? 0 ) > 0
			? $this->plugin->service( 'clients' )->repository()->find( (int) $row['client_id'] )
			: null;

		return array(
			'at'       => gmdate( 'c' ),
			'blocks'   => $this->plugin->get( Documents::class )->blocks_of( $row ),
			'name'     => (string) $row['name'],
			'number'   => (string) ( $row['number'] ?? '' ),
			'value'    => (int) ( $row['value'] ?? 0 ),
			'currency' => (string) ( $row['currency'] ?? '' ),
			'footer'   => (string) ( $row['footer'] ?? '' ),
			'terms'    => (string) ( $row['terms_text'] ?? '' ),
			'notes'    => (string) ( $row['notes'] ?? '' ),
			'to'       => is_array( $client ) ? (string) $client['name'] : '',
			'page'     => $row['page'] ?? null,
			// The file a document is written on, where it has one: what
			// the signer read is that file, so the fingerprint is of it too.
			'file'     => $this->file_checksum( $row ),
		);
	}

	/**
	 * The checksum of the file a document is written on.
	 *
	 * @param array<string, mixed> $row The document.
	 * @return string '' when it has none.
	 */
	private function file_checksum( array $row ): string {
		if ( (int) ( $row['file_id'] ?? 0 ) <= 0 ) {
			return '';
		}
		$file = $this->plugin->service( 'files' )->repository()->find( (int) $row['file_id'] );
		return is_array( $file ) ? (string) ( $file['checksum_sha256'] ?? '' ) : '';
	}

	/**
	 * What to call this kind of document in a sentence.
	 *
	 * @param string $kind The kind.
	 * @return string
	 */
	private function kind_word( string $kind ): string {
		$words = array(
			'quote'    => __( 'quote', 'cliezoo' ),
			'proposal' => __( 'proposal', 'cliezoo' ),
			'contract' => __( 'contract', 'cliezoo' ),
			'sow'      => __( 'statement of work', 'cliezoo' ),
		);
		return $words[ $kind ] ?? __( 'document', 'cliezoo' );
	}

	/**
	 * Who it goes to when nobody said.
	 *
	 * @param array<string, mixed> $row The document.
	 * @return string
	 */
	private function default_recipient( array $row ): string {
		foreach ( array(
			'contact_id' => 'contacts',
			'lead_id'    => 'leads',
			'client_id'  => 'clients',
		) as $field => $entity ) {
			$id = (int) ( $row[ $field ] ?? 0 );
			if ( $id <= 0 ) {
				continue;
			}
			$found = $this->plugin->service( $entity )->repository()->find( $id );
			if ( is_array( $found ) && ! empty( $found['email'] ) ) {
				return (string) $found['email'];
			}
		}
		return '';
	}

	/**
	 * The address the client opens, made once and kept.
	 *
	 * @param Actor                $actor Who is sending.
	 * @param array<string, mixed> $row   The document.
	 * @return string
	 */
	private function link( Actor $actor, array $row ): string {
		$links = $this->plugin->get( PublicLinks::class );
		$found = $links->for_record( $actor, 'documents', (string) $row['uid'] );
		foreach ( (array) ( $found['links'] ?? $found ) as $one ) {
			// A link that has run out is not one to send: the client was
			// emailed a dead address.
			if ( is_array( $one ) && ! empty( $one['url'] ) && 'document' === ( $one['purpose'] ?? '' ) && 'expired' !== ( $one['status'] ?? '' ) ) {
				return (string) $one['url'];
			}
		}
		$made = $links->create(
			$actor,
			array(
				'object_type' => 'documents',
				'uid'         => (string) $row['uid'],
				'purpose'     => 'document',
			)
		);
		return (string) ( $made['url'] ?? '' );
	}

	/**
	 * The document as the client reads it: the frozen copy, with variables
	 * filled in.
	 *
	 * Read from the snapshot rather than the record on purpose. The record is
	 * the studio's working copy; the snapshot is what was sent, and those are
	 * the words that were agreed.
	 *
	 * @param array<string, mixed> $row  The document row.
	 * @param string|null          $link Null on the studio's own screens; the
	 *                                   public link's uid when a client is
	 *                                   reading it, so the file behind an
	 *                                   agreement signed elsewhere is served
	 *                                   against that link and stops with it.
	 * @return array<string, mixed>
	 */
	public function as_read( array $row, ?string $link = null ): array {
		$snapshot = $row['snapshot'] ?? null;
		if ( is_string( $snapshot ) ) {
			$snapshot = json_decode( $snapshot, true );
		}
		$documents = $this->plugin->get( Documents::class );
		$frozen    = is_array( $snapshot ) ? $snapshot : array();
		$blocks    = isset( $frozen['blocks'] ) && is_array( $frozen['blocks'] )
			? $frozen['blocks']
			: $documents->blocks_of( $row );
		// Accepted, it reads as what the client agreed to: the words they
		// read, with the options they picked, at the price those come to.
		$agreed = 'accepted' === (string) $row['status'] && isset( $frozen['blocks'] );
		if ( $agreed ) {
			$blocks = Documents::chosen_onto( $blocks, $documents->blocks_of( $row ) );
		}

		$context = $this->variables( $row, $frozen );

		return array(
			'kind'       => (string) $row['kind'],
			'number'     => (string) ( $frozen['number'] ?? ( $row['number'] ?? '' ) ),
			'name'       => $this->fill( (string) ( $frozen['name'] ?? $row['name'] ), $context ),
			'status'     => Documents::has_lapsed( $row ) ? 'expired' : (string) $row['status'],
			'value'      => $agreed ? (int) ( $row['value'] ?? 0 ) : (int) ( $frozen['value'] ?? ( $row['value'] ?? 0 ) ),
			'currency'   => (string) ( $frozen['currency'] ?? ( $row['currency'] ?? '' ) ),
			'blocks'     => DocumentFields::shown( self::with_facts( $this->fill_blocks( self::shown( $blocks, $context ), $context ), $row, $frozen ), DocumentFields::filled_of( $row ) ),
			'footer'     => $this->fill( (string) ( $frozen['footer'] ?? ( $row['footer'] ?? '' ) ), $context ),
			'terms'      => $this->fill( (string) ( $frozen['terms'] ?? ( $row['terms_text'] ?? '' ) ), $context ),
			'notes'      => $this->fill( (string) ( $frozen['notes'] ?? ( $row['notes'] ?? '' ) ), $context ),
			'page'       => $frozen['page'] ?? ( $row['page'] ?? null ),
			'expires_on' => (string) ( $row['expires_on'] ?? '' ),
			'answered'   => in_array( (string) $row['status'], array( 'accepted', 'declined', 'terminated', 'renewed' ), true ),
			'can_answer' => ! array_key_exists( 'show_accept', $row ) || null === $row['show_accept'] || (bool) $row['show_accept'],
			// An agreement signed elsewhere has no blocks to draw, and one
			// written on a PDF of its own is that PDF: the page shows the file
			// itself. The address is signed against the link being read and
			// lasts minutes.
			'file'       => empty( $row['file_id'] )
				? null
				: $this->plugin->get( DocumentFile::class )->shown( $row, $link ),
			'external'   => ! empty( $row['external'] ),
			'signed_at'  => (string) ( $row['signed_at'] ?? '' ),
		);
	}

	/**
	 * Every name a document may mention, in plain words.
	 *
	 * Written beside variables() on purpose: a name in one and not the other
	 * is either a variable nobody knows about or a promise that renders as
	 * nothing.
	 *
	 * @return array<string, string>
	 */
	private static function mentions(): array {
		return array(
			'document.number'    => __( 'The document’s number', 'cliezoo' ),
			'document.name'      => __( 'What the document is called', 'cliezoo' ),
			'document.value'     => __( 'What it comes to, as money', 'cliezoo' ),
			'document.until'     => __( 'The day it closes', 'cliezoo' ),
			'client.name'        => __( 'The client’s name', 'cliezoo' ),
			'client.email'       => __( 'The client’s address', 'cliezoo' ),
			'contact.name'       => __( 'The person it is addressed to', 'cliezoo' ),
			'contact.email'      => __( 'Their address', 'cliezoo' ),
			// Not a guess at a first name: the name they like to be called,
			// or their whole name where none is kept (Blueprint §31.8).
			'contact.first_name' => __( 'What they like to be called, or their full name', 'cliezoo' ),
			'workspace.name'     => __( 'Your own name', 'cliezoo' ),
		);
	}

	/**
	 * The variables a studio may write, and what they would say on this one.
	 *
	 * A name with nothing behind it comes back empty rather than left out:
	 * "{{contact.name}} is blank on this document" is the answer somebody
	 * looking at the list is after.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   A document to read the values off, where there is one.
	 * @return array<string, mixed>
	 */
	public function offered( Actor $actor, string $uid = '' ): array {
		$context = array();
		if ( '' !== $uid ) {
			$row      = (array) $this->plugin->service( 'documents' )->load( $actor, $uid, Policy::VIEW );
			$snapshot = $row['snapshot'] ?? null;
			if ( is_string( $snapshot ) ) {
				$snapshot = json_decode( $snapshot, true );
			}
			$context = $this->variables( $row, is_array( $snapshot ) ? $snapshot : array() );
		}

		$said = array();
		foreach ( self::mentions() as $path => $label ) {
			list( $group, $key ) = explode( '.', $path );
			$said[]              = array(
				'path'  => $path,
				'label' => $label,
				'says'  => (string) ( $context[ $group ][ $key ] ?? '' ),
			);
		}

		return array(
			'variables' => $said,
			// The engine is the emails' engine, so this is one syntax to
			// learn rather than two.
			'about'     => __(
				'A name in double braces is filled in when the client reads the document. {{#if contact.name}}…{{/if}} leaves a passage out when there is nothing to say.',
				'cliezoo'
			),
		);
	}

	/**
	 * What `{{…}}` can stand for in a document.
	 *
	 * The same engine the emails use, so a studio learns one syntax rather
	 * than two — and the same conditions, so a paragraph can be left out for
	 * a client who has no purchase-order number.
	 *
	 * @param array<string, mixed> $row    The document.
	 * @param array<string, mixed> $frozen The snapshot, where there is one.
	 * @return array<string, mixed>
	 */
	public function variables( array $row, array $frozen = array() ): array {
		$client  = (int) ( $row['client_id'] ?? 0 ) > 0
			? (array) $this->plugin->service( 'clients' )->repository()->find( (int) $row['client_id'] )
			: array();
		$contact = (int) ( $row['contact_id'] ?? 0 ) > 0
			? (array) $this->plugin->service( 'contacts' )->repository()->find( (int) $row['contact_id'] )
			: array();

		$currency = (string) ( $frozen['currency'] ?? ( $row['currency'] ?? '' ) );
		$value    = (int) ( $frozen['value'] ?? ( $row['value'] ?? 0 ) );

		return array(
			'document'  => array(
				'number' => (string) ( $frozen['number'] ?? ( $row['number'] ?? '' ) ),
				'name'   => (string) ( $frozen['name'] ?? $row['name'] ),
				'value'  => Currencies::format( $value, $currency ),
				'until'  => (string) ( $row['expires_on'] ?? '' ),
			),
			'client'    => array(
				'name'   => (string) ( $frozen['to'] ?? ( $client['name'] ?? '' ) ),
				'email'  => (string) ( $client['email'] ?? '' ),
				// The studio's own fields, by key: {{client.custom.po_number}}.
				'custom' => $this->plugin->container()->has( CustomFields::class )
					? $this->plugin->get( CustomFields::class )->words( 'clients', (int) ( $client['id'] ?? 0 ) )
					: array(),
			),
			'contact'   => array(
				'name'       => (string) ( $contact['name'] ?? '' ),
				'email'      => (string) ( $contact['email'] ?? '' ),
				'first_name' => '' !== trim( (string) ( $contact['preferred_name'] ?? '' ) )
					? trim( (string) $contact['preferred_name'] )
					: (string) ( $contact['name'] ?? '' ),
			),
			'workspace' => array(
				'name' => (string) $this->plugin->settings()->get( 'workspace', 'name', '' ),
			),
		);
	}

	/**
	 * The blocks a reader sees: a block shown only when something is known
	 * is left out when it is not, and the other way round.
	 *
	 * @param array<int, array<string, mixed>> $blocks  The blocks.
	 * @param array<string, mixed>             $context What the variables stand for.
	 * @return array<int, array<string, mixed>>
	 */
	public static function shown( array $blocks, array $context ): array {
		$out = array();
		foreach ( $blocks as $at => $block ) {
			if ( is_array( $block ) && '' !== (string) ( $block['show_if'] ?? '' ) ) {
				$value = TemplateEngine::lookup( $context, (string) $block['show_if'] );
				$known = ! ( null === $value || '' === $value || false === $value || array() === $value || '0' === $value );
				if ( empty( $block['show_unless'] ) ? ! $known : $known ) {
					continue;
				}
			}
			// Where it stands among all the blocks, hidden ones included: what
			// a client chooses is told back by it, and a block left out
			// before it would otherwise send their choice to the wrong one.
			if ( is_array( $block ) ) {
				$block['position'] = (int) $at;
			}
			$out[] = $block;
		}
		return $out;
	}

	/**
	 * Who a document's email says it is from: the workspace (the usual), or
	 * the person sending it — their name, the workspace's address, and their
	 * own address for replies.
	 *
	 * @param Actor  $actor Who is sending.
	 * @param string $from  workspace or me.
	 * @return array<string, string> from_name and reply_to, or nothing.
	 */
	private function from_whom( Actor $actor, string $from ): array {
		if ( 'me' !== $from || $actor->member_id <= 0 ) {
			return array();
		}
		$member = $this->plugin->service( 'members' )->repository()->find( $actor->member_id );
		$user   = $member ? get_userdata( (int) $member['user_id'] ) : null;
		$name   = $user ? (string) $user->display_name : '';
		$email  = $this->plugin->get( \Cliezoo\Platform\Members\Members::class )->email_of( $actor->member_id );
		if ( '' === $name ) {
			return array();
		}
		$workspace = (string) $this->plugin->settings()->get( 'workspace', 'name', '' );
		return array(
			/* translators: 1: a person's name, 2: the workspace's name. */
			'from_name' => '' !== $workspace ? sprintf( __( '%1$s at %2$s', 'cliezoo' ), $name, $workspace ) : $name,
		) + ( is_email( $email ) ? array( 'reply_to' => $email ) : array() );
	}

	/**
	 * Puts what a band names into it: the total the priced blocks come to,
	 * and the delivery date — or, before there is one, the turnaround.
	 * Worked out when it is read, so the band never says a figure the
	 * document does not.
	 *
	 * @param array<int, array<string, mixed>> $blocks The blocks.
	 * @param array<string, mixed>             $row    The document.
	 * @param array<string, mixed>             $frozen The snapshot.
	 * @return array<int, array<string, mixed>>
	 */
	public static function with_facts( array $blocks, array $row, array $frozen = array() ): array {
		$facts = array(
			'total'      => Documents::priced_total( $blocks ),
			'currency'   => (string) ( $frozen['currency'] ?? ( $row['currency'] ?? '' ) ),
			'delivery'   => (string) ( $row['delivery_on'] ?? '' ),
			'turnaround' => (int) ( $row['turnaround_days'] ?? 0 ),
		);
		foreach ( $blocks as $at => $block ) {
			if ( is_array( $block ) && 'band' === ( $block['type'] ?? '' ) ) {
				$blocks[ $at ]['facts'] = $facts;
			}
		}
		return $blocks;
	}

	/**
	 * Fills the variables in one piece of text.
	 *
	 * @param string               $text    The text.
	 * @param array<string, mixed> $context What the variables stand for.
	 * @return string
	 */
	private function fill( string $text, array $context ): string {
		if ( '' === $text || ! str_contains( $text, '{{' ) ) {
			return $text;
		}
		return TemplateEngine::render( $text, $context, false );
	}

	/**
	 * Fills the variables in every block that holds words.
	 *
	 * @param array<int, array<string, mixed>> $blocks  The blocks.
	 * @param array<string, mixed>             $context What the variables stand for.
	 * @return array<int, array<string, mixed>>
	 */
	private function fill_blocks( array $blocks, array $context ): array {
		foreach ( $blocks as $at => $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			foreach ( array( 'text', 'title', 'caption', 'html' ) as $part ) {
				if ( isset( $block[ $part ] ) && is_string( $block[ $part ] ) ) {
					$blocks[ $at ][ $part ] = $this->fill( $block[ $part ], $context );
				}
			}
			if ( isset( $block['doc'] ) && is_array( $block['doc'] ) ) {
				$blocks[ $at ]['doc'] = RichText::fill( $block['doc'], fn( string $text ): string => $this->fill( $text, $context ) );
			}
			if ( isset( $block['rows'] ) && is_array( $block['rows'] ) ) {
				foreach ( $block['rows'] as $line => $one ) {
					if ( is_array( $one ) && isset( $one['title'] ) && is_string( $one['title'] ) ) {
						$blocks[ $at ]['rows'][ $line ]['title'] = $this->fill( $one['title'], $context );
					}
				}
			}
		}
		return $blocks;
	}
}
