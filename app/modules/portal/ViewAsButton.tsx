/**
 * "See it as they see it."
 *
 * Opens the portal as one of the client's people, in a new tab so whoever
 * pressed it keeps the screen they were on. The banner at the top of that
 * tab is what ends it.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Eye } from 'lucide-react';
import { api, type ApiError } from '@cliezoo/data';
import { Button, toast } from '@cliezoo/ui';

export function ViewAsButton( {
	contact,
	name,
}: {
	contact: string;
	name: string;
} ) {
	const [ busy, setBusy ] = useState( false );
	const look = async () => {
		if ( busy ) {
			return;
		}
		setBusy( true );
		// The tab is opened on the press itself, while the click still
		// counts as the person acting. Opened after the round trip it is
		// a popup as far as Safari and every blocker is concerned, and it
		// is dropped with no exception and nothing said.
		const tab = window.open( '', '_blank' );
		if ( tab ) {
			// `noopener` cannot be asked for and kept, so the link back is
			// cut by hand instead.
			tab.opener = null;
		}
		try {
			const answer = await api.post< { url: string } >(
				`/contacts/${ contact }/impersonate`
			);
			if ( tab ) {
				tab.location.replace( answer.data.url );
			} else {
				// Blocked: the address still works, so say where it is
				// rather than leaving the press to do nothing.
				toast.error(
					__(
						'The new tab was blocked. Allow pop-ups for this site and try again.',
						'cliezoo'
					)
				);
			}
		} catch ( error ) {
			tab?.close();
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};
	return (
		<Button
			icon={ <Eye size={ 15 } aria-hidden="true" /> }
			isPending={ busy }
			onPress={ look }
		>
			{ sprintf(
				/* translators: %s: the person's first name. */
				__( 'See it as %s', 'cliezoo' ),
				name.split( ' ' )[ 0 ]
			) }
		</Button>
	);
}

export default ViewAsButton;
