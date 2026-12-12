<?php
/**
 * Turning hours into a bill, and what the hours add up to.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Time;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * The gap both competitors leave: hours that are tracked and then typed
 * into an invoice by hand.
 *
 * Typing them again is where the money goes. A studio that tracked 41.5
 * hours and billed 40 has not rounded; it has lost an hour and a half and
 * will never know. So the entries themselves become the lines, and the
 * entries are then marked as billed — which is the same act, not two.
 *
 * How they are grouped is the studio's choice, because it is a question
 * about the client rather than about the data: some want one line per
 * task, some one line for the month, and one client in ten wants every
 * entry listed because that is what their finance department asks for.
 */
final class TimeToInvoice {

	/**
	 * Ways the lines can be grouped.
	 */
	public const GROUPS = array( 'task', 'member', 'service', 'date', 'one' );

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
	 * Time that could be billed and has not been.
	 *
	 * @param Actor                $actor Who is asking.
	 * @param array<string, mixed> $in    client, project, from, to, member.
	 * @return array<int, array<string, mixed>> The rows, as they are.
	 * @throws ActionError When something it was narrowed to does not exist.
	 */
	public function unbilled( Actor $actor, array $in ): array {
		$where = array(
			'billable'        => 1,
			'invoice_line_id' => null,
		);
		foreach ( array(
			'client'  => 'clients',
			'project' => 'projects',
			'member'  => 'members',
		) as $key => $entity ) {
			$uid = (string) ( $in[ $key ] ?? '' );
			if ( '' === $uid ) {
				continue;
			}
			$row = $this->plugin->service( $entity )->repository()->find_by_uid( $uid );
			if ( ! $row ) {
				throw ActionError::not_found();
			}
			$where[ 'member' === $key ? 'member_id' : $key . '_id' ] = (int) $row['id'];
		}

		$from = (string) ( $in['from'] ?? '' );
		$to   = (string) ( $in['to'] ?? '' );
		$out  = array();
		foreach ( $this->plugin->service( 'time_entries' )->repository()->where( $where, 'spent_on', 1000 ) as $row ) {
			// A timer still running is not time anybody can be billed for
			// yet: it has no end and its minutes are still nought.
			if ( empty( $row['ended_at'] ) && (int) $row['minutes'] <= 0 ) {
				continue;
			}
			// Sent back by a manager is not ready to be billed.
			if ( 'rejected' === (string) ( $row['status'] ?? '' ) ) {
				continue;
			}
			if ( '' !== $from && (string) $row['spent_on'] < $from ) {
				continue;
			}
			if ( '' !== $to && (string) $row['spent_on'] > $to ) {
				continue;
			}
			if ( ! $this->plugin->policy()->can( $actor, Policy::VIEW, $this->plugin->entities()->get( 'time_entries' ), (array) $row ) ) {
				continue;
			}
			/**
			 * Whether this time waits to be billed by hand, or is paid
			 * for another way — prepaid by a retainer, say — and so is not
			 * offered for an invoice, where it would be billed twice.
			 *
			 * @param bool   $waits  Whether it waits to be billed.
			 * @param array  $row    The row.
			 * @param string $entity time_entries.
			 */
			if ( ! apply_filters( 'cliezoo_waits_to_be_billed', true, (array) $row, 'time_entries' ) ) {
				continue;
			}
			$out[] = (array) $row;
		}
		return $out;
	}

