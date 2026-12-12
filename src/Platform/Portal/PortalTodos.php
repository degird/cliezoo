<?php
/**
 * What is waiting on a client, in one list.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Portal;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Data\ListQuery;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Boards\Tasks;
use Cliezoo\Platform\Files\Files;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Records\PublicLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The client's to-do list (cliezoo.md §2: "portal to-do list for the client —
 * approve, sign, pay, answer").
 *
 * The portal home counted some of these and none of them could be acted on
 * from one place: a document to sign was an email somewhere, an invoice to
 * pay another. This gathers them, each with the one thing to do and where to
 * do it. Every item goes to an address that already exists — the link the
 * studio sent — and never makes one: a client reads links, and making them
 * is the studio's decision.
 *
 * Each kind is shown only when the client's portal shows that part of the
 * workspace, and every record is read through the client's own view of it,
 * so the list never names something they could not open.
 */
final class PortalTodos {

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * The list.
	 *
	 * @param Actor $actor The client.
	 * @return array<int, array<string, mixed>> kind, title, action, and url (a public page) or path (in the portal).
	 * @throws ActionError When the actor is not a client.
	 */
	public function for_client( Actor $actor ): array {
		if ( ! $actor->is_client() || ! $actor->active_client_id ) {
			throw ActionError::forbidden();
		}
		$portal = $this->plugin->get( Portal::class );
		$on     = fn( string $module ): bool => isset( $this->plugin->active_modules()[ $module ] ) && $portal->client_allows( $actor, $module, false );
		$links  = $this->plugin->get( PublicLinks::class );
		$out    = array();

		if ( $on( 'documents' ) ) {
			$out = array_merge( $out, $this->to_sign( $actor, $links ), $this->to_answer( $actor, $links ) );
		}
		if ( $on( 'invoices' ) ) {
			$out = array_merge( $out, $this->to_pay( $actor, $links ) );
		}
		if ( $on( 'forms' ) ) {
			$out = array_merge( $out, $this->to_fill_in( $actor ) );
		}
		if ( $on( 'files' ) && Files::reviewed( $this->plugin ) ) {
			$review = $this->visible_count(
				$actor,
				'files',
				array(
					array(
						'field' => 'status',
						'op'    => 'eq',
						'value' => 'ready',
					),
					array(
						'field' => 'kind',
						'op'    => 'eq',
						'value' => 'upload',
					),
					array(
						'field' => 'approved_at',
						'op'    => 'empty',
					),
					array(
						'field' => 'changes_at',
						'op'    => 'empty',
					),
				),
				self::sent_by_the_studio( $this->plugin )
			);
			if ( $review > 0 ) {
				$out[] = array(
					'kind'   => 'review',
					'title'  => sprintf(
						/* translators: %d: how many files. */
						_n( '%d file to review', '%d files to review', $review, 'cliezoo' ),
						$review
					),
					'action' => __( 'Review', 'cliezoo' ),
					'path'   => '/files',
				);
			}
		}
		// Tasks are the boards module's; there is no module called tasks,
		// so asking for one left this line out for everybody.
		if ( isset( $this->plugin->active_modules()['boards'] ) && $portal->client_allows( $actor, 'tasks', false ) ) {
			$tasks = count( $this->plugin->get( Tasks::class )->mine( $actor, false, 200 ) );
			if ( $tasks > 0 ) {
				$out[] = array(
					'kind'   => 'tasks',
					'title'  => sprintf(
						/* translators: %d: how many tasks. */
						_n( '%d task waiting on you', '%d tasks waiting on you', $tasks, 'cliezoo' ),
						$tasks
					),
					'action' => __( 'Open', 'cliezoo' ),
					'path'   => '/my-tasks',
				);
			}
		}

		/**
		 * The client's to-do list.
		 *
		 * @param array $out   Items: kind, title, action, url or path.
		 * @param Actor $actor The client.
		 */
		return array_values( (array) apply_filters( 'cliezoo_portal_todos', $out, $actor ) );
	}

