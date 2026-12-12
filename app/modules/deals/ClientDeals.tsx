/**
 * What is being sold to one client, on the client's own page.
 */
import { __ } from '@wordpress/i18n';
import { TrendingUp } from 'lucide-react';
import { EmptyState } from '@cliezoo/ui';
import { OfThisRecord } from '../../packages/app/list/OfThisRecord';

export function ClientDeals( {
	record,
}: {
	record: Record< string, unknown >;
} ) {
	return (
		<OfThisRecord
			field="client"
			value={ String( record.uid ?? '' ) }
			entity="deals"
			label={ __( 'Deals', 'cliezoo' ) }
			columns={ [ 'name', 'stage', 'status', 'value', 'expected_close' ] }
			href={ ( row ) => `/deals/${ row.uid }` }
			empty={
				<EmptyState
					icon={ <TrendingUp size={ 22 } aria-hidden="true" /> }
					title={ __( 'Nothing being sold to them yet', 'cliezoo' ) }
				>
					{ __(
						'A deal started from this page, or anywhere else with this client on it, is listed here.',
						'cliezoo'
					) }
				</EmptyState>
			}
		/>
	);
}

export default ClientDeals;
