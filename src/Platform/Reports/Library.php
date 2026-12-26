<?php
/**
 * The reports Free ships, and the queries behind them.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Reports;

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
	 * A table as a report's SQL names it: "{invoices}". ask() binds the real
	 * name, from the entity, where it stands.
	 *
	 * @param string $entity Entity name.
	 * @return string
	 */
	private function table( string $entity ): string {
		return '{' . $entity . '}';
	}

	/**
	 * Runs one query and gives back its rows.
	 *
	 * Each table is bound like any other value, as an identifier (%i), in its
	 * own place among the arguments.
	 *
	 * @param string            $sql  The query, its tables as table() names them.
	 * @param array<int, mixed> $args Its arguments.
	 * @return array<int, array<string, mixed>>
	 */
	private function ask( string $sql, array $args = array() ): array {
		global $wpdb;
		$bound = array();
		$sql   = (string) preg_replace_callback(
			'/\{([a-z_]+)\}|%%|%[dsfi]/',
			function ( array $found ) use ( &$bound, &$args ): string {
				if ( isset( $found[1] ) ) {
					$bound[] = $this->plugin->entities()->get( $found[1] )->table();
					return '%i';
				}
				if ( '%%' !== $found[0] ) {
					$bound[] = array_shift( $args );
				}
				return $found[0];
			},
			$sql
		);
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, $bound ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- What is put into the text is SQL from code with its own placeholders; every value is bound here.
		return (array) $rows;
	}

	/**
	 * A "between these days" clause for a column, where days were given.
	 *
	 * @param string                                         $column The column.
	 * @param array{from: string, to: string, label: string} $range  The stretch.
	 * @param array<int, mixed>                              $args   Arguments, added to.
	 * @return string
	 */
	private function between( string $column, array $range, array &$args ): string {
		$sql = '';
		// A moment (sent_at, completed_at, created_at) is kept in UTC and the
		// range is the studio's days, so its bounds are those days in UTC.
		// Compared with the bare dates, a quote sent on the last day was left
		// out, and DATE() of a UTC time put a task finished in the evening
		// west of Greenwich on the next day (E-0045, E-0067).
		$moment = (bool) preg_match( '/_at$/', $column );
		if ( '' !== $range['from'] ) {
			$sql   .= " AND {$column} >= %s";
			$args[] = $moment ? get_gmt_from_date( substr( (string) $range['from'], 0, 10 ) . ' 00:00:00' ) : $range['from'];
		}
		if ( '' !== $range['to'] ) {
			$sql   .= " AND {$column} <= %s";
			$args[] = $moment ? get_gmt_from_date( substr( (string) $range['to'], 0, 10 ) . ' 23:59:59' ) : $range['to'];
		}
		return $sql;
	}

	/**
	 * Only the money in the currency being read, as a WHERE condition.
	 *
	 * @param string               $column The currency column.
	 * @param array<string, mixed> $in     The report's input.
	 * @param array<int, mixed>    $args   Arguments, added to.
	 * @return string
	 */
	private function in_currency( string $column, array $in, array &$args ): string {
		$sql = $this->currency_is( $column, $in, $args );
		return '' === $sql ? '' : ' AND ' . $sql;
	}

	/**
	 * Whether a row is in the currency being read, as a condition.
	 *
	 * Pounds and euros do not add up, and there is no rate here to make them:
	 * a report is read one currency at a time. A record with no currency of
	 * its own is in the workspace's. Every money report added them together
	 * and labelled the sum in the workspace's currency.
	 *
	 * @param string               $column The currency column.
	 * @param array<string, mixed> $in     The report's input.
	 * @param array<int, mixed>    $args   Arguments, added to.
	 * @return string '' when no currency was asked for.
	 */
	private function currency_is( string $column, array $in, array &$args ): string {
		$want = strtoupper( (string) ( $in['currency'] ?? '' ) );
		if ( '' === $want ) {
			return '';
		}
		$args[] = $want;
		$home   = strtoupper( (string) $this->plugin->settings()->get( 'workspace', 'currency', 'USD' ) );
		return $want === $home
			? "( {$column} = %s OR {$column} = '' OR {$column} IS NULL )"
			: "{$column} = %s";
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
		$args   = array();
		$where  = 'l.deleted_at IS NULL';
		$where .= $this->between( 'l.created_at', $in['range'], $args );
		$leads  = $this->table( 'leads' );
		$bills  = $this->table( 'invoices' );
		$money  = array();
		$here   = $this->in_currency( 'i.currency', $in, $money );

		// The money is what the client the lead became has been invoiced —
		// not the budget the lead mentioned. A budget is what somebody said
		// on the phone, and a report that treats it as revenue is a report
		// that lies in the studio's favour.
		$rows = $this->ask(
			'SELECT COALESCE(NULLIF(l.source, \'\'), \'unknown\') AS name,'
			. ' COUNT(*) AS leads,'
			. ' SUM(CASE WHEN l.client_id IS NOT NULL THEN 1 ELSE 0 END) AS won,'
			. ' COALESCE(SUM('
			// A client's invoices are credited once, to the first lead that
			// became it: two leads of one client (after a merge, say) added
			// its billing in twice (F-0096).
			. " CASE WHEN l.client_id IS NOT NULL AND l.id = (SELECT MIN(l2.id) FROM {$leads} l2 WHERE l2.client_id = l.client_id AND l2.deleted_at IS NULL) THEN ("
			. "     SELECT COALESCE(SUM(i.total),0) FROM {$bills} i"
			. '     WHERE i.client_id = l.client_id AND i.deleted_at IS NULL'
			. "       AND i.finalized_at IS NOT NULL AND i.status NOT IN ('void','uncollectible'){$here}"
			. '   ) ELSE 0 END'
			. '), 0) AS invoiced'
			. " FROM {$leads} l WHERE {$where}"
			// Grouped by the expression rather than by the alias: a lead has
			// a column called `name` of its own, and "GROUP BY name" binds to
			// that first — which quietly gave one row per person instead of
			// one row per source.
			. " GROUP BY COALESCE(NULLIF(l.source, ''), 'unknown')"
			. ' ORDER BY leads DESC LIMIT ' . self::ROWS,
			// The currency is asked in the SELECT, before the WHERE's days.
			array_merge( $money, $args )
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
		$args  = array();
		$where = "d.deleted_at IS NULL AND d.status = 'open'";
		// Not by when a deal was made: open last month and open now is in
		// the pipeline now, and the default stretch of days left it out.
		$where .= $this->in_currency( 'd.currency', $in, $args );
		$deals  = $this->table( 'deals' );
		$stages = $this->table( 'pipeline_stages' );

		$rows = $this->ask(
			'SELECT COALESCE(NULLIF(s.name, \'\'), \'no stage\') AS name,'
			. ' COUNT(*) AS deals,'
			. ' COALESCE(SUM(d.value), 0) AS value,'
			. ' COALESCE(SUM(d.expected_value), 0) AS expected'
			. " FROM {$deals} d"
			. " LEFT JOIN {$stages} s ON s.id = d.stage_id"
			. " WHERE {$where}"
			. ' GROUP BY COALESCE(NULLIF(s.name, \'\'), \'no stage\'), s.position'
			. ' ORDER BY s.position ASC LIMIT ' . self::ROWS,
			$args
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
		$args   = array();
		$where  = 'd.deleted_at IS NULL AND d.sent_at IS NOT NULL';
		$where .= $this->between( 'd.sent_at', $in['range'], $args );
		$docs   = $this->table( 'documents' );
		// Every quote counts towards the rate; only the value is added up,
		// and only in the currency being read.
		$money = array();
		$here  = $this->currency_is( 'd.currency', $in, $money );
		$here  = '' === $here ? '1=1' : $here;

		$rows = $this->ask(
			'SELECT d.kind AS name, COUNT(*) AS sent,'
			. ' SUM(CASE WHEN d.accepted_at IS NOT NULL OR d.declined_at IS NOT NULL THEN 1 ELSE 0 END) AS answered,'
			. ' SUM(CASE WHEN d.accepted_at IS NOT NULL THEN 1 ELSE 0 END) AS accepted,'
			. " COALESCE(SUM(CASE WHEN d.accepted_at IS NOT NULL AND {$here} THEN d.value ELSE 0 END), 0) AS value"
			. " FROM {$docs} d WHERE {$where}"
			. ' GROUP BY d.kind ORDER BY sent DESC LIMIT ' . self::ROWS,
			array_merge( $money, $args )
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
		$args   = array();
		$where  = 'm.deleted_at IS NULL';
		$where .= $this->between( 'm.due_date', $in['range'], $args );
		$table  = $this->table( 'milestones' );

		// A milestone has no status column: closing one is a decision with a
		// name and a time on it, so the state is read off that stamp rather than
		// from a word somebody set separately and might not have.
		$rows = $this->ask(
			'SELECT CASE WHEN m.closed_at IS NOT NULL THEN %s ELSE %s END AS name,'
			. ' COUNT(*) AS milestones,'
			. ' SUM(CASE WHEN m.closed_at IS NULL AND m.due_date IS NOT NULL'
			// Late by the studio's day, not the database's; and grouped by
			// the state, not by the milestone's own name, which a column of
			// the same name would otherwise be.
			. '   AND m.due_date < %s THEN 1 ELSE 0 END) AS late'
			. " FROM {$table} m WHERE {$where}"
			. ' GROUP BY 1 ORDER BY milestones DESC LIMIT ' . self::ROWS,
			array_merge(
				array(
					__( 'Completed', 'cliezoo' ),
					__( 'Still open', 'cliezoo' ),
					current_time( 'Y-m-d' ),
				),
				$args
			)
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
		$args   = array();
		$where  = "d.deleted_at IS NULL AND d.status IN ('won','lost','abandoned')";
		$where .= $this->between( 'd.closed_on', $in['range'], $args );
		$deals  = $this->table( 'deals' );
		$people = $this->table( 'members' );
		// Counted in every currency — a win is a win — and added up only in
		// the one being read.
		$money = array();
		$here  = $this->currency_is( 'd.currency', $in, $money );
		$here  = '' === $here ? '1=1' : $here;
		$again = array();
		$this->currency_is( 'd.currency', $in, $again );

		$rows = $this->ask(
			'SELECT d.owner_id AS who, COALESCE(NULLIF(MAX(m.name), \'\'), \'unassigned\') AS name,'
			. ' COUNT(*) AS decided,'
			. " SUM(CASE WHEN d.status = 'won' THEN 1 ELSE 0 END) AS won,"
			. " SUM(CASE WHEN d.status = 'won' AND {$here} THEN 1 ELSE 0 END) AS won_here,"
			. " COALESCE(SUM(CASE WHEN d.status = 'won' AND {$here} THEN d.value ELSE 0 END), 0) AS value,"
			. ' AVG(CASE WHEN d.closed_on IS NOT NULL THEN DATEDIFF(d.closed_on, DATE(d.created_at)) END) AS days'
			. " FROM {$deals} d"
			. " LEFT JOIN {$people} m ON m.id = d.owner_id"
			. " WHERE {$where}"
			// By the person, not by their name: two people called Priya are
			// two rows, and were one.
			. ' GROUP BY d.owner_id'
			. ' ORDER BY value DESC LIMIT ' . self::ROWS,
			array_merge( $money, $again, $args )
		);

		// What each person has open now, in this currency: the other half of
		// how fast money comes through their pipeline.
		$live = array();
		$open = $this->ask(
			'SELECT d.owner_id AS who, COUNT(*) AS open'
			. " FROM {$deals} d"
			. " WHERE d.deleted_at IS NULL AND d.status = 'open'" . $this->in_currency( 'd.currency', $in, $live )
			. ' GROUP BY d.owner_id',
			$live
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
		$args   = array();
		$where  = "d.deleted_at IS NULL AND d.status IN ('lost','abandoned')";
		$where .= $this->between( 'd.closed_on', $in['range'], $args );
		$deals  = $this->table( 'deals' );
		$money  = array();
		$here   = $this->currency_is( 'd.currency', $in, $money );
		$here   = '' === $here ? '1=1' : $here;

		$rows = $this->ask(
			'SELECT COALESCE(NULLIF(d.lost_reason, \'\'),'
			. " CASE WHEN d.status = 'abandoned' THEN %s ELSE %s END) AS name,"
			. ' COALESCE(NULLIF(d.competitor, \'\'), \'\') AS competitor,'
			. " COUNT(*) AS deals, COALESCE(SUM(CASE WHEN {$here} THEN d.value ELSE 0 END), 0) AS value"
			. " FROM {$deals} d WHERE {$where}"
			// By position: "name" here is the deal's own name to MySQL, not
			// the reason, so two deals lost for one reason were two rows.
			. ' GROUP BY 1, 2'
			. ' ORDER BY value DESC LIMIT ' . self::ROWS,
			// The two labels first: they are the placeholders the SELECT uses,
			// and prepare() fills them in the order they appear.
			array_merge(
				array(
					__( 'Went quiet', 'cliezoo' ),
					__( 'No reason given', 'cliezoo' ),
				),
				$money,
				$args
			)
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
		$args   = array();
		$where  = "finalized_at IS NOT NULL AND deleted_at IS NULL AND status NOT IN ('void','uncollectible')";
		$where .= $this->between( 'issue_date', $in['range'], $args );
		$where .= $this->in_currency( 'currency', $in, $args );
		$table  = $this->table( 'invoices' );

		$rows = $this->ask(
			"SELECT CONCAT(YEAR(issue_date), '-', LPAD(MONTH(issue_date), 2, '0')) AS month,"
			. ' COALESCE(SUM(total),0) AS invoiced, COALESCE(SUM(paid_total),0) AS collected,'
			. ' COALESCE(SUM(due_total),0) AS outstanding'
			. " FROM {$table} WHERE {$where} AND issue_date IS NOT NULL GROUP BY month ORDER BY month DESC LIMIT " . self::ROWS,
			$args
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
		$args   = array();
		$where  = "i.finalized_at IS NOT NULL AND i.deleted_at IS NULL AND i.status NOT IN ('void','uncollectible')";
		$where .= $this->between( 'i.issue_date', $in['range'], $args );
		$where .= $this->in_currency( 'i.currency', $in, $args );
		$rows   = $this->ask(
			// The client's own uid travels with the row, so a row can be
			// opened as the invoices behind it. Without it a report is a
			// dead end: the number is right and there is nowhere to go and
			// see what it is made of.
			'SELECT COALESCE(c.name, %s) AS client, c.uid AS drill, COALESCE(SUM(i.total),0) AS invoiced,'
			. ' COALESCE(SUM(i.paid_total),0) AS collected, COUNT(*) AS invoices'
			. ' FROM ' . $this->table( 'invoices' ) . ' i'
			. ' LEFT JOIN ' . $this->table( 'clients' ) . ' c ON c.id = i.client_id'
			. " WHERE {$where} GROUP BY i.client_id, c.name, c.uid ORDER BY invoiced DESC LIMIT " . self::ROWS,
			array_merge( array( __( 'Nobody named', 'cliezoo' ) ), $args )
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
		$args  = array();
		$where = "i.finalized_at IS NOT NULL AND i.deleted_at IS NULL AND i.status NOT IN ('void','uncollectible')";

		if ( 'month' === $by ) {
			$where .= $this->between( 'i.issue_date', $in['range'], $args );
			$where .= $this->in_currency( 'i.currency', $in, $args );
			$rows   = $this->ask(
				"SELECT CONCAT(YEAR(i.issue_date), '-', LPAD(MONTH(i.issue_date), 2, '0')) AS name,"
				. ' COALESCE(SUM(i.total),0) AS invoiced, COUNT(*) AS items'
				. ' FROM ' . $this->table( 'invoices' ) . ' i'
				. " WHERE {$where} AND i.issue_date IS NOT NULL GROUP BY name ORDER BY name DESC LIMIT " . self::ROWS,
				$args
			);
			return $this->answer( $rows, array( 'invoiced', 'items' ) );
		}

		if ( str_starts_with( $by, 'custom.' ) && isset( $this->client_fields()[ $by ] ) ) {
			$definition = $this->plugin->get( CustomFields::class )->definitions( 'clients' )[ substr( $by, 7 ) ];
			$args       = array( __( 'Not said', 'cliezoo' ), (int) $definition['id'] );
			$where     .= $this->between( 'i.issue_date', $in['range'], $args );
			$where     .= $this->in_currency( 'i.currency', $in, $args );
			$rows       = $this->ask(
				'SELECT COALESCE(NULLIF(v.value_text, \'\'), v.value_number, v.value_date, %s) AS name,'
				. ' COALESCE(SUM(i.total),0) AS invoiced, COUNT(*) AS items'
				. ' FROM ' . $this->table( 'invoices' ) . ' i'
				. ' LEFT JOIN ' . $this->table( 'custom_field_values' ) . " v ON v.object_type = 'clients' AND v.object_id = i.client_id AND v.field_id = %d"
				. " WHERE {$where} GROUP BY name ORDER BY invoiced DESC LIMIT " . self::ROWS,
				$args
			);
			return $this->answer( $rows, array( 'invoiced', 'items' ) );
		}

		if ( 'project' === $by ) {
			$args   = array( __( 'No project', 'cliezoo' ) );
			$where .= $this->between( 'i.issue_date', $in['range'], $args );
			$where .= $this->in_currency( 'i.currency', $in, $args );
			$rows   = $this->ask(
				'SELECT COALESCE(p.name, %s) AS name, p.uid AS drill,'
				. ' COALESCE(SUM(i.total),0) AS invoiced, COUNT(*) AS items'
				. ' FROM ' . $this->table( 'invoices' ) . ' i'
				. ' LEFT JOIN ' . $this->table( 'projects' ) . ' p ON p.id = i.project_id'
				. " WHERE {$where} GROUP BY i.project_id, p.name, p.uid ORDER BY invoiced DESC LIMIT " . self::ROWS,
				$args
			);
			return $this->answer( $rows, array( 'invoiced', 'items' ) );
		}

		// By service: the line is what knows which catalogue item it was,
		// so the sum is of lines rather than of invoices. A line typed out
		// by hand belongs to no catalogue item, and saying so is better
		// than quietly leaving that money out of the report.
		$args   = array( __( 'Typed by hand', 'cliezoo' ) );
		$where .= $this->between( 'i.issue_date', $in['range'], $args );
		$where .= $this->in_currency( 'i.currency', $in, $args );
		$rows   = $this->ask(
			'SELECT COALESCE(pr.name, %s) AS name, pr.uid AS drill,'
			. ' COALESCE(SUM(l.amount),0) AS invoiced, COUNT(*) AS items'
			. ' FROM ' . $this->table( 'invoice_lines' ) . ' l'
			. ' INNER JOIN ' . $this->table( 'invoices' ) . ' i ON i.id = l.invoice_id'
			. ' LEFT JOIN ' . $this->table( 'products' ) . ' pr ON pr.id = l.product_id'
			. " WHERE {$where} AND l.deleted_at IS NULL GROUP BY l.product_id, pr.name, pr.uid ORDER BY invoiced DESC LIMIT " . self::ROWS,
			$args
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
		$table = $this->table( 'invoices' );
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
			$args                      = array( $today, $from, $to );
			$found                     = $this->ask(
				"SELECT COALESCE(SUM(due_total),0) AS amount, COUNT(*) AS invoices FROM {$table}"
				. ' WHERE deleted_at IS NULL AND due_total > 0 AND finalized_at IS NOT NULL'
				. " AND status NOT IN ('void','uncollectible')"
				. ' AND DATEDIFF(%s, COALESCE(due_date, issue_date)) BETWEEN %d AND %d'
				. $this->in_currency( 'currency', $in, $args ),
				$args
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
		$args = array( __( 'Nobody named', 'cliezoo' ), current_time( 'Y-m-d' ) );
		$rows = $this->ask(
			'SELECT i.number, i.uid AS drill, COALESCE(c.name, %s) AS client, i.due_date,'
			. ' GREATEST(0, DATEDIFF(%s, COALESCE(i.due_date, i.issue_date))) AS days,'
			. ' i.due_total AS amount'
			. ' FROM ' . $this->table( 'invoices' ) . ' i'
			. ' LEFT JOIN ' . $this->table( 'clients' ) . ' c ON c.id = i.client_id'
			. ' WHERE i.deleted_at IS NULL AND i.due_total > 0 AND i.finalized_at IS NOT NULL'
			. " AND i.status NOT IN ('void','uncollectible')"
			. $this->in_currency( 'i.currency', $in, $args )
			. ' ORDER BY days DESC, amount DESC LIMIT ' . self::ROWS,
			$args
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
		$args = array();
		// A credit note put against an invoice is kept as a payment so the
		// invoice says how it was settled, but no money arrived: the money
		// was counted once already, as the payment that paid too much.
		$where  = 'deleted_at IS NULL AND credit_note_id IS NULL';
		$where .= $this->between( 'paid_on', $in['range'], $args );
		$where .= $this->in_currency( 'currency', $in, $args );
		$rows   = $this->ask(
			'SELECT method, COALESCE(SUM(amount),0) AS amount, COALESCE(SUM(gateway_fee),0) AS fee,'
			. ' COALESCE(SUM(net),0) AS net, COUNT(*) AS payments'
			. ' FROM ' . $this->table( 'payments' )
			. " WHERE {$where} GROUP BY method ORDER BY amount DESC LIMIT " . self::ROWS,
			$args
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
		$args   = array();
		$where  = 'deleted_at IS NULL';
		$where .= $this->between( 'issued_on', $in['range'], $args );
		$where .= $this->in_currency( 'currency', $in, $args );
		$rows   = $this->ask(
			'SELECT status, COALESCE(SUM(amount),0) AS amount, COALESCE(SUM(remaining),0) AS remaining,'
			. ' COUNT(*) AS notes'
			. ' FROM ' . $this->table( 'credit_notes' )
			. " WHERE {$where} GROUP BY status ORDER BY amount DESC LIMIT " . self::ROWS,
			$args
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
		$args   = array();
		$where  = "finalized_at IS NOT NULL AND deleted_at IS NULL AND status NOT IN ('void','uncollectible')";
		$where .= $this->between( 'issue_date', $in['range'], $args );
		$where .= $this->in_currency( 'currency', $in, $args );
		$rows   = $this->ask(
			"SELECT CONCAT(YEAR(issue_date), '-', LPAD(MONTH(issue_date), 2, '0')) AS month,"
			. ' COALESCE(SUM(total - tax_total),0) AS net, COALESCE(SUM(tax_total),0) AS tax,'
			. ' COALESCE(SUM(total),0) AS total'
			. ' FROM ' . $this->table( 'invoices' )
			. " WHERE {$where} AND issue_date IS NOT NULL GROUP BY month ORDER BY month DESC LIMIT " . self::ROWS,
			$args
		);

		// A tax included in the price is inside the total rather than added
		// to it, so it is not in tax_total: left at that, a studio pricing
		// with VAT included read no VAT collected at all. What it came to is
		// in the snapshot the invoice was finalised with.
		$inside = array();
		foreach ( $this->ask(
			"SELECT CONCAT(YEAR(issue_date), '-', LPAD(MONTH(issue_date), 2, '0')) AS month, snapshot"
			. ' FROM ' . $this->table( 'invoices' )
			. " WHERE {$where} AND issue_date IS NOT NULL AND snapshot LIKE %s LIMIT " . self::ROWS,
			array_merge( $args, array( '%"inclusive":true%' ) )
		) as $one ) {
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

		// Every hour counts, whatever it was billed in; only the money is
		// added up in the one currency.
		$args   = array( __( 'Not said', 'cliezoo' ) );
		$here   = $this->currency_is( 't.currency', $in, $args );
		$here   = '' === $here ? '1=1' : $here;
		$where  = 't.deleted_at IS NULL';
		$where .= $this->between( 't.spent_on', $in['range'], $args );
		$rows   = $this->ask(
			"SELECT COALESCE(j.{$field}, %s) AS name, COALESCE(SUM(t.minutes),0) AS minutes,"
			. " COALESCE(SUM(CASE WHEN {$here} THEN t.amount ELSE 0 END),0) AS amount"
			. ' FROM ' . $this->table( 'time_entries' ) . ' t'
			. ' LEFT JOIN ' . $this->table( $entity ) . " j ON j.id = t.{$column}"
			. " WHERE {$where} GROUP BY t.{$column}, j.{$field} ORDER BY minutes DESC LIMIT " . self::ROWS,
			$args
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
		$args   = array( __( 'Nobody named', 'cliezoo' ) );
		$where  = 't.deleted_at IS NULL';
		$where .= $this->between( 't.spent_on', $in['range'], $args );
		$found  = $this->ask(
			'SELECT COALESCE(m.name, %s) AS name,'
			. ' COALESCE(SUM(CASE WHEN t.billable = 1 THEN t.minutes ELSE 0 END),0) AS billable,'
			. ' COALESCE(SUM(CASE WHEN t.billable = 1 THEN 0 ELSE t.minutes END),0) AS other'
			. ' FROM ' . $this->table( 'time_entries' ) . ' t'
			. ' LEFT JOIN ' . $this->table( 'members' ) . ' m ON m.id = t.member_id'
			. " WHERE {$where} GROUP BY t.member_id, m.name ORDER BY billable DESC LIMIT " . self::ROWS,
			$args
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
		// Time paid for another way — prepaid by a retainer — is not
		// waiting to be billed, and is not counted as if it were.
		$args = array( __( 'Nobody named', 'cliezoo' ) );
		$rows = $this->ask(
			'SELECT COALESCE(c.name, %s) AS client, COALESCE(SUM(t.minutes),0) AS minutes,'
			. ' COALESCE(SUM(t.amount),0) AS amount'
			. ' FROM ' . $this->table( 'time_entries' ) . ' t'
			. ' LEFT JOIN ' . $this->table( 'clients' ) . ' c ON c.id = t.client_id'
			. ' WHERE t.deleted_at IS NULL AND t.billable = 1 AND t.invoice_line_id IS NULL'
			. self::paid_otherwise( 't', 'time_entries' )
			. $this->in_currency( 't.currency', $in, $args )
			. ' GROUP BY t.client_id, c.name ORDER BY amount DESC LIMIT ' . self::ROWS,
			$args
		);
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
		$args  = array( __( 'Nobody', 'cliezoo' ) );
		$where = "t.deleted_at IS NULL AND (a.role = 'assignee' OR a.role IS NULL)";
		// Finished in the stretch of days by when it was finished, and late
		// as of today: by when a task was last touched, one renamed today
		// counted as finished today, and one late and untouched not at all.
		$finished = $this->between( 't.completed_at', $in['range'], $args );
		$rows     = $this->ask(
			'SELECT COALESCE(m.name, %s) AS name,'
			. " COALESCE(SUM(CASE WHEN t.completed_at IS NOT NULL{$finished} THEN 1 ELSE 0 END),0) AS done,"
			. ' COALESCE(SUM(CASE WHEN t.completed_at IS NULL AND t.due_date IS NOT NULL AND t.due_date < %s THEN 1 ELSE 0 END),0) AS overdue'
			. ' FROM ' . $this->table( 'tasks' ) . ' t'
			. ' LEFT JOIN ' . $this->table( 'task_assignees' ) . ' a ON a.task_id = t.id'
			. ' LEFT JOIN ' . $this->table( 'members' ) . ' m ON m.id = a.member_id'
			. " WHERE {$where} GROUP BY a.member_id, m.name ORDER BY done DESC LIMIT " . self::ROWS,
			array_merge( $args, array( current_time( 'Y-m-d' ) ) )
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
		unset( $in );
		$found = $this->ask(
			'SELECT p.name AS project, COALESCE(p.budget_hours,0) AS budget_hours,'
			. ' COALESCE(SUM(t.minutes),0) AS spent'
			. ' FROM ' . $this->table( 'projects' ) . ' p'
			. ' LEFT JOIN ' . $this->table( 'time_entries' ) . ' t ON t.project_id = p.id AND t.deleted_at IS NULL'
			. ' WHERE p.deleted_at IS NULL AND p.budget_hours > 0'
			. ' GROUP BY p.id, p.name, p.budget_hours ORDER BY spent DESC LIMIT ' . self::ROWS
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
