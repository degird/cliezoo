/**
 * The month, with every layer that has a date in it.
 *
 * The layers are toggles rather than tabs, because the question a studio has is
 * "what is happening in April", not "show me tasks". Each layer is a query
 * against the module that owns the date, so nothing here can disagree with the
 * record it came from.
 */
import { useMemo, useState, Suspense } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Link } from '@tanstack/react-router';
import {
	CalendarDays,
	ChevronLeft,
	ChevronRight,
	Link2,
	Plus,
} from 'lucide-react';
import {
	api,
	formatDate,
	formatTime,
	useQuery,
	type ApiError,
} from '@cliezoo/data';
import {
	Button,
	Checkbox,
	cx,
	ErrorState,
	Skeleton,
	Tab,
	TabList,
	TabPanel,
	Tabs,
	toast,
} from '@cliezoo/ui';
import { PageHeader } from '../../shell/Page';
import EntityList from '../../packages/app/list/EntityList';
import { Slot } from '../../packages/app/slot';
import { copyText } from '../../packages/app/copy';
import { recordPath } from '../../packages/app/registry';
import { EventDialog } from './EventDialog';

export type Entry = {
	title?: string;
	at: string;
	until?: string;
	all_day?: boolean;
	layer?: string;
	type?: string;
	uid?: string;
	status?: string;
	about?: string;
	/** The studio's day it is on, worked out by the server. */
	day?: string;
	/** Its own colour (a booking page's), over the layer's. */
	colour?: string | null;
};

/**
 * The days an entry is drawn on. A time kept in UTC is on the studio's day
 * the server names, not on its first ten characters (D-0225); a day off that
 * runs for a fortnight is on each of its days, not only the first (D-0228).
 *
 * @param one The entry.
 */
export function daysOf( one: Entry ): string[] {
	const first = one.day ?? String( one.at ).slice( 0, 10 );
	const last = one.all_day && one.until ? one.until.slice( 0, 10 ) : first;
	const out = [ first ];
	const at = new Date( first + 'T12:00:00Z' );
	// Two months at most: no day off is longer, and a bad date cannot loop.
	for ( let i = 0; i < 62; i++ ) {
		at.setUTCDate( at.getUTCDate() + 1 );
		const next = at.toISOString().slice( 0, 10 );
		if ( next > last ) {
			break;
		}
		out.push( next );
	}
	return out;
}

type Answer = {
	entries?: Entry[];
	layers?: Array< { id: string; label: string; colour: string } >;
	crowded?: string[];
};

/**
 * The six weeks a month is drawn in, Monday first.
 *
 * @param month Any day in the month.
 */
function gridFor( month: Date ): Date[] {
	const first = new Date( month.getFullYear(), month.getMonth(), 1 );
	const start = new Date( first );
	start.setDate( first.getDate() - ( ( first.getDay() + 6 ) % 7 ) );
	const days: Date[] = [];
	for ( let at = 0; at < 42; at += 1 ) {
		const day = new Date( start );
		day.setDate( start.getDate() + at );
		days.push( day );
	}
	return days;
}

/**
 * A day as the server writes one.
 *
 * @param date The day.
 */
function key( date: Date ): string {
	return `${ date.getFullYear() }-${ String( date.getMonth() + 1 ).padStart(
		2,
		'0'
	) }-${ String( date.getDate() ).padStart( 2, '0' ) }`;
}

/** What a document entry is about, in a word. */
const ABOUT = (): Record< string, string > => ( {
	closes: __( 'closes', 'cliezoo' ),
	ends: __( 'ends', 'cliezoo' ),
	renews: __( 'renews', 'cliezoo' ),
} );

/** The ways the calendar can be looked at. */
type View = 'month' | 'week' | 'day' | 'agenda';

/**
 * The days a view covers, from the day it is anchored on.
 *
 * @param view   The view.
 * @param anchor Any day in it.
 */
