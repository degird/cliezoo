/**
 * One task, opened.
 *
 * It is an overlay rather than a page because a task is always read in the
 * context of the board it is on — but it is deep-linkable, because the
 * link is what gets pasted into a message.
 */
import { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Link } from '@tanstack/react-router';
import {
	Bell,
	BellOff,
	Check,
	Copy,
	FolderInput,
	Inbox,
	Link2,
	Plus,
	RotateCcw,
	Trash2,
} from 'lucide-react';
import {
	api,
	can,
	formatDate,
	formatRelative,
	getBoot,
	useModule,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Badge,
	Button,
	Checkbox,
	ConfirmDialog,
	Dialog,
	ErrorState,
	IconButton,
	Menu,
	MenuItem,
	MenuTrigger,
	Skeleton,
	Tab,
	TabList,
	TabPanel,
	Tabs,
	TextField,
	cx,
	toast,
} from '@cliezoo/ui';
import ActivityFeed from '../../packages/app/activity/ActivityFeed';
import { copyText } from '../../packages/app/copy';
import { AttachmentsPanel } from '../../packages/app/record/AttachmentsPanel';
import { RemindersPanel } from '../../packages/app/record/RemindersPanel';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { MessageBody } from '../../packages/app/composer/MessageBody';
import { uploadTo } from '../../packages/app/record/upload';
import { RecordIconPicker } from '../../packages/app/RecordIcon';
import { inScope, useEntityMeta } from '../../packages/app/list/meta';
import { TaskMoveDialog } from './TaskMoves';
import { Slot } from '../../packages/app/slot';
import { TaskComments } from './TaskComments';
import { TaskFields } from './TaskFields';
import { TaskLabels } from './TaskLabels';
import { TaskRepeat, type Rule } from './TaskRepeat';
import { TaskSubtasks } from './TaskSubtasks';
import { TaskPeople } from './TaskPeople';
import { SuggestChecklist } from './SuggestChecklist';
import { priorityLabel, type TaskRow } from './TaskCard';

interface Checklist {
	uid: string;
	name: string;
	position: number;
}

interface Item {
	uid: string;
	checklist: { uid: string } | string | null;
	title: string;
	done: boolean;
	position: number;
}

