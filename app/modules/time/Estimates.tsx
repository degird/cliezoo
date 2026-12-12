/**
 * What was promised against what was spent.
 *
 * The one number a studio needs before it quotes the next job, and the one
 * both competitors leave out. A task estimated at four hours that took nine
 * is not a failure — it is what four hours of that kind of work actually
 * costs, and a studio that never looks quotes four again.
 *
 * Anything with no estimate is left out rather than shown as infinitely
 * over: "we never said" is not the same as "we were wrong", and a list that
 * conflates them is a list nobody reads twice.
 */
import { __, sprintf } from '@wordpress/i18n';
import { api, useQuery } from '@cliezoo/data';
import { ErrorState, Skeleton } from '@cliezoo/ui';
import { hours } from './hours';

type Against = {
	uid: string;
	title: string;
	estimate: number;
	spent: number;
};

type Answer = {
	tasks: Against[];
	project: ( Against & { name: string } ) | null;
};

/**
 * One row: what it was called, the two numbers, and the gap.
 *
 * @param root0       Props.
 * @param root0.title What it is.
 * @param root0.row   The estimate and the time against it.
 */
function Row( { title, row }: { title: string; row: Against } ) {
	const over = row.spent - row.estimate;
	// The bar is capped at the full width, because a bar three times longer
	// than its track says nothing that the number beside it does not.
	const share =
		row.estimate > 0
			? Math.min( 100, Math.round( ( row.spent * 100 ) / row.estimate ) )
			: 0;
	return (
		<li className="flex flex-col gap-1 border-b border-line py-2 last:border-0">
			<div className="flex items-baseline justify-between gap-3">
				<span className="min-w-0 flex-1 truncate text-sm text-fg">
					{ title }
				</span>
				<span className="text-sm tabular-nums text-muted">
					{ sprintf(
						/* translators: 1: time spent, 2: time estimated. */
						__( '%1$s of %2$s', 'cliezoo' ),
						hours( row.spent ),
						hours( row.estimate )
					) }
				</span>
			</div>
			<div
				className="h-1.5 overflow-hidden rounded-full bg-sunken"
				role="presentation"
			>
				<div
					className={ `h-full rounded-full ${
						over > 0 ? 'bg-danger' : 'bg-success'
					}` }
					style={ { width: `${ share }%` } }
				/>
			</div>
			{ over > 0 && (
				<p className="text-xs text-danger">
					{ sprintf(
						/* translators: %s: an amount of time. */
						__( '%s over', 'cliezoo' ),
						hours( over )
					) }
				</p>
			) }
		</li>
	);
}

/**
 * The panel.
 *
 * @param root0         Props.
 * @param root0.project A project's uid, or '' for everything.
 */
export function Estimates( { project = '' }: { project?: string } ) {
	const answer = useQuery< Answer >( {
		queryKey: [ 'time', 'estimates', project ],
		queryFn: async () =>
			(
				await api.get< Answer >(
					'/time/estimates',
					project ? { project } : {}
				)
			).data,
	} );

	const it = answer.data;

	return (
		<section
			aria-label={ __( 'Estimates against actuals', 'cliezoo' ) }
			className="rounded-lg border border-line bg-raised"
		>
			<header className="flex flex-wrap items-baseline gap-2 border-b border-line px-4 py-3">
				<h3 className="text-sm font-semibold text-fg">
					{ __( 'Promised against spent', 'cliezoo' ) }
				</h3>
				<span className="text-xs text-muted">
					{ __(
						'Anything with no estimate is left out rather than shown as over.',
						'cliezoo'
					) }
				</span>
			</header>

			<div className="p-4">
				{ answer.isPending && <Skeleton className="h-32" /> }
				{ answer.isError && (
					<ErrorState
						error={ answer.error }
						onRetry={ () => answer.refetch() }
					/>
				) }
				{ !! it && ! it.tasks.length && ! it.project && (
					<p className="text-sm text-muted">
						{ __(
							'Nothing here has an estimate yet. Put one on a task and this says how close it came.',
							'cliezoo'
						) }
					</p>
				) }
				{ !! it && ( !! it.tasks.length || !! it.project ) && (
					<ul>
						{ !! it.project && (
							<Row
								title={ sprintf(
									/* translators: %s: a project's name. */
									__( '%s, all of it', 'cliezoo' ),
									it.project.name
								) }
								row={ it.project }
							/>
						) }
						{ it.tasks.map( ( task ) => (
							<Row
								key={ task.uid }
								title={ task.title }
								row={ task }
							/>
						) ) }
					</ul>
				) }
			</div>
		</section>
	);
}
