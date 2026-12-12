/**
 * The meetings held, or to be held, with one client.
 */
import { __ } from '@wordpress/i18n';
import { CalendarClock } from 'lucide-react';
import { EmptyState } from '@cliezoo/ui';
import { OfThisRecord } from '../../packages/app/list/OfThisRecord';

export function ClientMeetings( {
	record,
}: {
	record: Record< string, unknown >;
} ) {
	return (
		<OfThisRecord
			field="client"
			value={ String( record.uid ?? '' ) }
			entity="meetings"
			label={ __( 'Meetings', 'cliezoo' ) }
			columns={ [ 'title', 'starts_at', 'minutes', 'status', 'owner' ] }
			href={ ( row ) => `/meetings/${ row.uid }` }
			empty={
				<EmptyState
					icon={ <CalendarClock size={ 22 } aria-hidden="true" /> }
					title={ __( 'No meetings with them yet', 'cliezoo' ) }
				>
					{ __(
						'A meeting booked by somebody at this client, or put in the calendar against them, is listed here.',
						'cliezoo'
					) }
				</EmptyState>
			}
		/>
	);
}

export default ClientMeetings;
