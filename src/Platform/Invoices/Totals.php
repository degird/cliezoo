<?php
/**
 * Adding an invoice up.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Invoices;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The arithmetic of an invoice, kept away from everything else so it can
 * be read and tested on its own.
 *
 * Every amount here is an integer of minor units — pennies, cents — and
 * nothing is ever a float. A total that is a penny out is a phone call
 * from a client and an hour of somebody's afternoon, and floats get a
 * penny out reliably: 0.1 + 0.2 is not 0.3 in any language this runs in.
 *
 * Three rules decide the rest, and they are the ones the two competitors
 * get wrong in opposite directions.
 *
 * **Rounding happens once, per line.** A quantity times a rate is rounded
 * to the penny where it is worked out, and every later sum is integers
 * added together. Rounding at the end instead lets a hundred lines each
 * carry a third of a penny into a total nobody can reconcile against the
 * lines they can see.
 *
 * **Tax order is the order somebody put them in.** A compound tax is
 * worked out on the running total including the taxes before it, which is
 * what Quebec means by it; a plain one is always on the base. Reordering
 * them silently would change what is owed.
 *
 * **A line can carry its own tax.** A line with a tax of its own is taxed
 * at that rate, on its share of what is left after the invoice's
 * discounts; the invoice's own taxes are charged on the lines without one,
 * and on the shipping. Lines at one rate are taxed together and rounded
 * once, as a tax return adds them (decided 2026-11-11, Q25).
 *
 * **Nothing goes below nothing.** A discount larger than what it comes off
 * takes off what there is, and no more. Money owed back is a credit note —
 * a document of its own with its own number — not a negative invoice.
 */
final class Totals {

	/**
	 * One line, as the arithmetic sees it.
	 *
	 * @param int    $quantity_milli Quantity in thousandths (2dp asked for, 3 kept).
	 * @param int    $rate           Price for one, in minor units.
	 * @param string $discount_type  'percent' or 'fixed'.
	 * @param float  $discount_value The percentage, or the amount in minor units.
	 * @return int The line's amount, in minor units.
	 */
	public static function line(
		int $quantity_milli,
		int $rate,
		string $discount_type = '',
		float $discount_value = 0.0
	): int {
		// Rounded here, once. Half away from zero, which is how money is
		// rounded on paper and what a client checking the sum will do.
		$base = (int) round( ( $quantity_milli * $rate ) / 1000 );
		if ( $base <= 0 ) {
			return max( 0, $base );
		}
		return $base - self::taken_off( $base, $discount_type, $discount_value );
	}

	/**
	 * What a discount takes off an amount, never more than there is.
	 *
	 * @param int    $amount The amount, in minor units.
	 * @param string $type   'percent' or 'fixed'.
	 * @param float  $value  The percentage, or the amount in minor units.
	 * @return int
	 */
	public static function taken_off( int $amount, string $type, float $value ): int {
		if ( $amount <= 0 || $value <= 0 || '' === $type ) {
			return 0;
		}
		$off = 'percent' === $type
			? (int) round( $amount * $value / 100 )
			: (int) round( $value );
		return min( $off, $amount );
	}

