/**
 * "Write an email" in the Inbox.
 */
import { __ } from '@wordpress/i18n';
import { EmailThem } from './EmailThem';

export default function InboxWrite() {
	return (
		<EmailThem
			about=""
			uid=""
			label={ __( 'Write an email', 'cliezoo' ) }
		/>
	);
}
