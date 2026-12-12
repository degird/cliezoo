/**
 * A project's timeline: everything about it that has a date, in order.
 *
 * Not a Gantt. A Gantt is bars, dependencies and a critical path, and that is
 * Pro (M5-06) — promising one here and drawing a list would be worse than
 * drawing a list. What this answers is the question a studio actually asks
 * looking at a project: what is coming, and in what order.
 *
 * Nothing is stored for it. Every date already belongs to a module — a task is
 * due, a milestone lands, an invoice is owed, a quote lapses, a contract
 * renews, a meeting is booked — so this is the calendar asked about one
 * project, through each module's own permission scope. Two dates for one thing
 * and a job to keep them agreeing is what a timeline table would have cost.
 */
import { useMemo, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { CalendarClock } from 'lucide-react';
import { api, formatDate, getBoot, useQuery } from '@cliezoo/data';
import { Badge, Button, EmptyState, ErrorState, Skeleton } from '@cliezoo/ui';

interface Entry {
	layer?: string;
	title?: string;
	at?: string;
	until?: string;
	all_day?: boolean;
	status?: string;
	about?: string;
	uid?: string;
	entity?: string;
}

interface Answer {
	entries?: Entry[];
	layers?: Array< { id: string; label: string; colour: string } >;
	crowded?: string[];
}

/**
 * A day, N days from today, as Y-m-d.
 * @param from
 */
function day( from: number ): string {
	const when = new Date();
	when.setDate( when.getDate() + from );
	const pad = ( n: number ) => String( n ).padStart( 2, '0' );
	return `${ when.getFullYear() }-${ pad( when.getMonth() + 1 ) }-${ pad(
		when.getDate()
	) }`;
}

/**
 * The month a date belongs to, for grouping: "2026-04".
 * @param at
 */
function monthOf( at: string ): string {
	return at.slice( 0, 7 );
}

/**
 * That month said out loud, in the reader's own language.
 *
 * @param month As monthOf gives it.
 */
function monthName( month: string ): string {
	const when = new Date( `${ month }-01T12:00:00Z` );
	try {
		return new Intl.DateTimeFormat( getBoot().locale.replace( '_', '-' ), {
			month: 'long',
			year: 'numeric',
			timeZone: 'UTC',
		} ).format( when );
	} catch {
		// A locale this browser does not know: the month is still a month.
		return month;
	}
}

export default function TimelineTab( {
	record,
}: {
	record: Record< string, unknown >;
} ) {
	const project = String( record.uid ?? '' );
	// A project's own dates come first, then a year either side of today: far
	// enough to hold a project that started last spring and finishes next
	// summer, and bounded because the calendar will not read more than that.
	const [ wide, setWide ] = useState( false );
	const from = useMemo(
		() =>
			wide
				? day( -365 )
				: String( record.start_date ?? '' ) || day( -90 ),
		[ wide, record.start_date ]
	);
	const to = useMemo(
		() =>
			wide ? day( 365 ) : String( record.due_date ?? '' ) || day( 180 ),
		[ wide, record.due_date ]
	);

	const dates = useQuery< Answer >( {
		queryKey: [ 'calendar', 'project', project, from, to ],
		queryFn: async () =>
			(
				await api.get< Answer >( '/calendar', {
					from,
					to,
					project,
				} )
			).data,
	} );

	const labels = useMemo( () => {
		const out: Record< string, string > = {};
		( dates.data?.layers ?? [] ).forEach( ( one ) => {
			out[ one.id ] = one.label;
		} );
		return out;
	}, [ dates.data ] );

	if ( dates.isPending ) {
		return <Skeleton className="h-64" />;
	}
	if ( dates.isError ) {
		return (
			<ErrorState
				error={ dates.error }
				onRetry={ () => dates.refetch() }
			/>
		);
	}

	const entries = [ ...( dates.data?.entries ?? [] ) ].sort( ( a, b ) =>
		String( a.at ?? '' ).localeCompare( String( b.at ?? '' ) )
	);

	if ( ! entries.length ) {
		return (
			<EmptyState
				icon={ <CalendarClock size={ 22 } aria-hidden="true" /> }
				title={ __( 'Nothing dated on this project yet', 'cliezoo' ) }
				actions={
					! wide ? (
						<Button onPress={ () => setWide( true ) }>
							{ __( 'Look a year either way', 'cliezoo' ) }
						</Button>
					) : undefined
				}
			>
				{ __(
					'A task with a day on it, a milestone, an invoice that falls due, a meeting — each turns up here as soon as it has a date, without being written down twice.',
					'cliezoo'
				) }
			</EmptyState>
		);
	}

	// Grouped by month, because "what is coming" is read a month at a time.
	const months: Array< [ string, Entry[] ] > = [];
	entries.forEach( ( one ) => {
		const month = monthOf( String( one.at ?? '' ) );
		const last = months[ months.length - 1 ];
		if ( last && last[ 0 ] === month ) {
			last[ 1 ].push( one );
			return;
		}
		months.push( [ month, [ one ] ] );
	} );

	const today = day( 0 );

	return (
		<section
			aria-label={ __( 'Timeline', 'cliezoo' ) }
			className="flex flex-col gap-4"
		>
			<p className="text-sm text-muted">
				{ sprintf(
					/* translators: 1: a date. 2: a date. */
					__( 'Everything dated between %1$s and %2$s.', 'cliezoo' ),
					formatDate( from ),
					formatDate( to )
				) }
				{ ! wide && (
					<Button
						variant="ghost"
						size="sm"
						className="ms-2"
						onPress={ () => setWide( true ) }
					>
						{ __( 'Look a year either way', 'cliezoo' ) }
					</Button>
				) }
			</p>

			{ months.map( ( [ month, group ] ) => (
				<div key={ month }>
					<h3 className="mb-2 text-sm font-semibold text-fg">
						{ monthName( month ) }
					</h3>
					<ol className="flex flex-col gap-2">
						{ group.map( ( one, at ) => {
							const when = String( one.at ?? '' );
							const past = when.slice( 0, 10 ) < today;
							return (
								<li
									key={ `${ when }-${ at }` }
									className="flex flex-wrap items-baseline gap-x-3 gap-y-1 rounded-md border border-line bg-raised p-3"
								>
									<span
										className={
											past
												? 'w-28 shrink-0 text-xs text-subtle'
												: 'w-28 shrink-0 text-xs text-muted'
										}
									>
										{ formatDate( when ) }
									</span>
									<span className="min-w-0 flex-1 text-sm text-fg">
										{ String( one.title ?? '' ) }
									</span>
									<Badge tone="neutral">
										{ labels[ String( one.layer ?? '' ) ] ??
											String( one.layer ?? '' ) }
									</Badge>
									{ !! one.status && (
										<span className="text-xs text-muted">
											{ String( one.status ) }
										</span>
									) }
								</li>
							);
						} ) }
					</ol>
				</div>
			) ) }

			{ !! dates.data?.crowded?.length && (
				<p className="text-sm text-muted">
					{ __(
						'There is more in this period than is drawn here. Narrow the dates, or open the module itself.',
						'cliezoo'
					) }
				</p>
			) }
		</section>
	);
}
