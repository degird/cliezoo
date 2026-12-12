/**
 * The tasks inside a task.
 *
 * A checklist item is a line you tick. A subtask is a job with its own
 * owner, its own date and its own comments — Kitchen has the first and
 * calls it both, which is why people end up keeping the second in the
 * description. Here they are different things, and this is the second.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Plus, Trash2 } from 'lucide-react';
import {
	api,
	formatDate,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Button,
	Checkbox,
	ErrorState,
	IconButton,
	Skeleton,
	TextField,
	cx,
	toast,
} from '@cliezoo/ui';
import type { TaskRow } from './TaskCard';

export function TaskSubtasks( {
	uid,
	onOpen,
	onChanged,
}: {
	uid: string;
	onOpen?: ( uid: string ) => void;
	onChanged: () => void;
} ) {
	const queries = useQueryClient();
	const [ title, setTitle ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const subtasks = useQuery( {
		queryKey: [ 'tasks', 'under', uid ],
		queryFn: async () =>
			(
				await api.get< TaskRow[] >( '/tasks', {
					filter: JSON.stringify( {
						field: 'parent',
						op: 'eq',
						value: uid,
					} ),
					sort: 'position',
					limit: 100,
				} )
			).data,
	} );

	const refresh = async () => {
		await queries.invalidateQueries( { queryKey: [ 'tasks' ] } );
		onChanged();
	};

	const add = async () => {
		if ( busy || '' === title.trim() ) {
			return;
		}
		setBusy( true );
		try {
			await api.post( '/tasks', { title: title.trim(), parent: uid } );
			setTitle( '' );
			await refresh();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const rows = subtasks.data ?? [];
	const done = rows.filter( ( one ) => one.completed_at ).length;

	return (
		<section aria-labelledby="task-subtasks" className="space-y-2">
			<h3 id="task-subtasks" className="text-sm font-semibold text-fg">
				{ __( 'Subtasks', 'cliezoo' ) }
				{ rows.length > 0 && (
					<span className="ms-2 text-xs text-subtle">
						{ `${ done }/${ rows.length }` }
					</span>
				) }
			</h3>

			{ subtasks.isPending && <Skeleton className="h-10" /> }
			{ subtasks.isError && (
				<ErrorState
					error={ subtasks.error }
					onRetry={ () => subtasks.refetch() }
				/>
			) }

			<ul className="space-y-1">
				{ rows.map( ( task ) => (
					<li key={ task.uid } className="flex items-center gap-2">
						<Checkbox
							isSelected={ !! task.completed_at }
							aria-label={ task.title }
							onChange={ ( on: boolean ) => {
								api.post( `/tasks/${ task.uid }/complete`, {
									done: on,
								} )
									.then( refresh )
									.catch( ( error: unknown ) =>
										toast.error(
											( error as ApiError ).message
										)
									);
							} }
						/>
						<button
							type="button"
							className={ cx(
								'min-w-0 flex-1 truncate text-start text-sm text-fg hover:text-accent-fg',
								task.completed_at && 'text-muted line-through'
							) }
							onClick={ () => onOpen?.( task.uid ) }
						>
							{ task.title }
						</button>
						{ !! task.due_date && (
							<span className="text-xs text-muted">
								{ formatDate( task.due_date ) }
							</span>
						) }
						{ /* A subtask is a task, so this is the trash, not a deletion. */ }
						<IconButton
							size="sm"
							variant="ghost"
							label={ sprintf(
								/* translators: %s: the name of the record being moved. */
								__( 'Move %s to the trash', 'cliezoo' ),
								task.title
							) }
							icon={ <Trash2 size={ 13 } aria-hidden="true" /> }
							onPress={ () => {
								api.delete( `/tasks/${ task.uid }` )
									.then( () => {
										refresh();
										// The trash is a long way from here,
										// so the way back is on the toast.
										toast.success(
											__(
												'Moved to the trash.',
												'cliezoo'
											),
											{
												action: {
													label: __(
														'Undo',
														'cliezoo'
													),
													onAction: () =>
														api
															.post(
																`/tasks/${ task.uid }/restore`
															)
															.then(
																() => refresh(),
																(
																	error: unknown
																) =>
																	toast.error(
																		(
																			error as ApiError
																		 )
																			.message
																	)
															),
												},
											}
										);
									} )
									.catch( ( error: unknown ) =>
										toast.error(
											( error as ApiError ).message
										)
									);
							} }
						/>
					</li>
				) ) }
			</ul>

			<form
				className="flex items-end gap-2"
				onSubmit={ ( event ) => {
					event.preventDefault();
					add();
				} }
			>
				<TextField
					label={ __( 'Add a subtask', 'cliezoo' ) }
					className="flex-1"
					value={ title }
					onChange={ setTitle }
				/>
				<Button
					size="sm"
					type="submit"
					isPending={ busy }
					isDisabled={ '' === title.trim() }
					icon={ <Plus size={ 14 } aria-hidden="true" /> }
				>
					{ __( 'Add', 'cliezoo' ) }
				</Button>
			</form>
		</section>
	);
}
