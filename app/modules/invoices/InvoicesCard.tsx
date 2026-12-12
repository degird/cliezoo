/**
 * Invoicing at a glance, on the home screen.
 *
 * Four numbers a studio looks for first thing: how many clients it has
 * billed, how much went out this month, and what is still outstanding. The
 * last of those is the one that matters — a good month nobody paid for is
 * what closes a studio, and it is the number both competitors bury.
 *
 * Per currency, because pounds and euros do not add up. A studio that bills
 * in one sees one line and never thinks about it.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Link } from '@tanstack/react-router';
import { api, formatMoney, formatNumber, useQuery } from '@cliezoo/data';
import { ErrorState, Skeleton } from '@cliezoo/ui';

type Money = {
	currency: string;
	clients: number;
	sent: number;
	this_month: number;
	value: number;
	outstanding: number;
};

/**
 * One figure and what it is.
 *
 * @param root0       Props.
 * @param root0.label What it is.
 * @param root0.value The figure.
 * @param root0.tone  Whether it should read as a warning.
 */
function Figure( {
	label,
	value,
	tone = 'plain',
}: {
	label: string;
	value: string;
	tone?: 'plain' | 'watch';
} ) {
	return (
		<div className="min-w-0">
			<dt className="text-xs text-muted">{ label }</dt>
			<dd
				className={ `text-lg font-semibold tabular-nums ${
					'watch' === tone ? 'text-danger' : 'text-fg'
				}` }
			>
				{ value }
			</dd>
		</div>
	);
}

export default function InvoicesCard() {
	const overview = useQuery< { money: Money[] } >( {
		queryKey: [ 'invoices', 'overview' ],
		queryFn: async () =>
			( await api.get< { money: Money[] } >( '/invoices/overview' ) )
				.data,
	} );

	const money = overview.data?.money ?? [];

	return (
		<section
			aria-label={ __( 'Invoicing', 'cliezoo' ) }
			className="rounded-lg border border-line bg-raised p-4"
		>
			<header className="flex items-baseline justify-between gap-3">
				<h2 className="text-sm font-semibold text-fg">
					{ __( 'Invoicing', 'cliezoo' ) }
				</h2>
				<Link
					to="/invoices"
					className="text-xs text-accent-fg hover:underline"
				>
					{ __( 'All invoices', 'cliezoo' ) }
				</Link>
			</header>

			{ overview.isPending && <Skeleton className="mt-3 h-20" /> }
			{ overview.isError && (
				<div className="mt-3">
					<ErrorState
						error={ overview.error }
						onRetry={ () => overview.refetch() }
					/>
				</div>
			) }
			{ ! overview.isPending && ! overview.isError && ! money.length && (
				<p className="mt-3 text-sm text-muted">
					{ __(
						'Nothing has been invoiced yet. A finalised invoice shows up here.',
						'cliezoo'
					) }
				</p>
			) }

			{ money.map( ( one ) => (
				<div key={ one.currency } className="mt-3">
					{ money.length > 1 && (
						<p className="text-xs font-medium text-muted">
							{ one.currency }
						</p>
					) }
					{ /* Four across while the card has the page's width;
					     two in Home's sidebar, where four amounts of money
					     would run into each other. */ }
					<dl className="mt-1 grid grid-cols-2 gap-3 sm:grid-cols-4 xl:grid-cols-2">
						<Figure
							label={ __( 'Clients billed', 'cliezoo' ) }
							value={ formatNumber( one.clients ) }
						/>
						<Figure
							label={ __( 'Sent', 'cliezoo' ) }
							value={ formatNumber( one.sent ) }
						/>
						<Figure
							label={ __( 'This month', 'cliezoo' ) }
							value={ sprintf(
								/* translators: 1: an amount of money. 2: how many invoices. */
								__( '%1$s · %2$s', 'cliezoo' ),
								formatMoney( one.value, one.currency ),
								formatNumber( one.this_month )
							) }
						/>
						{ /* The one that matters: a good month nobody paid
						     for is what closes a studio. */ }
						<Figure
							label={ __( 'Outstanding', 'cliezoo' ) }
							value={ formatMoney(
								one.outstanding,
								one.currency
							) }
							tone={ one.outstanding > 0 ? 'watch' : 'plain' }
						/>
					</dl>
				</div>
			) ) }
		</section>
	);
}
