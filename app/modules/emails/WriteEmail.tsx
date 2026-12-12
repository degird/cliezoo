/**
 * Writing to somebody without leaving the record.
 *
 * The point is not the composer; it is that the record keeps what was
 * sent. Both competitors send you to your mail client, and the studio's
 * history of a client becomes whatever somebody remembered to paste into
 * a note afterwards.
 *
 * So this asks for the least it can — who, what about, and what you want
 * to say — and everything else is the workspace's own: the layout, the
 * branding, the log.
 *
 * Three things it does ask for, because doing them by hand is what sends
 * people back to their mail client: the files already kept with this record
 * can be sent with the email, a link a client can actually open — the
 * payment page, or a document — is put into the words rather than copied out
 * of another tab, and an email a studio sends twenty times a month is kept
 * and picked rather than rewritten.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { BookmarkPlus, FileText, Link2, Paperclip } from 'lucide-react';
import {
	api,
	formatBytes,
	pickedMoment,
	useQuery,
	type ApiError,
} from '@cliezoo/data';
import {
	Button,
	Checkbox,
	Dialog,
	Menu,
	MenuItem,
	MenuTrigger,
	TextField,
	toast,
} from '@cliezoo/ui';
import { MarkdownField } from '../../packages/app/form/MarkdownField';
import { AiForText } from '../../packages/app/ai/AiMenu';
import { Slot } from '../../packages/app/slot';
import { placeOf } from '../../packages/app/ai/useAi';
import { fromHtml, toHtml } from '../../packages/app/composer/markdown';
import { toLocalInput } from '../../packages/app/form/datetime';
import { EmailVariables } from './EmailVariables';
import { knownZone, tomorrowAt } from './theirTime';

/**
 * Adds a paragraph to a body kept as the composer's HTML, written as
 * markdown like everything typed into it.
 *
 * @param was  The body so far.
 * @param more What to add, as markdown or older plain text.
 */
function appended( was: string, more: string ): string {
	return toHtml( [ fromHtml( was ), more ].filter( Boolean ).join( '\n\n' ) );
}

type Attachment = {
	uid: string;
	name: string;
	size?: number | null;
	kind?: string;
};
type PublicLink = { uid: string; purpose?: string; url?: string | null };
type Doc = { uid: string; title?: string | null };
type Saved = {
	uid: string;
	name: string;
	category?: string | null;
	content?: { subject?: string; body?: string } | null;
};

/**
 * The dialog.
 *
 * @param root0         Props.
 * @param root0.about   Which entity it is about, e.g. "clients".
 * @param root0.uid     That record's uid.
 * @param root0.to      Who it goes to, where the record knows.
 * @param root0.client  The client, when there is one, so its documents can be offered.
 * @param root0.project The project, when there is one, for the same reason.
 * @param root0.isOpen  Whether it is showing.
 * @param root0.onClose Called when it should close.
 * @param root0.onSent  Called after it went or was scheduled.
 */
