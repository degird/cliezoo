/**
 * The client's own people, in their portal: who else at the company has a
 * way in, and a way to bring somebody else — straight away for a Client
 * Admin, as a request for anybody else.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { UserPlus } from 'lucide-react';
import {
	api,
	getBoot,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Badge,
	Button,
	ConfirmDialog,
	Dialog,
	ErrorState,
	Select,
	TextField,
	toast,
} from '@cliezoo/ui';
import { PeoplePanel, type HomePerson } from './HomeParts';

interface Colleague extends HomePerson {
	role: string;
	status: string;
	me: boolean;
}

const ROLES = (): Record< string, string > => ( {
	client_admin: __( 'Client Admin', 'cliezoo' ),
	client_member: __( 'Client Member', 'cliezoo' ),
	client_viewer: __( 'Client Viewer', 'cliezoo' ),
} );

const STATES = (): Record< string, string > => ( {
	requested: __( 'Asked for', 'cliezoo' ),
	invited: __( 'Invited', 'cliezoo' ),
	expired: __( 'Invitation ran out', 'cliezoo' ),
} );

export function Colleagues( { initial }: { initial: HomePerson[] } ) {
	const role = getBoot().user?.role ?? '';
	const admin = 'client_admin' === role;
	const canAsk = admin || 'client_member' === role;
	const queries = useQueryClient();
	const [ open, setOpen ] = useState( false );
	const [ name, setName ] = useState( '' );
	const [ email, setEmail ] = useState( '' );
	const [ title, setTitle ] = useState( '' );
	const [ asRole, setAsRole ] = useState( 'client_member' );
	const [ busy, setBusy ] = useState( false );

	const everyone = useQuery( {
		queryKey: [ 'portal', 'colleagues' ],
		enabled: admin,
		queryFn: async () =>
			( await api.get< Colleague[] >( '/portal/colleagues' ) ).data,
	} );

	const refresh = () =>
		queries.invalidateQueries( { queryKey: [ 'portal' ] } );

	const send = async () => {
		setBusy( true );
		try {
			const result = (
				await api.post< { status: string } >( '/portal/colleagues', {
					name: name.trim(),
					email: email.trim(),
					title: title.trim() || undefined,
					role: asRole,
				} )
			).data;
			toast.success(
				'requested' === result.status
					? __(
							'Asked. A Client Admin or your team will say yes.',
							'cliezoo'
						)
					: __( 'Invitation sent.', 'cliezoo' )
			);
			setOpen( false );
			setName( '' );
			setEmail( '' );
			setTitle( '' );
			await refresh();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	// Declining cannot be undone from here — the request goes, and the
	// person has to ask again — so it is asked first, by name.
	const [ declining, setDeclining ] = useState< Colleague | null >( null );

	const answer = async ( uid: string, yes: boolean ) => {
		try {
			await api.post(
				`/portal/colleagues/${ uid }/${ yes ? 'approve' : 'decline' }`
			);
			toast.success(
				yes
					? __( 'Invitation sent.', 'cliezoo' )
					: __( 'Declined.', 'cliezoo' )
			);
			await refresh();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const waiting = ( everyone.data ?? [] ).filter(
		( one ) => 'requested' === one.status
	);
	const pending = ( everyone.data ?? [] ).filter( ( one ) =>
		[ 'invited', 'expired' ].includes( one.status )
	);

	return (
		<div className="space-y-3">
			<PeoplePanel
				id="portal-colleagues"
				title={ __( 'Your colleagues', 'cliezoo' ) }
				people={ initial }
			/>

			{ /* Requests waiting on the client admin simply vanishing is
			     the worst way for this to fail: nobody knows there is
			     anything to answer. */ }
			{ admin && everyone.isError && (
				<ErrorState
					error={ everyone.error }
					title={ __(
						'Your colleagues could not be loaded.',
						'cliezoo'
					) }
					onRetry={ () => everyone.refetch() }
				/>
			) }

			{ admin && waiting.length > 0 && (
				<section
					aria-labelledby="portal-asked"
					className="rounded-lg border border-line bg-raised p-4"
				>
					<h2
						id="portal-asked"
						className="mb-2 text-sm font-semibold text-fg"
					>
						{ __( 'Asked for', 'cliezoo' ) }
					</h2>
					<ul className="space-y-2">
						{ waiting.map( ( one ) => (
							<li
								key={ one.uid }
								className="flex flex-wrap items-center gap-2 text-sm"
							>
								<span className="min-w-0 flex-1 truncate">
									{ one.name }
									<span className="block truncate text-xs text-muted">
										{ [ one.email, ROLES()[ one.role ] ]
											.filter( Boolean )
											.join( ' · ' ) }
									</span>
								</span>
								<Button
									size="sm"
									variant="primary"
									onPress={ () => answer( one.uid, true ) }
								>
									{ __( 'Invite', 'cliezoo' ) }
								</Button>
								<Button
									size="sm"
									variant="ghost"
									onPress={ () => setDeclining( one ) }
								>
									{ __( 'Decline', 'cliezoo' ) }
								</Button>
							</li>
						) ) }
					</ul>
				</section>
			) }

			{ admin && pending.length > 0 && (
				<ul className="space-y-1 text-xs text-muted">
					{ pending.map( ( one ) => (
						<li key={ one.uid } className="flex items-center gap-2">
							<span className="truncate">{ one.name }</span>
							<Badge
								tone={
									'expired' === one.status
										? 'warning'
										: 'neutral'
								}
							>
								{ STATES()[ one.status ] ?? one.status }
							</Badge>
						</li>
					) ) }
				</ul>
			) }

			<ConfirmDialog
				isOpen={ null !== declining }
				onOpenChange={ ( on ) => ! on && setDeclining( null ) }
				title={
					declining
						? sprintf(
								/* translators: %s: a person's name. */
								__( 'Turn down %s?', 'cliezoo' ),
								declining.name
							)
						: ''
				}
				description={ __(
					'Their request goes, and there is no way back to it from here. They can ask again.',
					'cliezoo'
				) }
				confirmLabel={ __( 'Turn it down', 'cliezoo' ) }
				onConfirm={ () => declining && answer( declining.uid, false ) }
			/>

			{ canAsk && (
				<Button
					size="sm"
					icon={ <UserPlus size={ 15 } aria-hidden="true" /> }
					onPress={ () => setOpen( true ) }
				>
					{ admin
						? __( 'Invite a colleague', 'cliezoo' )
						: __( 'Ask for a colleague', 'cliezoo' ) }
				</Button>
			) }

			{ open && (
				<Dialog
					isOpen
					size="sm"
					onOpenChange={ ( on ) => ! on && setOpen( false ) }
					title={
						admin
							? __( 'Invite a colleague', 'cliezoo' )
							: __( 'Ask for a colleague', 'cliezoo' )
					}
					description={
						admin
							? undefined
							: __(
									'A Client Admin at your company, or the team you work with, says yes before they are invited.',
									'cliezoo'
								)
					}
					footer={ ( close ) => (
						<>
							<Button variant="ghost" onPress={ close }>
								{ __( 'Cancel', 'cliezoo' ) }
							</Button>
							<Button
								variant="primary"
								isPending={ busy }
								isDisabled={ ! name.trim() || ! email.trim() }
								onPress={ send }
							>
								{ admin
									? __( 'Send the invitation', 'cliezoo' )
									: __( 'Ask', 'cliezoo' ) }
							</Button>
						</>
					) }
				>
					<div className="space-y-3">
						<TextField
							label={ __( 'Name', 'cliezoo' ) }
							value={ name }
							onChange={ setName }
							isRequired
							autoComplete="off"
						/>
						<TextField
							label={ __( 'Email', 'cliezoo' ) }
							type="email"
							value={ email }
							onChange={ setEmail }
							isRequired
							autoComplete="off"
						/>
						<TextField
							label={ __( 'Job title', 'cliezoo' ) }
							value={ title }
							onChange={ setTitle }
						/>
						<Select
							label={ __( 'What they can do', 'cliezoo' ) }
							items={ Object.entries( ROLES() )
								.filter(
									( [ id ] ) => admin || 'client_admin' !== id
								)
								.map( ( [ id, label ] ) => ( { id, label } ) ) }
							selectedKey={ asRole }
							onSelectionChange={ ( key: unknown ) =>
								setAsRole( String( key ) )
							}
						/>
					</div>
				</Dialog>
			) }
		</div>
	);
}
