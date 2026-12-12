<?php
/**
 * The editable lists the calendar uses.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Calendar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What kinds of time off there are.
 *
 * A list a workspace edits rather than an enum in code: what counts as leave
 * differs by country and by contract, and a fixed list would be wrong almost
 * everywhere. The seeds are a starting point.
 */
final class Lists {

	/**
	 * Adds the calendar's lists to the workspace's editable lists.
	 *
	 * @param array<string, array<string, mixed>> $lists Lists so far.
	 * @return array<string, array<string, mixed>>
	 */
	public static function declare_lists( array $lists ): array {
		$lists['time_off_kind'] = array(
			'label' => __( 'Kinds of time off', 'cliezoo' ),
			'seeds' => array(
				array( 'holiday', __( 'Holiday', 'cliezoo' ), '#38BDF8' ),
				array( 'sick', __( 'Sick', 'cliezoo' ), '#F59E0B' ),
				array( 'public_holiday', __( 'Public holiday', 'cliezoo' ), '#A78BFA' ),
				array( 'parental', __( 'Parental leave', 'cliezoo' ), '#22C55E' ),
				array( 'unpaid', __( 'Unpaid', 'cliezoo' ), '#64748B' ),
				array( 'other', __( 'Something else', 'cliezoo' ), '#94A3B8' ),
			),
		);

		return $lists;
	}
}
