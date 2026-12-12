/**
 * What the dashboard reads and keeps: the numbers for a period, what can
 * be shown, the business health score, and each person's dashboards.
 */
import { createContext, useContext } from 'react';
import { __ } from '@wordpress/i18n';
import {
	api,
	formatMoney,
	keepPreviousData,
	todayHere,
	useQuery,
} from '@cliezoo/data';
import { hours } from '../time/hours';

export type Range =
	| 'today'
	| '7d'
	| '30d'
	| '90d'
	| 'month'
	| 'last_month'
	| 'quarter'
	| 'year'
	| 'custom';

export type Size = 'sm' | 'md' | 'lg';

export interface Card {
	widget: string;
	size: Size;
	settings?: Record< string, string | string[] | boolean >;
}

export interface Dashboard {
	uid: string;
	name: string;
	position: number;
	layout: Card[] | string | null;
	period: Range;
	period_from: string | null;
	period_to: string | null;
	compare: boolean;
}

export interface Drill {
	path: string;
	filter?: unknown;
}

export interface Metric {
	label: string;
	/** Whether the server could count this at all. */
	measured: boolean;
	/** The count, or null when it was not measured — never a stand-in nought. */
	value: number | null;
	/** One line saying why it was not measured; empty when it was. */
	reason: string;
	previous: number | null;
	ranged: boolean;
	format: 'number' | 'money' | 'hours' | 'percent';
	tone: 'good-when-up' | 'bad-when-up';
	drill: Drill | null;
}

export interface MetricInfo {
	key: string;
	label: string;
	group: string;
	ranged: boolean;
}

export interface Period {
	range: Range;
	from?: string;
	to?: string;
	compare: boolean;
}

export const RANGES = (): Array< { id: Range; label: string } > => [
	{ id: 'today', label: __( 'Today', 'cliezoo' ) },
	{ id: '7d', label: __( 'Last 7 days', 'cliezoo' ) },
	{ id: '30d', label: __( 'Last 30 days', 'cliezoo' ) },
	{ id: '90d', label: __( 'Last 90 days', 'cliezoo' ) },
	{ id: 'month', label: __( 'This month', 'cliezoo' ) },
	{ id: 'last_month', label: __( 'Last month', 'cliezoo' ) },
	{ id: 'quarter', label: __( 'This quarter', 'cliezoo' ) },
	{ id: 'year', label: __( 'This year', 'cliezoo' ) },
	{ id: 'custom', label: __( 'Between dates…', 'cliezoo' ) },
];

/**
 * What a card is told: the period the dashboard looks at, and its own
 * settings. Outside a dashboard (on Home) it looks at the last thirty days.
 */
export interface CardContextValue {
	period: Period;
	settings: Card[ 'settings' ];
	editing: boolean;
	change: ( settings: NonNullable< Card[ 'settings' ] > ) => void;
}

export const CardContext = createContext< CardContextValue >( {
	period: { range: '30d', compare: false },
	settings: undefined,
	editing: false,
	change: () => undefined,
} );

export function useCard(): CardContextValue {
	return useContext( CardContext );
}

/**
 * A dashboard's cards, however the server handed them over.
 *
 * @param layout Stored layout.
 */
export function cardsOf( layout: Dashboard[ 'layout' ] ): Card[] {
	let cards: unknown = layout;
	if ( typeof layout === 'string' ) {
		try {
			cards = JSON.parse( layout );
		} catch {
			cards = [];
		}
	}
	return Array.isArray( cards )
		? cards.filter(
				( card ): card is Card =>
					!! card && typeof card.widget === 'string'
			)
		: [];
}

/**
 * The grid the cards sit in: one column on a phone, two on a tablet, six
 * on a wide screen, so a small card is a third of a row there, a wide one
 * half and a full-width one all of it.
 */
export const CARD_GRID = 'grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-6';

