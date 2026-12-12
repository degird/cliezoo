/**
 * Putting tracked hours on an invoice.
 *
 * The one place a studio most often loses money is here: hours tracked in
 * one screen and typed into another. So the dialog says what is waiting
 * before anything is added — how many hours and what they come to — and
 * then the same act that makes the lines marks the time as billed. There
 * is no step where a number has to be carried across by hand.
 *
 * Every entry is listed and every entry can be unticked, because "bill all
 * the unbilled time" is the common case and not the only one: an hour spent
 * on something the studio decided to absorb, or work that belongs on next
 * month's invoice, is unticked here rather than billed and then credited.
 */
import { useEffect, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	api,
	formatDate,
	formatMoney,
	formatNumber,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Alert,
	Button,
	Checkbox,
	Dialog,
	ErrorState,
	Select,
	Skeleton,
	TextField,
	toast,
} from '@cliezoo/ui';

type Entry = {
	uid: string;
	spent_on?: string;
	minutes?: number;
	title?: string;
	currency?: string;
	task?: { label?: string } | null;
	member?: { label?: string } | null;
	amount?: { amount: number; currency: string } | null;
};

type Waiting = {
	minutes: number;
	amount?: number;
	currency: string;
	mixed: boolean;
	entries: Entry[];
};

const GROUPS = () => [
	{
		id: 'task',
		label: __( 'One line per task', 'cliezoo' ),
		description: __( 'What most clients want to see.', 'cliezoo' ),
	},
	{ id: 'member', label: __( 'One line per person', 'cliezoo' ) },
	{ id: 'service', label: __( 'One line per service', 'cliezoo' ) },
	{
		id: 'date',
		label: __( 'One line per day', 'cliezoo' ),
		description: __(
			'For a client whose finance department asks.',
			'cliezoo'
		),
	},
	{ id: 'one', label: __( 'One line for all of it', 'cliezoo' ) },
];

/**
 * What one entry is called in the list.
 *
 * @param entry The entry.
 */
function labelOf( entry: Entry ): string {
	return (
		entry.task?.label ||
		entry.title ||
		entry.member?.label ||
		__( 'Time', 'cliezoo' )
	);
}

/**
 * The dialog.
 *
 * @param root0          Props.
 * @param root0.invoice  The invoice's uid.
 * @param root0.client   The client's uid, to narrow what is offered.
 * @param root0.currency The invoice's currency, which time has to match.
 * @param root0.isOpen   Whether it is showing.
 * @param root0.onClose  Called when it should close.
 * @param root0.onAdded  Called after lines were made.
 */
