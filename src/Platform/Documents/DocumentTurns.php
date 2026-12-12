<?php
/**
 * What an agreed document becomes next.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Documents;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Invoices\Invoices;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;
use Cliezoo\Platform\Records\PublicLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * The step after yes.
 *
 * This is the part every product in this market gets wrong, and it costs a
 * studio real money: the client agrees to a quote, and then somebody types
 * the same lines into an invoice, and the two do not match. Not because
 * anybody is careless — because it is twenty numbers typed twice.
 *
 * So an agreed document turns into the invoice, the project, or the next
 * document in the conversation, carrying the lines the client actually
 * agreed to. The document keeps a note of what it became, so it cannot be
 * turned into the same thing twice and so anybody can trace a bill back to
 * the paper that justified it.
 */
final class DocumentTurns {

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
	 * Turns an agreed document into the invoice for it.
	 *
	 * The lines are the ones the client agreed to — including which optional
	 * extras they chose and which alternative they picked — because those are
	 * what "accepted" means.
	 *
	 * @param Actor                $actor Who is doing it.
	 * @param string               $uid   The document.
	 * @param array<string, mixed> $in    deposit: bill only the deposit share.
	 * @return array<string, mixed> The document and the invoice.
	 * @throws ActionError When it cannot become one.
	 */
	public function to_invoice( Actor $actor, string $uid, array $in = array() ): array {
		$service = $this->plugin->service( 'documents' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );

		if ( ! $this->plugin->entities()->has( 'invoices' ) ) {
			throw ActionError::validation( __( 'Invoicing is switched off in this workspace.', 'cliezoo' ) );
		}
		if ( 'accepted' !== (string) $row['status'] ) {
			throw ActionError::validation(
				__( 'Only a document the client has accepted becomes an invoice. Billing somebody for something they have not agreed to is how a studio loses one.', 'cliezoo' )
			);
		}
		if ( empty( $row['client_id'] ) ) {
			throw ActionError::validation(
				__( 'An invoice belongs to a client, and this document has none yet.', 'cliezoo' )
			);
		}

		// A deposit and the rest are two invoices, each made once. The deposit
		// was remembered as "the" invoice, so once a deposit went out the rest
		// could never be billed from the document at all.
		$became = $this->made_of( $row );
		$wants  = ! empty( $in['deposit'] ) ? 'deposit' : 'invoice';
		if ( 'invoice' === $wants ) {
			$this->must_have_deposit( $row );
		}
		// Once the whole of it is invoiced there is no deposit left to ask
		// for: a £1,000 quote with a 40% deposit, invoiced in full and then
		// for its deposit, was billed £1,400 (F-0034).
		if ( 'deposit' === $wants && ! empty( $became['invoice']['uid'] ) ) {
			throw ActionError::conflict( __( 'All of it has already been invoiced, so there is no deposit left to ask for.', 'cliezoo' ) );
		}
		if ( ! empty( $became[ $wants ]['uid'] ) ) {
			throw ActionError::conflict(
				'deposit' === $wants
					? __( 'The deposit has already been invoiced. Open that invoice instead.', 'cliezoo' )
					: __( 'This has already been invoiced. Open that invoice instead.', 'cliezoo' )
			);
		}

		$client = (array) $this->plugin->service( 'clients' )->repository()->find( (int) $row['client_id'] );
		$priced = $this->plugin->get( Documents::class )->priced_blocks( $row, $this->plugin->get( Documents::class )->blocks_of( $row ) );
		$lines  = Documents::priced_lines( $priced );
		if ( ! $lines ) {
			throw ActionError::validation(
				__( 'There is nothing priced on this document to invoice.', 'cliezoo' )
			);
		}

		// A deposit bills a share of the agreed total as one line, because a
		// deposit is not a different job — it is part of this one, and the
		// rest of the lines are still owed later.
		$deposit = (int) ( $row['deposit_percent'] ?? 0 );
		$fixed   = (int) ( $row['deposit_amount'] ?? 0 );
		$asked   = $fixed > 0 ? $fixed : (int) round( (int) ( $row['value'] ?? 0 ) * $deposit / 100 );
		// Never more than the whole: a fixed £1,500 deposit on a £1,000 job
		// (or on one the client chose extras out of) billed £1,500, and the
		// balance invoice took off more than it was for.
		$asked = min( $asked, max( 0, (int) ( $row['value'] ?? 0 ) ) );
		$only  = 'deposit' === $wants;
		if ( $only && $asked <= 0 ) {
			throw ActionError::validation( __( 'This document asks for no deposit.', 'cliezoo' ) );
		}

		$invoices = $this->plugin->service( 'invoices' );
		$invoice  = $invoices->create_row(
			$actor,
			array_filter(
				array(
					'client'   => (string) $client['uid'],
					'contact'  => $this->uid_of( 'contacts', (int) ( $row['contact_id'] ?? 0 ) ),
					'project'  => $this->uid_of( 'projects', (int) ( $row['project_id'] ?? 0 ) ),
					// The deal it was sold on, so the deal's Finances tab finds it.
					'deal'     => $this->uid_of( 'deals', (int) ( $row['deal_id'] ?? 0 ) ),
					'currency' => (string) ( $row['currency'] ?? '' ),
					// Said on the invoice, so a list can tell a deposit from the bill.
					'type'     => $only ? 'deposit' : 'standard',
					'notes'    => sprintf(
						/* translators: 1: a kind of document, 2: its number. */
						__( 'From %1$s %2$s.', 'cliezoo' ),
						$this->kind_word( (string) $row['kind'] ),
						(string) ( $row['number'] ?? '' )
					),
				),
				static fn( $value ): bool => '' !== $value
			)
		);

		if ( $only ) {
			$this->plugin->service( 'invoice_lines' )->create_row(
				$actor,
				array(
					'invoice'  => (string) $invoice['uid'],
					'title'    => $fixed > 0
						? sprintf(
							/* translators: %s: the document's number. */
							__( 'Deposit on %s', 'cliezoo' ),
							(string) ( $row['number'] ?? '' )
						)
						: sprintf(
							/* translators: 1: a percentage, 2: the document's number. */
							__( 'Deposit (%1$d%% of %2$s)', 'cliezoo' ),
							$deposit,
							(string) ( $row['number'] ?? '' )
						),
					'quantity' => 1,
					'currency' => (string) ( $row['currency'] ?? '' ),
					'rate'     => $asked,
				)
			);
		} else {
			foreach ( $lines as $line ) {
				$this->plugin->service( 'invoice_lines' )->create_row(
					$actor,
					array_filter(
						array(
							'invoice'        => (string) $invoice['uid'],
							// A quote row nobody named is still a line: with no
							// title the line was refused after the invoice was
							// made, leaving an empty draft each time (F-0159).
							'title'          => '' !== trim( (string) $line['title'] ) ? $line['title'] : (string) ( $row['name'] ?? __( 'Item', 'cliezoo' ) ),
							'quantity'       => $line['quantity'],
							'rate'           => $line['rate'],
							'currency'       => (string) ( $row['currency'] ?? '' ),
							'discount_value' => $line['discount_value'] > 0 ? $line['discount_value'] : null,
							'discount_type'  => $line['discount_value'] > 0 ? $line['discount_type'] : null,
							// The catalogue item it was picked from, so the
							// invoice's line is the same item and adds up with it.
							// Only while the item is still there: one deleted
							// since is a line that bills without it.
							'product'        => $this->still_there( 'products', (string) $line['product'] ),
						),
						static fn( $value ): bool => null !== $value
					)
				);
			}
			// And what the blocks add to the lines: their discounts, and the
			// taxes, as amounts. The lines alone came to less than the client
			// accepted — a £1,000 line taxed at 20% was billed at £1,000.
			$extras   = Documents::priced_extras( $priced );
			$currency = (string) ( $row['currency'] ?? '' );
			if ( $extras['discount'] > 0 ) {
				$this->plugin->service( 'invoice_discounts' )->create_row(
					$actor,
					array(
						'invoice'  => (string) $invoice['uid'],
						'name'     => __( 'Discount', 'cliezoo' ),
						'type'     => 'fixed',
						'value'    => $extras['discount'],
						'position' => 0,
					)
				);
			}
			$at = 0;
			foreach ( $extras['taxes'] as $rate => $amount ) {
				$this->plugin->service( 'invoice_taxes' )->create_row(
					$actor,
					array(
						'invoice'  => (string) $invoice['uid'],
						/* translators: %s: a tax rate, as a percentage. */
						'name'     => sprintf( __( 'Tax %s%%', 'cliezoo' ), (string) $rate ),
						'rate'     => (float) $rate,
						'currency' => $currency,
						'amount'   => $amount,
						'position' => $at++,
					)
				);
			}
		}

		if ( ! $only && ! empty( $became['deposit']['uid'] ) ) {
			$earlier = $this->plugin->service( 'invoices' )->repository()->find_by_uid( (string) $became['deposit']['uid'] );
			$billed  = $earlier ? (int) ( $earlier['subtotal'] ?? $earlier['total'] ?? 0 ) : 0;
			if ( $billed > 0 && ! in_array( (string) ( $earlier['status'] ?? '' ), array( 'void', 'uncollectible' ), true ) ) {
				$this->plugin->service( 'invoice_discounts' )->create_row(
					$actor,
					array(
						'invoice'  => (string) $invoice['uid'],
						'name'     => sprintf(
							/* translators: %s: the deposit invoice's number. */
							__( 'Deposit already invoiced (%s)', 'cliezoo' ),
							(string) ( $earlier['number'] ?? '' )
						),
						'type'     => 'fixed',
						'value'    => $billed,
						'position' => 1,
					)
				);
			}
		}

		$this->remember( $row, $only ? 'deposit' : 'invoice', (string) $invoice['uid'] );

		/**
		 * A document became an invoice.
		 *
		 * @param array $document The document row.
		 * @param array $invoice  The invoice row.
		 * @param Actor $actor    Who did it.
		 */
		do_action( 'cliezoo_document_invoiced', $row, (array) $invoice, $actor );

		$fresh = (array) $this->plugin->service( 'invoices' )->repository()->find( (int) $invoice['id'] );

		return array(
			'document' => $service->present( $actor, (array) $service->repository()->find( (int) $row['id'] ) ),
			'invoice'  => $this->plugin->service( 'invoices' )->present( $actor, $fresh ),
		);
	}