export default function TaskOverlay( {
	uid,
	onClose,
	onChanged,
	onOpenTask,
}: {
	uid: string;
	onClose: () => void;
	onChanged: () => void;
	/** Opens another task — a subtask — in place of this one. */
	onOpenTask?: ( uid: string ) => void;
} ) {
	const queries = useQueryClient();
	const [ adding, setAdding ] = useState( '' );
	const [ editing, setEditing ] = useState( false );
	// Every task action but watching wants a write right. The card menu on
	// the board is hidden from a reader; the overlay behind it was not, so
	// opening a card offered eight things the server would refuse.
	const canWrite = can.write( getBoot().user );
	// Saving a card as a template needs leave to look after templates.
	const me = getBoot().user;
	const canTemplate =
		!! me && ( me.admin || can.toggle( me, 'templates_manage' ) );
	const shut: string[] = canWrite
		? []
		: [
				'duplicate',
				'move',
				'unparent',
				'subtask',
				'request',
				'archive',
				'trash',
			];
	if ( ! canWrite || ! canTemplate ) {
		shut.push( 'template' );
	}

	const task = useQuery( {
		queryKey: [ 'tasks', 'one', uid ],
		queryFn: async () =>
			( await api.get< TaskRow >( `/tasks/${ uid }` ) ).data,
	} );

	// The lists on this board, so a repeat can name the one its next
	// task belongs in.
	const board = task.data?.board as { uid?: string } | undefined;
	// The folder the board is kept in, for where the task is (C-0333).
	const boardRecord = useQuery( {
		queryKey: [ 'boards', 'one', board?.uid ?? '' ],
		enabled: !! board?.uid,
		staleTime: 60_000,
		queryFn: async () =>
			(
				await api.get< {
					folder?: { uid: string; label: string } | null;
				} >( `/boards/${ board?.uid }` )
			).data,
	} );
	const folder = boardRecord.data?.folder ?? null;
	const lists = useQuery( {
		queryKey: [ 'board_lists', 'of', board?.uid ?? '' ],
		enabled: !! board?.uid,
		queryFn: async () =>
			(
				await api.get< {
					lists: Array< { uid: string; name: string } >;
				} >( `/boards/${ board?.uid }/lists` )
			).data.lists,
	} );

	const checklists = useQuery( {
		queryKey: [ 'task_checklists', 'of', uid ],
		queryFn: async () =>
			(
				await api.get< Checklist[] >( '/task_checklists', {
					filter: JSON.stringify( {
						field: 'task',
						op: 'eq',
						value: uid,
					} ),
					sort: 'position',
					limit: 20,
				} )
			).data,
	} );

	const items = useQuery( {
		queryKey: [ 'task_items', 'of', uid ],
		queryFn: async () =>
			(
				await api.get< Item[] >( '/task_items', {
					filter: JSON.stringify( {
						field: 'task',
						op: 'eq',
						value: uid,
					} ),
					sort: 'position',
					limit: 200,
				} )
			).data,
	} );

	const refresh = () => {
		queries.invalidateQueries( { queryKey: [ 'tasks' ] } );
		queries.invalidateQueries( { queryKey: [ 'task_items' ] } );
		queries.invalidateQueries( { queryKey: [ 'task_checklists' ] } );
		onChanged();
	};

	const run = async ( work: Promise< unknown >, said: string ) => {
		try {
			await work;
			refresh();
			toast.success( said );
			return true;
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
			return false;
		}
	};

	const record = task.data;
	const done = !! record?.completed_at;
	const watching = !! record?.watching;
	const [ binning, setBinning ] = useState( false );
	const [ moving, setMoving ] = useState< '' | 'board' | 'parent' >( '' );
	const [ requesting, setRequesting ] = useState( false );
	const requests = useModule( 'requests' );
	// Another task opened in its place starts closed, not half-edited.
	useEffect( () => {
		setEditing( false );
		setMoving( '' );
		setBinning( false );
		setRequesting( false );
	}, [ uid ] );
	// Opening it reads what was waiting on it.
	useEffect( () => {
		if ( task.data?.unread ) {
			queries.invalidateQueries( { queryKey: [ 'tasks', 'board' ] } );
			queries.invalidateQueries( { queryKey: [ 'notifications' ] } );
		}
	}, [ task.data?.unread, queries ] );
	const meta = useEntityMeta( 'tasks' );
	const boardUid = record?.board?.uid ?? '';
	const customs = ( meta.data?.custom ?? [] ).filter( ( field ) =>
		inScope( field, { board: boardUid, task: uid } )
	);

	return (
		<>
			<Dialog
				isOpen
				onOpenChange={ ( open ) => ! open && onClose() }
				size="xl"
				title={ record?.title ?? __( 'Task', 'cliezoo' ) }
				description={
					record?.number
						? sprintf(
								/* translators: 1: a task number, 2: a list name. */
								__( '%1$s · in %2$s', 'cliezoo' ),
								record.number,
								record.list?.label ?? __( 'no list', 'cliezoo' )
							)
						: undefined
				}
			>
				{ task.isPending && <Skeleton className="h-64" /> }
				{ task.isError && (
					<ErrorState
						error={ task.error }
						onRetry={ () => task.refetch() }
					/>
				) }

				<ConfirmDialog
					isOpen={ binning }
					onOpenChange={ setBinning }
					title={ __( 'Move this task to the trash?', 'cliezoo' ) }
					description={ __(
						'It leaves the board and keeps everything on it. You can put it back from the trash.',
						'cliezoo'
					) }
					confirmLabel={ __( 'Move it to the trash', 'cliezoo' ) }
					onConfirm={ () =>
						run(
							api.delete( `/tasks/${ uid }` ),
							__( 'Moved to the trash.', 'cliezoo' )
						).then( ( worked ) => worked && onClose() )
					}
				/>

				<ConfirmDialog
					isOpen={ requesting }
					onOpenChange={ setRequesting }
					title={ __( 'Turn this task into a request?', 'cliezoo' ) }
					description={
						record?.client && ! record.client_visible
							? __(
									'The request is the client’s: they will see its title and description, which they cannot see on this task now. The task is archived.',
									'cliezoo'
								)
							: __(
									'The request takes its title, description, client and project. The task is archived.',
									'cliezoo'
								)
					}
					confirmLabel={ __( 'Turn it into a request', 'cliezoo' ) }
					onConfirm={ () =>
						run(
							api.post( `/tasks/${ uid }/to-request` ),
							__(
								'It is a request now, and the task is archived.',
								'cliezoo'
							)
						).then( ( worked ) => {
							if ( worked ) {
								queries.invalidateQueries( {
									queryKey: [ 'requests' ],
								} );
								onClose();
							}
						} )
					}
				/>

				{ !! record && (
					<div className="space-y-5">
						{ !! record.board?.uid && (
							<nav
								aria-label={ __( 'Where this is', 'cliezoo' ) }
							>
								<Link
									to="/boards/$uid"
									params={ { uid: record.board.uid } }
									className="text-sm text-accent-fg hover:underline"
									onClick={ onClose }
								>
									{ record.board.label }
								</Link>
								{ !! record.list?.label && (
									<span className="text-sm text-subtle">
										{ ' / ' + record.list.label }
									</span>
								) }
								{ /* The project and folder it sits in, and
								     the day it was made (C-0333). */ }
								{ ( !! record.project?.label || !! folder ) && (
									<span className="block text-xs text-subtle">
										{ [
											record.project?.label,
											folder?.label,
										]
											.filter( Boolean )
											.join( ' / ' ) }
									</span>
								) }
								{ !! record.created_at && (
									<span className="block text-xs text-subtle">
										{ sprintf(
											/* translators: %s: a date. */
											__( 'Created %s', 'cliezoo' ),
											formatDate(
												String( record.created_at )
											)
										) }
									</span>
								) }
							</nav>
						) }

						<div className="flex flex-wrap items-center gap-2">
							<Button
								variant={ done ? 'secondary' : 'primary' }
								icon={
									done ? (
										<RotateCcw
											size={ 15 }
											aria-hidden="true"
										/>
									) : (
										<Check size={ 15 } aria-hidden="true" />
									)
								}
								isDisabled={ ! canWrite }
								onPress={ () =>
									run(
										api.post( `/tasks/${ uid }/complete`, {
											done: ! done,
										} ),
										done
											? __(
													'Reopened, and put back in the first list.',
													'cliezoo'
												)
											: __( 'Finished.', 'cliezoo' )
									)
								}
							>
								{ done
									? __( 'Reopen it', 'cliezoo' )
									: __( 'Finish it', 'cliezoo' ) }
							</Button>

							<Button
								variant="secondary"
								isDisabled={ ! canWrite }
								onPress={ () => setEditing( ! editing ) }
							>
								{ editing
									? __( 'Stop editing', 'cliezoo' )
									: __( 'Edit the details', 'cliezoo' ) }
							</Button>

							<Button
								variant="ghost"
								icon={
									watching ? (
										<BellOff
											size={ 15 }
											aria-hidden="true"
										/>
									) : (
										<Bell size={ 15 } aria-hidden="true" />
									)
								}
								onPress={ () =>
									run(
										api.post( `/tasks/${ uid }/watch`, {
											watching: ! watching,
										} ),
										watching
											? __(
													'You will hear no more about this one.',
													'cliezoo'
												)
											: __(
													'You will hear what happens to this one.',
													'cliezoo'
												)
									)
								}
							>
								{ watching
									? __( 'Stop watching', 'cliezoo' )
									: __( 'Watch it', 'cliezoo' ) }
							</Button>

							<Button
								variant="ghost"
								icon={
									<Link2 size={ 15 } aria-hidden="true" />
								}
								onPress={ () =>
									copyText( window.location.href )
								}
							>
								{ __( 'Copy link', 'cliezoo' ) }
							</Button>

							<MenuTrigger>
								<Button variant="ghost">
									{ __( 'More', 'cliezoo' ) }
								</Button>
								<Menu
									disabledKeys={ shut }
									onAction={ ( key ) => {
										if ( 'duplicate' === key ) {
											run(
												api.post(
													`/tasks/${ uid }/duplicate`
												),
												__( 'Copied.', 'cliezoo' )
											);
										} else if ( 'template' === key ) {
											run(
												api.post(
													`/tasks/${ uid }/template`
												),
												__(
													'Saved as a template.',
													'cliezoo'
												)
											);
										} else if ( 'archive' === key ) {
											// Closed once it has worked: an
											// overlay that vanishes and then
											// errors leaves the card on the
											// board and the person guessing.
											run(
												api.post(
													`/tasks/${ uid }/archive`
												),
												__( 'Archived.', 'cliezoo' )
											).then(
												( worked ) =>
													worked && onClose()
											);
										} else if ( 'trash' === key ) {
											setBinning( true );
										} else if ( 'move' === key ) {
											setMoving( 'board' );
										} else if ( 'subtask' === key ) {
											setMoving( 'parent' );
										} else if ( 'unparent' === key ) {
											run(
												api.patch( `/tasks/${ uid }`, {
													parent: null,
												} ),
												__(
													'It is a task of its own again.',
													'cliezoo'
												)
											);
										} else if ( 'request' === key ) {
											setRequesting( true );
										}
									} }
								>
									<MenuItem
										id="duplicate"
										icon={ <Copy size={ 16 } /> }
									>
										{ __( 'Make a copy', 'cliezoo' ) }
									</MenuItem>
									<MenuItem
										id="move"
										icon={ <FolderInput size={ 16 } /> }
									>
										{ __(
											'Move to another board or list',
											'cliezoo'
										) }
									</MenuItem>
									{ record.parent ? (
										<MenuItem id="unparent">
											{ __(
												'Make it a task of its own',
												'cliezoo'
											) }
										</MenuItem>
									) : (
										<MenuItem id="subtask">
											{ __(
												'Make it a subtask',
												'cliezoo'
											) }
										</MenuItem>
									) }
									{ requests && (
										<MenuItem
											id="request"
											icon={ <Inbox size={ 16 } /> }
										>
											{ __(
												'Turn into a request',
												'cliezoo'
											) }
										</MenuItem>
									) }
									<MenuItem id="template">
										{ __(
											'Save as a template',
											'cliezoo'
										) }
									</MenuItem>
									<MenuItem id="archive">
										{ __( 'Archive', 'cliezoo' ) }
									</MenuItem>
									<MenuItem
										id="trash"
										icon={ <Trash2 size={ 16 } /> }
									>
										{ __( 'Move to trash', 'cliezoo' ) }
									</MenuItem>
								</Menu>
							</MenuTrigger>

							{ done && !! record.completed_at && (
								<Badge tone="success">
									{ record.completed_by?.label
										? sprintf(
												/* translators: 1: how long ago, 2: a person's name. */
												__(
													'Finished %1$s by %2$s',
													'cliezoo'
												),
												formatRelative(
													record.completed_at
												),
												record.completed_by.label
											)
										: sprintf(
												/* translators: %s: how long ago. */
												__( 'Finished %s', 'cliezoo' ),
												formatRelative(
													record.completed_at
												)
											) }
								</Badge>
							) }
						</div>

						{ editing && (
							<RecordForm
								entity="tasks"
								record={
									record as unknown as Record<
										string,
										unknown
									>
								}
								rich={ [ 'description' ] }
								mentions={ [ 'description' ] }
								pictures={ {
									description: {
										map:
											(
												record as
													| {
															pictures?: Record<
																string,
																string
															>;
													  }
													| undefined
											 )?.pictures ?? {},
										upload: async ( file: File ) => {
											const made = await uploadTo(
												'tasks',
												uid,
												file
											);
											refresh();
											return made;
										},
									},
								} }
								scopeFor={ { board: boardUid, task: uid } }
								refQueries={ {
									list: {
										filter: JSON.stringify( {
											field: 'board',
											op: 'eq',
											value: record.board?.uid ?? '',
										} ),
										sort: 'position',
									},
								} }
								sections={ [
									{
										fields: [
											'title',
											'list',
											'milestone',
											'project',
											'client',
											'priority',
											'type',
											'subtype',
											'owner',
											'start_date',
											'due_date',
											'due_time',
											'estimate',
											'billable',
											'service',
											'tags',
											'client_visible',
										],
									},
									{
										wide: true,
										fields: [ 'description' ],
									},
								] }
								submitLabel={ __( 'Save', 'cliezoo' ) }
								onCancel={ () => setEditing( false ) }
								onSaved={ () => {
									setEditing( false );
									refresh();
								} }
							/>
						) }

						{ ! editing && (
							<dl className="grid gap-3 sm:grid-cols-3">
								<Fact label={ __( 'Due', 'cliezoo' ) }>
									{ record.due_date
										? formatDate( record.due_date )
										: __( 'No date', 'cliezoo' ) }
								</Fact>
								{ !! record.milestone && (
									<Fact
										label={ __( 'Milestone', 'cliezoo' ) }
									>
										<Link
											to="/milestones/$uid"
											params={ {
												uid: record.milestone.uid,
											} }
											className="text-accent-fg hover:underline"
											onClick={ onClose }
										>
											{ record.milestone.label }
										</Link>
									</Fact>
								) }
								<Fact label={ __( 'Priority', 'cliezoo' ) }>
									{ priorityLabel(
										String( record.priority ?? 'normal' )
									) }
								</Fact>
								<Fact label={ __( 'On it', 'cliezoo' ) }>
									{ ( record.assignees ?? [] )
										.map( ( one ) => one.label )
										.join( ', ' ) ||
										__( 'Nobody yet', 'cliezoo' ) }
								</Fact>
							</dl>
						) }

						{ ! editing && !! record.parent && (
							<p className="text-sm text-muted">
								{ onOpenTask ? (
									<button
										type="button"
										className="text-accent-fg hover:underline"
										onClick={ () =>
											onOpenTask(
												record.parent?.uid ?? ''
											)
										}
									>
										{ sprintf(
											/* translators: %s: the task it is part of. */
											__( 'Part of %s', 'cliezoo' ),
											record.parent.label
										) }
									</button>
								) : (
									sprintf(
										/* translators: %s: the task it is part of. */
										__( 'Part of %s', 'cliezoo' ),
										record.parent.label
									)
								) }
							</p>
						) }

						{ ! editing && (
							<section
								aria-labelledby="task-description"
								className="space-y-1.5"
							>
								<h3
									id="task-description"
									className="text-sm font-semibold text-fg"
								>
									{ __( 'Description', 'cliezoo' ) }
								</h3>
								{ record.description ? (
									<MessageBody
										body={ record.description }
										pictures={
											(
												record as {
													pictures?: Record<
														string,
														string
													>;
												}
											 ).pictures ?? {}
										}
										className="text-sm"
									/>
								) : (
									<button
										type="button"
										className="text-sm text-subtle hover:text-fg"
										onClick={ () => setEditing( true ) }
									>
										{ __(
											'Nothing written yet. Add a description.',
											'cliezoo'
										) }
									</button>
								) }
							</section>
						) }

						{ ! editing && (
							<TaskFields
								fields={ customs }
								record={
									record as unknown as Record<
										string,
										unknown
									>
								}
								board={ boardUid }
								onChanged={ refresh }
							/>
						) }

						{ ! editing && (
							<div className="max-w-xs">
								<RecordIconPicker
									value={ record.icon ?? '' }
									onChange={ ( icon ) =>
										run(
											api.patch( `/tasks/${ uid }`, {
												icon: icon || null,
											} ),
											__( 'Icon changed.', 'cliezoo' )
										)
									}
								/>
							</div>
						) }

						{ ! editing && (
							<TaskPeople
								uid={ uid }
								people={ record.assignees ?? [] }
								onChanged={ refresh }
							/>
						) }

						{ ! editing && (
							<TaskPeople
								uid={ uid }
								people={ record.watchers ?? [] }
								kind="watcher"
								onChanged={ refresh }
							/>
						) }

						{ ! editing && (
							<TaskLabels
								uid={ uid }
								board={
									(
										record.board as
											{ uid?: string } | undefined
									 )?.uid ?? ''
								}
								onChanged={ refresh }
							/>
						) }

						{ ! editing && (
							<TaskRepeat
								uid={ uid }
								rule={
									( record.recurrence as Rule | null ) ?? null
								}
								next={ record.next_repeat }
								lists={ lists.data ?? [] }
								onChanged={ refresh }
							/>
						) }

						<TaskSubtasks
							uid={ uid }
							onOpen={ onOpenTask }
							onChanged={ refresh }
						/>

						<RemindersPanel type="tasks" uid={ uid } />

						<Slot
							name="task.detail.docs"
							props={ { type: 'tasks', uid } }
							badge={ false }
						/>

						<Slot
							name="task.detail.time"
							props={ { uid } }
							badge={ false }
						/>

						<Slot
							name="task.detail.fields"
							props={ { task: uid } }
						/>

						<section
							aria-labelledby="task-checklists"
							className="space-y-3"
						>
							<h3
								id="task-checklists"
								className="text-sm font-semibold text-fg"
							>
								{ __( 'Checklists', 'cliezoo' ) }
							</h3>

							{ ( checklists.isPending || items.isPending ) && (
								<Skeleton className="h-16" />
							) }

							{ /* A checklist read without its items would say "0 of 0"
							     over an empty list: a count nobody made, drawn as a
							     nought. Neither the counts nor the "Add an item" box
							     appear until both asks are in. */ }
							{ ( checklists.isError || items.isError ) && (
								<ErrorState
									error={ checklists.error ?? items.error }
									title={ __(
										'The checklists could not be loaded.',
										'cliezoo'
									) }
									onRetry={ () => {
										if ( checklists.isError ) {
											checklists.refetch();
										}
										if ( items.isError ) {
											items.refetch();
										}
									} }
								/>
							) }

							{ ! checklists.isError &&
								! items.isError &&
								! items.isPending &&
								( checklists.data ?? [] ).map( ( list ) => {
									const own = ( items.data ?? [] ).filter(
										( item ) =>
											( typeof item.checklist === 'string'
												? item.checklist
												: item.checklist?.uid ) ===
											list.uid
									);
									const ticked = own.filter(
										( one ) => one.done
									).length;
									return (
										<div
											key={ list.uid }
											className="space-y-1.5"
										>
											<p className="flex items-center gap-2 text-sm font-medium text-fg">
												<span>{ list.name }</span>
												<span className="text-xs text-subtle">
													{ sprintf(
														/* translators: 1: how many so far, 2: how many there are. */
														__(
															'%1$d of %2$d',
															'cliezoo'
														),
														ticked,
														own.length
													) }
												</span>
												<IconButton
													size="sm"
													variant="ghost"
													label={ sprintf(
														/* translators: %s: a checklist name. */
														__(
															'Remove the checklist %s',
															'cliezoo'
														),
														list.name
													) }
													icon={
														<Trash2
															size={ 13 }
															aria-hidden="true"
														/>
													}
													onPress={ () =>
														run(
															api.delete(
																`/task_checklists/${ list.uid }`
															),
															__(
																'Checklist removed.',
																'cliezoo'
															)
														)
													}
												/>
											</p>
											<ul className="space-y-1">
												{ own.map( ( item ) => (
													<li
														key={ item.uid }
														className="flex items-center gap-1"
													>
														<Checkbox
															isSelected={
																item.done
															}
															onChange={ (
																on: boolean
															) =>
																run(
																	api.patch(
																		`/task_items/${ item.uid }`,
																		{
																			done: on,
																		}
																	),
																	on
																		? __(
																				'Ticked.',
																				'cliezoo'
																			)
																		: __(
																				'Unticked.',
																				'cliezoo'
																			)
																)
															}
														>
															<span
																className={ cx(
																	item.done &&
																		'text-muted line-through'
																) }
															>
																{ item.title }
															</span>
														</Checkbox>
														<IconButton
															size="sm"
															variant="ghost"
															label={ sprintf(
																/* translators: %s: the name of what is being removed. */
																__(
																	'Remove %s',
																	'cliezoo'
																),
																item.title
															) }
															icon={
																<Trash2
																	size={ 13 }
																	aria-hidden="true"
																/>
															}
															onPress={ () =>
																run(
																	api.delete(
																		`/task_items/${ item.uid }`
																	),
																	__(
																		'Removed.',
																		'cliezoo'
																	)
																)
															}
														/>
													</li>
												) ) }
											</ul>
											<AddItem
												task={ uid }
												checklist={ list.uid }
												onMade={ refresh }
											/>
										</div>
									);
								} ) }

							<AddChecklist
								task={ uid }
								isOpen={ 'checklist' === adding }
								onOpenChange={ ( open ) =>
									setAdding( open ? 'checklist' : '' )
								}
								onMade={ refresh }
							/>
							<SuggestChecklist task={ uid } onMade={ refresh } />
						</section>

						{ /* What is said about the task, what is attached to it
						     and what has happened to it are three things
						     people go between, not three things to scroll
						     past. */ }
						<Tabs>
							<TabList
								aria-label={ __(
									'About this task',
									'cliezoo'
								) }
								className="-mb-px flex gap-1 overflow-x-auto border-b border-line"
							>
								{ [
									[ 'comments', __( 'Comments', 'cliezoo' ) ],
									[ 'files', __( 'Files', 'cliezoo' ) ],
									[ 'log', __( 'Log', 'cliezoo' ) ],
								].map( ( [ id, label ] ) => (
									<Tab
										key={ id }
										id={ id }
										className={ cx(
											'flex cursor-default items-center gap-1.5 whitespace-nowrap border-b-2 border-transparent px-2.5 pb-2.5 pt-1 text-sm font-medium text-muted outline-none',
											'hover:text-fg data-[focus-visible]:outline-2 data-[focus-visible]:outline-focus data-[selected]:border-accent data-[selected]:text-fg'
										) }
									>
										{ label }
									</Tab>
								) ) }
							</TabList>

							<TabPanel id="comments" className="pt-4">
								<TaskComments uid={ uid } />
							</TabPanel>
							<TabPanel id="files" className="pt-4">
								<AttachmentsPanel
									type="tasks"
									uid={ uid }
									cover={
										(
											record.cover_file as
												{ uid?: string } | undefined
										 )?.uid ?? ''
									}
									onCover={ ( file ) =>
										run(
											api.patch( `/tasks/${ uid }`, {
												cover_file: file || null,
											} ),
											file
												? __(
														'That is the picture now.',
														'cliezoo'
													)
												: __(
														'Picture removed.',
														'cliezoo'
													)
										)
									}
								/>
							</TabPanel>
							<TabPanel id="log" className="pt-4">
								<ActivityFeed objectType="tasks" uid={ uid } />
							</TabPanel>
						</Tabs>
					</div>
				) }
			</Dialog>
			{ /* Beside the task, not inside it: a picker in a dialog that is itself inside another does not open for the mouse. */ }
			{ !! moving && (
				<TaskMoveDialog
					uid={ uid }
					board={ boardUid }
					mode={ moving }
					onClose={ () => setMoving( '' ) }
					onMoved={ refresh }
				/>
			) }
		</>
	);
}

