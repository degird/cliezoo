/**
 * What one client has been billed and what they have paid.
 *
 * Two lists rather than one statement: an invoice and a payment are
 * different records with different columns, and each is the ordinary list
 * with the client filled in. The payments half is offered only to somebody
 * who may see payments.
 */
import { __ } from '@wordpress/i18n';
import { Banknote, Receipt } from 'lucide-react';
import { can, getBoot } from '@cliezoo/data';
import { EmptyState } from '@cliezoo/ui';
import { OfThisRecord } from '../../packages/app/list/OfThisRecord';

export function ClientFinances( {
	record,
}: {
	record: Record< string, unknown >;
} ) {
	const client = String( record.uid ?? '' );
	const payments = can.see( getBoot().user, 'payments' );
	return (
		<div className="space-y-8">
			<section aria-labelledby="client-invoices" className="space-y-3">
				<h2
					id="client-invoices"
					className="text-base font-semibold text-fg"
				>
					{ __( 'Invoices', 'cliezoo' ) }
				</h2>
				<OfThisRecord
					field="client"
					value={ client }
					entity="invoices"
					label={ __( 'Invoices', 'cliezoo' ) }
					columns={ [
						'number',
						'issue_date',
						'due_date',
						'status',
						'total',
						'due_total',
					] }
					href={ ( row ) => `/invoices/${ row.uid }` }
					empty={
						<EmptyState
							icon={ <Receipt size={ 22 } aria-hidden="true" /> }
							title={ __( 'Nothing billed yet', 'cliezoo' ) }
						>
							{ __(
								'Invoices raised for this client are listed here, with what is still owed on each.',
								'cliezoo'
							) }
						</EmptyState>
					}
				/>
			</section>
			{ payments && (
				<section
					aria-labelledby="client-payments"
					className="space-y-3"
				>
					<h2
						id="client-payments"
						className="text-base font-semibold text-fg"
					>
						{ __( 'Payments', 'cliezoo' ) }
					</h2>
					<OfThisRecord
						field="client"
						value={ client }
						entity="payments"
						label={ __( 'Payments', 'cliezoo' ) }
						columns={ [
							'number',
							'paid_on',
							'amount',
							'method',
							'reference',
						] }
						href={ () => '/payments' }
						empty={
							<EmptyState
								icon={
									<Banknote size={ 22 } aria-hidden="true" />
								}
								title={ __( 'Nothing paid yet', 'cliezoo' ) }
							>
								{ __(
									'Money received from this client is listed here, whichever invoices it went against.',
									'cliezoo'
								) }
							</EmptyState>
						}
					/>
				</section>
			) }
		</div>
	);
}

export default ClientFinances;
