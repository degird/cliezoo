<?php
/**
 * The reports Free ships, and the queries behind them.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Reports;

use Cliezoo\Core\Data\ListQuery;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\CustomFields\CustomFields;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thirteen questions a studio actually asks.
 *
 * Every one is answered by the database rather than by walking rows in
 * PHP, because a studio with three years of history has a hundred thousand
 * of them and a report that loads them all is a report that stops working
 * in year two.
 *
 * The one both competitors leave out is invoiced against collected. What
 * was billed and what arrived are different numbers, and the gap between
 * them is the thing that closes a studio — not a bad month, but a good
 * month nobody paid for.
 */
final class Library {

	/**
	 * How many rows a grouped report reads at most: a bound on memory, not
	 * the screen's cut. The screen shows the first Reports::SHOWN of them
	 * (Reports::run); the totals are added up from all of them, and the
	 * file has all of them. Cut here at 200, as it was, a studio with more
	 * clients than that had a total that left the rest out and a CSV that
	 * stopped at 200 without a word.
	 */
	private const ROWS = 20000;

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
	 * An entity's table.
	 *
	 * @param string $entity Entity name.
	 * @return string
	 */
	private function table( string $entity ): string {
		return $this->plugin->entities()->get( $entity )->table();
	}

	/**
	 * The days a report is about, as its queries take them: whether any were
	 * given (1 or 0), the first and the last. A side nobody gave is before,
	 * or after, every day there is.
	 *
	 * @param array{from: string, to: string, label: string} $range  The stretch.
	 * @param bool                                           $moment Whether the column is a time rather than a day.
	 * @return array{0: int, 1: string, 2: string}
	 */
	private function days( array $range, bool $moment = false ): array {
		$from = (string) $range['from'];
		$to   = (string) $range['to'];
		// A moment (sent_at, completed_at, created_at) is kept in UTC and the
		// range is the studio's days, so its bounds are those days in UTC.
		// Compared with the bare dates, a quote sent on the last day was left
		// out, and DATE() of a UTC time put a task finished in the evening
		// west of Greenwich on the next day (E-0045, E-0067).
		return array(
			'' !== $from || '' !== $to ? 1 : 0,
			'' === $from ? '1000-01-01' : ( $moment ? get_gmt_from_date( substr( $from, 0, 10 ) . ' 00:00:00' ) : $from ),
			'' === $to ? '9999-12-31' : ( $moment ? get_gmt_from_date( substr( $to, 0, 10 ) . ' 23:59:59' ) : $to ),
		);
	}

	/**
	 * The currency being read, as the queries take it: its code, or '' when
	 * none was asked for, and whether it is the workspace's own (1 or 0).
	 *
	 * Pounds and euros do not add up, and there is no rate here to make them:
	 * a report is read one currency at a time. A record with no currency of
	 * its own is in the workspace's. Every money report added them together
	 * and labelled the sum in the workspace's currency.
	 *
	 * @param array<string, mixed> $in The report's input.
	 * @return array{0: string, 1: int}
	 */
	private function money( array $in ): array {
		$want = strtoupper( (string) ( $in['currency'] ?? '' ) );
		$home = strtoupper( (string) $this->plugin->settings()->get( 'workspace', 'currency', 'USD' ) );
		return array( $want, $want === $home ? 1 : 0 );
	}


	/**
	 * The studio's own fields on a client, as ways to group what it was
	 * invoiced: by sector, by tier, by whatever the studio keeps.
	 *
	 * @return array<string, string> "custom.<key>" => what it is called.
	 */
	private function client_fields(): array {
		if ( ! $this->plugin->container()->has( CustomFields::class ) ) {
			return array();
		}
		$out = array();
		foreach ( $this->plugin->get( CustomFields::class )->definitions( 'clients' ) as $key => $definition ) {
			// A field kept for one record is not a way to group them all.
			if ( '' !== (string) ( $definition['scope_type'] ?? '' ) && 'global' !== (string) $definition['scope_type'] ) {
				continue;
			}
			$out[ 'custom.' . $key ] = sprintf(
				/* translators: %s: one of the studio's own client fields. */
				__( 'Client’s %s', 'cliezoo' ),
				(string) $definition['label']
			);
		}
		return $out;
	}

