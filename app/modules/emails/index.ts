/**
 * One-to-one email: the composer on every record's page is imported there;
 * the Inbox, which is the shell's, gets it through its toolbar.
 */
import { lazy } from 'react';
import { registerSlotFill } from '../../packages/app/registry';

export function registerEmails(): void {
	// Writing to somebody from the Inbox, about nothing in particular: the
	// sent mail still lands on the timeline of the contact it went to.
	registerSlotFill( 'inbox.toolbar', {
		id: 'emails.inbox-write',
		module: 'emails',
		component: lazy(
			() => import( /* webpackChunkName: "emails" */ './InboxWrite' )
		),
	} );
}