function daysFor( view: View, anchor: Date ): Date[] {
	if ( 'month' === view ) {
		return gridFor( anchor );
	}
	const start = new Date(
		anchor.getFullYear(),
		anchor.getMonth(),
		anchor.getDate()
	);
	if ( 'week' === view ) {
		start.setDate( start.getDate() - ( ( start.getDay() + 6 ) % 7 ) );
	}
	const length = { week: 7, day: 1, agenda: 30 }[ view ];
	return Array.from( { length }, ( _unused, at ) => {
		const day = new Date( start );
		day.setDate( start.getDate() + at );
		return day;
	} );
}

export default function CalendarScreen() {
	const [ tab, setTab ] = useState( 'calendar' );
	const [ month, setMonth ] = useState( () => new Date() );
	const [ view, setView ] = useState< View >( 'month' );
	const [ off, setOff ] = useState< string[] >( [] );
	const [ mine, setMine ] = useState( false );
	const [ adding, setAdding ] = useState( false );

	const days = useMemo( () => daysFor( view, month ), [ view, month ] );
	const from = key( days[ 0 ] );
	const to = key( days[ days.length - 1 ] );

	const said = useQuery< Answer >( {
		queryKey: [ 'calendar', from, to, mine ],
		queryFn: async () =>
			(
				await api.get< Answer >( '/calendar', {
					from,
					to,
					mine: mine ? 1 : 0,
				} )
			).data,
	} );

	const layers = said.data?.layers ?? [];
	const shown = ( said.data?.entries ?? [] ).filter(
		( one ) => ! off.includes( String( one.layer ?? '' ) )
	);

	const byDay = useMemo( () => {
		const out: Record< string, Entry[] > = {};
		for ( const one of shown ) {
			for ( const day of daysOf( one ) ) {
				out[ day ] = out[ day ] ?? [];
				out[ day ].push( one );
			}
		}
		return out;
	}, [ shown ] );

	const colourOf = ( layer: string ) =>
		layers.find( ( one ) => one.id === layer )?.colour ?? '#94A3B8';

	const feed = async () => {
		try {
			const { data } = await api.post< { url?: string } >(
				'/calendar/feed'
			);
			copyText(
				data.url ?? '',
				__(
					'A feed of your own dates, copied. Anyone with it can read them, so keep it to yourself.',
					'cliezoo'
				)
			);
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	// A month moves by a month; the others by as many days as they show.
	const step = ( by: number ) =>
		setMonth( ( was ) =>
			'month' === view
				? new Date( was.getFullYear(), was.getMonth() + by, 1 )
				: new Date(
						was.getFullYear(),
						was.getMonth(),
						was.getDate() + by * days.length
					)
		);

	const heading =
		'month' === view
			? month.toLocaleDateString( undefined, {
					month: 'long',
					year: 'numeric',
				} )
			: sprintf(
					/* translators: 1: first day shown, 2: last day shown. */
					__( '%1$s – %2$s', 'cliezoo' ),
					formatDate( from ),
					formatDate( to )
				);

	/**
	 * One entry, as a line: its colour, when (in the views that have the
	 * room), what it is, and a link to the record it belongs to.
	 *
	 * @param one      The entry.
	 * @param at       Its place in the list.
	 * @param withTime Whether to say the time.
	 */
	const entryLine = ( one: Entry, at: number, withTime: boolean ) => {
		const to2 = recordPath(
			String( one.type ?? '' ),
			String( one.uid ?? '' )
		);
		const label = (
			<span className="flex min-h-6 items-center gap-2 py-0.5">
				<span
					aria-hidden="true"
					className="inline-block h-2 w-2 shrink-0 rounded-full"
					style={ {
						backgroundColor:
							one.colour || colourOf( String( one.layer ?? '' ) ),
					} }
				/>
				{ withTime && (
					<span className="w-16 shrink-0 tabular-nums text-muted">
						{ one.all_day
							? __( 'All day', 'cliezoo' )
							: formatTime( String( one.at ) ) }
					</span>
				) }
				<span className="min-w-0 truncate">
					{ String( one.title ?? '' ) }
					{ !! one.about && (
						<span className="ms-1 text-muted">
							{ ABOUT()[ String( one.about ) ] ??
								String( one.about ) }
						</span>
					) }
				</span>
			</span>
		);
		return (
			<li
				key={ at }
				className={ cx(
					'text-sm',
					'cancelled' === one.status && 'text-muted line-through'
				) }
			>
				{ to2 ? (
					<Link to={ to2 } className="block min-h-6 hover:underline">
						{ label }
					</Link>
				) : (
					label
				) }
			</li>
		);
	};

	return (
		<>
			<PageHeader
				title={ __( 'Calendar', 'cliezoo' ) }
				actions={
					<>
						<Slot name="calendar.toolbar" variant="chip" />
						<Button
							icon={ <Link2 size={ 15 } aria-hidden="true" /> }
							onPress={ feed }
						>
							{ __( 'Feed of my dates', 'cliezoo' ) }
						</Button>
						<Button
							variant="primary"
							icon={ <Plus size={ 16 } aria-hidden="true" /> }
							onPress={ () => setAdding( true ) }
						>
							{ __( 'Add something', 'cliezoo' ) }
						</Button>
					</>
				}
			/>

			{ /* Two ways in, as the spec asks: the month with everything on it,
			   and the meetings as a list of their own. */ }
			<Tabs
				selectedKey={ tab }
				onSelectionChange={ ( picked: unknown ) =>
					setTab( String( picked ) )
				}
			>
				<TabList
					aria-label={ __( 'Calendar', 'cliezoo' ) }
					className="mx-4 mt-2 flex gap-1 border-b border-line"
				>
					{ [
						[ 'calendar', __( 'Calendar', 'cliezoo' ) ],
						[ 'meetings', __( 'Meetings', 'cliezoo' ) ],
					].map( ( [ id, label ] ) => (
						<Tab
							key={ id }
							id={ id }
							className="cursor-pointer whitespace-nowrap px-3 py-2 text-sm text-muted outline-none data-[selected]:border-b-2 data-[selected]:border-accent data-[selected]:text-fg data-[focus-visible]:ring-2 data-[focus-visible]:ring-accent"
						>
							{ label }
						</Tab>
					) ) }
				</TabList>
				<TabPanel id="meetings">
					<Suspense fallback={ <Skeleton className="m-4 h-64" /> }>
						<EntityList
							entity="meetings"
							label={ __( 'Meetings', 'cliezoo' ) }
							columns={ [
								'title',
								'starts_at',
								'minutes',
								'place',
								'client',
								'owner',
								'status',
							] }
							rowHref={ ( row: { uid: string } ) =>
								`/meetings/${ row.uid }`
							}
						/>
					</Suspense>
				</TabPanel>
				<TabPanel id="calendar">
					<div className="flex flex-col gap-4 p-4">
						<div className="flex flex-wrap items-center gap-2">
							<Button
								size="sm"
								variant="ghost"
								icon={
									<ChevronLeft
										size={ 15 }
										aria-hidden="true"
									/>
								}
								onPress={ () => step( -1 ) }
							>
								{ __( 'Earlier', 'cliezoo' ) }
							</Button>
							<h2 className="min-w-40 text-center text-sm font-semibold text-fg">
								{ heading }
							</h2>
							<Button
								size="sm"
								variant="ghost"
								icon={
									<ChevronRight
										size={ 15 }
										aria-hidden="true"
									/>
								}
								onPress={ () => step( 1 ) }
							>
								{ __( 'Later', 'cliezoo' ) }
							</Button>
							<Button
								size="sm"
								variant="ghost"
								onPress={ () => setMonth( new Date() ) }
							>
								{ 'month' === view
									? __( 'This month', 'cliezoo' )
									: __( 'Today', 'cliezoo' ) }
							</Button>
							<div
								role="group"
								aria-label={ __(
									'How to look at it',
									'cliezoo'
								) }
								className="flex gap-1"
							>
								{ (
									[
										[ 'month', __( 'Month', 'cliezoo' ) ],
										[ 'week', __( 'Week', 'cliezoo' ) ],
										[ 'day', __( 'Day', 'cliezoo' ) ],
										[ 'agenda', __( 'Agenda', 'cliezoo' ) ],
									] as Array< [ View, string ] >
								 ).map( ( [ id, label ] ) => (
									<Button
										key={ id }
										size="sm"
										variant={
											view === id ? 'secondary' : 'ghost'
										}
										aria-pressed={ view === id }
										onPress={ () => setView( id ) }
									>
										{ label }
									</Button>
								) ) }
							</div>
							<span className="flex-1" />
							<Checkbox
								isSelected={ mine }
								onChange={ ( yes: boolean ) => setMine( yes ) }
							>
								{ __( 'Only mine', 'cliezoo' ) }
							</Checkbox>
						</div>

						<fieldset
							aria-label={ __( 'What to show', 'cliezoo' ) }
							className="flex flex-wrap gap-3 rounded-lg border border-line bg-surface p-3"
						>
							<Slot name="calendar.views" variant="chip" />
							{ layers.map( ( one ) => (
								<Checkbox
									key={ one.id }
									isSelected={ ! off.includes( one.id ) }
									onChange={ ( yes: boolean ) =>
										setOff( ( was ) =>
											yes
												? was.filter(
														( id ) => id !== one.id
													)
												: [ ...was, one.id ]
										)
									}
								>
									<span className="flex items-center gap-2">
										<span
											aria-hidden="true"
											className="inline-block h-2.5 w-2.5 rounded-full"
											style={ {
												backgroundColor: one.colour,
											} }
										/>
										{ one.label }
									</span>
								</Checkbox>
							) ) }
						</fieldset>

						{ !! said.data?.crowded?.length && (
							<p className="text-xs text-muted">
								{ __(
									'There is more in this month than the calendar can draw. Narrow it with the layers above, or open the records themselves.',
									'cliezoo'
								) }
							</p>
						) }

						{ said.isPending && <Skeleton className="h-96" /> }
						{ said.isError && (
							<ErrorState
								error={ said.error }
								onRetry={ () => said.refetch() }
							/>
						) }

						{ !! said.data &&
							( 'week' === view || 'day' === view ) && (
								<div
									className={ cx(
										'grid gap-2',
										'week' === view && 'md:grid-cols-7'
									) }
								>
									{ days.map( ( day ) => {
										const id = key( day );
										const here = [
											...( byDay[ id ] ?? [] ),
										].sort(
											( a, b ) =>
												Number( ! a.all_day ) -
													Number( ! b.all_day ) ||
												String( a.at ).localeCompare(
													String( b.at )
												)
										);
										return (
											<section
												key={ id }
												aria-label={ formatDate( id ) }
												className="min-h-24 rounded-lg border border-line bg-surface p-2"
											>
												<h3 className="mb-1 text-xs font-medium text-muted">
													{ day.toLocaleDateString(
														undefined,
														{
															weekday: 'short',
															day: 'numeric',
															month: 'short',
														}
													) }
												</h3>
												{ here.length ? (
													<ul className="flex flex-col gap-1">
														{ here.map(
															( one, at ) =>
																entryLine(
																	one,
																	at,
																	true
																)
														) }
													</ul>
												) : (
													<p className="text-xs text-muted">
														{ __(
															'Nothing',
															'cliezoo'
														) }
													</p>
												) }
											</section>
										);
									} ) }
								</div>
							) }

						{ !! said.data && 'agenda' === view && (
							<div className="flex flex-col gap-3">
								{ days
									.filter(
										( day ) =>
											!! byDay[ key( day ) ]?.length
									)
									.map( ( day ) => {
										const id = key( day );
										const here = [
											...( byDay[ id ] ?? [] ),
										].sort( ( a, b ) =>
											String( a.at ).localeCompare(
												String( b.at )
											)
										);
										return (
											<section
												key={ id }
												aria-label={ formatDate( id ) }
											>
												<h3 className="mb-1 border-b border-line pb-1 text-sm font-semibold text-fg">
													{ day.toLocaleDateString(
														undefined,
														{
															weekday: 'long',
															day: 'numeric',
															month: 'long',
														}
													) }
												</h3>
												<ul className="flex flex-col gap-1">
													{ here.map( ( one, at ) =>
														entryLine(
															one,
															at,
															true
														)
													) }
												</ul>
											</section>
										);
									} ) }
							</div>
						) }

						{ !! said.data && 'month' === view && (
							<div
								role="grid"
								aria-label={ __( 'The month', 'cliezoo' ) }
								className="overflow-hidden rounded-lg border border-line"
							>
								<div role="row" className="grid grid-cols-7">
									{ [ 1, 2, 3, 4, 5, 6, 7 ].map( ( dow ) => {
										const when = new Date(
											2026,
											0,
											4 + dow
										);
										return (
											<div
												key={ dow }
												role="columnheader"
												className="border-b border-line bg-sunken px-2 py-1 text-xs font-medium text-muted"
											>
												{ when.toLocaleDateString(
													undefined,
													{
														weekday: 'short',
													}
												) }
											</div>
										);
									} ) }
								</div>

								{ [ 0, 1, 2, 3, 4, 5 ].map( ( week ) => (
									<div
										key={ week }
										role="row"
										className="grid grid-cols-7"
									>
										{ days
											.slice( week * 7, week * 7 + 7 )
											.map( ( day ) => {
												const id = key( day );
												const here = byDay[ id ] ?? [];
												const other =
													day.getMonth() !==
													month.getMonth();
												return (
													<div
														key={ id }
														role="gridcell"
														className={ cx(
															'min-h-28 border-b border-e border-line p-1 align-top',
															other &&
																'bg-sunken/40'
														) }
													>
														<p
															className={ cx(
																'mb-1 text-xs',
																other
																	? 'text-muted'
																	: 'text-fg'
															) }
														>
															{ day.getDate() }
														</p>
														<ul className="flex flex-col gap-1">
															{ here.map(
																( one, at ) => {
																	const to2 =
																		recordPath(
																			String(
																				one.type ??
																					''
																			),
																			String(
																				one.uid ??
																					''
																			)
																		);
																	const label =
																		(
																			<span className="flex min-h-6 items-center gap-1 py-0.5">
																				<span
																					aria-hidden="true"
																					className="inline-block h-2 w-2 shrink-0 rounded-full"
																					style={ {
																						backgroundColor:
																							one.colour ||
																							colourOf(
																								String(
																									one.layer ??
																										''
																								)
																							),
																					} }
																				/>
																				<span className="min-w-0 truncate">
																					{ String(
																						one.title ??
																							''
																					) }
																					{ !! one.about && (
																						<span className="ms-1 text-muted">
																							{ ABOUT()[
																								String(
																									one.about
																								)
																							] ??
																								String(
																									one.about
																								) }
																						</span>
																					) }
																				</span>
																			</span>
																		);
																	return (
																		<li
																			key={
																				at
																			}
																			className={ cx(
																				'text-xs',
																				'cancelled' ===
																					one.status &&
																					'text-muted line-through'
																			) }
																		>
																			{ to2 ? (
																				<Link
																					to={
																						to2
																					}
																					className="block min-h-6 hover:underline"
																				>
																					{
																						label
																					}
																				</Link>
																			) : (
																				label
																			) }
																		</li>
																	);
																}
															) }
														</ul>
													</div>
												);
											} ) }
									</div>
								) ) }
							</div>
						) }

						{ ! said.isPending && ! shown.length && (
							<p className="flex items-center gap-2 text-sm text-muted">
								<CalendarDays size={ 15 } aria-hidden="true" />
								{ sprintf(
									/* translators: %s: a month and year, or a range of days. */
									__( 'Nothing dated in %s.', 'cliezoo' ),
									heading
								) }
							</p>
						) }

						<p className="text-xs text-muted">
							{ sprintf(
								/* translators: %s: a date. */
								__(
									'Showing what is dated from %s.',
									'cliezoo'
								),
								formatDate( from )
							) }
						</p>
					</div>
				</TabPanel>
			</Tabs>

			{ adding && (
				<EventDialog
					onClose={ () => setAdding( false ) }
					onSaved={ () => said.refetch() }
				/>
			) }
		</>
	);
}
