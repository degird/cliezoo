/**
 * Every milestone, soonest first.
 *
 * A milestone list sorted by name is a list nobody reads. What people come
 * here for is "what is due next", so that is the order, and how long is
 * left is on the row rather than a date they have to subtract from today.
 */
import { useState } from 'react';
import { useCreating } from '../../packages/app/useAskedToCreate';
import { __, sprintf } from '@wordpress/i18n';
import { Link } from '@tanstack/react-router';
import { Plus, Undo2 } from 'lucide-react';
import {
	api,
	can,
	formatDate,
	getBoot,
	useList,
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
import { SampleDataOffer } from '../../packages/app/list/SampleDataOffer';
import { RecordIcon } from '../../packages/app/RecordIcon';
import { PageHeader } from '../../shell/Page';
import { daysLeft, leftInWords } from './countdown';

type State = 'active' | 'archived' | 'trash';

const STATES = (): Array< { id: State; label: string } > => [
	{ id: 'active', label: __( 'In hand', 'cliezoo' ) },
	{ id: 'archived', label: __( 'Archived', 'cliezoo' ) },
	{ id: 'trash', label: __( 'Trash', 'cliezoo' ) },
];

/**
 * What an empty list should say, which depends on which list it is.
 *
 * @param state    Which list.
 * @param finished Whether finished milestones are shown.
 */
function empty( state: State, finished: boolean ): string {
	if ( 'archived' === state ) {
		return __( 'Nothing is archived', 'cliezoo' );
	}
	if ( 'trash' === state ) {
		return __( 'The trash is empty', 'cliezoo' );
	}
	return finished
		? __( 'No milestones yet', 'cliezoo' )
		: __( 'Nothing is in hand', 'cliezoo' );
}

/**
 * Brings one back out of the archive or the trash.
 *
 * Archiving and trashing were one-way doors: both routes have existed
 * since the record layer was written and nothing in the app called either
 * of them, so a milestone put away was put away for good.
 *
 * @param one   The milestone.
 * @param state Which list it is in.
 * @param done  Called after it comes back.
 */
async function back(
	one: MilestoneRow,
	state: State,
	done: () => void
): Promise< void > {
	try {
		await api.post(
			`/milestones/${ one.uid }/${
				'archived' === state ? 'unarchive' : 'restore'
			}`
		);
		done();
		toast.success(
			sprintf(
				/* translators: %s: the milestone's name. */
				__( '%s is back.', 'cliezoo' ),
				one.name
			)
		);
	} catch ( error ) {
		toast.error( ( error as ApiError ).message );
	}
}

export interface MilestoneRow {
	uid: string;
	number?: string;
	name: string;
	description?: string;
	color?: string | null;
	icon?: string | null;
	due_date?: string | null;
	start_date?: string | null;
	closed_at?: string | null;
	project?: { uid: string; label: string } | null;
	client?: { uid: string; label: string } | null;
}

export default function MilestonesScreen() {
	const [ adding, setAdding ] = useCreating( true, false );
	const [ state, setState ] = useState< State >( 'active' );
	const [ finished, setFinished ] = useState( false );
	const canMake = can.toggle( getBoot().user, 'create_milestones' );

	const milestones = useList< MilestoneRow >(
		'/milestones',
		{
			sort: 'due_date',
			...( 'active' === state ? {} : { state } ),
			...( finished
				? {}
				: {
						filter: JSON.stringify( {
							field: 'closed_at',
							op: 'empty',
						} ),
					} ),
		},
		{ limit: 100 }
	);
	const rows = ( milestones.data?.pages ?? [] ).flatMap(
		( page ) => page.data
	);

	return (
		<>
			<PageHeader
				title={ __( 'Milestones', 'cliezoo' ) }
				actions={
					canMake && (
						<Button
							variant="primary"
							icon={ <Plus size={ 15 } aria-hidden="true" /> }
							onPress={ () => setAdding( true ) }
						>
							{ __( 'New milestone', 'cliezoo' ) }
						</Button>
					)
				}
			/>

			<div className="space-y-4 p-4">
				{ milestones.isPending && <Skeleton className="h-40" /> }
				{ milestones.isError && (
					<ErrorState
						error={ milestones.error }
						onRetry={ () => milestones.refetch() }
					/>
				) }

				<div className="flex flex-wrap items-center gap-2">
					{ STATES().map( ( one ) => (
						<Button
							key={ one.id }
							size="sm"
							variant={ state === one.id ? 'primary' : 'ghost' }
							onPress={ () => setState( one.id ) }
						>
							{ one.label }
						</Button>
					) ) }
					<Button
						size="sm"
						variant="ghost"
						className="ms-auto"
						onPress={ () => setFinished( ! finished ) }
					>
						{ finished
							? __( 'Hide what is finished', 'cliezoo' )
							: __( 'Show what is finished', 'cliezoo' ) }
					</Button>
				</div>

				{ milestones.isSuccess && ! rows.length && (
					<EmptyState
						title={ empty( state, finished ) }
						// The same offer every other empty list makes, so a new
						// workspace can see a milestone before making one.
						actions={
							'active' === state && canMake ? (
								<SampleDataOffer />
							) : undefined
						}
					>
						{ /*
						 * Advice for a button that is not there reads as a
						 * broken screen, so somebody who may not make a
						 * milestone is told that instead.
						 */ }
						{ 'active' === state && ! canMake
							? __(
									'A milestone is a date with work hanging off it. Your role does not include making one — ask somebody who can, and it will show up here.',
									'cliezoo'
								)
							: null }
						{ 'active' === state && canMake
							? __(
									'A milestone is a date with work hanging off it. Make one for a launch or a hand-over, put the tasks in it from any board, and it tells you how far through you are.',
									'cliezoo'
								)
							: null }
						{ 'active' !== state
							? __(
									'Nothing is here. Archiving or trashing a milestone puts it in one of these lists, and it can be brought back from either.',
									'cliezoo'
								)
							: null }
					</EmptyState>
				) }

				{ !! rows.length && (
					<ul className="divide-y divide-line overflow-hidden rounded-lg border border-line bg-raised">
						{ rows.map( ( one ) => {
							const left = daysLeft(
								one.due_date,
								one.closed_at
							);
							return (
								<li
									key={ one.uid }
									className="flex flex-wrap items-center gap-3 px-4 py-3 hover:bg-sunken"
								>
									<Link
										to="/milestones/$uid"
										params={ { uid: one.uid } }
										className="flex min-w-0 flex-1 flex-wrap items-center gap-3"
									>
										<RecordIcon
											name={ one.icon }
											color={ one.color }
											className="shrink-0"
										/>
										{ /* At least 12rem before the row wraps: on a phone the
										project and the date go below the name rather than
										squeezing it to a letter. */ }
										<span className="min-w-0 flex-1 basis-48 truncate text-sm font-medium text-fg">
											{ one.name }
										</span>
										{ !! one.project && (
											<span className="text-xs text-muted">
												{ one.project.label }
											</span>
										) }
										{ !! one.due_date && (
											<span className="text-xs text-muted">
												{ formatDate( one.due_date ) }
											</span>
										) }
										{ one.closed_at ? (
											<Badge tone="success">
												{ __( 'Finished', 'cliezoo' ) }
											</Badge>
										) : (
											!! one.due_date && (
												<Badge
													tone={
														null !== left &&
														left < 0
															? 'danger'
															: 'neutral'
													}
												>
													{ leftInWords( left ) }
												</Badge>
											)
										) }
									</Link>
									{ 'active' !== state && (
										<Button
											size="sm"
											variant="secondary"
											icon={
												<Undo2
													size={ 14 }
													aria-hidden="true"
												/>
											}
											onPress={ () =>
												back( one, state, () =>
													milestones.refetch()
												)
											}
										>
											{ __( 'Put it back', 'cliezoo' ) }
										</Button>
									) }
								</li>
							);
						} ) }
					</ul>
				) }

				{ milestones.hasNextPage && (
					<Button
						variant="ghost"
						isPending={ milestones.isFetchingNextPage }
						onPress={ () => milestones.fetchNextPage() }
					>
						{ __( 'Show more', 'cliezoo' ) }
					</Button>
				) }
			</div>

			<NewMilestone
				key={ adding ? 'open' : 'shut' }
				isOpen={ adding }
				onOpenChange={ setAdding }
				onMade={ () => milestones.refetch() }
			/>
		</>
	);
}

/**
 * Making one.
 *
 * @param root0              Props.
 * @param root0.isOpen       Whether the dialog is open.
 * @param root0.onOpenChange Opens and closes it.
 * @param root0.onMade       Called after one is made.
 */
function NewMilestone( {
	isOpen,
	onOpenChange,
	onMade,
}: {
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
									...( due ? { due_date: due } : {} ),
								} );
								onOpenChange( false );
								onMade();
								toast.success(
									sprintf(
										/* translators: %s: the milestone's name. */
										__( '%s is on the way.', 'cliezoo' ),
										name.trim()
									)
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
					description={ __(
						'Optional. Everything else can be filled in afterwards.',
						'cliezoo'
					) }
					value={ due }
					onChange={ setDue }
				/>
			</div>
		</Dialog>
	);
}
