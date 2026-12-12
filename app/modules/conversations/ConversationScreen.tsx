/**
 * One conversation: its messages, its files, and the box to write in.
 *
 * Opening it reads it — and reads what the bell said about it — so the
 * inbox and the thread never disagree about what is new. It is asked again
 * every twenty seconds while it is open; Free has no push connection, and a
 * thread that only moves when somebody reloads it is not a conversation.
 */
import { useEffect, useMemo, useRef, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Link, useParams, useSearch } from '@tanstack/react-router';
import { Files, MessageSquare, Pin, X } from 'lucide-react';
import {
	api,
	can,
	getBoot,
	keepPreviousData,
	useInfiniteQuery,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Alert,
	Avatar,
	Badge,
	Button,
	ErrorState,
	SearchField,
	Skeleton,
	Switch,
	Tab,
	TabList,
	TabPanel,
	Tabs,
	toast,
} from '@cliezoo/ui';
import { useDebounced } from '../../packages/app/useDebounced';
import { FavouriteButton } from '../../packages/app/FavouriteButton';
import { WatchButton } from '../../packages/app/WatchButton';
import { RecordIcon } from '../../packages/app/RecordIcon';
import { AttachmentsPanel } from '../../packages/app/record/AttachmentsPanel';
import { Slot } from '../../packages/app/slot';
import { Composer } from '../../packages/app/composer/Composer';
import {
	MessageItem,
	type Message,
} from '../../packages/app/composer/MessageItem';
import { PageHeader } from '../../shell/Page';
import {
	recordLocation,
	messagesSubtitle,
} from '../../packages/app/record/RecordLocation';
import { titleOf } from './ConversationList';
import { ConversationMenu, MoveMessagesDialog } from './ConversationMenu';
import { RepliesPanel, Scheduled, SeenBy } from './Thread';
import { REFRESH } from './useInbox';
import type { Conversation, ThreadPage } from './types';

interface Filters {
	q: string;
	pinned: boolean;
	notes: boolean;
	files: boolean;
}

/** The look of a tab: the Inbox's, so both read the same. */
const TAB =
	'flex cursor-default items-center gap-1.5 whitespace-nowrap border-b-2 border-transparent px-2.5 pb-2.5 pt-1 text-sm font-medium text-muted outline-none hover:text-fg data-[focus-visible]:outline-2 data-[focus-visible]:outline-focus data-[selected]:border-accent data-[selected]:text-fg';

const NONE: Filters = { q: '', pinned: false, notes: false, files: false };

/**
 * What each priority is called.
 */
const PRIORITY = (): Record< string, string > => ( {
	urgent: __( 'Urgent', 'cliezoo' ),
	high: __( 'High', 'cliezoo' ),
	low: __( 'Low', 'cliezoo' ),
} );

/**
 * What a thread with nothing in it says.
 *
 * "Say the first thing below" sat directly above "This conversation is
 * closed.", which is two screens arguing with each other.
 *
 * @param filtered Whether a search or a filter is narrowing the thread.
 * @param mayWrite Whether this reader may say anything here.
 */
export function nothingShown( filtered: boolean, mayWrite: boolean ): string {
	if ( filtered ) {
		return __( 'Nothing matches.', 'cliezoo' );
	}
	return mayWrite
		? __( 'Nothing said yet. Say the first thing below.', 'cliezoo' )
		: __( 'Nothing was ever said here.', 'cliezoo' );
}

export default function ConversationScreen() {
	const { uid } = useParams( { strict: false } ) as { uid: string };
	return <OneConversation key={ uid } uid={ uid } />;
}

/**
 * The page of one conversation.
 *
 * @param root0     Props.
 * @param root0.uid Conversation uid.
 */
/**
 * The faces of the people in a conversation.
 *
 * An avatar is decoration and is aria-hidden wherever it appears, so a list
 * of nothing but avatars is a list of empty rows — five of them, under a
 * heading that promised people. The names go in the items; the pictures
 * stay pictures.
 *
 * @param root0        Props.
 * @param root0.people Who is in it.
 */
export function PeopleStrip( {
	people,
}: {
	people: Array< { uid: string; label: string } >;
} ) {
	return (
		<ul
			className="me-1 hidden -space-x-1.5 sm:flex"
			aria-label={ __( 'People in it', 'cliezoo' ) }
		>
			{ people.slice( 0, 5 ).map( ( person ) => (
				<li key={ person.uid } title={ person.label }>
					<span className="sr-only">{ person.label }</span>
					<Avatar name={ person.label } size="xs" />
				</li>
			) ) }
		</ul>
	);
}

