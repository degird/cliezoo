/**
 * A project's Activity, Team and Settings tabs, and the task overview its
 * Overview opens with.
 */
import { Suspense } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { api, can, getBoot, useQuery, useQueryClient } from '@cliezoo/data';
import { ErrorState, Skeleton, toast } from '@cliezoo/ui';
import { ActivityFeed } from '../../packages/app';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { TeamPanel, type TeamMember } from './TeamPanel';

interface Props {
	record: Record< string, unknown >;
}

export interface TaskCounts {
	total: number;
	not_started: number;
	in_progress: number;
	done: number;
	urgent: number;
	progress: number;
}

/**
 * How the project's tasks stand: five numbers and how far along it is.
 *
 * @param root0        Props.
 * @param root0.counts The counts.
 */
export function TaskOverview( { counts }: { counts: TaskCounts } ) {
	const tiles: Array< [ string, number ] > = [
		[ __( 'Not started', 'cliezoo' ), counts.not_started ],
		[ __( 'In progress', 'cliezoo' ), counts.in_progress ],
		[ __( 'Completed', 'cliezoo' ), counts.done ],
		[ __( 'Urgent', 'cliezoo' ), counts.urgent ],
		[ __( 'All tasks', 'cliezoo' ), counts.total ],
	];
	return (
		<section
			aria-labelledby="project-tasks-overview"
			className="rounded-lg border border-line bg-raised p-5"
		>
			<h2
				id="project-tasks-overview"
				className="text-sm font-semibold text-fg"
			>
				{ __( 'Tasks', 'cliezoo' ) }
			</h2>
			<dl className="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-5">
				{ tiles.map( ( [ label, value ] ) => (
					<div key={ label }>
						<dt className="text-xs text-subtle">{ label }</dt>
						<dd className="text-xl font-semibold tabular-nums text-fg">
							{ value }
						</dd>
					</div>
				) ) }
			</dl>
			<div className="mt-4">
				<div
					className="h-2 overflow-hidden rounded-full bg-sunken"
					role="progressbar"
					aria-valuemin={ 0 }
					aria-valuemax={ 100 }
					aria-valuenow={ counts.progress }
					aria-label={ __( 'Tasks completed', 'cliezoo' ) }
				>
					<div
						className="h-full bg-accent"
						style={ { width: `${ counts.progress }%` } }
					/>
				</div>
				<p className="mt-1.5 text-xs text-muted">
					{ sprintf(
						/* translators: %d: percent of tasks done. */
						__( '%d%% of the tasks are done', 'cliezoo' ),
						counts.progress
					) }
				</p>
			</div>
		</section>
	);
}

/**
 * Activity: everything that happened on and inside the project.
 *
 * @param root0        Props.
 * @param root0.record The project.
 */
export function ActivityTab( { record }: Props ) {
	return (
		<Suspense fallback={ <Skeleton className="h-64" /> }>
			<ActivityFeed project={ String( record.uid ) } showObject />
		</Suspense>
	);
}

/**
 * Team: who works on the project, with their roles and rates.
 *
 * @param root0        Props.
 * @param root0.record The project.
 */
export function TeamTab( { record }: Props ) {
	const uid = String( record.uid );
	const summary = useQuery( {
		queryKey: [ 'projects', uid ],
		queryFn: async () =>
			(
				await api.get< { team: TeamMember[] } >(
					`/projects/${ uid }/summary`
				)
			).data,
	} );
	// A Skeleton is aria-hidden, so a failure here pulses forever and says
	// nothing to anybody, sighted or not.
	if ( summary.isError ) {
		return (
			<ErrorState
				error={ summary.error }
				title={ __( 'The team could not be loaded.', 'cliezoo' ) }
				onRetry={ () => summary.refetch() }
			/>
		);
	}
	if ( ! summary.data ) {
		return <Skeleton className="h-40" />;
	}
	return (
		<TeamPanel
			uid={ uid }
			team={ summary.data.team }
			currency={ String( record.currency ?? '' ) }
			canEdit={ can.toggle( getBoot().user, 'projects_edit' ) }
		/>
	);
}

/**
 * Settings: how the project looks, what the client sees of it, and how it
 * is classified.
 *
 * @param root0        Props.
 * @param root0.record The project.
 */
export function SettingsTab( { record }: Props ) {
	const queries = useQueryClient();
	const uid = String( record.uid );
	return (
		<section className="rounded-lg border border-line bg-raised p-5">
			<RecordForm
				entity="projects"
				record={ record }
				sections={ [
					{
						title: __( 'How it is kept', 'cliezoo' ),
						fields: [ 'status', 'priority', 'category', 'tags' ],
					},
					{
						title: __( 'How it looks', 'cliezoo' ),
						fields: [ 'color', 'icon', 'cover_file' ],
					},
				] }
				submitLabel={ __( 'Save settings', 'cliezoo' ) }
				onSaved={ async () => {
					await queries.invalidateQueries( {
						queryKey: [ 'projects', uid ],
					} );
					toast.success( __( 'Settings saved.', 'cliezoo' ) );
				} }
			/>
		</section>
	);
}

export default ActivityTab;
