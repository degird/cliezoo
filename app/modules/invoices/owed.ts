/**
 * What is outstanding across the invoices on screen.
 */
import { todayHere } from '@cliezoo/data';

export type OwedRow = {
	status?: string;
	due_date?: string | null;
	due_total?: { amount: number; currency: string };
};

/** The statuses of an invoice somebody has been asked to pay and has not. */
const OWING = [
	'open',
	'sent',
	'viewed',
	'partly_paid',
	'overdue',
	'disputed',
];

/**
 * What is outstanding, and how much of it is overdue.
 *
 * Read from the rows already on screen rather than asked for separately:
 * a second request that can disagree with the list under it is worse than
 * a number that is plainly the sum of what is shown.
 *
 * @param rows The invoices on screen.
 */
export function owed( rows: OwedRow[] ) {
	const now = todayHere();
	// Per currency, because pounds and euros do not add up. Adding them
	// and labelling the result with whichever currency came first is a
	// figure that is wrong in a way nobody can see.
	const by = new Map< string, { outstanding: number; late: number } >();
	for ( const row of rows ) {
		const due = row.due_total?.amount ?? 0;
		// Only what is owed: a draft has a total but nobody has been asked
		// for it, and a written-off or refunded one is not coming.
		if ( due <= 0 || ! OWING.includes( row.status ?? '' ) ) {
			continue;
		}
		const code = row.due_total?.currency ?? '';
		const one = by.get( code ) ?? { outstanding: 0, late: 0 };
		one.outstanding += due;
		if ( row.due_date && row.due_date < now ) {
			one.late += due;
		}
		by.set( code, one );
	}
	return [ ...by.entries() ]
		.map( ( [ currency, one ] ) => ( { currency, ...one } ) )
		.sort( ( a, b ) => b.outstanding - a.outstanding );
}
