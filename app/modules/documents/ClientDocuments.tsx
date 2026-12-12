/**
 * The quotes, proposals and contracts written for one client.
 */
import { __ } from '@wordpress/i18n';
import { FileSignature } from 'lucide-react';
import { EmptyState } from '@cliezoo/ui';
import { OfThisRecord } from '../../packages/app/list/OfThisRecord';

export function ClientDocuments( {
	record,
}: {
	record: Record< string, unknown >;
} ) {
	return (
		<OfThisRecord
			field="client"
			value={ String( record.uid ?? '' ) }
			entity="documents"
			label={ __( 'Documents', 'cliezoo' ) }
			columns={ [ 'number', 'name', 'kind', 'status', 'value' ] }
			href={ ( row ) => `/documents/${ row.uid }` }
			empty={
				<EmptyState
					icon={ <FileSignature size={ 22 } aria-hidden="true" /> }
					title={ __( 'Nothing written for them yet', 'cliezoo' ) }
				>
					{ __(
						'Quotes, proposals and contracts made for this client are listed here, whatever state they are in.',
						'cliezoo'
					) }
				</EmptyState>
			}
		/>
	);
}

export default ClientDocuments;