	/**
	 * Puts unbilled time onto an invoice, and marks it billed.
	 *
	 * @param Actor                $actor Who is billing it.
	 * @param string               $uid   The invoice.
	 * @param array<string, mixed> $in    group, client, project, from, to, member, entries.
	 * @return array<string, mixed> What was added.
	 * @throws ActionError When the invoice is shut, or there is nothing to add.
	 */
	public function add( Actor $actor, string $uid, array $in ): array {
		$invoices = $this->plugin->service( 'invoices' );
		$invoice  = $invoices->load( $actor, $uid, Policy::UPDATE );
		\Cliezoo\Platform\Invoices\Invoices::must_be_open( $invoice );

		// An invoice for a client bills that client's time: another
		// client's hours on it are billed to the wrong people, and asked
		// for nothing in particular, the waiting list is this client's.
		$client = (int) ( $invoice['client_id'] ?? 0 );
		if ( $client > 0 ) {
			$in['client'] = (string) ( $this->plugin->service( 'clients' )->repository()->find( $client )['uid'] ?? '' );
		}
		$named = array_unique( array_filter( array_map( 'strval', (array) ( $in['entries'] ?? array() ) ) ) );
		if ( $named ) {
			$rows = array();
			foreach ( $named as $one ) {
				$row = $this->one_to_bill( $actor, $one );
				if ( $client > 0 && (int) ( $row['client_id'] ?? 0 ) > 0 && (int) $row['client_id'] !== $client ) {
					throw ActionError::validation( __( 'Some of that time is another client’s, so it cannot go on this invoice.', 'cliezoo' ) );
				}
				$rows[] = $row;
			}
		} else {
			$rows = $this->unbilled( $actor, $in );
		}

		// Money in one currency does not go on a bill in another, and
		// quietly dropping the ones that do not match would bill less than
		// the studio worked.
		$currency = (string) ( $invoice['currency'] ?? '' );
		foreach ( $rows as $row ) {
			if ( '' !== (string) $row['currency'] && (string) $row['currency'] !== $currency ) {
				throw ActionError::validation(
					__( 'Some of that time is in a different currency from this invoice, so it cannot go on it.', 'cliezoo' )
				);
			}
		}

		if ( ! $rows ) {
			throw ActionError::validation( __( 'There is no unbilled time to add.', 'cliezoo' ) );
		}

		$group = (string) ( $in['group'] ?? 'task' );
		$group = in_array( $group, self::GROUPS, true ) ? $group : 'task';
		$lines = $this->group( $rows, $group );

		$made = 0;
		foreach ( $lines as $line ) {
			$created = $this->plugin->service( 'invoice_lines' )->create(
				$actor,
				array(
					'invoice'     => $uid,
					'title'       => $line['title'],
					'description' => $line['description'],
					// Hours, to two places, because that is how an hour is
					// written on a bill. The amount is still worked out
					// from the minutes, so nothing is lost to the rounding.
					'quantity'    => round( $line['minutes'] / 60, 2 ),
					// The list's own key, now there is a list of units; a
					// studio that took "hours" off it bills with no unit.
					'unit'        => $this->plugin->get( \Cliezoo\Platform\Taxonomies\Taxonomies::class )->has( 'unit_of_measure', 'hours' ) ? 'hours' : '',
					'currency'    => $currency,
					'rate'        => $line['rate'],
				)
			);
			++$made;

			$id = (int) $this->plugin->service( 'invoice_lines' )->repository()->find_by_uid(
				(string) $created['uid']
			)['id'];
			foreach ( $line['entries'] as $entry ) {
				$this->plugin->service( 'time_entries' )->repository()->update(
					(int) $entry['id'],
					array(
						'invoice_line_id' => $id,
						'status'          => 'invoiced',
					)
				);
			}
		}

		// The invoice adds itself up again, because it has new lines.
		$this->plugin->get( \Cliezoo\Platform\Invoices\Invoices::class )->recount( (int) $invoice['id'] );
		$this->plugin->get( \Cliezoo\Platform\Invoices\Invoices::class )->billed_for_work( (int) $invoice['id'] );

		return array(
			'lines'   => $made,
			'entries' => count( $rows ),
			'minutes' => array_sum( array_column( $rows, 'minutes' ) ),
		);
	}

	/**
	 * One named entry, checked the way the waiting list checks them.
	 *
	 * Picking entries by hand picks from what is waiting, and the checks
	 * that decide what is waiting have to hold here too. An entry already
	 * on a line would otherwise be billed a second time and quietly taken
	 * off the first invoice — which is the exact mistake this whole feature
	 * exists to prevent, arrived at from the other direction.
	 *
	 * @param Actor  $actor Who is billing it.
	 * @param string $uid   The entry.
	 * @return array<string, mixed>
	 * @throws ActionError When the entry cannot be billed.
	 */
	private function one_to_bill( Actor $actor, string $uid ): array {
		$row = $this->plugin->service( 'time_entries' )->load( $actor, $uid, Policy::UPDATE );
		if ( ! empty( $row['invoice_line_id'] ) ) {
			throw ActionError::validation(
				__( 'Some of that time is already on an invoice, so it cannot be billed again.', 'cliezoo' )
			);
		}
		if ( empty( $row['billable'] ) ) {
			throw ActionError::validation(
				__( 'Some of that time is not billable, so it cannot go on an invoice.', 'cliezoo' )
			);
		}
		if ( 'rejected' === (string) ( $row['status'] ?? '' ) ) {
			throw ActionError::validation(
				__( 'Some of that time was sent back to be changed, so it cannot go on an invoice yet.', 'cliezoo' )
			);
		}
		if ( empty( $row['ended_at'] ) && (int) $row['minutes'] <= 0 ) {
			throw ActionError::validation(
				__( 'A timer that is still running cannot be billed until it is stopped.', 'cliezoo' )
			);
		}
		return $row;
	}

