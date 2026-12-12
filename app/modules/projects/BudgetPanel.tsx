/**
 * What a project has cost and earned — and, just as plainly, what nothing
 * is measuring yet.
 *
 * Every other tool's budget panel shows "Spent: 0.00" from the day the
 * project is created until the day it is finished, because nothing is wired
 * to fill it in. A zero is a claim. This panel makes a different one: it
 * shows the budget, and for anything no module has measured it says so and
 * points at what would measure it.
 */
import { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { BellRing } from 'lucide-react';
import {
	api,
	formatMoney,
	formatNumber,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Button,
	Checkbox,
	Dialog,
	IconButton,
	ProBadgeSlot,
	cx,
	toast,
} from '@cliezoo/ui';
import { RailPanel } from '../../packages/app/record/RecordScreen';
import { BurnDown } from './BurnDown';

/** The lines people actually draw on a budget. */
const THRESHOLDS = [ 50, 75, 90, 100 ];

export interface Finance {
	currency: string;
	budget: number;
	budget_hours: number;
	contract_value: number;
	cost: number | null;
	billable: number | null;
	invoiced: number | null;
	collected: number | null;
	hours: number | null;
	unbilled: number | null;
	remaining: number | null;
	used: number | null;
	profit: number | null;
	margin: number | null;
	measured: string[];
}

/**
 * The bar's colour, in the same bands as the health badge above it.
 * @param used
 */
function burn( used: number ): string {
	if ( used >= 100 ) {
		return 'bg-danger';
	}
	return used >= 85 ? 'bg-warning' : 'bg-success';
}

/**
 * One line of money: a label, and either a number or the reason there is
 * no number.
 *
 * @param root0
 * @param root0.label
 * @param root0.value
 * @param root0.currency
 * @param root0.missing
 */
function Line( {
	label,
	value,
	currency,
	missing,
}: {
	label: string;
	value: number | null;
	currency: string;
	missing: string;
} ) {
	return (
		<div className="flex items-baseline justify-between gap-3 py-1">
			<span className="text-xs text-subtle">{ label }</span>
			{ null === value ? (
				<span className="text-end text-xs text-subtle italic">
					{ missing }
				</span>
			) : (
				<span className="text-sm tabular-nums text-fg">
					{ formatMoney( value, currency ) }
				</span>
			) }
		</div>
	);
}

export function BudgetPanel( {
	uid,
	finance,
	alerts,
	canEdit,
}: {
	uid: string;
	finance?: Finance | null;
	/** Percentages of the budget this project says to tell people about. */
	alerts?: number[];
	canEdit: boolean;
} ) {
	const [ editing, setEditing ] = useState( false );

	// Somebody who may not see money is not shown an empty panel about it.
	if ( ! finance ) {
		return null;
	}

	const hasBudget = finance.budget > 0;

	return (
		<RailPanel
			title={ __( 'Money', 'cliezoo' ) }
			action={
				canEdit && hasBudget ? (
					<IconButton
						size="sm"
						label={ __( 'Tell me when it runs out', 'cliezoo' ) }
						icon={ <BellRing size={ 14 } aria-hidden="true" /> }
						onPress={ () => setEditing( true ) }
					/>
				) : null
			}
		>
			{ ! hasBudget && (
				<p className="text-muted">
					{ __(
						'No budget has been agreed on this project yet.',
						'cliezoo'
					) }
				</p>
			) }

			{ hasBudget && (
				<>
					<p className="flex items-baseline gap-2">
						<span className="text-2xl font-semibold tabular-nums text-fg">
							{ formatMoney( finance.budget, finance.currency ) }
						</span>
						<span className="text-xs text-muted">
							{ __( 'budget', 'cliezoo' ) }
						</span>
					</p>
					{ null === finance.used ? (
						<p className="mt-2 text-xs text-subtle">
							{ __(
								'How much of it has gone is not being measured yet. Logging time against this project is what starts measuring it.',
								'cliezoo'
							) }
						</p>
					) : (
						<>
							<div
								className="mt-3 h-1.5 overflow-hidden rounded-full bg-sunken"
								role="presentation"
							>
								<div
									className={ cx(
										'h-full rounded-full',
										burn( finance.used )
									) }
									style={ {
										width: `${ Math.min(
											100,
											finance.used
										) }%`,
									} }
								/>
							</div>
							<p className="mt-1 text-xs text-muted">
								{ sprintf(
									/* translators: %d: percentage of the budget used. */
									__( '%d%% used', 'cliezoo' ),
									finance.used
								) }
							</p>
						</>
					) }
				</>
			) }

			<div className="mt-3 divide-y divide-line border-t border-line pt-1">
				<Line
					label={ __( 'Cost so far', 'cliezoo' ) }
					value={ finance.cost }
					currency={ finance.currency }
					missing={ __( 'no time or expenses yet', 'cliezoo' ) }
				/>
				<Line
					label={ __( 'Worth billing', 'cliezoo' ) }
					value={ finance.billable }
					currency={ finance.currency }
					missing={ __( 'not measured yet', 'cliezoo' ) }
				/>
				<Line
					label={ __( 'Invoiced', 'cliezoo' ) }
					value={ finance.invoiced }
					currency={ finance.currency }
					missing={ __( 'no invoices yet', 'cliezoo' ) }
				/>
				<Line
					label={ __( 'Paid', 'cliezoo' ) }
					value={ finance.collected }
					currency={ finance.currency }
					missing={ __( 'no payments yet', 'cliezoo' ) }
				/>
				{ /* Profit and margin are worked out by Cliezoo Pro, from what
				     the hours cost as well as the expenses: shown only when
				     something has worked them out, never as a guessed zero. */ }
				{ typeof finance.profit === 'number' && (
					<Line
						label={ __( 'Profit', 'cliezoo' ) }
						value={ finance.profit }
						currency={ finance.currency }
						missing=""
					/>
				) }
				{ typeof finance.margin === 'number' && (
					<div className="flex items-baseline justify-between gap-3 py-1">
						<span className="text-xs text-subtle">
							{ __( 'Margin', 'cliezoo' ) }
						</span>
						<span className="text-sm tabular-nums text-fg">
							{ sprintf(
								/* translators: %s: a share, e.g. 42. */
								__( '%s%%', 'cliezoo' ),
								formatNumber( finance.margin )
							) }
						</span>
					</div>
				) }
				{ /* Worked out on the server and never shown: what is worth
				     billing and has not been, and what is left to spend. */ }
				<Line
					label={ __( 'Not billed yet', 'cliezoo' ) }
					value={ finance.unbilled }
					currency={ finance.currency }
					missing={ __( 'not measured yet', 'cliezoo' ) }
				/>
				{ finance.budget > 0 && (
					<Line
						label={ __( 'Left to spend', 'cliezoo' ) }
						value={ finance.remaining }
						currency={ finance.currency }
						missing={ __( 'no costs yet', 'cliezoo' ) }
					/>
				) }
				{ finance.contract_value > 0 && (
					<Line
						label={ __( 'Contract value', 'cliezoo' ) }
						value={ finance.contract_value }
						currency={ finance.currency }
						missing=""
					/>
				) }
			</div>

			{ finance.budget_hours > 0 && (
				<p className="mt-3 text-xs text-muted">
					{ null === finance.hours
						? sprintf(
								/* translators: %s: the agreed number of hours. */
								__(
									'%s hours were agreed. Nothing is counting them yet.',
									'cliezoo'
								),
								formatNumber( finance.budget_hours, 2 )
							)
						: sprintf(
								/* translators: 1: hours logged, 2: hours agreed. */
								__( '%1$s of %2$s hours', 'cliezoo' ),
								formatNumber( finance.hours, 2 ),
								formatNumber( finance.budget_hours, 2 )
							) }
				</p>
			) }

			<BurnDown uid={ uid } />

			{ 0 === finance.measured.length && (
				<p className="mt-3 text-xs text-subtle">
					{ __(
						'Nothing on this project is being measured yet, so none of these are zero — they are simply unknown.',
						'cliezoo'
					) }
				</p>
			) }

			{ !! alerts?.length && (
				<p className="mt-3 text-xs text-muted">
					{ sprintf(
						/* translators: %s: a list of percentages, e.g. "50%, 90%". */
						__( 'You will be told at %s.', 'cliezoo' ),
						alerts
							.slice()
							.sort( ( a, b ) => a - b )
							.map( ( percent ) => `${ percent }%` )
							.join( ', ' )
					) }
				</p>
			) }

			{ canEdit && (
				<AlertsDialog
					uid={ uid }
					alerts={ alerts ?? [] }
					isOpen={ editing }
					onOpenChange={ setEditing }
				/>
			) }
			<ProBadgeSlot id="project.budget" />
		</RailPanel>
	);
}

/**
 * The lines on a budget somebody wants to hear about.
 *
 * Nothing measures spend until a module that can is switched on, so this
 * says so rather than letting the choice look like it does nothing.
 *
 * @param root0
 * @param root0.uid
 * @param root0.alerts
 * @param root0.isOpen
 * @param root0.onOpenChange
 */
function AlertsDialog( {
	uid,
	alerts,
	isOpen,
	onOpenChange,
}: {
	uid: string;
	alerts: number[];
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
} ) {
	const queries = useQueryClient();
	const [ chosen, setChosen ] = useState< number[] >( alerts );
	const [ busy, setBusy ] = useState( false );

	// The project arrives after this is mounted, so opening it starts from
	// what is actually saved.
	useEffect( () => {
		if ( isOpen ) {
			setChosen( alerts );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ isOpen, alerts.join( ',' ) ] );

	const save = async () => {
		if ( busy ) {
			return;
		}
		setBusy( true );
		try {
			await api.patch( `/projects/${ uid }`, {
				budget_alerts: chosen.slice().sort( ( a, b ) => a - b ),
			} );
			await queries.invalidateQueries( {
				queryKey: [ 'projects', uid ],
			} );
			toast.success( __( 'Saved.', 'cliezoo' ) );
			onOpenChange( false );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="sm"
			title={ __( 'Tell me when the budget runs out', 'cliezoo' ) }
			description={ __(
				'Everybody on the project is told once, the night the budget passes a line. Nothing is measuring what has been spent yet, so nothing will be sent until something is.',
				'cliezoo'
			) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						onPress={ save }
					>
						{ __( 'Save', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<fieldset className="space-y-2">
				<legend className="sr-only">
					{ __( 'Percentages of the budget', 'cliezoo' ) }
				</legend>
				{ THRESHOLDS.map( ( percent ) => (
					<Checkbox
						key={ percent }
						isSelected={ chosen.includes( percent ) }
						onChange={ ( selected: boolean ) =>
							setChosen( ( current ) =>
								selected
									? [ ...current, percent ]
									: current.filter(
											( one ) => one !== percent
										)
							)
						}
					>
						{ sprintf(
							/* translators: %d: a percentage of the budget. */
							__( '%d%% of the budget', 'cliezoo' ),
							percent
						) }
					</Checkbox>
				) ) }
			</fieldset>
		</Dialog>
	);
}
