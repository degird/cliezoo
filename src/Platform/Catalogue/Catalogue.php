<?php
/**
 * Reading the tax library: the tax that applied on a day, and what a
 * discount takes off.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Catalogue;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Data\ListQuery;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * The questions every pricing surface asks of the tax library.
 *
 * They are about a moment: what tax applied *on the third of April*.
 * Answering them anywhere else would mean each document deciding for
 * itself, which is how the two competitors ended up taxing the same job
 * two ways. (What a product costs is Cliezoo Pro's catalogue.)
 */
final class Catalogue {

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin it reads its services from.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * The tax rates in force on a day.
	 *
	 * A rate with no dates is always in force. One with dates is in force
	 * between them, the ends included: a rate that starts on the first
	 * applies to an invoice dated the first.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $on    A date (Y-m-d), or '' for today.
	 * @return array<int, array<string, mixed>>
	 * @throws \Cliezoo\Core\Actions\ActionError When the day is not a date.
	 */
	public function taxes_on( Actor $actor, string $on = '' ): array {
		// Today is the studio's day, not UTC's (G-0271).
		$day = '' !== $on ? $on : current_time( 'Y-m-d' );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ) {
			throw ActionError::validation(
				__( 'A date is needed, as 2026-04-03.', 'cliezoo' )
			);
		}

		$query        = new ListQuery();
		$query->limit = 200;
		$query->sort  = 'name';
		$rows         = $this->plugin->service( 'tax_rates' )->list( $actor, $query );
		$in_force     = array();
		foreach ( (array) ( $rows['data'] ?? array() ) as $rate ) {
			$from = (string) ( $rate['starts_on'] ?? '' );
			$to   = (string) ( $rate['ends_on'] ?? '' );
			if ( '' !== $from && $day < $from ) {
				continue;
			}
			if ( '' !== $to && $day > $to ) {
				continue;
			}
			$in_force[] = $rate;
		}
		return $in_force;
	}

	/**
	 * What a discount takes off an amount.
	 *
	 * Worked in minor units, and never past zero: a discount larger than
	 * what it comes off is a mistake somebody should be told about rather
	 * than a negative total that flows into a report. Refunding more than
	 * was charged is what credit notes are for.
	 *
	 * @param int    $amount   The amount, in minor units.
	 * @param string $type     'percent' or 'fixed'.
	 * @param float  $value    The percentage, or the fixed amount in minor units.
	 * @return int The amount to take off, in minor units.
	 */
	public static function taken_off( int $amount, string $type, float $value ): int {
		if ( $amount <= 0 || $value <= 0 ) {
			return 0;
		}
		$off = 'percent' === $type
			// Half-up on the penny, once, rather than a float that drifts.
			? (int) round( $amount * $value / 100 )
			: (int) round( $value );
		return min( $off, $amount );
	}
}
