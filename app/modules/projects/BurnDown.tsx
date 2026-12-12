/**
 * How a project used its budget, week by week.
 *
 * The panel above it says where the budget stands today; this says how it
 * got there — steadily, or most of it in one week. Each line is drawn
 * against what was agreed for it: the money the project has cost against
 * the budget, and the hours logged against the hours agreed. A line nothing
 * measures, or with nothing agreed to measure it against, is not drawn.
 *
 * The drawing is presentation over a table: the table is what a screen
 * reader reads, and it is there for anybody who wants the figures.
 */
import { __, sprintf } from '@wordpress/i18n';
import { api, formatDate, formatMoney, useQuery } from '@cliezoo/data';
import { Skeleton } from '@cliezoo/ui';
import { hours } from '../time/hours';

interface Burn {
	currency: string;
	budget: number;
	budget_hours: number;
	measured: string[];
	weeks: Array< { week: string; minutes?: number; cost?: number } >;
}

const WIDTH = 240;
const HEIGHT = 72;

/**
 * One line: what is left of what was agreed, as the weeks went.
 *
 * @param values What had been used by the end of each week.
 * @param agreed What was agreed.
 */
function path( values: number[], agreed: number ): string {
	const step = values.length > 1 ? WIDTH / ( values.length - 1 ) : 0;
	return values
		.map( ( used, index ) => {
			const left = Math.max( 0, agreed - used ) / agreed;
			const x = values.length > 1 ? index * step : WIDTH / 2;
			const y = HEIGHT - left * HEIGHT;
			return `${ 0 === index ? 'M' : 'L' }${ x.toFixed( 1 ) },${ y.toFixed(
				1
			) }`;
		} )
		.join( ' ' );
}

export function BurnDown( { uid }: { uid: string } ) {
	const burn = useQuery( {
		queryKey: [ 'projects', uid, 'burn' ],
		queryFn: async () =>
			( await api.get< Burn >( `/projects/${ uid }/burn` ) ).data,
	} );

	if ( burn.isPending ) {
		return <Skeleton className="mt-3 h-20" />;
	}
	const data = burn.data;
	if ( ! data || ! data.weeks.length ) {
		return null;
	}
	const minutes = data.budget_hours * 60;
	const money =
		data.measured.includes( 'cost' ) && data.budget > 0
			? data.weeks.map( ( week ) => week.cost ?? 0 )
			: null;
	const time =
		data.measured.includes( 'minutes' ) && minutes > 0
			? data.weeks.map( ( week ) => week.minutes ?? 0 )
			: null;
	if ( ! money && ! time ) {
		return null;
	}

	return (
		<figure className="mt-3 border-t border-line pt-3">
			<figcaption className="mb-2 text-xs font-medium text-muted">
				{ __( 'What is left, week by week', 'cliezoo' ) }
			</figcaption>
			<svg
				viewBox={ `0 0 ${ WIDTH } ${ HEIGHT }` }
				className="h-20 w-full overflow-visible"
				aria-hidden="true"
				preserveAspectRatio="none"
			>
				<line
					x1="0"
					y1={ HEIGHT }
					x2={ WIDTH }
					y2={ HEIGHT }
					className="stroke-line"
				/>
				{ money && (
					<path
						d={ path( money, data.budget ) }
						fill="none"
						className="stroke-accent"
						strokeWidth="2"
						vectorEffect="non-scaling-stroke"
					/>
				) }
				{ time && (
					<path
						d={ path( time, minutes ) }
						fill="none"
						className="stroke-warning"
						strokeWidth="2"
						strokeDasharray="4 3"
						vectorEffect="non-scaling-stroke"
					/>
				) }
			</svg>
			<p className="mt-1 flex flex-wrap gap-3 text-xs text-muted">
				{ money && (
					<span className="inline-flex items-center gap-1">
						<span
							aria-hidden="true"
							className="inline-block h-0.5 w-3 bg-accent"
						/>
						{ __( 'Budget', 'cliezoo' ) }
					</span>
				) }
				{ time && (
					<span className="inline-flex items-center gap-1">
						<span
							aria-hidden="true"
							className="inline-block h-0.5 w-3 bg-warning"
						/>
						{ __( 'Hours', 'cliezoo' ) }
					</span>
				) }
			</p>
			<details className="mt-1 text-xs">
				<summary className="cursor-pointer text-muted">
					{ __( 'The figures', 'cliezoo' ) }
				</summary>
				<table className="mt-1 w-full">
					<caption className="sr-only">
						{ __(
							'What was left at the end of each week',
							'cliezoo'
						) }
					</caption>
					<thead>
						<tr className="text-muted">
							<th scope="col" className="text-start font-normal">
								{ __( 'Week of', 'cliezoo' ) }
							</th>
							{ money && (
								<th
									scope="col"
									className="text-end font-normal"
								>
									{ __( 'Budget left', 'cliezoo' ) }
								</th>
							) }
							{ time && (
								<th
									scope="col"
									className="text-end font-normal"
								>
									{ __( 'Hours left', 'cliezoo' ) }
								</th>
							) }
						</tr>
					</thead>
					<tbody>
						{ data.weeks.map( ( week, index ) => (
							<tr key={ week.week }>
								<th
									scope="row"
									className="text-start font-normal"
								>
									{ formatDate( week.week ) }
								</th>
								{ money && (
									<td className="text-end tabular-nums">
										{ formatMoney(
											data.budget - money[ index ],
											data.currency
										) }
									</td>
								) }
								{ time && (
									<td className="text-end tabular-nums">
										{ minutes - time[ index ] < 0
											? sprintf(
													/* translators: %s: how far over, e.g. 2h 30m. */
													__( '%s over', 'cliezoo' ),
													hours(
														time[ index ] - minutes
													)
												)
											: hours( minutes - time[ index ] ) }
									</td>
								) }
							</tr>
						) ) }
					</tbody>
				</table>
			</details>
		</figure>
	);
}

export default BurnDown;
