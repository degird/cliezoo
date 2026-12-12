/**
 * The parts of a conversation page that are about its messages: the
 * replies to one message, the messages waiting to be sent, and who has
 * read how far.
 */
import { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Clock, Send, Trash2 } from 'lucide-react';
import {
	api,
	can,
	formatRelative,
	formatTime,
	getBoot,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Alert,
	Button,
	ConfirmDialog,
	Dialog,
	ErrorState,
	Sheet,
	Skeleton,
	TextField,
	toast,
} from '@cliezoo/ui';
import { Composer } from '../../packages/app/composer/Composer';
import {
	MessageItem,
	type Message,
} from '../../packages/app/composer/MessageItem';
import { plain } from '../../packages/app/composer/markdown';
import { fromLocalInput } from '../../packages/app/composer/schedule';
import { senderZone } from '../../packages/app/composer/zone';
import { REFRESH } from './useInbox';
import type { Conversation, ThreadPage } from './types';

/**
 * Whether the reader may put another message into this conversation.
 *
 * Closed to everybody but the team, and only where the person may add
 * conversations at all. The server holds the same line, so a composer
 * they cannot use is a refusal waiting to happen.
 *
 * @param row The conversation, or nothing while it is on its way.
 */
export function mayWriteIn( row: Conversation | undefined ): boolean {
	const user = getBoot().user;
	const staff = 'staff' === user?.kind;
	return (
		( 'closed' !== row?.status || staff ) &&
		can.add( user, 'conversations' )
	);
}

/**
 * The replies to one message, beside the conversation.
 *
 * @param root0              Props.
 * @param root0.uid          Conversation uid.
 * @param root0.top          The message they answer.
 * @param root0.canNote      Whether the reader may write internal notes.
 * @param root0.canModerate  Whether the reader may take messages down.
 * @param root0.onOpenChange Opens and closes the panel.
 * @param root0.onChanged    Called after anything changes.
 */
