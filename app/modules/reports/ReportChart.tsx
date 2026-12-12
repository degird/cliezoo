/**
 * A report's biggest column, drawn.
 *
 * A table answers "what were the numbers"; a chart answers "which of these
 * is the big one", which is the question somebody opening a report usually
 * has. So it is the same rows, not a second query, and it sits above the
 * table rather than replacing it — a picture nobody can read the exact
 * figures off is half an answer.
 *
 * It is a table underneath, with the bars as presentation. That way a
 * screen reader gets the numbers rather than a row of empty divs, and the
 * whole thing costs no charting library.
 */
import { __, sprintf } from '@wordpress/i18n';
import { formatMoney, formatNumber } from '@cliezoo/data';
import { hours } from '../time/hours';

type Column = { key: string; label: string; type: string };

/** How many bars are worth drawing. Past this it is a table, not a shape. */
const MOST = 12;

/**
 * Says a value the way its column does.
 *
 * @param value    The number.
 * @param type     What kind of column it is.
 * @param currency The report's currency.
 */
function say( value: number, type: string, currency: string ): string {
	if ( 'money' === type ) {
		return formatMoney( value, currency );
	}
	if ( 'duration' === type ) {
		return hours( value );
	}
	return formatNumber( value );
}

/**
 * The chart.
 *
 * @param root0          Props.
 * @param root0.rows     The report's rows.
 * @param root0.columns  Its columns.
 * @param root0.currency Its currency.
 * @param root0.label    What the report is called.
 */
export function ReportChart( {
	rows,
	columns,
	currency,
	label,
}: {
	rows: Array< Record< string, unknown > >;
	columns: Column[];
	currency: string;
	label: string;
} ) {
	const name = columns[ 0 ];
	// The first column that is a number: for most reports that is the one
	// the rows are sorted by, which is the one worth a picture.
	const measure = columns.find( ( column ) =>
		[ 'money', 'number', 'duration' ].includes( column.type )
	);
	if ( ! name || ! measure || rows.length < 2 ) {
		return null;
	}

	const bars = rows.slice( 0, MOST ).map( ( row ) => ( {
		name: String( row[ name.key ] ?? '' ),
		value: Number( row[ measure.key ] ?? 0 ),
	} ) );
	const most = Math.max( ...bars.map( ( bar ) => Math.abs( bar.value ) ), 0 );
	if ( most <= 0 ) {
		return null;
	}

	return (
		<div
			role="region"
			aria-label={ sprintf(
				/* translators: %s: the report's name. */
				__( 'The shape of %s', 'cliezoo' ),
				label
			) }
			className="rounded-lg border border-line bg-raised"
		>
			<table className="w-full">
				{ /* Not the report's own name: the table underneath has
				     that, and two tables whose names both start with it are
				     two things a screen reader cannot tell apart. */ }
				<caption className="px-4 pt-3 text-start text-xs text-muted">
					{ rows.length > MOST
						? sprintf(
								/* translators: %s: what is being measured, e.g. Invoiced. */
								__( '%s, the largest few', 'cliezoo' ),
								measure.label
							)
						: sprintf(
								/* translators: %s: what is being measured, e.g. Invoiced. */
								__( '%s, largest first', 'cliezoo' ),
								measure.label
							) }
				</caption>
				<thead className="sr-only">
					<tr>
						<th scope="col">{ name.label }</th>
						<th scope="col">{ measure.label }</th>
					</tr>
				</thead>
				<tbody>
					{ bars.map( ( bar, at ) => (
						<tr
							key={ `${ bar.name }-${ at }` }
							className="align-middle"
						>
							<th
								scope="row"
								className="max-w-40 truncate px-4 py-1.5 text-start text-sm font-normal text-fg"
							>
								{ bar.name || __( 'Not said', 'cliezoo' ) }
							</th>
							<td className="w-full py-1.5 pe-2">
								<span
									className="block h-2 rounded-full bg-accent"
									style={ {
										width: `${ Math.max(
											2,
											Math.round(
												( Math.abs( bar.value ) *
													100 ) /
													most
											)
										) }%`,
									} }
								/>
							</td>
							<td className="whitespace-nowrap pe-4 py-1.5 text-end text-sm tabular-nums text-muted">
								{ say( bar.value, measure.type, currency ) }
							</td>
						</tr>
					) ) }
				</tbody>
			</table>
		</div>
	);
}
