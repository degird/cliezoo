/**
 * A document or an invoice, as the client it was sent to opens it in the
 * portal.
 *
 * The screen behind these addresses is the studio's: it edits, sends, voids
 * and records payments. A client following a notification here was shown
 * those buttons, and none of the ones they came for — to sign, to answer, to
 * pay. Those happen on the page the studio sent, which already does each of
 * them properly; so this says what it is and where it stands, and offers the
 * one thing to do there.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	api,
	formatDate,
	formatMoney,
	safeHref,
	useQuery,
	useRecord,
} from '@cliezoo/data';
import { Badge, ErrorState, Skeleton } from '@cliezoo/ui';
import { Page, PageHeader } from '../../shell/Page';

type Money = { amount: number; currency: string } | null | undefined;
type Row = Record< string, unknown > & {
	uid: string;
	name?: string;
	number?: string;
	status?: string;
	status_label?: string;
	kind?: string;
	total?: Money;
	due_total?: Money;
	value?: Money;
	due_date?: string | null;
	expires_on?: string | null;
};

function money( value: Money ): string {
	return value ? formatMoney( value.amount, value.currency ) : '';
}

export function ClientRecord( {
	type,
	uid,
}: {
	type: 'documents' | 'invoices';
	uid: string;
} ) {
	const record = useRecord< Row >( `/${ type }`, uid );
	const link = useQuery( {
		queryKey: [ 'portal', 'link', type, uid ],
		queryFn: async () =>
			(
				await api.get< { url: string; action: string } >(
					'/portal/link',
					{ type, uid }
				)
			).data,
	} );

	const row = record.data;
	const title =
		'invoices' === type
			? sprintf(
					/* translators: %s: an invoice number. */
					__( 'Invoice %s', 'cliezoo' ),
					String( row?.number ?? '' )
				)
			: String( row?.name ?? '' );

	type Fact = [ string, string ];
	const facts: Fact[] = row
		? (
				( 'invoices' === type
					? [
							[ __( 'Total', 'cliezoo' ), money( row.total ) ],
							[
								__( 'Still to pay', 'cliezoo' ),
								money( row.due_total ),
							],
							[
								__( 'Due', 'cliezoo' ),
								row.due_date ? formatDate( row.due_date ) : '',
							],
						]
					: [
							[ __( 'Worth', 'cliezoo' ), money( row.value ) ],
							[
								__( 'Open until', 'cliezoo' ),
								row.expires_on
									? formatDate( row.expires_on )
									: '',
							],
						] ) as Fact[]
			 ).filter( ( [ , said ] ) => '' !== said )
		: [];

	return (
		<>
			<PageHeader
				title={ record.isPending ? '' : title }
				meta={
					row?.status ? (
						<Badge tone="neutral">
							{ String( row.status_label ?? row.status ) }
						</Badge>
					) : undefined
				}
			/>
			<Page>
				{ record.isPending && <Skeleton className="h-32" /> }
				{ record.isError && (
					<ErrorState
						error={ record.error }
						onRetry={ () => record.refetch() }
					/>
				) }
				{ !! row && (
					<section className="max-w-xl space-y-4 rounded-lg border border-line bg-raised p-5">
						{ !! facts.length && (
							<dl className="grid gap-2 sm:grid-cols-2">
								{ facts.map( ( [ label, said ] ) => (
									<div key={ label }>
										<dt className="text-xs text-muted">
											{ label }
										</dt>
										<dd className="font-medium tabular-nums text-fg">
											{ said }
										</dd>
									</div>
								) ) }
							</dl>
						) }
						{ link.isPending && <Skeleton className="h-10 w-40" /> }
						{ !! link.data?.url && (
							<a
								href={ safeHref( link.data.url ) }
								className="inline-flex min-h-10 items-center rounded-md bg-accent px-4 text-sm font-medium text-accent-contrast shadow-sm hover:bg-accent-hover focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent"
							>
								{ link.data.action }
							</a>
						) }
						{ link.isSuccess && ! link.data?.url && (
							<p className="text-sm text-muted">
								{ __(
									'This has not been sent to you to open yet. Ask the studio if you were expecting it.',
									'cliezoo'
								) }
							</p>
						) }
					</section>
				) }
			</Page>
		</>
	);
}

export default ClientRecord;
