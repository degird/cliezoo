/**
 * Time: what has been worked, and what it is worth.
 *
 * The cards answer the four questions a studio actually asks — how much
 * today, how much this week, how much of it is billable, and how much has
 * been earned and not yet asked for. That last one is the number neither
 * competitor shows, and it is usually the largest.
 */
import { Suspense, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Plus, Timer } from 'lucide-react';
import {
	api,
	can,
	formatMoney,
	formatNumber,
	getBoot,
	useQuery,
} from '@cliezoo/data';
import { Button, Dialog, EmptyState, ErrorState, Skeleton } from '@cliezoo/ui';
import EntityList from '../../packages/app/list/EntityList';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { PageHeader } from '../../shell/Page';
import { Slot } from '../../packages/app/slot';
import { Estimates } from './Estimates';
import { CappedTimers } from './CappedTimers';
import { HoursChart } from './HoursChart';
import { hours } from './hours';

//  is a finance field: somebody who may not see what an hour is
// worth is sent the minutes without it.
type Money = { minutes: number; amount?: number };

type Cards = {
	today: Money;
	week: Money;
	month: Money;
	billable: number;
	unbilled: Money;
	currency: string;
	mixed: boolean;
};

/**
 * One number, and what it is.
 *
 * @param root0       Props.
 * @param root0.label What it is.
 * @param root0.value The number.
 * @param root0.note  Anything under it.
 */
function Card( {
	label,
	value,
	note,
}: {
	label: string;
	value: string;
	note?: string;
} ) {
	return (
		<div className="rounded-lg border border-line bg-raised p-4">
			<p className="text-sm text-muted">{ label }</p>
			<p className="mt-1 text-2xl font-semibold tabular-nums text-fg">
				{ value }
			</p>
			{ !! note && <p className="text-xs text-muted">{ note }</p> }
		</div>
	);
}

const NEW_ENTRY = ( forOthers: boolean ) => [
	{
		fields: [ 'title', 'spent_on', 'minutes', 'billable' ],
	},
	// Or a start and an end, which say the duration themselves (D-0006).
	{
		title: __( 'Or when it started and stopped', 'cliezoo' ),
		fields: [ 'started_at', 'ended_at' ],
	},
	{
		title: __( 'What it was for', 'cliezoo' ),
		fields: [ 'client', 'project', 'task', 'service' ],
	},
	// Logging on somebody else's behalf is a permission, and until now it
	// had no field: a manager covering for a colleague who is off had to
	// ask the colleague to log it themselves. Shown only to whoever may,
	// because a field with one possible answer is a field in the way.
	...( forOthers
		? [
				{
					title: __( 'Whose time it is', 'cliezoo' ),
					fields: [ 'member' ],
				},
			]
		: [] ),
	{
		title: __( 'Anything else', 'cliezoo' ),
		fields: [ 'description', 'tags' ],
	},
];

