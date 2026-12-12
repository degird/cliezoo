/**
 * Reports: thirteen questions, answered the same way.
 *
 * Every report has the same shape — columns, rows, totals — so this one
 * screen draws all of them, and an add-on that writes a new report gets
 * the screen, the date range and the CSV without asking for any of them.
 *
 * The totals are the server's, added up from the rows it sent. A total
 * that disagrees with the column above it is worse than no total.
 */
import { Suspense, useState } from 'react';
import { useNavigate, useParams } from '@tanstack/react-router';
import { __, sprintf } from '@wordpress/i18n';
import { Download } from 'lucide-react';
import {
	api,
	formatDate,
	formatMoney,
	formatNumber,
	useQuery,
	type ApiError,
} from '@cliezoo/data';
import {
	Button,
	EmptyState,
	ErrorState,
	Menu,
	MenuItem,
	MenuTrigger,
	Select,
	Skeleton,
	toast,
} from '@cliezoo/ui';
import { PageHeader } from '../../shell/Page';
import { Slot } from '../../packages/app/slot';
import { recordPath } from '../../packages/app/registry';
import { hours } from '../time/hours';
import { ReportChart } from './ReportChart';

type Column = { key: string; label: string; type: string };

/**
 * Where a row leads: the list of records whose field is the row's uid, or
 * (record) the record the row is.
 */
type Drill = { entity: string; field?: string; record?: boolean };

type Summary = {
	key: string;
	group: string;
	label: string;
	about: string;
	money: boolean;
	// The ways it can be grouped, and where a row leads. Both come from the
	// report rather than being guessed at here: only the report knows which
	// groupings its query can do, and whether a row is a thing or a total.
	groups?: Record< string, string >;
	drill?: Drill & { by?: Record< string, Drill > };
	/** False for a report of how things stand now, whatever the range. */
	ranged?: boolean;
};

type Answer = {
	key: string;
	label: string;
	columns: Column[];
	rows: Array< Record< string, unknown > >;
	totals?: Record< string, number >;
	before?: Record< string, number >;
	/** Set when the rows were cut: how many are here, of how many. */
	shown?: number;
	found?: number;
	range: { from: string; to: string; label: string };
	currency: string;
	/** Every currency the workspace has money in, its own first. */
	currencies?: string[];
};

const RANGES = () => [
	{ id: 'this_month', label: __( 'This month', 'cliezoo' ) },
	{ id: 'last_month', label: __( 'Last month', 'cliezoo' ) },
	{ id: 'this_quarter', label: __( 'This quarter', 'cliezoo' ) },
	{ id: 'last_quarter', label: __( 'Last quarter', 'cliezoo' ) },
	{
		id: 'this_year',
		label: __( 'This year', 'cliezoo' ),
		description: __( 'Your financial year, not the calendar.', 'cliezoo' ),
	},
	{ id: 'last_year', label: __( 'Last year', 'cliezoo' ) },
	{ id: 'last_30', label: __( 'Last 30 days', 'cliezoo' ) },
	{ id: 'last_90', label: __( 'Last 90 days', 'cliezoo' ) },
	{ id: 'all', label: __( 'Everything', 'cliezoo' ) },
];

/**
 * One cell, drawn by what the column says it is.
 *
 * @param value    What is in it.
 * @param type     What kind of thing that is.
 * @param currency The workspace's currency.
 */
function cell( value: unknown, type: string, currency: string ): string {
	if ( null === value || undefined === value || '' === value ) {
		return '—';
	}
	if ( 'money' === type ) {
		return formatMoney( Number( value ), currency );
	}
	if ( 'duration' === type ) {
		return hours( Number( value ) );
	}
	if ( 'percent' === type ) {
		return sprintf(
			/* translators: %s: a share, e.g. 62. */
			__( '%s%%', 'cliezoo' ),
			formatNumber( Number( value ), 1 )
		);
	}
	if ( 'date' === type ) {
		return formatDate( String( value ) );
	}
	return String( value );
}

/**
 * A row of totals under the table.
 *
 * @param root0          Props.
 * @param root0.label    What the row is.
 * @param root0.columns  The table's columns.
 * @param root0.totals   The numbers, by column.
 * @param root0.currency The workspace's currency.
 * @param root0.quiet    Whether it is the comparison rather than the total.
 */
