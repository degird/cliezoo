/**
 * Conversations: every thread a person is part of, newest movement first.
 *
 * The boxes are the questions people ask of an inbox — what is mine, what
 * is new, what is between me and one colleague, and where did the thing I
 * put away go — and each shows how many have something new in them.
 */
import { useState } from 'react';
import { useCreating } from '../../packages/app/useAskedToCreate';
import { useDebounced } from '../../packages/app/useDebounced';
import { __ } from '@wordpress/i18n';
import { Plus } from 'lucide-react';
import { can, getBoot } from '@cliezoo/data';
import {
	Button,
	ErrorState,
	SearchField,
	Select,
	Skeleton,
	cx,
} from '@cliezoo/ui';
import { PageHeader } from '../../shell/Page';
import { Slot, useSlotHasFills } from '../../packages/app/slot';
import { ConversationList, NoConversations } from './ConversationList';
import { NewThreadDialog } from './NewConversation';
import { useInbox, useUnreadCounts, type InboxQuery } from './useInbox';

type Box = 'mine' | 'unread' | 'direct' | 'all' | 'archived';

/**
 * The boxes, for the person reading.
 *
 * @param staff Whether they are on the team.
 * @param chats Whether there is team chat (Cliezoo Pro's).
 */
function boxes(
	staff: boolean,
	chats: boolean
): Array< { id: Box; label: string } > {
	return [
		{ id: 'mine', label: __( 'Mine', 'cliezoo' ) },
		{ id: 'unread', label: __( 'Unread', 'cliezoo' ) },
		// Direct messages, where there is team chat to send them with.
		...( staff && chats
			? [ { id: 'direct' as Box, label: __( 'Direct', 'cliezoo' ) } ]
			: [] ),
		{ id: 'all', label: __( 'All', 'cliezoo' ) },
		{ id: 'archived', label: __( 'Archived', 'cliezoo' ) },
	];
}

/**
 * What a box asks the server.
 *
 * @param box    The box.
 * @param status Open, closed or either.
 * @param q      Search.
 */
export function inboxQuery( box: Box, status: string, q: string ): InboxQuery {
	return {
		box: 'direct' === box ? 'mine' : box,
		...( 'direct' === box ? { kind: 'direct' as const } : {} ),
		...( status ? { status: status as InboxQuery[ 'status' ] } : {} ),
		...( q.trim() ? { q: q.trim() } : {} ),
	};
}

export default function ConversationsScreen() {
	const user = getBoot().user;
	const staff = 'staff' === user?.kind;
	// A client whose portal shows Conversations read-only may not start
	// one either; "not staff" was not the question.
	const canStart = staff
		? can.toggle( user, 'create_conversations' )
		: can.add( user, 'conversations' );
	const [ box, setBox ] = useState< Box >( 'mine' );
	const [ status, setStatus ] = useState( '' );
	const [ q, setQ ] = useState( '' );
	const chats = useSlotHasFills( 'conversations.start' );
	const [ adding, setAdding ] = useCreating< '' | 'thread' >( 'thread', '' );

	// The list is asked once the typing stops, not once a character.
	const list = useInbox( inboxQuery( box, status, useDebounced( q ) ) );
	const counts = useUnreadCounts();
	const rows = ( list.data?.pages ?? [] ).flatMap( ( page ) => page.data );
	const badge: Partial< Record< Box, number > > = {
		unread: counts.data?.unread,
		direct: counts.data?.direct,
	};

	return (
		<>
			<PageHeader
				title={ __( 'Conversations', 'cliezoo' ) }
				actions={
					<>
						{ /* Team chat (Cliezoo Pro's): a message to colleagues. */ }
						{ staff && (
							<Slot name="conversations.start" variant="chip" />
						) }
						{ canStart && (
							<Button
								variant="primary"
								icon={ <Plus size={ 15 } aria-hidden="true" /> }
								onPress={ () => setAdding( 'thread' ) }
							>
								{ __( 'New conversation', 'cliezoo' ) }
							</Button>
						) }
					</>
				}
			/>

			<div className="space-y-3 p-4">
				<div className="flex flex-wrap items-center gap-2">
					<div
						role="group"
						aria-label={ __( 'Which conversations', 'cliezoo' ) }
						className="flex flex-wrap gap-1"
					>
						{ boxes( staff, chats ).map( ( one ) => (
							<Button
								key={ one.id }
								size="sm"
								variant={ box === one.id ? 'primary' : 'ghost' }
								aria-pressed={ box === one.id }
								onPress={ () => setBox( one.id ) }
							>
								{ one.label }
								{ !! badge[ one.id ] && (
									<span
										className={ cx(
											'ms-1 rounded-full px-1.5 text-xs',
											box === one.id
												? 'bg-white/20'
												: 'bg-danger text-white dark:text-bg'
										) }
									>
										{ badge[ one.id ] }
									</span>
								) }
							</Button>
						) ) }
					</div>
					<div className="ms-auto flex flex-wrap items-center gap-2">
						{ /* Named for screen readers like the other toolbar
						     selects, so it lines up with the search box beside
						     it; wide enough to show "Open or closed" whole. */ }
						<Select
							aria-label={ __( 'Status', 'cliezoo' ) }
							className="w-44"
							selectedKey={ status || 'any' }
							onSelectionChange={ ( key: unknown ) =>
								setStatus( 'any' === key ? '' : String( key ) )
							}
							items={ [
								{
									id: 'any',
									label: __( 'Open or closed', 'cliezoo' ),
								},
								{ id: 'open', label: __( 'Open', 'cliezoo' ) },
								{
									id: 'closed',
									label: __( 'Closed', 'cliezoo' ),
								},
							] }
						/>
						<SearchField
							label={ __( 'Search conversations', 'cliezoo' ) }
							placeholder={ __(
								'Search conversations',
								'cliezoo'
							) }
							value={ q }
							onChange={ setQ }
						/>
					</div>
				</div>

				<div className="overflow-hidden rounded-lg border border-line bg-raised">
					{ list.isPending && (
						<div className="space-y-2 p-3">
							<Skeleton className="h-12" />
							<Skeleton className="h-12" />
							<Skeleton className="h-12" />
						</div>
					) }
					{ list.isError && (
						<ErrorState
							error={ list.error }
							onRetry={ () => list.refetch() }
						/>
					) }
					{ list.isSuccess && ! rows.length && (
						<NoConversations
							narrowed={ !! q.trim() || !! status }
							actions={
								canStart && (
									<Button
										size="sm"
										variant="primary"
										onPress={ () => setAdding( 'thread' ) }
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
			</div>

			<NewThreadDialog
				key={ 'thread' === adding ? 'thread-open' : 'thread-shut' }
				isOpen={ 'thread' === adding }
				onOpenChange={ ( open ) => setAdding( open ? 'thread' : '' ) }
			/>
		</>
	);
}