	/**
	 * Turns an agreed document into the project that delivers it.
	 *
	 * From a project template when one is named — its tasks, milestones,
	 * folders and team — with what was agreed written onto it; and, when
	 * there is a welcome to say, a conversation with the client that says it.
	 *
	 * @param Actor  $actor    Who is doing it.
	 * @param string $uid      The document.
	 * @param string $template A project template's uid, or ''.
	 * @param string $welcome  Words to open a conversation with, or ''.
	 * @return array<string, mixed> The document, the project and any conversation.
	 * @throws ActionError When it cannot become one.
	 */
	public function to_project( Actor $actor, string $uid, string $template = '', string $welcome = '' ): array {
		$service = $this->plugin->service( 'documents' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );

		if ( 'accepted' !== (string) $row['status'] ) {
			throw ActionError::validation(
				__( 'Only a document the client has accepted becomes a project.', 'cliezoo' )
			);
		}
		if ( empty( $row['client_id'] ) ) {
			throw ActionError::validation(
				__( 'A project belongs to a client, and this document has none yet.', 'cliezoo' )
			);
		}
		if ( ! empty( $row['project_id'] ) ) {
			throw ActionError::conflict(
				__( 'This document already has a project. Open that instead.', 'cliezoo' )
			);
		}
		$this->must_have_deposit( $row );

		$client = (array) $this->plugin->service( 'clients' )->repository()->find( (int) $row['client_id'] );
		$agreed = array_filter(
			array(
				'currency'       => (string) ( $row['currency'] ?? '' ),
				// What was agreed, as what the job is worth.
				'contract_value' => (int) ( $row['value'] ?? 0 ),
				'start_date'     => (string) ( $row['starts_on'] ?? '' ),
				'due_date'       => (string) ( $row['delivery_on'] ?? ( $row['ends_on'] ?? '' ) ),
			),
			static fn( $value ): bool => '' !== $value && 0 !== $value
		);
		if ( '' !== $template ) {
			// The template's own action, so its permission and its copying
			// rules are the ones that apply; then what was agreed on top.
			$made = (array) $this->plugin->actions()->run(
				'projects.from_template',
				$actor,
				// From the day agreed: without it the template's tasks and
				// milestones kept no dates at all, or the template's own.
				array_filter(
					array(
						'uid'        => $template,
						'name'       => (string) $row['name'],
						'client'     => (string) $client['uid'],
						'owner'      => $this->uid_of( 'members', (int) ( $row['owner_id'] ?? 0 ) ),
						'start_date' => (string) ( $agreed['start_date'] ?? '' ),
					)
				)
			);
			$projects = $this->plugin->service( 'projects' )->repository();
			$project  = (array) $projects->find_by_uid( (string) $made['uid'] );
			$projects->update( (int) $project['id'], $agreed );
			$project = (array) $projects->find( (int) $project['id'] );
		} else {
			$project = $this->plugin->service( 'projects' )->create_row(
				$actor,
				array_filter(
					array(
						'name'   => (string) $row['name'],
						'client' => (string) $client['uid'],
						'owner'  => $this->uid_of( 'members', (int) ( $row['owner_id'] ?? 0 ) ),
					) + $agreed,
					static fn( $value ): bool => '' !== $value && 0 !== $value
				)
			);
		}

		$service->repository()->update(
			(int) $row['id'],
			array( 'project_id' => (int) $project['id'] )
		);

		$talk    = '';
		$welcome = trim( $welcome );
		if ( '' !== $welcome ) {
			$said = (array) $this->plugin->actions()->run(
				'conversations.create',
				$actor,
				array(
					'title'   => sprintf(
						/* translators: %s: what was agreed. */
						__( 'Welcome — %s', 'cliezoo' ),
						(string) $row['name']
					),
					'client'  => (string) $client['uid'],
					'project' => (string) $project['uid'],
				)
			);
			$this->plugin->actions()->run(
				'conversations.send',
				$actor,
				array(
					'uid'  => (string) $said['uid'],
					'body' => $welcome,
				)
			);
			$talk = (string) $said['uid'];
		}

		return array(
			'document'     => $service->present( $actor, (array) $service->repository()->find( (int) $row['id'] ) ),
			'project'      => $this->plugin->service( 'projects' )->present( $actor, (array) $project ),
			'conversation' => $talk,
		);
	}

