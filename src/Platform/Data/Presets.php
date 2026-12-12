<?php
/**
 * Mappings for the files other tools hand you.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Data;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Column names as the tools people are leaving actually write them.
 *
 * A preset is a starting mapping, not a separate importer. Writing one importer
 * per competitor would be several copies of the same row-by-row work, each
 * drifting from the others; a preset is the twelve lines of knowledge that are
 * genuinely different — what they call their columns.
 *
 * It fills the mapping in and then gets out of the way: every preset is shown
 * as an ordinary mapping somebody can correct before the preview, because a
 * tool that has renamed a column since is a preset that would otherwise fail
 * silently.
 */
final class Presets {

	/**
	 * Every preset, by the tool it is for.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		$presets = array(
			array(
				'id'      => 'clientmanager.clients',
				'tool'    => __( 'ClientManager', 'cliezoo' ),
				'entity'  => 'clients',
				'label'   => __( 'ClientManager clients (CSV)', 'cliezoo' ),
				'mapping' => array(
					'Client Name' => 'name',
					'Legal Name'  => 'legal_name',
					'Email'       => 'email',
					'Phone'       => 'phone',
					'Website'     => 'website',
					'VAT Number'  => 'tax_number',
					'Currency'    => 'currency',
					'Industry'    => 'industry',
					'Notes'       => 'description',
				),
			),
			array(
				'id'      => 'clientmanager.contacts',
				'tool'    => __( 'ClientManager', 'cliezoo' ),
				'entity'  => 'contacts',
				'label'   => __( 'ClientManager contacts (CSV)', 'cliezoo' ),
				'mapping' => array(
					'Full Name' => 'name',
					'Email'     => 'email',
					'Phone'     => 'phone',
					'Job Title' => 'job_title',
					'Client'    => 'client_id',
				),
			),
			array(
				'id'      => 'kitchen.clients',
				'tool'    => __( 'Kitchen', 'cliezoo' ),
				'entity'  => 'clients',
				'label'   => __( 'Kitchen customers (JSON export)', 'cliezoo' ),
				'mapping' => array(
					'company'  => 'name',
					'email'    => 'email',
					'phone'    => 'phone',
					'website'  => 'website',
					'vat_id'   => 'tax_number',
					'currency' => 'currency',
				),
			),
			array(
				'id'      => 'kitchen.projects',
				'tool'    => __( 'Kitchen', 'cliezoo' ),
				'entity'  => 'projects',
				'label'   => __( 'Kitchen projects (JSON export)', 'cliezoo' ),
				'mapping' => array(
					'title'    => 'name',
					'customer' => 'client_id',
					'starts'   => 'start_date',
					'ends'     => 'due_date',
					'budget'   => 'budget',
				),
			),
			array(
				'id'      => 'generic.leads',
				'tool'    => __( 'A spreadsheet', 'cliezoo' ),
				'entity'  => 'leads',
				'label'   => __( 'Leads from a spreadsheet', 'cliezoo' ),
				'mapping' => array(
					'Name'    => 'name',
					'Email'   => 'email',
					'Phone'   => 'phone',
					'Company' => 'business_name',
					'Source'  => 'source',
					'Notes'   => 'notes',
				),
			),
			array(
				'id'      => 'generic.invoices',
				'tool'    => __( 'A spreadsheet', 'cliezoo' ),
				'entity'  => 'invoices',
				'label'   => __( 'Invoices from a spreadsheet', 'cliezoo' ),
				'mapping' => array(
					'Client'     => 'client',
					'Invoice #'  => 'number',
					'Issue Date' => 'issue_date',
					'Due Date'   => 'due_date',
					'Currency'   => 'currency',
					'Total'      => 'total',
					'Paid'       => 'paid',
					'Paid Date'  => 'paid_on',
				),
			),
		);

		/**
		 * The mappings offered for files from other tools.
		 *
		 * @param array $presets Presets.
		 */
		return (array) apply_filters( 'cliezoo_import_presets', $presets );
	}

	/**
	 * The presets for one kind of record.
	 *
	 * @param string $entity Entity name.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_entity( string $entity ): array {
		return array_values(
			array_filter(
				$this->all(),
				static fn( array $one ): bool => $entity === (string) $one['entity']
			)
		);
	}
}
