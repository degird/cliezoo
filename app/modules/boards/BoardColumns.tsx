/**
 * The columns themselves: what is in each, and moving things between them.
 */
import { Suspense, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	ArrowDownUp,
	ChevronLeft,
	ChevronRight,
	ChevronsDownUp,
	ChevronsUpDown,
	Link2,
	MoreHorizontal,
	Plus,
} from 'lucide-react';
import {
	api,
	can,
	getBoot,
	useQuery,
	useQueryClient,
	type ApiError,
	type ProFeature,
} from '@cliezoo/data';
import {
	Alert,
	Button,
	Checkbox,
	ConfirmDialog,
	Dialog,
	DragList,
	Select,
	EmptyState,
	ErrorState,
	ProChip,
	ProInfoBody,
	proFeaturesFor,
	Menu,
	MenuItem,
	MenuTrigger,
	SearchField,
	Skeleton,
	TextField,
	cx,
	toast,
} from '@cliezoo/ui';
import { copyText } from '../../packages/app/copy';
import { Slot, useSlotFills } from '../../packages/app/slot';
import { TaskCardMenu } from './TaskCardMenu';
import { TaskCard, type TaskRow } from './TaskCard';
import { matches, type Filters } from './TaskFilters';
import type { BoardList } from './BoardScreen';

/**
 * What to paint behind the columns.
 *
 * A background is a colour or the address of a picture, which is the one
 * place a board lets somebody type something that ends up in CSS. A colour
 * is passed through; anything else has to parse as an ordinary https
 * address before it becomes a url(), so a value typed into a text field
 * cannot close the bracket and keep going.
 *
 * @param value What the board has.
 * @return      Style for the board area, or nothing.
 */
/** The colours a list and its cards may be given. */
const LIST_COLOURS = () => [
	{ id: '', label: __( 'None', 'cliezoo' ) },
	{ id: '#0458FB', label: __( 'Blue', 'cliezoo' ) },
	{ id: '#16A34A', label: __( 'Green', 'cliezoo' ) },
	{ id: '#CA8A04', label: __( 'Amber', 'cliezoo' ) },
	{ id: '#DC2626', label: __( 'Red', 'cliezoo' ) },
	{ id: '#8B5CF6', label: __( 'Violet', 'cliezoo' ) },
];

/** The most a picker asks for; past that it is searched. */
const PICKER_LIMIT = 100;

/** The widths a list can be drawn at. */
/**
 * How many cards a column draws before it offers the rest. A board is
 * read a screenful at a time, and a column of a thousand cards in the
 * page is a board nobody can use.
 */
export const CARDS_AT_A_TIME = 100;

/**
 * What a column's header says about how many cards are in it.
 *
 * Only the cards that came back are counted. The board's own total counts
 * everything in the list, including cards this person may not see, so a
 * header taken from it promises cards that will never arrive and a
 * "Show more" that can never be offered. When a filter is on, the header
 * says so rather than letting the narrowing read as paging.
 *
 * @param drawn    How many cards the column is drawing.
 * @param matching How many of the returned cards the filter lets through.
 * @param held     How many cards came back for this list.
 */
export function columnCount(
	drawn: number,
	matching: number,
	held: number
): string {
	if ( drawn < matching ) {
		return sprintf(
			/* translators: 1: how many so far, 2: how many there are. */
			__( '%1$d of %2$d', 'cliezoo' ),
			drawn,
			matching
		);
	}
	if ( matching < held ) {
		return sprintf(
			/* translators: 1: how many cards match the filter, 2: how many are in the list. */
			__( '%1$d of %2$d match', 'cliezoo' ),
			matching,
			held
		);
	}
	return String( held );
}

const LIST_WIDTH: Record< string, string > = {
	sm: 'w-60',
	md: 'w-72',
	lg: 'w-96',
};

