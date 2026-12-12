/**
 * Deals: the board, the table, and what has not moved.
 *
 * The board is the default because a pipeline is a shape rather than a list —
 * but the table is one press away, because "every deal closing this quarter,
 * sorted by value" is a question a board cannot answer.
 */
import { Suspense, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { KanbanSquare, Plus, Table2, TrendingUp } from 'lucide-react';
import { api, useQuery } from '@cliezoo/data';
import {
	Alert,
	Button,
	Dialog,
	EmptyState,
	Select,
	Skeleton,
} from '@cliezoo/ui';
import EntityList from '../../packages/app/list/EntityList';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { PageHeader } from '../../shell/Page';
import { Slot } from '../../packages/app/slot';
import { RouterLink } from '../../packages/app';
import { useCreating } from '../../packages/app/useAskedToCreate';
import { DealBoard } from './DealBoard';
import { useDealRowActions } from './DealRowActions';

type Stale = {
	deals: Array< {
		uid: string;
		name: string;
		stage: string;
		days: number;
		after: number;
	} >;
};

/** What starting one asks for: who, what, how much, and when. */
const NEW_DEAL = () => [
	{
		fields: [ 'name', 'client', 'contact', 'value', 'currency' ],
	},
	{
		title: __( 'Where it is', 'cliezoo' ),
		fields: [ 'pipeline', 'stage', 'expected_close', 'type', 'source' ],
	},
	{
		title: __( 'Anything else', 'cliezoo' ),
		fields: [ 'owner', 'priority', 'next_step', 'next_step_on' ],
	},
	{
		title: __( 'What it is', 'cliezoo' ),
		fields: [ 'description' ],
		wide: true,
	},
];

export default function DealsScreen() {
	const [ adding, setAdding ] = useCreating( true, false );
	const [ how, setHow ] = useState< 'board' | 'table' >( 'board' );
	// Which pipeline the board shows; offered only when there is a choice.
	const [ pipeline, setPipeline ] = useState( '' );
	const pipelines = useQuery( {
		queryKey: [ 'pipelines', 'switcher' ],
		queryFn: async () =>
			(
				await api.get<
					Array< { uid: string; name: string; is_default?: boolean } >
				>( '/pipelines', { sort: 'position', limit: 100 } )
			).data,
	} );

	// The deals nobody has moved. Per stage rather than one number for the
	// whole pipeline, because a week in "waiting to hear" is normal and a
	// week in "about to sign" is not.
	const stale = useQuery< Stale >( {
		queryKey: [ 'deals', 'stale' ],
		queryFn: async () => ( await api.get< Stale >( '/deals/stale' ) ).data,
	} );
	const waiting = stale.data?.deals ?? [];
	const row = useDealRowActions();

	return (
		<>
			{ row.dialogs }
			<PageHeader
				title={ __( 'Deals', 'cliezoo' ) }
				actions={
					<>
						<Slot name="deals.toolbar" variant="chip" />
						<Slot name="deals.views" variant="chip" />
						<Button
							variant={ 'board' === how ? 'secondary' : 'ghost' }
							icon={
								'board' === how ? (
									<Table2 size={ 15 } aria-hidden="true" />
								) : (
									<KanbanSquare
										size={ 15 }
										aria-hidden="true"
									/>
								)
							}
							onPress={ () =>
								setHow( 'board' === how ? 'table' : 'board' )
							}
						>
							{ 'board' === how
								? __( 'As a table', 'cliezoo' )
								: __( 'As a board', 'cliezoo' ) }
						</Button>
						<Button
							variant="primary"
							icon={ <Plus size={ 16 } aria-hidden="true" /> }
							onPress={ () => setAdding( true ) }
						>
							{ __( 'New deal', 'cliezoo' ) }
						</Button>
					</>
				}
			/>

			{ !! waiting.length && (
				<div className="px-4 pt-4">
					<Alert
						tone="warning"
						role="status"
						title={ sprintf(
							/* translators: %d: how many deals have not moved. */
							_n(
								'%d deal has not moved',
								'%d deals have not moved',
								waiting.length,
								'cliezoo'
							),
							waiting.length
						) }
					>
						<ul className="flex flex-wrap gap-x-3 gap-y-1">
							{ waiting.slice( 0, 8 ).map( ( one ) => (
								<li key={ one.uid }>
									<RouterLink
										to={ `/deals/${ one.uid }` }
										className="text-accent-fg hover:underline"
									>
										{ one.name }
									</RouterLink>{ ' ' }
									<span className="text-xs text-muted">
										{ sprintf(
											/* translators: 1: a stage name. 2: a number of days. */
											__( '%1$s, %2$d days', 'cliezoo' ),
											one.stage,
											one.days
										) }
									</span>
								</li>
							) ) }
						</ul>
					</Alert>
				</div>
			) }

			{ 'board' === how && ( pipelines.data?.length ?? 0 ) > 1 && (
				<div className="max-w-xs px-4 pt-3">
					<Select
						label={ __( 'Pipeline', 'cliezoo' ) }
						items={ ( pipelines.data ?? [] ).map( ( one ) => ( {
							id: one.uid,
							label: one.name,
						} ) ) }
						selectedKey={
							pipeline ||
							pipelines.data?.find( ( one ) => one.is_default )
								?.uid ||
							null
						}
						onSelectionChange={ ( key: unknown ) =>
							setPipeline( String( key ?? '' ) )
						}
					/>
				</div>
			) }
			{ 'board' === how && (
				<DealBoard pipeline={ pipeline || undefined } />
			) }

			{ 'table' === how && (
				<Suspense fallback={ <Skeleton className="m-4 h-64" /> }>
					<EntityList
						entity="deals"
						label={ __( 'Deals', 'cliezoo' ) }
						columns={ [
							'number',
							'name',
							'client',
							'stage',
							'status',
							'value',
							'probability',
							'expected_value',
							'expected_close',
							'owner',
						] }
						rowHref={ ( one: { uid: string } ) =>
							`/deals/${ one.uid }`
						}
						rowExtras={ row.extras }
						empty={
							<EmptyState
								icon={
									<TrendingUp
										size={ 22 }
										aria-hidden="true"
									/>
								}
								title={ __( 'No deals yet', 'cliezoo' ) }
								actions={
									<Button
										variant="primary"
										onPress={ () => setAdding( true ) }
									>
										{ __( 'Write one down', 'cliezoo' ) }
									</Button>
								}
							>
								{ __(
									'A deal is a piece of work you are trying to win. It lands in the first stage of your pipeline and takes that stage’s chances of closing.',
									'cliezoo'
								) }
							</EmptyState>
						}
					/>
				</Suspense>
			) }

			<Dialog
				isOpen={ adding }
				onOpenChange={ ( open: boolean ) =>
					! open && setAdding( false )
				}
				size="lg"
				title={ __( 'New deal', 'cliezoo' ) }
			>
				<RecordForm
					entity="deals"
					sections={ NEW_DEAL() }
					rich={ [ 'description' ] }
					submitLabel={ __( 'Write it down', 'cliezoo' ) }
					onCancel={ () => setAdding( false ) }
					onSaved={ () => setAdding( false ) }
				/>
			</Dialog>
		</>
	);
}
