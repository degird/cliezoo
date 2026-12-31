<?php
/**
 * The report library, and running one.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Reports;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\ExportFormats;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Money\Currencies;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * Which reports exist, who may read which, and what running one gives back.
 *
 * A report somebody may not read is not offered rather than offered and
 * emptied: a library listing "revenue per client" to somebody who will
 * only ever see an empty table teaches them the product is broken.
 */
final class Reports {

	/**
	 * How many rows the screen is sent; the totals and the file have all.
	 */
	public const SHOWN = 200;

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
	 * Every report this site knows about.
	 *
	 * Made each time it is asked for rather than kept: a report can group
	 * by a field the studio added a moment ago, and the list is cheap.
	 *
	 * @return array<string, Report>
	 */
	public function all(): array {
		$out = array();
		foreach ( ( new Library( $this->plugin ) )->all() as $report ) {
			$out[ $report->key ] = $report;
		}
		/**
		 * Reports (Pro and add-ons add theirs).
		 *
		 * @param array<string, Report> $reports Reports by key.
		 */
		return (array) apply_filters( 'cliezoo_reports', $out );
	}

	/**
	 * The reports this person may actually read, on this site.
	 *
	 * @param Actor $actor Who is asking.
	 * @return array<int, Report>
	 */
	public function for_actor( Actor $actor ): array {
		$modules = array_keys( $this->plugin->active_modules() );
		$out     = array();
		foreach ( $this->all() as $report ) {
			if ( '' !== $report->module && ! in_array( $report->module, $modules, true ) ) {
				continue;
			}
			if ( $report->money && ! $actor->sees_finance() ) {
				continue;
			}
			$out[] = $report;
		}
		return $out;
	}

	/**
	 * Runs one.
	 *
	 * @param Actor                $actor Who is asking.
	 * @param string               $key   Which report.
	 * @param array<string, mixed> $in    range, from, to, by, compare.
	 * @param bool                 $whole Every row, for a file; the screen
	 *                                    is sent the first SHOWN. An argument
	 *                                    rather than part of $in, which the
	 *                                    report's own endpoint passes on: it
	 *                                    must not be had round data_export.
	 * @return array<string, mixed>
	 * @throws ActionError When there is no such report, or it is not theirs to read.
	 */
	public function run( Actor $actor, string $key, array $in, bool $whole = false ): array {
		$report = $this->all()[ $key ] ?? null;
		if ( ! $report ) {
			throw ActionError::not_found();
		}
		if ( $report->money && ! $actor->sees_finance() ) {
			throw ActionError::forbidden();
		}
		// A report reads across the whole workspace by design — a total is
		// only a total if nothing was left out of it. So a narrowed scope
		// is refused rather than quietly served as "all": the one thing
		// that must not happen is somebody with `own` being handed the
		// workspace's figures and believing they are their own.
		if ( 'all' !== $actor->scope( 'reports' ) ) {
			throw ActionError::forbidden();
		}

		$home     = strtoupper( (string) $this->plugin->settings()->get( 'workspace', 'currency', 'USD' ) );
		$currency = strtoupper( trim( (string) ( $in['currency'] ?? '' ) ) );
		$used     = $this->used();
		if ( '' === $currency ) {
			// Not said: the workspace's own — unless all its money is in one
			// other currency, as it is for a studio that never changed the
			// setting, whose reports would otherwise all read nothing.
			$currency = ( 1 === count( $used ) && ! in_array( $home, $used, true ) ) ? $used[0] : $home;
		}
		if ( ! Currencies::exists( $currency ) ) {
			throw ActionError::validation( __( 'That is not a currency.', 'cliezoo' ) );
		}
		$in['currency'] = $currency;

		$fiscal = (int) $this->plugin->settings()->get( 'workspace', 'fiscal_year_start', 1 );
		$range  = Range::of( $in, $fiscal );
		$answer = ( $report->run )( $actor, array_merge( $in, array( 'range' => $range ) ) );

		// Asked for, and only then: comparing costs a second query, and
		// most readings of a report do not want one.
		// Not for "everything", nor for a report that ignores the range:
		// the earlier stretch was all of time again, and Before read the
		// same as the total (E-0083).
		$before = Range::before( $range );
		if ( ! empty( $in['compare'] ) && $report->ranged && '' !== $before['from'] && '' !== $before['to'] ) {
			$answer['before']   = ( $report->run )(
				$actor,
				array_merge( $in, array( 'range' => $before + array( 'label' => 'before' ) ) )
			)['totals'] ?? array();
			$answer['compared'] = $before;
		}

		// The screen shows the first rows, the totals having been added up
		// from all of them; the file asks for the whole.
		$rows = (array) ( $answer['rows'] ?? array() );
		if ( ! $whole && count( $rows ) > self::SHOWN ) {
			$answer['rows']  = array_slice( $rows, 0, self::SHOWN );
			$answer['shown'] = self::SHOWN;
			$answer['found'] = count( $rows );
		}

		$columns = $report->columns;
		if ( ! $actor->sees_finance() ) {
			// A report that is *about* money is refused outright, above.
			// This is the other kind: a report about hours or costs that
			// carries a money column beside them. The column is stripped
			// rather than the report refused, because "where the hours
			// went" is a fair question for somebody who may not see what
			// an hour is worth — and a total is as much of a leak as a
			// field, so the same rule has to reach the sums.
			$answer  = $this->without_money( $answer, $columns );
			$columns = array_values(
				array_filter(
					$columns,
					static fn( array $column ): bool => 'money' !== ( $column['type'] ?? '' )
				)
			);
		}

		return $answer + array(
			'key'        => $report->key,
			'label'      => $report->label,
			'columns'    => $columns,
			'range'      => $range,
			'currency'   => $currency,
			'currencies' => array_values( array_unique( array_merge( array( $home ), $used ) ) ),
		);
	}