	/**
	 * Every report Free ships.
	 *
	 * @return array<int, Report>
	 */
	public function all(): array {
		return array(
			new Report(
				array(
					'key'     => 'lead-sources',
					'group'   => __( 'Sales', 'cliezoo' ),
					'label'   => __( 'Where the work comes from', 'cliezoo' ),
					'about'   => __( 'How many enquiries each source brought in, how many of them became clients, and what those clients have been invoiced. A source that brings ten leads and no work is a source to stop paying for.', 'cliezoo' ),
					'module'  => 'leads',
					'money'   => true,
					'columns' => array(
						array(
							'key'   => 'name',
							'label' => __( 'Where from', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'leads',
							'label' => __( 'Leads', 'cliezoo' ),
							'type'  => 'number',
						),
						array(
							'key'   => 'won',
							'label' => __( 'Became clients', 'cliezoo' ),
							'type'  => 'number',
						),
						array(
							'key'   => 'rate',
							'label' => __( 'Of those, won', 'cliezoo' ),
							'type'  => 'percent',
						),
						array(
							'key'   => 'invoiced',
							'label' => __( 'Invoiced since', 'cliezoo' ),
							'type'  => 'money',
						),
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->lead_sources( $in ),
				)
			),
			new Report(
				array(
					'key'     => 'sales-performance',
					'group'   => __( 'Sales', 'cliezoo' ),
					'label'   => __( 'How the selling is going', 'cliezoo' ),
					'about'   => __( 'Per person: how many deals they decided, how many they won, what those came to, and how long a deal took from opening to closing. The win rate is against the deals that were actually decided, because counting the open ones would flatter everybody.', 'cliezoo' ),
					'module'  => 'deals',
					'money'   => true,
					'columns' => array(
						array(
							'key'   => 'name',
							'label' => __( 'Who', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'decided',
							'label' => __( 'Decided', 'cliezoo' ),
							'type'  => 'number',
						),
						array(
							'key'   => 'won',
							'label' => __( 'Won', 'cliezoo' ),
							'type'  => 'number',
						),
						array(
							'key'   => 'rate',
							'label' => __( 'Win rate', 'cliezoo' ),
							'type'  => 'percent',
						),
						array(
							'key'   => 'value',
							'label' => __( 'Won value', 'cliezoo' ),
							'type'  => 'money',
						),
						array(
							'key'   => 'days',
							'label' => __( 'Days to decide', 'cliezoo' ),
							'type'  => 'number',
						),
						array(
							'key'   => 'open',
							'label' => __( 'Open now', 'cliezoo' ),
							'type'  => 'number',
						),
						array(
							'key'   => 'velocity',
							'label' => __( 'Likely in 30 days', 'cliezoo' ),
							'type'  => 'money',
						),
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->sales_performance( $in ),
				)
			),
			new Report(
				array(
					'key'     => 'lost-reasons',
					'group'   => __( 'Sales', 'cliezoo' ),
					'label'   => __( 'Why work was lost', 'cliezoo' ),
					'about'   => __( 'Every reason given for a lost deal, with who it went to and what it was worth. The report that says whether a studio is losing on price or on something it could fix.', 'cliezoo' ),
					'module'  => 'deals',
					'money'   => true,
					'columns' => array(
						array(
							'key'   => 'name',
							'label' => __( 'Why', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'competitor',
							'label' => __( 'Lost to', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'deals',
							'label' => __( 'Deals', 'cliezoo' ),
							'type'  => 'number',
						),
						array(
							'key'   => 'value',
							'label' => __( 'What they were worth', 'cliezoo' ),
							'type'  => 'money',
						),
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->lost_reasons( $in ),
				)
			),
			new Report(
				array(
					'key'     => 'pipeline-by-stage',
					'group'   => __( 'Sales', 'cliezoo' ),
					'label'   => __( 'What is in the pipeline', 'cliezoo' ),
					'about'   => __( 'Every open deal by the stage it sits in, with what it is worth and what it is likely to be worth. Per currency, because pounds and euros do not add up.', 'cliezoo' ),
					'module'  => 'deals',
					'money'   => true,
					'columns' => array(
						array(
							'key'   => 'name',
							'label' => __( 'Stage', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'deals',
							'label' => __( 'Deals', 'cliezoo' ),
							'type'  => 'number',
						),
						array(
							'key'   => 'value',
							'label' => __( 'Worth', 'cliezoo' ),
							'type'  => 'money',
						),
						array(
							'key'   => 'expected',
							'label' => __( 'Likely', 'cliezoo' ),
							'type'  => 'money',
						),
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->pipeline_by_stage( $in ),
				)
			),
			new Report(
				array(
					'key'     => 'quote-conversion',
					'group'   => __( 'Sales', 'cliezoo' ),
					'label'   => __( 'How many quotes turn into work', 'cliezoo' ),
					'about'   => __( 'Per kind of document: how many were sent, how many were answered, and how many of those were accepted. The rate is against the ones that were answered, because a quote nobody replied to has not been turned down.', 'cliezoo' ),
					'module'  => 'documents',
					'money'   => true,
					'columns' => array(
						array(
							'key'   => 'name',
							'label' => __( 'Kind', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'sent',
							'label' => __( 'Sent', 'cliezoo' ),
							'type'  => 'number',
						),
						array(
							'key'   => 'answered',
							'label' => __( 'Answered', 'cliezoo' ),
							'type'  => 'number',
						),
						array(
							'key'   => 'accepted',
							'label' => __( 'Accepted', 'cliezoo' ),
							'type'  => 'number',
						),
						array(
							'key'   => 'rate',
							'label' => __( 'Of those, won', 'cliezoo' ),
							'type'  => 'percent',
						),
						array(
							'key'   => 'value',
							'label' => __( 'Accepted value', 'cliezoo' ),
							'type'  => 'money',
						),
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->quote_conversion( $in ),
				)
			),
			new Report(
				array(
					'key'     => 'milestone-status',
					'group'   => __( 'Work', 'cliezoo' ),
					'label'   => __( 'Where the milestones stand', 'cliezoo' ),
					'about'   => __( 'Milestones by their state, and how many of each are past the day they were due. A milestone that slipped quietly is a conversation with a client that has not happened yet.', 'cliezoo' ),
					'module'  => 'milestones',
					'columns' => array(
						array(
							'key'   => 'name',
							'label' => __( 'State', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'milestones',
							'label' => __( 'Milestones', 'cliezoo' ),
							'type'  => 'number',
						),
						array(
							'key'   => 'late',
							'label' => __( 'Past their day', 'cliezoo' ),
							'type'  => 'number',
						),
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->milestone_status( $in ),
				)
			),
			new Report(
				array(
					'key'     => 'invoiced-vs-collected',
					'group'   => __( 'Money', 'cliezoo' ),
					'label'   => __( 'Invoiced against collected', 'cliezoo' ),
					'about'   => __( 'What was billed, what arrived, and the gap — which is the number that closes studios.', 'cliezoo' ),
					'module'  => 'invoices',
					'money'   => true,
					'columns' => array(
						array(
							'key'   => 'month',
							'label' => __( 'Month', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'invoiced',
							'label' => __( 'Invoiced', 'cliezoo' ),
							'type'  => 'money',
						),
						array(
							'key'   => 'collected',
							'label' => __( 'Collected', 'cliezoo' ),
							'type'  => 'money',
						),
						array(
							'key'   => 'outstanding',
							'label' => __( 'Still owed', 'cliezoo' ),
							'type'  => 'money',
						),
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->invoiced_vs_collected( $in ),
				)
			),
			new Report(
				array(
					'key'     => 'revenue-per-client',
					'group'   => __( 'Money', 'cliezoo' ),
					'label'   => __( 'Revenue per client', 'cliezoo' ),
					'about'   => __( 'Who the money comes from, and how much of it has actually arrived.', 'cliezoo' ),
					'module'  => 'invoices',
					'money'   => true,
					'columns' => array(
						array(
							'key'   => 'client',
							'label' => __( 'Client', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'invoiced',
							'label' => __( 'Invoiced', 'cliezoo' ),
							'type'  => 'money',
						),
						array(
							'key'   => 'collected',
							'label' => __( 'Collected', 'cliezoo' ),
							'type'  => 'money',
						),
						array(
							'key'   => 'invoices',
							'label' => __( 'Invoices', 'cliezoo' ),
							'type'  => 'number',
						),
					),
					'drill'   => array(
						'entity' => 'invoices',
						'field'  => 'client_id',
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->revenue_per_client( $in ),
				)
			),
			new Report(
				array(
					'key'     => 'revenue-by',
					'group'   => __( 'Money', 'cliezoo' ),
					'label'   => __( 'Where the money came from', 'cliezoo' ),
					'about'   => __( 'What was invoiced, by service, by project or by month. Invoiced rather than collected: a client who paid half of a four-line invoice did not say which half.', 'cliezoo' ),
					'money'   => true,
					// By service where there is a catalogue to say which (Cliezoo
					// Pro's products); by project otherwise.
					'groups'  => ( $this->plugin->entities()->has( 'products' ) ? array( 'service' => __( 'Service', 'cliezoo' ) ) : array() ) + array(
						'project' => __( 'Project', 'cliezoo' ),
						'month'   => __( 'Month', 'cliezoo' ),
					) + $this->client_fields(),
					'columns' => array(
						array(
							'key'   => 'name',
							'label' => __( 'What', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'invoiced',
							'label' => __( 'Invoiced', 'cliezoo' ),
							'type'  => 'money',
						),
						array(
							'key'   => 'items',
							'label' => __( 'Lines', 'cliezoo' ),
							'type'  => 'number',
						),
					),
					// A project's row lists its invoices; a service's row is
					// the catalogue item itself (E-0086).
					'drill'   => array(
						'by' => array(
							'project' => array(
								'entity' => 'invoices',
								'field'  => 'project_id',
							),
							'service' => array(
								'entity' => 'products',
								'record' => true,
							),
						),
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->revenue_by( $in ),
				)
			),
			new Report(
				array(
					'key'     => 'ar-aging',
					// As things stand now, whatever the range (E-0083).
					'ranged'  => false,
					'group'   => __( 'Money', 'cliezoo' ),
					'label'   => __( 'How old the debt is', 'cliezoo' ),
					'about'   => __( 'What is owed, by how long it has been owed. The report a studio reads before it chases anybody.', 'cliezoo' ),
					'module'  => 'invoices',
					'money'   => true,
					'columns' => array(
						array(
							'key'   => 'band',
							'label' => __( 'How long', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'amount',
							'label' => __( 'Owed', 'cliezoo' ),
							'type'  => 'money',
						),
						array(
							'key'   => 'invoices',
							'label' => __( 'Invoices', 'cliezoo' ),
							'type'  => 'number',
						),
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->ar_aging( $in ),
				)
			),
			new Report(
				array(
					'key'     => 'outstanding-overdue',
					// As things stand now, whatever the range (E-0083).
					'ranged'  => false,
					'group'   => __( 'Money', 'cliezoo' ),
					'label'   => __( 'Outstanding and overdue', 'cliezoo' ),
					'about'   => __( 'Every invoice with something still owing, oldest first.', 'cliezoo' ),
					'module'  => 'invoices',
					'money'   => true,
					'columns' => array(
						array(
							'key'   => 'number',
							'label' => __( 'Invoice', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'client',
							'label' => __( 'Client', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'due_date',
							'label' => __( 'Due', 'cliezoo' ),
							'type'  => 'date',
						),
						array(
							'key'   => 'days',
							'label' => __( 'Days late', 'cliezoo' ),
							'type'  => 'number',
						),
						array(
							'key'   => 'amount',
							'label' => __( 'Owed', 'cliezoo' ),
							'type'  => 'money',
						),
					),
					// Each row is an invoice, and opens it (E-0086).
					'drill'   => array(
						'entity' => 'invoices',
						'record' => true,
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->outstanding( $in ),
				)
			),
			new Report(
				array(
					'key'     => 'payments-by-method',
					'group'   => __( 'Money', 'cliezoo' ),
					'label'   => __( 'How people paid', 'cliezoo' ),
					'about'   => __( 'What arrived by each method, and what the processors kept.', 'cliezoo' ),
					'module'  => 'payments',
					'money'   => true,
					'columns' => array(
						array(
							'key'   => 'method',
							'label' => __( 'How', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'amount',
							'label' => __( 'Arrived', 'cliezoo' ),
							'type'  => 'money',
						),
						array(
							'key'   => 'fee',
							'label' => __( 'Kept by them', 'cliezoo' ),
							'type'  => 'money',
						),
						array(
							'key'   => 'net',
							'label' => __( 'Reached the bank', 'cliezoo' ),
							'type'  => 'money',
						),
						array(
							'key'   => 'payments',
							'label' => __( 'Payments', 'cliezoo' ),
							'type'  => 'number',
						),
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->payments_by_method( $in ),
				)
			),
			new Report(
				array(
					'key'     => 'credit-notes-refunds',
					'group'   => __( 'Money', 'cliezoo' ),
					'label'   => __( 'Credit notes and refunds', 'cliezoo' ),
					'about'   => __( 'Money owed back: what is still open, what was used, and what was paid out.', 'cliezoo' ),
					'module'  => 'payments',
					'money'   => true,
					'columns' => array(
						array(
							'key'   => 'status',
							'label' => __( 'Status', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'amount',
							'label' => __( 'Amount', 'cliezoo' ),
							'type'  => 'money',
						),
						array(
							'key'   => 'remaining',
							'label' => __( 'Left', 'cliezoo' ),
							'type'  => 'money',
						),
						array(
							'key'   => 'notes',
							'label' => __( 'Credit notes', 'cliezoo' ),
							'type'  => 'number',
						),
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->credit_notes( $in ),
				)
			),
			new Report(
				array(
					'key'     => 'tax-collected',
					'group'   => __( 'Money', 'cliezoo' ),
					'label'   => __( 'Tax collected', 'cliezoo' ),
					'about'   => __( 'What was charged as tax, by month. The figures a return is written from.', 'cliezoo' ),
					'module'  => 'invoices',
					'money'   => true,
					'columns' => array(
						array(
							'key'   => 'month',
							'label' => __( 'Month', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'net',
							'label' => __( 'Before tax', 'cliezoo' ),
							'type'  => 'money',
						),
						array(
							'key'   => 'tax',
							'label' => __( 'Tax', 'cliezoo' ),
							'type'  => 'money',
						),
						array(
							'key'   => 'total',
							'label' => __( 'Total', 'cliezoo' ),
							'type'  => 'money',
						),
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->tax_collected( $in ),
				)
			),
			new Report(
				array(
					'key'     => 'hours-breakdown',
					'group'   => __( 'Time', 'cliezoo' ),
					'label'   => __( 'Where the hours went', 'cliezoo' ),
					'about'   => __( 'Hours by client, project, person or task, and what they were worth.', 'cliezoo' ),
					'module'  => 'time',
					'columns' => array(
						array(
							'key'   => 'name',
							'label' => __( 'What', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'minutes',
							'label' => __( 'Time', 'cliezoo' ),
							'type'  => 'duration',
						),
						array(
							'key'   => 'amount',
							'label' => __( 'Worth', 'cliezoo' ),
							'type'  => 'money',
						),
					),
					'groups'  => array(
						'project' => __( 'Project', 'cliezoo' ),
						'client'  => __( 'Client', 'cliezoo' ),
						'member'  => __( 'Person', 'cliezoo' ),
						'task'    => __( 'Task', 'cliezoo' ),
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->hours( $in ),
				)
			),
			new Report(
				array(
					'key'     => 'billable-vs-nonbillable',
					'group'   => __( 'Time', 'cliezoo' ),
					'label'   => __( 'Billable against not', 'cliezoo' ),
					'about'   => __( 'How much of the week somebody is paying for. The number a studio runs on.', 'cliezoo' ),
					'module'  => 'time',
					'columns' => array(
						array(
							'key'   => 'name',
							'label' => __( 'Who', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'billable',
							'label' => __( 'Billable', 'cliezoo' ),
							'type'  => 'duration',
						),
						array(
							'key'   => 'other',
							'label' => __( 'Everything else', 'cliezoo' ),
							'type'  => 'duration',
						),
						array(
							'key'   => 'share',
							'label' => __( 'Billable share', 'cliezoo' ),
							'type'  => 'percent',
						),
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->billable( $in ),
				)
			),
			new Report(
				array(
					'key'     => 'unbilled-work',
					// As things stand now, whatever the range (E-0083).
					'ranged'  => false,
					'group'   => __( 'Time', 'cliezoo' ),
					'label'   => __( 'Worked and not yet billed', 'cliezoo' ),
					'about'   => __( 'Time and costs a client owes for and has not been asked for. Usually the largest number in the workspace.', 'cliezoo' ),
					'module'  => 'time',
					'money'   => true,
					'columns' => array(
						array(
							'key'   => 'client',
							'label' => __( 'Client', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'minutes',
							'label' => __( 'Time', 'cliezoo' ),
							'type'  => 'duration',
						),
						array(
							'key'   => 'amount',
							'label' => __( 'Worth', 'cliezoo' ),
							'type'  => 'money',
						),
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->unbilled( $in ),
				)
			),
			new Report(
				array(
					'key'     => 'throughput',
					'group'   => __( 'Work', 'cliezoo' ),
					'label'   => __( 'Finished and late', 'cliezoo' ),
					'about'   => __( 'What each person finished, and what of theirs is past its day.', 'cliezoo' ),
					'module'  => 'boards',
					'columns' => array(
						array(
							'key'   => 'name',
							'label' => __( 'Who', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'done',
							'label' => __( 'Finished', 'cliezoo' ),
							'type'  => 'number',
						),
						array(
							'key'   => 'overdue',
							'label' => __( 'Late', 'cliezoo' ),
							'type'  => 'number',
						),
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->throughput( $in ),
				)
			),
			new Report(
				array(
					'key'     => 'project-health',
					// As things stand now, whatever the range (E-0083).
					'ranged'  => false,
					'group'   => __( 'Work', 'cliezoo' ),
					'label'   => __( 'How the projects are doing', 'cliezoo' ),
					'about'   => __( 'Hours against the hours agreed, per project, so a job going over says so before the invoice does.', 'cliezoo' ),
					'module'  => 'projects',
					'columns' => array(
						array(
							'key'   => 'project',
							'label' => __( 'Project', 'cliezoo' ),
							'type'  => 'text',
						),
						array(
							'key'   => 'budget',
							'label' => __( 'Agreed', 'cliezoo' ),
							'type'  => 'duration',
						),
						array(
							'key'   => 'spent',
							'label' => __( 'Spent', 'cliezoo' ),
							'type'  => 'duration',
						),
						array(
							'key'   => 'share',
							'label' => __( 'Used', 'cliezoo' ),
							'type'  => 'percent',
						),
					),
					'run'     => fn( Actor $actor, array $in ): array => $this->project_health( $in ),
				)
			),
		);
	}

	/**
	 * Which sources bring work, and which only bring enquiries.
	 *
	 * @param array<string, mixed> $in The range.
	 * @return array<string, mixed>
	 */
	private function lead_sources( array $in ): array {
		global $wpdb;
		$leads                      = $this->table( 'leads' );
		list( $ranged, $from, $to ) = $this->days( $in['range'], true );
		list( $want, $home )        = $this->money( $in );

		// The money is what the client the lead became has been invoiced —
		// not the budget the lead mentioned. A budget is what somebody said
		// on the phone, and a report that treats it as revenue is a report
		// that lies in the studio's favour.
		//
		// A client's invoices are credited once, to the first lead that became
		// it: two leads of one client (after a merge, say) added its billing in
		// twice (F-0096).
		//
		// Grouped by the expression rather than by the alias: a lead has a
		// column called `name` of its own, and "GROUP BY name" binds to that
		// first — which quietly gave one row per person instead of one row per
		// source.
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				"SELECT COALESCE(NULLIF(l.source, ''), 'unknown') AS name, COUNT(*) AS leads,"
				. ' SUM(CASE WHEN l.client_id IS NOT NULL THEN 1 ELSE 0 END) AS won,'
				. ' COALESCE(SUM(CASE WHEN l.client_id IS NOT NULL AND l.id = (SELECT MIN(l2.id) FROM %i l2 WHERE l2.client_id = l.client_id AND l2.deleted_at IS NULL) THEN ('
				. ' SELECT COALESCE(SUM(i.total),0) FROM %i i WHERE i.client_id = l.client_id AND i.deleted_at IS NULL'
				. " AND i.finalized_at IS NOT NULL AND i.status NOT IN ('void','uncollectible') AND ( %s = '' OR i.currency = %s OR ( %d = 1 AND COALESCE(i.currency, '') = '' ) )"
				. ' ) ELSE 0 END), 0) AS invoiced'
				. ' FROM %i l WHERE l.deleted_at IS NULL AND ( %d = 0 OR l.created_at BETWEEN %s AND %s )'
				. " GROUP BY COALESCE(NULLIF(l.source, ''), 'unknown') ORDER BY leads DESC LIMIT %d",
				$leads,
				$this->table( 'invoices' ),
				$want,
				$want,
				$home,
				$leads,
				$ranged,
				$from,
				$to,
				self::ROWS
			),
			ARRAY_A
		);

		$out = array();
		foreach ( $rows as $row ) {
			$count = (int) $row['leads'];
			$out[] = array(
				'name'     => (string) $row['name'],
				'leads'    => $count,
				'won'      => (int) $row['won'],
				// Rounded to whole per cent: "17.3% of nine leads" is a
				// number pretending to know more than it does.
				'rate'     => $count > 0 ? (int) round( (int) $row['won'] / $count * 100 ) : 0,
				'invoiced' => (int) $row['invoiced'],
			);
		}

		return array( 'rows' => $out );
	}

	/**
	 * Every open deal by the stage it sits in.
	 *
	 * Open only: a pipeline report that counts what has already been won or lost
	 * is a history, and what somebody reads this for is what is still to play
	 * for.
	 *
	 * @param array<string, mixed> $in The range.
	 * @return array<string, mixed>
	 */
	private function pipeline_by_stage( array $in ): array {
		global $wpdb;
		list( $want, $home ) = $this->money( $in );
		// Not by when a deal was made: open last month and open now is in
		// the pipeline now, and the default stretch of days left it out.
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				"SELECT COALESCE(NULLIF(s.name, ''), 'no stage') AS name, COUNT(*) AS deals,"
				. ' COALESCE(SUM(d.value), 0) AS value, COALESCE(SUM(d.expected_value), 0) AS expected'
				. ' FROM %i d LEFT JOIN %i s ON s.id = d.stage_id'
				. " WHERE d.deleted_at IS NULL AND d.status = 'open' AND ( %s = '' OR d.currency = %s OR ( %d = 1 AND COALESCE(d.currency, '') = '' ) )"
				. " GROUP BY COALESCE(NULLIF(s.name, ''), 'no stage'), s.position ORDER BY s.position ASC LIMIT %d",
				$this->table( 'deals' ),
				$this->table( 'pipeline_stages' ),
				$want,
				$want,
				$home,
				self::ROWS
			),
			ARRAY_A
		);

		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'name'     => (string) $row['name'],
				'deals'    => (int) $row['deals'],
				'value'    => (int) $row['value'],
				'expected' => (int) $row['expected'],
			);
		}

		return array( 'rows' => $out );
	}

	/**
	 * How many quotes and proposals turn into work.
	 *
	 * The rate is against the documents that were answered rather than the ones
	 * that were sent. A quote nobody replied to has not been turned down, and
	 * counting it as a loss makes a studio look worse the more it quotes.
	 *
	 * @param array<string, mixed> $in The range.
	 * @return array<string, mixed>
	 */
	private function quote_conversion( array $in ): array {
		global $wpdb;
		list( $ranged, $from, $to ) = $this->days( $in['range'], true );
		list( $want, $home )        = $this->money( $in );
		// Every quote counts towards the rate; only the value is added up,
		// and only in the currency being read.
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				'SELECT d.kind AS name, COUNT(*) AS sent,'
				. ' SUM(CASE WHEN d.accepted_at IS NOT NULL OR d.declined_at IS NOT NULL THEN 1 ELSE 0 END) AS answered,'
				. ' SUM(CASE WHEN d.accepted_at IS NOT NULL THEN 1 ELSE 0 END) AS accepted,'
				. " COALESCE(SUM(CASE WHEN d.accepted_at IS NOT NULL AND ( %s = '' OR d.currency = %s OR ( %d = 1 AND COALESCE(d.currency, '') = '' ) ) THEN d.value ELSE 0 END), 0) AS value"
				. ' FROM %i d WHERE d.deleted_at IS NULL AND d.sent_at IS NOT NULL AND ( %d = 0 OR d.sent_at BETWEEN %s AND %s )'
				. ' GROUP BY d.kind ORDER BY sent DESC LIMIT %d',
				$want,
				$want,
				$home,
				$this->table( 'documents' ),
				$ranged,
				$from,
				$to,
				self::ROWS
			),
			ARRAY_A
		);

		$out = array();
		foreach ( $rows as $row ) {
			$answered = (int) $row['answered'];
			$out[]    = array(
				'name'     => (string) $row['name'],
				'sent'     => (int) $row['sent'],
				'answered' => $answered,
				'accepted' => (int) $row['accepted'],
				'rate'     => $answered > 0 ? (int) round( (int) $row['accepted'] / $answered * 100 ) : 0,
				'value'    => (int) $row['value'],
			);
		}

		return array( 'rows' => $out );
	}

	/**
	 * Milestones by their state, and how many are late.
	 *
	 * @param array<string, mixed> $in The range.
	 * @return array<string, mixed>
	 */
	private function milestone_status( array $in ): array {
		global $wpdb;
		list( $ranged, $from, $to ) = $this->days( $in['range'] );

		// A milestone has no status column: closing one is a decision with a
		// name and a time on it, so the state is read off that stamp rather than
		// from a word somebody set separately and might not have. Late by the
		// studio's day, not the database's; and grouped by the state, not by
		// the milestone's own name, which a column of the same name would
		// otherwise be.
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				'SELECT CASE WHEN m.closed_at IS NOT NULL THEN %s ELSE %s END AS name, COUNT(*) AS milestones,'
				. ' SUM(CASE WHEN m.closed_at IS NULL AND m.due_date IS NOT NULL AND m.due_date < %s THEN 1 ELSE 0 END) AS late'
				. ' FROM %i m WHERE m.deleted_at IS NULL AND ( %d = 0 OR m.due_date BETWEEN %s AND %s )'
				. ' GROUP BY 1 ORDER BY milestones DESC LIMIT %d',
				__( 'Completed', 'cliezoo' ),
				__( 'Still open', 'cliezoo' ),
				current_time( 'Y-m-d' ),
				$this->table( 'milestones' ),
				$ranged,
				$from,
				$to,
				self::ROWS
			),
			ARRAY_A
		);

		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'name'       => (string) $row['name'],
				'milestones' => (int) $row['milestones'],
				'late'       => (int) $row['late'],
			);
		}

		return array( 'rows' => $out );
	}

	/**
	 * How the selling is going, per person.
	 *
	 * Counted over the deals that were decided, which is the only honest
	 * denominator: a win rate over every deal ever opened falls every time
	 * somebody writes a new one down, and rises by doing nothing at all.
	 *
	 * "Days to decide" is opening to closing, averaged. Not a forecast and not
	 * a target — it is how long this studio actually takes, which is the number
	 * somebody wants before promising a client a date.
	 *
	 * @param array<string, mixed> $in The range.
	 * @return array<string, mixed>
	 */
	private function sales_performance( array $in ): array {
		global $wpdb;
		$deals                      = $this->table( 'deals' );
		list( $ranged, $from, $to ) = $this->days( $in['range'] );
		list( $want, $home )        = $this->money( $in );
		// Counted in every currency — a win is a win — and added up only in
		// the one being read. By the person, not by their name: two people
		// called Priya are two rows, and were one.
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				"SELECT d.owner_id AS who, COALESCE(NULLIF(MAX(m.name), ''), 'unassigned') AS name, COUNT(*) AS decided,"
				. " SUM(CASE WHEN d.status = 'won' THEN 1 ELSE 0 END) AS won,"
				. " SUM(CASE WHEN d.status = 'won' AND ( %s = '' OR d.currency = %s OR ( %d = 1 AND COALESCE(d.currency, '') = '' ) ) THEN 1 ELSE 0 END) AS won_here,"
				. " COALESCE(SUM(CASE WHEN d.status = 'won' AND ( %s = '' OR d.currency = %s OR ( %d = 1 AND COALESCE(d.currency, '') = '' ) ) THEN d.value ELSE 0 END), 0) AS value,"
				. ' AVG(CASE WHEN d.closed_on IS NOT NULL THEN DATEDIFF(d.closed_on, DATE(d.created_at)) END) AS days'
				. ' FROM %i d LEFT JOIN %i m ON m.id = d.owner_id'
				. " WHERE d.deleted_at IS NULL AND d.status IN ('won','lost','abandoned') AND ( %d = 0 OR d.closed_on BETWEEN %s AND %s )"
				. ' GROUP BY d.owner_id ORDER BY value DESC LIMIT %d',
				$want,
				$want,
				$home,
				$want,
				$want,
				$home,
				$deals,
				$this->table( 'members' ),
				$ranged,
				$from,
				$to,
				self::ROWS
			),
			ARRAY_A
		);

		// What each person has open now, in this currency: the other half of
		// how fast money comes through their pipeline.
		$open = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				"SELECT d.owner_id AS who, COUNT(*) AS open FROM %i d WHERE d.deleted_at IS NULL AND d.status = 'open' AND ( %s = '' OR d.currency = %s OR ( %d = 1 AND COALESCE(d.currency, '') = '' ) )"
				. ' GROUP BY d.owner_id',
				$deals,
				$want,
				$want,
				$home
			),
			ARRAY_A
		);
		$open = array_column( $open, 'open', 'who' );

		$out = array();
		foreach ( $rows as $row ) {
			$decided = (int) $row['decided'];
			$won     = (int) $row['won'];
			$days    = null === $row['days'] ? 0 : (int) round( (float) $row['days'] );
			$many    = (int) ( $open[ (string) $row['who'] ] ?? 0 );
			// Sales velocity: open deals, times what a win is worth, times
			// how often a decided deal is won, over how long deciding takes —
			// what the pipeline is likely to bring in a day, shown as thirty.
			$average  = (int) $row['won_here'] > 0 ? (int) $row['value'] / (int) $row['won_here'] : 0;
			$velocity = $decided > 0 ? (int) round( $many * $average * ( $won / $decided ) / max( 1, $days ) * 30 ) : 0;
			$out[]    = array(
				'name'     => (string) $row['name'],
				'decided'  => $decided,
				'won'      => (int) $row['won'],
				// Whole per cent: "17.3% of nine deals" is a number pretending
				// to know more than it does.
				'rate'     => $decided > 0 ? (int) round( (int) $row['won'] / $decided * 100 ) : 0,
				'value'    => (int) $row['value'],
				// Whole days: half a day of "time to decide" is noise.
				'days'     => $days,
				'open'     => $many,
				'velocity' => $velocity,
			);
		}

		return array( 'rows' => $out );
	}

	/**
	 * Why work was lost, and to whom.
	 *
	 * A deal that went quiet is counted as well as one that said no, under its
	 * own heading: "we never heard back" is a different problem from "too
	 * expensive", and rolling the two together hides the one a studio can fix.
	 *
	 * @param array<string, mixed> $in The range.
	 * @return array<string, mixed>
	 */
	private function lost_reasons( array $in ): array {
		global $wpdb;
		list( $ranged, $from, $to ) = $this->days( $in['range'] );
		list( $want, $home )        = $this->money( $in );
		// Grouped by position: "name" here is the deal's own name to MySQL, not
		// the reason, so two deals lost for one reason were two rows.
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				"SELECT COALESCE(NULLIF(d.lost_reason, ''), CASE WHEN d.status = 'abandoned' THEN %s ELSE %s END) AS name,"
				. " COALESCE(NULLIF(d.competitor, ''), '') AS competitor, COUNT(*) AS deals,"
				. " COALESCE(SUM(CASE WHEN ( %s = '' OR d.currency = %s OR ( %d = 1 AND COALESCE(d.currency, '') = '' ) ) THEN d.value ELSE 0 END), 0) AS value"
				. " FROM %i d WHERE d.deleted_at IS NULL AND d.status IN ('lost','abandoned') AND ( %d = 0 OR d.closed_on BETWEEN %s AND %s )"
				. ' GROUP BY 1, 2 ORDER BY value DESC LIMIT %d',
				__( 'Went quiet', 'cliezoo' ),
				__( 'No reason given', 'cliezoo' ),
				$want,
				$want,
				$home,
				$this->table( 'deals' ),
				$ranged,
				$from,
				$to,
				self::ROWS
			),
			ARRAY_A
		);

		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'name'       => (string) $row['name'],
				'competitor' => (string) $row['competitor'],
				'deals'      => (int) $row['deals'],
				'value'      => (int) $row['value'],
			);
		}

		return array( 'rows' => $out );
	}

	/**
	 * What was billed against what arrived, by month.
	 *
	 * @param array<string, mixed> $in The range.
	 * @return array<string, mixed>
	 */
	private function invoiced_vs_collected( array $in ): array {
		global $wpdb;
		list( $ranged, $from, $to ) = $this->days( $in['range'] );
		list( $want, $home )        = $this->money( $in );
		$rows                       = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				"SELECT DATE_FORMAT(issue_date, '%%Y-%%m') AS month,"
				. ' COALESCE(SUM(total),0) AS invoiced, COALESCE(SUM(paid_total),0) AS collected, COALESCE(SUM(due_total),0) AS outstanding'
				. " FROM %i WHERE finalized_at IS NOT NULL AND deleted_at IS NULL AND status NOT IN ('void','uncollectible') AND ( %d = 0 OR issue_date BETWEEN %s AND %s ) AND ( %s = '' OR currency = %s OR ( %d = 1 AND COALESCE(currency, '') = '' ) )"
				. ' AND issue_date IS NOT NULL GROUP BY month ORDER BY month DESC LIMIT %d',
				$this->table( 'invoices' ),
				$ranged,
				$from,
				$to,
				$want,
				$want,
				$home,
				self::ROWS
			),
			ARRAY_A
		);
		return $this->answer( $rows, array( 'invoiced', 'collected', 'outstanding' ) );
	}

	/**
	 * Who the money comes from.
	 *
	 * @param array<string, mixed> $in The range.
	 * @return array<string, mixed>
	 */
	private function revenue_per_client( array $in ): array {
		global $wpdb;
		list( $ranged, $from, $to ) = $this->days( $in['range'] );
		list( $want, $home )        = $this->money( $in );
		// The client's own uid travels with the row, so a row can be
		// opened as the invoices behind it. Without it a report is a
		// dead end: the number is right and there is nowhere to go and
		// see what it is made of.
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				'SELECT COALESCE(c.name, %s) AS client, c.uid AS drill, COALESCE(SUM(i.total),0) AS invoiced,'
				. ' COALESCE(SUM(i.paid_total),0) AS collected, COUNT(*) AS invoices'
				. ' FROM %i i LEFT JOIN %i c ON c.id = i.client_id'
				. " WHERE i.finalized_at IS NOT NULL AND i.deleted_at IS NULL AND i.status NOT IN ('void','uncollectible') AND ( %d = 0 OR i.issue_date BETWEEN %s AND %s ) AND ( %s = '' OR i.currency = %s OR ( %d = 1 AND COALESCE(i.currency, '') = '' ) )"
				. ' GROUP BY i.client_id, c.name, c.uid ORDER BY invoiced DESC LIMIT %d',
				__( 'Nobody named', 'cliezoo' ),
				$this->table( 'invoices' ),
				$this->table( 'clients' ),
				$ranged,
				$from,
				$to,
				$want,
				$want,
				$home,
				self::ROWS
			),
			ARRAY_A
		);
		return $this->answer( $rows, array( 'invoiced', 'collected', 'invoices' ) );
	}

	/**
	 * What the money came from: which service, which project, which month.
	 *
	 * Invoiced rather than collected, and the report says so. Collected per
	 * service would mean deciding which lines of a part-paid invoice the
	 * money went against, and nobody agreed to that: a client who paid half
	 * of a four-line invoice did not say which half. Splitting it evenly, or
	 * top-down, or in line order, would all be a number this plugin made up.
	 *
	 * @param array<string, mixed> $in range and by.
	 * @return array<string, mixed>
	 */
	private function revenue_by( array $in ): array {
		$sold = $this->plugin->entities()->has( 'products' );
		$by   = (string) ( $in['by'] ?? ( $sold ? 'service' : 'project' ) );
		if ( 'service' === $by && ! $sold ) {
			$by = 'project';
		}
		global $wpdb;
		list( $ranged, $from, $to ) = $this->days( $in['range'] );
		list( $want, $home )        = $this->money( $in );
		$invoices                   = $this->table( 'invoices' );

		// Grouped by position: an invoice has a "name" of its own, and grouped by
		// that a month was a row for each invoice in it.
		if ( 'month' === $by ) {
			$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
				$wpdb->prepare(
					"SELECT DATE_FORMAT(i.issue_date, '%%Y-%%m') AS name,"
					. ' COALESCE(SUM(i.total),0) AS invoiced, COUNT(*) AS items FROM %i i'
					. " WHERE i.finalized_at IS NOT NULL AND i.deleted_at IS NULL AND i.status NOT IN ('void','uncollectible') AND ( %d = 0 OR i.issue_date BETWEEN %s AND %s ) AND ( %s = '' OR i.currency = %s OR ( %d = 1 AND COALESCE(i.currency, '') = '' ) )"
					. ' AND i.issue_date IS NOT NULL GROUP BY 1 ORDER BY name DESC LIMIT %d',
					$invoices,
					$ranged,
					$from,
					$to,
					$want,
					$want,
					$home,
					self::ROWS
				),
				ARRAY_A
			);
			return $this->answer( $rows, array( 'invoiced', 'items' ) );
		}

		if ( str_starts_with( $by, 'custom.' ) && isset( $this->client_fields()[ $by ] ) ) {
			$definition = $this->plugin->get( CustomFields::class )->definitions( 'clients' )[ substr( $by, 7 ) ];
			$rows       = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
				$wpdb->prepare(
					"SELECT COALESCE(NULLIF(v.value_text, ''), v.value_number, v.value_date, %s) AS name,"
					. ' COALESCE(SUM(i.total),0) AS invoiced, COUNT(*) AS items FROM %i i'
					. " LEFT JOIN %i v ON v.object_type = 'clients' AND v.object_id = i.client_id AND v.field_id = %d"
					. " WHERE i.finalized_at IS NOT NULL AND i.deleted_at IS NULL AND i.status NOT IN ('void','uncollectible') AND ( %d = 0 OR i.issue_date BETWEEN %s AND %s ) AND ( %s = '' OR i.currency = %s OR ( %d = 1 AND COALESCE(i.currency, '') = '' ) )"
					. ' GROUP BY 1 ORDER BY invoiced DESC LIMIT %d',
					__( 'Not said', 'cliezoo' ),
					$invoices,
					$this->table( 'custom_field_values' ),
					(int) $definition['id'],
					$ranged,
					$from,
					$to,
					$want,
					$want,
					$home,
					self::ROWS
				),
				ARRAY_A
			);
			return $this->answer( $rows, array( 'invoiced', 'items' ) );
		}

		if ( 'project' === $by ) {
			$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
				$wpdb->prepare(
					'SELECT COALESCE(p.name, %s) AS name, p.uid AS drill, COALESCE(SUM(i.total),0) AS invoiced, COUNT(*) AS items'
					. ' FROM %i i LEFT JOIN %i p ON p.id = i.project_id'
					. " WHERE i.finalized_at IS NOT NULL AND i.deleted_at IS NULL AND i.status NOT IN ('void','uncollectible') AND ( %d = 0 OR i.issue_date BETWEEN %s AND %s ) AND ( %s = '' OR i.currency = %s OR ( %d = 1 AND COALESCE(i.currency, '') = '' ) )"
					. ' GROUP BY i.project_id, p.name, p.uid ORDER BY invoiced DESC LIMIT %d',
					__( 'No project', 'cliezoo' ),
					$invoices,
					$this->table( 'projects' ),
					$ranged,
					$from,
					$to,
					$want,
					$want,
					$home,
					self::ROWS
				),
				ARRAY_A
			);
			return $this->answer( $rows, array( 'invoiced', 'items' ) );
		}

		// By service: the line is what knows which catalogue item it was,
		// so the sum is of lines rather than of invoices. A line typed out
		// by hand belongs to no catalogue item, and saying so is better
		// than quietly leaving that money out of the report.
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				'SELECT COALESCE(pr.name, %s) AS name, pr.uid AS drill, COALESCE(SUM(l.amount),0) AS invoiced, COUNT(*) AS items'
				. ' FROM %i l INNER JOIN %i i ON i.id = l.invoice_id LEFT JOIN %i pr ON pr.id = l.product_id'
				. " WHERE i.finalized_at IS NOT NULL AND i.deleted_at IS NULL AND i.status NOT IN ('void','uncollectible') AND ( %d = 0 OR i.issue_date BETWEEN %s AND %s ) AND ( %s = '' OR i.currency = %s OR ( %d = 1 AND COALESCE(i.currency, '') = '' ) )"
				. ' AND l.deleted_at IS NULL GROUP BY l.product_id, pr.name, pr.uid ORDER BY invoiced DESC LIMIT %d',
				__( 'Typed by hand', 'cliezoo' ),
				$this->table( 'invoice_lines' ),
				$invoices,
				$this->table( 'products' ),
				$ranged,
				$from,
				$to,
				$want,
				$want,
				$home,
				self::ROWS
			),
			ARRAY_A
		);
		return $this->answer( $rows, array( 'invoiced', 'items' ) );
	}

	/**
	 * What is owed, by how long it has been owed.
	 *
	 * A stretch of days does not apply: what is owed is owed today.
	 *
	 * @param array<string, mixed> $in Ignored.
	 * @return array<string, mixed>
	 */
	private function ar_aging( array $in ): array {
		global $wpdb;
		$table               = $this->table( 'invoices' );
		list( $want, $home ) = $this->money( $in );
		// The studio's today: by the UTC one, days late were a day off
		// around midnight (E-0050).
		$today = current_time( 'Y-m-d' );
		$bands = array(
			array( __( 'Not yet due', 'cliezoo' ), -100000, 0 ),
			array( __( '1 to 30 days', 'cliezoo' ), 1, 30 ),
			array( __( '31 to 60 days', 'cliezoo' ), 31, 60 ),
			array( __( '61 to 90 days', 'cliezoo' ), 61, 90 ),
			array( __( 'More than 90 days', 'cliezoo' ), 91, 100000 ),
		);

		$rows = array();
		foreach ( $bands as $band ) {
			list( $label, $from, $to ) = $band;
			$found                     = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
				$wpdb->prepare(
					'SELECT COALESCE(SUM(due_total),0) AS amount, COUNT(*) AS invoices FROM %i'
					. " WHERE deleted_at IS NULL AND due_total > 0 AND finalized_at IS NOT NULL AND status NOT IN ('void','uncollectible')"
					. " AND DATEDIFF(%s, COALESCE(due_date, issue_date)) BETWEEN %d AND %d AND ( %s = '' OR currency = %s OR ( %d = 1 AND COALESCE(currency, '') = '' ) )",
					$table,
					$today,
					$from,
					$to,
					$want,
					$want,
					$home
				),
				ARRAY_A
			);
			$rows[]                    = array(
				'band'     => $label,
				'amount'   => (int) ( $found[0]['amount'] ?? 0 ),
				'invoices' => (int) ( $found[0]['invoices'] ?? 0 ),
			);
		}
		return $this->answer( $rows, array( 'amount', 'invoices' ) );
	}

	/**
	 * Every invoice with something still owing.
	 *
	 * A stretch of days does not apply: an invoice is outstanding now.
	 *
	 * @param array<string, mixed> $in Ignored.
	 * @return array<string, mixed>
	 */
	private function outstanding( array $in ): array {
		global $wpdb;
		list( $want, $home ) = $this->money( $in );
		$rows                = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				'SELECT i.number, i.uid AS drill, COALESCE(c.name, %s) AS client, i.due_date,'
				. ' GREATEST(0, DATEDIFF(%s, COALESCE(i.due_date, i.issue_date))) AS days, i.due_total AS amount'
				. ' FROM %i i LEFT JOIN %i c ON c.id = i.client_id'
				. " WHERE i.deleted_at IS NULL AND i.due_total > 0 AND i.finalized_at IS NOT NULL AND i.status NOT IN ('void','uncollectible')"
				. " AND ( %s = '' OR i.currency = %s OR ( %d = 1 AND COALESCE(i.currency, '') = '' ) )"
				. ' ORDER BY days DESC, amount DESC LIMIT %d',
				__( 'Nobody named', 'cliezoo' ),
				current_time( 'Y-m-d' ),
				$this->table( 'invoices' ),
				$this->table( 'clients' ),
				$want,
				$want,
				$home,
				self::ROWS
			),
			ARRAY_A
		);
		return $this->answer( $rows, array( 'amount' ) );
	}

	/**
	 * What arrived by each method.
	 *
	 * @param array<string, mixed> $in The range.
	 * @return array<string, mixed>
	 */
	private function payments_by_method( array $in ): array {
		global $wpdb;
		list( $ranged, $from, $to ) = $this->days( $in['range'] );
		list( $want, $home )        = $this->money( $in );
		// A credit note put against an invoice is kept as a payment so the
		// invoice says how it was settled, but no money arrived: the money
		// was counted once already, as the payment that paid too much.
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				'SELECT method, COALESCE(SUM(amount),0) AS amount, COALESCE(SUM(gateway_fee),0) AS fee,'
				. ' COALESCE(SUM(net),0) AS net, COUNT(*) AS payments'
				. ' FROM %i WHERE deleted_at IS NULL AND credit_note_id IS NULL AND ( %d = 0 OR paid_on BETWEEN %s AND %s )'
				. " AND ( %s = '' OR currency = %s OR ( %d = 1 AND COALESCE(currency, '') = '' ) )"
				. ' GROUP BY method ORDER BY amount DESC LIMIT %d',
				$this->table( 'payments' ),
				$ranged,
				$from,
				$to,
				$want,
				$want,
				$home,
				self::ROWS
			),
			ARRAY_A
		);
		return $this->named(
			$this->answer( $rows, array( 'amount', 'fee', 'net', 'payments' ) ),
			'method',
			array(
				'gateway'       => __( 'Card or wallet, online', 'cliezoo' ),
				'bank_transfer' => __( 'Bank transfer', 'cliezoo' ),
				'cash'          => __( 'Cash', 'cliezoo' ),
				'cheque'        => __( 'Cheque', 'cliezoo' ),
				'card_offline'  => __( 'Card, in person', 'cliezoo' ),
				'other'         => __( 'Something else', 'cliezoo' ),
			)
		);
	}

	/**
	 * Money owed back.
	 *
	 * @param array<string, mixed> $in The range.
	 * @return array<string, mixed>
	 */
	private function credit_notes( array $in ): array {
		global $wpdb;
		list( $ranged, $from, $to ) = $this->days( $in['range'] );
		list( $want, $home )        = $this->money( $in );
		$rows                       = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				'SELECT status, COALESCE(SUM(amount),0) AS amount, COALESCE(SUM(remaining),0) AS remaining, COUNT(*) AS notes'
				. ' FROM %i WHERE deleted_at IS NULL AND ( %d = 0 OR issued_on BETWEEN %s AND %s )'
				. " AND ( %s = '' OR currency = %s OR ( %d = 1 AND COALESCE(currency, '') = '' ) )"
				. ' GROUP BY status ORDER BY amount DESC LIMIT %d',
				$this->table( 'credit_notes' ),
				$ranged,
				$from,
				$to,
				$want,
				$want,
				$home,
				self::ROWS
			),
			ARRAY_A
		);
		return $this->named(
			$this->answer( $rows, array( 'amount', 'remaining', 'notes' ) ),
			'status',
			array(
				'open'      => __( 'Not used yet', 'cliezoo' ),
				'part_used' => __( 'Partly used', 'cliezoo' ),
				'used'      => __( 'Used up', 'cliezoo' ),
				'refunded'  => __( 'Refunded', 'cliezoo' ),
			)
		);
	}

	/**
	 * What was charged as tax.
	 *
	 * @param array<string, mixed> $in The range.
	 * @return array<string, mixed>
	 */
	private function tax_collected( array $in ): array {
		global $wpdb;
		list( $ranged, $from, $to ) = $this->days( $in['range'] );
		list( $want, $home )        = $this->money( $in );
		$rows                       = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				"SELECT DATE_FORMAT(issue_date, '%%Y-%%m') AS month,"
				. ' COALESCE(SUM(total - tax_total),0) AS net, COALESCE(SUM(tax_total),0) AS tax, COALESCE(SUM(total),0) AS total'
				. " FROM %i WHERE finalized_at IS NOT NULL AND deleted_at IS NULL AND status NOT IN ('void','uncollectible') AND ( %d = 0 OR issue_date BETWEEN %s AND %s ) AND ( %s = '' OR currency = %s OR ( %d = 1 AND COALESCE(currency, '') = '' ) )"
				. ' AND issue_date IS NOT NULL GROUP BY month ORDER BY month DESC LIMIT %d',
				$this->table( 'invoices' ),
				$ranged,
				$from,
				$to,
				$want,
				$want,
				$home,
				self::ROWS
			),
			ARRAY_A
		);

		// A tax included in the price is inside the total rather than added
		// to it, so it is not in tax_total: left at that, a studio pricing
		// with VAT included read no VAT collected at all. What it came to is
		// in the snapshot the invoice was finalised with.
		$inside = array();
		$taxed  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				"SELECT DATE_FORMAT(issue_date, '%%Y-%%m') AS month, snapshot"
				. " FROM %i WHERE finalized_at IS NOT NULL AND deleted_at IS NULL AND status NOT IN ('void','uncollectible') AND ( %d = 0 OR issue_date BETWEEN %s AND %s ) AND ( %s = '' OR currency = %s OR ( %d = 1 AND COALESCE(currency, '') = '' ) )"
				. ' AND issue_date IS NOT NULL AND snapshot LIKE %s LIMIT %d',
				$this->table( 'invoices' ),
				$ranged,
				$from,
				$to,
				$want,
				$want,
				$home,
				'%"inclusive":true%',
				self::ROWS
			),
			ARRAY_A
		);
		foreach ( $taxed as $one ) {
			$snapshot = json_decode( (string) ( $one['snapshot'] ?? '' ), true );
			foreach ( (array) ( is_array( $snapshot ) ? ( $snapshot['taxes'] ?? array() ) : array() ) as $tax ) {
				if ( is_array( $tax ) && ! empty( $tax['inclusive'] ) ) {
					$inside[ (string) $one['month'] ] = ( $inside[ (string) $one['month'] ] ?? 0 ) + (int) ( $tax['amount'] ?? 0 );
				}
			}
		}
		foreach ( $rows as $i => $row ) {
			$more = $inside[ (string) $row['month'] ] ?? 0;
			if ( $more > 0 ) {
				$rows[ $i ]['tax'] = (int) $row['tax'] + $more;
				$rows[ $i ]['net'] = (int) $row['net'] - $more;
			}
		}
		return $this->answer( $rows, array( 'net', 'tax', 'total' ) );
	}

	/**
	 * Hours by whatever was asked for.
	 *
	 * @param array<string, mixed> $in range, by.
	 * @return array<string, mixed>
	 */
	private function hours( array $in ): array {
		$by                              = (string) ( $in['by'] ?? 'project' );
		$joins                           = array(
			'client'  => array( 'client_id', 'clients', 'name' ),
			'project' => array( 'project_id', 'projects', 'name' ),
			'member'  => array( 'member_id', 'members', 'name' ),
			'task'    => array( 'task_id', 'tasks', 'title' ),
		);
		list( $column, $entity, $field ) = $joins[ $by ] ?? $joins['project'];

		global $wpdb;
		list( $ranged, $from, $to ) = $this->days( $in['range'] );
		list( $want, $home )        = $this->money( $in );
		// Every hour counts, whatever it was billed in; only the money is
		// added up in the one currency.
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				'SELECT COALESCE(j.%i, %s) AS name, COALESCE(SUM(t.minutes),0) AS minutes,'
				. " COALESCE(SUM(CASE WHEN ( %s = '' OR t.currency = %s OR ( %d = 1 AND COALESCE(t.currency, '') = '' ) ) THEN t.amount ELSE 0 END),0) AS amount"
				. ' FROM %i t LEFT JOIN %i j ON j.id = t.%i'
				. ' WHERE t.deleted_at IS NULL AND ( %d = 0 OR t.spent_on BETWEEN %s AND %s )'
				. ' GROUP BY t.%i, j.%i ORDER BY minutes DESC LIMIT %d',
				$field,
				__( 'Not said', 'cliezoo' ),
				$want,
				$want,
				$home,
				$this->table( 'time_entries' ),
				$this->table( $entity ),
				$column,
				$ranged,
				$from,
				$to,
				$column,
				$field,
				self::ROWS
			),
			ARRAY_A
		);
		return $this->answer( $rows, array( 'minutes', 'amount' ) );
	}

	/**
	 * How much of the week somebody is paid for.
	 *
	 * @param array<string, mixed> $in The range.
	 * @return array<string, mixed>
	 */
	private function billable( array $in ): array {
		global $wpdb;
		list( $ranged, $from, $to ) = $this->days( $in['range'] );
		$found                      = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				'SELECT COALESCE(m.name, %s) AS name,'
				. ' COALESCE(SUM(CASE WHEN t.billable = 1 THEN t.minutes ELSE 0 END),0) AS billable,'
				. ' COALESCE(SUM(CASE WHEN t.billable = 1 THEN 0 ELSE t.minutes END),0) AS other'
				. ' FROM %i t LEFT JOIN %i m ON m.id = t.member_id'
				. ' WHERE t.deleted_at IS NULL AND ( %d = 0 OR t.spent_on BETWEEN %s AND %s )'
				. ' GROUP BY t.member_id, m.name ORDER BY billable DESC LIMIT %d',
				__( 'Nobody named', 'cliezoo' ),
				$this->table( 'time_entries' ),
				$this->table( 'members' ),
				$ranged,
				$from,
				$to,
				self::ROWS
			),
			ARRAY_A
		);

		$rows = array();
		foreach ( $found as $row ) {
			$all    = (int) $row['billable'] + (int) $row['other'];
			$rows[] = array(
				'name'     => (string) $row['name'],
				'billable' => (int) $row['billable'],
				'other'    => (int) $row['other'],
				'share'    => $all > 0 ? (int) round( (int) $row['billable'] * 100 / $all ) : 0,
			);
		}
		return $this->answer( $rows, array( 'billable', 'other' ) );
	}

	/**
	 * Work done and not yet asked for.
	 *
	 * A stretch of days does not apply: unbilled is unbilled.
	 *
	 * @param array<string, mixed> $in Ignored.
	 * @return array<string, mixed>
	 */
	private function unbilled( array $in ): array {
		$want = $this->money( $in );
		// Time paid for another way — prepaid by a retainer — is not
		// waiting to be billed, and is not counted as if it were.
		$query        = new ListQuery();
		$query->state = 'all';
		$query->where( 't.billable = 1 AND t.invoice_line_id IS NULL' . self::paid_otherwise( 't', 'time_entries' ) );
		$query->where( "( %s = '' OR t.currency = %s OR ( %d = 1 AND COALESCE(t.currency, '') = '' ) )", array( $want[0], $want[0], $want[1] ) );
		$entries = $this->plugin->service( 'time_entries' )->repository();
		$amounts = $entries->rollup( $query, null, 'client_id', 'amount' );
		$minutes = $entries->rollup( $query, null, 'client_id', 'minutes' );
		uasort( $amounts, static fn( array $a, array $b ): int => $b['sum'] <=> $a['sum'] );
		$amounts = array_slice( $amounts, 0, self::ROWS, true );
		$names   = $this->plugin->service( 'clients' )->repository()->refs( array_map( 'intval', array_keys( $amounts ) ) );
		$rows    = array();
		foreach ( $amounts as $client => $amount ) {
			$rows[] = array(
				'client'  => $names[ (int) $client ]['label'] ?? __( 'Nobody named', 'cliezoo' ),
				'minutes' => $minutes[ $client ]['sum'] ?? 0,
				'amount'  => $amount['sum'],
			);
		}
		return $this->answer( $rows, array( 'minutes', 'amount' ) );
	}

	/**
	 * A WHERE fragment leaving out work paid for another way — prepaid by
	 * a retainer, say — the SQL twin of the `cliezoo_waits_to_be_billed`
	 * filter the unbilled lists ask.
	 *
	 * @param string $alias  The table's alias in the query.
	 * @param string $entity time_entries or expenses.
	 * @return string " AND …", or ''.
	 */
	public static function paid_otherwise( string $alias, string $entity ): string {
		/**
		 * SQL that leaves out the rows paid for another way.
		 *
		 * Built from code, never from anything a person typed: the alias is
		 * the query's own and the tables come from the entity registry.
		 *
		 * @param string $sql    " AND …", or ''.
		 * @param string $alias  The table's alias.
		 * @param string $entity time_entries or expenses.
		 */
		$sql = (string) apply_filters( 'cliezoo_paid_otherwise_sql', '', $alias, $entity );
		return '' !== $sql ? ' ' . trim( $sql ) : '';
	}

	/**
	 * What each person finished, and what of theirs is late.
	 *
	 * @param array<string, mixed> $in The range.
	 * @return array<string, mixed>
	 */
	private function throughput( array $in ): array {
		global $wpdb;
		// Finished in the stretch of days by when it was finished, and late
		// as of today: by when a task was last touched, one renamed today
		// counted as finished today, and one late and untouched not at all.
		list( $ranged, $from, $to ) = $this->days( $in['range'], true );
		$rows                       = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				'SELECT COALESCE(m.name, %s) AS name,'
				. ' COALESCE(SUM(CASE WHEN t.completed_at IS NOT NULL AND ( %d = 0 OR t.completed_at BETWEEN %s AND %s ) THEN 1 ELSE 0 END),0) AS done,'
				. ' COALESCE(SUM(CASE WHEN t.completed_at IS NULL AND t.due_date IS NOT NULL AND t.due_date < %s THEN 1 ELSE 0 END),0) AS overdue'
				. ' FROM %i t LEFT JOIN %i a ON a.task_id = t.id LEFT JOIN %i m ON m.id = a.member_id'
				. " WHERE t.deleted_at IS NULL AND (a.role = 'assignee' OR a.role IS NULL)"
				. ' GROUP BY a.member_id, m.name ORDER BY done DESC LIMIT %d',
				__( 'Nobody', 'cliezoo' ),
				$ranged,
				$from,
				$to,
				current_time( 'Y-m-d' ),
				$this->table( 'tasks' ),
				$this->table( 'task_assignees' ),
				$this->table( 'members' ),
				self::ROWS
			),
			ARRAY_A
		);
		return $this->answer( $rows, array( 'done', 'overdue' ) );
	}

	/**
	 * Hours against the hours agreed.
	 *
	 * A stretch of days does not apply: a budget is spent or it is not.
	 *
	 * @param array<string, mixed> $in Ignored.
	 * @return array<string, mixed>
	 */
	private function project_health( array $in ): array {
		global $wpdb;
		unset( $in );
		$found = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				'SELECT p.name AS project, COALESCE(p.budget_hours,0) AS budget_hours, COALESCE(SUM(t.minutes),0) AS spent'
				. ' FROM %i p LEFT JOIN %i t ON t.project_id = p.id AND t.deleted_at IS NULL'
				. ' WHERE p.deleted_at IS NULL AND p.budget_hours > 0'
				. ' GROUP BY p.id, p.name, p.budget_hours ORDER BY spent DESC LIMIT %d',
				$this->table( 'projects' ),
				$this->table( 'time_entries' ),
				self::ROWS
			),
			ARRAY_A
		);

		$rows = array();
		foreach ( $found as $row ) {
			$budget = (int) round( (float) $row['budget_hours'] * 60 );
			$spent  = (int) $row['spent'];
			$rows[] = array(
				'project' => (string) $row['project'],
				'budget'  => $budget,
				'spent'   => $spent,
				'share'   => $budget > 0 ? (int) round( $spent * 100 / $budget ) : 0,
			);
		}
		return $this->answer( $rows, array( 'budget', 'spent' ) );
	}

	/**
	 * Says a column's keys in words.
	 *
	 * A report row goes to the screen and to the CSV from the same place,
	 * so a key said in words here is said in words in both. "bank_transfer"
	 * is a value in a database and not something to show anybody, and there
	 * is no locale in which it is a phrase.
	 *
	 * @param array<string, mixed>  $answer The answer.
	 * @param string                $column Which column holds the key.
	 * @param array<string, string> $words  Key => what it is called.
	 * @return array<string, mixed>
	 */
	private function named( array $answer, string $column, array $words ): array {
		$answer['rows'] = array_map(
			static function ( array $row ) use ( $column, $words ): array {
				$key = (string) ( $row[ $column ] ?? '' );
				if ( isset( $words[ $key ] ) ) {
					$row[ $column ] = $words[ $key ];
				}
				return $row;
			},
			(array) $answer['rows']
		);
		return $answer;
	}

	/**
	 * Rows and the totals under them.
	 *
	 * Totals are added up from the rows rather than asked for separately,
	 * so what is at the bottom of the table is always the sum of what is
	 * in it — a total that disagrees with its own column is worse than no
	 * total.
	 *
	 * @param array<int, array<string, mixed>> $rows What was found.
	 * @param array<int, string>               $sum  Which columns add up.
	 * @return array<string, mixed>
	 */
	private function answer( array $rows, array $sum ): array {
		$totals = array();
		foreach ( $sum as $column ) {
			$totals[ $column ] = 0;
		}
		$out = array();
		foreach ( $rows as $row ) {
			$clean = array();
			foreach ( $row as $key => $value ) {
				$clean[ $key ] = is_numeric( $value ) && ! in_array( $key, array( 'number', 'month', 'drill' ), true )
					? (int) $value
					: $value;
			}
			foreach ( $sum as $column ) {
				$totals[ $column ] += (int) ( $clean[ $column ] ?? 0 );
			}
			$out[] = $clean;
		}
		return array(
			'rows'   => $out,
			'totals' => $totals,
		);
	}
}
