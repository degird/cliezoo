/**
 * The phases of one project.
 *
 * Read from the project's own summary rather than asked for separately:
 * the summary already knows which milestones touch this project, including
 * the workspace-wide ones that reach across to it, and a second request
 * would be a second answer that could disagree with the first.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Link } from '@tanstack/react-router';
import { Plus } from 'lucide-react';
import {
	api,
	can,
	formatDate,
	getBoot,
	useQuery,
	type ApiError,
} from '@cliezoo/data';
import {
	Badge,
	Button,
	Dialog,
	EmptyState,
	ErrorState,
	Skeleton,
	TextField,
	toast,
} from '@cliezoo/ui';
import { leftInWords } from './countdown';
import type { MilestoneRow } from './MilestonesScreen';

interface Phase extends MilestoneRow {
	progress: { done: number; total: number; percent: number };
	remaining: { days: number | null; late: boolean; closed: boolean };
}

export function MilestonesTab( {
	record,
}: {
	type: string;
	record: Record< string, unknown >;
} ) {
	const uid = String( record.uid );
	const [ adding, setAdding ] = useState( false );
	const canMake = can.toggle( getBoot().user, 'create_milestones' );

	const summary = useQuery( {
		// The same key the project screen uses for the same response.
		queryKey: [ 'projects', uid ],
		queryFn: async () =>
			(
				await api.get< { milestones?: Phase[] } >(
					`/projects/${ uid }/summary`
				)
			).data,
	} );

	const phases = summary.data?.milestones ?? [];

	return (
		<div className="space-y-4">
			{ summary.isPending && <Skeleton className="h-32" /> }
			{ summary.isError && (
				<ErrorState
					error={ summary.error }
					onRetry={ () => summary.refetch() }
				/>
			) }

			{ summary.isSuccess && ! phases.length && (
				<EmptyState title={ __( 'No milestones yet', 'cliezoo' ) }>
					{ __(
						'A milestone is a date this project is working towards. Put tasks in it from any board and it tells you how far through you are.',
						'cliezoo'
					) }
				</EmptyState>
			) }

			{ !! phases.length && (
				<ul className="space-y-2">
					{ phases.map( ( phase ) => (
						<li key={ phase.uid }>
							<Link
								to="/milestones/$uid"
								params={ { uid: phase.uid } }
								className="block rounded-xl border border-line bg-raised p-4 transition hover:border-accent/60"
							>
								<span className="flex flex-wrap items-center gap-2">
									<span className="min-w-0 flex-1 basis-48 truncate font-medium text-fg">
										{ phase.name }
									</span>
									{ phase.closed_at ? (
										<Badge tone="success">
											{ __( 'Finished', 'cliezoo' ) }
										</Badge>
									) : (
										!! phase.due_date && (
											<Badge
												tone={
													phase.remaining.late
														? 'danger'
														: 'neutral'
												}
											>
												{ leftInWords(
													phase.remaining.days
												) }
											</Badge>
										)
									) }
									{ !! phase.due_date && (
										<span className="text-xs text-muted">
											{ formatDate( phase.due_date ) }
										</span>
									) }
								</span>
								<span className="mt-2 block text-sm text-muted">
									{ sprintf(
										/* translators: 1: a percentage, 2: how many are done, 3: how many there are. */
										__(
											'%1$d%% — %2$d of %3$d tasks completed',
											'cliezoo'
										),
										phase.progress.percent,
										phase.progress.done,
										phase.progress.total
									) }
								</span>
								<span
									className="mt-1.5 block h-1.5 w-full overflow-hidden rounded-full bg-sunken"
									aria-hidden="true"
								>
									<span
										className="block h-full rounded-full bg-accent"
										style={ {
											width: `${ phase.progress.percent }%`,
										} }
									/>
								</span>
							</Link>
						</li>
					) ) }
				</ul>
			) }

			{ canMake && (
				<Button
					icon={ <Plus size={ 15 } aria-hidden="true" /> }
					onPress={ () => setAdding( true ) }
				>
					{ __( 'New milestone', 'cliezoo' ) }
				</Button>
			) }

			<NewPhase
				key={ adding ? 'open' : 'shut' }
				project={ uid }
				isOpen={ adding }
				onOpenChange={ setAdding }
				onMade={ () => summary.refetch() }
			/>
		</div>
	);
}

/**
 * A milestone for this project.
 *
 * @param root0              Props.
 * @param root0.project      Project uid.
 * @param root0.isOpen       Whether the dialog is open.
 * @param root0.onOpenChange Opens and closes it.
 * @param root0.onMade       Called after one is made.
 */
function NewPhase( {
	project,
	isOpen,
	onOpenChange,
	onMade,
}: {
	project: string;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	onMade: () => void;
} ) {
	const [ name, setName ] = useState( '' );
	const [ due, setDue ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="sm"
			title={ __( 'New milestone', 'cliezoo' ) }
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
								await api.post( '/milestones', {
									name: name.trim(),
									project,
									...( due ? { due_date: due } : {} ),
								} );
								onOpenChange( false );
								onMade();
								toast.success(
									__( 'Milestone made.', 'cliezoo' )
								);
							} catch ( error ) {
								toast.error( ( error as ApiError ).message );
							} finally {
								setBusy( false );
							}
						} }
					>
						{ __( 'Make it', 'cliezoo' ) }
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
				<TextField
					label={ __( 'Due', 'cliezoo' ) }
					type="date"
					value={ due }
					onChange={ setDue }
				/>
			</div>
		</Dialog>
	);
}

export default MilestonesTab;
