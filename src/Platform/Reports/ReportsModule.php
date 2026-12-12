<?php
/**
 * The report library.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Reports;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reports have no tables of their own.
 *
 * Every one of them is a question about records that already exist, so a
 * report is a query and a shape rather than a thing to store. That is also
 * why turning the module off loses nothing: there is nothing in it but the
 * questions.
 */
final class ReportsModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'reports';
	}

	/**
	 * {@inheritDoc}
	 */
	public function switchable(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function entities(): array {
		return array();
	}

	/**
	 * Registers the service and its actions.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( Reports::class, static fn(): Reports => new Reports( $plugin ) );

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				$reports = static fn(): Reports => $plugin->get( Reports::class );
				$reader  = static fn( Actor $actor ): bool =>
					$actor->is_staff() && 'none' !== $actor->scope( 'reports' );
				$asking  = array(
					'range'    => array(
						'type'    => 'string',
						'default' => 'this_month',
						'enum'    => Range::words(),
					),
					'from'     => Op::str( 10 ),
					'to'       => Op::str( 10 ),
					'by'       => Op::str( 70 ),
					// Which currency the money is read in; the workspace's when
					// not said. Pounds and euros are never added together.
					'currency' => Op::str( 3 ),
					'compare'  => array(
						'type'    => 'boolean',
						'default' => false,
					),
				);

				$registry->add(
					Op::make( 'reports.list', __( 'The report library', 'cliezoo' ) )
						->describe(
							__(
								'Every report this site can answer, for this person. One somebody may not read is left out rather than listed and emptied.',
								'cliezoo'
							)
						)
						->allow( $reader )
						->run(
							static fn( Actor $actor ): array => array(
								'reports' => array_map(
									static fn( Report $report ): array => $report->describe(),
									$reports()->for_actor( $actor )
								),
							)
						)
						->rest( 'GET', '/reports' )
						->readonly()
						// Which questions this site can answer, so an agent
						// asks one of those rather than inventing a number.
						->with( array( 'mcp' => 'read' ) )
				);

				$registry->add(
					Op::make( 'reports.run', __( 'Run a report', 'cliezoo' ) )
						->describe(
							__(
								'Answers one question over a stretch of days. "This year" means what the workspace means by it, not what a calendar does.',
								'cliezoo'
							)
						)
						->input( array( 'key' => Op::str( 60, true ) ) + $asking )
						->allow( $reader )
						->run(
							static fn( Actor $actor, array $in ): array => $reports()->run(
								$actor,
								(string) $in['key'],
								$in
							)
						)
						->rest( 'GET', '/reports/(?P<key>[a-z0-9-]{2,60})' )
						->readonly()
						// One report by its key — revenue, what is owed and
						// how old it is, hours, the pipeline. A tool per
						// report would be twenty tools that all run this.
						->with( array( 'mcp' => 'read' ) )
				);

				$registry->add(
					Op::make( 'reports.export', __( 'Take a report away', 'cliezoo' ) )
						->describe(
							__(
								'The same answer as a CSV file. Money is written in minor units, because a spreadsheet can divide and a formatted amount is a number nothing can add up.',
								'cliezoo'
							)
						)
						->input(
							array(
								'key'    => Op::str( 60, true ),
								// csv, json, or a format an add-on registered.
								'format' => Op::str( 20 ),
							) + $asking
						)
						->allow(
							static fn( Actor $actor ): bool =>
								$actor->is_staff() && 'none' !== $actor->scope( 'reports' )
								&& $actor->allows( 'data_export' )
						)
						->run(
							static fn( Actor $actor, array $in ): array => $reports()->csv(
								$actor,
								(string) $in['key'],
								$in
							)
						)
						->rest( 'GET', '/reports/(?P<key>[a-z0-9-]{2,60})/export' )
						->readonly()
				);
			}
		);
	}
}
