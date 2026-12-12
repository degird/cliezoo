<?php
/**
 * Importing, exporting, and emptying the workspace.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Data;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The three things a studio does with all of its data at once.
 */
final class DataActions {

	/**
	 * Registers them.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$importer = static fn(): Importer => $plugin->get( Importer::class );
		$presets  = static fn(): Presets => $plugin->get( Presets::class );
		$export   = static fn(): WorkspaceExport => $plugin->get( WorkspaceExport::class );
		$erase    = static fn(): EraseAll => $plugin->get( EraseAll::class );

		$may_import = static fn( Actor $actor ): bool =>
			$actor->is_staff() && $actor->can_write()
			&& ( $actor->is_admin() || $actor->allows( 'data_import' ) );
		$may_export = static fn( Actor $actor ): bool =>
			$actor->is_staff() && ( $actor->is_admin() || $actor->allows( 'data_export' ) );

		$rows = array(
			'type'    => 'array',
			'items'   => array( 'type' => 'object' ),
			'default' => array(),
		);

		$registry->add(
			Op::make( 'import.what_can_be_imported', __( 'What a spreadsheet can make', 'cliezoo' ) )
				->describe(
					__(
						'The kinds of record a spreadsheet can make, the columns each one has, and the mappings we already know for files other tools hand you.',
						'cliezoo'
					)
				)
				->input( array( 'entity' => Op::str( 40 ) ) )
				->allow( $may_import )
				->run(
					static function ( Actor $actor, array $in ) use ( $importer, $presets, $plugin ): array {
						$kind = (string) ( $in['entity'] ?? '' );
						$out  = array(
							'kinds'   => array_map(
								static fn( string $id, array $about ): array => array(
									'id'    => $id,
									'label' => (string) $about['label'],
									'match' => (string) $about['match'],
								),
								array_keys( DataModule::importable() ),
								array_values( DataModule::importable() )
							),
							// The tools a file can come from, and what each knows.
							'sources' => array_values( $plugin->get( ImportSources::class )->all() ),
						);
						if ( '' !== $kind ) {
							$out           += $importer()->columns( $actor, $kind );
							$out['presets'] = $presets()->for_entity( $kind );
						}
						return $out;
					}
				)
				->rest( 'GET', '/import/columns' )
				->readonly()
		);

		$registry->add(
			Op::make( 'import.preview', __( 'What an import would do', 'cliezoo' ) )
				->describe(
					__(
						'Runs the import without writing anything and says, row by row, what would be made, corrected or left and why. The same code does the preview and the import, so a preview cannot promise one thing and the import do another.',
						'cliezoo'
					)
				)
				->input(
					array(
						'entity'  => Op::str( 40, true ),
						'rows'    => $rows,
						'mapping' => array(
							'type'    => 'object',
							'default' => array(),
						),
						'match'   => Op::str( 40 ),
						'update'  => array(
							'type'    => 'boolean',
							'default' => false,
						),
					)
				)
				->allow( $may_import )
				->run(
					static fn( Actor $actor, array $in ): array => $importer()->preview(
						$actor,
						(string) $in['entity'],
						(array) ( $in['rows'] ?? array() ),
						$in
					)
				)
				->rest( 'POST', '/import/preview' )
		);

		$registry->add(
			Op::make( 'import.run', __( 'Import a spreadsheet', 'cliezoo' ) )
				->describe(
					__(
						'Makes the records, and keeps what it would take to put them back: what it created goes in the bin on undo, and what it corrected goes back to what it said before.',
						'cliezoo'
					)
				)
				->input(
					array(
						'entity'  => Op::str( 40, true ),
						'rows'    => $rows,
						'mapping' => array(
							'type'    => 'object',
							'default' => array(),
						),
						'match'   => Op::str( 40 ),
						'update'  => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'source'  => Op::str( 60 ),
					)
				)
				->allow( $may_import )
				->run(
					static fn( Actor $actor, array $in ): array => $importer()->run(
						$actor,
						(string) $in['entity'],
						(array) ( $in['rows'] ?? array() ),
						$in
					)
				)
				->rest( 'POST', '/import' )
		);

		// A list written to a spreadsheet in the browser is written down here:
		// the file was made on the screen, and the audit log never heard of
		// it (E-0202).
		$registry->add(
			Op::make( 'export.noted', __( 'Write down a list exported', 'cliezoo' ) )
				->input(
					array(
						'entity' => array(
							'type'     => 'string',
							'pattern'  => '^[a-z_]{2,60}$',
							'required' => true,
						),
						'rows'   => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
					)
				)
				->allow( static fn( Actor $a ): bool => $a->is_staff() )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin ): array {
						$entity = (string) $in['entity'];
						if ( ! $plugin->entities()->has( $entity ) || ! $plugin->policy()->can( $actor, 'view', $plugin->entities()->get( $entity ) ) ) {
							throw \Cliezoo\Core\Actions\ActionError::forbidden();
						}
						do_action(
							'cliezoo_audit',
							'list_exported',
							array(
								'object_type' => $entity,
								'rows'        => (int) ( $in['rows'] ?? 0 ),
							)
						);
						return array( 'noted' => true );
					}
				)
				->rest( 'POST', '/exports/noted' )
				->with( array( 'ability' => false ) )
		);

		$registry->add(
			Op::make( 'import.undo', __( 'Put an import back', 'cliezoo' ) )
				->describe(
					__(
						'Bins what the import created and restores what it corrected. The bin rather than gone, because an undo that destroys a record somebody has since worked on is worse than the import was.',
						'cliezoo'
					)
				)
				->input( array( 'uid' => Op::uid() ) )
				->allow( $may_import )
				->run(
					static fn( Actor $actor, array $in ): array => $importer()->undo( $actor, (string) $in['uid'] )
				)
				->rest( 'POST', '/imports/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/undo' )
		);

		$background = static fn(): BackgroundImport => $plugin->get( BackgroundImport::class );

		$registry->add(
			Op::make( 'import.open', __( 'Start importing a big file', 'cliezoo' ) )
				->describe(
					__(
						'For a file too big for one import: says how many rows are coming and how they are to be read, and hands back the import that the rows are then sent to in parts.',
						'cliezoo'
					)
				)
				->input(
					array(
						'entity'  => Op::str( 40, true ),
						'total'   => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'required' => true,
						),
						'mapping' => array(
							'type'    => 'object',
							'default' => array(),
						),
						'match'   => Op::str( 40 ),
						'update'  => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'source'  => Op::str( 60 ),
					)
				)
				->allow( $may_import )
				->run( static fn( Actor $actor, array $in ): array => $background()->open( $actor, (string) $in['entity'], $in ) )
				->rest( 'POST', '/import/background' )
				// A file handed over in parts is a person's upload, not an agent's:
				// an agent imports through import.run, under its bulk cap.
				->with( array( 'ability' => false ) )
		);

		$registry->add(
			Op::make( 'import.add_rows', __( 'Send part of a big file', 'cliezoo' ) )
				->describe( __( 'One part of the file, in order, from the row the server says it has.', 'cliezoo' ) )
				->input(
					array(
						'uid'    => Op::uid(),
						'offset' => array(
							'type'     => 'integer',
							'minimum'  => 0,
							'required' => true,
						),
						'rows'   => $rows,
					)
				)
				->allow( $may_import )
				->run( static fn( Actor $actor, array $in ): array => $background()->add( $actor, (string) $in['uid'], (int) $in['offset'], (array) ( $in['rows'] ?? array() ) ) )
				->rest( 'POST', '/import/background/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/rows' )
				// A file handed over in parts is a person's upload, not an agent's:
				// an agent imports through import.run, under its bulk cap.
				->with( array( 'ability' => false ) )
		);

		$registry->add(
			Op::make( 'import.start', __( 'Import a big file in the background', 'cliezoo' ) )
				->describe( __( 'Every part is in: the rows are imported a part at a time in the background, and the person who started it is told when it has finished.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $may_import )
				->run( static fn( Actor $actor, array $in ): array => $background()->start( $actor, (string) $in['uid'] ) )
				->rest( 'POST', '/import/background/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/start' )
				// A file handed over in parts is a person's upload, not an agent's:
				// an agent imports through import.run, under its bulk cap.
				->with( array( 'ability' => false ) )
		);

		$registry->add(
			Op::make( 'import.progress', __( 'How far an import has got', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $may_import )
				->run( static fn( Actor $actor, array $in ): array => $background()->status( $actor, (string) $in['uid'] ) )
				->rest( 'GET', '/import/background/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})' )
				->readonly()
		);

		$registry->add(
			Op::make( 'import.left_out', __( 'The rows an import left out', 'cliezoo' ) )
				->describe( __( 'Every row an import left out and why, as CSV, to correct and import again.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( $may_import )
				->run( static fn( Actor $actor, array $in ): array => $background()->refused_csv( $actor, (string) $in['uid'] ) )
				->rest( 'GET', '/imports/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/left-out.csv' )
				->readonly()
		);

		$registry->add(
			Op::make( 'workspace.export', __( 'Export the whole workspace', 'cliezoo' ) )
				->describe(
					__(
						'Every record this plugin holds, as JSON, with the settings beside them. Secrets are left out and files are named rather than included. The point of it is leaving: a studio that cannot get its work out of a tool is held by it.',
						'cliezoo'
					)
				)
				->allow( $may_export )
				->run(
					static fn( Actor $actor ): array => $export()->everything( $actor )
				)
				->rest( 'POST', '/export/workspace' )
		);

		$registry->add(
			Op::make( 'workspace.export_later', __( 'Export the whole workspace in the background', 'cliezoo' ) )
				->describe(
					__(
						'Makes the whole-workspace export in the background and tells the person who asked — in the app and by email — with a link to sign in and take it, kept for seven days. Once a day.',
						'cliezoo'
					)
				)
				->allow( $may_export )
				->run( static fn( Actor $actor ): array => $export()->later( $actor ) )
				->rest( 'POST', '/export/workspace/later' )
		);

		$registry->add(
			Op::make( 'workspace.export_file', __( 'Take a workspace export made in the background', 'cliezoo' ) )
				->input( array( 'token' => Op::str( 32, true ) ) )
				->allow( $may_export )
				->run( static fn( Actor $actor, array $in ): array => $export()->file( $actor, (string) $in['token'] ) )
				->rest( 'GET', '/export/workspace/file' )
				->readonly()
		);

		$registry->add(
			Op::make( 'workspace.erase_preview', __( 'What emptying would remove', 'cliezoo' ) )
				->describe(
					__( 'How many of everything there are, and the phrase that has to be typed to empty the workspace.', 'cliezoo' )
				)
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() && 'owner' === $actor->role )
				->run(
					static fn( Actor $actor ): array => $erase()->what_it_would_take( $actor )
				)
				->rest( 'GET', '/settings/erase-all-data' )
				->readonly()
		);

		$registry->add(
			Op::make( 'workspace.erase', __( 'Empty the workspace', 'cliezoo' ) )
				->describe(
					__(
						'Deletes every Cliezoo record on this site. Owners only, and only after typing the workspace’s own name: somebody who cannot name what they are emptying is not looking at what they think they are. Nothing is kept — this is not the bin.',
						'cliezoo'
					)
				)
				->input( array( 'phrase' => Op::str( 190, true ) ) )
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() && 'owner' === $actor->role )
				->run(
					static fn( Actor $actor, array $in ): array => $erase()->erase( $actor, (string) $in['phrase'] )
				)
				->rest( 'POST', '/settings/erase-all-data' )
		);
	}
}