	/**
	 * Turns a document into the next one in the conversation.
	 *
	 * A quote becomes a proposal or a contract with the same words and its own
	 * number — which is how the conversation actually goes, and how a studio
	 * stops rewriting the same paragraphs three times.
	 *
	 * @param Actor  $actor Who is doing it.
	 * @param string $uid   The document.
	 * @param string $kind  The kind to make.
	 * @return array<string, mixed> The document and the new one.
	 * @throws ActionError When the kind is unknown.
	 */
	public function to_kind( Actor $actor, string $uid, string $kind ): array {
		$service = $this->plugin->service( 'documents' );
		$row     = $service->load( $actor, $uid, Policy::VIEW );

		if ( ! array_key_exists( $kind, DocumentsModule::kinds() ) ) {
			throw ActionError::validation( __( 'That is not a kind of document this engine makes.', 'cliezoo' ) );
		}
		if ( $kind === (string) $row['kind'] ) {
			throw ActionError::validation(
				__( 'It is already that kind. Copy it instead.', 'cliezoo' )
			);
		}

		$made = $service->create_row(
			$actor,
			array_filter(
				array(
					'kind'       => $kind,
					'name'       => (string) $row['name'],
					'client'     => $this->uid_of( 'clients', (int) ( $row['client_id'] ?? 0 ) ),
					'contact'    => $this->uid_of( 'contacts', (int) ( $row['contact_id'] ?? 0 ) ),
					'lead'       => $this->uid_of( 'leads', (int) ( $row['lead_id'] ?? 0 ) ),
					'deal'       => $this->uid_of( 'deals', (int) ( $row['deal_id'] ?? 0 ) ),
					'currency'   => (string) ( $row['currency'] ?? '' ),
					'language'   => (string) ( $row['language'] ?? '' ),
					'content'    => (string) wp_json_encode(
						$this->plugin->get( Documents::class )->blocks_of( $row )
					),
					'footer'     => (string) ( $row['footer'] ?? '' ),
					'terms_text' => (string) ( $row['terms_text'] ?? '' ),
					'notes'      => (string) ( $row['notes'] ?? '' ),
				),
				static fn( $value ): bool => '' !== $value
			)
		);

		// The new one names where it came from (C-0259).
		$service->repository()->update( (int) $made['id'], array( 'source_id' => (int) $row['id'] ) );

		// Somebody who may only read the source starts from it, but does not
		// write on it.
		if ( $this->plugin->get( Policy::class )->can( $actor, Policy::UPDATE, $service->entity(), $row ) ) {
			$this->remember( $row, $kind, (string) $made['uid'] );
		}

		return array(
			'document' => $service->present( $actor, (array) $service->repository()->find( (int) $row['id'] ) ),
			'made'     => $service->present( $actor, (array) $made ),
		);
	}

