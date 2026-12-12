<?php
/**
 * The editable lists this module owns.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Boards;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Task type and sub-type (cliezoo.md §6.16). They are lists rather than
 * enums because every studio names its own work differently, and a field
 * somebody cannot rename is a field they will not use.
 */
final class Lists {

	/**
	 * Declares them with their seeds.
	 *
	 * @param array<string, array{label: string, seeds: array<int, array<int, string>>}> $lists Lists.
	 * @return array<string, array{label: string, seeds: array<int, array<int, string>>}>
	 */
	public static function declare_lists( array $lists ): array {
		$lists['task_type']    = array(
			'label' => __( 'Task type', 'cliezoo' ),
			'seeds' => array(
				array( 'general', __( 'General', 'cliezoo' ), '#64748B' ),
				array( 'design', __( 'Design', 'cliezoo' ), '#8B5CF6' ),
				array( 'development', __( 'Development', 'cliezoo' ), '#0458FB' ),
				array( 'content', __( 'Content', 'cliezoo' ), '#0EA5E9' ),
				array( 'bug', __( 'Bug', 'cliezoo' ), '#DC2626' ),
				array( 'admin', __( 'Admin', 'cliezoo' ), '#A16207' ),
			),
		);
		$lists['task_subtype'] = array(
			'label' => __( 'Task sub-type', 'cliezoo' ),
			'seeds' => array(
				// A sub-type can belong to some types only (C-0328): a
				// revision is of a design, a build or some words, not of an
				// admin errand. None named means every type.
				array( 'general', __( 'General', 'cliezoo' ) ),
				array( 'revision', __( 'Revision', 'cliezoo' ), null, array( 'for' => array( 'design', 'development', 'content' ) ) ),
				array( 'review', __( 'Review', 'cliezoo' ) ),
				array( 'research', __( 'Research', 'cliezoo' ) ),
				array( 'fix', __( 'Fix', 'cliezoo' ), null, array( 'for' => array( 'bug', 'development' ) ) ),
			),
		);
		return $lists;
	}
}
