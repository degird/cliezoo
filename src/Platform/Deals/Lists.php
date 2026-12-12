<?php
/**
 * The editable list deals add.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Deals;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What kind of work a deal is for.
 *
 * A studio's kinds of work are its own — "brand", "website", "retainer",
 * "photography" — and they are the thing a sales report is most usefully cut
 * by, because "we win websites and lose rebrands" is a decision about what to
 * pitch for. So it is a list a workspace edits rather than an enum.
 *
 * The source is deliberately *not* declared here: deals share the one
 * `lead_source` list with leads, so "where does our work come from" can be
 * asked across both without two lists disagreeing about what a referral is.
 */
final class Lists {

	/**
	 * Adds the deal list to the workspace's editable lists.
	 *
	 * @param array<string, array<string, mixed>> $lists Lists so far.
	 * @return array<string, array<string, mixed>>
	 */
	public static function declare_lists( array $lists ): array {
		$lists['deal_type'] = array(
			'label' => __( 'Kinds of work', 'cliezoo' ),
			'seeds' => array(
				array( 'new_business', __( 'New business', 'cliezoo' ) ),
				array( 'repeat', __( 'Repeat work', 'cliezoo' ) ),
				array( 'retainer', __( 'Retainer', 'cliezoo' ) ),
				array( 'upsell', __( 'More for an existing client', 'cliezoo' ) ),
				array( 'renewal', __( 'Renewal', 'cliezoo' ) ),
			),
		);
		return $lists;
	}
}
