/**
 * The inbox query, shared by every list of conversations.
 *
 * Asked again every twenty seconds while the page is visible. Free has no
 * push connection (typing indicators and instant delivery are what Pro's
 * push transport is for), and a thread that only updates when somebody
 * reloads it is not a conversation.
 */
import {
	keepPreviousData,
	api,
	useInfiniteQuery,
	useQuery,
} from '@cliezoo/data';
import type { Conversation } from './types';

export const REFRESH = 20_000;

export interface InboxQuery {
	box?: 'mine' | 'unread' | 'all' | 'archived';
	kind?: 'thread' | 'direct';
	status?: 'open' | 'closed';
	client?: string;
	project?: string;
	q?: string;
}

/**
 * A page-at-a-time list of conversations.
 *
 * @param query What to list.
 * @param limit How many per page.
 */
export function useInbox( query: InboxQuery, limit = 30 ) {
	return useInfiniteQuery( {
		queryKey: [ 'conversations', 'inbox', query ],
		initialPageParam: null as string | null,
		// What is on screen stays while the next answer is on its way:
		// the inbox is searched a character at a time.
		placeholderData: keepPreviousData,
		refetchInterval: REFRESH,
		queryFn: ( { pageParam, signal } ) =>
			api.get< Conversation[] >(
				'/conversations/inbox',
				{
					...query,
					limit,
					cursor: pageParam ?? undefined,
				},
				signal
			),
		getNextPageParam: ( last ) =>
			last.meta?.has_more
				? ( ( last.meta.next_cursor as string ) ?? null )
				: null,
	} );
}

/**
 * How many threads have something new: all of them, and the direct ones.
 */
export function useUnreadCounts() {
	return useQuery( {
		queryKey: [ 'conversations', 'counts' ],
		refetchInterval: REFRESH,
		queryFn: async () =>
			(
				await api.get< { unread: number; direct: number } >(
					'/conversations/counts'
				)
			).data,
	} );
}
