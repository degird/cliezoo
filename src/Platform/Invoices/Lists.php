<?php
/**
 * The editable lists invoices use.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Invoices;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Payment terms are a list a workspace keeps, not an enum in code.
 *
 * "Net 30" is the usual answer and nowhere near universal: agencies bill on
 * receipt, construction bills at sixty days, and a studio with one large
 * client bills on whatever that client's purchasing department will accept.
 * A fixed list would be wrong for all of them, so the presets are seeds and
 * a studio can add "Net 45" or "Half now, half on delivery" without asking
 * anybody.
 *
 * The key matters as well as the label: a key of the shape `net_30` is read
 * as thirty days when an invoice needs a due date and none was given, so a
 * studio adding a preset gets the arithmetic for nothing.
 */
final class Lists {

	/**
	 * Adds the invoice lists to the workspace's editable lists.
	 *
	 * @param array<string, array<string, mixed>> $lists Lists so far.
	 * @return array<string, array<string, mixed>>
	 */
	public static function declare_lists( array $lists ): array {
		$lists['invoice_terms'] = array(
			'label' => __( 'Payment terms', 'cliezoo' ),
			'seeds' => array(
				array( 'on_receipt', __( 'On receipt', 'cliezoo' ) ),
				// "In 1 day" (D-0040, F-0226): net_1 is read as one day.
				array( 'net_1', __( 'In 1 day', 'cliezoo' ) ),
				array( 'net_7', __( 'Net 7', 'cliezoo' ) ),
				array( 'net_14', __( 'Net 14', 'cliezoo' ) ),
				array( 'net_30', __( 'Net 30', 'cliezoo' ) ),
				array( 'net_45', __( 'Net 45', 'cliezoo' ) ),
				array( 'net_60', __( 'Net 60', 'cliezoo' ) ),
				array( 'net_90', __( 'Net 90', 'cliezoo' ) ),
				array( 'end_of_month', __( 'End of the month', 'cliezoo' ) ),
			),
		);
		return self::units( $lists );
	}

	/**
	 * The units a line is sold in, for invoice, deal and catalogue lines.
	 * Named by those fields and never declared, the list started empty and
	 * every unit was refused (D-0044).
	 *
	 * @param array<string, array<string, mixed>> $lists Lists so far.
	 * @return array<string, array<string, mixed>>
	 */
	public static function units( array $lists ): array {
		$lists['unit_of_measure'] = array(
			'label' => __( 'Units', 'cliezoo' ),
			'seeds' => array(
				// Sixteen, as ClientManager offers (F-0134): time, things,
				// words and the measures a studio sells by. The list stays
				// editable for the rest.
				array( 'hours', __( 'Hours', 'cliezoo' ) ),
				array( 'minutes', __( 'Minutes', 'cliezoo' ) ),
				array( 'days', __( 'Days', 'cliezoo' ) ),
				array( 'weeks', __( 'Weeks', 'cliezoo' ) ),
				array( 'months', __( 'Months', 'cliezoo' ) ),
				array( 'years', __( 'Years', 'cliezoo' ) ),
				array( 'items', __( 'Items', 'cliezoo' ) ),
				array( 'pieces', __( 'Pieces', 'cliezoo' ) ),
				array( 'sets', __( 'Sets', 'cliezoo' ) ),
				array( 'words', __( 'Words', 'cliezoo' ) ),
				array( 'pages', __( 'Pages', 'cliezoo' ) ),
				array( 'licences', __( 'Licences', 'cliezoo' ) ),
				array( 'users', __( 'Users', 'cliezoo' ) ),
				array( 'sessions', __( 'Sessions', 'cliezoo' ) ),
				array( 'square_metres', __( 'Square metres', 'cliezoo' ) ),
				array( 'kilometres', __( 'Kilometres', 'cliezoo' ) ),
			),
		);
		return $lists;
	}

	/**
	 * How many days a term means, or null when it does not mean days.
	 *
	 * Read from the key rather than from a table of its own, so a studio
	 * that adds `net_45` gets a due date worked out without anybody
	 * teaching the code about forty-five.
	 *
	 * @param string $terms The term's key.
	 * @return int|null Days, or null.
	 */
	public static function days( string $terms ): ?int {
		$terms = strtolower( trim( $terms ) );
		if ( 'on_receipt' === $terms ) {
			return 0;
		}
		if ( preg_match( '/^net[_-]?(\d{1,3})$/', $terms, $found ) ) {
			return (int) $found[1];
		}
		// A studio that typed a plain number meant days.
		if ( preg_match( '/^\d{1,3}$/', $terms ) ) {
			return (int) $terms;
		}
		return null;
	}

	/**
	 * The day an invoice issued on a given day would be due.
	 *
	 * @param string $terms  The term's key.
	 * @param string $issued The issue date, as Y-m-d.
	 * @return string The due date, or '' when the terms do not say.
	 */
	public static function due_on( string $terms, string $issued ): string {
		if ( '' === $issued ) {
			return '';
		}
		if ( 'end_of_month' === strtolower( trim( $terms ) ) ) {
			return (string) gmdate( 'Y-m-t', (int) strtotime( $issued ) );
		}
		$days = self::days( $terms );
		if ( null === $days ) {
			return '';
		}
		return (string) gmdate( 'Y-m-d', (int) strtotime( $issued . ' +' . $days . ' days' ) );
	}
}