	/**
	 * The currencies the workspace has money in.
	 *
	 * @return array<int, string>
	 */
	private function used(): array {
		global $wpdb;
		$tables = array();
		// Recurring schedules (Cliezoo Pro's) too: a studio whose only money is
		// in them read an empty recurring-revenue report in its home currency.
		foreach ( array( 'invoices', 'deals', 'documents', 'payments', 'expenses', 'time_entries', 'recurring_profiles' ) as $entity ) {
			if ( $this->plugin->entities()->has( $entity ) ) {
				$table = $this->plugin->entities()->get( $entity );
				// One without a trash is asked about its id, and not by it.
				$tables[] = array( $table->table(), $table->soft_delete ? 1 : 0, $table->soft_delete ? 'deleted_at' : 'id' );
			}
		}
		$args  = array_merge( ...$tables );
		$found = $tables ? (array) $wpdb->get_col( $wpdb->prepare( implode( ' UNION ', array_fill( 0, count( $tables ), "SELECT DISTINCT currency FROM %i WHERE ( %d = 0 OR %i IS NULL ) AND currency <> ''" ) ), $args ) ) : array(); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Cliezoo's own tables; array_fill() writes the rest of the placeholders.
		$found = array_map( 'strtoupper', array_map( 'strval', $found ) );
		sort( $found );
		return array_values( array_unique( $found ) );
	}

	/**
	 * The same answer with every money column taken out of it.
	 *
	 * @param array<string, mixed>             $answer  The answer.
	 * @param array<int, array<string, mixed>> $columns The report's columns.
	 * @return array<string, mixed>
	 */
	private function without_money( array $answer, array $columns ): array {
		$money = array();
		foreach ( $columns as $column ) {
			if ( 'money' === ( $column['type'] ?? '' ) ) {
				$money[] = (string) $column['key'];
			}
		}
		if ( ! $money ) {
			return $answer;
		}
		foreach ( array( 'rows', 'totals', 'before' ) as $part ) {
			if ( ! isset( $answer[ $part ] ) || ! is_array( $answer[ $part ] ) ) {
				continue;
			}
			if ( 'rows' === $part ) {
				$answer['rows'] = array_map(
					static fn( $row ): array => array_diff_key( (array) $row, array_flip( $money ) ),
					(array) $answer['rows']
				);
				continue;
			}
			$answer[ $part ] = array_diff_key( (array) $answer[ $part ], array_flip( $money ) );
		}
		return $answer;
	}

	/**
	 * A report as a CSV file.
	 *
	 * Not capped the way the screen is: somebody asking for the file wants
	 * the file.
	 *
	 * @param Actor                $actor Who is asking.
	 * @param string               $key   Which report.
	 * @param array<string, mixed> $in    range, from, to, by, format (csv, json, or one an add-on registered).
	 * @return array{name: string, csv: string, type: string, format: string}
	 * @throws ActionError When there is no such report.
	 */
	public function csv( Actor $actor, string $key, array $in ): array {
		$answer  = $this->run( $actor, $key, $in, true );
		$columns = (array) $answer['columns'];
		$rows    = array();
		foreach ( (array) $answer['rows'] as $row ) {
			$cells = array();
			foreach ( $columns as $column ) {
				$value = $row[ $column['key'] ] ?? '';
				// Money goes out in minor units as the plugin holds it: a
				// spreadsheet can divide, and a formatted "£1,234.56" in a
				// CSV is a number nothing can add up.
				$cells[] = is_scalar( $value ) ? (string) $value : '';
			}
			$rows[] = $cells;
		}

		$file = ExportFormats::write( (string) ( $in['format'] ?? 'csv' ), $key . '-' . gmdate( 'Y-m-d' ), array_map( 'strval', array_column( $columns, 'label' ) ), $rows );
		// Written down like every other export: a report taken away in a
		// file left nothing in the audit log.
		do_action(
			'cliezoo_audit',
			'report_exported',
			array(
				'report' => $key,
				'format' => (string) $file['format'],
				'rows'   => count( $rows ),
			)
		);
		return array(
			'name'   => $file['name'],
			// Called "csv" for the screens that read it as that; it is the
			// file's contents in whichever format was asked for.
			'csv'    => $file['contents'],
			'type'   => $file['type'],
			'format' => $file['format'],
		);
	}
}
