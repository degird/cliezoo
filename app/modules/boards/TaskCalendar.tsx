/**
 * The board as a month.
 *
 * Only tasks with a date can appear on a calendar, so the ones without are
 * listed beside it rather than silently dropped — a view that hides work
 * without saying so is how things get missed.
 */
import { useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { api, getBoot, todayHere, useQuery } from '@cliezoo/data';
import { Button, ErrorState, Skeleton, cx } from '@cliezoo/ui';
import { isLate, type TaskRow } from './TaskCard';
import { matches, type Filters } from './TaskFilters';

/**
 * The workspace's day as a date at local midnight, so the grid's "today"
 * is the day the late flag on the cards counts from, not the browser's.
 */
function hereToday(): Date {
	const [ y, m, d ] = todayHere().split( '-' ).map( Number );
	return new Date( y, m - 1, d );
}

/**
 * The days of a month grid, starting on the workspace's first weekday.
 *
 * @param month     Any day in the month.
 * @param weekStart The first day of the week (0 Sunday … 6 Saturday).
 */
export function gridFor( month: Date, weekStart: number ): Date[] {
	const first = new Date( month.getFullYear(), month.getMonth(), 1 );
	const start = new Date( first );
	// The person's own first day, or the workspace's, as the dashboard and
	// project calendars use: always Monday here disagreed with both (F-0302).
	const weekday = ( first.getDay() - weekStart + 7 ) % 7;
	start.setDate( first.getDate() - weekday );
	const days: Date[] = [];
	for ( let i = 0; i < 42; i += 1 ) {
		const day = new Date( start );
		day.setDate( start.getDate() + i );
		days.push( day );
	}
	return days;
}

function key( date: Date ): string {
	return `${ date.getFullYear() }-${ String( date.getMonth() + 1 ).padStart(
		2,
		'0'
	) }-${ String( date.getDate() ).padStart( 2, '0' ) }`;
}

export default function TaskCalendar( {
	board,
	filters,
	onOpen,
}: {
	board: string;
	filters: Filters;
	onOpen: ( uid: string ) => void;
} ) {
	const [ month, setMonth ] = useState( hereToday );
	// Which day, if any, is showing everything on it. A cell only has room
	// for four, and the rest used to be a count nobody could open — work
	// this view knew about and would not hand over.
	const [ opened, setOpened ] = useState( '' );

	const tasks = useQuery( {
		queryKey: [ 'tasks', 'board', board ],
		queryFn: async () =>
			(
				await api.get< { cards: TaskRow[] } >(
					`/boards/${ board }/cards`
				)
			).data.cards,
	} );

	if ( tasks.isPending ) {
		return <Skeleton className="h-64" />;
	}
	if ( tasks.isError ) {
		// Otherwise a month is drawn with nothing in it, which is the most
		// confident way to tell somebody they have no work due.
		return (
			<ErrorState
				error={ tasks.error }
				onRetry={ () => tasks.refetch() }
			/>
		);
	}

	const rows = ( tasks.data ?? [] ).filter( ( task ) =>
		matches( task, filters )
	);
	const byDay = new Map< string, TaskRow[] >();
	const undated: TaskRow[] = [];
	for ( const task of rows ) {
		if ( ! task.due_date ) {
			undated.push( task );
			continue;
		}
		const day = String( task.due_date ).slice( 0, 10 );
		byDay.set( day, [ ...( byDay.get( day ) ?? [] ), task ] );
	}

	const boot = getBoot();
	const days = gridFor(
		month,
		Number( boot.user?.weekStart ?? boot.workspace?.week_start ?? 1 )
	);
	const today = todayHere();
	const names = new Intl.DateTimeFormat(
		getBoot().locale.replace( '_', '-' ),
		{ weekday: 'short' }
	);
	// Forty-two cells say "+3 more"; which day each one is about has to be
	// in the name of the control, or they all read the same.
	const dates = new Intl.DateTimeFormat(
		getBoot().locale.replace( '_', '-' ),
		{ day: 'numeric', month: 'long' }
	);
	const title = new Intl.DateTimeFormat(
		getBoot().locale.replace( '_', '-' ),
		{ month: 'long', year: 'numeric' }
	).format( month );

	return (
		<div className="space-y-4">
			<div className="flex items-center gap-2">
				<Button
					size="sm"
					variant="ghost"
					aria-label={ __( 'The month before', 'cliezoo' ) }
					onPress={ () =>
						setMonth(
							new Date(
								month.getFullYear(),
								month.getMonth() - 1,
								1
							)
						)
					}
				>
					<ChevronLeft size={ 16 } aria-hidden="true" />
				</Button>
				<h3 className="text-sm font-semibold text-fg">{ title }</h3>
				<Button
					size="sm"
					variant="ghost"
					aria-label={ __( 'The month after', 'cliezoo' ) }
					onPress={ () =>
						setMonth(
							new Date(
								month.getFullYear(),
								month.getMonth() + 1,
								1
							)
						)
					}
				>
					<ChevronRight size={ 16 } aria-hidden="true" />
				</Button>
				<Button
					size="sm"
					variant="ghost"
					onPress={ () => setMonth( hereToday() ) }
				>
					{ __( 'This month', 'cliezoo' ) }
				</Button>
			</div>

			<div className="grid grid-cols-7 gap-px overflow-hidden rounded-lg border border-line bg-line">
				{ days.slice( 0, 7 ).map( ( day ) => (
					<div
						key={ `head-${ key( day ) }` }
						className="bg-sunken px-2 py-1 text-center text-xs font-medium text-subtle"
					>
						{ names.format( day ) }
					</div>
				) ) }
				{ days.map( ( day ) => {
					const id = key( day );
					const here = byDay.get( id ) ?? [];
					const outside = day.getMonth() !== month.getMonth();
					const all = opened === id;
					const extra = here.length - 4;
					return (
						<div
							key={ id }
							className={ cx(
								'min-h-24 bg-raised p-1.5',
								outside && 'bg-sunken',
								id === today && 'ring-1 ring-inset ring-accent'
							) }
						>
							<p className="text-xs tabular-nums text-subtle">
								{ day.getDate() }
							</p>
							<ul className="mt-1 space-y-1">
								{ ( all ? here : here.slice( 0, 4 ) ).map(
									( task ) => (
										<li key={ task.uid }>
											<button
												type="button"
												className={ cx(
													'w-full truncate rounded bg-sunken px-1.5 py-1 text-start text-xs text-fg hover:bg-accent-subtle',
													isLate( task ) &&
														'text-danger',
													task.completed_at &&
														'line-through opacity-70'
												) }
												onClick={ () =>
													onOpen( task.uid )
												}
											>
												{ task.title }
											</button>
										</li>
									)
								) }
								{ extra > 0 && (
									<li>
										<button
											type="button"
											className="w-full rounded px-1.5 py-0.5 text-start text-xs text-subtle hover:bg-sunken focus-visible:outline-2 focus-visible:outline-focus"
											aria-expanded={ all }
											aria-label={
												all
													? sprintf(
															/* translators: %s: a date, like 14 March. */
															__(
																'Show fewer tasks for %s',
																'cliezoo'
															),
															dates.format( day )
														)
													: sprintf(
															/* translators: 1: how many more tasks there are, 2: a date, like 14 March. */
															_n(
																'Show %1$d more task for %2$s',
																'Show %1$d more tasks for %2$s',
																extra,
																'cliezoo'
															),
															extra,
															dates.format( day )
														)
											}
											onClick={ () =>
												setOpened( all ? '' : id )
											}
										>
											{ all
												? __( 'Show fewer', 'cliezoo' )
												: sprintf(
														/* translators: %d: how many more there are. */
														__(
															'+%d more',
															'cliezoo'
														),
														extra
													) }
										</button>
									</li>
								) }
							</ul>
						</div>
					);
				} ) }
			</div>

			{ undated.length > 0 && (
				<section aria-labelledby="undated">
					<h3
						id="undated"
						className="mb-1.5 text-sm font-semibold text-fg"
					>
						{ __( 'No date on these', 'cliezoo' ) }
					</h3>
					<ul className="divide-y divide-line overflow-hidden rounded-lg border border-line bg-raised">
						{ undated.map( ( task ) => (
							<li key={ task.uid }>
								<button
									type="button"
									className="w-full truncate px-4 py-2 text-start text-sm text-fg hover:bg-sunken"
									onClick={ () => onOpen( task.uid ) }
								>
									{ task.title }
								</button>
							</li>
						) ) }
					</ul>
				</section>
			) }
		</div>
	);
}