	/**
	 * Where a client acts on one of their own documents or invoices.
	 *
	 * The portal's page for a document or an invoice is a summary; reading,
	 * answering, signing and paying happen on the page the studio sent. This
	 * finds that page — their own signing link first, when they have one
	 * waiting — and never makes one.
	 *
	 * @param Actor  $actor The client.
	 * @param string $type  documents|invoices.
	 * @param string $uid   The record.
	 * @return array{url: string, action: string}
	 * @throws ActionError When the actor is not a client, or the record is not theirs.
	 */
	public function link_for( Actor $actor, string $type, string $uid ): array {
		if ( ! $actor->is_client() || ! in_array( $type, array( 'documents', 'invoices' ), true ) || ! $this->plugin->entities()->has( $type ) ) {
			throw ActionError::forbidden();
		}
		// Loaded as the client, so only their own company's, as they may see it.
		$row   = $this->plugin->service( $type )->load( $actor, $uid );
		$links = $this->plugin->get( PublicLinks::class );

		if ( 'invoices' === $type ) {
			$token = $links->published_token( 'invoices', (string) $row['uid'], 'invoice' );
			$owed  = (int) ( $row['due_total'] ?? 0 ) > 0 && ! in_array( (string) $row['status'], array( 'void', 'uncollectible', 'disputed', 'refunded' ), true );
			return array(
				'url'    => '' !== $token ? PublicLinks::url( 'invoice', $token ) : '',
				'action' => $owed ? __( 'Pay', 'cliezoo' ) : __( 'Open the invoice', 'cliezoo' ),
			);
		}

		foreach ( $this->to_sign( $actor, $links ) as $waiting ) {
			if ( (string) $waiting['document'] === (string) $row['uid'] ) {
				return array(
					'url'    => (string) $waiting['url'],
					'action' => __( 'Sign', 'cliezoo' ),
				);
			}
		}
		$token = $links->published_token( 'documents', (string) $row['uid'], 'document' );
		return array(
			'url'    => '' !== $token ? PublicLinks::url( 'document', $token ) : '',
			'action' => in_array( (string) $row['status'], array( 'sent', 'viewed' ), true ) ? __( 'Read and answer', 'cliezoo' ) : __( 'Open the document', 'cliezoo' ),
		);
	}

	/**
	 * Documents this person has been asked to sign.
	 *
	 * A signer is a person by address rather than a company, so it is their
	 * own requests only — never a colleague's.
	 *
	 * @param Actor       $actor The client.
	 * @param PublicLinks $links Links.
	 * @return array<int, array<string, mixed>>
	 */
	private function to_sign( Actor $actor, PublicLinks $links ): array {
		$user = get_userdata( $actor->user_id );
		if ( ! $user || '' === (string) $user->user_email ) {
			return array();
		}
		$documents = array();
		foreach ( $this->visible( $actor, 'documents', array() ) as $seen ) {
			$documents[ (string) $seen['uid'] ] = $seen;
		}
		$out = array();
		foreach (
			$this->plugin->service( 'document_signers' )->repository()->where(
				array(
					'email'  => (string) $user->user_email,
					'status' => 'pending',
				),
				'id',
				50
			) as $signer
		) {
			if ( empty( $signer['asked_at'] ) ) {
				continue;
			}
			$row = $this->plugin->service( 'documents' )->repository()->find( (int) $signer['document_id'] );
			// Only through a document they can open, which is their own
			// company's, and only while it can still be signed.
			if ( ! $row || ! isset( $documents[ (string) $row['uid'] ] ) || in_array( (string) $row['status'], array( 'void', 'declined', 'expired' ), true ) ) {
				continue;
			}
			$token = $links->published_token( 'document_signers', (string) $signer['uid'], 'sign' );
			if ( '' === $token ) {
				continue;
			}
			$out[] = array(
				'kind'     => 'sign',
				'title'    => (string) $row['name'],
				'action'   => __( 'Sign', 'cliezoo' ),
				'url'      => PublicLinks::url( 'sign', $token ),
				'document' => (string) $row['uid'],
			);
		}
		return $out;
	}

	/**
	 * Quotes, proposals and contracts sent and not yet answered.
	 *
	 * @param Actor       $actor The client.
	 * @param PublicLinks $links Links.
	 * @return array<int, array<string, mixed>>
	 */
	private function to_answer( Actor $actor, PublicLinks $links ): array {
		$out = array();
		foreach (
			$this->visible(
				$actor,
				'documents',
				array(
					array(
						'field' => 'status',
						'op'    => 'in',
						'value' => array( 'sent', 'viewed' ),
					),
				)
			) as $document
		) {
			$token = $links->published_token( 'documents', (string) $document['uid'], 'document' );
			if ( '' === $token ) {
				continue;
			}
			$out[] = array(
				'kind'   => 'answer',
				'title'  => (string) $document['name'],
				'action' => __( 'Read and answer', 'cliezoo' ),
				'url'    => PublicLinks::url( 'document', $token ),
			);
		}
		return $out;
	}

	/**
	 * Invoices sent with money still owed on them.
	 *
	 * @param Actor       $actor The client.
	 * @param PublicLinks $links Links.
	 * @return array<int, array<string, mixed>>
	 */
	private function to_pay( Actor $actor, PublicLinks $links ): array {
		$out = array();
		foreach ( $this->visible( $actor, 'invoices', array() ) as $seen ) {
			$invoice = $this->plugin->service( 'invoices' )->repository()->find_by_uid( (string) $seen['uid'] );
			if ( ! $invoice || empty( $invoice['finalized_at'] ) || empty( $invoice['sent_at'] ) || (int) $invoice['due_total'] <= 0
				|| in_array( (string) $invoice['status'], array( 'void', 'uncollectible', 'disputed', 'refunded' ), true ) ) {
				continue;
			}
			$token = $links->published_token( 'invoices', (string) $invoice['uid'], 'invoice' );
			if ( '' === $token ) {
				continue;
			}
			$out[] = array(
				'kind'   => 'pay',
				'title'  => sprintf(
					/* translators: %s: an invoice number. */
					__( 'Invoice %s', 'cliezoo' ),
					(string) $invoice['number']
				),
				'action' => __( 'Pay', 'cliezoo' ),
				'url'    => PublicLinks::url( 'invoice', $token ),
				'due'    => (string) ( $invoice['due_date'] ?? '' ),
				'late'   => 'overdue' === (string) $invoice['status'],
			);
		}
		return $out;
	}