	/**
	 * Gathers entries into the lines they will become.
	 *
	 * Entries at different rates never share a line, whatever the
	 * grouping: one line can carry one rate, and averaging two of them
	 * would bill an hour nobody agreed to.
	 *
	 * @param array<int, array<string, mixed>> $rows  The entries.
	 * @param string                           $group How to group them.
	 * @return array<int, array<string, mixed>>
	 */
	private function group( array $rows, string $group ): array {
		$lines = array();
		foreach ( $rows as $row ) {
			$key = $this->key_for( (array) $row, $group ) . '|' . (int) $row['rate'];
			if ( ! isset( $lines[ $key ] ) ) {
				$lines[ $key ] = array(
					'title'       => $this->title_for( (array) $row, $group ),
					'description' => '',
					'minutes'     => 0,
					'rate'        => (int) $row['rate'],
					'entries'     => array(),
				);
			}
			$lines[ $key ]['minutes']  += (int) $row['minutes'];
			$lines[ $key ]['entries'][] = (array) $row;
		}

		// One line per entry is a choice a client's finance department
		// sometimes makes for you, and then the notes are the point.
		foreach ( $lines as $key => $line ) {
			if ( 'date' === $group && 1 === count( $line['entries'] ) ) {
				$lines[ $key ]['description'] = (string) ( $line['entries'][0]['title'] ?? '' );
			}
		}

		return array_values( $lines );
	}

	/**
	 * What decides which line an entry joins.
	 *
	 * @param array<string, mixed> $row   The entry.
	 * @param string               $group How to group.
	 * @return string
	 */
	private function key_for( array $row, string $group ): string {
		switch ( $group ) {
			case 'member':
				return 'm' . (int) $row['member_id'];
			case 'service':
				return 's' . (int) $row['service_id'];
			case 'date':
				return 'd' . (string) $row['spent_on'];
			case 'one':
				return 'all';
			default:
				return 't' . (int) $row['task_id'];
		}
	}

	/**
	 * What the line is called.
	 *
	 * @param array<string, mixed> $row   The entry.
	 * @param string               $group How to group.
	 * @return string
	 */
	private function title_for( array $row, string $group ): string {
		switch ( $group ) {
			case 'member':
				return $this->name_of( 'members', (int) $row['member_id'], __( 'Time', 'cliezoo' ) );
			case 'service':
				return $this->name_of( 'products', (int) $row['service_id'], __( 'Time', 'cliezoo' ) );
			case 'date':
				return (string) $row['spent_on'];
			case 'one':
				return __( 'Time', 'cliezoo' );
			default:
				$task = $this->name_of( 'tasks', (int) $row['task_id'], '' );
				if ( '' !== $task ) {
					return $task;
				}
				// A timer started from the top bar or a project has no
				// title, and an empty one is still a string: it named the
				// line nothing, and a line with no name is refused, so time
				// tracked the quickest way could not be billed at all.
				$title = trim( (string) ( $row['title'] ?? '' ) );
				return '' !== $title
					? $title
					: $this->name_of( 'projects', (int) ( $row['project_id'] ?? 0 ), __( 'Time', 'cliezoo' ) );
		}
	}

	/**
	 * A record's name, or a fallback.
	 *
	 * @param string $entity   Entity name.
	 * @param int    $id       Row id.
	 * @param string $fallback What to say when there is none.
	 * @return string
	 */
	private function name_of( string $entity, int $id, string $fallback ): string {
		if ( $id <= 0 || ! $this->plugin->entities()->has( $entity ) ) {
			return $fallback;
		}
		$row = $this->plugin->service( $entity )->repository()->find( $id );
		if ( ! $row ) {
			return $fallback;
		}
		return (string) ( $row['title'] ?? $row['name'] ?? $fallback );
	}

	/**
	 * Takes time back off an invoice line, so it can be billed again.
	 *
	 * @param int $line The invoice line's row id.
	 * @return int How many entries were freed.
	 */
	public function release( int $line ): int {
		$rows = $this->plugin->service( 'time_entries' )->repository()->where(
			array( 'invoice_line_id' => $line ),
			'id',
			500
		);
		foreach ( $rows as $row ) {
			$this->plugin->service( 'time_entries' )->repository()->update(
				(int) $row['id'],
				array(
					'invoice_line_id' => null,
					// Back to what it was: approved if somebody approved it,
					// else a draft, not approved (and shown to the client)
					// by having been billed once.
					'status'          => empty( $row['approved_at'] ) ? 'draft' : 'approved',
				)
			);
		}
		return count( $rows );
	}
}
