/**
 * My tasks: everything anybody has put my name on, wherever it lives.
 *
 * This is the screen most people open first, so it is ordered the way a
 * day is: late, today, this week, later, then the ones nobody dated.
 */
import { Suspense, lazy, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { useNavigate, useSearch } from '@tanstack/react-router';
import { api, formatDate, getBoot, useQuery } from '@cliezoo/data';
import {
	Badge,
	Button,
	EmptyState,
	ErrorState,
	Skeleton,
	cx,
} from '@cliezoo/ui';
import { PageHeader } from '../../shell/Page';
import { isLate, priorityLabel, type TaskRow } from './TaskCard';

const TaskOverlay = lazy(
	() => import( /* webpackChunkName: "task" */ './TaskOverlay' )
);

export type Bucket = 'late' | 'today' | 'week' | 'later' | 'undated';

const BUCKETS = (): Array< { id: Bucket; label: string } > => [
	{ id: 'late', label: __( 'Late', 'cliezoo' ) },
	{ id: 'today', label: __( 'Today', 'cliezoo' ) },
	{ id: 'week', label: __( 'This week', 'cliezoo' ) },
	{ id: 'later', label: __( 'Later', 'cliezoo' ) },
	{ id: 'undated', label: __( 'No date', 'cliezoo' ) },
];

/**
 * Which part of the day a task belongs to.
 *
 * @param task The task.
 */
export function bucketOf( task: TaskRow ): Bucket {
	if ( ! task.due_date ) {
		return 'undated';
	}
	if ( isLate( task ) ) {
		return 'late';
	}
	const due = new Date( `${ task.due_date }T00:00:00` );
	const today = new Date();
	today.setHours( 0, 0, 0, 0 );
	if ( due.getTime() === today.getTime() ) {
		return 'today';
	}
	const week = new Date( today );
	week.setDate( week.getDate() + 7 );
	return due <= week ? 'week' : 'later';
}

export default function MyTasksScreen() {
	const navigate = useNavigate();
	const search = useSearch( { strict: false } ) as { task?: string };
	const [ showDone, setShowDone ] = useState( false );
	const me = getBoot().user?.uid ?? '';

	// The server answers "who is on it", because being on a task is a row
	// in another table rather than a column, and the generic list route
	// filters columns. Asking it the old way returned two hundred tasks
	// with no assignees on them and quietly said nothing was on anybody.
	const tasks = useQuery( {
		queryKey: [ 'tasks', 'mine', me, showDone ],
		queryFn: async () =>
			(
				await api.get< TaskRow[] >( '/tasks/mine', {
					...( showDone ? { done: true } : {} ),
					limit: 200,
				} )
			).data,
	} );

	const open = ( uid: string ) =>
		navigate( {
			to: '/my-tasks',
			search: uid ? { task: uid } : {},
		} );

	const mine = tasks.data ?? [];

	return (
		<>
			<PageHeader
				title={ __( 'My tasks', 'cliezoo' ) }
				actions={
					<Button
						size="sm"
						onPress={ () => setShowDone( ! showDone ) }
					>
						{ showDone
							? __( 'Hide what is finished', 'cliezoo' )
							: __( 'Show what is finished', 'cliezoo' ) }
					</Button>
				}
			/>

			<div className="space-y-5 p-4">
				{ tasks.isPending && <Skeleton className="h-40" /> }
				{ tasks.isError && (
					<ErrorState
						error={ tasks.error }
						onRetry={ () => tasks.refetch() }
					/>
				) }

				{ ! tasks.isPending && ! tasks.isError && ! mine.length && (
					<EmptyState title={ __( 'Nothing on you', 'cliezoo' ) }>
						{ __(
							'Tasks appear here when somebody puts your name on one, or when you take one on.',
							'cliezoo'
						) }
					</EmptyState>
				) }

				{ BUCKETS().map( ( bucket ) => {
					const rows = mine.filter(
						( task ) => bucketOf( task ) === bucket.id
					);
					if ( ! rows.length ) {
						return null;
					}
					return (
						<section key={ bucket.id }>
							<h2 className="mb-1.5 text-sm font-semibold text-fg">
								{ bucket.label }
								<span className="ms-2 text-xs text-subtle">
									{ rows.length }
								</span>
							</h2>
							<ul className="divide-y divide-line overflow-hidden rounded-lg border border-line bg-raised">
								{ rows.map( ( task ) => (
									<li key={ task.uid }>
										<button
											type="button"
											className="flex w-full flex-wrap items-center gap-3 px-4 py-2.5 text-start hover:bg-sunken"
											onClick={ () => open( task.uid ) }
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
											{ !! task.due_date && (
												<span
													className={ cx(
														'text-xs',
														'late' === bucket.id
															? 'font-medium text-danger'
															: 'text-muted'
													) }
												>
													{ sprintf(
														/* translators: %s: a date. */
														__(
															'Due %s',
															'cliezoo'
														),
														formatDate(
															task.due_date
														)
													) }
												</span>
											) }
											{ 'normal' !== task.priority &&
												!! task.priority && (
													<Badge
														tone={
															'urgent' ===
															task.priority
																? 'danger'
																: 'warning'
														}
													>
														{ priorityLabel(
															String(
																task.priority
															)
														) }
													</Badge>
												) }
										</button>
									</li>
								) ) }
							</ul>
						</section>
					);
				} ) }
			</div>

			{ !! search.task && (
				<Suspense fallback={ null }>
					<TaskOverlay
						uid={ search.task }
						onClose={ () => open( '' ) }
						onChanged={ () => tasks.refetch() }
					/>
				</Suspense>
			) }
		</>
	);
}
