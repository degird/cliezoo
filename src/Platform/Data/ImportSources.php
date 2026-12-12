<?php
/**
 * The tools a studio can bring its records from.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Data;

use Cliezoo\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One entry per tool: what it is called, which files it hands you, and the
 * mappings that know its column names (Presets). Every file still goes
 * through the one Importer — a source is what the screen offers, never a
 * second copy of the row-by-row work.
 */
final class ImportSources {

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Every source, with its presets.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function all(): array {
		$sources = array(
			'spreadsheet'   => array(
				'label'   => __( 'A spreadsheet', 'cliezoo' ),
				'formats' => array( 'csv' ),
			),
			'clientmanager' => array(
				'label'   => __( 'ClientManager', 'cliezoo' ),
				'formats' => array( 'csv' ),
			),
			'kitchen'       => array(
				'label'   => __( 'Kitchen', 'cliezoo' ),
				'formats' => array( 'json' ),
			),
		);

		/**
		 * The tools records can be brought from: id => label and formats
		 * (csv, json). Their mappings come from cliezoo_import_presets,
		 * by the part of each preset's id before the dot.
		 *
		 * @param array $sources Source id => description.
		 */
		$sources = (array) apply_filters( 'cliezoo_import_sources', $sources );

		$presets = $this->plugin->get( Presets::class )->all();
		$out     = array();
		foreach ( $sources as $id => $source ) {
			if ( ! is_array( $source ) || '' === (string) ( $source['label'] ?? '' ) ) {
				continue;
			}
			$id                     = sanitize_key( (string) $id );
			$out[ $id ]             = array(
				'id'       => $id,
				'label'    => (string) $source['label'],
				'formats'  => array_values( array_intersect( array( 'csv', 'json' ), (array) ( $source['formats'] ?? array() ) ) ),
				'presets'  => array_values(
					array_filter(
						$presets,
						static fn( array $one ): bool => self::source_of( (string) $one['id'] ) === $id
					)
				),
				'entities' => array(),
			);
			$out[ $id ]['entities'] = array_values( array_unique( array_column( $out[ $id ]['presets'], 'entity' ) ) );
		}
		return $out;
	}

	/**
	 * The source a preset belongs to: the part of its id before the dot
	 * ("generic" presets are a spreadsheet's).
	 *
	 * @param string $preset A preset id, such as kitchen.clients.
	 * @return string
	 */
	public static function source_of( string $preset ): string {
		$tool = (string) strtok( $preset, '.' );
		return 'generic' === $tool ? 'spreadsheet' : sanitize_key( $tool );
	}
}