/** How many columns each size takes, at each width that has columns. */
const TAKES: Record<
	'md' | 'xl',
	{ columns: number; sm: number; md: number; lg: number }
> = {
	md: { columns: 2, sm: 1, md: 2, lg: 2 },
	xl: { columns: 6, sm: 2, md: 3, lg: 6 },
};

// Written out whole, by how many columns: Tailwind finds a class by
// reading the source, so one put together at run time never exists.
const CLASSES: Record< 'md' | 'xl', string[] > = {
	md: [ '', '', 'md:col-span-2' ],
	xl: [
		'',
		'xl:col-span-1',
		'xl:col-span-2',
		'xl:col-span-3',
		'xl:col-span-4',
		'xl:col-span-5',
		'xl:col-span-6',
	],
};

/**
 * How many columns each card takes at one width, in order. A card that
 * would not fit on what is left of a row starts the next one, and the card
 * before it widens to the end of its row, so no size anybody picks leaves
 * a hole — and the order they put the cards in is kept.
 *
 * @param sizes The cards' sizes, in order.
 * @param at    The width.
 */
function packed( sizes: Size[], at: 'md' | 'xl' ): number[] {
	const { columns, ...takes } = TAKES[ at ];
	const spans: number[] = [];
	let used = 0;
	sizes.forEach( ( size ) => {
		const span = Math.min( takes[ size ] ?? takes.sm, columns );
		if ( used && used + span > columns ) {
			spans[ spans.length - 1 ] += columns - used;
			used = 0;
		}
		spans.push( span );
		used = ( used + span ) % columns;
	} );
	if ( used && spans.length ) {
		spans[ spans.length - 1 ] += columns - used;
	}
	return spans;
}

/**
 * Each card's column classes in `CARD_GRID`, in order.
 *
 * @param sizes The sizes of the cards that are shown, in order.
 */
export function cardSpans( sizes: Size[] ): string[] {
	const md = packed( sizes, 'md' );
	const xl = packed( sizes, 'xl' );
	return sizes.map( ( _, index ) =>
		[ CLASSES.md[ md[ index ] ], CLASSES.xl[ xl[ index ] ] ]
			.filter( Boolean )
			.join( ' ' )
	);
}

/**
 * The numbers asked for, for a period.
 *
 * @param keys   Metric keys.
 * @param period The period.
 */
export function useMetrics( keys: string[], period: Period ) {
	return useQuery( {
		queryKey: [ 'dashboard', 'metrics', keys, period ],
		enabled: keys.length > 0,
		placeholderData: keepPreviousData,
		queryFn: async () =>
			(
				await api.get< {
					period: { range: Range; first: string; last: string };
					metrics: Record< string, Metric >;
				} >( '/dashboard/metrics', {
					keys: keys.join( ',' ),
					range: period.range,
					...( period.range === 'custom'
						? { from: period.from, to: period.to }
						: {} ),
					...( period.compare ? { compare: true } : {} ),
				} )
			).data,
	} );
}

/**
 * Whether the numbers on screen are still the last period's.
 *
 * `keepPreviousData` holds the old answer while the new one is fetched,
 * which stops the card collapsing to a skeleton every time somebody
 * changes the period. The label above it changes at once, though, so
 * drawing the held numbers puts last quarter's figures under this
 * quarter's heading and nothing says so. Until the new answer lands they
 * are not this period's numbers, so they are not shown as though they
 * were.
 *
 * @param query                   What `useMetrics` returned.
 * @param query.isPending         Whether nothing has arrived at all.
 * @param query.isPlaceholderData Whether what is there is the last answer.
 */
export function awaiting( query: {
	isPending: boolean;
	isPlaceholderData: boolean;
} ): boolean {
	return query.isPending || query.isPlaceholderData;
}

export function useCatalog() {
	return useQuery( {
		queryKey: [ 'dashboard', 'catalog' ],
		staleTime: 5 * 60_000,
		queryFn: async () =>
			(
				await api.get< { metrics: MetricInfo[]; starter: Card[] } >(
					'/dashboard/catalog'
				)
			).data,
	} );
}