export function RepliesPanel( {
	uid,
	top,
	canNote,
	canModerate,
	onOpenChange,
	onChanged,
}: {
	uid: string;
	top: Message;
	canNote: boolean;
	canModerate: boolean;
	onOpenChange: ( open: boolean ) => void;
	onChanged: () => void;
} ) {
	const queries = useQueryClient();
	// The same conversation the page behind is already holding, so this
	// reads from the cache rather than asking again. A closed conversation
	// hid the composer on the page and left a live one in here, and the
	// server refused everything typed into it.
	const conversation = useQuery( {
		queryKey: [ 'conversations', 'one', uid ],
		queryFn: async () =>
			( await api.get< Conversation >( `/conversations/${ uid }` ) ).data,
	} );
	const mayWrite = mayWriteIn( conversation.data );
	const key = [ 'conversations', uid, 'replies', top.uid ];
	const replies = useQuery( {
		queryKey: key,
		refetchInterval: REFRESH,
		queryFn: async () =>
			(
				await api.get< Message[] >(
					`/conversations/${ uid }/messages`,
					{
						thread: top.uid,
						limit: 100,
					}
				)
			).data,
	} );
	const refresh = () => {
		queries.invalidateQueries( { queryKey: key } );
		onChanged();
	};
	// Replies count as unread too, so reading them reads the thread.
	const latest = replies.data?.[ replies.data.length - 1 ]?.uid;
	useEffect( () => {
		if ( ! latest ) {
			return;
		}
		api.post( `/conversations/${ uid }/read` )
			.then( () =>
				queries.invalidateQueries( {
					queryKey: [ 'conversations', 'counts' ],
				} )
			)
			.catch( () => undefined );
	}, [ uid, latest, queries ] );

	return (
		<Sheet
			isOpen
			onOpenChange={ onOpenChange }
			width="md"
			title={ __( 'Replies', 'cliezoo' ) }
		>
			<div className="space-y-3">
				<MessageItem
					message={ top }
					onChanged={ refresh }
					canModerate={ canModerate }
				/>
				<div className="ms-6 space-y-1 border-s border-line ps-3">
					{ replies.isPending && <Skeleton className="h-12" /> }
					{ replies.isError && (
						<ErrorState
							error={ replies.error }
							onRetry={ () => replies.refetch() }
						/>
					) }
					{ ( replies.data ?? [] ).map( ( one ) => (
						<MessageItem
							key={ one.uid }
							message={ one }
							onChanged={ refresh }
							canModerate={ canModerate }
						/>
					) ) }
				</div>
				{ mayWrite ? (
					<Composer
						type="conversations"
						uid={ uid }
						canNote={ canNote }
						lockNote={ !! top.internal }
						draftKey={ `conversations:${ uid }:${ top.uid }` }
						placeholder={ __( 'Reply…', 'cliezoo' ) }
						// eslint-disable-next-line jsx-a11y/no-autofocus -- Opening the replies means answering.
						autoFocus
						onSend={ async ( message ) => {
							await api.post(
								`/conversations/${ uid }/messages`,
								{
									...message,
									// An answer to a note is a note: the
									// server refuses anything else, so say
									// it here too.
									internal:
										message.internal || !! top.internal,
									parent: top.uid,
								}
							);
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
		</Sheet>
	);
}

/**
 * The reader's own messages waiting to go, with what can be done to each.
 *
 * @param root0           Props.
 * @param root0.uid       Conversation uid.
 * @param root0.waiting   The messages.
 * @param root0.onChanged Called after anything changes.
 */
export function Scheduled( {
	uid,
	waiting,
	onChanged,
}: {
	uid: string;
	waiting: Message[];
	onChanged: () => void;
} ) {
	const [ moving, setMoving ] = useState< Message | null >( null );
	const [ when, setWhen ] = useState( '' );
	// A scheduled message is the only copy of what was written: cancelling
	// deletes it, and there is nowhere to read it back from.
	const [ cancelling, setCancelling ] = useState< Message | null >( null );

	if ( ! waiting.length ) {
		return null;
	}
	const timezone = senderZone();

	const reschedule = async ( message: Message, at: string | null ) => {
		try {
			await api.post(
				`/conversations/${ uid }/messages/${ message.uid }/schedule`,
				{ send_at: at }
			);
			toast.success(
				null === at
					? __( 'Sent.', 'cliezoo' )
					: __( 'The time is changed.', 'cliezoo' )
			);
			onChanged();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	return (
		<section
			aria-labelledby="scheduled-heading"
			className="rounded-lg border border-dashed border-line-strong p-3"
		>
			<h3
				id="scheduled-heading"
				className="mb-2 flex items-center gap-1.5 text-xs font-semibold text-muted"
			>
				<Clock size={ 13 } aria-hidden="true" />
				{ __(
					'Waiting to be sent — only you can see these',
					'cliezoo'
				) }
			</h3>
			<ul className="space-y-2">
				{ waiting.map( ( message ) => (
					<li
						key={ message.uid }
						className="flex flex-wrap items-center gap-2 text-sm"
					>
						<span className="min-w-0 flex-1 truncate text-fg">
							{ plain( message.body, 90 ) ||
								__( 'A file', 'cliezoo' ) }
						</span>
						<span className="text-xs text-subtle">
							{ message.send_at
								? sprintf(
										/* translators: %s: when it goes. */
										__( 'Goes %s', 'cliezoo' ),
										formatTime( message.send_at, timezone )
									)
								: '' }
						</span>
						<Button
							size="sm"
							variant="ghost"
							icon={ <Send size={ 13 } aria-hidden="true" /> }
							onPress={ () => reschedule( message, null ) }
						>
							{ __( 'Send now', 'cliezoo' ) }
						</Button>
						<Button
							size="sm"
							variant="ghost"
							onPress={ () => {
								setWhen( '' );
								setMoving( message );
							} }
						>
							{ __( 'Change the time', 'cliezoo' ) }
						</Button>
						<Button
							size="sm"
							variant="ghost"
							icon={ <Trash2 size={ 13 } aria-hidden="true" /> }
							onPress={ () => setCancelling( message ) }
						>
							{ __( 'Cancel it', 'cliezoo' ) }
						</Button>
					</li>
				) ) }
			</ul>

			<Dialog
				isOpen={ !! moving }
				onOpenChange={ ( open ) => ! open && setMoving( null ) }
				size="sm"
				title={ __( 'When should it go?', 'cliezoo' ) }
				description={ sprintf(
					/* translators: %s: a timezone name. */
					__( 'The time is in your timezone (%s).', 'cliezoo' ),
					timezone || 'UTC'
				) }
				footer={ ( close: () => void ) => (
					<>
						<Button variant="ghost" onPress={ close }>
							{ __( 'Cancel', 'cliezoo' ) }
						</Button>
						<Button
							variant="primary"
							isDisabled={ ! fromLocalInput( when, timezone ) }
							onPress={ () => {
								const at = fromLocalInput( when, timezone );
								if ( moving && at ) {
									reschedule( moving, at );
								}
								close();
							} }
						>
							{ __( 'Change it', 'cliezoo' ) }
						</Button>
					</>
				) }
			>
				<TextField
					label={ __( 'When', 'cliezoo' ) }
					type="datetime-local"
					value={ when }
					onChange={ setWhen }
				/>
			</Dialog>

			<ConfirmDialog
				isOpen={ !! cancelling }
				onOpenChange={ ( open ) => ! open && setCancelling( null ) }
				title={ __( 'Do not send this message?', 'cliezoo' ) }
				description={ __(
					'It is deleted rather than unscheduled, so what you wrote goes with it. Nobody has seen it.',
					'cliezoo'
				) }
				confirmLabel={ __( 'Delete it', 'cliezoo' ) }
				onConfirm={ () => {
					const message = cancelling;
					setCancelling( null );
					if ( ! message ) {
						return;
					}
					api.delete( `/comments/${ message.uid }` )
						.then( () => {
							toast.success(
								__( 'It will not be sent.', 'cliezoo' )
							);
							onChanged();
						} )
						.catch( ( error: unknown ) =>
							toast.error( ( error as ApiError ).message )
						);
				} }
			/>
		</section>
	);
}

/**
 * "Seen by": who has read up to the latest message.
 *
 * @param root0        Props.
 * @param root0.seen   Read positions.
 * @param root0.latest When the latest message was written.
 */
export function SeenBy( {
	seen,
	latest,
}: {
	seen: NonNullable< ThreadPage[ 'seen' ] >;
	latest?: string;
} ) {
	if ( ! latest ) {
		return null;
	}
	const caught = seen.filter(
		( one ) =>
			new Date( one.read_at ).getTime() >= new Date( latest ).getTime()
	);
	if ( ! caught.length ) {
		return null;
	}
	const names = caught.map( ( one ) => one.person.label );
	return (
		<p
			className="px-3 text-end text-xs text-subtle"
			title={ caught
				.map(
					( one ) =>
						`${ one.person.label } · ${ formatRelative( one.read_at ) }`
				)
				.join( '\n' ) }
		>
			{ sprintf(
				/* translators: %s: a list of names. */
				__( 'Seen by %s', 'cliezoo' ),
				names.length > 3
					? sprintf(
							/* translators: 1: three names, 2: how many more. */
							__( '%1$s and %2$d more', 'cliezoo' ),
							names.slice( 0, 3 ).join( ', ' ),
							names.length - 3
						)
					: names.join( ', ' )
			) }
		</p>
	);
}
