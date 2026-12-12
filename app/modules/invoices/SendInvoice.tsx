/**
 * Sending an invoice to whoever has to pay it.
 *
 * What goes is a link, not a file: a PDF in an inbox is out of date the
 * moment a payment lands against it, and the page it points at says what
 * is owed now.
 *
 * Scheduling says so plainly rather than reporting a send. A list that
 * shows money as chased when nothing has left the building is worse than
 * one that shows nothing at all.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import {
	api,
	formatDate,
	formatTime,
	pickedMoment,
	useQuery,
	type ApiError,
} from '@cliezoo/data';
import {
	Button,
	Checkbox,
	Dialog,
	Select,
	TextField,
	toast,
} from '@cliezoo/ui';

/**
 * The wordings an invoice can go out in (D-0058): the one for sending it,
 * or a reminder's when it is a nudge.
 */
export const WORDINGS = () => [
	{ id: 'invoice_sent', label: __( 'Here is your invoice', 'cliezoo' ) },
	{ id: 'invoice_due_soon', label: __( 'It is due soon', 'cliezoo' ) },
	{ id: 'invoice_due_today', label: __( 'It is due today', 'cliezoo' ) },
	{ id: 'invoice_overdue', label: __( 'It is overdue', 'cliezoo' ) },
	{ id: 'invoice_reminder', label: __( 'A reminder', 'cliezoo' ) },
];

/**
 * The dialog.
 *
 * @param root0         Props.
 * @param root0.uid     The invoice.
 * @param root0.isOpen  Whether it is showing.
 * @param root0.onClose Called when it should close.
 * @param root0.onSent  Called after anything was queued.
 */
export function SendInvoice( {
	uid,
	isOpen,
	onClose,
	onSent,
}: {
	uid: string;
	isOpen: boolean;
	onClose: () => void;
	onSent: () => void;
} ) {
	const [ to, setTo ] = useState( '' );
	const [ cc, setCc ] = useState( '' );
	const [ subject, setSubject ] = useState( '' );
	const [ wording, setWording ] = useState( 'invoice_sent' );
	const [ message, setMessage ] = useState( '' );
	const [ files, setFiles ] = useState< string[] >( [] );
	// The invoice's own files, any of which can go with it (D-0053).
	const attached = useQuery( {
		// Its own key under the papers panel's: that one keeps the whole
		// answer, this the list, and an upload refreshes both.
		queryKey: [ 'attachments', 'invoices', uid, 'send' ],
		enabled: isOpen,
		queryFn: async () =>
			(
				await api.get<
					Array< { uid: string; name: string; kind?: string } >
				>( '/attachments', {
					object_type: 'invoices',
					object: uid,
					limit: 50,
				} )
			).data,
	} );
	const sendable = ( attached.data ?? [] ).filter(
		( one ) => 'link' !== one.kind
	);
	const [ at, setAt ] = useState( '' );
	const [ post, setPost ] = useState( false );
	const [ busy, setBusy ] = useState( false );

	const send = async () => {
		setBusy( true );
		try {
			const { data } = await api.post< {
				sent_at?: string;
				scheduled_for?: string;
			} >( `/invoices/${ uid }/send`, {
				to,
				cc: cc
					.split( ',' )
					.map( ( one ) => one.trim() )
					.filter( Boolean ),
				message,
				subject,
				template: wording,
				files,
				at: pickedMoment( at ),
				post_to_conversation: post,
			} );
			toast.success(
				data.scheduled_for
					? sprintf(
							/* translators: %s: a date and time. */
							__( 'Scheduled for %s.', 'cliezoo' ),
							formatDate( data.scheduled_for ) +
								' ' +
								formatTime( data.scheduled_for )
						)
					: __( 'Sent.', 'cliezoo' )
			);
			onSent();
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
			title={ __( 'Send this invoice', 'cliezoo' ) }
			description={ __(
				'A link goes out rather than a file, so what the client opens always says what is owed now.',
				'cliezoo'
			) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isDisabled={ busy }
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
					description={ __(
						'Left empty, it goes to the contact on the invoice.',
						'cliezoo'
					) }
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
				<Select
					label={ __( 'Wording', 'cliezoo' ) }
					items={ WORDINGS() }
					selectedKey={ wording }
					onSelectionChange={ ( key ) => setWording( String( key ) ) }
				/>
				<TextField
					label={ __( 'Subject', 'cliezoo' ) }
					value={ subject }
					onChange={ setSubject }
					description={ __(
						'Left empty, the wording’s own subject is used.',
						'cliezoo'
					) }
				/>
				<TextField
					label={ __( 'Anything to add', 'cliezoo' ) }
					value={ message }
					onChange={ setMessage }
				/>
				<TextField
					label={ __( 'Send it later', 'cliezoo' ) }
					type="datetime-local"
					value={ at }
					onChange={ setAt }
					description={ __( 'Left empty, it goes now.', 'cliezoo' ) }
				/>
				{ sendable.length > 0 && (
					<fieldset className="flex flex-col gap-1">
						<legend className="mb-1 text-sm font-medium text-fg">
							{ __( 'Send these files with it', 'cliezoo' ) }
						</legend>
						{ sendable.map( ( file ) => (
							<Checkbox
								key={ file.uid }
								isSelected={ files.includes( file.uid ) }
								onChange={ ( on: boolean ) =>
									setFiles( ( was ) =>
										on
											? [ ...was, file.uid ]
											: was.filter(
													( one ) => one !== file.uid
												)
									)
								}
							>
								{ file.name }
							</Checkbox>
						) ) }
					</fieldset>
				) }
				<Checkbox isSelected={ post } onChange={ setPost }>
					{ __(
						'Also post it in the client’s conversation',
						'cliezoo'
					) }
				</Checkbox>
			</div>
		</Dialog>
	);
}