function Sum( {
	label,
	columns,
	totals,
	currency,
	quiet = false,
}: {
	label: string;
	columns: Column[];
	totals?: Record< string, number >;
	currency: string;
	quiet?: boolean;
} ) {
	// A report that adds nothing up (who sold what, why deals were lost)
	// sends no totals: read as if it had, the screen fell over (E-0042).
	if ( ! totals || ! Object.keys( totals ).length ) {
		return null;
	}
	return (
		<tr
			className={
				quiet ? 'text-muted' : 'border-t border-line font-medium'
			}
		>
			{ columns.map( ( column, at ) => (
				<td
					key={ column.key }
					className="whitespace-nowrap px-3 py-2 tabular-nums"
				>
					{ 0 === at && label }
					{ 0 !== at &&
						undefined !== totals[ column.key ] &&
						cell( totals[ column.key ], column.type, currency ) }
				</td>
			) ) }
		</tr>
	);
}

export default function ReportsScreen() {
	// The report chosen is in the address (/dash/reports/{report}), so it
	// can be linked to and comes back with the browser's Back.
	const chosen = String(
		( useParams( { strict: false } ) as { report?: string } ).report ?? ''
	);
	const [ range, setRange ] = useState( 'this_month' );
	const [ compare, setCompare ] = useState( false );
	const [ by, setBy ] = useState( '' );
	// Which currency the money is read in; the server's choice until one
	// is picked. Pounds and euros are never added together.
	const [ money, setMoney ] = useState( '' );
	const navigate = useNavigate();

	const library = useQuery< { reports: Summary[] } >( {
		queryKey: [ 'reports' ],
		queryFn: async () =>
			( await api.get< { reports: Summary[] } >( '/reports' ) ).data,
	} );
	const reports = library.data?.reports ?? [];

	const picked = reports.find( ( one ) => one.key === chosen );
	const ways = picked?.groups ?? {};
	const grouped = by || Object.keys( ways )[ 0 ] || '';

	const answer = useQuery< Answer >( {
		queryKey: [ 'reports', chosen, range, compare, grouped, money ],
		queryFn: async () =>
			(
				await api.get< Answer >( `/reports/${ chosen }`, {
					range,
					compare: compare ? '1' : '',
					...( grouped ? { by: grouped } : {} ),
					...( money ? { currency: money } : {} ),
				} )
			).data,
		enabled: !! chosen,
	} );

	/**
	 * Whether this row has records behind it to open.
	 *
	 * @param row The row.
	 */
	// A grouping may lead somewhere of its own (a project's invoices, a
	// service itself), and one with none leads nowhere.
	const drill: Drill | undefined = picked?.drill?.by
		? picked.drill.by[ grouped ]
		: picked?.drill;
	const leads = ( row: Record< string, unknown > ) =>
		!! drill?.entity && '' !== String( row.drill ?? '' );

	/**
	 * Opens the records behind a row.
	 *
	 * @param row The row that was pressed.
	 */
	const open = ( row: Record< string, unknown > ) => {
		const uid = String( row.drill ?? '' );
		if ( ! drill?.entity || '' === uid ) {
			return;
		}
		if ( drill.record ) {
			const path = recordPath( drill.entity, uid );
			if ( path ) {
				navigate( { to: path as never } );
			}
			return;
		}
		navigate( {
			to: `/${ drill.entity.replace( /_/g, '-' ) }`,
			search: {
				filter: JSON.stringify( {
					and: [ { field: drill.field ?? '', op: 'eq', value: uid } ],
				} ),
			} as never,
		} );
	};

	const take = async ( format = 'csv' ) => {
		try {
			const { data } = await api.get< {
				name: string;
				csv: string;
				type?: string;
			} >( `/reports/${ chosen }/export`, {
				format,
				range,
				...( grouped ? { by: grouped } : {} ),
				...( it?.currency ? { currency: it.currency } : {} ),
			} );
			const blob = new Blob( [ data.csv ], {
				type: `${ data.type ?? 'text/csv' };charset=utf-8`,
			} );
			const url = URL.createObjectURL( blob );
			const link = document.createElement( 'a' );
			link.href = url;
			link.download = data.name;
			link.click();
			URL.revokeObjectURL( url );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const groups = reports.reduce< Record< string, Summary[] > >(
		( out, one ) => {
			( out[ one.group ] ??= [] ).push( one );
			return out;
		},
		{}
	);

	const it = answer.data;

	return (
		<>
			<PageHeader
				title={ __( 'Reports', 'cliezoo' ) }
				actions={
					<>
						<Slot
							name="reports.toolbar"
							variant="chip"
							props={ {
								report: chosen,
								about: {
									report: chosen,
									range,
									compare,
									...( grouped ? { by: grouped } : {} ),
									...( money ? { currency: money } : {} ),
								},
							} }
						/>
						{ !! chosen && (
							<MenuTrigger>
								<Button
									icon={
										<Download
											size={ 15 }
											aria-hidden="true"
										/>
									}
								>
									{ __( 'Take it away', 'cliezoo' ) }
								</Button>
								<Menu
									onAction={ ( key: unknown ) =>
										take( String( key ) )
									}
								>
									<MenuItem id="csv">
										{ __(
											'As a spreadsheet (CSV)',
											'cliezoo'
										) }
									</MenuItem>
									<MenuItem id="json">
										{ __(
											'As JSON, for a script',
											'cliezoo'
										) }
									</MenuItem>
								</Menu>
							</MenuTrigger>
						) }
					</>
				}
			/>

			<div className="grid gap-4 p-4 lg:grid-cols-[16rem_1fr]">
				<nav
					aria-label={ __( 'Reports', 'cliezoo' ) }
					className="space-y-4"
				>
					{ library.isPending && <Skeleton className="h-64" /> }
					{ library.isError && (
						<ErrorState
							error={ library.error }
							onRetry={ () => library.refetch() }
						/>
					) }
					<div className="flex flex-wrap gap-1 px-2">
						<Slot name="reports.list" variant="chip" />
					</div>
					{ Object.entries( groups ).map( ( [ group, items ] ) => (
						<div key={ group }>
							<h2 className="px-2 text-xs font-semibold uppercase tracking-wide text-muted">
								{ group }
							</h2>
							<ul className="mt-1">
								{ items.map( ( one ) => (
									<li key={ one.key }>
										<button
											type="button"
											aria-current={
												chosen === one.key
													? 'true'
													: undefined
											}
											className="flex min-h-9 w-full items-center rounded-md px-2 py-1.5 text-start text-sm text-fg hover:bg-sunken aria-[current]:bg-sunken aria-[current]:font-medium"
											onClick={ () =>
												navigate( {
													to: `/reports/${ one.key }`,
												} )
											}
										>
											{ one.label }
										</button>
									</li>
								) ) }
							</ul>
						</div>
					) ) }
				</nav>

				<Suspense fallback={ <Skeleton className="h-64" /> }>
					{ ! chosen && (
						<EmptyState title={ __( 'Pick a report', 'cliezoo' ) }>
							{ __(
								'Each one answers a question a studio actually asks, over whatever stretch of days you choose.',
								'cliezoo'
							) }
						</EmptyState>
					) }

					{ !! chosen && (
						<section
							aria-label={ __( 'The answer', 'cliezoo' ) }
							className="space-y-3"
						>
							<div className="flex flex-wrap items-center gap-2">
								<Select
									aria-label={ __( 'When', 'cliezoo' ) }
									selectedKey={ range }
									onSelectionChange={ ( key ) =>
										setRange( String( key ) )
									}
									items={ RANGES() }
								/>
								{ /* Only where the report can actually do it:
								     a selector offering groupings a query
								     cannot do is a selector that lies. */ }
								{ !! Object.keys( ways ).length && (
									<Select
										aria-label={ __(
											'Grouped by',
											'cliezoo'
										) }
										selectedKey={ grouped }
										onSelectionChange={ ( key ) =>
											setBy( String( key ) )
										}
										items={ Object.entries( ways ).map(
											( [ id, label ] ) => ( {
												id,
												label,
											} )
										) }
									/>
								) }
								{ ( it?.currencies?.length ?? 0 ) > 1 &&
									it?.columns.some(
										( column ) => 'money' === column.type
									) && (
										<Select
											aria-label={ __( 'In', 'cliezoo' ) }
											selectedKey={ it.currency }
											onSelectionChange={ ( key ) =>
												setMoney( String( key ) )
											}
											items={ ( it.currencies ?? [] ).map(
												( code ) => ( {
													id: code,
													label: code,
												} )
											) }
										/>
									) }
								{ /* Nothing earlier to set beside "everything", or beside a
								   report of how things stand now (E-0083). */ }
								{ false !== picked?.ranged &&
									'all' !== range && (
										<Button
											variant={
												compare ? 'secondary' : 'ghost'
											}
											onPress={ () =>
												setCompare( ! compare )
											}
										>
											{ __(
												'Compare with before',
												'cliezoo'
											) }
										</Button>
									) }
								{ !! it?.range?.from && (
									<p className="text-sm text-muted">
										{ sprintf(
											/* translators: 1: a date. 2: a date. */
											__( '%1$s to %2$s', 'cliezoo' ),
											formatDate( it.range.from ),
											formatDate( it.range.to )
										) }
									</p>
								) }
							</div>

							{ answer.isPending && (
								<Skeleton className="h-64" />
							) }

							{ /* Without this the pane was simply blank: a report
							   that could not be run looked like a report nobody
							   had picked. */ }
							{ answer.isError && (
								<ErrorState
									error={ answer.error }
									onRetry={ () => answer.refetch() }
								/>
							) }

							{ !! it && ! it.rows.length && (
								<p className="text-sm text-muted">
									{ __(
										'Nothing in that stretch of days.',
										'cliezoo'
									) }
								</p>
							) }

							{ /* The shape first, the numbers under it: a
							     picture nobody can read the exact figures
							     off is half an answer, so it is both. */ }
							{ !! it && it.rows.length > 1 && (
								<ReportChart
									rows={ it.rows }
									columns={ it.columns }
									currency={ it.currency }
									label={ it.label }
								/>
							) }

							{ !! it && !! it.rows.length && (
								<div
									role="region"
									aria-label={ it.label }
									tabIndex={ 0 }
									className="overflow-x-auto rounded-lg border border-line focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
								>
									<table className="w-full text-sm">
										<caption className="sr-only">
											{ it.label }
										</caption>
										<thead>
											<tr className="border-b border-line text-muted">
												{ it.columns.map(
													( column ) => (
														<th
															key={ column.key }
															scope="col"
															className="px-3 py-2 text-start"
														>
															{ column.label }
														</th>
													)
												) }
											</tr>
										</thead>
										<tbody className="divide-y divide-line">
											{ it.rows.map( ( row, at ) => (
												// A report's rows are a
												// summary, not records, so
												// they have no id of their
												// own — except where the
												// report said what a row is
												// about, and then the row
												// leads to the records behind
												// the number.

												<tr
													key={ at }
													className={
														leads( row )
															? 'cursor-pointer hover:bg-sunken'
															: undefined
													}
												>
													{ it.columns.map(
														( column, n ) => (
															<td
																key={
																	column.key
																}
																className="whitespace-nowrap px-3 py-2 tabular-nums"
															>
																{ 0 === n &&
																leads( row ) ? (
																	<button
																		type="button"
																		className="text-start text-accent-fg hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
																		onClick={ () =>
																			open(
																				row
																			)
																		}
																	>
																		{ cell(
																			row[
																				column
																					.key
																			],
																			column.type,
																			it.currency
																		) }
																	</button>
																) : (
																	cell(
																		row[
																			column
																				.key
																		],
																		column.type,
																		it.currency
																	)
																) }
															</td>
														)
													) }
												</tr>
											) ) }
										</tbody>
										<tfoot>
											<Sum
												label={ __(
													'Total',
													'cliezoo'
												) }
												columns={ it.columns }
												totals={ it.totals }
												currency={ it.currency }
											/>
											{ !! it.before && (
												<Sum
													label={ __(
														'Before',
														'cliezoo'
													) }
													columns={ it.columns }
													totals={ it.before }
													currency={ it.currency }
													quiet
												/>
											) }
										</tfoot>
									</table>
									{ !! it.found && (
										<p className="mt-2 text-sm text-muted">
											{ sprintf(
												/* translators: 1: rows shown, 2: rows in the report. */
												__(
													'The first %1$s of %2$s rows. The total counts them all, and the file has them all.',
													'cliezoo'
												),
												formatNumber( it.shown ?? 0 ),
												formatNumber( it.found )
											) }
										</p>
									) }
								</div>
							) }
						</section>
					) }
				</Suspense>
			</div>
		</>
	);
}
