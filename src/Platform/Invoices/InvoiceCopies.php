<?php
/**
 * The ways an invoice comes into being other than being typed out.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Invoices;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Data\EntityService;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Forbidden;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * Duplicating an invoice, keeping one as a template, and recording one
 * that was made somewhere else.
 *
 * All three are the same act underneath — carry some of an invoice over
 * to a new one — which is why they live together. The part worth being
 * careful about is what must *not* be carried: a copy is a new draft, so
 * it takes no number, no snapshot, and none of the dates that say what
 * happened to the invoice it came from. A duplicate that arrives already
 * "sent" is a duplicate somebody will chase a client for.
 */
final class InvoiceCopies {

	/**
	 * The fields a copy carries over. Everything else is either the new
	 * invoice's own business or a fact about the old one.
	 */
	private const CARRIED = array(
		'name',
		'type',
		'client_id',
		'contact_id',
		'project_id',
		'currency',
		'language',
		'terms',
		'po_number',
		'header',
		'notes',
		'terms_text',
		'payment_instructions',
		'footer',
		'layout',
		'shipping',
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
	 * Refuses anybody who may not raise an invoice.
	 *
	 * All three ways in here write straight to the repository, because what
	 * they put in a row — a number, a snapshot, a finalised stamp — is not
	 * something a person may type. Writing straight to the repository also
	 * walks past the gate the ordinary way in has, so the gate is asked
	 * here instead. Without it, a plain member — whose invoices scope is
	 * "none" — could raise a finalised invoice for any client, for any
	 * amount, that every report then counts and a client can be asked to
	 * pay.
	 *
	 * @param Actor $actor Who is asking.
	 * @return EntityService The invoices service.
	 * @throws Forbidden When this actor may not raise invoices.
	 */
	private function may_raise_one( Actor $actor ): EntityService {
		$invoices = $this->plugin->service( 'invoices' );
		$this->plugin->policy()->authorize( $actor, Policy::CREATE, $invoices->entity() );
		return $invoices;
	}

	/**
	 * Copies an invoice into a new draft.
	 *
	 * @param Actor  $actor Who is copying.
	 * @param string $uid   The invoice to copy.
	 * @return array<string, mixed> The new invoice.
	 */
	public function duplicate( Actor $actor, string $uid ): array {
		$invoices = $this->may_raise_one( $actor );
		$row      = $invoices->load( $actor, $uid );

		$fields = array();
		foreach ( self::CARRIED as $key ) {
			if ( array_key_exists( $key, $row ) ) {
				$fields[ $key ] = $row[ $key ];
			}
		}
		// A copy is today's, not the original's.
		$fields['issue_date'] = current_time( 'Y-m-d' );
		$fields['status']     = 'draft';

		$made = $invoices->repository()->insert(
			$fields,
			$actor->member_id ? $actor->member_id : null
		);

		$this->copy_parts( (int) $row['id'], (int) $made['id'] );
		$this->plugin->get( Invoices::class )->recount( (int) $made['id'] );

		return $invoices->present(
			$actor,
			(array) $invoices->repository()->find( (int) $made['id'] )
		);
	}

	/**
	 * Keeps an invoice as a template to start others from.
	 *
	 * @param Actor  $actor Who is saving it.
	 * @param string $uid   The invoice.
	 * @param string $name  What to call it.
	 * @return array<string, mixed> The template.
	 * @throws ActionError When it has no name, or templates are not theirs to keep.
	 */
	public function save_as_template( Actor $actor, string $uid, string $name ): array {
		if ( '' === trim( $name ) ) {
			throw ActionError::validation(
				__( 'Give the template a name, so it can be found again.', 'cliezoo' )
			);
		}
		$invoices = $this->plugin->service( 'invoices' );
		$row      = $invoices->load( $actor, $uid );
		$id       = (int) $row['id'];
		// A template is the workspace's, and looked after by whoever may:
		// written straight to the table, that right was never asked.
		$this->plugin->policy()->authorize( $actor, Policy::CREATE, $this->plugin->service( 'templates' )->entity() );

		$content = array();
		foreach ( self::CARRIED as $key ) {
			// The client is whoever the next one is for, so it is not part
			// of the template: a template that remembers a client is a
			// template that bills the wrong one.
			if ( in_array( $key, array( 'client_id', 'contact_id', 'project_id' ), true ) ) {
				continue;
			}
			if ( array_key_exists( $key, $row ) ) {
				$content[ $key ] = $row[ $key ];
			}
		}
		$content['lines']     = $this->parts( 'invoice_lines', $id );
		$content['taxes']     = $this->parts( 'invoice_taxes', $id );
		$content['discounts'] = $this->parts( 'invoice_discounts', $id );

		$made = $this->plugin->service( 'templates' )->repository()->insert(
			array(
				'type'    => 'invoice',
				'name'    => $name,
				'content' => wp_json_encode( $content ),
			),
			$actor->member_id ? $actor->member_id : null
		);

		return $this->plugin->service( 'templates' )->present( $actor, $made );
	}

	/**
	 * Starts an invoice from a template.
	 *
	 * @param Actor  $actor    Who is making it.
	 * @param string $template The template.
	 * @param string $client   The client it is for.
	 * @return array<string, mixed> The new invoice.
	 * @throws ActionError When the template is not one, or the client is missing.
	 */
	public function from_template( Actor $actor, string $template, string $client ): array {
		$templates = $this->plugin->service( 'templates' );
		$row       = $templates->load( $actor, $template );
		if ( 'invoice' !== (string) ( $row['type'] ?? '' ) ) {
			throw ActionError::validation(
				__( 'That template is not an invoice template.', 'cliezoo' )
			);
		}
		if ( '' === $client ) {
			throw ActionError::validation(
				__( 'An invoice needs a client, and a template does not carry one.', 'cliezoo' )
			);
		}
		$for = $this->plugin->service( 'clients' )->load( $actor, $client );

		$content  = (array) json_decode( (string) ( $row['content'] ?? '{}' ), true );
		$invoices = $this->may_raise_one( $actor );

		$fields = array( 'client_id' => (int) $for['id'] );
		foreach ( self::CARRIED as $key ) {
			if ( array_key_exists( $key, $content ) ) {
				$fields[ $key ] = $content[ $key ];
			}
		}
		$fields['issue_date'] = current_time( 'Y-m-d' );
		$fields['status']     = 'draft';

		$made = $invoices->repository()->insert(
			$fields,
			$actor->member_id ? $actor->member_id : null
		);
		$id   = (int) $made['id'];

		foreach ( array(
			'lines'     => 'invoice_lines',
			'taxes'     => 'invoice_taxes',
			'discounts' => 'invoice_discounts',
		) as $key => $entity ) {
			foreach ( (array) ( $content[ $key ] ?? array() ) as $part ) {
				$this->plugin->service( $entity )->repository()->insert(
					( (array) $part ) + array( 'invoice_id' => $id ),
					$actor->member_id ? $actor->member_id : null
				);
			}
		}
		$this->plugin->get( Invoices::class )->recount( $id );

		return $invoices->present( $actor, (array) $invoices->repository()->find( $id ) );
	}

	/**
	 * Records an invoice that was made somewhere else.
	 *
	 * A studio moving in has a year of invoices from whatever it used
	 * before, and the money on them is real: it belongs in the reports and
	 * in what a client owes. So one is recorded as finalised on arrival —
	 * there is nothing to draft, it already exists in the world — with its
	 * own number kept rather than a new one taken from the series.
	 *
	 * @param Actor                $actor Who is recording it.
	 * @param array<string, mixed> $in    client, number, issue_date, due_date, currency, total, file.
	 * @return array<string, mixed> The invoice.
	 * @throws ActionError When the client or the number is missing.
	 */
	public function record_external( Actor $actor, array $in ): array {
		$client = (string) ( $in['client'] ?? '' );
		$number = trim( (string) ( $in['number'] ?? '' ) );
		if ( '' === $client ) {
			throw ActionError::validation(
				__( 'Say which client this invoice was for.', 'cliezoo' )
			);
		}
		if ( '' === $number ) {
			throw ActionError::validation(
				__(
					'An invoice made elsewhere keeps its own number, so it has to be given one.',
					'cliezoo'
				)
			);
		}
		$invoices = $this->may_raise_one( $actor );
		// A number already used is refused here rather than by the database.
		if ( $invoices->repository()->where( array( 'number' => $number ), 'id', 1, true ) ) {
			throw ActionError::conflict(
				__( 'An invoice already has that number. Two invoices with one number is the first question in any audit.', 'cliezoo' )
			);
		}
		$for   = $this->plugin->service( 'clients' )->load( $actor, $client, Policy::VIEW );
		$total = max( 0, (int) ( $in['total'] ?? 0 ) );

		$made = $invoices->repository()->insert(
			array(
				'client_id'    => (int) $for['id'],
				'number'       => $number,
				'type'         => 'external',
				'status'       => 'open',
				'currency'     => (string) ( $in['currency'] ?? '' ),
				'issue_date'   => (string) ( $in['issue_date'] ?? current_time( 'Y-m-d' ) ),
				'due_date'     => (string) ( $in['due_date'] ?? '' ),
				'subtotal'     => $total,
				'total'        => $total,
				'due_total'    => $total,
				// Already finalised: it exists in the world, and nothing
				// here may quietly change what a client was told.
				'finalized_at' => gmdate( 'Y-m-d H:i:s' ),
				'snapshot'     => wp_json_encode(
					array(
						'taken_at' => gmdate( 'Y-m-d H:i:s' ),
						'external' => true,
						'currency' => (string) ( $in['currency'] ?? '' ),
						'bill_to'  => array( 'client' => (string) ( $for['name'] ?? '' ) ),
						'lines'    => array(),
						'totals'   => array( 'total' => $total ),
					)
				),
			),
			$actor->member_id ? $actor->member_id : null
		);

		return $invoices->present( $actor, (array) $invoices->repository()->find( (int) $made['id'] ) );
	}

	/**
	 * Copies the lines, taxes and discounts from one invoice to another.
	 *
	 * @param int $from The invoice being copied.
	 * @param int $to   The new one.
	 * @return void
	 */
	private function copy_parts( int $from, int $to ): void {
		foreach ( array( 'invoice_lines', 'invoice_taxes', 'invoice_discounts' ) as $entity ) {
			foreach ( $this->parts( $entity, $from ) as $part ) {
				$this->plugin->service( $entity )->repository()->insert(
					$part + array( 'invoice_id' => $to )
				);
			}
		}
	}

	/**
	 * One child table's rows, stripped of everything that belongs to the
	 * row they came from rather than to what it says.
	 *
	 * @param string $entity Child entity.
	 * @param int    $id     Invoice row id.
	 * @return array<int, array<string, mixed>>
	 */
	private function parts( string $entity, int $id ): array {
		$out  = array();
		$rows = $this->plugin->service( $entity )->repository()->where(
			array( 'invoice_id' => $id ),
			'position',
			500
		);
		foreach ( $rows as $row ) {
			unset(
				$row['id'],
				$row['uid'],
				$row['invoice_id'],
				$row['created_by'],
				$row['created_at'],
				$row['updated_at'],
				$row['archived_at'],
				$row['deleted_at']
			);
			$out[] = $row;
		}
		return $out;
	}
}
