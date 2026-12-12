<?php
/**
 * Getting data in, and getting all of it out again.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Data;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\Field;
use Cliezoo\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One importer for every kind of record, rather than one per module.
 *
 * A studio arriving from somewhere else has a spreadsheet, and the spreadsheet
 * never has our column names in it. So the mapping is the feature: which of
 * their columns is which of ours, shown back as a preview of exactly what would
 * happen to every row, and only then done. An import that surprises somebody is
 * an import they have to undo by hand, one record at a time.
 *
 * Which is why undo exists, and why it is honest: what the import created is
 * put in the bin, and what it changed is put back to what it said before —
 * which means keeping the before, which is what the batch stores.
 */
final class DataModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'data';
	}

	/**
	 * {@inheritDoc}
	 */
	public function switchable(): bool {
		return false;
	}

	/**
	 * The kinds of record a spreadsheet can make, and how a row is matched.
	 *
	 * Deliberately a short list. Every one of these is something a studio
	 * plausibly has a thousand of somewhere else; invoices are not on it,
	 * because an invoice carries a number in a series, lines that have to add
	 * up, and a tax position — and a spreadsheet of those imported wrongly is
	 * a set of books nobody can trust.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function importable(): array {
		$kinds = array(
			'clients'      => array(
				'label' => __( 'Clients', 'cliezoo' ),
				'match' => 'name',
			),
			'contacts'     => array(
				'label' => __( 'Contacts', 'cliezoo' ),
				'match' => 'email',
			),
			'leads'        => array(
				'label' => __( 'Leads', 'cliezoo' ),
				'match' => 'email',
			),
			'deals'        => array(
				'label' => __( 'Deals', 'cliezoo' ),
				'match' => 'name',
			),
			'projects'     => array(
				'label' => __( 'Projects', 'cliezoo' ),
				'match' => 'name',
			),
			'tasks'        => array(
				'label' => __( 'Tasks', 'cliezoo' ),
				'match' => 'title',
			),
			// Hours have nothing that says "already here", so every
			// row is a new one.
			'time_entries' => array(
				'label' => __( 'Time', 'cliezoo' ),
				'match' => '',
			),
			// Invoices made elsewhere, kept with their own numbers and
			// finalised on arrival (InvoiceImport), never made as drafts.
			'invoices'     => array(
				'label' => __( 'Invoices made elsewhere', 'cliezoo' ),
				'match' => 'number',
			),
		);

		/**
		 * The kinds of record that can be imported.
		 *
		 * @param array $kinds Entity name => label and match column.
		 */
		return (array) apply_filters( 'cliezoo_importable', $kinds );
	}

	/**
	 * {@inheritDoc}
	 */
	public function entities(): array {
		return array(
			( new Entity(
				'imports',
				array(
					'entity'    => Field::text( 40 )->required()->filterable()->label( __( 'What was imported', 'cliezoo' ) ),
					'source'    => Field::text( 60 )->label( __( 'Where from', 'cliezoo' ) ),
					'mapping'   => Field::json()->label( __( 'How the columns were read', 'cliezoo' ) ),
					'made'      => Field::int()->default( 0 )->label( __( 'Created', 'cliezoo' ) ),
					'changed'   => Field::int()->default( 0 )->label( __( 'Corrected', 'cliezoo' ) ),
					// Not 'left': the word is reserved, and a column called that
					// is a table that cannot be created.
					'untouched' => Field::int()->default( 0 )->label( __( 'Left alone', 'cliezoo' ) ),
					// What to put back, and what to bin, if somebody undoes
					// it. Hidden: it is a copy of records, not a column.
					'changes'   => Field::json()->hidden(),
					// Staging while a big file arrives in parts, running while
					// the parts are imported in the background, then done.
					// Only the importer moves it.
					'status'    => Field::enum( array( 'staging', 'running', 'done', 'undone' ) )->default( 'done' )->readonly()->filterable()->label( __( 'Status', 'cliezoo' ) ),
					// How far a background import has got: rows in the file,
					// rows handed over, rows imported.
					'total'     => Field::int()->default( 0 )->readonly()->label( __( 'Rows', 'cliezoo' ) ),
					'received'  => Field::int()->default( 0 )->readonly(),
					'done_rows' => Field::int()->default( 0 )->readonly()->label( __( 'Rows imported', 'cliezoo' ) ),
					// Every row left out and why, for the report of them; and
					// how it was asked to match and correct.
					'refused'   => Field::json()->hidden(),
					'options'   => Field::json()->hidden(),
					'undone_at' => Field::datetime()->readonly()->label( __( 'Undone', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'   => 'settings',
					'title_field'  => 'entity',
					'default_sort' => '-created_at',
					'soft_delete'  => false,
					'label'        => __( 'Import', 'cliezoo' ),
					'plural_label' => __( 'Imports', 'cliezoo' ),
				)
			),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( Importer::class, static fn(): Importer => new Importer( $plugin ) );
		$plugin->container()->set( Presets::class, static fn(): Presets => new Presets() );
		$plugin->container()->set( ImportSources::class, static fn(): ImportSources => new ImportSources( $plugin ) );
		$plugin->container()->set( WorkspaceExport::class, static fn(): WorkspaceExport => new WorkspaceExport( $plugin ) );
		$plugin->container()->set( EraseAll::class, static fn(): EraseAll => new EraseAll( $plugin ) );
		$plugin->container()->set( BackgroundImport::class, static fn(): BackgroundImport => new BackgroundImport( $plugin ) );
		$plugin->get( BackgroundImport::class )->hooks();
		$plugin->get( WorkspaceExport::class )->hooks();

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				DataActions::register( $registry, $plugin );
			}
		);
	}
}
