/**
 * How long is left, said the way a person would say it.
 *
 * "Aug 20" makes somebody subtract today from a date in their head every
 * time they look at a list. "5 days left" does not, and "3 days late" is
 * the one people need to see from across the room.
 *
 * Whole days, counted between calendar dates rather than by dividing
 * seconds: a countdown that says six in the morning and five in the
 * evening is a countdown people stop reading.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Days between today and a date, or null when there is no date to count to.
 *
 * @param due    The due date, as the API writes it.
 * @param closed When it was finished, if it was.
 * @return       Days left; negative when it has gone by.
 */
export function daysLeft( due?: string | null, closed?: string | null ) {
	if ( closed || ! due ) {
		return null;
	}
	const target = new Date( `${ String( due ).slice( 0, 10 ) }T00:00:00` );
	if ( Number.isNaN( target.getTime() ) ) {
		return null;
	}
	const today = new Date();
	today.setHours( 0, 0, 0, 0 );
	return Math.round(
		( target.getTime() - today.getTime() ) / ( 24 * 60 * 60 * 1000 )
	);
}

/**
 * The same number as words.
 *
 * @param days Days left, from daysLeft.
 * @return     Something to put on a badge.
 */
export function leftInWords( days: number | null ): string {
	if ( null === days ) {
		return __( 'No date', 'cliezoo' );
	}
	if ( 0 === days ) {
		return __( 'Due today', 'cliezoo' );
	}
	if ( days < 0 ) {
		return sprintf(
			/* translators: %d: how many days late. */
			_n( '%d day late', '%d days late', Math.abs( days ), 'cliezoo' ),
			Math.abs( days )
		);
	}
	return sprintf(
		/* translators: %d: how many days are left. */
		_n( '%d day left', '%d days left', days, 'cliezoo' ),
		days
	);
}
