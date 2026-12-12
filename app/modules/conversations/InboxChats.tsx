/**
 * The Inbox's Chats tab: the conversations a person is part of, with
 * what is unread in each — the threads themselves, not a notification per
 * message, which is what an inbox of chats is in every app people use.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { Link } from '@tanstack/react-router';
import { can, getBoot } from '@cliezoo/data';
import { Button, ErrorState, Skeleton } from '@cliezoo/ui';
import { ConversationList, NoConversations } from './ConversationList';
import { NewThreadDialog } from './NewConversation';
import { Slot } from '../../packages/app/slot';
import { useInbox } from './useInbox';

export default function InboxChats() {
	const user = getBoot().user;
	const staff = 'staff' === user?.kind;
	// A client cannot message a colleague, but one whose portal says they
	// may take part can still start a conversation, and an empty inbox is
	// exactly where they would look for it.
	const canStart = staff
		? can.toggle( user, 'create_conversations' )
		: can.add( user, 'conversations' );
	const [ starting, setStarting ] = useState( false );
	const list = useInbox( { box: 'mine' } );
	const rows = ( list.data?.pages ?? [] ).flatMap( ( page ) => page.data );

	return (
		<div className="space-y-3">
			<div className="flex flex-wrap items-center justify-end gap-2">
				<Link
					to="/conversations"
					className="me-auto text-sm text-accent-fg hover:underline"
				>
					{ __( 'All conversations', 'cliezoo' ) }
				</Link>
				{ /* Team chat (Cliezoo Pro's): a message to colleagues. */ }
				{ staff && (
					<Slot
						name="conversations.start"
						variant="chip"
						props={ { size: 'sm' } }
					/>
				) }
			</div>
			<div className="overflow-hidden rounded-lg border border-line bg-raised">
				{ list.isPending && <Skeleton className="h-24" /> }
				{ list.isError && (
					<ErrorState
						error={ list.error }
						onRetry={ () => list.refetch() }
					/>
				) }
				{ list.isSuccess && ! rows.length && (
					<NoConversations
						actions={
							canStart && (
								<Button
									size="sm"
									variant="primary"
									onPress={ () => setStarting( true ) }
								>
									{ __( 'New conversation', 'cliezoo' ) }
								</Button>
							)
						}
					/>
				) }
				{ !! rows.length && <ConversationList rows={ rows } /> }
			</div>
			{ list.hasNextPage && (
				<Button
					variant="ghost"
					isPending={ list.isFetchingNextPage }
					onPress={ () => list.fetchNextPage() }
				>
					{ __( 'Show more', 'cliezoo' ) }
				</Button>
			) }
			<NewThreadDialog
				key={ starting ? 'thread-open' : 'thread-shut' }
				isOpen={ starting }
				onOpenChange={ setStarting }
			/>
		</div>
	);
}
