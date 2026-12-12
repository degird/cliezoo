/**
 * One milestone: how long is left, how far through it is, and the work in
 * three columns.
 *
 * The work can come from any board and any project it reaches across,
 * which is the thing a milestone is for — so the columns are the work's
 * own status, not a second set of lists to keep in step.
 */
import { lazy, Suspense, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Link, useParams } from '@tanstack/react-router';
import { Slot } from '../../packages/app/slot';
import { Check, Plus, RotateCcw, X } from 'lucide-react';
import {
	api,
	can,
	formatDate,
	getBoot,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Badge,
	Button,
	EmptyState,
	ErrorState,
	IconButton,
	ProBadgeSlot,
	proFeaturesFor,
	Skeleton,
	toast,
} from '@cliezoo/ui';

import { FavouriteButton } from '../../packages/app/FavouriteButton';
import { WatchButton } from '../../packages/app/WatchButton';
import { RecordIcon } from '../../packages/app/RecordIcon';
import { PageHeader } from '../../shell/Page';
import {
	recordLocation,
	joinMeta,
	tasksSubtitle,
} from '../../packages/app/record/RecordLocation';
import { TaskCard, type TaskRow } from '../boards/TaskCard';
import { leftInWords } from './countdown';
import { MilestoneMenu } from './MilestoneMenu';
import { AddWork } from './AddWork';
import type { MilestoneRow } from './MilestonesScreen';

const TaskOverlay = lazy(
	() => import( /* webpackChunkName: "task" */ '../boards/TaskOverlay' )
);

interface Page {
	milestone: MilestoneRow;
	projects: Array< { uid: string; label: string } >;
	progress: { done: number; total: number; percent: number };
	remaining: { days: number | null; late: boolean; closed: boolean };
	columns: {
		not_started: TaskRow[];
		in_progress: TaskRow[];
		done: TaskRow[];
	};
}

const COLUMNS = (): Array< {
	id: keyof Page[ 'columns' ];
	label: string;
} > => [
	{ id: 'not_started', label: __( 'Not started', 'cliezoo' ) },
	{ id: 'in_progress', label: __( 'Under way', 'cliezoo' ) },
	{ id: 'done', label: __( 'Finished', 'cliezoo' ) },
];

