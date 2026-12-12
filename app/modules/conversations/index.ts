/**
 * The Conversations module's registrations: the inbox of threads, one
 * thread, the Conversations tab of a client and a project, and the
 * commands to start one.
 */
import { lazy } from 'react';
import { __ } from '@wordpress/i18n';
import { can } from '@cliezoo/data';
import { MessageSquare } from 'lucide-react';
import {
	registerCommand,
	registerNavItems,
	registerRecordLink,
	registerRecordTabs,
	registerRoutes,
	registerSlotFill,
} from '../../packages/app/registry';

export function registerConversations(): void {
	registerRoutes( [
		{
			path: '/conversations',
			title: __( 'Conversations', 'cliezoo' ),
			module: 'conversations',
			// A client reads and writes here too.
			audience: 'all',
			component: () =>
				import(
					/* webpackChunkName: "conversations" */ './ConversationsScreen'
				),
		},
		{
			path: '/conversations/$uid',
			title: __( 'Conversation', 'cliezoo' ),
			module: 'conversations',
			// A client reads and writes here too.
			audience: 'all',
			component: () =>
				import(
					/* webpackChunkName: "conversations" */ './ConversationScreen'
				),
		},
	] );

	// An older address a client may still have. It is titled the one name
	// these are given: a message is what is said in a conversation, and
	// calling the list of them Messages made the word mean both.
	registerRoutes( [
		{
			path: '/messages',
			title: __( 'Conversations', 'cliezoo' ),
			module: 'conversations',
			audience: 'all',
			redirectTo: () => ( { to: '/conversations' } ),
		},
	] );

	registerNavItems( [
		{
			id: 'conversations',
			label: __( 'Conversations', 'cliezoo' ),
			to: '/conversations',
			icon: MessageSquare,
			group: 'work',
			order: 15,
			module: 'conversations',
			// A client talks to the people working for them here.
			audience: 'all',
		},
	] );

	registerRecordLink( 'conversations', ( uid ) => `/conversations/${ uid }` );

	const tab = lazy(
		() =>
			import(
				/* webpackChunkName: "conversations" */ './ConversationsTab'
			)
	);
	registerRecordTabs( [
		{
			id: 'clients.conversations',
			type: 'clients',
			label: __( 'Conversations', 'cliezoo' ),
			order: 15,
			module: 'conversations',
			audience: 'all',
			component: tab,
		},
		{
			id: 'projects.conversations',
			type: 'projects',
			label: __( 'Conversations', 'cliezoo' ),
			order: 15,
			module: 'conversations',
			audience: 'all',
			component: tab,
		},
	] );

	// The Inbox's Chats tab lists the conversations themselves, with what
	// is unread in each, rather than a notification per message.
	registerSlotFill( 'inbox.chats', {
		id: 'conversations.inbox-chats',
		module: 'conversations',
		component: lazy(
			() =>
				import( /* webpackChunkName: "conversations" */ './InboxChats' )
		),
	} );

	registerCommand( [
		{
			id: 'conversations.open',
			label: __( 'Conversations', 'cliezoo' ),
			group: __( 'Go to', 'cliezoo' ),
			keywords: [ 'message', 'chat', 'thread', 'inbox', 'talk' ],
			run: ( { navigate } ) => navigate( '/conversations' ),
		},
	] );
	registerCommand( {
		id: 'conversations.new',
		label: __( 'New conversation', 'cliezoo' ),
		group: 'create',
		keywords: [ 'message', 'thread', 'chat' ],
		// No client holds a staff toggle, so gating on one alone hid
		// this from every client, including the ones whose portal says
		// they may take part.
		visible: ( boot ) =>
			'client' === boot.user?.kind
				? can.add( boot.user, 'conversations' )
				: can.toggle( boot.user, 'create_conversations' ),
		run: ( { navigate } ) => navigate( '/conversations?new=1' ),
	} );
}
