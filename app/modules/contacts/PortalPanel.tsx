/**
 * One person's way into the portal: invite, resend, cancel, switch off.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { KeyRound, Mail, ShieldOff } from 'lucide-react';
import { api, formatDate, useQueryClient, type ApiError } from '@cliezoo/data';
import {
	Badge,
	Button,
	ConfirmDialog,
	Dialog,
	Select,
	Switch,
	TextField,
	toast,
} from '@cliezoo/ui';
import { RailPanel } from '../../packages/app/record/RecordScreen';

type Contact = Record< string, unknown > & { uid: string; name: string };

const ROLES = (): Array< { id: string; label: string; help: string } > => [
	{
		id: 'client_admin',
		label: __( 'Client admin', 'cliezoo' ),
		help: __(
			'Can take part, invite their colleagues and say yes to the ones others ask for.',
			'cliezoo'
		),
	},
	{
		id: 'client_member',
		label: __( 'Client member', 'cliezoo' ),
		help: __(
			'Can take part: comment, upload, approve what you share.',
			'cliezoo'
		),
	},
	{
		id: 'client_viewer',
		label: __( 'Client viewer', 'cliezoo' ),
		help: __( 'Can look at what you share, and nothing else.', 'cliezoo' ),
	},
];

const STATUS = (): Record<
	string,
	{ label: string; tone: 'neutral' | 'accent' | 'success' | 'warning' }
> => ( {
	none: { label: __( 'Not invited', 'cliezoo' ), tone: 'neutral' },
	requested: {
		label: __( 'Asked for by a colleague', 'cliezoo' ),
		tone: 'warning',
	},
	invited: { label: __( 'Invited', 'cliezoo' ), tone: 'accent' },
	expired: {
		label: __( 'Invitation ran out', 'cliezoo' ),
		tone: 'warning',
	},
	active: { label: __( 'Signed up', 'cliezoo' ), tone: 'success' },
	deactivated: { label: __( 'Switched off', 'cliezoo' ), tone: 'warning' },
	client_off: {
		label: __( 'Off with the client', 'cliezoo' ),
		tone: 'warning',
	},
} );

export function PortalPanel( { contact }: { contact: Contact } ) {
	const queries = useQueryClient();
	const [ inviting, setInviting ] = useState( false );
	const [ cancelling, setCancelling ] = useState( false );
	const [ closing, setClosing ] = useState( false );
	const [ role, setRole ] = useState(
		String( contact.portal_role ?? 'client_member' )
	);
	const [ notify, setNotify ] = useState( true );
	const [ message, setMessage ] = useState( '' );
	const [ subject, setSubject ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const status = String( contact.portal_status ?? 'none' );
	const labels = STATUS();
	// What the server works out: an invitation whose link has run out.
	const state = String( contact.portal_state ?? status );
	const shown = labels[ state ] ?? labels[ status ] ?? labels.none;

	const refresh = () =>
		queries.invalidateQueries( { queryKey: [ 'contacts', contact.uid ] } );

	const run = async ( fn: () => Promise< unknown >, done: string ) => {
		if ( busy ) {
			return false;
		}
		setBusy( true );
		try {
			await fn();
			await refresh();
			toast.success( done );
			return true;
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
			return false;
		} finally {
			setBusy( false );
		}
	};

	return (
		<RailPanel title={ __( 'Portal access', 'cliezoo' ) }>
			<p className="flex flex-wrap items-center gap-2">
				<Badge tone={ shown.tone }>{ shown.label }</Badge>
				{ !! contact.last_login_at && (
					<span className="text-xs text-subtle">
						{ sprintf(
							/* translators: %s: a date. */
							__( 'Last signed in %s', 'cliezoo' ),
							formatDate( String( contact.last_login_at ) )
						) }
					</span>
				) }
			</p>

			{ ( 'none' === status || 'requested' === status ) && (
				<>
					<p className="mt-2 text-muted">
						{ __(
							'They have no way in yet. Inviting them creates an account for this client only.',
							'cliezoo'
						) }
					</p>
					<Button
						className="mt-3"
						variant="primary"
						size="sm"
						icon={ <KeyRound size={ 14 } aria-hidden="true" /> }
						onPress={ () => setInviting( true ) }
					>
						{ __( 'Invite to the portal', 'cliezoo' ) }
					</Button>
				</>
			) }

			{ 'active' === status && !! contact.accepted_at && (
				<p className="mt-2 text-muted">
					{ sprintf(
						/* translators: %s: a date. */
						__( 'Accepted the invitation on %s.', 'cliezoo' ),
						formatDate( String( contact.accepted_at ) )
					) }
				</p>
			) }

			{ 'expired' === state && (
				<p className="mt-2 text-warning">
					{ __(
						'The link in their invitation has run out. Send it again for a new one.',
						'cliezoo'
					) }
				</p>
			) }

			{ 'invited' === status && (
				<>
					<p className="mt-2 text-muted">
						{ contact.invited_at
							? sprintf(
									/* translators: %s: a date. */
									__(
										'Invited on %s, and not signed up yet.',
										'cliezoo'
									),
									formatDate( String( contact.invited_at ) )
								)
							: __(
									'Invited, and not signed up yet.',
									'cliezoo'
								) }
					</p>
					<div className="mt-3 flex flex-wrap gap-2">
						<Button
							size="sm"
							icon={ <Mail size={ 14 } aria-hidden="true" /> }
							isPending={ busy }
							onPress={ () =>
								run(
									() =>
										api.post(
											`/contacts/${ contact.uid }/invite/resend`
										),
									__( 'Invitation sent again.', 'cliezoo' )
								)
							}
						>
							{ __( 'Send it again', 'cliezoo' ) }
						</Button>
						<Button
							size="sm"
							variant="ghost"
							onPress={ () => setCancelling( true ) }
						>
							{ __( 'Withdraw invitation', 'cliezoo' ) }
						</Button>
					</div>
				</>
			) }

			{ ( 'active' === status || 'deactivated' === status ) && (
				<div className="mt-3">
					<Switch
						isSelected={ 'active' === status }
						onChange={ ( on: boolean ) => {
							if ( on ) {
								run(
									() =>
										api.post(
											`/contacts/${ contact.uid }/portal`,
											{ active: true }
										),
									__( 'They can sign in again.', 'cliezoo' )
								);
							} else {
								setClosing( true );
							}
						} }
					>
						{ __( 'Can sign in', 'cliezoo' ) }
					</Switch>
					<Select
						label={ __( 'What they can do', 'cliezoo' ) }
						className="mt-3"
						items={ ROLES().map( ( item ) => ( {
							id: item.id,
							label: item.label,
						} ) ) }
						selectedKey={ String(
							contact.portal_role ?? 'client_member'
						) }
						onSelectionChange={ ( key: unknown ) => {
							const next = String( key );
							if ( next !== contact.portal_role ) {
								run(
									() =>
										api.patch(
											`/contacts/${ contact.uid }`,
											{
												portal_role: next,
											}
										),
									__( 'Their role is changed.', 'cliezoo' )
								);
							}
						} }
					/>
					<p className="mt-1.5 text-xs text-subtle">
						{
							ROLES().find(
								( item ) => item.id === contact.portal_role
							)?.help
						}
					</p>
				</div>
			) }

			{ 'client_off' === status && (
				<p className="mt-2 text-muted">
					{ __(
						"Off because this client's portal is off. Turn the client's portal back on and they come with it.",
						'cliezoo'
					) }
				</p>
			) }

			<Dialog
				isOpen={ inviting }
				onOpenChange={ setInviting }
				title={ __( 'Invite to the portal', 'cliezoo' ) }
				description={ sprintf(
					/* translators: %s: the person's name. */
					__(
						'%s gets a link that signs them in — no password needed.',
						'cliezoo'
					),
					contact.name
				) }
				footer={ ( close ) => (
					<>
						<Button variant="ghost" onPress={ close }>
							{ __( 'Cancel', 'cliezoo' ) }
						</Button>
						<Button
							variant="primary"
							isPending={ busy }
							// The dialog closing is the only sign the person
							// has that it worked, so it waits to be told. A
							// refusal keeps the subject and the message they
							// wrote on screen.
							onPress={ async () => {
								const sent = await run(
									() =>
										api.post(
											`/contacts/${ contact.uid }/invite`,
											{
												role,
												notify,
												message,
												subject:
													subject.trim() || undefined,
											}
										),
									notify
										? __( 'Invitation sent.', 'cliezoo' )
										: __(
												'Account created. Tell them yourself when you are ready.',
												'cliezoo'
											)
								);
								if ( sent ) {
									close();
								}
							} }
						>
							{ notify
								? __( 'Send invitation', 'cliezoo' )
								: __( 'Create the account', 'cliezoo' ) }
						</Button>
					</>
				) }
			>
				<div className="space-y-4">
					<Select
						label={ __( 'What they can do', 'cliezoo' ) }
						items={ ROLES().map( ( item ) => ( {
							id: item.id,
							label: item.label,
						} ) ) }
						description={
							ROLES().find( ( item ) => item.id === role )?.help
						}
						selectedKey={ role }
						onSelectionChange={ ( key ) =>
							setRole( String( key ) )
						}
					/>
					<Switch isSelected={ notify } onChange={ setNotify }>
						{ __( 'Email them the invitation', 'cliezoo' ) }
					</Switch>
					{ notify && (
						<TextField
							label={ __( 'Subject', 'cliezoo' ) }
							value={ subject }
							onChange={ setSubject }
							maxLength={ 200 }
							description={ __(
								'Leave it empty for the usual subject.',
								'cliezoo'
							) }
						/>
					) }
					{ notify && (
						<TextField
							label={ __( 'Anything to add?', 'cliezoo' ) }
							multiline
							rows={ 3 }
							value={ message }
							onChange={ setMessage }
							description={ __(
								'Goes into the email, above the link.',
								'cliezoo'
							) }
						/>
					) }
				</div>
			</Dialog>

			{ /*
			 * "Withdraw it", not "Cancel the invitation": the dialog's
			 * own dismiss button says Cancel, and two buttons beginning
			 * with the same word, one of them red, is a choice nobody
			 * should have to read twice.
			 */ }
			<ConfirmDialog
				isOpen={ cancelling }
				onOpenChange={ setCancelling }
				title={ __( 'Withdraw this invitation?', 'cliezoo' ) }
				description={ __(
					'The link stops working and the account goes. The contact stays exactly as it is, and you can invite them again whenever you like.',
					'cliezoo'
				) }
				confirmLabel={ __( 'Withdraw it', 'cliezoo' ) }
				onConfirm={ () =>
					run(
						() =>
							api.post(
								`/contacts/${ contact.uid }/invite/cancel`
							),
						__( 'Invitation withdrawn.', 'cliezoo' )
					)
				}
			/>

			<ConfirmDialog
				isOpen={ closing }
				onOpenChange={ setClosing }
				title={ __( 'Stop them signing in?', 'cliezoo' ) }
				description={ __(
					'They are signed out everywhere and cannot sign in again until you switch this back on. Nothing they have written is deleted.',
					'cliezoo'
				) }
				confirmLabel={ __( 'Switch access off', 'cliezoo' ) }
				onConfirm={ () =>
					run(
						() =>
							api.post( `/contacts/${ contact.uid }/portal`, {
								active: false,
							} ),
						__( 'They are signed out.', 'cliezoo' )
					)
				}
			>
				<p className="text-sm text-muted">
					<ShieldOff
						size={ 14 }
						aria-hidden="true"
						className="me-1.5 inline align-text-bottom"
					/>
					{ __(
						'Use this when somebody leaves the company.',
						'cliezoo'
					) }
				</p>
			</ConfirmDialog>
		</RailPanel>
	);
}