function OneConversation( { uid }: { uid: string } ) {
	const search = useSearch( { strict: false } ) as { message?: string };
	const queries = useQueryClient();
	const user = getBoot().user;
	const staff = 'staff' === user?.kind;
	const [ tab, setTab ] = useState< 'messages' | 'files' >( 'messages' );
	const [ filters, setFilters ] = useState< Filters >( NONE );
	const [ thread, setThread ] = useState< Message | null >( null );
	const [ selecting, setSelecting ] = useState( false );
	const [ chosen, setChosen ] = useState< string[] >( [] );
	const [ moving, setMoving ] = useState( false );
	const bottom = useRef< HTMLDivElement >( null );
	const landed = useRef( false );
	const lastSeen = useRef( '' );
	const filtered =
		!! filters.q.trim() || filters.pinned || filters.notes || filters.files;

	const conversation = useQuery( {
		queryKey: [ 'conversations', 'one', uid ],
		refetchInterval: REFRESH,
		queryFn: async () =>
			( await api.get< Conversation >( `/conversations/${ uid }` ) ).data,
	} );

	// Searching waits for the typing to stop, and what is on screen
	// stays there meanwhile: a key per character empties the thread
	// behind a skeleton and flashes "Nothing matches." between letters.
	const searching = useDebounced( filters.q.trim() );
	const query = {
		...( searching ? { q: searching } : {} ),
		...( filters.pinned ? { pinned: true } : {} ),
		...( filters.notes ? { notes: true } : {} ),
		...( filters.files ? { files: true } : {} ),
	};
	const messages = useInfiniteQuery( {
		queryKey: [ 'conversations', uid, 'messages', query ],
		initialPageParam: null as string | null,
		placeholderData: keepPreviousData,
		refetchInterval: REFRESH,
		queryFn: ( { pageParam, signal } ) =>
			api.get< Message[] >(
				`/conversations/${ uid }/messages`,
				{ ...query, limit: 50, cursor: pageParam ?? undefined },
				signal
			) as unknown as Promise< ThreadPage >,
		getNextPageParam: ( last ) =>
			last.meta?.has_more ? ( last.meta.next_cursor ?? null ) : null,
	} );

	const pinned = useQuery( {
		queryKey: [ 'conversations', uid, 'pinned' ],
		enabled: ! filtered,
		refetchInterval: REFRESH,
		queryFn: async () =>
			(
				await api.get< Message[] >(
					`/conversations/${ uid }/messages`,
					{
						pinned: true,
						limit: 6,
					}
				)
			).data,
	} );

	const pages = useMemo(
		() => messages.data?.pages ?? [],
		[ messages.data ]
	);
	const first = pages[ 0 ];
	// Newest first from the server; oldest at the top on the page.
	const shown = useMemo(
		() =>
			pages
				.flatMap( ( page ) => page.data )
				.slice()
				.reverse(),
		[ pages ]
	);
	const newest = first?.data[ 0 ];

	const refresh = () =>
		queries.invalidateQueries( { queryKey: [ 'conversations' ] } );

	// Reading it, whenever something new arrives while it is open.
	useEffect( () => {
		if ( ! newest?.uid || filtered ) {
			return;
		}
		api.post( `/conversations/${ uid }/read` )
			.then( () => {
				queries.invalidateQueries( {
					queryKey: [ 'conversations', 'counts' ],
				} );
				queries.invalidateQueries( { queryKey: [ 'notifications' ] } );
			} )
			.catch( () => undefined );
	}, [ uid, newest?.uid, filtered, queries ] );

	// Where the page opens, once the messages are there: at the message a
	// link points to — in its replies, when it is one — or at the newest.
	useEffect( () => {
		if ( landed.current || ! shown.length ) {
			return;
		}
		landed.current = true;
		lastSeen.current = newest?.uid ?? '';
		const atEnd = () => bottom.current?.scrollIntoView( { block: 'end' } );
		const here = search.message
			? shown.find( ( one ) => one.uid === search.message )
			: undefined;
		if ( here ) {
			document
				.getElementById( `message-${ here.uid }` )
				?.scrollIntoView( { block: 'center' } );
			return;
		}
		atEnd();
		if ( search.message ) {
			api.get< Message >( `/comments/${ search.message }` )
				.then( async ( found ) => {
					if ( found.data.reply_to ) {
						const top = await api.get< Message >(
							`/comments/${ found.data.reply_to }`
						);
						setThread( top.data );
					}
				} )
				.catch( () => undefined );
		}
	}, [ shown, newest?.uid, search.message ] );

	// Something new while it is open: bring it into view.
	useEffect( () => {
		if (
			landed.current &&
			newest?.uid &&
			newest.uid !== lastSeen.current
		) {
			lastSeen.current = newest.uid;
			bottom.current?.scrollIntoView( { block: 'end' } );
		}
	}, [ newest?.uid ] );

	if ( conversation.isError ) {
		return (
			<div className="p-4">
				<ErrorState
					error={ conversation.error }
					onRetry={ () => conversation.refetch() }
				/>
			</div>
		);
	}
	if ( ! conversation.data ) {
		return (
			<div className="space-y-3 p-4">
				<Skeleton className="h-10" />
				<Skeleton className="h-64" />
			</div>
		);
	}

	const row = conversation.data;
	const title = titleOf( row );
	const closed = 'closed' === row.status;
	// Closed to everybody but the team — and, for a client, only where
	// their own portal says they may take part. The server holds the same
	// line, so a composer they cannot use is a refusal waiting to happen.
	const mayWrite =
		( ! closed || staff ) && can.add( getBoot().user, 'conversations' );
	const pin = ( message: Message ) => ( next: boolean ) =>
		api
			.post( `/conversations/${ uid }/messages/${ message.uid }/pin`, {
				pinned: next,
			} )
			.then( refresh )
			.catch( ( error: unknown ) =>
				toast.error( ( error as ApiError ).message )
			);

	return (
		<>
			<Tabs
				selectedKey={ tab }
				onSelectionChange={ ( key: unknown ) =>
					setTab( 'files' === key ? 'files' : 'messages' )
				}
			>
				<PageHeader
					title={
						<span className="flex min-w-0 items-center gap-2">
							<RecordIcon
								name={ row.icon }
								fallback="message"
								color={ row.color }
								className="shrink-0"
							/>
							<span className="truncate">{ title }</span>
						</span>
					}
					breadcrumb={ recordLocation( row, 'conversations' ) }
					meta={
						row.messages
							? messagesSubtitle( row.messages )
							: undefined
					}
					actions={
						<>
							<PeopleStrip people={ row.people } />
							<WatchButton
								type="conversations"
								uid={ uid }
								label={ title }
							/>
							{ staff && (
								<FavouriteButton
									type="conversations"
									uid={ uid }
									label={ title }
								/>
							) }
							<ConversationMenu
								conversation={ row }
								staff={ staff }
								onChanged={ refresh }
								onMoveMessages={ () => {
									setTab( 'messages' );
									setChosen( [] );
									setSelecting( true );
								} }
							/>
						</>
					}
				>
					<div className="flex flex-wrap items-center gap-2 pb-2 text-xs text-muted">
						{ !! row.number && (
							<span className="tabular-nums">{ row.number }</span>
						) }
						<Badge tone={ closed ? 'neutral' : 'success' }>
							{ closed
								? __( 'Closed', 'cliezoo' )
								: __( 'Open', 'cliezoo' ) }
						</Badge>
						{ !! row.priority && 'normal' !== row.priority && (
							<Badge
								tone={
									'urgent' === row.priority
										? 'danger'
										: 'warning'
								}
							>
								{ PRIORITY()[ row.priority ] ?? row.priority }
							</Badge>
						) }
						{ !! row.owner && (
							<span>
								{ sprintf(
									/* translators: %s: a person. */
									__( 'Looked after by %s', 'cliezoo' ),
									row.owner.label
								) }
							</span>
						) }
						{ !! row.tags?.length && (
							<ul
								className="flex flex-wrap gap-1"
								aria-label={ __( 'Tags', 'cliezoo' ) }
							>
								{ row.tags.map( ( tag ) => (
									<li key={ tag }>
										<Badge tone="neutral">{ tag }</Badge>
									</li>
								) ) }
							</ul>
						) }
						{ 'direct' === row.kind && (
							<Badge tone="neutral">
								{ __( 'Only the people in it', 'cliezoo' ) }
							</Badge>
						) }
						{ !! row.client && (
							<Link
								to="/clients/$uid"
								params={ { uid: row.client.uid } }
								className="hover:underline"
							>
								{ row.client.label }
							</Link>
						) }
						{ !! row.project && (
							<Link
								to="/projects/$uid"
								params={ { uid: row.project.uid } }
								className="hover:underline"
							>
								{ row.project.label }
							</Link>
						) }
						{ row.me.muted && (
							<Badge tone="neutral">
								{ __( 'Muted', 'cliezoo' ) }
							</Badge>
						) }
					</div>
					<TabList
						aria-label={ __( 'Conversation', 'cliezoo' ) }
						className="-mb-px flex gap-1"
					>
						<Tab id="messages" className={ TAB }>
							<MessageSquare size={ 14 } aria-hidden="true" />
							{ __( 'Messages', 'cliezoo' ) }
						</Tab>
						<Tab id="files" className={ TAB }>
							<Files size={ 14 } aria-hidden="true" />
							{ __( 'Files', 'cliezoo' ) }
						</Tab>
					</TabList>
				</PageHeader>

				{ /* A panel each, named by its tab: one panel wearing
			     whichever id was selected left the other tab pointing at
			     an element that did not exist. React Aria draws only the
			     panel that is open, so this costs nothing. */ }
				<TabPanel id="files">
					<div className="mx-auto max-w-3xl p-4">
						<AttachmentsPanel
							type="conversations"
							uid={ uid }
							canWrite={ false }
						/>
					</div>
				</TabPanel>

				<TabPanel id="messages">
					<div className="mx-auto flex max-w-3xl flex-col gap-3 p-4">
						{ !! row.archived && (
							<Alert tone="warning">
								{ __(
									'This conversation is archived for everyone. Unarchive it from the … menu to bring it back into the lists.',
									'cliezoo'
								) }
							</Alert>
						) }
						<div className="flex flex-wrap items-center gap-3">
							<SearchField
								label={ __(
									'Search this conversation',
									'cliezoo'
								) }
								placeholder={ __(
									'Search this conversation',
									'cliezoo'
								) }
								className="min-w-48 flex-1"
								value={ filters.q }
								onChange={ ( q: string ) =>
									setFilters( ( now ) => ( { ...now, q } ) )
								}
							/>
							<Switch
								isSelected={ filters.pinned }
								onChange={ ( on: boolean ) =>
									setFilters( ( now ) => ( {
										...now,
										pinned: on,
									} ) )
								}
							>
								{ __( 'Pinned', 'cliezoo' ) }
							</Switch>
							<Switch
								isSelected={ filters.files }
								onChange={ ( on: boolean ) =>
									setFilters( ( now ) => ( {
										...now,
										files: on,
									} ) )
								}
							>
								{ __( 'With files', 'cliezoo' ) }
							</Switch>
							{ staff && (
								<Switch
									isSelected={ filters.notes }
									onChange={ ( on: boolean ) =>
										setFilters( ( now ) => ( {
											...now,
											notes: on,
										} ) )
									}
								>
									{ __( 'Notes only', 'cliezoo' ) }
								</Switch>
							) }
							{ filtered && (
								<Button
									size="sm"
									variant="ghost"
									icon={
										<X size={ 13 } aria-hidden="true" />
									}
									onPress={ () => setFilters( NONE ) }
								>
									{ __( 'Show everything', 'cliezoo' ) }
								</Button>
							) }
						</div>

						{ ! filtered && pinned.isError && (
							<ErrorState
								error={ pinned.error }
								onRetry={ () => pinned.refetch() }
							/>
						) }
						{ ! filtered && !! pinned.data?.length && (
							<section
								aria-labelledby="pinned-heading"
								className="rounded-lg border border-line bg-raised p-2"
							>
								<h3
									id="pinned-heading"
									className="flex items-center gap-1.5 px-2 text-xs font-semibold text-muted"
								>
									<Pin size={ 12 } aria-hidden="true" />
									{ __( 'Pinned', 'cliezoo' ) }
								</h3>
								{ pinned.data.slice( 0, 5 ).map( ( one ) => (
									<MessageItem
										key={ one.uid }
										message={ one }
										onChanged={ refresh }
										onPin={ staff ? pin( one ) : undefined }
										canModerate={ staff }
									/>
								) ) }
								{ pinned.data.length > 5 && (
									<Button
										size="sm"
										variant="ghost"
										onPress={ () =>
											setFilters( ( now ) => ( {
												...now,
												pinned: true,
											} ) )
										}
									>
										{ __(
											'Show every pinned message',
											'cliezoo'
										) }
									</Button>
								) }
							</section>
						) }

						{ selecting && (
							<div className="sticky top-0 z-10 flex flex-wrap items-center gap-2 rounded-lg border border-accent bg-accent-subtle p-2 text-sm">
								<span className="flex-1">
									{ sprintf(
										/* translators: %d: how many messages are chosen. */
										_n(
											'%d message chosen',
											'%d messages chosen',
											chosen.length,
											'cliezoo'
										),
										chosen.length
									) }
								</span>
								<Button
									size="sm"
									variant="primary"
									isDisabled={ ! chosen.length }
									onPress={ () => setMoving( true ) }
								>
									{ __( 'Move them…', 'cliezoo' ) }
								</Button>
								<Button
									size="sm"
									variant="ghost"
									onPress={ () => setSelecting( false ) }
								>
									{ __( 'Cancel', 'cliezoo' ) }
								</Button>
							</div>
						) }

						{ messages.isPending && <Skeleton className="h-48" /> }
						{ messages.isError && (
							<ErrorState
								error={ messages.error }
								onRetry={ () => messages.refetch() }
							/>
						) }
						{ messages.hasNextPage && (
							<Button
								variant="ghost"
								className="self-center"
								isPending={ messages.isFetchingNextPage }
								onPress={ () => messages.fetchNextPage() }
							>
								{ __( 'Show earlier messages', 'cliezoo' ) }
							</Button>
						) }
						{ messages.isSuccess && ! shown.length && (
							<p className="py-8 text-center text-sm text-muted">
								{ nothingShown( filtered, mayWrite ) }
							</p>
						) }

						<ol
							className="space-y-1"
							aria-label={ __( 'Messages', 'cliezoo' ) }
						>
							{ shown.map( ( one ) => (
								<li key={ one.uid }>
									<MessageItem
										message={ one }
										onChanged={ refresh }
										onReply={ () => setThread( one ) }
										onPin={ staff ? pin( one ) : undefined }
										canModerate={ staff }
										highlight={ search.message === one.uid }
										selecting={ selecting }
										selected={ chosen.includes( one.uid ) }
										onSelect={ ( on ) =>
											setChosen( ( list ) =>
												on
													? [ ...list, one.uid ]
													: list.filter(
															( x ) =>
																x !== one.uid
														)
											)
										}
									/>
								</li>
							) ) }
						</ol>

						{ ! filtered && (
							<SeenBy
								seen={ first?.seen ?? [] }
								latest={ newest?.created_at }
							/>
						) }

						<Scheduled
							uid={ uid }
							waiting={ first?.scheduled ?? [] }
							onChanged={ refresh }
						/>

						<Slot
							name="conversation.thread"
							variant="chip"
							props={ { conversation: uid } }
						/>

						<div ref={ bottom } />
						{ mayWrite ? (
							<Composer
								key={ `conversations:${ uid }` }
								type="conversations"
								uid={ uid }
								canNote={ staff && 'direct' !== row.kind }
								canSchedule
								draftKey={ `conversations:${ uid }` }
								onSend={ async ( message ) => {
									await api.post(
										`/conversations/${ uid }/messages`,
										message
									);
									// The message is sent; the lists catch up
									// behind it, so the box is free at once.
									refresh();
								} }
							/>
						) : (
							<Alert tone="info">
								{ __(
									'This conversation is closed. Start a new one to say something else.',
									'cliezoo'
								) }
							</Alert>
						) }
					</div>
				</TabPanel>
			</Tabs>

			{ /*
			 * Outside the tabs, not inside them. React Aria builds a tab
			 * collection by rendering its children, so anything in there
			 * that is not a tab or a panel is rendered a second time — and
			 * an overlay rendered twice leaves an inert copy of itself over
			 * the page, swallowing every click meant for the real one.
			 */ }
			{ !! thread && (
				<RepliesPanel
					key={ thread.uid }
					uid={ uid }
					top={ thread }
					canNote={ staff && 'direct' !== row.kind }
					canModerate={ staff }
					onOpenChange={ ( open ) => ! open && setThread( null ) }
					onChanged={ refresh }
				/>
			) }

			{ moving && (
				<MoveMessagesDialog
					from={ row }
					messages={ chosen }
					isOpen
					onOpenChange={ setMoving }
					onMoved={ () => {
						setMoving( false );
						setSelecting( false );
						setChosen( [] );
						refresh();
					} }
				/>
			) }
		</>
	);
}