export default function MilestoneScreen() {
	const { uid } = useParams( { strict: false } ) as { uid: string };
	const queries = useQueryClient();
	const canWrite = can.write( getBoot().user );
	const [ adding, setAdding ] = useState( false );
	const [ task, setTask ] = useState( '' );

	const page = useQuery( {
		queryKey: [ 'milestones', 'page', uid ],
		queryFn: async () =>
			( await api.get< Page >( `/milestones/${ uid }/page` ) ).data,
	} );

	const refresh = () => {
		queries.invalidateQueries( { queryKey: [ 'milestones' ] } );
		queries.invalidateQueries( { queryKey: [ 'projects' ] } );
		queries.invalidateQueries( { queryKey: [ 'tasks' ] } );
	};

	// The route has taken work out of a phase since it was written, and
	// the only way to do it was to open the card, start editing, and clear
	// a field nobody could see from here.
	const remove = async ( card: string ) => {
		try {
			await api.post( `/milestones/${ uid }/tasks`, {
				tasks: [ card ],
				into: false,
			} );
			refresh();
			toast.success( __( 'Taken out.', 'cliezoo' ) );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const record = page.data?.milestone;
	const closed = !! record?.closed_at;
	// The server counts the days and the server decides what is late, so
	// the words and the colour cannot disagree about the same date.
	const left = page.data?.remaining.days ?? null;

	return (
		<>
			<PageHeader
				title={
					<span className="flex items-center gap-2">
						<RecordIcon
							name={ record?.icon }
							color={ record?.color }
							size={ 18 }
							className="shrink-0"
						/>
						{ record?.name ?? __( 'Milestone', 'cliezoo' ) }
					</span>
				}
				breadcrumb={ recordLocation( record, 'milestones' ) }
				meta={ joinMeta(
					page.data?.progress.total
						? tasksSubtitle(
								page.data.progress.done,
								page.data.progress.total
							)
						: null,
					record?.description
				) }
				actions={
					!! record && (
						<>
							{ /* An add-on's actions on the milestone. */ }
							<Slot
								name="milestone.actions"
								badge={ false }
								props={ { milestone: uid } }
							/>
							{ canWrite && (
								<Button
									variant={ closed ? 'secondary' : 'primary' }
									icon={
										closed ? (
											<RotateCcw
												size={ 15 }
												aria-hidden="true"
											/>
										) : (
											<Check
												size={ 15 }
												aria-hidden="true"
											/>
										)
									}
									onPress={ async () => {
										try {
											await api.post(
												`/milestones/${ uid }/close`,
												{ closed: ! closed }
											);
											refresh();
											toast.success(
												closed
													? __(
															'Open again.',
															'cliezoo'
														)
													: __(
															'Finished.',
															'cliezoo'
														)
											);
										} catch ( error ) {
											toast.error(
												( error as ApiError ).message
											);
										}
									} }
								>
									{ closed
										? __( 'Open it again', 'cliezoo' )
										: __( 'Mark it finished', 'cliezoo' ) }
								</Button>
							) }
							{ canWrite && (
								<Button
									size="sm"
									icon={
										<Plus size={ 15 } aria-hidden="true" />
									}
									onPress={ () => setAdding( true ) }
								>
									{ __( 'Add work', 'cliezoo' ) }
								</Button>
							) }
							<WatchButton
								type="milestones"
								uid={ uid }
								label={ record.name }
							/>
							<FavouriteButton
								type="milestones"
								uid={ uid }
								label={ record.name }
							/>
							<MilestoneMenu
								uid={ uid }
								milestone={
									record as unknown as Record<
										string,
										unknown
									>
								}
								projects={ page.data?.projects ?? [] }
								onChanged={ refresh }
							/>
						</>
					)
				}
			/>

			<div className="space-y-4 p-4">
				{ page.isPending && <Skeleton className="h-64" /> }
				{ page.isError && (
					<ErrorState
						error={ page.error }
						onRetry={ () => page.refetch() }
					/>
				) }

				{ !! page.data && (
					<>
						<section
							aria-label={ __( 'Where it stands', 'cliezoo' ) }
							className="rounded-lg border border-line bg-raised p-4"
						>
							<div className="flex flex-wrap items-center gap-3">
								{ closed ? (
									<Badge tone="success">
										{ __( 'Finished', 'cliezoo' ) }
									</Badge>
								) : (
									<Badge
										tone={
											page.data.remaining.late
												? 'danger'
												: 'neutral'
										}
									>
										{ leftInWords( left ) }
									</Badge>
								) }
								{ !! record?.due_date && (
									<span className="text-sm text-muted">
										{ record.start_date
											? sprintf(
													/* translators: 1: a start date, 2: a due date. */
													__(
														'%1$s – %2$s',
														'cliezoo'
													),
													formatDate(
														record.start_date
													),
													formatDate(
														record.due_date
													)
												)
											: sprintf(
													/* translators: %s: a date. */
													__( 'Due %s', 'cliezoo' ),
													formatDate(
														record.due_date
													)
												) }
									</span>
								) }
								{ page.data.projects.map( ( project ) => (
									<Link
										key={ project.uid }
										to="/projects/$uid"
										params={ { uid: project.uid } }
										className="text-sm text-accent-fg hover:underline"
									>
										{ project.label }
									</Link>
								) ) }
							</div>

							<p className="mt-3 text-sm text-fg">
								{ sprintf(
									/* translators: 1: a percentage, 2: how many are done, 3: how many there are. */
									__(
										'%1$d%% — %2$d of %3$d tasks completed',
										'cliezoo'
									),
									page.data.progress.percent,
									page.data.progress.done,
									page.data.progress.total
								) }
							</p>
							<div
								className="mt-1.5 h-2 w-full overflow-hidden rounded-full bg-sunken"
								role="progressbar"
								aria-valuenow={ page.data.progress.percent }
								aria-valuemin={ 0 }
								aria-valuemax={ 100 }
								aria-label={ __(
									'How far through the work is',
									'cliezoo'
								) }
							>
								<div
									className="h-full rounded-full bg-accent transition-[width]"
									style={ {
										width: `${ page.data.progress.percent }%`,
									} }
								/>
							</div>
						</section>

						{ /*
						   Billing when a phase completes, a client approval
						   gate, and dependencies between phases. Named here
						   rather than hidden, because a person deciding
						   whether a milestone can do what they need should
						   find out on the milestone page.
						 */ }
						{ !! proFeaturesFor( 'milestone.settings' ).length && (
							<div className="rounded-lg border border-line bg-raised p-2">
								<ProBadgeSlot id="milestone.settings" />
							</div>
						) }
						<Slot
							name="milestone.settings"
							badge={ false }
							props={ { milestone: uid } }
						/>

						{ ! page.data.progress.total && (
							<EmptyState
								title={ __(
									'Nothing is in this milestone yet',
									'cliezoo'
								) }
							>
								{ __(
									'Put tasks in it from any board. The progress and the columns are worked out from them, so there is nothing else to keep up to date.',
									'cliezoo'
								) }
							</EmptyState>
						) }

						{ !! page.data.progress.total && (
							<div className="grid gap-3 md:grid-cols-3">
								{ COLUMNS().map( ( column ) => {
									const cards =
										page.data.columns[ column.id ] ?? [];
									return (
										<section
											key={ column.id }
											aria-label={ column.label }
											className="rounded-xl bg-sunken p-2"
										>
											<h2 className="flex items-center gap-2 px-1 pb-2 text-sm font-semibold text-fg">
												{ column.label }
												<span className="text-xs tabular-nums text-subtle">
													{ cards.length }
												</span>
											</h2>
											<ul className="space-y-2">
												{ cards.map( ( card ) => (
													<li
														key={ card.uid }
														className="group relative"
													>
														<button
															type="button"
															className="w-full text-start"
															onClick={ () =>
																setTask(
																	card.uid
																)
															}
														>
															<TaskCard
																task={ card }
																where={
																	card.board
																		?.label
																}
															/>
														</button>
														{ canWrite && (
															<span className="absolute end-1 top-1 opacity-0 transition focus-within:opacity-100 group-hover:opacity-100 [@media(hover:none)]:opacity-100">
																<IconButton
																	size="sm"
																	variant="ghost"
																	label={ sprintf(
																		/* translators: %s: a task title. */
																		__(
																			'Take %s out of this milestone',
																			'cliezoo'
																		),
																		card.title
																	) }
																	icon={
																		<X
																			size={
																				14
																			}
																			aria-hidden="true"
																		/>
																	}
																	onPress={ () =>
																		remove(
																			card.uid
																		)
																	}
																/>
															</span>
														) }
													</li>
												) ) }
												{ ! cards.length && (
													<li className="px-1 py-6 text-center text-xs text-subtle">
														{ __(
															'Nothing here',
															'cliezoo'
														) }
													</li>
												) }
											</ul>
										</section>
									);
								} ) }
							</div>
						) }
					</>
				) }
			</div>

			<AddWork
				key={ adding ? 'open' : 'shut' }
				uid={ uid }
				isOpen={ adding }
				onOpenChange={ setAdding }
				onChanged={ refresh }
			/>

			{ !! task && (
				<Suspense fallback={ null }>
					<TaskOverlay
						uid={ task }
						onClose={ () => setTask( '' ) }
						onChanged={ refresh }
						onOpenTask={ setTask }
					/>
				</Suspense>
			) }
		</>
	);
}
