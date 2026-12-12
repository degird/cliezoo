/**
 * A list of conversations, newest movement first.
 *
 * The same rows everywhere a list of threads appears — the inbox, a
 * client's Conversations tab, the conversations tab of the Inbox — so an unread
 * thread looks unread in all of them: bold, with the count beside it, and
 * with the word "unread" for anybody who cannot see bold.
 */
import type { ReactNode } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Link } from '@tanstack/react-router';
import { MessageSquare, Users } from 'lucide-react';
import { formatRelative, getBoot } from '@cliezoo/data';
import { Badge, EmptyState, cx } from '@cliezoo/ui';
import { RecordIcon } from '../../packages/app/RecordIcon';
import type { Conversation } from './types';

/**
 * What a thread is called for the person reading it. A message between two
 * people is called after the other one — from each side, a different name
 * — while a group chat keeps the name it was given.
 *
 * @param one The thread.
 */
export function titleOf( one: Conversation ): string {
	if ( 'direct' !== one.kind || one.people.length > 2 ) {
		return one.title;
	}
	const me = getBoot().user?.uid;
	const others = one.people
		.filter( ( person ) => person.uid !== me )
		.map( ( person ) => person.label );
	return others.length ? others.join( ', ' ) : one.title;
}

export function ConversationList( {
	rows,
	current,
	compact = false,
}: {
	rows: Conversation[];
	/** The thread open beside the list, if any. */
	current?: string;
	compact?: boolean;
} ) {
	return (
		<ul className="divide-y divide-line">
			{ rows.map( ( one ) => {
				const unread = one.unread > 0;
				return (
					<li key={ one.uid }>
						<Link
							to="/conversations/$uid"
							params={ { uid: one.uid } }
							aria-current={
								current === one.uid ? 'page' : undefined
							}
							className={ cx(
								'flex gap-3 px-3 py-2.5 hover:bg-sunken focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-focus',
								current === one.uid && 'bg-accent-subtle'
							) }
						>
							{ 'direct' === one.kind ? (
								<Users
									size={ 18 }
									aria-hidden="true"
									className="mt-0.5 shrink-0 text-subtle"
								/>
							) : (
								<RecordIcon
									name={ one.icon }
									fallback="message"
									color={ one.color }
									className="mt-0.5 shrink-0"
								/>
							) }
							<div className="min-w-0 flex-1">
								<p className="flex items-center gap-2">
									<span
										className={ cx(
											'min-w-0 flex-1 truncate text-sm',
											unread
												? 'font-semibold text-fg'
												: 'text-fg'
										) }
									>
										{ unread && (
											<span className="sr-only">
												{ __(
													'Unread:',
													'cliezoo'
												) }{ ' ' }
											</span>
										) }
										{ titleOf( one ) }
									</span>
									{ !! one.last?.at && (
										<time
											dateTime={ one.last.at }
											className="shrink-0 text-xs text-subtle"
										>
											{ formatRelative( one.last.at ) }
										</time>
									) }
								</p>
								{ ! compact &&
									( one.client || one.project ) && (
										<p className="truncate text-xs text-subtle">
											{ [
												one.client?.label,
												one.project?.label,
											]
												.filter( Boolean )
												.join( ' · ' ) }
										</p>
									) }
								<p className="flex items-center gap-2">
									<span
										className={ cx(
											'min-w-0 flex-1 truncate text-xs',
											unread ? 'text-fg' : 'text-muted'
										) }
									>
										{ one.last
											? sprintf(
													/* translators: 1: a person, 2: what they said. */
													__(
														'%1$s: %2$s',
														'cliezoo'
													),
													one.last.by?.label ??
														__(
															'Somebody',
															'cliezoo'
														),
													one.last.text ||
														__(
															'sent a file',
															'cliezoo'
														)
												)
											: __(
													'Nothing said yet',
													'cliezoo'
												) }
									</span>
									{ 'closed' === one.status && (
										<Badge tone="neutral">
											{ __( 'Closed', 'cliezoo' ) }
										</Badge>
									) }
									{ unread && (
										<span
											className="min-w-5 shrink-0 rounded-full bg-danger px-1.5 text-center text-xs font-semibold text-white dark:text-bg"
											aria-label={ sprintf(
												/* translators: %d: how many unread messages. */
												_n(
													'%d unread message',
													'%d unread messages',
													one.unread,
													'cliezoo'
												),
												one.unread
											) }
										>
											{ one.unread > 99
												? '99+'
												: one.unread }
										</span>
									) }
								</p>
							</div>
						</Link>
					</li>
				);
			} ) }
		</ul>
	);
}

/**
 * The empty list, said the way this list is empty.
 *
 * "None here" and "none matching what you asked for" are different
 * sentences, and only one of them is about the workspace.
 *
 * @param root0          Props.
 * @param root0.narrowed Whether a search or a filter is on.
 * @param root0.actions  What can be done from here, if anything.
 */
export function NoConversations( {
	narrowed = false,
	actions,
}: {
	narrowed?: boolean;
	actions?: ReactNode;
} ) {
	return (
		<EmptyState
			icon={ <MessageSquare size={ 22 } aria-hidden="true" /> }
			title={
				narrowed
					? __( 'No conversations match', 'cliezoo' )
					: __( 'No conversations here', 'cliezoo' )
			}
			actions={ actions }
		>
			{ narrowed
				? __(
						'Nothing here matches what you searched for. Try fewer words, or widen the filter.',
						'cliezoo'
					)
				: __(
						'A conversation keeps everything said about one piece of work in one place.',
						'cliezoo'
					) }
		</EmptyState>
	);
}