export default function TimeScreen() {
	const [ adding, setAdding ] = useState( false );
	const forOthers = can.toggle( getBoot().user, 'time_log_others' );
	// A client reads their own hours here — approved, billable ones, which
	// is what the server gives them. Everything else on this screen is
	// about how a studio's week went, which is not theirs to read.
	const staff = 'client' !== getBoot().user?.kind;

	const cards = useQuery< Cards >( {
		queryKey: [ 'time', 'summary' ],
		queryFn: async () => ( await api.get< Cards >( '/time/summary' ) ).data,
		enabled: staff,
	} );

	const it = cards.data;

	return (
		<>
			<PageHeader
				title={ __( 'Time', 'cliezoo' ) }
				actions={
					staff ? (
						<>
							<Slot name="timer.menu" variant="chip" />
							<Slot name="time.toolbar" variant="chip" />
							<Button
								variant="primary"
								icon={ <Plus size={ 16 } aria-hidden="true" /> }
								onPress={ () => setAdding( true ) }
							>
								{ __( 'Log time', 'cliezoo' ) }
							</Button>
						</>
					) : undefined
				}
			/>

			{ staff && <CappedTimers /> }

			{ staff && (
				<section
					aria-label={ __( 'What the hours add up to', 'cliezoo' ) }
					className="grid gap-3 p-4 sm:grid-cols-2 lg:grid-cols-4"
				>
					{ cards.isPending && <Skeleton className="h-24" /> }
					{ cards.isError && (
						<div className="sm:col-span-2 lg:col-span-4">
							<ErrorState
								error={ cards.error }
								onRetry={ () => cards.refetch() }
							/>
						</div>
					) }
					{ !! it && (
						<>
							<Card
								label={ __( 'Today', 'cliezoo' ) }
								value={ hours( it.today.minutes ) }
							/>
							<Card
								label={ __( 'This week', 'cliezoo' ) }
								value={ hours( it.week.minutes ) }
								note={ __( 'since the week began', 'cliezoo' ) }
							/>
							<Card
								label={ __( 'Billable', 'cliezoo' ) }
								value={ sprintf(
									/* translators: %s: a share, e.g. 62. */
									__( '%s%%', 'cliezoo' ),
									formatNumber( it.billable )
								) }
								note={ __( 'of the time logged', 'cliezoo' ) }
							/>
							{ /* Only where there is money to show it in: the
						   amount is a finance field, and the currency is the
						   entries' own rather than the workspace's. */ }
							<Card
								label={ __(
									'Worked, not yet billed',
									'cliezoo'
								) }
								value={
									'number' === typeof it.unbilled.amount &&
									! it.mixed
										? formatMoney(
												it.unbilled.amount,
												it.currency
											)
										: hours( it.unbilled.minutes )
								}
								note={
									'number' === typeof it.unbilled.amount &&
									! it.mixed
										? hours( it.unbilled.minutes )
										: undefined
								}
							/>
						</>
					) }
				</section>
			) }

			{ staff && (
				<div className="grid gap-4 px-4 lg:grid-cols-2">
					<HoursChart />
					<Estimates />
				</div>
			) }

			<Suspense fallback={ <Skeleton className="m-4 h-64" /> }>
				<EntityList
					entity="time_entries"
					label={ __( 'Time entries', 'cliezoo' ) }
					columns={ [
						'spent_on',
						'member',
						'client',
						'project',
						'task',
						'title',
						'minutes',
						'billable',
						'amount',
						'status',
					] }
					render={ {
						minutes: ( row ) => (
							<span className="tabular-nums">
								{ hours( Number( row.minutes ) || 0 ) }
							</span>
						),
					} }
					empty={
						<EmptyState
							icon={ <Timer size={ 22 } aria-hidden="true" /> }
							title={ __( 'No time yet', 'cliezoo' ) }
							// A client reads hours here; logging them is the
							// studio's, and the button only led to a refusal.
							actions={
								staff ? (
									<Button
										variant="primary"
										onPress={ () => setAdding( true ) }
									>
										{ __( 'Log some time', 'cliezoo' ) }
									</Button>
								) : undefined
							}
						>
							{ staff
								? __(
										'Start a timer from the top bar, or write down time you have already spent. Either way it ends up here, and can go straight onto an invoice.',
										'cliezoo'
									)
								: __(
										'Hours the studio has spent on your work show here once they are approved.',
										'cliezoo'
									) }
						</EmptyState>
					}
				/>
			</Suspense>

			<Dialog
				isOpen={ adding }
				onOpenChange={ ( open: boolean ) =>
					! open && setAdding( false )
				}
				title={ __( 'Log time', 'cliezoo' ) }
			>
				<RecordForm
					entity="time_entries"
					sections={ NEW_ENTRY( forOthers ) }
					submitLabel={ __( 'Save it', 'cliezoo' ) }
					onCancel={ () => setAdding( false ) }
					onSaved={ () => setAdding( false ) }
				/>
			</Dialog>
		</>
	);
}
