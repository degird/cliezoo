<?php
/**
 * The portal's sections.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Portal;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The PortalSectionRegistry (Blueprint §19): the parts of a client portal
 * whose access can be set per client, each `view` or `edit`.
 *
 * Free registers the sections it has; Pro and add-ons add theirs through
 * `cliezoo_register_portal_sections`, so a portal setting, a preset and the
 * policy all learn about a new section from one place instead of a fixed
 * list. The app mirrors this in its `portal sections` registry.
 */
final class PortalSectionRegistry {

	/**
	 * Sections by id.
	 *
	 * @var array<string, array{id: string, label: string, module: string, default: string, order: int}>
	 */
	private array $sections = array();

	/**
	 * Registers the Free sections, then lets others add theirs.
	 */
	public function __construct() {
		$this->register_free();
		/**
		 * Register more portal sections.
		 *
		 * @param PortalSectionRegistry $registry Registry.
		 */
		do_action( 'cliezoo_register_portal_sections', $this );
	}

	/**
	 * Adds (or replaces) a section.
	 *
	 * @param string               $id      Section id (a-z, 0-9, _).
	 * @param array<string, mixed> $section label, module (defaults to the id), default ('view'|'edit'), order.
	 * @return void
	 * @throws \InvalidArgumentException On a bad id.
	 */
	public function add( string $id, array $section ): void {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,39}$/', $id ) ) {
			throw new \InvalidArgumentException( 'A portal section id is lower-case letters, digits and underscores.' );
		}
		$this->sections[ $id ] = array(
			'id'      => $id,
			'label'   => (string) ( $section['label'] ?? $id ),
			'module'  => (string) ( $section['module'] ?? $id ),
			'default' => 'edit' === ( $section['default'] ?? 'view' ) ? 'edit' : 'view',
			'order'   => (int) ( $section['order'] ?? 100 ),
		);
	}

	/**
	 * Removes a section.
	 *
	 * @param string $id Section id.
	 * @return void
	 */
	public function remove( string $id ): void {
		unset( $this->sections[ $id ] );
	}

	/**
	 * A section.
	 *
	 * @param string $id Section id.
	 * @return array{id: string, label: string, module: string, default: string, order: int}|null
	 */
	public function get( string $id ): ?array {
		return $this->sections[ $id ] ?? null;
	}

	/**
	 * Every section, in order.
	 *
	 * @return array<int, array{id: string, label: string, module: string, default: string, order: int}>
	 */
	public function all(): array {
		$all = array_values( $this->sections );
		usort( $all, static fn( array $a, array $b ): int => $a['order'] === $b['order'] ? strcmp( $a['id'], $b['id'] ) : $a['order'] <=> $b['order'] );
		return $all;
	}

	/**
	 * Section ids, in order.
	 *
	 * @return string[]
	 */
	public function ids(): array {
		return array_column( $this->all(), 'id' );
	}

	/**
	 * What each section is set to when nobody has chosen.
	 *
	 * @return array<string, string> id => view|edit.
	 */
	public function defaults(): array {
		return array_column( $this->all(), 'default', 'id' );
	}

	/**
	 * The Free sections: the order and defaults the portal has always had.
	 * Talking to the team and asking for work are what a portal is for, so
	 * those two are `edit` unless told otherwise.
	 *
	 * @return void
	 */
	private function register_free(): void {
		$free  = array(
			'projects'      => __( 'Projects', 'cliezoo' ),
			'tasks'         => __( 'Tasks', 'cliezoo' ),
			'milestones'    => __( 'Milestones', 'cliezoo' ),
			'files'         => __( 'Files', 'cliezoo' ),
			'conversations' => __( 'Conversations', 'cliezoo' ),
			'documents'     => __( 'Documents', 'cliezoo' ),
			'invoices'      => __( 'Invoices', 'cliezoo' ),
			'docs'          => __( 'Docs', 'cliezoo' ),
		);
		$order = 0;
		foreach ( $free as $id => $label ) {
			$order += 10;
			$this->add(
				$id,
				array(
					'label'   => $label,
					'default' => 'conversations' === $id ? 'edit' : 'view',
					'order'   => $order,
				)
			);
		}
	}
}