/**
 * One labelled fact.
 *
 * @param root0          Props.
 * @param root0.label    What it is.
 * @param root0.children What it says.
 */
function Fact( {
	label,
	children,
}: {
	label: string;
	children: React.ReactNode;
} ) {
	return (
		<div className="rounded-lg bg-sunken p-3">
			<dt className="text-xs uppercase tracking-wider text-subtle">
				{ label }
			</dt>
			<dd className="mt-0.5 text-sm text-fg">{ children }</dd>
		</div>
	);
}

/**
 * A new item on a checklist.
 *
 * @param root0           Props.
 * @param root0.task      Task uid.
 * @param root0.checklist Checklist uid.
 * @param root0.onMade    Called once it exists.
 */
function AddItem( {
	task,
	checklist,
	onMade,
}: {
	task: string;
	checklist: string;
	onMade: () => void;
} ) {
	const [ title, setTitle ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	return (
		<form
			className="flex items-end gap-2"
			onSubmit={ async ( event ) => {
				event.preventDefault();
				if ( busy || '' === title.trim() ) {
					return;
				}
				setBusy( true );
				try {
					await api.post( '/task_items', {
						task,
						checklist,
						title: title.trim(),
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
			<TextField
				label={ __( 'Add an item', 'cliezoo' ) }
				className="flex-1"
				value={ title }
				onChange={ setTitle }
			/>
			<Button
				size="sm"
				type="submit"
				isPending={ busy }
				isDisabled={ '' === title.trim() }
			>
				{ __( 'Add', 'cliezoo' ) }
			</Button>
		</form>
	);
}

/**
 * A new checklist.
 *
 * @param root0              Props.
 * @param root0.task         Task uid.
 * @param root0.isOpen       Whether the dialog is open.
 * @param root0.onOpenChange Opens and closes it.
 * @param root0.onMade       Called once it exists.
 */
function AddChecklist( {
	task,
	isOpen,
	onOpenChange,
	onMade,
}: {
	task: string;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	onMade: () => void;
} ) {
	const [ name, setName ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	return (
		<>
			<Button
				size="sm"
				variant="ghost"
				icon={ <Plus size={ 14 } aria-hidden="true" /> }
				onPress={ () => onOpenChange( true ) }
			>
				{ __( 'Add a checklist', 'cliezoo' ) }
			</Button>
			<Dialog
				isOpen={ isOpen }
				onOpenChange={ onOpenChange }
				size="sm"
				title={ __( 'New checklist', 'cliezoo' ) }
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
									await api.post( '/task_checklists', {
										task,
										name: name.trim(),
									} );
									setName( '' );
									onOpenChange( false );
									onMade();
								} catch ( error ) {
									toast.error(
										( error as ApiError ).message
									);
								} finally {
									setBusy( false );
								}
							} }
						>
							{ __( 'Add it', 'cliezoo' ) }
						</Button>
					</>
				) }
			>
				<TextField
					label={ __( 'What is it called?', 'cliezoo' ) }
					value={ name }
					isRequired
					onChange={ setName }
				/>
			</Dialog>
		</>
	);
}
