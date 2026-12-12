/**
 * The hours on one task, and the button that starts another.
 *
 * A timer started here already knows its task, its project and its client,
 * which is the whole reason the timer is an entry rather than a widget:
 * nobody has to remember afterwards what they were doing.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Play, Square } from 'lucide-react';
import { api, useList, useQuery } from '@cliezoo/data';
import { Button, ErrorState, Skeleton } from '@cliezoo/ui';
import { hours } from './hours';
import { useRunning, useTimer } from './TimerButton';

type Entry = {
	uid: string;
	minutes?: number;
	title?: string;
	member?: { label?: string } | null;
	spent_on?: string;
};

/**
 * The panel.
 *
 * @param root0     Props.
 * @param root0.uid The task.
 */
export default function TaskTime( { uid }: { uid: string } ) {
	const running = useRunning();
	const { start, stop } = useTimer();

	const logged = useList< Entry >(
		'/time_entries',
		{
			sort: '-spent_on',
			filter: JSON.stringify( {
				and: [ { field: 'task_id', op: 'eq', value: uid } ],
			} ),
		},
		{ limit: 50 }
	);
	const rows = ( logged.data?.pages ?? [] ).flatMap( ( page ) => page.data );

	// Added up by the server, which sees every entry — not the fifty this
	// panel happened to load, which undercounted a busy task in silence.
	const sums = useQuery( {
		queryKey: [ 'time_entries', 'task', uid ],
		queryFn: async () =>
			(
				await api.get< {
					tracked: number;
					billable: number;
					estimate: number | null;
					remaining: number | null;
				} >( `/tasks/${ uid }/time` )
			).data,
	} );
	const total = sums.data?.tracked ?? 0;
	const remaining = sums.data?.remaining ?? null;

	// Whether what is running is running on this task, rather than merely
	// running: stopping somebody's timer for another task from here would
	// be a surprise.
	const here =
		running.data?.entry &&
		( running.data.entry as { task?: { uid?: string } } ).task?.uid === uid;

	return (
		<section aria-labelledby="task-time" className="space-y-2">
			<div className="flex flex-wrap items-center gap-2">
				<h3 id="task-time" className="text-sm font-semibold text-fg">
					{ __( 'Time', 'cliezoo' ) }
				</h3>
				{ total > 0 && (
					<span className="text-sm text-muted">
						{ hours( total ) }
					</span>
				) }
				{ null !== remaining && (
					<span
						className={
							remaining < 0
								? 'text-sm text-danger'
								: 'text-sm text-muted'
						}
					>
						{ remaining < 0
							? sprintf(
									/* translators: %s: how far over the estimate, e.g. 1h 30m. */
									__( '%s over the estimate', 'cliezoo' ),
									hours( -remaining )
								)
							: sprintf(
									/* translators: %s: what is left of the estimate, e.g. 1h 30m. */
									__( '%s left of the estimate', 'cliezoo' ),
									hours( remaining )
								) }
					</span>
				) }
				<Button
					className="ms-auto"
					size="sm"
					variant={ here ? 'secondary' : 'ghost' }
					icon={
						here ? (
							<Square size={ 14 } aria-hidden="true" />
						) : (
							<Play size={ 14 } aria-hidden="true" />
						)
					}
					onPress={ () => ( here ? stop() : start( { task: uid } ) ) }
				>
					{ here
						? __( 'Stop the timer', 'cliezoo' )
						: __( 'Start a timer', 'cliezoo' ) }
				</Button>
			</div>

			{ logged.isPending && <Skeleton className="h-10" /> }
			{ logged.isError && (
				<ErrorState
					error={ logged.error }
					onRetry={ () => logged.refetch() }
				/>
			) }

			{ ! logged.isPending && ! logged.isError && ! rows.length && (
				<p className="text-sm text-muted">
					{ __( 'No time on this yet.', 'cliezoo' ) }
				</p>
			) }

			{ !! rows.length && (
				<ul className="divide-y divide-line rounded-lg border border-line">
					{ rows.slice( 0, 5 ).map( ( row ) => (
						<li
							key={ row.uid }
							className="flex flex-wrap items-center gap-2 px-3 py-1.5 text-sm"
						>
							<span className="min-w-0 flex-1 truncate">
								{ row.title || __( 'Time', 'cliezoo' ) }
							</span>
							<span className="text-xs text-muted">
								{ row.member?.label }
							</span>
							<span className="tabular-nums">
								{ hours( Number( row.minutes ) || 0 ) }
							</span>
						</li>
					) ) }
				</ul>
			) }
		</section>
	);
}
