/**
 * One board: its columns, its cards, and the ways of looking at them.
 *
 * The board is the default because it is the one people picture, but it is
 * the worst view for forty overdue things, so the others are one click
 * away and the filter applies to all of them.
 */
import { Suspense, lazy, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { useNavigate, useParams, useSearch } from '@tanstack/react-router';
import {
	Calendar,
	Columns3,
	LayoutList,
	Plus,
	Share2,
	Table as TableIcon,
} from 'lucide-react';
import {
	api,
	can,
	getBoot,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Avatar,
	Button,
	Dialog,
	ErrorState,
	Menu,
	MenuItem,
	MenuTrigger,
	Select,
	Skeleton,
	TextField,
	toast,
	cx,
} from '@cliezoo/ui';
import { FavouriteButton } from '../../packages/app/FavouriteButton';
import { WatchButton } from '../../packages/app/WatchButton';
import { Slot } from '../../packages/app/slot';
import { PageHeader } from '../../shell/Page';
import {
	recordLocation,
	joinMeta,
	boardTasks,
	tasksSubtitle,
} from '../../packages/app/record/RecordLocation';
import { BoardArchive } from './BoardArchive';
import { BoardColumns } from './BoardColumns';
import { BoardMenu } from './BoardMenu';
import { ShareDialog } from '../../packages/app';
import {
	TaskFilters,
	emptyFilters,
	hasFilters,
	type Filters,
} from './TaskFilters';

const TaskOverlay = lazy(
	() => import( /* webpackChunkName: "task" */ './TaskOverlay' )
);
const TaskTable = lazy(
	() => import( /* webpackChunkName: "boards" */ './TaskTable' )
);
const TaskCalendar = lazy(
	() => import( /* webpackChunkName: "boards" */ './TaskCalendar' )
);
export interface BoardList {
	uid: string;
	name: string;
	color?: string | null;
	/** What colour the cards in it are tinted. */
	task_color?: string | null;
	is_done?: boolean;
	collapsed?: boolean;
	tasks: number;
	/** How many of those carry a completion. */
	done?: number;
}

interface Board {
	uid: string;
	name: string;
	description?: string;
	color?: string | null;
	icon?: string | null;
	/** A colour, or the address of a picture. */
	background?: string | null;
	/** The background picture, signed for whoever is looking. */
	background_url?: string | null;
	settings?: {
		members?: string[];
		notify?: boolean;
		default_assignee?: string;
		width?: string;
		list_width?: string;
	} | null;
}

/** How much of the page the board takes. */
const BOARD_WIDTH: Record< string, string > = {
	narrow: 'mx-auto max-w-5xl',
	wide: 'mx-auto max-w-7xl',
	full: '',
};

type View = 'board' | 'table' | 'calendar' | 'list';

const VIEWS = (): Array< {
	id: View;
	label: string;
	icon: typeof Columns3;
} > => [
	{ id: 'board', label: __( 'Board', 'cliezoo' ), icon: Columns3 },
	{ id: 'table', label: __( 'Table', 'cliezoo' ), icon: TableIcon },
	{ id: 'calendar', label: __( 'Calendar', 'cliezoo' ), icon: Calendar },
	{ id: 'list', label: __( 'List', 'cliezoo' ), icon: LayoutList },
];

export default function BoardScreen() {
	const { uid } = useParams( { strict: false } ) as { uid: string };
	const navigate = useNavigate();
	const search = useSearch( { strict: false } ) as {
		task?: string;
		list?: string;
		view?: View;
	};
	const queries = useQueryClient();
	const canWrite = can.write( getBoot().user );
	// A link to one column is the board with that column's filter already
	// on, because a list is a place on a board rather than a page of its
	// own. Read once: after that the filter panel owns it.
	const [ filters, setFilters ] = useState< Filters >( () =>
		search.list ? { ...emptyFilters(), list: search.list } : emptyFilters()
	);
	// Another board starts with nothing filtered: a field filter from the
	// last one may not even exist here.
	const [ filtersFor, setFiltersFor ] = useState( uid );
	if ( filtersFor !== uid ) {
		setFiltersFor( uid );
		setFilters( emptyFilters() );
	}
	const [ adding, setAdding ] = useState( false );
	const [ pasting, setPasting ] = useState( false );
	const [ pasteInto, setPasteInto ] = useState( '' );
	const [ sharing, setSharing ] = useState( false );
	const [ archive, setArchive ] = useState( false );

	const view: View = search.view ?? 'board';

	const board = useQuery( {
		queryKey: [ 'boards', 'one', uid ],
		queryFn: async () =>
			( await api.get< Board >( `/boards/${ uid }` ) ).data,
	} );

	const lists = useQuery( {
		queryKey: [ 'boards', 'lists', uid ],
		queryFn: async () =>
			(
				await api.get< { lists: BoardList[] } >(
					`/boards/${ uid }/lists`
				)
			).data.lists,
	} );

	const refresh = () => {
		queries.invalidateQueries( { queryKey: [ 'tasks' ] } );
		queries.invalidateQueries( { queryKey: [ 'boards' ] } );
	};

	const openTask = ( task: string ) =>
		navigate( {
			to: '/boards/$uid',
			params: { uid },
			search: task ? { ...search, task } : { ...search, task: undefined },
		} );

	const setView = ( next: View ) =>
		navigate( {
			to: '/boards/$uid',
			params: { uid },
			search: { ...search, view: 'board' === next ? undefined : next },
			replace: true,
		} );

	if ( board.isError ) {
		return (
			<div className="p-4">
				<ErrorState
					error={ board.error }
					onRetry={ () => board.refetch() }
				/>
			</div>
		);
	}

	return (
		<>
			<PageHeader
				title={
					<span className="flex items-center gap-2">
						{ !! board.data?.color && (
							<span
								aria-hidden="true"
								className="size-3 shrink-0 rounded-full"
								style={ {
									backgroundColor: board.data.color,
								} }
							/>
						) }
						{ board.data?.name ?? __( 'Board', 'cliezoo' ) }
					</span>
				}
				breadcrumb={ recordLocation( board.data, 'boards' ) }
				meta={ joinMeta(
					( () => {
						const counts = boardTasks( lists.data );
						return counts?.total
							? tasksSubtitle( counts.done, counts.total )
							: null;
					} )(),
					board.data?.description
				) }
				actions={
					<>
						<MenuTrigger>
							<Button
								size="sm"
								icon={
									<Columns3 size={ 15 } aria-hidden="true" />
								}
							>
								{ VIEWS().find( ( one ) => one.id === view )
									?.label ?? __( 'Board', 'cliezoo' ) }
							</Button>
							<Menu
								onAction={ ( key ) => setView( key as View ) }
							>
								{ VIEWS().map( ( one ) => (
									<MenuItem key={ one.id } id={ one.id }>
										{ one.label }
									</MenuItem>
								) ) }
							</Menu>
						</MenuTrigger>

						<Slot name="tasks.views" variant="chip" />

						<TaskFilters
							value={ filters }
							onChange={ setFilters }
							lists={ lists.data ?? [] }
							board={ uid }
						/>

						{ canWrite && (
							<>
								<Button
									size="sm"
									onPress={ () => setPasting( true ) }
								>
									{ __( 'Add several', 'cliezoo' ) }
								</Button>
								<Button
									size="sm"
									icon={
										<Plus size={ 15 } aria-hidden="true" />
									}
									onPress={ () => setAdding( true ) }
								>
									{ __( 'New list', 'cliezoo' ) }
								</Button>
							</>
						) }

						<Button
							size="sm"
							variant="secondary"
							icon={ <Share2 size={ 15 } aria-hidden="true" /> }
							onPress={ () => setSharing( true ) }
						>
							{ __( 'Share', 'cliezoo' ) }
						</Button>

						{ !! board.data && (
							<>
								<WatchButton
									type="boards"
									uid={ uid }
									label={ board.data.name }
								/>
								<FavouriteButton
									type="boards"
									uid={ uid }
									label={ board.data.name }
								/>
								<BoardMenu
									uid={ uid }
									board={
										board.data as unknown as Record<
											string,
											unknown
										>
									}
									onArchive={ () => setArchive( true ) }
									onChanged={ () => {
										board.refetch();
										refresh();
									} }
								/>
							</>
						) }
					</>
				}
			/>

			<div
				className={ cx(
					'p-4',
					BOARD_WIDTH[ board.data?.settings?.width ?? 'full' ]
				) }
			>
				{ !! board.data?.settings?.members?.length && (
					<BoardPeople uids={ board.data.settings.members } />
				) }
				{ lists.isPending && <Skeleton className="h-64" /> }
				{ lists.isError && (
					<ErrorState
						error={ lists.error }
						onRetry={ () => lists.refetch() }
					/>
				) }

				{ !! lists.data && 'board' === view && (
					<BoardColumns
						board={ uid }
						lists={ lists.data }
						filters={ filters }
						onOpen={ openTask }
						onChanged={ refresh }
						background={
							board.data?.background_url || board.data?.background
						}
						listWidth={ board.data?.settings?.list_width }
						onPasteInto={ ( list ) => {
							setPasteInto( list );
							setPasting( true );
						} }
					/>
				) }

				{ !! lists.data && 'table' === view && (
					<Suspense fallback={ <Skeleton className="h-64" /> }>
						<TaskTable
							board={ uid }
							filters={ filters }
							lists={ lists.data }
							onOpen={ openTask }
							onClearFilters={ () =>
								setFilters( emptyFilters() )
							}
						/>
					</Suspense>
				) }

				{ !! lists.data && 'calendar' === view && (
					<Suspense fallback={ <Skeleton className="h-64" /> }>
						<TaskCalendar
							board={ uid }
							filters={ filters }
							onOpen={ openTask }
						/>
					</Suspense>
				) }

				{ !! lists.data && 'list' === view && (
					<Suspense fallback={ <Skeleton className="h-64" /> }>
						<TaskTable
							board={ uid }
							filters={ filters }
							lists={ lists.data }
							onOpen={ openTask }
							onClearFilters={ () =>
								setFilters( emptyFilters() )
							}
							compact
						/>
					</Suspense>
				) }

				{ !! lists.data && hasFilters( filters ) && (
					<p className="mt-3 text-xs text-subtle">
						{ __(
							'A filter is on, so this is not everything on the board.',
							'cliezoo'
						) }
					</p>
				) }
			</div>

			<NewListDialog
				board={ uid }
				isOpen={ adding }
				onOpenChange={ setAdding }
				onMade={ refresh }
			/>

			<PasteDialog
				// Remounted per list, so the picker starts where the person
				// opened it from rather than wherever it was left.
				key={ pasteInto }
				board={ uid }
				lists={ lists.data ?? [] }
				isOpen={ pasting }
				startIn={ pasteInto }
				onOpenChange={ ( open ) => {
					setPasting( open );
					if ( ! open ) {
						setPasteInto( '' );
					}
				} }
				onMade={ refresh }
			/>

			{ sharing && (
				<Suspense fallback={ null }>
					<ShareDialog
						type="boards"
						uid={ uid }
						isOpen={ sharing }
						onOpenChange={ () => setSharing( false ) }
					/>
				</Suspense>
			) }

			{ /*
			 * Always here, with the words arriving rather than the region:
			 * a live region inserted together with what it says is usually
			 * read as empty and then never again, so this was a reassurance
			 * nobody ever heard.
			 */ }
			<p className="sr-only" role="status">
				{ sharing
					? __(
							'Somebody outside sees only the cards marked "the client can see this".',
							'cliezoo'
						)
					: '' }
			</p>

			<BoardArchive
				board={ uid }
				isOpen={ archive }
				onOpenChange={ setArchive }
				onChanged={ refresh }
			/>

			{ !! search.task && (
				<Suspense fallback={ null }>
					<TaskOverlay
						uid={ search.task }
						onClose={ () => openTask( '' ) }
						onChanged={ refresh }
						onOpenTask={ openTask }
					/>
				</Suspense>
			) }
		</>
	);
}

/**
 * A new column.
 *
 * @param root0              Props.
 * @param root0.board        Board uid.
 * @param root0.isOpen       Whether the dialog is open.
 * @param root0.onOpenChange Opens and closes it.
 * @param root0.onMade       Called once it exists.
 */
function NewListDialog( {
	board,
	isOpen,
	onOpenChange,
	onMade,
}: {
	board: string;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	onMade: () => void;
} ) {
	const [ name, setName ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const make = async () => {
		if ( busy || '' === name.trim() ) {
			return;
		}
		setBusy( true );
		try {
			await api.post( `/boards/${ board }/lists`, { name: name.trim() } );
			toast.success( __( 'List added.', 'cliezoo' ) );
			setName( '' );
			onOpenChange( false );
			onMade();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="sm"
			title={ __( 'New list', 'cliezoo' ) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						isDisabled={ '' === name.trim() }
						onPress={ make }
					>
						{ __( 'Add it', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<TextField
				label={ __( 'Name', 'cliezoo' ) }
				value={ name }
				isRequired
				onChange={ setName }
			/>
		</Dialog>
	);
}

/**
 * Forty lines from a meeting, becoming forty cards.
 *
 * @param root0              Props.
 * @param root0.board        Board uid.
 * @param root0.lists        The board's lists.
 * @param root0.isOpen       Whether the dialog is open.
 * @param root0.onOpenChange Opens and closes it.
 * @param root0.onMade       Called once they exist.
 * @param root0.startIn
 */
function PasteDialog( {
	board,
	lists,
	isOpen,
	startIn = '',
	onOpenChange,
	onMade,
}: {
	board: string;
	lists: BoardList[];
	isOpen: boolean;
	/** The list it should land in, when it was opened from one. */
	startIn?: string;
	onOpenChange: ( open: boolean ) => void;
	onMade: () => void;
} ) {
	const [ text, setText ] = useState( '' );
	const [ into, setInto ] = useState( startIn );
	const [ busy, setBusy ] = useState( false );
	const lines = text
		.split( /\r\n|\r|\n/ )
		.map( ( line ) => line.trim() )
		.filter( Boolean ).length;

	const make = async () => {
		if ( busy || ! lines ) {
			return;
		}
		setBusy( true );
		try {
			const made = (
				await api.post< { made: number; skipped: number } >(
					'/tasks/bulk-create',
					{
						text,
						board,
						list: into || lists[ 0 ]?.uid,
					}
				)
			).data;
			toast.success(
				made.skipped
					? sprintf(
							/* translators: 1: how many were added, 2: how many were not. */
							__(
								'%1$d added. %2$d were more than one go can take — paste the rest after.',
								'cliezoo'
							),
							made.made,
							made.skipped
						)
					: sprintf(
							/* translators: %d: how many tasks were added. */
							_n(
								'%d task added.',
								'%d tasks added.',
								made.made,
								'cliezoo'
							),
							made.made
						)
			);
			setText( '' );
			onOpenChange( false );
			onMade();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="md"
			title={ __( 'Add several tasks', 'cliezoo' ) }
			description={ __(
				'One line, one task. Paste your notes straight in.',
				'cliezoo'
			) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						isDisabled={ ! lines }
						onPress={ make }
					>
						{ lines
							? sprintf(
									/* translators: %d: how many tasks. */
									_n(
										'Add %d task',
										'Add %d tasks',
										lines,
										'cliezoo'
									),
									lines
								)
							: __( 'Add', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="space-y-3">
				<TextField
					label={ __( 'The tasks', 'cliezoo' ) }
					value={ text }
					multiline
					rows={ 8 }
					onChange={ setText }
				/>
				<Select
					label={ __( 'Put them in', 'cliezoo' ) }
					items={ lists.map( ( list ) => ( {
						id: list.uid,
						label: list.name,
					} ) ) }
					selectedKey={ into || lists[ 0 ]?.uid || '' }
					onSelectionChange={ ( key ) => setInto( String( key ) ) }
				/>
				<Slot name="tasks.create-options" />
			</div>
		</Dialog>
	);
}

/**
 * The people on the board, as faces, so it is plain whose board it is.
 *
 * @param root0      Props.
 * @param root0.uids The member uids the board's settings name.
 */
function BoardPeople( { uids }: { uids: string[] } ) {
	const members = useQuery( {
		queryKey: [ 'members', 'list', { picker: true } ],
		staleTime: 60_000,
		queryFn: async () =>
			(
				await api.get< Array< { uid: string; name: string } > >(
					'/members',
					{ limit: 200, fields: 'uid,name' }
				)
			).data,
	} );
	const people = ( members.data ?? [] ).filter( ( one ) =>
		uids.includes( one.uid )
	);
	if ( ! people.length ) {
		return null;
	}
	return (
		<div className="mb-3 flex items-center gap-2 text-sm text-muted">
			<span>{ __( 'On this board', 'cliezoo' ) }</span>
			<ul className="flex -space-x-1.5">
				{ people.slice( 0, 8 ).map( ( one ) => (
					<li key={ one.uid } title={ one.name }>
						<Avatar name={ one.name } size="xs" />
					</li>
				) ) }
			</ul>
			{ people.length > 8 && (
				<span className="text-xs text-subtle">
					{ sprintf(
						/* translators: %d: how many more people. */
						__( '+%d', 'cliezoo' ),
						people.length - 8
					) }
				</span>
			) }
		</div>
	);
}