	/**
	 * Whether a document is accepted and waiting for a deposit it asked for
	 * upfront: raised, and not yet paid.
	 *
	 * @param array<string, mixed> $row The document.
	 * @return bool
	 */
	public function awaiting_deposit( array $row ): bool {
		if ( empty( $row['deposit_upfront'] ) || 'accepted' !== (string) ( $row['status'] ?? '' ) || ! $this->plugin->entities()->has( 'invoices' ) ) {
			return false;
		}
		$uid = (string) ( $this->made_of( $row )['deposit']['uid'] ?? '' );
		if ( '' === $uid ) {
			return false;
		}
		$invoice = $this->plugin->service( 'invoices' )->repository()->find_by_uid( $uid );
		if ( ! is_array( $invoice ) || in_array( (string) $invoice['status'], array( 'void', 'uncollectible' ), true ) ) {
			return false;
		}
		return 'paid' !== (string) $invoice['status'];
	}

	/**
	 * What waits while a deposit asked upfront is unpaid: starting the work
	 * and billing the rest. Accepting was the client's; paying is what turns
	 * it into work (Blueprint §31.1).
	 *
	 * @param array<string, mixed> $row The document.
	 * @return void
	 * @throws ActionError When the deposit is still owed.
	 */
	private function must_have_deposit( array $row ): void {
		if ( $this->awaiting_deposit( $row ) ) {
			throw ActionError::conflict(
				__( 'Accepted — waiting for the deposit. This goes ahead once it is paid.', 'cliezoo' )
			);
		}
	}

