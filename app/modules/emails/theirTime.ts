/**
 * "Tomorrow at 9:00, their time": the moment that is nine o'clock tomorrow
 * morning where the person being written to is.
 *
 * Worked out with the browser's own time-zone data (Intl), so a client in
 * Singapore gets the email at nine in Singapore rather than at nine wherever
 * the studio happens to be — and a change of the clocks overnight is counted.
 */

/**
 * How far a zone is ahead of UTC at one moment, in milliseconds.
 *
 * @param at   The moment.
 * @param zone An IANA zone, e.g. "Asia/Singapore".
 */
function offsetAt( at: number, zone: string ): number {
	const parts = Object.fromEntries(
		new Intl.DateTimeFormat( 'en-US', {
			timeZone: zone,
			hourCycle: 'h23',
			year: 'numeric',
			month: '2-digit',
			day: '2-digit',
			hour: '2-digit',
			minute: '2-digit',
			second: '2-digit',
		} )
			.formatToParts( new Date( at ) )
			.map( ( part ) => [ part.type, part.value ] )
	);
	const wall = Date.UTC(
		Number( parts.year ),
		Number( parts.month ) - 1,
		Number( parts.day ),
		Number( parts.hour ),
		Number( parts.minute ),
		Number( parts.second )
	);
	return wall - Math.floor( at / 1000 ) * 1000;
}

/**
 * Whether a zone name is one the browser knows.
 *
 * @param zone An IANA zone.
 */
export function knownZone( zone: string ): boolean {
	if ( ! zone ) {
		return false;
	}
	try {
		new Intl.DateTimeFormat( 'en-US', { timeZone: zone } );
		return true;
	} catch {
		return false;
	}
}

/**
 * The moment it is `hour`:00 on the next day in a zone.
 *
 * @param zone An IANA zone.
 * @param now  The moment to count from (for tests).
 * @param hour The hour, 9 by default.
 * @return The moment, or null when the zone is not one the browser knows.
 */
export function tomorrowAt(
	zone: string,
	now: Date = new Date(),
	hour = 9
): Date | null {
	if ( ! knownZone( zone ) ) {
		return null;
	}
	// Their today, then the day after it.
	const here = new Date( now.getTime() + offsetAt( now.getTime(), zone ) );
	const guess = Date.UTC(
		here.getUTCFullYear(),
		here.getUTCMonth(),
		here.getUTCDate() + 1,
		hour,
		0,
		0
	);
	// The wall time read as UTC, less the zone's offset — measured twice, so
	// a change of the clocks between now and then is taken into account.
	let at = guess - offsetAt( guess, zone );
	at = guess - offsetAt( at, zone );
	return new Date( at );
}