/**
 * Today where the workspace is (Y-m-d), the day the server's overdue tile
 * counts by. The browser's own day put the late list and Upcoming on a
 * different day from the tile around midnight (F-0087).
 */
export function today(): string {
	return todayHere();
}

/**
 * The local day (Y-m-d) of a moment, however it was written down.
 *
 * @param at An ISO date-time, or a day.
 */
export function localDay( at: string | Date ): string {
	const when =
		typeof at === 'string' && /^\d{4}-\d{2}-\d{2}$/.test( at )
			? new Date( `${ at }T00:00:00` )
			: new Date( at );
	if ( Number.isNaN( when.getTime() ) ) {
		return typeof at === 'string' ? at.slice( 0, 10 ) : '';
	}
	const pad = ( n: number ) => String( n ).padStart( 2, '0' );
	return `${ when.getFullYear() }-${ pad( when.getMonth() + 1 ) }-${ pad(
		when.getDate()
	) }`;
}

/**
 * A day some days from the workspace's today (Y-m-d). Counted from the
 * browser's day, Upcoming started on one day and ended on the other, so it
 * was thirteen or fifteen days long near midnight (F-0087).
 *
 * @param days How many days on (or back, when negative).
 */
export function daysFromToday( days: number ): string {
	const [ y, m, d ] = today().split( '-' ).map( Number );
	// At noon UTC, so no clock change can move it to another day.
	const day = new Date( Date.UTC( y, m - 1, d, 12 ) );
	day.setUTCDate( day.getUTCDate() + days );
	return day.toISOString().slice( 0, 10 );
}

/**
 * Where a number leads: the list of what it counts, filtered to it.
 * "@today" in a filter is today's date.
 *
 * @param drill Where the number leads.
 */
export function drillLink( drill: Drill ): {
	to: string;
	search?: { filter: unknown };
} {
	if ( ! drill.filter ) {
		return { to: drill.path };
	}
	return {
		to: drill.path,
		search: {
			filter: JSON.parse(
				JSON.stringify( drill.filter ).replaceAll(
					'"@today"',
					JSON.stringify( today() )
				)
			),
		},
	};
}

/**
 * A number as it is shown.
 *
 * @param value  The number.
 * @param format How it is counted.
 */
export function formatMetric( value: number, format: Metric[ 'format' ] ) {
	if ( format === 'percent' ) {
		return `${ Math.round( value ) }%`;
	}
	// Money is kept in the smallest unit and time in minutes, so neither is
	// the number anybody reads: 120000 is twelve hundred dollars and 90 is an
	// hour and a half. Both go through the formatter the rest of the product
	// uses, so a total on the dashboard reads the same as the same total on
	// the invoice it came from.
	if ( format === 'money' ) {
		return formatMoney( value );
	}
	if ( format === 'hours' ) {
		return hours( value );
	}
	return new Intl.NumberFormat( undefined, {
		maximumFractionDigits: 0,
	} ).format( value );
}

/**
 * How a number moved against the period before: up, down or level, and
 * whether that is good.
 *
 * @param metric The number.
 */
export function change( metric: Metric ): {
	direction: 'up' | 'down' | 'level';
	percent: number | null;
	good: boolean;
} | null {
	// Nothing moved if we never measured where it is now.
	if ( metric.previous === null || metric.value === null ) {
		return null;
	}
	const diff = metric.value - metric.previous;
	const direction = diff > 0 ? 'up' : 'down';
	const good =
		diff === 0 ||
		( direction === 'up' ) === ( metric.tone !== 'bad-when-up' );
	return {
		direction: diff === 0 ? 'level' : direction,
		percent:
			metric.previous === 0
				? null
				: Math.round( ( diff / metric.previous ) * 100 ),
		good,
	};
}

export { linkOf } from '@cliezoo/data';
