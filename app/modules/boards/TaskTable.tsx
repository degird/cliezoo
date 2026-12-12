/**
 * The board as rows.
 *
 * A board is the wrong shape for "everything due this week" and the right
 * shape for "what is in flight", so both exist and the filter is shared.
 * Group by is here because the question is usually "by whom" or "by when",
 * and a column of forty is not an answer to either.
 */
import { useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Plus } from 'lucide-react';
import {
	api,
	can,
	formatDate,
	getBoot,
	todayHere,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Badge,
	Button,
	Checkbox,
	EmptyState,
	ErrorState,
	Select,
	Skeleton,
	TextField,
	cx,
	reportOutcome,
	toast,
} from '@cliezoo/ui';
import { isLate, priorityLabel, type TaskRow } from './TaskCard';
import { hasFilters, matches, type Filters } from './TaskFilters';
import type { BoardList } from './BoardScreen';
import { useTaskColumns } from './TaskColumns';
import { valueOf } from '../../packages/app/list/meta';
import { renderCell } from '../../packages/app/list/cells';

export type GroupBy =
	| 'none'
	| 'list'
	| 'priority'
	| 'assignee'
	| 'due'
	| 'label'
	| 'project'
	| 'milestone'
	| 'watchers'
	| 'status';

/** "Copy into" for a copy that stays on the list each row is on. */
const SAME_LIST = 'same';

const GROUPS = (): Array< { id: GroupBy; label: string } > => [
	{ id: 'list', label: __( 'List', 'cliezoo' ) },
	{ id: 'priority', label: __( 'Priority', 'cliezoo' ) },
	{ id: 'assignee', label: __( 'Who is on it', 'cliezoo' ) },
	{ id: 'due', label: __( 'When it is due', 'cliezoo' ) },
	{ id: 'label', label: __( 'Label', 'cliezoo' ) },
	{ id: 'project', label: __( 'Project', 'cliezoo' ) },
	{ id: 'milestone', label: __( 'Milestone', 'cliezoo' ) },
	// Who follows it, and how far it has got (C-0325).
	{ id: 'watchers', label: __( 'Who watches it', 'cliezoo' ) },
	{ id: 'status', label: __( 'How far it has got', 'cliezoo' ) },
	{ id: 'none', label: __( 'Nothing', 'cliezoo' ) },
];

/**
 * Which group a task falls in.
 *
 * @param task The task.
 * @param by   What to group by.
 */
export function groupOf( task: TaskRow, by: GroupBy ): string {
	switch ( by ) {
		case 'list':
			return task.list?.label ?? __( 'No list', 'cliezoo' );
		case 'priority':
			return priorityLabel( String( task.priority ?? 'normal' ) );
		case 'assignee':
			return (
				( task.assignees ?? [] )
					.map( ( one ) => one.label )
					.join( ', ' ) || __( 'Nobody', 'cliezoo' )
			);
		case 'label':
			return (
				( task.labels ?? [] )
					.map( ( one ) => one.label )
					.join( ', ' ) || __( 'No label', 'cliezoo' )
			);
		case 'project':
			return task.project?.label ?? __( 'No project', 'cliezoo' );
		case 'milestone':
			return task.milestone?.label ?? __( 'No milestone', 'cliezoo' );
		case 'watchers':
			return (
				( task.watchers ?? [] )
					.map( ( one ) => one.label )
					.join( ', ' ) || __( 'Nobody watching', 'cliezoo' )
			);
		case 'status':
			if ( task.completed_at ) {
				return __( 'Finished', 'cliezoo' );
			}
			// Started as the filters read it: a start date still to come
			// is work not begun, and no start date is work under way.
			return ! task.start_date ||
				task.start_date.slice( 0, 10 ) <= todayHere()
				? __( 'Under way', 'cliezoo' )
				: __( 'Not started yet', 'cliezoo' );
		case 'due':
			if ( ! task.due_date ) {
				return __( 'No date', 'cliezoo' );
			}
			return isLate( task )
				? __( 'Late', 'cliezoo' )
				: formatDate( task.due_date );
		default:
			return '';
	}
}