export function backdrop(
	value?: string | null
): Record< string, string > | undefined {
	const want = ( value ?? '' ).trim();
	if ( '' === want ) {
		return undefined;
	}
	if ( /^#[0-9a-f]{3,8}$/i.test( want ) ) {
		return { backgroundColor: want };
	}
	// Parsed rather than pattern-matched, and only https: a value typed
	// into a text field must not be able to close the bracket and keep
	// going, or name a scheme that is not a picture.
	try {
		const url = new URL( want );
		// The site's own signed picture may be plain http on a local
		// install; anything from elsewhere has to be https.
		const ours =
			'undefined' !== typeof window &&
			url.origin === window.location.origin;
		if (
			( 'https:' === url.protocol || ours ) &&
			! /["'()\\]/.test( url.href )
		) {
			return { backgroundImage: `url("${ url.href }")` };
		}
	} catch {
		return undefined;
	}
	return undefined;
}

/**
 * The column's full order after a drop, given where it landed on screen.
 *
 * A filter hides cards without moving them, so the place a card was
 * dropped is an index into what is visible while the column has to be
 * renumbered as a whole. Dropping a card above the second of three visible
 * cards means "this now comes before that one", wherever that one sits
 * among the twenty in the column — not "second in the column", which is
 * what a filtered board used to do to anybody who dragged anything.
 *
 * @param order The column's cards, all of them, in order.
 * @param shown The ones on screen, in order, as they were before the drop.
 * @param ids   The cards being moved.
 * @param index Where it landed among `shown`, as React Aria measured it.
 * @return      The column's new order.
 */
export function dropAt(
	order: string[],
	shown: string[],
	ids: string[],
	index: number
): string[] {
	// Dropped on itself: the gesture says "put it where it already is".
	if ( ids.includes( shown[ index ] ) ) {
		return [ ...order ];
	}
	const next = order.filter( ( one ) => ! ids.includes( one ) );
	// The card it landed above. Anchoring to that card rather than to the
	// one before it is what keeps the gesture honest when something is
	// hidden in between, and past the last visible card it means the end of
	// the column rather than the end of what is visible.
	const anchor = shown
		.slice( index )
		.find( ( one ) => ! ids.includes( one ) && next.includes( one ) );
	const where = undefined === anchor ? next.length : next.indexOf( anchor );
	next.splice( where, 0, ...ids );
	return next;
}

/** The two cards a dropped one now sits between. */
export interface Anchors {
	/** The uid it now comes before, or nothing at the end of the column. */
	before?: string;
	/** The uid it now comes after, or nothing at the top of the column. */
	after?: string;
}

/**
 * The neighbours to tell the server about, rather than the whole column.
 *
 * A board hides cards two ways — a filter, and not being allowed to see
 * them — so the order worked out here is only ever part of the column.
 * Sending it whole makes the server renumber from a list the dragger could
 * not fully see, which scrambles the column for everybody who sees more of
 * it. Two neighbours are the whole of what the gesture actually said.
 *
 * @param order The column as it should now read, as far as this screen knows.
 * @param ids   The cards that moved.
 * @return      What they came to sit between.
 */
export function anchors( order: string[], ids: string[] ): Anchors {
	const moved = new Set( ids );
	const first = order.findIndex( ( one ) => moved.has( one ) );
	if ( first < 0 ) {
		return {};
	}
	let last = first;
	while ( last + 1 < order.length && moved.has( order[ last + 1 ] ) ) {
		last += 1;
	}
	return {
		...( first > 0 ? { after: order[ first - 1 ] } : {} ),
		...( last + 1 < order.length ? { before: order[ last + 1 ] } : {} ),
	};
}

/**
 * Where a card ended up, for the line that says so out loud.
 *
 * A board rearranging is the whole point of a board and it happens
 * entirely in pictures: a card slides, a column renumbers, and nothing at
 * all is said. Somebody who moved it by keyboard has no other way of
 * knowing whether it landed where they meant.
 *
 * @param title The card.
 * @param list  The list it is in now.
 * @param at    Its place in that list, counting from one.
 * @param of    How many cards that list now has.
 */
export function movedLabel(
	title: string,
	list: string,
	at: number,
	of: number
): string {
	return sprintf(
		/* translators: 1: a card's title, 2: a list's name, 3: its place in the list, 4: how many cards the list has. */
		__( '%1$s moved to %2$s, %3$d of %4$d.', 'cliezoo' ),
		title,
		list,
		at,
		of
	);
}

/**
 * Whether a drop crossed the line where work is finished.
 *
 * Dropping a card in the done column finishes it, and dragging one out
 * again clears who finished it and when. Both are real changes to the
 * record made by a gesture that only looks like tidying, so both have to
 * be said out loud.
 *
 * @param lists The board's lists.
 * @param from  The list the card was in.
 * @param to    The list it landed in.
 * @return      What the drop did, or nothing when it crossed no line.
 */
export function crossed(
	lists: Array< { uid: string; is_done?: boolean } >,
	from: string,
	to: string
): 'finished' | 'reopened' | null {
	if ( ! from || ! to || from === to ) {
		return null;
	}
	const isDone = ( uid: string ) =>
		!! lists.find( ( one ) => one.uid === uid )?.is_done;
	if ( isDone( to ) === isDone( from ) ) {
		return null;
	}
	return isDone( to ) ? 'finished' : 'reopened';
}

/**
 * The board's cards after one column has been re-ordered.
 *
 * Pulled out of the drag handler so it can be checked on its own: an
 * optimistic update that gets this wrong shows somebody a board that is
 * not the board, and only puts itself right when the request comes back.
 *
 * @param cards      Every card on the board, in order.
 * @param order      The uids of the target column, in the order they should be.
 * @param list       The column, as a card's list reference.
 * @param list.uid   Its uid.
 * @param list.label Its name.
 * @return           The cards, with that column rewritten.
 */
export function dragged(
	cards: TaskRow[],
	order: string[],
	list: { uid: string; label: string }
): TaskRow[] {
	const byUid = new Map( cards.map( ( one ) => [ one.uid, one ] ) );
	const moved = order
		.map( ( one ) => byUid.get( one ) )
		.filter( ( one ): one is TaskRow => !! one )
		.map( ( one ) => ( { ...one, list } ) );
	const taken = new Set( moved.map( ( one ) => one.uid ) );
	// Order only matters within a column, so everything not in the one
	// being renumbered keeps the order it already had.
	return [
		...cards.filter(
			( one ) =>
				( one.list?.uid ?? '' ) !== list.uid && ! taken.has( one.uid )
		),
		...moved,
	];
}

export function BoardColumns( {
	board,
	lists,
	filters,
	onOpen,
	onChanged,
	onPasteInto,
	background,
	listWidth = 'md',
}: {
	board: string;
	lists: BoardList[];
	filters: Filters;
	onOpen: ( uid: string ) => void;
	onChanged: () => void;
	/** Opens the board's paste dialog, already pointed at one list. */
	onPasteInto?: ( list: string ) => void;
	/**
	 * The board's background: a colour, or the address of a picture. Stored
	 * since the module was written and drawn nowhere until now.
	 */
	background?: string | null;
	/** How wide each list is drawn, from the board's settings. */
	listWidth?: string;
} ) {
	const queries = useQueryClient();
	const canWrite = can.write( getBoot().user );
	// How far each column has been opened, by list uid.
	const [ reach, setReach ] = useState< Record< string, number > >( {} );
	// The last thing the board did, for the line that says it.
	const [ said, setSaid ] = useState( '' );
	// More open cards than one answer holds: said, not left out (G-0326).
	const [ more, setMore ] = useState( false );

	// One request for the whole board rather than one per column: a board
	// with eight columns should not be eight round trips, and moving a card
	// between two of them should not have to invalidate two caches.
	const tasks = useQuery( {
		queryKey: [ 'tasks', 'board', board ],
		queryFn: async () => {
			const { data } = await api.get< {
				cards: TaskRow[];
				more?: boolean;
			} >( `/boards/${ board }/cards` );
			setMore( !! data.more );
			return data.cards;
		},
	} );

	const refresh = () => {
		queries.invalidateQueries( { queryKey: [ 'tasks' ] } );
		onChanged();
	};

	// Two lists per column: what is shown, and what is actually in it. A
	// drag has to renumber the second, or the cards a filter is hiding are
	// quietly shuffled by somebody who cannot see them.
	const inList = ( list: string ): TaskRow[] =>
		( tasks.data ?? [] ).filter(
			( task ) => ( task.list?.uid ?? '' ) === list
		);
	const shownIn = ( list: string ): TaskRow[] =>
		inList( list ).filter( ( task ) => matches( task, filters ) );

	const move = async (
		ids: string[],
		list: string,
		index: number,
		order: string[],
		shown: string[]
	) => {
		const uid = ids[ 0 ];
		if ( ! uid ) {
			return;
		}
		const next = dropAt( order, shown, ids, index );

		// The card moves now, not when the server agrees. Waiting for the
		// round trip means a card that springs back to where it was and
		// then jumps again a moment later, which reads as a failed drag
		// every time even when nothing failed. If the server does refuse,
		// the board goes back to exactly what it was and says why.
		const key = [ 'tasks', 'board', board ];
		const before = queries.getQueryData< TaskRow[] >( key );
		const was = before?.find( ( one ) => one.uid === uid )?.list?.uid ?? '';
		// Worked out before the board is repainted: it is where the card
		// goes back to if the drop turns out not to be what was wanted.
		const home = anchors(
			( before ?? [] )
				.filter( ( one ) => ( one.list?.uid ?? '' ) === was )
				.map( ( one ) => one.uid ),
			ids
		);
		const into = lists.find( ( one ) => one.uid === list )?.name ?? '';
		if ( before ) {
			queries.setQueryData(
				key,
				dragged( before, next, { uid: list, label: into } )
			);
			// Said as the card moves, not when the server agrees: the
			// board has already redrawn by then, and an announcement that
			// trails the picture by a round trip is about the wrong card.
			setSaid(
				movedLabel(
					before.find( ( one ) => one.uid === uid )?.title ?? '',
					into,
					next.indexOf( uid ) + 1,
					next.length
				)
			);
		}

		try {
			await api.post( `/tasks/${ uid }/drag`, {
				list,
				...anchors( next, ids ),
			} );
			refresh();
			const did = crossed( lists, was, list );
			if ( did ) {
				// Putting it back finishes or reopens it again, which is
				// the state it was in. The name and time on a completion
				// that was cleared cannot come back — only a fresh stamp
				// can — which is why the words say what was lost.
				const undo = {
					label: __( 'Undo', 'cliezoo' ),
					onAction: () => {
						api.post( `/tasks/${ uid }/drag`, {
							list: was,
							...home,
						} )
							.then( refresh )
							.catch( ( error: unknown ) =>
								toast.error( ( error as ApiError ).message )
							);
					},
				};
				if ( 'finished' === did ) {
					toast.success(
						__(
							'Finished, with your name and the time on it.',
							'cliezoo'
						),
						{ action: undo }
					);
				} else {
					toast.warning(
						__(
							'Reopened. Who finished it, and when, is no longer recorded.',
							'cliezoo'
						),
						{ action: undo }
					);
				}
			}
		} catch ( error ) {
			if ( before ) {
				queries.setQueryData( key, before );
			}
			toast.error( ( error as ApiError ).message );
		}
	};

	if ( tasks.isPending ) {
		return <Skeleton className="h-64" />;
	}
	if ( tasks.isError ) {
		// Without this the board renders in full with every column reading
		// "Nothing here", which is the most confident way to be wrong.
		return (
			<ErrorState
				error={ tasks.error }
				onRetry={ () => tasks.refetch() }
			/>
		);
	}
	if ( ! lists.length ) {
		return (
			<EmptyState title={ __( 'This board has no lists', 'cliezoo' ) }>
				{ __(
					'A list is a status — Open, Doing, Done — and a card lives in one. Add the first and the board starts working.',
					'cliezoo'
				) }
			</EmptyState>
		);
	}

	return (
		<>
			{ more && (
				<Alert tone="warning">
					{ __(
						'This board has more open cards than can be shown at once. Archive finished cards, or split the board.',
						'cliezoo'
					) }
				</Alert>
			) }
			<div
				className="flex gap-3 overflow-x-auto rounded-xl bg-cover bg-center p-2 pb-3"
				style={ backdrop( background ) }
			>
				{ /* On the page from the start, so that it speaks when the
			     words change rather than arriving with them. */ }
				<p className="sr-only" role="status">
					{ said }
				</p>
				{ lists.map( ( list ) => {
					const all = shownIn( list.uid );
					// A column of a thousand cards is a thousand cards in the
					// page, and a board of eight such columns is unusable. A
					// column draws a screenful at a time and says how many
					// there are; the rest arrive when they are asked for.
					const rows = all.slice(
						0,
						reach[ list.uid ] ?? CARDS_AT_A_TIME
					);
					const held = inList( list.uid );
					const order = held.map( ( row ) => row.uid );
					const later = all.length - rows.length;
					return (
						<section
							key={ list.uid }
							aria-label={ list.name }
							className={ cx(
								'flex shrink-0 flex-col rounded-xl bg-sunken p-2',
								list.collapsed
									? 'w-12'
									: ( LIST_WIDTH[ listWidth ] ?? 'w-72' )
							) }
						>
							{ /* A folded list keeps its name and its count, sideways, because a column you cannot identify is a column you cannot unfold on purpose. */ }
							<header
								className={ cx(
									'flex gap-2 px-1 pb-2',
									list.collapsed
										? 'flex-col items-center'
										: 'items-center'
								) }
							>
								{ !! list.color && (
									<span
										aria-hidden="true"
										className="size-2.5 rounded-full"
										style={ {
											backgroundColor: list.color,
										} }
									/>
								) }
								<h3
									className={ cx(
										'text-sm font-semibold text-fg',
										list.collapsed &&
											'[writing-mode:vertical-rl] whitespace-nowrap'
									) }
								>
									{ list.name }
								</h3>
								<span className="text-xs tabular-nums text-subtle">
									{ columnCount(
										rows.length,
										all.length,
										held.length
									) }
								</span>
								{ /* What an add-on says about the list (Pro's WIP limit). */ }
								<Slot
									name="board.list-header"
									badge={ false }
									props={ {
										board,
										list: list.uid,
										held: held.length,
									} }
								/>
								{ canWrite && (
									<ListMenu
										board={ board }
										list={ list }
										lists={ lists }
										onChanged={ refresh }
										onPasteInto={ onPasteInto }
									/>
								) }
							</header>

							{ /*
						   A folded column still takes a drop, mouse or
						   keyboard: folding a column is tidying, not
						   closing it, and a column that cannot be dropped
						   into has to be unfolded first for no reason. It
						   holds no cards while folded, so anything dropped
						   on it joins the end.
						 */ }
							<Suspense
								fallback={ <Skeleton className="h-20" /> }
							>
								<DragList
									listId={ list.uid }
									label={ sprintf(
										/* translators: %s: a list name. */
										__( 'Cards in %s', 'cliezoo' ),
										list.name
									) }
									items={
										list.collapsed
											? []
											: rows.map( ( task ) => ( {
													id: task.uid,
													label: task.title,
													children: (
														<TaskCard
															task={ task }
															tint={
																list.task_color
															}
															menu={
																canWrite ? (
																	<TaskCardMenu
																		task={
																			task
																		}
																		onOpen={
																			onOpen
																		}
																		onChanged={
																			refresh
																		}
																	/>
																) : undefined
															}
														/>
													),
												} ) )
									}
									empty={
										<p className="px-1 py-6 text-center text-xs text-subtle">
											{ list.collapsed
												? __( 'Folded', 'cliezoo' )
												: __(
														'Nothing here',
														'cliezoo'
													) }
										</p>
									}
									onOpen={ onOpen }
									// The order sent is this column's, with the
									// card put where it landed — whether it came
									// from here or from another column, since a
									// card that was not in this list is simply
									// not in the list being re-numbered.
									onDrop={ ( ids, _from, index ) =>
										move(
											ids,
											list.uid,
											index,
											order,
											list.collapsed
												? []
												: rows.map( ( row ) => row.uid )
										)
									}
								/>
							</Suspense>

							{ later > 0 && ! list.collapsed && (
								<Button
									size="sm"
									variant="ghost"
									className="mt-1"
									onPress={ () =>
										setReach( ( now ) => ( {
											...now,
											[ list.uid ]:
												( now[ list.uid ] ??
													CARDS_AT_A_TIME ) +
												CARDS_AT_A_TIME,
										} ) )
									}
								>
									{ sprintf(
										/* translators: %d: how many more cards there are. */
										_n(
											'Show %d more card',
											'Show %d more cards',
											later,
											'cliezoo'
										),
										later
									) }
								</Button>
							) }

							{ canWrite && ! list.collapsed && (
								<QuickAdd
									board={ board }
									list={ list.uid }
									onMade={ refresh }
								/>
							) }
						</section>
					);
				} ) }
			</div>
		</>
	);
}

/**
 * The list "…" menu: sorting, emptying, copying, removing.
 *
 * @param root0             Props.
 * @param root0.list        This list.
 * @param root0.board       The board it is on.
 * @param root0.lists       Every list on the board.
 * @param root0.onPasteInto Opens the board's paste dialog, pointed here.
 * @param root0.onChanged   Called after anything happens.
 */
function ListMenu( {
	board,
	list,
	lists,
	onPasteInto,
	onChanged,
}: {
	board: string;
	list: BoardList;
	lists: BoardList[];
	onPasteInto?: ( uid: string ) => void;
	onChanged: () => void;
} ) {
	const others = lists.filter( ( one ) => one.uid !== list.uid );
	const [ asking, setAsking ] = useState< ProFeature | null >( null );
	const [ copying, setCopying ] = useState( false );
	// The one destructive thing this menu has been asked to do, waiting to
	// be confirmed.
	const [ asking2, setAsking2 ] = useState( '' );
	const [ editing, setEditing ] = useState( false );
	// An add-on's item in this menu (Pro's WIP limit), and the one opened.
	const fills = useSlotFills( 'board.list-menu' );
	const [ opened, setOpened ] = useState( '' );
	const Opened = fills.find( ( fill ) => fill.id === opened )?.component;

	const run = async ( work: Promise< unknown >, said: string ) => {
		try {
			await work;
			toast.success( said );
			onChanged();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	return (
		<>
			<MenuTrigger>
				<Button
					size="sm"
					variant="ghost"
					className="ms-auto"
					aria-label={ sprintf(
						/* translators: %s: the name of the record the menu is for. */
						__( 'More actions for %s', 'cliezoo' ),
						list.name
					) }
				>
					<MoreHorizontal size={ 15 } aria-hidden="true" />
				</Button>
				<Menu
					onAction={ ( key ) => {
						const action = String( key );
						if ( 'rename' === action ) {
							setEditing( true );
							return;
						}
						if ( action.startsWith( 'fill:' ) ) {
							setOpened( action.slice( 5 ) );
							return;
						}
						if ( action.startsWith( 'pro:' ) ) {
							setAsking(
								proFeaturesFor( 'board.list-menu' ).find(
									( one ) => one.id === action.slice( 4 )
								) ?? null
							);
							return;
						}
						if (
							'remove' === action ||
							'archive' === action ||
							action.startsWith( 'move:' )
						) {
							setAsking2( action );
							return;
						}
						if ( 'left' === action || 'right' === action ) {
							const at2 = lists.findIndex(
								( one ) => one.uid === list.uid
							);
							const to = 'left' === action ? at2 - 1 : at2 + 1;
							if ( at2 < 0 || to < 0 || to >= lists.length ) {
								return;
							}
							const order = lists.map( ( one ) => one.uid );
							order.splice( at2, 1 );
							order.splice( to, 0, list.uid );
							run(
								api.post( `/boards/${ board }/lists/order`, {
									order,
								} ),
								__( 'Moved.', 'cliezoo' )
							);
							return;
						}
						if ( action.startsWith( 'sort:' ) ) {
							run(
								api.post( `/board_lists/${ list.uid }/sort`, {
									by: action.slice( 5 ),
								} ),
								__( 'Sorted.', 'cliezoo' )
							);
							return;
						}
						if ( 'collapse' === action ) {
							run(
								api.patch( `/board_lists/${ list.uid }`, {
									collapsed: ! list.collapsed,
								} ),
								list.collapsed
									? __( 'Opened.', 'cliezoo' )
									: __( 'Folded away.', 'cliezoo' )
							);
							return;
						}
						if ( 'duplicate' === action ) {
							setCopying( true );
							return;
						}
						if ( 'several' === action ) {
							onPasteInto?.( list.uid );
							return;
						}
						if ( 'link' === action ) {
							// A list is a place on a board rather than a page
							// of its own, so what gets copied is the board
							// with this column's filter already applied.
							const here = new URL( window.location.href );
							here.searchParams.set( 'list', list.uid );
							copyText( here.toString() );
							return;
						}
						if ( 'remove' === action ) {
							run(
								api.delete( `/board_lists/${ list.uid }` ),
								__( 'List removed.', 'cliezoo' )
							);
						}
					} }
				>
					<MenuItem id="rename">
						{ __( 'Edit the list', 'cliezoo' ) }
					</MenuItem>
					{ lists[ 0 ]?.uid !== list.uid && (
						<MenuItem
							id="left"
							icon={ <ChevronLeft size={ 16 } /> }
						>
							{ __( 'Move this column left', 'cliezoo' ) }
						</MenuItem>
					) }
					{ lists[ lists.length - 1 ]?.uid !== list.uid && (
						<MenuItem
							id="right"
							icon={ <ChevronRight size={ 16 } /> }
						>
							{ __( 'Move this column right', 'cliezoo' ) }
						</MenuItem>
					) }
					<MenuItem
						id="sort:due_date"
						icon={ <ArrowDownUp size={ 16 } /> }
					>
						{ __( 'Sort by when it is due', 'cliezoo' ) }
					</MenuItem>
					<MenuItem id="sort:priority">
						{ __( 'Sort by priority', 'cliezoo' ) }
					</MenuItem>
					<MenuItem id="sort:title">
						{ __( 'Sort by name', 'cliezoo' ) }
					</MenuItem>
					{ others.map( ( one ) => (
						<MenuItem key={ one.uid } id={ `move:${ one.uid }` }>
							{ sprintf(
								/* translators: %s: a list name. */
								__( 'Move everything to %s', 'cliezoo' ),
								one.name
							) }
						</MenuItem>
					) ) }
					<MenuItem
						id="collapse"
						icon={
							list.collapsed ? (
								<ChevronsUpDown size={ 16 } />
							) : (
								<ChevronsDownUp size={ 16 } />
							)
						}
					>
						{ list.collapsed
							? __( 'Open it back up', 'cliezoo' )
							: __( 'Fold it away', 'cliezoo' ) }
					</MenuItem>
					<MenuItem
						id="archive"
						description={ __(
							'Clears the column. Nothing is deleted.',
							'cliezoo'
						) }
					>
						{ __( 'Archive everything in it', 'cliezoo' ) }
					</MenuItem>
					{ !! onPasteInto && (
						<MenuItem id="several" icon={ <Plus size={ 16 } /> }>
							{ __( 'Add several tasks here…', 'cliezoo' ) }
						</MenuItem>
					) }
					<MenuItem id="duplicate">
						{ __( 'Copy the list…', 'cliezoo' ) }
					</MenuItem>
					<MenuItem id="link" icon={ <Link2 size={ 16 } /> }>
						{ __( 'Copy a link to it', 'cliezoo' ) }
					</MenuItem>
					<MenuItem id="remove">
						{ __( 'Remove', 'cliezoo' ) }
					</MenuItem>
					{ fills.map( ( fill ) => (
						<MenuItem key={ fill.id } id={ `fill:${ fill.id }` }>
							{ fill.label ?? fill.id }
						</MenuItem>
					) ) }
					{ proFeaturesFor( 'board.list-menu' ).map( ( feature ) => (
						<MenuItem
							key={ feature.id }
							id={ `pro:${ feature.id }` }
						>
							{ feature.label }
							<ProChip />
						</MenuItem>
					) ) }
				</Menu>
			</MenuTrigger>

			{ /* The key starts each dialog afresh when it opens; the two
			     are siblings, so they cannot share one. */ }
			<EditListDialog
				key={ editing ? 'edit-open' : 'edit-shut' }
				list={ list }
				isOpen={ editing }
				onOpenChange={ setEditing }
				onSaved={ onChanged }
			/>

			<CopyListDialog
				key={ copying ? 'copy-open' : 'copy-shut' }
				list={ list }
				isOpen={ copying }
				onOpenChange={ setCopying }
				onDone={ onChanged }
			/>

			<ConfirmDialog
				isOpen={ '' !== asking2 }
				onOpenChange={ ( open ) => ! open && setAsking2( '' ) }
				title={ confirmTitle( asking2, list, lists ) }
				description={ confirmBody( asking2, list ) }
				confirmLabel={ confirmVerb( asking2 ) }
				onConfirm={ () => {
					const action = asking2;
					setAsking2( '' );
					if ( 'remove' === action ) {
						run(
							api.delete( `/board_lists/${ list.uid }` ),
							__( 'List removed.', 'cliezoo' )
						);
					} else if ( 'archive' === action ) {
						run(
							api.post(
								`/board_lists/${ list.uid }/archive-all`
							),
							__( 'Archived.', 'cliezoo' )
						);
					} else if ( action.startsWith( 'move:' ) ) {
						run(
							api.post( `/board_lists/${ list.uid }/move-all`, {
								to: action.slice( 5 ),
							} ),
							__( 'Moved.', 'cliezoo' )
						);
					}
				} }
			/>

			{ !! Opened && (
				<Opened
					board={ board }
					list={ list.uid }
					name={ list.name }
					onClose={ () => setOpened( '' ) }
					onChanged={ onChanged }
				/>
			) }

			<Dialog
				isOpen={ null !== asking }
				onOpenChange={ ( open ) => ! open && setAsking( null ) }
				size="sm"
				title={ asking?.label ?? '' }
			>
				{ !! asking && <ProInfoBody feature={ asking } /> }
			</Dialog>
		</>
	);
}

/**
 * What the confirmation asks, for the three things that cannot be taken
 * back by pressing the same button again.
 *
 * @param action The menu entry.
 * @param list   This list.
 * @param lists  Every list on the board.
 */
function confirmTitle(
	action: string,
	list: BoardList,
	lists: BoardList[]
): string {
	if ( 'remove' === action ) {
		return sprintf(
			/* translators: %s: the name of what is being removed. */
			__( 'Remove %s?', 'cliezoo' ),
			list.name
		);
	}
	if ( 'archive' === action ) {
		return sprintf(
			/* translators: %s: a list name. */
			__( 'Archive everything in %s?', 'cliezoo' ),
			list.name
		);
	}
	const to = lists.find( ( one ) => one.uid === action.slice( 5 ) );
	return sprintf(
		/* translators: 1: a list name, 2: another list name. */
		__( 'Move everything from %1$s to %2$s?', 'cliezoo' ),
		list.name,
		to?.name ?? __( 'that list', 'cliezoo' )
	);
}

/**
 * What it says will happen.
 *
 * @param action The menu entry.
 * @param list   This list.
 */
function confirmBody( action: string, list: BoardList ): string {
	if ( 'remove' === action ) {
		return __(
			'A list is removed for good — it does not go to the trash. It has to be empty first.',
			'cliezoo'
		);
	}
	if ( 'archive' === action ) {
		return sprintf(
			/* translators: %d: how many cards. */
			_n(
				'%d card leaves the board. Nothing is deleted.',
				'%d cards leave the board. Nothing is deleted.',
				list.tasks,
				'cliezoo'
			),
			list.tasks
		);
	}
	return sprintf(
		/* translators: %d: how many cards. */
		_n(
			'%d card moves. Anything you may not change is left where it is.',
			'%d cards move. Anything you may not change is left where it is.',
			list.tasks,
			'cliezoo'
		),
		list.tasks
	);
}

/**
 * The word on the button that does it.
 *
 * @param action The menu entry.
 */
function confirmVerb( action: string ): string {
	if ( 'remove' === action ) {
		return __( 'Remove it', 'cliezoo' );
	}
	return 'archive' === action
		? __( 'Archive them', 'cliezoo' )
		: __( 'Move them', 'cliezoo' );
}

/**
 * Copying a list, which is two questions the menu used to answer for you:
 * onto which board, and with the cards or without them.
 *
 * @param root0              Props.
 * @param root0.list         The list.
 * @param root0.isOpen       Whether the dialog is open.
 * @param root0.onOpenChange Opens and closes it.
 * @param root0.onDone       Called after copying.
 */
function CopyListDialog( {
	list,
	isOpen,
	onOpenChange,
	onDone,
}: {
	list: BoardList;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	onDone: () => void;
} ) {
	const [ onto, setOnto ] = useState( '' );
	const [ withTasks, setWithTasks ] = useState( true );
	const [ busy, setBusy ] = useState( false );
	// A studio with more boards than this offers at once needs a way to
	// name the one it means; without it the rest are simply not there.
	const [ q, setQ ] = useState( '' );

	const boards = useQuery( {
		queryKey: [ 'boards', 'list', { picker: true, q: q.trim() } ],
		enabled: isOpen,
		staleTime: 60_000,
		queryFn: async () =>
			(
				await api.get< Array< { uid: string; name: string } > >(
					'/boards',
					{
						sort: 'name',
						limit: PICKER_LIMIT,
						fields: 'uid,name',
						...( '' === q.trim() ? {} : { q: q.trim() } ),
					}
				)
			).data,
	} );

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="sm"
			title={ __( 'Copy this list', 'cliezoo' ) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						onPress={ async () => {
							setBusy( true );
							try {
								const made = (
									await api.post< {
										tasks: number;
										partial?: boolean;
									} >(
										`/board_lists/${ list.uid }/duplicate`,
										{
											tasks: withTasks,
											...( onto ? { board: onto } : {} ),
										}
									)
								).data;
								onOpenChange( false );
								onDone();
								toast.success(
									made.partial
										? sprintf(
												/* translators: %d: how many cards were copied. */
												__(
													'Copied, with the first %d cards. The rest were left behind.',
													'cliezoo'
												),
												made.tasks
											)
										: __( 'Copied.', 'cliezoo' )
								);
							} catch ( error ) {
								toast.error( ( error as ApiError ).message );
							} finally {
								setBusy( false );
							}
						} }
					>
						{ __( 'Copy it', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="space-y-3">
				{ ( ( boards.data ?? [] ).length >= PICKER_LIMIT ||
					'' !== q ) && (
					<SearchField
						label={ __( 'Find a board', 'cliezoo' ) }
						value={ q }
						onChange={ setQ }
					/>
				) }
				<Select
					label={ __( 'Onto which board', 'cliezoo' ) }
					description={
						( boards.data ?? [] ).length >= PICKER_LIMIT
							? sprintf(
									/* translators: %d: how many are listed. */
									__(
										'Showing the first %d, by name.',
										'cliezoo'
									),
									PICKER_LIMIT
								)
							: undefined
					}
					items={ [
						{ id: '', label: __( 'This one', 'cliezoo' ) },
						...( boards.data ?? [] ).map( ( one ) => ( {
							id: one.uid,
							label: one.name,
						} ) ),
					] }
					selectedKey={ onto }
					onSelectionChange={ ( key ) => setOnto( String( key ) ) }
				/>
				<Checkbox
					isSelected={ withTasks }
					onChange={ ( on: boolean ) => setWithTasks( on ) }
				>
					{ __( 'Bring the cards too', 'cliezoo' ) }
				</Checkbox>
			</div>
		</Dialog>
	);
}

/**
 * What a list is called, what colour it is, and whether work that lands
 * in it counts as finished — which is the one that matters, because that
 * is what makes a board readable at a glance.
 *
 * @param root0              Props.
 * @param root0.list         The list.
 * @param root0.isOpen       Whether the dialog is open.
 * @param root0.onOpenChange Opens and closes it.
 * @param root0.onSaved      Called after saving.
 */
function EditListDialog( {
	list,
	isOpen,
	onOpenChange,
	onSaved,
}: {
	list: BoardList;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	onSaved: () => void;
} ) {
	const [ name, setName ] = useState( list.name );
	const [ color, setColor ] = useState( list.color ?? '' );
	const [ taskColor, setTaskColor ] = useState( list.task_color ?? '' );
	const [ isDone, setIsDone ] = useState( !! list.is_done );
	const [ busy, setBusy ] = useState( false );

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="sm"
			title={ __( 'Edit the list', 'cliezoo' ) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						isDisabled={ '' === name.trim() }
						onPress={ async () => {
							setBusy( true );
							try {
								await api.patch( `/board_lists/${ list.uid }`, {
									name: name.trim(),
									color: color || null,
									task_color: taskColor || null,
									is_done: isDone,
								} );
								onOpenChange( false );
								onSaved();
								toast.success( __( 'Saved.', 'cliezoo' ) );
							} catch ( error ) {
								toast.error( ( error as ApiError ).message );
							} finally {
								setBusy( false );
							}
						} }
					>
						{ __( 'Save', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="space-y-3">
				<TextField
					label={ __( 'Name', 'cliezoo' ) }
					value={ name }
					isRequired
					onChange={ setName }
				/>
				<Select
					label={ __( 'Colour', 'cliezoo' ) }
					items={ LIST_COLOURS() }
					selectedKey={ color }
					onSelectionChange={ ( key ) => setColor( String( key ) ) }
				/>
				{ /*
				   The list is one colour; the cards in it can be another.
				   A board that says "everything in Blocked is red" reads
				   at a glance, which is the whole point of a board.
				 */ }
				<Select
					label={ __( 'Colour of its cards', 'cliezoo' ) }
					items={ LIST_COLOURS() }
					selectedKey={ taskColor }
					onSelectionChange={ ( key ) =>
						setTaskColor( String( key ) )
					}
				/>
				<Checkbox
					isSelected={ isDone }
					onChange={ ( on: boolean ) => setIsDone( on ) }
				>
					{ __( 'Work that lands here is finished', 'cliezoo' ) }
				</Checkbox>
			</div>
		</Dialog>
	);
}

/**
 * Adding a card without leaving the column.
 *
 * @param root0        Props.
 * @param root0.board  Board uid.
 * @param root0.list   List uid.
 * @param root0.onMade Called once it exists.
 */
function QuickAdd( {
	board,
	list,
	onMade,
}: {
	board: string;
	list: string;
	onMade: () => void;
} ) {
	const [ open, setOpen ] = useState( false );
	const [ title, setTitle ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	// "Save as a task template" has been on the card menu since the module
	// was written and there was nowhere to use one, so a saved template was
	// a thing you could make and never spend.
	const templates = useQuery( {
		queryKey: [ 'task_templates', 'picker' ],
		enabled: open,
		staleTime: 60_000,
		queryFn: async () =>
			(
				await api.get< Array< { uid: string; name: string } > >(
					'/task_templates',
					{ sort: 'name', limit: 50, fields: 'uid,name' }
				)
			).data,
	} );

	const fromTemplate = async ( template: string ) => {
		setBusy( true );
		try {
			await api.post( `/task_templates/${ template }/use`, {
				board,
				list,
				...( title.trim() ? { title: title.trim() } : {} ),
			} );
			setTitle( '' );
			onMade();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const add = async () => {
		if ( busy || '' === title.trim() ) {
			return;
		}
		setBusy( true );
		try {
			await api.post( '/tasks', {
				title: title.trim(),
				board,
				list,
			} );
			setTitle( '' );
			onMade();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	if ( ! open ) {
		return (
			<Button
				size="sm"
				variant="ghost"
				className="mt-2 justify-start"
				icon={ <Plus size={ 14 } aria-hidden="true" /> }
				onPress={ () => setOpen( true ) }
			>
				{ __( 'Add a card', 'cliezoo' ) }
			</Button>
		);
	}

	return (
		<form
			className={ cx( 'mt-2 space-y-2' ) }
			onSubmit={ ( event ) => {
				event.preventDefault();
				add();
			} }
		>
			<TextField
				label={ __( 'What needs doing?', 'cliezoo' ) }
				value={ title }
				onChange={ setTitle }
			/>
			{ !! templates.data?.length && (
				<Select
					label={ __( 'Or start from a template', 'cliezoo' ) }
					items={ templates.data.map( ( one ) => ( {
						id: one.uid,
						label: one.name,
					} ) ) }
					selectedKey=""
					isDisabled={ busy }
					onSelectionChange={ ( key ) =>
						fromTemplate( String( key ) )
					}
				/>
			) }
			<div className="flex gap-2">
				<Button
					size="sm"
					variant="primary"
					type="submit"
					isPending={ busy }
					isDisabled={ '' === title.trim() }
				>
					{ __( 'Add', 'cliezoo' ) }
				</Button>
				<Button
					size="sm"
					variant="ghost"
					onPress={ () => {
						setOpen( false );
						setTitle( '' );
					} }
				>
					{ __( 'Cancel', 'cliezoo' ) }
				</Button>
			</div>
		</form>
	);
}
