<?php
/**
 * The stretch of days a report is about.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Reports;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every report takes the same two dates, and most people give it a word
 * instead.
 *
 * "This year" is the thing a studio actually asks for, and in half the
 * world it does not begin in January. The workspace already says when its
 * year starts, so the word means what the studio means by it rather than
 * what a calendar means — which is the difference between a tax report
 * somebody can file and one they have to redo by hand.
 */
final class Range {

	/**
	 * The words a report will take instead of two dates.
	 *
	 * @return array<int, string>
	 */
	public static function words(): array {
		return array(
			'this_month',
			'last_month',
			'this_quarter',
			'last_quarter',
			'this_year',
			'last_year',
			'last_30',
			'last_90',
			'all',
		);
	}

	/**
	 * Turns what was asked for into two days.
	 *
	 * @param array<string, mixed> $in           from, to, range.
	 * @param int                  $fiscal_start Which month the year starts in (1–12).
	 * @param string               $today        Today, for tests.
	 * @return array{from: string, to: string, label: string}
	 */
	public static function of( array $in, int $fiscal_start = 1, string $today = '' ): array {
		$today = '' !== $today ? $today : current_time( 'Y-m-d' );
		$from  = (string) ( $in['from'] ?? '' );
		$to    = (string) ( $in['to'] ?? '' );
		if ( '' !== $from || '' !== $to ) {
			// Two dates given outright mean exactly themselves, whatever
			// the word says.
			return array(
				'from'  => $from,
				'to'    => $to,
				'label' => 'custom',
			);
		}

		$word  = (string) ( $in['range'] ?? 'this_month' );
		$stamp = strtotime( $today . ' UTC' );
		$stamp = $stamp ? $stamp : time();
		$year  = (int) gmdate( 'Y', $stamp );
		$month = (int) gmdate( 'n', $stamp );

		switch ( $word ) {
			case 'last_month':
				$first = self::month( 1 === $month ? $year - 1 : $year, 1 === $month ? 12 : $month - 1 );
				return self::months( $first, 1, 'last_month' );
			case 'this_quarter':
				return self::months( self::quarter_start( $year, $month ), 3, 'this_quarter' );
			case 'last_quarter':
				$start = strtotime( '-3 months', strtotime( self::quarter_start( $year, $month ) . ' UTC' ) );
				return self::months( gmdate( 'Y-m-01', (int) $start ), 3, 'last_quarter' );
			case 'this_year':
				return self::months( self::year_start( $year, $month, $fiscal_start ), 12, 'this_year' );
			case 'last_year':
				$start = strtotime( '-1 year', strtotime( self::year_start( $year, $month, $fiscal_start ) . ' UTC' ) );
				return self::months( gmdate( 'Y-m-01', (int) $start ), 12, 'last_year' );
			case 'last_30':
				return array(
					'from'  => gmdate( 'Y-m-d', $stamp - 29 * DAY_IN_SECONDS ),
					'to'    => $today,
					'label' => 'last_30',
				);
			case 'last_90':
				return array(
					'from'  => gmdate( 'Y-m-d', $stamp - 89 * DAY_IN_SECONDS ),
					'to'    => $today,
					'label' => 'last_90',
				);
			case 'all':
				return array(
					'from'  => '',
					'to'    => '',
					'label' => 'all',
				);
			default:
				return self::months( self::month( $year, $month ), 1, 'this_month' );
		}
	}

	/**
	 * The stretch before this one, the same length, for comparing.
	 *
	 * @param array{from: string, to: string, label: string} $range The stretch.
	 * @return array{from: string, to: string}
	 */
	public static function before( array $range ): array {
		if ( '' === $range['from'] || '' === $range['to'] ) {
			return array(
				'from' => '',
				'to'   => '',
			);
		}
		$from = strtotime( $range['from'] . ' UTC' );
		$to   = strtotime( $range['to'] . ' UTC' );
		if ( ! $from || ! $to ) {
			return array(
				'from' => '',
				'to'   => '',
			);
		}
		// A stretch of whole months is compared with the whole months
		// before it: somebody comparing September wants August, not the
		// thirty days ending on the 31st. Anything else is compared with
		// the same number of days before it.
		$whole  = '01' === gmdate( 'd', $from )
			&& gmdate( 'Y-m-d', $to ) === gmdate( 'Y-m-t', $to );
		$months = $whole
			? ( (int) gmdate( 'Y', $to ) - (int) gmdate( 'Y', $from ) ) * 12
				+ (int) gmdate( 'n', $to ) - (int) gmdate( 'n', $from ) + 1
			: 0;
		if ( $whole && $months > 0 ) {
			$back = (int) strtotime( '-' . $months . ' months', $from );
			return array(
				'from' => gmdate( 'Y-m-d', $back ),
				'to'   => gmdate( 'Y-m-d', $from - DAY_IN_SECONDS ),
			);
		}

		// One day longer than the gap, because a range includes both ends.
		$days = (int) round( ( $to - $from ) / DAY_IN_SECONDS ) + 1;
		return array(
			'from' => gmdate( 'Y-m-d', $from - $days * DAY_IN_SECONDS ),
			'to'   => gmdate( 'Y-m-d', $from - DAY_IN_SECONDS ),
		);
	}

	/**
	 * The first of a month.
	 *
	 * @param int $year  Year.
	 * @param int $month Month.
	 * @return string
	 */
	private static function month( int $year, int $month ): string {
		return sprintf( '%04d-%02d-01', $year, $month );
	}

	/**
	 * A stretch of whole months from a first day.
	 *
	 * @param string $first  First day.
	 * @param int    $months How many.
	 * @param string $label  What it is called.
	 * @return array{from: string, to: string, label: string}
	 */
	private static function months( string $first, int $months, string $label ): array {
		$start = strtotime( $first . ' UTC' );
		$end   = strtotime( '+' . $months . ' months -1 day', (int) $start );
		return array(
			'from'  => $first,
			'to'    => gmdate( 'Y-m-d', (int) $end ),
			'label' => $label,
		);
	}

	/**
	 * The first day of the quarter a month is in.
	 *
	 * @param int $year  Year.
	 * @param int $month Month.
	 * @return string
	 */
	private static function quarter_start( int $year, int $month ): string {
		return self::month( $year, (int) ( floor( ( $month - 1 ) / 3 ) * 3 + 1 ) );
	}

	/**
	 * The first day of the year a month is in, as the workspace counts it.
	 *
	 * @param int $year   Year.
	 * @param int $month  Month.
	 * @param int $starts Which month the year starts in.
	 * @return string
	 */
	private static function year_start( int $year, int $month, int $starts ): string {
		$starts = max( 1, min( 12, $starts ) );
		// Before the start month, the studio is still in the year that
		// began last calendar year.
		return self::month( $month >= $starts ? $year : $year - 1, $starts );
	}
}