	/**
	 * The deposit asked for the moment a document is accepted.
	 *
	 * With "ask for the deposit when it is accepted" on, accepting raises the
	 * deposit invoice, finalises it and makes the address it is paid at, so
	 * the client's page can take them straight there — rather than accepting,
	 * and waiting for somebody at the studio to notice and send a bill.
	 *
	 * @param array<string, mixed> $row The document, as it is after the answer.
	 * @return string The address to pay the deposit at, or '' when there is none.
	 */
	public function deposit_upfront( array $row ): string {
		if ( empty( $row['deposit_upfront'] ) || 'accepted' !== (string) ( $row['status'] ?? '' ) || ! $this->plugin->entities()->has( 'invoices' ) ) {
			return '';
		}
		$became = $this->made_of( $row );
		$system = Actor::system();
		try {
			if ( empty( $became['deposit']['uid'] ) ) {
				$this->to_invoice( $system, (string) $row['uid'], array( 'deposit' => true ) );
				$fresh  = (array) $this->plugin->service( 'documents' )->repository()->find( (int) $row['id'] );
				$became = $this->made_of( $fresh );
			}
			$uid = (string) ( $became['deposit']['uid'] ?? '' );
			if ( '' === $uid ) {
				return '';
			}
			$invoice = (array) $this->plugin->service( 'invoices' )->repository()->find_by_uid( $uid );
			if ( empty( $invoice['finalized_at'] ) ) {
				$this->plugin->get( Invoices::class )->finalize( $system, $uid );
			}
			$link = $this->plugin->get( PublicLinks::class )->create(
				$system,
				array(
					'object_type' => 'invoices',
					'uid'         => $uid,
					'purpose'     => 'invoice',
				)
			);
			return (string) ( $link['url'] ?? '' );
		} catch ( ActionError $error ) {
			// Nothing priced, or invoicing refused: the acceptance stands, and
			// the studio raises the deposit by hand as before.
			return '';
		}
	}

	/**
	 * What a document has already become.
	 *
	 * Kept on the document as a small map rather than as columns, because the
	 * list of things a document can turn into grows with the product and a
	 * column per kind would be a migration every time.
	 *
	 * @param array<string, mixed> $row The document.
	 * @return array<string, array<string, mixed>>
	 */
	public function made_of( array $row ): array {
		$said = $row['snapshot'] ?? null;
		unset( $said );
		$tags = $row['became'] ?? null;
		if ( is_string( $tags ) ) {
			$tags = json_decode( $tags, true );
		}
		return is_array( $tags ) ? $tags : array();
	}

	/**
	 * Writes down what it became.
	 *
	 * @param array<string, mixed> $row  The document.
	 * @param string               $what invoice, project, or a kind.
	 * @param string               $uid  What was made.
	 * @return void
	 */
	private function remember( array $row, string $what, string $uid ): void {
		$became          = $this->made_of( $row );
		$became[ $what ] = array(
			'uid' => $uid,
			'at'  => gmdate( 'c' ),
		);
		$this->plugin->service( 'documents' )->repository()->update(
			(int) $row['id'],
			array(
				'became'       => (string) wp_json_encode( $became ),
				// The first time it became something else is when it was
				// converted (A-0145).
				'converted_at' => ! empty( $row['converted_at'] ) ? $row['converted_at'] : gmdate( 'Y-m-d H:i:s' ),
			)
		);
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
	 * A uid, when the record it names is still there; otherwise null.
	 *
	 * @param string $entity Entity name.
	 * @param string $uid    The uid.
	 * @return string|null
	 */
	private function still_there( string $entity, string $uid ): ?string {
		if ( '' === $uid || ! $this->plugin->entities()->has( $entity ) ) {
			return null;
		}
		$found = $this->plugin->service( $entity )->repository()->find_by_uid( $uid );
		return is_array( $found ) && empty( $found['deleted_at'] ) ? $uid : null;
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
}