export function WriteEmail( {
	about,
	uid,
	to: given = '',
	client,
	project,
	isOpen,
	onClose,
	onSent,
}: {
	about: string;
	uid: string;
	to?: string;
	client?: string;
	project?: string;
	isOpen: boolean;
	onClose: () => void;
	onSent?: () => void;
} ) {
	const [ to, setTo ] = useState( given );
	const [ cc, setCc ] = useState( '' );
	const [ bcc, setBcc ] = useState( '' );
	const [ subject, setSubject ] = useState( '' );
	const [ body, setBody ] = useState( '' );
	const [ at, setAt ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	// Where the person being written to is, when they are a contact here
	// with a time zone of their own; otherwise where the writer is.
	const address = to.trim().toLowerCase();
	const recipient = useQuery( {
		queryKey: [ 'contacts', 'zone', address ],
		enabled: address.includes( '@' ),
		staleTime: 60_000,
		queryFn: async () =>
			(
				await api.get< Array< { email?: string; timezone?: string } > >(
					'/contacts',
					{ q: address, limit: 5 }
				)
			).data,
	} );
	const theirZone = String(
		( Array.isArray( recipient.data ) ? recipient.data : [] ).find(
			( one ) => address === String( one.email ?? '' ).toLowerCase()
		)?.timezone ?? ''
	);
	const theirs = knownZone( theirZone );
	const zone = theirs
		? theirZone
		: Intl.DateTimeFormat().resolvedOptions().timeZone;
	const [ sending, setSending ] = useState< string[] >( [] );
	const [ keeping, setKeeping ] = useState( false );
	const [ keptAs, setKeptAs ] = useState( '' );
	const [ keptIn, setKeptIn ] = useState( '' );

	// Emails a studio sends over and over: the chase, the handover note, the
	// "we have not heard back". Kept as workspace templates rather than in
	// one person's head, because the studio sends them, not the person.
	const saved = useQuery< { data: Saved[] } >( {
		queryKey: [ 'templates', 'saved_email' ],
		enabled: isOpen,
		queryFn: async () =>
			await api.get< Saved[] >( '/templates', {
				limit: 100,
				sort: 'name',
				filter: JSON.stringify( {
					and: [ { field: 'type', op: 'eq', value: 'saved_email' } ],
				} ),
			} ),
	} );

	/**
	 * Fills the email in from one that was kept.
	 *
	 * What is already typed is not thrown away silently: the subject is only
	 * taken when there is none, and the words are added to rather than
	 * replaced, because losing a paragraph somebody wrote is worse than
	 * making them delete a line.
	 *
	 * @param one The saved email.
	 */
	const fillFrom = ( one: Saved ) => {
		const kept = one.content ?? {};
		if ( kept.subject && ! subject ) {
			setSubject( kept.subject );
		}
		if ( kept.body ) {
			setBody( ( was ) =>
				appended( was, fromHtml( String( kept.body ) ) )
			);
		}
	};

	const keep = async () => {
		const name = keptAs.trim();
		if ( ! name ) {
			return;
		}
		try {
			await api.post( '/templates', {
				type: 'saved_email',
				name,
				category: keptIn.trim(),
				content: { subject, body },
			} );
			toast.success( __( 'Kept.', 'cliezoo' ) );
			setKeeping( false );
			setKeptAs( '' );
			setKeptIn( '' );
			saved.refetch();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	// What is already kept with this record. Not an upload box: a file is
	// attached on the record's own screen, where it stays afterwards, and
	// here it is only chosen.
	const files = useQuery< { data: Attachment[] } >( {
		queryKey: [ 'attachments', about, uid ],
		enabled: isOpen && !! uid,
		queryFn: async () =>
			await api.get< Attachment[] >( '/attachments', {
				object_type: about,
				object: uid,
				limit: 50,
			} ),
	} );
	// Only a file goes with an email. A saved link or embed was offered as
	// one, and the server then refused the whole email (E-0415).
	const attachable = ( files.data?.data ?? [] ).filter(
		( file ) => ! file.kind || 'upload' === file.kind
	);

	// Documents of this client or project, for the ones worth linking to.
	const docs = useQuery< { data: Doc[] } >( {
		queryKey: [ 'docs', 'for-email', client ?? '', project ?? '' ],
		enabled: isOpen && ( !! client || !! project ),
		queryFn: async () =>
			await api.get< Doc[] >( '/docs', {
				limit: 20,
				sort: '-updated_at',
				fields: 'uid,title',
				filter: JSON.stringify(
					project
						? { field: 'project', op: 'eq', value: project }
						: { field: 'client', op: 'eq', value: client }
				),
			} ),
	} );

	/**
	 * Finds or makes a link somebody outside can open, and puts it in the
	 * words. Found first, because a link already sent in an earlier email
	 * has to keep working.
	 *
	 * @param type    The record's entity.
	 * @param record  Its uid.
	 * @param purpose What the link is for.
	 * @param label   How it is written in the body.
	 */
	const insertLink = async (
		type: string,
		record: string,
		purpose: string,
		label: string
	) => {
		try {
			const { data } = await api.get< PublicLink[] >( '/links', {
				object_type: type,
				uid: record,
			} );
			const found = data.find(
				( one ) => purpose === one.purpose && !! one.url
			);
			const url =
				found?.url ??
				(
					await api.post< PublicLink >( '/links', {
						object_type: type,
						uid: record,
						purpose,
					} )
				).data.url ??
				'';
			if ( ! url ) {
				toast.error( __( 'No link could be made.', 'cliezoo' ) );
				return;
			}
			setBody( ( was ) => appended( was, `${ label }: ${ url }` ) );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const send = async () => {
		setBusy( true );
		try {
			const { data } = await api.post< {
				scheduled_for?: string;
				sent?: boolean;
			} >( '/emails/send', {
				to,
				cc: cc
					.split( ',' )
					.map( ( one ) => one.trim() )
					.filter( Boolean ),
				bcc: bcc
					.split( ',' )
					.map( ( one ) => one.trim() )
					.filter( Boolean ),
				subject,
				body,
				// Written from the Inbox, it is about nothing in particular.
				...( about && uid ? { about, uid } : {} ),
				at: pickedMoment( at ),
				attachments: sending,
			} );
			// The site's mail refused it. Said, and the dialog kept, so what
			// was written is not lost behind a "Sent." that was not true.
			if ( ! data.scheduled_for && false === data.sent ) {
				toast.error(
					__(
						'That could not be sent: the site’s mail refused it. It is in the email log as failed; check the mail settings and send it again.',
						'cliezoo'
					)
				);
				return;
			}
			toast.success(
				data.scheduled_for
					? __( 'Scheduled.', 'cliezoo' )
					: __( 'Sent.', 'cliezoo' )
			);
			setSubject( '' );
			setBody( '' );
			setAt( '' );
			setSending( [] );
			onSent?.();
			onClose();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ ( open: boolean ) => ! open && onClose() }
			title={ __( 'Write an email', 'cliezoo' ) }
			description={ __(
				'It goes out looking like the rest of your workspace’s mail, and this record keeps it.',
				'cliezoo'
			) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isDisabled={ busy || ! to || ! subject || ! body }
						onPress={ send }
					>
						{ at
							? __( 'Schedule it', 'cliezoo' )
							: __( 'Send it', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="flex flex-col gap-3">
				<TextField
					label={ __( 'To', 'cliezoo' ) }
					type="email"
					value={ to }
					onChange={ setTo }
				/>
				<TextField
					label={ __( 'Copy to', 'cliezoo' ) }
					value={ cc }
					onChange={ setCc }
					description={ __(
						'Several addresses, separated by commas.',
						'cliezoo'
					) }
				/>
				<TextField
					label={ __( 'Blind copy to', 'cliezoo' ) }
					value={ bcc }
					onChange={ setBcc }
					description={ __(
						'They get it, and nobody else sees that they did.',
						'cliezoo'
					) }
				/>
				<TextField
					label={ __( 'Subject', 'cliezoo' ) }
					value={ subject }
					onChange={ setSubject }
				/>
				<Slot
					name="email.subject"
					variant="row"
					props={ {
						subject,
						body,
						about,
						uid,
						setSubject,
					} }
				/>
				<div className="flex justify-end">
					<AiForText
						place={ about ? placeOf( about ) : 'emails' }
						record={
							about && uid ? { type: about, uid } : undefined
						}
						// Written about a record — a lead's enquiry, a
						// client's latest message — a reply can be drafted
						// from it, for somebody to check and send.
						extras={ about && uid ? [ 'draft_reply' ] : [] }
						value={ body }
						onChange={ setBody }
						html
					/>
				</div>
				<MarkdownField
					label={ __( 'What you want to say', 'cliezoo' ) }
					description={ __(
						'Bold, lists, quotes and links go out as they look here.',
						'cliezoo'
					) }
					value={ body }
					onChange={ setBody }
				/>
				<div className="flex flex-wrap items-center gap-2">
					{ !! ( saved.data?.data ?? [] ).length && (
						<MenuTrigger>
							<Button
								size="sm"
								variant="ghost"
								icon={
									<FileText size={ 14 } aria-hidden="true" />
								}
							>
								{ __( 'Use a saved email', 'cliezoo' ) }
							</Button>
							<Menu
								onAction={ ( key: unknown ) => {
									const one = ( saved.data?.data ?? [] ).find(
										( row ) => row.uid === String( key )
									);
									if ( one ) {
										fillFrom( one );
									}
								} }
							>
								{ ( saved.data?.data ?? [] ).map( ( one ) => (
									<MenuItem key={ one.uid } id={ one.uid }>
										{ one.category
											? sprintf(
													/* translators: 1: a category, 2: the email's name. */
													__(
														'%1$s — %2$s',
														'cliezoo'
													),
													one.category,
													one.name
												)
											: one.name }
									</MenuItem>
								) ) }
							</Menu>
						</MenuTrigger>
					) }
					{ ! keeping && ( !! subject || !! body ) && (
						<Button
							size="sm"
							variant="ghost"
							icon={
								<BookmarkPlus size={ 14 } aria-hidden="true" />
							}
							onPress={ () => setKeeping( true ) }
						>
							{ __( 'Keep this one', 'cliezoo' ) }
						</Button>
					) }
				</div>

				{ keeping && (
					<div className="flex flex-col gap-2 rounded border border-line p-2">
						<TextField
							label={ __( 'Call it', 'cliezoo' ) }
							value={ keptAs }
							onChange={ setKeptAs }
						/>
						<TextField
							label={ __( 'Group it under', 'cliezoo' ) }
							value={ keptIn }
							onChange={ setKeptIn }
							description={ __(
								'Chasing, handovers, whatever your studio calls them.',
								'cliezoo'
							) }
						/>
						<div className="flex gap-2">
							<Button
								size="sm"
								variant="primary"
								isDisabled={ ! keptAs.trim() }
								onPress={ keep }
							>
								{ __( 'Keep it', 'cliezoo' ) }
							</Button>
							<Button
								size="sm"
								variant="ghost"
								onPress={ () => setKeeping( false ) }
							>
								{ __( 'Never mind', 'cliezoo' ) }
							</Button>
						</div>
					</div>
				) }

				{ /* A link is only worth offering when somebody outside can
				     open it: an invoice has a payment page, and a document
				     can be shared. A share link to a client record is a page
				     the client has no business in. */ }
				{ ( 'invoices' === about ||
					!! ( docs.data?.data ?? [] ).length ) && (
					<div className="flex flex-wrap items-center gap-2">
						<MenuTrigger>
							<Button
								size="sm"
								variant="ghost"
								icon={
									<Link2 size={ 14 } aria-hidden="true" />
								}
							>
								{ __( 'Insert a link', 'cliezoo' ) }
							</Button>
							<Menu
								onAction={ ( key: unknown ) => {
									const which = String( key );
									if ( 'record' === which ) {
										insertLink(
											about,
											uid,
											'invoices' === about
												? 'invoice'
												: 'share',
											'invoices' === about
												? __( 'Pay online', 'cliezoo' )
												: __( 'Open it', 'cliezoo' )
										);
										return;
									}
									if ( which.startsWith( 'doc:' ) ) {
										insertLink(
											'docs',
											which.slice( 4 ),
											'share',
											__( 'The document', 'cliezoo' )
										);
									}
								} }
							>
								{ 'invoices' === about && (
									<MenuItem id="record">
										{ __( 'The payment page', 'cliezoo' ) }
									</MenuItem>
								) }
								{ ( docs.data?.data ?? [] ).map( ( doc ) => (
									<MenuItem
										key={ doc.uid }
										id={ `doc:${ doc.uid }` }
									>
										{ doc.title ||
											__(
												'Untitled document',
												'cliezoo'
											) }
									</MenuItem>
								) ) }
							</Menu>
						</MenuTrigger>
					</div>
				) }

				{ !! attachable.length && (
					<fieldset className="flex flex-col gap-1">
						<legend className="mb-1 flex items-center gap-2 text-sm font-medium text-fg">
							<Paperclip size={ 14 } aria-hidden="true" />
							{ __( 'Send files with it', 'cliezoo' ) }
						</legend>
						{ attachable.map( ( file ) => (
							<Checkbox
								key={ file.uid }
								isSelected={ sending.includes( file.uid ) }
								onChange={ ( on: boolean ) =>
									setSending( ( was ) =>
										on
											? [ ...was, file.uid ]
											: was.filter(
													( one ) => one !== file.uid
												)
									)
								}
							>
								<span className="flex flex-1 items-baseline gap-2">
									<span className="flex-1">
										{ file.name }
									</span>
									{ 'number' === typeof file.size && (
										<span className="text-xs tabular-nums text-muted">
											{ formatBytes( file.size ) }
										</span>
									) }
								</span>
							</Checkbox>
						) ) }
					</fieldset>
				) }

				<TextField
					label={ __( 'Send it later', 'cliezoo' ) }
					type="datetime-local"
					value={ at }
					onChange={ setAt }
					description={ __( 'Left empty, it goes now.', 'cliezoo' ) }
				/>
				<div>
					<Button
						size="sm"
						variant="ghost"
						onPress={ () => {
							const when = tomorrowAt( zone );
							if ( when ) {
								setAt( toLocalInput( when.toISOString() ) );
							}
						} }
					>
						{ theirs
							? sprintf(
									/* translators: %s: a time zone, e.g. Asia/Singapore. */
									__(
										'Tomorrow at 9:00, their time (%s)',
										'cliezoo'
									),
									zone
								)
							: __( 'Tomorrow at 9:00', 'cliezoo' ) }
					</Button>
				</div>
				<EmailVariables about={ about } />
			</div>
		</Dialog>
	);
}