export default function TaskTable( {
	board,
	filters,
	onOpen,
	onClearFilters,
	compact,
	lists = [],
}: {
	board: string;
	filters: Filters;
	onOpen: ( uid: string ) => void;
	/** Takes the filters off, for an empty table that a filter emptied. */
	onClearFilters?: () => void;
	compact?: boolean;
	/** The board's lists, so a row of ticked cards can be moved. */
	lists?: BoardList[];
} ) {
	const queries = useQueryClient();
	const canWrite = can.write( getBoot().user );
	const [ by, setBy ] = useState< GroupBy >( compact ? 'none' : 'list' );
	const [ picked, setPicked ] = useState< string[] >( [] );
	const [ busy, setBusy ] = useState( false );
	const { columns, picker } = useTaskColumns( board );

	const change = async (
		changes: Record< string, unknown >,
		said: string
	) => {
		setBusy( true );
		try {
			const result = (
				await api.post< {
					done: string[];
					failed: Record< string, string >;
				} >( '/tasks/bulk-edit', { uids: picked, changes } )
			).data;
			await queries.invalidateQueries( { queryKey: [ 'tasks' ] } );
			setPicked( [] );
			reportOutcome( {
				done: result.done.length,
				reasons: Object.values( result.failed ?? {} ),
				said,
				partly: ( done, failed ) =>
					sprintf(
						/* translators: 1: how many changed, 2: how many did not. */
						__( '%1$d changed. %2$d could not be.', 'cliezoo' ),
						done,
						failed
					),
			} );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const copy = async ( into: string ) => {
		setBusy( true );
		try {
			const result = (
				await api.post< {
					done: string[];
					failed: Record< string, string >;
				} >( '/tasks/bulk-duplicate', {
					uids: picked,
					...( into ? { list: into } : {} ),
				} )
			).data;
			await queries.invalidateQueries( { queryKey: [ 'tasks' ] } );
			setPicked( [] );
			reportOutcome( {
				done: result.done.length,
				reasons: Object.values( result.failed ?? {} ),
				said: sprintf(
					/* translators: %d: how many were copied. */
					_n(
						'%d copied.',
						'%d copied.',
						result.done.length,
						'cliezoo'
					),
					result.done.length
				),
				partly: ( done, failed ) =>
					sprintf(
						/* translators: 1: how many were copied, 2: how many were not. */
						__( '%1$d copied. %2$d could not be.', 'cliezoo' ),
						done,
						failed
					),
			} );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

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
	// A group heading is a list's name when that is what we grouped by, so
	// it can be turned back into the list an inline row would go in.
	const listUid = ( name: string ): string =>
		lists.find( ( one ) => one.name === name )?.uid ?? '';
	const groups = new Map< string, TaskRow[] >();
	for ( const task of rows ) {
		const key = groupOf( task, by );
		groups.set( key, [ ...( groups.get( key ) ?? [] ), task ] );
	}

	return (
		<div className="space-y-4">
			{ ! compact && (
				<div className="flex flex-wrap items-end gap-2">
					<Select
						label={ __( 'Group by', 'cliezoo' ) }
						className="w-56"
						items={ GROUPS() }
						selectedKey={ by }
						onSelectionChange={ ( key ) => setBy( key as GroupBy ) }
					/>
					{ picker }
				</div>
			) }

			{ picked.length > 0 && (
				<div className="flex flex-wrap items-end gap-3 rounded-lg border border-line bg-sunken px-4 py-2">
					<span className="text-sm text-fg">
						{ sprintf(
							/* translators: %d: how many are picked. */
							_n(
								'%d picked',
								'%d picked',
								picked.length,
								'cliezoo'
							),
							picked.length
						) }
					</span>
					<Button
						size="sm"
						isDisabled={ busy }
						onPress={ () =>
							change(
								{ client_visible: true },
								__( 'The client can see these now.', 'cliezoo' )
							)
						}
					>
						{ __( 'Show the client', 'cliezoo' ) }
					</Button>
					<Select
						label={ __( 'Set priority', 'cliezoo' ) }
						className="w-40"
						items={ [
							{ id: 'urgent', label: __( 'Urgent', 'cliezoo' ) },
							{ id: 'high', label: __( 'High', 'cliezoo' ) },
							{ id: 'normal', label: __( 'Normal', 'cliezoo' ) },
							{ id: 'low', label: __( 'Low', 'cliezoo' ) },
						] }
						selectedKey=""
						isDisabled={ busy }
						onSelectionChange={ ( key ) =>
							change(
								{ priority: String( key ) },
								__( 'Priority changed.', 'cliezoo' )
							)
						}
					/>
					{ lists.length > 0 && (
						<Select
							label={ __( 'Move to', 'cliezoo' ) }
							className="w-40"
							items={ lists.map( ( list ) => ( {
								id: list.uid,
								label: list.name,
							} ) ) }
							selectedKey=""
							isDisabled={ busy }
							onSelectionChange={ ( key ) =>
								change(
									{ list: String( key ) },
									__( 'Moved.', 'cliezoo' )
								)
							}
						/>
					) }
					{ lists.length > 0 && (
						<Select
							label={ __( 'Copy into', 'cliezoo' ) }
							className="w-40"
							// "The same list" needs an id of its own: with the
							// empty id the picker already held, choosing it
							// was no change and nothing was copied (B-0346).
							items={ [
								{
									id: SAME_LIST,
									label: __( 'The same list', 'cliezoo' ),
								},
								...lists.map( ( list ) => ( {
									id: list.uid,
									label: list.name,
								} ) ),
							] }
							selectedKey=""
							isDisabled={ busy }
							onSelectionChange={ ( key ) =>
								copy( SAME_LIST === key ? '' : String( key ) )
							}
						/>
					) }
					<Button
						size="sm"
						variant="ghost"
						isDisabled={ busy }
						onPress={ () => setPicked( [] ) }
					>
						{ __( 'Clear', 'cliezoo' ) }
					</Button>
				</div>
			) }

			{ ! rows.length && (
				<EmptyState
					title={
						hasFilters( filters )
							? __( 'Nothing matches', 'cliezoo' )
							: __( 'Nothing on this board yet', 'cliezoo' )
					}
					actions={
						hasFilters( filters ) &&
						onClearFilters && (
							<Button size="sm" onPress={ onClearFilters }>
								{ __( 'Clear the filters', 'cliezoo' ) }
							</Button>
						)
					}
				>
					{ hasFilters( filters )
						? __(
								'A filter is on, so this is not everything on the board.',
								'cliezoo'
							)
						: __(
								'Cards added to any list on this board show here as rows.',
								'cliezoo'
							) }
				</EmptyState>
			) }

			{ [ ...groups.entries() ].map( ( [ name, group ] ) => (
				<section key={ name || 'all' }>
					{ !! name && (
						<h3 className="mb-1.5 text-sm font-semibold text-fg">
							{ name }
							<span className="ms-2 text-xs text-subtle">
								{ group.length }
							</span>
						</h3>
					) }
					<ul className="divide-y divide-line overflow-hidden rounded-lg border border-line bg-raised">
						{ group.map( ( task ) => (
							<li
								key={ task.uid }
								className="flex items-center gap-2 ps-4"
							>
								<Checkbox
									isSelected={ picked.includes( task.uid ) }
									aria-label={ sprintf(
										/* translators: %s: the name of the row being picked. */
										__( 'Pick %s', 'cliezoo' ),
										task.title
									) }
									onChange={ ( on: boolean ) =>
										setPicked( ( current ) =>
											on
												? [ ...current, task.uid ]
												: current.filter(
														( one ) =>
															one !== task.uid
													)
										)
									}
								/>
								<button
									type="button"
									className="flex w-full flex-wrap items-center gap-3 py-2.5 pe-4 text-start hover:bg-sunken"
									onClick={ () => onOpen( task.uid ) }
								>
									<span
										className={ cx(
											'min-w-0 flex-1 basis-48 truncate text-sm text-fg',
											task.completed_at &&
												'text-muted line-through'
										) }
									>
										{ task.title }
									</span>
									{ !! task.number && (
										<span className="text-xs tabular-nums text-subtle">
											{ task.number }
										</span>
									) }
									{ columns.map( ( field ) => (
										<span
											key={ field.key }
											className="max-w-40 truncate text-xs text-muted"
											title={ field.label }
										>
											{ renderCell(
												field,
												valueOf(
													task as unknown as Record<
														string,
														unknown
													>,
													field.key
												)
											) ?? '—' }
										</span>
									) ) }
									{ !! task.comments && (
										<span className="text-xs text-muted">
											{ sprintf(
												/* translators: %d: how many comments. */
												_n(
													'%d comment',
													'%d comments',
													task.comments,
													'cliezoo'
												),
												task.comments
											) }
										</span>
									) }
									{ 'none' !== by && 'list' !== by && (
										<span className="text-xs text-muted">
											{ task.list?.label }
										</span>
									) }
									{ !! task.due_date && (
										<span
											className={ cx(
												'text-xs',
												isLate( task )
													? 'font-medium text-danger'
													: 'text-muted'
											) }
										>
											{ isLate( task )
												? sprintf(
														/* translators: %s: a date. */
														__(
															'Late — was due %s',
															'cliezoo'
														),
														formatDate(
															task.due_date
														)
													)
												: formatDate( task.due_date ) }
										</span>
									) }
									{ 'normal' !== task.priority &&
										!! task.priority && (
											<Badge
												tone={
													'urgent' === task.priority
														? 'danger'
														: 'warning'
												}
											>
												{ priorityLabel(
													String( task.priority )
												) }
											</Badge>
										) }
								</button>
							</li>
						) ) }
						{ canWrite && 'list' === by && !! listUid( name ) && (
							<li className="ps-4">
								<AddRow
									board={ board }
									list={ listUid( name ) }
									onMade={ () =>
										queries.invalidateQueries( {
											queryKey: [ 'tasks' ],
										} )
									}
								/>
							</li>
						) }
					</ul>
				</section>
			) ) }
		</div>
	);
}

/**
 * A row you can type a card into, where the last one is.
 *
 * A table without one makes people go back to the board to add anything,
 * which is the sort of thing that quietly decides which view somebody
 * lives in.
 *
 * @param root0        Props.
 * @param root0.board  Board uid.
 * @param root0.list   List uid.
 * @param root0.onMade Called after one is made.
 */
function AddRow( {
	board,
	list,
	onMade,
}: {
	board: string;
	list: string;
	onMade: () => void;
} ) {
	const [ title, setTitle ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	return (
		<form
			className="flex items-center gap-2 py-1.5 pe-4"
			onSubmit={ async ( event ) => {
				event.preventDefault();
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
			} }
		>
			<Plus
				size={ 14 }
				aria-hidden="true"
				className="shrink-0 text-subtle"
			/>
			<TextField
				aria-label={ __( 'Add a card to this list', 'cliezoo' ) }
				placeholder={ __( 'Add a card…', 'cliezoo' ) }
				className="flex-1"
				value={ title }
				isDisabled={ busy }
				onChange={ setTitle }
			/>
		</form>
	);
}