	/**
	 * Questionnaires sent to their company that nobody there has answered.
	 *
	 * @param Actor $actor The client.
	 * @return array<int, array<string, mixed>>
	 */
	private function to_fill_in( Actor $actor ): array {
		$out = array();
		foreach (
			$this->visible(
				$actor,
				'forms',
				array(
					array(
						'field' => 'kind',
						'op'    => 'eq',
						'value' => 'questionnaire',
					),
					array(
						'field' => 'status',
						'op'    => 'eq',
						'value' => 'open',
					),
				)
			) as $form
		) {
			$row = $this->plugin->service( 'forms' )->repository()->find_by_uid( (string) $form['uid'] );
			if ( ! $row ) {
				continue;
			}
			$answered = $this->plugin->service( 'form_answers' )->repository()->first(
				array(
					'form_id'   => (int) $row['id'],
					'client_id' => (int) $actor->active_client_id,
				)
			);
			if ( $answered ) {
				continue;
			}
			// Part-way through, it says how far: what somebody wants to know
			// before sitting down to it again.
			$progress = $this->plugin->get( \Cliezoo\Platform\Forms\FormPage::class )->progress( (array) $row );
			$started  = is_array( $progress ) && 'in_progress' === $progress['state'];
			$out[]    = array(
				'kind'   => 'answer_form',
				'title'  => $started
					? sprintf(
						/* translators: 1: a questionnaire's name, 2: how many questions are left. */
						_n( '%1$s — %2$d question left', '%1$s — %2$d questions left', (int) $progress['left'], 'cliezoo' ),
						(string) $row['name'],
						(int) $progress['left']
					)
					: (string) $row['name'],
				'action' => $started ? __( 'Carry on', 'cliezoo' ) : __( 'Answer', 'cliezoo' ),
				'path'   => '/forms/' . (string) $row['uid'],
			);
		}
		return $out;
	}

	/**
	 * What this client may see of something, as the portal lists it.
	 *
	 * @param Actor                            $actor  The client.
	 * @param string                           $entity Entity.
	 * @param array<int, array<string, mixed>> $filter Conditions.
	 * @return array<int, array<string, mixed>>
	 */
	private function visible( Actor $actor, string $entity, array $filter ): array {
		if ( ! $this->plugin->entities()->has( $entity ) ) {
			return array();
		}
		$query         = new ListQuery();
		$query->limit  = 100;
		$query->filter = $filter ? array( 'and' => $filter ) : array();
		try {
			return (array) $this->plugin->service( $entity )->list( $actor, $query )['data'];
		} catch ( ActionError $error ) {
			return array();
		}
	}

	/**
	 * Files the studio sent, as a condition: what a client uploaded (to a
	 * request, a conversation, a folder of theirs) is not waiting on them,
	 * and "1 file to review" about their own upload is a to-do about nothing.
	 *
	 * @param \Cliezoo\Core\Plugin $plugin The plugin.
	 * @return string
	 */
	public static function sent_by_the_studio( \Cliezoo\Core\Plugin $plugin ): string {
		$members = $plugin->entities()->get( 'members' )->table();
		return "(t.created_by IS NULL OR t.created_by NOT IN (SELECT m.id FROM {$members} m WHERE m.kind = 'client'))";
	}

	/**
	 * How many of something this client may see.
	 *
	 * @param Actor                            $actor  The client.
	 * @param string                           $entity Entity.
	 * @param array<int, array<string, mixed>> $filter Conditions.
	 * @param string                           $where  A condition of its own, or ''.
	 * @return int
	 */
	private function visible_count( Actor $actor, string $entity, array $filter, string $where = '' ): int {
		if ( ! $this->plugin->entities()->has( $entity ) ) {
			return 0;
		}
		$query             = new ListQuery();
		$query->limit      = 1;
		$query->with_total = true;
		$query->filter     = $filter ? array( 'and' => $filter ) : array();
		if ( '' !== $where ) {
			$query->where( $where );
		}
		try {
			return (int) ( $this->plugin->service( $entity )->list( $actor, $query )['meta']['total'] ?? 0 );
		} catch ( ActionError $error ) {
			return 0;
		}
	}
}
