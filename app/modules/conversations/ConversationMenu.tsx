/**
 * The conversation "…" menu, and the dialogs behind it.
 *
 * Two kinds of thing live here and they are kept apart: what changes the
 * conversation for everybody (its name, where it belongs, who can open it,
 * whether it is closed) and what changes it only for the person asking
 * (mark unread, mute, snooze, put away, leave). The second group says so,
 * because "archive" meaning "for everyone" when somebody meant "out of my
 * way" is how a client's thread disappears from a whole team.
 */
import { Suspense, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { copyText } from '../../packages/app/copy';
import { useNavigate } from '@tanstack/react-router';
import {
	Archive,
	ArchiveRestore,
	ArrowRightLeft,
	BellOff,
	Bell,
	CheckCircle2,
	Clock,
	Copy,
	Link2,
	LogIn,
	LogOut,
	Mail,
	MoreHorizontal,
	Pencil,
	RotateCcw,
	Share2,
	Trash2,
} from 'lucide-react';
import { api, type ApiError, ProFeature } from '@cliezoo/data';
import {
	Button,
	ConfirmDialog,
	Dialog,
	ErrorState,
	Menu,
	MenuItem,
	MenuSection,
	MenuTrigger,
	ProChip,
	ProInfoBody,
	SearchField,
	Skeleton,
	proFeaturesFor,
	toast,
} from '@cliezoo/ui';
import { sendTimes } from '../../packages/app/composer/schedule';
import { senderZone } from '../../packages/app/composer/zone';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { RecordIconPicker } from '../../packages/app/RecordIcon';

import { titleOf } from './ConversationList';
import { useInbox } from './useInbox';
import type { Conversation } from './types';
import { ShareDialog } from '../../packages/app';
import { Slot, useSlotHasFills } from '../../packages/app/slot';

/**
 * Tomorrow at 9:00 where the reader is, for "snooze until tomorrow".
 */
function tomorrowMorning(): string {
	return (
		sendTimes( new Date(), senderZone() )[ 0 ]?.at ??
		new Date().toISOString()
	);
}

/**
 * Copies text, and says whether it worked.
 *
 * @param text What to copy.
 */
async function copy( text: string ): Promise< void > {
	try {
		await copyText( text );
	} catch {
		toast.error(
			__(
				'The link could not be copied. Copy it from the address bar.',
				'cliezoo'
			)
		);
	}
}

export function ConversationMenu( {
	conversation,
	staff,
	onChanged,
	onMoveMessages,
}: {
	conversation: Conversation;
	staff: boolean;
	onChanged: () => void;
	/** Starts choosing messages to move. */
	onMoveMessages: () => void;
} ) {
	const navigate = useNavigate();
	const [ open, setOpen ] = useState( '' );
	const [ asking, setAsking ] = useState< ProFeature | null >( null );
	const uid = conversation.uid;
	const direct = 'direct' === conversation.kind;
	const pro = proFeaturesFor( 'conversation.menu' );
	// A way to write in by email, where an add-on gives the thread one
	// (D-0122).
	const byEmail = useSlotHasFills( 'conversation.email-in' );
	const closed = 'closed' === conversation.status;

	const run = async ( work: Promise< unknown >, said: string ) => {
		try {
			await work;
			toast.success( said );
			onChanged();
			return true;
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
			return false;
		}
	};

	const keep = ( values: Record< string, unknown >, said: string ) =>
		run( api.post( `/conversations/${ uid }/keep`, values ), said );

	const act = ( action: string ) => {
		switch ( action ) {
			case 'link':
				copy( window.location.href );
				return;
			case 'close':
				run(
					api.patch( `/conversations/${ uid }`, {
						status: closed ? 'open' : 'closed',
					} ),
					closed
						? __( 'Reopened.', 'cliezoo' )
						: __( 'Closed.', 'cliezoo' )
				);
				return;
			case 'unread':
				run(
					api.post( `/conversations/${ uid }/read`, { read: false } ),
					__( 'Marked unread.', 'cliezoo' )
				).then( ( worked ) => {
					if ( worked ) {
						navigate( { to: '/conversations' } );
					}
				} );
				return;
			case 'mute':
				keep(
					{ muted: ! conversation.me.muted },
					conversation.me.muted
						? __( 'You will be told about it again.', 'cliezoo' )
						: __( 'Muted. Mentions still reach you.', 'cliezoo' )
				);
				return;
			case 'snooze':
				if ( conversation.me.snoozed_until ) {
					keep(
						{ snoozed_until: null },
						__( 'Back in your inbox.', 'cliezoo' )
					);
					return;
				}
				keep(
					{ snoozed_until: tomorrowMorning() },
					__( 'Snoozed until tomorrow morning.', 'cliezoo' )
				).then( ( worked ) => {
					if ( worked ) {
						navigate( { to: '/conversations' } );
					}
				} );
				return;
			case 'join':
				run(
					api.post( `/conversations/${ uid }/join`, {
						joined: true,
					} ),
					__(
						'You are in it: you will hear when something new is said.',
						'cliezoo'
					)
				);
				return;
			case 'unarchive':
				run(
					api.post( `/conversations/${ uid }/unarchive` ),
					__( 'Back for everyone.', 'cliezoo' )
				);
				return;
			case 'put-away':
				keep(
					{ archived: ! conversation.me.archived },
					conversation.me.archived
						? __( 'Back in your inbox.', 'cliezoo' )
						: __(
								'Put away. A new message brings it back.',
								'cliezoo'
							)
				);
				return;
			case 'leave':
				run(
					api.post( `/conversations/${ uid }/join`, {
						joined: false,
					} ),
					__( 'You left it. You can still open it.', 'cliezoo' )
				);
				return;
			case 'duplicate':
				api.post< { uid: string } >(
					`/conversations/${ uid }/duplicate`
				)
					.then( ( made ) => {
						toast.success( __( 'Copied.', 'cliezoo' ) );
						navigate( {
							to: '/conversations/$uid',
							params: { uid: made.data.uid },
						} );
					} )
					.catch( ( error: unknown ) =>
						toast.error( ( error as ApiError ).message )
					);
				return;
			case 'archive':
				run(
					api.post( `/conversations/${ uid }/archive` ),
					__( 'Archived for everyone.', 'cliezoo' )
				).then( ( worked ) => {
					if ( worked ) {
						navigate( { to: '/conversations' } );
					}
				} );
				return;
			case 'move-messages':
				onMoveMessages();
				return;
			case 'email-in':
				setOpen( 'email-in' );
				return;
			default:
				if ( action.startsWith( 'pro:' ) ) {
					setAsking(
						pro.find( ( one ) => one.id === action.slice( 4 ) ) ??
							null
					);
					return;
				}
				setOpen( action );
		}
	};

	return (
		<>
			<MenuTrigger>
				<Button
					size="sm"
					variant="ghost"
					aria-label={ __(
						'More actions for this conversation',
						'cliezoo'
					) }
				>
					<MoreHorizontal size={ 16 } aria-hidden="true" />
				</Button>
				<Menu onAction={ ( key ) => act( String( key ) ) }>
					<MenuSection>
						{ staff &&
							( ! direct || conversation.people.length > 2 ) && (
								<MenuItem
									id="edit"
									icon={
										<Pencil
											size={ 16 }
											aria-hidden="true"
										/>
									}
								>
									{ direct
										? __( 'Rename', 'cliezoo' )
										: __(
												'Edit, rename or move',
												'cliezoo'
											) }
								</MenuItem>
							) }
						{ staff && (
							<MenuItem
								id="close"
								icon={
									closed ? (
										<RotateCcw
											size={ 16 }
											aria-hidden="true"
										/>
									) : (
										<CheckCircle2
											size={ 16 }
											aria-hidden="true"
										/>
									)
								}
							>
								{ closed
									? __( 'Reopen', 'cliezoo' )
									: __( 'Close', 'cliezoo' ) }
							</MenuItem>
						) }
						{ staff && ! direct && (
							<MenuItem
								id="duplicate"
								icon={ <Copy size={ 16 } aria-hidden="true" /> }
							>
								{ __( 'Make a copy', 'cliezoo' ) }
							</MenuItem>
						) }
						<MenuItem
							id="link"
							icon={ <Link2 size={ 16 } aria-hidden="true" /> }
						>
							{ __( 'Copy link', 'cliezoo' ) }
						</MenuItem>
						{ staff && (
							<MenuItem
								id="share"
								icon={
									<Share2 size={ 16 } aria-hidden="true" />
								}
							>
								{ direct
									? __( 'Add people', 'cliezoo' )
									: __( 'Share', 'cliezoo' ) }
							</MenuItem>
						) }
						{ staff && (
							<MenuItem
								id="move-messages"
								icon={
									<ArrowRightLeft
										size={ 16 }
										aria-hidden="true"
									/>
								}
							>
								{ __( 'Move messages', 'cliezoo' ) }
							</MenuItem>
						) }
						{ staff && byEmail && (
							<MenuItem
								id="email-in"
								icon={ <Mail size={ 16 } aria-hidden="true" /> }
							>
								{ __( 'Create messages via email', 'cliezoo' ) }
							</MenuItem>
						) }
						{ pro.map( ( feature ) => (
							<MenuItem
								key={ feature.id }
								id={ `pro:${ feature.id }` }
							>
								{ feature.label }
								<ProChip />
							</MenuItem>
						) ) }
					</MenuSection>
					<MenuSection title={ __( 'Just for you', 'cliezoo' ) }>
						<MenuItem
							id="unread"
							icon={ <Mail size={ 16 } aria-hidden="true" /> }
						>
							{ __( 'Mark unread', 'cliezoo' ) }
						</MenuItem>
						<MenuItem
							id="mute"
							icon={
								conversation.me.muted ? (
									<Bell size={ 16 } aria-hidden="true" />
								) : (
									<BellOff size={ 16 } aria-hidden="true" />
								)
							}
						>
							{ conversation.me.muted
								? __( 'Unmute', 'cliezoo' )
								: __( 'Mute', 'cliezoo' ) }
						</MenuItem>
						<MenuItem
							id="snooze"
							icon={ <Clock size={ 16 } aria-hidden="true" /> }
						>
							{ conversation.me.snoozed_until
								? __( 'Stop snoozing', 'cliezoo' )
								: __( 'Snooze until tomorrow', 'cliezoo' ) }
						</MenuItem>
						<MenuItem
							id="put-away"
							icon={ <Archive size={ 16 } aria-hidden="true" /> }
						>
							{ conversation.me.archived
								? __( 'Back to my inbox', 'cliezoo' )
								: __( 'Put away (just for me)', 'cliezoo' ) }
						</MenuItem>
						{ ! conversation.me.joined && (
							<MenuItem
								id="join"
								icon={
									<LogIn size={ 16 } aria-hidden="true" />
								}
							>
								{ __(
									'Join (hear about new messages)',
									'cliezoo'
								) }
							</MenuItem>
						) }
						{ conversation.me.joined && (
							<MenuItem
								id="leave"
								icon={
									<LogOut size={ 16 } aria-hidden="true" />
								}
							>
								{ __( 'Leave', 'cliezoo' ) }
							</MenuItem>
						) }
					</MenuSection>
					{ staff && (
						<MenuSection title={ __( 'For everyone', 'cliezoo' ) }>
							{ conversation.archived ? (
								<MenuItem
									id="unarchive"
									icon={
										<ArchiveRestore
											size={ 16 }
											aria-hidden="true"
										/>
									}
								>
									{ __( 'Unarchive', 'cliezoo' ) }
								</MenuItem>
							) : (
								<MenuItem
									id="archive"
									icon={
										<Archive
											size={ 16 }
											aria-hidden="true"
										/>
									}
								>
									{ __( 'Archive', 'cliezoo' ) }
								</MenuItem>
							) }
							<MenuItem
								id="trash"
								icon={
									<Trash2 size={ 16 } aria-hidden="true" />
								}
							>
								{ __( 'Move to trash', 'cliezoo' ) }
							</MenuItem>
						</MenuSection>
					) }
				</Menu>
			</MenuTrigger>

			<Dialog
				key={ 'edit' === open ? 'open' : 'shut' }
				isOpen={ 'edit' === open }
				onOpenChange={ ( isOpen ) => setOpen( isOpen ? 'edit' : '' ) }
				size="md"
				title={ __( 'Edit the conversation', 'cliezoo' ) }
			>
				<RecordForm
					entity="conversations"
					record={
						conversation as unknown as Record< string, unknown >
					}
					sections={ [
						{
							fields: direct
								? [ 'title' ]
								: [
										'title',
										'client',
										'project',
										'owner',
										'priority',
										'status',
										'tags',
									],
						},
						{ wide: true, fields: [ 'description' ] },
					] }
					onSaved={ () => {
						setOpen( '' );
						onChanged();
					} }
					onCancel={ () => setOpen( '' ) }
				>
					{ ! direct && (
						<RecordIconPicker
							value={ String( conversation.icon ?? '' ) }
							onChange={ ( chosen ) => {
								api.patch( `/conversations/${ uid }`, {
									icon: chosen,
								} )
									.then( () => onChanged() )
									.catch( ( error: unknown ) =>
										toast.error(
											( error as ApiError ).message
										)
									);
							} }
						/>
					) }
				</RecordForm>
			</Dialog>

			<ConfirmDialog
				isOpen={ 'trash' === open }
				onOpenChange={ ( isOpen ) => setOpen( isOpen ? 'trash' : '' ) }
				title={ sprintf(
					/* translators: %s: the name of the record being moved. */
					__( 'Move %s to the trash?', 'cliezoo' ),
					titleOf( conversation )
				) }
				description={ __(
					'Nobody will see it until it is put back from the trash — including the client, if it was shared with them.',
					'cliezoo'
				) }
				confirmLabel={ __( 'Move it to the trash', 'cliezoo' ) }
				onConfirm={ () =>
					run(
						api.delete( `/conversations/${ uid }` ),
						__( 'Moved to the trash.', 'cliezoo' )
					).then( ( worked ) => {
						if ( worked ) {
							navigate( { to: '/conversations' } );
						}
					} )
				}
			/>

			<Dialog
				isOpen={ 'email-in' === open }
				onOpenChange={ ( isOpen ) => ! isOpen && setOpen( '' ) }
				size="sm"
				title={ __( 'Create messages via email', 'cliezoo' ) }
			>
				<Slot
					name="conversation.email-in"
					badge={ false }
					props={ { conversation: uid } }
				/>
			</Dialog>

			<Dialog
				isOpen={ null !== asking }
				onOpenChange={ ( isOpen ) => ! isOpen && setAsking( null ) }
				size="sm"
				title={ asking?.label ?? '' }
			>
				{ !! asking && <ProInfoBody feature={ asking } /> }
			</Dialog>

			{ 'share' === open && (
				<Suspense fallback={ null }>
					<ShareDialog
						type="conversations"
						uid={ uid }
						isOpen
						onOpenChange={ () => {
							setOpen( '' );
							onChanged();
						} }
					/>
				</Suspense>
			) }
		</>
	);
}

/**
 * Where to move the chosen messages.
 *
 * @param root0              Props.
 * @param root0.from         The conversation they are in.
 * @param root0.messages     The chosen messages.
 * @param root0.isOpen       Whether the dialog is open.
 * @param root0.onOpenChange Opens and closes it.
 * @param root0.onMoved      Called after they move.
 */
export function MoveMessagesDialog( {
	from,
	messages,
	isOpen,
	onOpenChange,
	onMoved,
}: {
	from: Conversation;
	messages: string[];
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	onMoved: ( to: string ) => void;
} ) {
	const [ q, setQ ] = useState( '' );
	const [ to, setTo ] = useState< Conversation | null >( null );
	const [ busy, setBusy ] = useState( false );
	const found = useInbox(
		{ box: 'all', ...( q.trim() ? { q: q.trim() } : {} ) },
		20
	);
	// Pages are concatenated, and the inbox is sorted by when each
	// conversation last stirred — which moves under a reader while they
	// are paging, so the same row can arrive twice. Two identical rows in
	// a list of one-of-these is a choice nobody can make.
	const rows = Array.from(
		new Map(
			( found.data?.pages ?? [] )
				.flatMap( ( page ) => page.data )
				.filter( ( one ) => one.uid !== from.uid )
				.map( ( one ) => [ one.uid, one ] )
		).values()
	);
	const crossing =
		!! to && !! to.client && to.client.uid !== from.client?.uid;

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="md"
			title={ sprintf(
				/* translators: %d: how many messages. */
				_n(
					'Move %d message',
					'Move %d messages',
					messages.length,
					'cliezoo'
				),
				messages.length
			) }
			description={ __(
				'Their replies and files go with them. Whoever can read the other conversation will be able to read them.',
				'cliezoo'
			) }
			footer={ ( close: () => void ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						isDisabled={ ! to }
						onPress={ async () => {
							if ( ! to ) {
								return;
							}
							setBusy( true );
							try {
								await api.post(
									`/conversations/${ from.uid }/messages/move`,
									{ messages, to: to.uid }
								);
								toast.success( __( 'Moved.', 'cliezoo' ) );
								onMoved( to.uid );
							} catch ( error ) {
								toast.error( ( error as ApiError ).message );
							} finally {
								setBusy( false );
							}
						} }
					>
						{ __( 'Move them', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="space-y-3">
				<SearchField
					label={ __( 'Find the conversation', 'cliezoo' ) }
					placeholder={ __( 'Find the conversation', 'cliezoo' ) }
					value={ q }
					onChange={ setQ }
				/>
				{ found.isPending && <Skeleton className="h-24" /> }
				{ found.isError && (
					<ErrorState
						error={ found.error }
						onRetry={ () => found.refetch() }
					/>
				) }
				{ found.isSuccess && ! rows.length && (
					<p className="text-sm text-muted">
						{ __( 'No other conversation matches.', 'cliezoo' ) }
					</p>
				) }
				{ /*
				 * A row of buttons, one of which is pressed. It was a
				 * listbox with a button inside each option — two
				 * controls in one place, which is what a screen reader
				 * read out — and React Aria's own ListBox cannot be
				 * used here: its collection is built from the real
				 * ListBoxItem, and what this package exports is a
				 * stand-in until the overlay chunk arrives.
				 */ }
				<ul className="max-h-64 divide-y divide-line overflow-y-auto rounded border border-line">
					{ rows.map( ( one ) => (
						<li key={ one.uid }>
							<button
								type="button"
								aria-pressed={ to?.uid === one.uid }
								className={
									to?.uid === one.uid
										? 'w-full bg-accent-subtle px-3 py-2 text-start text-sm'
										: 'w-full px-3 py-2 text-start text-sm hover:bg-sunken'
								}
								onClick={ () => setTo( one ) }
							>
								<span className="block truncate text-fg">
									{ titleOf( one ) }
								</span>
								{ !! one.client && (
									<span className="block truncate text-xs text-subtle">
										{ one.client.label }
									</span>
								) }
							</button>
						</li>
					) ) }
				</ul>
				{ crossing && (
					<p className="rounded bg-warning/10 p-2 text-sm text-warning-fg">
						{ sprintf(
							/* translators: %s: a client's name. */
							__(
								'That conversation belongs to %s. If it is shared with them, they will be able to read these messages.',
								'cliezoo'
							),
							to?.client?.label ?? ''
						) }
					</p>
				) }
			</div>
		</Dialog>
	);
}
