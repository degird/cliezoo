<?php
/**
 * The editable lists projects use.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Projects;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What kind of project it is, and where it stands. Both are lists a
 * workspace edits: an agency's categories are not a builder's, and a
 * status people cannot rename is a status they work around (cliezoo.md
 * §6.14).
 */
final class Lists {

	/**
	 * Adds the project lists.
	 *
	 * @param array<string, array<string, mixed>> $lists Lists so far.
	 * @return array<string, array<string, mixed>>
	 */
	public static function declare_lists( array $lists ): array {
		$lists['project_status']   = array(
			'label' => __( 'Project statuses', 'cliezoo' ),
			'seeds' => array(
				array( 'planned', __( 'Planned', 'cliezoo' ), '#94A3B8' ),
				array( 'active', __( 'Active', 'cliezoo' ), '#22C55E' ),
				array( 'on_hold', __( 'On hold', 'cliezoo' ), '#F59E0B' ),
				array( 'completed', __( 'Completed', 'cliezoo' ), '#0EA5E9' ),
				array( 'cancelled', __( 'Cancelled', 'cliezoo' ), '#EF4444' ),
			),
		);
		$lists['project_category'] = array(
			'label' => __( 'Project categories', 'cliezoo' ),
			'seeds' => array(
				array( 'web_design', __( 'Web design', 'cliezoo' ) ),
				array( 'app_development', __( 'App development', 'cliezoo' ) ),
				array( 'ecommerce', __( 'E-commerce', 'cliezoo' ) ),
				array( 'branding', __( 'Branding', 'cliezoo' ) ),
				array( 'seo', __( 'SEO', 'cliezoo' ) ),
				array( 'content', __( 'Content writing', 'cliezoo' ) ),
				array( 'video', __( 'Video', 'cliezoo' ) ),
				array( 'retainer', __( 'Retainer', 'cliezoo' ) ),
				array( 'maintenance', __( 'Maintenance', 'cliezoo' ) ),
				array( 'consulting', __( 'Consulting', 'cliezoo' ) ),
				array( 'internal', __( 'Internal', 'cliezoo' ) ),
				array( 'other', __( 'Other', 'cliezoo' ) ),
			),
		);
		return $lists;
	}
}
