/**
 * "Email" on a record's page: the composer, about that record.
 *
 * A contact, a lead, a deal, a project and an invoice each had somebody to
 * write to and nothing to write with — the composer was on the client's
 * page alone, and a contact's page offered a bare mailto link that kept no
 * record anywhere. What is sent from here is written on the record's
 * timeline, and on its client's.
 *
 * Offered only to somebody who may send email; the server holds the same
 * line.
 */
import { Suspense, lazy, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { Mail } from 'lucide-react';
import { can, getBoot, useQueryClient } from '@cliezoo/data';
import { Button } from '@cliezoo/ui';

/**
 * The composer, fetched when somebody presses Email rather than shipped to
 * every screen that offers the button.
 */
export const WriteEmailLater = lazy( () =>
	import( /* webpackChunkName: "write-email" */ './WriteEmail' ).then(
		( m ) => ( { default: m.WriteEmail } )
	)
);

export function EmailThem( {
	about,
	uid,
	to = '',
	client,
	project,
	label,
}: {
	about: string;
	uid: string;
	to?: string;
	client?: string;
	project?: string;
	/** What the button says, where "Email" would not. */
	label?: string;
} ) {
	const [ open, setOpen ] = useState( false );
	const queries = useQueryClient();
	const user = getBoot().user;
	if ( ! user || user.client || ! can.toggle( user, 'email_send' ) ) {
		return null;
	}
	return (
		<>
			<Button
				icon={ <Mail size={ 15 } aria-hidden="true" /> }
				onPress={ () => setOpen( true ) }
			>
				{ label ?? __( 'Email', 'cliezoo' ) }
			</Button>
			{ open && (
				<Suspense fallback={ null }>
					<WriteEmailLater
						about={ about }
						uid={ uid }
						to={ to }
						client={ client }
						project={ project }
						isOpen
						onClose={ () => setOpen( false ) }
						onSent={ () =>
							queries.invalidateQueries( {
								// The activity list's own key: '/activity' matched
								// nothing, and the timeline kept not saying it was sent.
								queryKey: [ 'activity' ],
							} )
						}
					/>
				</Suspense>
			) }
		</>
	);
}

export default EmailThem;