export function AddUnbilledTime( {
	invoice,
	client,
	currency: billIn,
	isOpen,
	onClose,
	onAdded,
}: {
	invoice: string;
	client?: string;
	currency?: string;
	isOpen: boolean;
	onClose: () => void;
	onAdded: () => void;
} ) {
	const [ group, setGroup ] = useState( 'task' );
	const queries = useQueryClient();
	const [ busy, setBusy ] = useState( false );
	// The ones somebody has taken off, rather than the ones left on: an
	// entry that arrives while the dialog is open should start ticked, the
	// way it would have been had it arrived a second earlier.
	const [ dropped, setDropped ] = useState< string[] >( [] );

	// Narrowed by project, person and dates (D-0018): the server took all
	// three, and the dialog offered none.
	const [ project, setProject ] = useState( '' );
	const [ person, setPerson ] = useState( '' );
	const [ from, setFrom ] = useState( '' );
	const [ to, setTo ] = useState( '' );
	const projects = useQuery( {
		queryKey: [ 'projects', 'of', client ?? '' ],
		enabled: isOpen && !! client,
		staleTime: 60_000,
		queryFn: async () =>
			(
				await api.get< Array< { uid: string; name: string } > >(
					'/projects',
					{
						limit: 200,
						filter: JSON.stringify( {
							and: [
								{ field: 'client', op: 'eq', value: client },
							],
						} ),
					}
				)
			).data,
	} );
	const people = useQuery( {
		queryKey: [ 'members', 'list', { picker: true } ],
		enabled: isOpen,
		staleTime: 60_000,
		queryFn: async () =>
			(
				await api.get< Array< { uid: string; name: string } > >(
					'/members',
					{ limit: 200 }
				)
			).data,
	} );
	const narrowed = {
		...( client ? { client } : {} ),
		...( project ? { project } : {} ),
		...( person ? { member: person } : {} ),
		...( from ? { from } : {} ),
		...( to ? { to } : {} ),
	};
	const waiting = useQuery< Waiting >( {
		queryKey: [ 'time', 'unbilled', narrowed ],
		queryFn: async () =>
			( await api.get< Waiting >( '/time/unbilled', narrowed ) ).data,
		enabled: isOpen,
	} );

	// Opened again is asked again: last time's ticks were about last time's
	// list.
	useEffect( () => {
		if ( isOpen ) {
			setDropped( [] );
		}
	}, [ isOpen ] );

	const entries = waiting.data?.entries ?? [];

	// Money in one currency does not go on a bill in another. Shown and
	// disabled rather than hidden, because time that cannot be billed here
	// is still time somebody is looking for.
	const fits = ( entry: Entry ) =>
		! billIn || ! entry.currency || entry.currency === billIn;

	const chosen = entries.filter(
		( entry ) => fits( entry ) && ! dropped.includes( entry.uid )
	);

	const minutes = chosen.reduce(
		( sum, entry ) => sum + ( entry.minutes ?? 0 ),
		0
	);
	// Absent for somebody who may not see what an hour is worth, and so
	// never added up out of nothing.
	const worth = chosen.every(
		( entry ) => 'number' === typeof entry.amount?.amount
	)
		? chosen.reduce(
				( sum, entry ) => sum + ( entry.amount?.amount ?? 0 ),
				0
			)
		: null;
	const money = billIn || waiting.data?.currency || '';
	const offered = entries.filter( fits ).length;

	const toggle = ( uid: string, on: boolean ) =>
		setDropped( ( was ) =>
			on ? was.filter( ( one ) => one !== uid ) : [ ...was, uid ]
		);

	const add = async () => {
		setBusy( true );
		try {
			const { data } = await api.post< { lines: number } >(
				`/invoices/${ invoice }/add-unbilled-time`,
				{ group, client, entries: chosen.map( ( one ) => one.uid ) }
			);
			toast.success(
				sprintf(
					/* translators: %d: a number of invoice lines. */
					_n(
						'Added as %d line.',
						'Added as %d lines.',
						data.lines,
						'cliezoo'
					),
					data.lines
				)
			);
			// What was waiting is now billed. Without this the dialog is
			// served the same list from cache for another half minute and
			// says "Added as 0 lines." the second time.
			queries.invalidateQueries( { queryKey: [ 'time', 'unbilled' ] } );
			onAdded();
			onClose();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ ( open: boolean ) => ! open && onClose() }
			title={ __( 'Add unbilled time', 'cliezoo' ) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isDisabled={ busy || chosen.length <= 0 }
						onPress={ add }
					>
						{ __( 'Add it', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="flex flex-col gap-3">
				<div className="grid gap-2 sm:grid-cols-2">
					{ !! client && (
						<Select
							label={ __( 'Project', 'cliezoo' ) }
							items={ [
								{
									id: '',
									label: __( 'Every project', 'cliezoo' ),
								},
								...( projects.data ?? [] ).map( ( one ) => ( {
									id: one.uid,
									label: one.name,
								} ) ),
							] }
							selectedKey={ project }
							onSelectionChange={ ( key ) =>
								setProject( String( key ) )
							}
						/>
					) }
					<Select
						label={ __( 'Whose time', 'cliezoo' ) }
						items={ [
							{ id: '', label: __( 'Anybody’s', 'cliezoo' ) },
							...( people.data ?? [] ).map( ( one ) => ( {
								id: one.uid,
								label: one.name,
							} ) ),
						] }
						selectedKey={ person }
						onSelectionChange={ ( key ) =>
							setPerson( String( key ) )
						}
					/>
					<TextField
						label={ __( 'From', 'cliezoo' ) }
						type="date"
						value={ from }
						onChange={ setFrom }
					/>
					<TextField
						label={ __( 'To', 'cliezoo' ) }
						type="date"
						value={ to }
						onChange={ setTo }
					/>
				</div>
				{ waiting.isPending && <Skeleton className="h-12" /> }
				{ waiting.isError && (
					<ErrorState
						error={ waiting.error }
						onRetry={ () => waiting.refetch() }
					/>
				) }

				{ ! waiting.isPending &&
					! waiting.isError &&
					entries.length <= 0 && (
						<p className="text-sm text-muted">
							{ __(
								'There is no tracked time waiting to be billed for this client.',
								'cliezoo'
							) }
						</p>
					) }

				{ entries.length > 0 && (
					<>
						<Alert tone="info" role="status">
							{ 'number' === typeof worth
								? sprintf(
										/* translators: 1: hours, e.g. 41.5. 2: an amount of money. */
										_n(
											'%1$s hour to bill, worth %2$s.',
											'%1$s hours to bill, worth %2$s.',
											Math.round( minutes / 60 ),
											'cliezoo'
										),
										formatNumber( minutes / 60, 2 ),
										formatMoney( worth, money )
									)
								: sprintf(
										/* translators: %s: hours, e.g. 41.5. */
										_n(
											'%s hour to bill.',
											'%s hours to bill.',
											Math.round( minutes / 60 ),
											'cliezoo'
										),
										formatNumber( minutes / 60, 2 )
									) }
						</Alert>
						{ !! waiting.data?.mixed && (
							<Alert tone="warning">
								{ __(
									'Some of that time is in a different currency, and only time in this invoice’s currency can go on it.',
									'cliezoo'
								) }
							</Alert>
						) }

						<fieldset className="flex flex-col gap-1">
							<legend className="mb-1 flex w-full items-baseline justify-between gap-2 text-sm font-medium text-fg">
								<span>{ __( 'What to bill', 'cliezoo' ) }</span>
								<span className="text-xs font-normal text-muted">
									{ sprintf(
										/* translators: 1: how many entries are ticked. 2: how many can be. */
										__( '%1$d of %2$d', 'cliezoo' ),
										chosen.length,
										offered
									) }
								</span>
							</legend>
							<Checkbox
								isSelected={
									offered > 0 && chosen.length === offered
								}
								isIndeterminate={
									chosen.length > 0 && chosen.length < offered
								}
								onChange={ ( on: boolean ) =>
									setDropped(
										on
											? []
											: entries.map( ( one ) => one.uid )
									)
								}
							>
								{ __( 'Everything waiting', 'cliezoo' ) }
							</Checkbox>
							<ul className="max-h-56 overflow-y-auto rounded border border-line">
								{ entries.map( ( entry ) => (
									<li
										key={ entry.uid }
										className="border-b border-line px-2 py-1.5 last:border-b-0"
									>
										<Checkbox
											isSelected={
												fits( entry ) &&
												! dropped.includes( entry.uid )
											}
											isDisabled={ ! fits( entry ) }
											onChange={ ( on: boolean ) =>
												toggle( entry.uid, on )
											}
										>
											<span className="flex flex-1 flex-wrap items-baseline gap-x-2 gap-y-0.5">
												<span className="text-xs tabular-nums text-muted">
													{ entry.spent_on
														? formatDate(
																entry.spent_on
															)
														: '' }
												</span>
												<span className="flex-1">
													{ labelOf( entry ) }
												</span>
												{ !! entry.member?.label && (
													<span className="text-xs text-muted">
														{ entry.member.label }
													</span>
												) }
												<span className="tabular-nums">
													{ formatNumber(
														( entry.minutes ?? 0 ) /
															60,
														2
													) }
												</span>
												{ 'number' ===
													typeof entry.amount
														?.amount && (
													<span className="tabular-nums text-muted">
														{ formatMoney(
															entry.amount.amount,
															entry.amount
																.currency
														) }
													</span>
												) }
												{ ! fits( entry ) && (
													<span className="text-xs text-warning-fg">
														{ __(
															'Another currency',
															'cliezoo'
														) }
													</span>
												) }
											</span>
										</Checkbox>
									</li>
								) ) }
							</ul>
						</fieldset>

						<Select
							label={ __( 'How to list it', 'cliezoo' ) }
							description={ __(
								'Time at different rates always gets its own line, whichever you choose.',
								'cliezoo'
							) }
							selectedKey={ group }
							onSelectionChange={ ( key ) =>
								setGroup( String( key ) )
							}
							items={ GROUPS() }
						/>
					</>
				) }
			</div>
		</Dialog>
	);
}