	/**
	 * Adds a whole invoice up.
	 *
	 * @param array<int, array<string, mixed>> $lines     Lines, each with amount, and tax (name, rate, inclusive) where it has its own.
	 * @param array<int, array<string, mixed>> $discounts Document discounts, in order.
	 * @param array<int, array<string, mixed>> $taxes     Document taxes, in order.
	 * @param int                              $shipping  Shipping, in minor units.
	 * @param int                              $paid      Already paid, in minor units.
	 * @return array{subtotal: int, discount_total: int, taxable: int, tax_total: int, taxes: array<int, array<string, mixed>>, shipping: int, total: int, paid: int, due: int}
	 */
	public static function of(
		array $lines,
		array $discounts = array(),
		array $taxes = array(),
		int $shipping = 0,
		int $paid = 0
	): array {
		$subtotal = 0;
		foreach ( $lines as $line ) {
			$subtotal += (int) ( $line['amount'] ?? 0 );
		}

		// Document discounts come off in the order they were added, each
		// off what is left — so two 50% discounts are not 100% off.
		$discount_total = 0;
		$left           = $subtotal;
		foreach ( $discounts as $discount ) {
			$off             = self::taken_off(
				$left,
				(string) ( $discount['type'] ?? 'percent' ),
				(float) ( $discount['value'] ?? 0 )
			);
			$discount_total += $off;
			$left           -= $off;
		}

		// Shipping is charged after the discounts and before the taxes: a
		// discount on the work is not a discount on the postage, and
		// postage is usually taxed.
		$taxable = max( 0, $left + max( 0, $shipping ) );

		// The lines with a tax of their own, each on its share of what the
		// invoice's discounts left, gathered by rate.
		$share = $subtotal > 0 ? $left / $subtotal : 0;
		$rated = array();
		$owned = 0;
		foreach ( $lines as $line ) {
			$tax = $line['tax'] ?? null;
			if ( ! is_array( $tax ) || (float) ( $tax['rate'] ?? 0 ) <= 0 ) {
				continue;
			}
			$base   = (int) round( (int) ( $line['amount'] ?? 0 ) * $share );
			$owned += $base;
			$key    = (string) ( $tax['name'] ?? '' ) . '|' . (float) $tax['rate'] . '|' . ( empty( $tax['inclusive'] ) ? 0 : 1 );
			if ( ! isset( $rated[ $key ] ) ) {
				$rated[ $key ] = array(
					'name'      => (string) ( $tax['name'] ?? '' ),
					'rate'      => (float) $tax['rate'],
					'inclusive' => ! empty( $tax['inclusive'] ),
					'on'        => 0,
				);
			}
			$rated[ $key ]['on'] += $base;
		}

		$tax_total = 0;
		$applied   = array();
		foreach ( $rated as $one ) {
			$amount    = $one['inclusive']
				? (int) round( $one['on'] - ( $one['on'] * 100 / ( 100 + $one['rate'] ) ) )
				: (int) round( $one['on'] * $one['rate'] / 100 );
			$applied[] = array(
				'name'      => $one['name'],
				'rate'      => $one['rate'],
				'compound'  => false,
				'inclusive' => $one['inclusive'],
				'amount'    => $amount,
			);
			if ( ! $one['inclusive'] ) {
				$tax_total += $amount;
			}
		}

		// The invoice's own taxes are on the rest: the lines without a tax of
		// their own, and the shipping. With no line taxed on its own, that is
		// everything, as it always was.
		$rest      = max( 0, $taxable - $owned );
		$own_total = 0;
		foreach ( $taxes as $tax ) {
			$name      = (string) ( $tax['name'] ?? '' );
			$rate      = (float) ( $tax['rate'] ?? 0 );
			$compound  = ! empty( $tax['compound'] );
			$inclusive = ! empty( $tax['inclusive'] );
			$fixed     = array_key_exists( 'amount', $tax );

			// A compound tax is worked out on what is owed so far,
			// including the taxes before it. A plain one is on the base.
			$on = $compound ? $rest + $own_total : $rest;

			if ( $fixed ) {
				$amount = max( 0, (int) round( (float) $tax['amount'] ) );
			} elseif ( $inclusive ) {
				// The price already has this tax in it, so the tax is the
				// part of it that is tax rather than a sum added on top.
				$amount = $rate > 0 ? (int) round( $on - ( $on * 100 / ( 100 + $rate ) ) ) : 0;
			} else {
				$amount = (int) round( $on * $rate / 100 );
			}

			$applied[] = array(
				'name'      => $name,
				'rate'      => $rate,
				'compound'  => $compound,
				'inclusive' => $inclusive,
				'amount'    => $amount,
			);
			// An inclusive tax is already inside the total, so it is
			// reported but not added again.
			if ( ! $inclusive ) {
				$own_total += $amount;
			}
		}
		$tax_total += $own_total;

		$total = max( 0, $taxable + $tax_total );
		$paid  = max( 0, $paid );

		return array(
			'subtotal'       => $subtotal,
			'discount_total' => $discount_total,
			'taxable'        => $taxable,
			'tax_total'      => $tax_total,
			'taxes'          => $applied,
			'shipping'       => max( 0, $shipping ),
			'total'          => $total,
			'paid'           => $paid,
			// What is still owed, which cannot be negative: paying too
			// much leaves a credit on the client, not a negative invoice.
			'due'            => max( 0, $total - $paid ),
		);
	}
}
