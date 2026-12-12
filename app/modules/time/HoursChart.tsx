/**
 * Where the hours went.
 *
 * Bars rather than a pie, because the question is "which of these is
 * biggest" and a pie answers that worse at every size. Drawn in the DOM
 * rather than on a canvas, so the numbers are readable, selectable and
 * announced — a chart a screen reader cannot read is a chart that excludes
 * the person most likely to be checking the arithmetic.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { api, formatMoney, useQuery } from '@cliezoo/data';
import { ErrorState, Select, Skeleton } from '@cliezoo/ui';
import { hours } from './hours';

type Band = {
	key: string;
	label: string;
	minutes: number;
	// Left out for somebody who may not see money; null where the band is
	// in more than one currency.
	amount?: number | null;
	currency?: string;
	mixed?: boolean;
};

/**
 * What a band's money column says: its figure in its own currency, that it
 * is in more than one, or nothing at all.
 *
 * @param band The band.
 */
function money( band: Band ): string {
	if ( band.mixed ) {
		return __( 'More than one currency', 'cliezoo' );
	}
	return 'number' === typeof band.amount
		? formatMoney( band.amount, band.currency || undefined )
		: '';
}

const WAYS = () => [
	{ id: 'project', label: __( 'By project', 'cliezoo' ) },
	{ id: 'client', label: __( 'By client', 'cliezoo' ) },
	{ id: 'member', label: __( 'By person', 'cliezoo' ) },
	{ id: 'task', label: __( 'By task', 'cliezoo' ) },
	{ id: 'month', label: __( 'By month', 'cliezoo' ) },
];

export function HoursChart() {
	const [ by, setBy ] = useState( 'project' );

	const chart = useQuery< { bands: Band[] } >( {
		queryKey: [ 'time', 'chart', by ],
		queryFn: async () =>
			( await api.get< { bands: Band[] } >( '/time/chart', { by } ) )
				.data,
	} );

	const bands = chart.data?.bands ?? [];
	const most = bands.reduce(
		( top, one ) => Math.max( top, one.minutes ),
		0
	);

	return (
		<section
			aria-label={ __( 'Where the hours went', 'cliezoo' ) }
			className="rounded-lg border border-line bg-raised"
		>
			<header className="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3">
				<h2 className="text-sm font-semibold">
					{ __( 'Where the hours went', 'cliezoo' ) }
				</h2>
				<div className="ms-auto">
					<Select
						aria-label={ __( 'How to group them', 'cliezoo' ) }
						selectedKey={ by }
						onSelectionChange={ ( key ) => setBy( String( key ) ) }
						items={ WAYS() }
					/>
				</div>
			</header>

			{ chart.isPending && <Skeleton className="m-4 h-32" /> }
			{ chart.isError && (
				<ErrorState
					error={ chart.error }
					onRetry={ () => chart.refetch() }
				/>
			) }

			{ ! chart.isPending && ! chart.isError && ! bands.length && (
				<p className="px-4 py-6 text-sm text-muted">
					{ __( 'Nothing has been logged yet.', 'cliezoo' ) }
				</p>
			) }

			{ !! bands.length && (
				<table className="w-full">
					<caption className="sr-only">
						{ __( 'Hours and amounts, largest first', 'cliezoo' ) }
					</caption>
					<thead className="sr-only">
						<tr>
							<th scope="col">{ __( 'What', 'cliezoo' ) }</th>
							<th scope="col">{ __( 'Hours', 'cliezoo' ) }</th>
							<th scope="col">{ __( 'Amount', 'cliezoo' ) }</th>
						</tr>
					</thead>
					<tbody>
						{ bands.map( ( band ) => (
							<tr key={ band.key } className="align-middle">
								<th
									scope="row"
									className="max-w-40 truncate px-4 py-1.5 text-start text-sm font-normal text-fg"
								>
									{ band.label ||
										__( 'Not said', 'cliezoo' ) }
								</th>
								<td className="w-full py-1.5 pe-2">
									<span
										className="block h-2 rounded-full bg-accent"
										style={ {
											width: `${
												most > 0
													? Math.max(
															2,
															Math.round(
																( band.minutes *
																	100 ) /
																	most
															)
														)
													: 0
											}%`,
										} }
									/>
								</td>
								<td className="whitespace-nowrap px-2 py-1.5 text-end text-sm tabular-nums text-fg">
									{ hours( band.minutes ) }
								</td>
								<td className="whitespace-nowrap px-4 py-1.5 text-end text-sm tabular-nums text-muted">
									{ money( band ) }
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
		</section>
	);
}
