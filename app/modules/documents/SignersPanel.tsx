/**
 * Who has to sign, and what their signatures prove.
 *
 * The panel is deliberately about people rather than about a signature image.
 * A picture of a name is the least important part of signing: what matters is
 * that this person, at this address, was sent their own link, opened it, and
 * signed *this* version — and that is what is shown here.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import {
	Download,
	PenLine,
	Plus,
	Send,
	ShieldCheck,
	Trash2,
} from 'lucide-react';
import {
	api,
	downloadSent,
	formatDate,
	getBoot,
	useQuery,
	type ApiError,
} from '@cliezoo/data';
import { Slot } from '../../packages/app/slot';
import { CountersignExtras, askedOfUs, type Extras } from './CountersignExtras';
import type { Block } from '../../packages/app/documents/Drawn';
import {
	Badge,
	Button,
	Dialog,
	IconButton,
	Select,
	Skeleton,
	TextField,
	toast,
} from '@cliezoo/ui';

type Signer = {
	uid: string;
	name: string;
	email?: string;
	role?: string;
	status?: string;
	asked_at?: string | null;
	signed_at?: string | null;
	signed_name?: string | null;
	said?: string | null;
};

type Evidence = {
	fingerprint?: string;
	about?: string;
	/** Whether anybody has signed, so there is a certificate to make. */
	certificate?: boolean;
	/** The sealed copy's file, once everybody has signed. */
	signed_copy?: string | null;
	signers?: Array< {
		uid?: string;
		name?: string;
		status?: string;
		signed_at?: string | null;
		as?: string;
		way?: string;
		evidence?: {
			at?: string;
			ip?: string;
			to?: string;
			fingerprint?: string;
		} | null;
	} >;
};

const SIDES = () => [
	{ id: 'client', label: __( 'Their side', 'cliezoo' ) },
	{ id: 'us', label: __( 'Ours', 'cliezoo' ) },
];

const TONE: Record< string, 'neutral' | 'success' | 'danger' > = {
	pending: 'neutral',
	signed: 'success',
	declined: 'danger',
};

const SAYS = (): Record< string, string > => ( {
	pending: __( 'Waiting', 'cliezoo' ),
	signed: __( 'Signed', 'cliezoo' ),
	declined: __( 'Would not sign', 'cliezoo' ),
} );

// How it was signed, in words. The column holds "typed", "drawn", "uploaded",
// which are names for the code rather than sentences for a person.
const HOW = (): Record< string, string > => ( {
	typed: __( 'Typed their name', 'cliezoo' ),
	drawn: __( 'Drew it', 'cliezoo' ),
	uploaded: __( 'Uploaded an image of it', 'cliezoo' ),
} );

/**
 * The mark one signer made, fetched only when somebody asks to see it.
 *
 * Its own read, and on purpose: it is tens of kilobytes, and the evidence this
 * dialog is built from must stay free of it — the audit certificate is built
 * from the same evidence and must never reproduce a signature as a signature.
 *
 * @param root0          Props.
 * @param root0.document The document.
 * @param root0.signer   The signer.
 */
function Mark( { document, signer }: { document: string; signer: string } ) {
	const [ asked, setAsked ] = useState( false );
	const mark = useQuery< { way?: string; mark?: string } >( {
		queryKey: [ 'documents', document, 'mark', signer ],
		enabled: asked,
		queryFn: async () =>
			(
				await api.get< { way?: string; mark?: string } >(
					`/documents/${ document }/signers/${ signer }/mark`
				)
			).data,
	} );

	if ( ! asked ) {
		return (
			<Button
				size="sm"
				variant="ghost"
				className="mt-2"
				onPress={ () => setAsked( true ) }
			>
				{ __( 'Show the mark', 'cliezoo' ) }
			</Button>
		);
	}
	if ( mark.isPending ) {
		return <Skeleton className="mt-2 h-16" />;
	}
	if ( ! mark.data?.mark ) {
		return (
			<p className="mt-2 text-xs text-muted">
				{ __(
					'There is no picture: this was signed by typing a name, which is the signature.',
					'cliezoo'
				) }
			</p>
		);
	}
	return (
		<img
			src={ mark.data.mark }
			alt={ __( 'The mark this person signed with', 'cliezoo' ) }
			className="mt-2 max-h-24 rounded border border-line bg-white p-1"
		/>
	);
}

/**
 * The panel.
 *
 * @param root0        Props.
 * @param root0.uid    The document.
 * @param root0.sent   Whether it has gone out.
 * @param root0.blocks
 */
export function SignersPanel( {
	uid,
	sent,
	blocks = [],
}: {
	uid: string;
	sent: boolean;
	/** The document's blocks, for what it asks of the studio's signer. */
	blocks?: Block[];
} ) {
	// Countersigning, once asked for what the document wants beside it.
	const [ extrasFor, setExtrasFor ] = useState< Signer | null >( null );
	const [ adding, setAdding ] = useState( false );
	const [ showing, setShowing ] = useState( false );
	const [ busy, setBusy ] = useState( false );

	const signers = useQuery< Signer[] >( {
		queryKey: [ 'document_signers', 'of', uid ],
		queryFn: async () =>
			(
				await api.get< Signer[] >( '/document_signers', {
					filter: JSON.stringify( {
						field: 'document',
						op: 'eq',
						value: uid,
					} ),
					sort: 'position',
					limit: 50,
				} )
			).data,
	} );
	const rows = signers.data ?? [];

	const evidence = useQuery< Evidence >( {
		queryKey: [ 'documents', 'evidence', uid ],
		enabled: showing,
		queryFn: async () =>
			( await api.get< Evidence >( `/documents/${ uid }/evidence` ) )
				.data,
	} );

	const remove = async ( signer: Signer ) => {
		try {
			await api.delete( `/document_signers/${ signer.uid }` );
			signers.refetch();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const askThem = async () => {
		if ( busy ) {
			return;
		}
		setBusy( true );
		try {
			const { data } = await api.post< { asked: number } >(
				`/documents/${ uid }/sign-requests`
			);
			toast.success(
				sprintf(
					/* translators: %d: how many people were asked. */
					__( '%d asked, each with their own link.', 'cliezoo' ),
					data.asked
				)
			);
			signers.refetch();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	// A nudge for whoever was asked and has not signed, with the link they
	// already have; the server holds back anybody reminded in the last day.
	const remindThem = async () => {
		if ( busy ) {
			return;
		}
		setBusy( true );
		try {
			const { data } = await api.post< {
				reminded: number;
				recently: number;
			} >( `/documents/${ uid }/sign-reminders` );
			toast.success(
				data.reminded > 0
					? sprintf(
							/* translators: %d: how many people were reminded. */
							__( '%d reminded.', 'cliezoo' ),
							data.reminded
						)
					: __(
							'Nobody to remind just now: everybody waiting was reminded in the last day.',
							'cliezoo'
						)
			);
			signers.refetch();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	// Countersigning in one press, with the signature the member saved on
	// their account page, for their own place on the studio's side only.
	const myAddress = String( getBoot().user?.email ?? '' ).toLowerCase();
	const isMine = ( one: Signer ) =>
		'us' === one.role &&
		'' !== myAddress &&
		myAddress === String( one.email ?? '' ).toLowerCase();
	const signAsMe = async ( signer: Signer, extras?: Extras ) => {
		if ( busy ) {
			return;
		}
		const asked = askedOfUs( blocks );
		if ( ! extras && ( asked.fields.length || asked.ask.length ) ) {
			setExtrasFor( signer );
			return;
		}
		setExtrasFor( null );
		setBusy( true );
		try {
			await api.post(
				`/document_signers/${ signer.uid }/sign`,
				extras ?? {}
			);
			toast.success(
				__( 'Signed, with your saved signature.', 'cliezoo' )
			);
			signers.refetch();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const waiting = rows.filter(
		( one ) => 'pending' === ( one.status ?? 'pending' )
	).length;

	return (
		<section
			aria-label={ __( 'Signatures', 'cliezoo' ) }
			className="rounded-lg border border-line bg-surface p-4"
		>
			{ !! extrasFor && (
				<CountersignExtras
					blocks={ blocks }
					onSign={ ( extras ) => signAsMe( extrasFor, extras ) }
					onCancel={ () => setExtrasFor( null ) }
				/>
			) }
			<div className="mb-2 flex items-center justify-between gap-2">
				<h2 className="flex items-center gap-2 text-sm font-semibold text-fg">
					<PenLine size={ 14 } aria-hidden="true" />
					{ __( 'Signatures', 'cliezoo' ) }
				</h2>
				<Button
					size="sm"
					variant="ghost"
					icon={ <Plus size={ 14 } aria-hidden="true" /> }
					onPress={ () => setAdding( true ) }
				>
					{ __( 'Add somebody', 'cliezoo' ) }
				</Button>
			</div>

			{ signers.isPending && <Skeleton className="h-16" /> }

			{ ! signers.isPending && ! rows.length && (
				<p className="text-sm text-muted">
					{ __(
						'Nobody has to sign this. Add the people who do, and each will get their own link — their own, because that is what records who signed.',
						'cliezoo'
					) }
				</p>
			) }

			{ !! rows.length && (
				<ul className="flex flex-col gap-2">
					{ rows.map( ( one ) => (
						<li
							key={ one.uid }
							className="flex flex-wrap items-baseline gap-2 border-b border-line pb-2 last:border-b-0 last:pb-0"
						>
							<span className="flex-1 text-sm text-fg">
								{ one.name }
								{ 'us' === one.role && (
									<span className="ms-2 text-xs text-muted">
										{ __( 'ours', 'cliezoo' ) }
									</span>
								) }
							</span>
							<Badge
								tone={
									TONE[ one.status ?? 'pending' ] ?? 'neutral'
								}
							>
								{ SAYS()[ one.status ?? 'pending' ] ??
									String( one.status ) }
							</Badge>
							{ !! one.signed_at && (
								<span className="text-xs text-muted">
									{ formatDate( String( one.signed_at ) ) }
								</span>
							) }
							{ sent &&
								isMine( one ) &&
								'pending' === ( one.status ?? 'pending' ) && (
									<Button
										size="sm"
										variant="secondary"
										isDisabled={ busy }
										icon={
											<PenLine
												size={ 14 }
												aria-hidden="true"
											/>
										}
										onPress={ () => signAsMe( one ) }
									>
										{ __(
											'Sign with my saved signature',
											'cliezoo'
										) }
									</Button>
								) }
							{ 'pending' === ( one.status ?? 'pending' ) && (
								<IconButton
									size="sm"
									variant="ghost"
									label={ sprintf(
										/* translators: %s: somebody's name. */
										__( 'Take %s off', 'cliezoo' ),
										one.name
									) }
									icon={
										<Trash2
											size={ 14 }
											aria-hidden="true"
										/>
									}
									onPress={ () => remove( one ) }
								/>
							) }
						</li>
					) ) }
				</ul>
			) }

			{ !! rows.length && (
				<div className="mt-3 flex flex-wrap gap-2">
					{ waiting > 0 && (
						<Button
							size="sm"
							variant="primary"
							isDisabled={ ! sent || busy }
							icon={ <Send size={ 14 } aria-hidden="true" /> }
							onPress={ askThem }
						>
							{ __( 'Ask them to sign', 'cliezoo' ) }
						</Button>
					) }
					{ rows.some(
						( one ) => 'pending' === one.status && !! one.asked_at
					) && (
						<Button
							size="sm"
							isDisabled={ busy }
							onPress={ remindThem }
						>
							{ __( 'Remind them', 'cliezoo' ) }
						</Button>
					) }
					<Button
						size="sm"
						variant="ghost"
						icon={ <ShieldCheck size={ 14 } aria-hidden="true" /> }
						onPress={ () => setShowing( true ) }
					>
						{ __( 'What it proves', 'cliezoo' ) }
					</Button>
				</div>
			) }

			<Slot name="document.signers" props={ { document: uid } } />

			{ ! sent && !! rows.length && (
				<p className="mt-2 text-xs text-muted">
					{ __(
						'Send the document first — nobody signs something they have not been shown.',
						'cliezoo'
					) }
				</p>
			) }

			{ adding && (
				<AddSigner
					document={ uid }
					onClose={ () => setAdding( false ) }
					onAdded={ () => signers.refetch() }
				/>
			) }

			<Dialog
				isOpen={ showing }
				onOpenChange={ ( open: boolean ) =>
					! open && setShowing( false )
				}
				size="lg"
				title={ __( 'What the signatures prove', 'cliezoo' ) }
			>
				{ evidence.isPending && <Skeleton className="h-32" /> }
				{ !! evidence.data && (
					<div className="flex flex-col gap-3 text-sm">
						<p className="text-muted">
							{ __(
								'The fingerprint is of the words that were sent. A different answer means they changed afterwards.',
								'cliezoo'
							) }
						</p>
						<p className="break-all rounded border border-line p-2 font-mono text-xs">
							{ String( evidence.data.fingerprint ?? '' ) }
						</p>
						<ul className="flex flex-col gap-3">
							{ ( evidence.data.signers ?? [] ).map(
								( one, at ) => (
									<li
										key={ at }
										className="rounded border border-line p-3"
									>
										<p className="font-medium text-fg">
											{ String( one.name ?? '' ) }
										</p>
										<dl className="mt-1 grid gap-1 text-xs sm:grid-cols-2">
											{ [
												[
													__(
														'Signed as',
														'cliezoo'
													),
													String( one.as ?? '' ),
												],
												[
													__( 'How', 'cliezoo' ),
													HOW()[
														String( one.way ?? '' )
													] ?? '',
												],
												[
													__( 'When', 'cliezoo' ),
													String(
														one.evidence?.at ?? ''
													),
												],
												[
													__( 'From', 'cliezoo' ),
													String(
														one.evidence?.ip ?? ''
													),
												],
												[
													__( 'Sent to', 'cliezoo' ),
													String(
														one.evidence?.to ?? ''
													),
												],
											]
												.filter(
													( [ , what ] ) =>
														'' !== what
												)
												.map( ( [ label, what ] ) => (
													<div key={ label }>
														<dt className="text-muted">
															{ label }
														</dt>
														<dd className="text-fg">
															{ what }
														</dd>
													</div>
												) ) }
										</dl>
										{ 'signed' === String( one.status ) &&
											!! one.uid && (
												<Mark
													document={ uid }
													signer={ String( one.uid ) }
												/>
											) }
									</li>
								)
							) }
						</ul>
						{ ( !! evidence.data.certificate ||
							!! evidence.data.signed_copy ) && (
							<div className="flex flex-wrap gap-2">
								{ !! evidence.data.certificate && (
									<Button
										size="sm"
										icon={
											<Download
												size={ 14 }
												aria-hidden="true"
											/>
										}
										onPress={ () =>
											downloadSent(
												`/documents/${ uid }/certificate`
											).catch( ( error ) =>
												toast.error(
													( error as ApiError )
														.message
												)
											)
										}
									>
										{ __( 'Audit certificate', 'cliezoo' ) }
									</Button>
								) }
								{ !! evidence.data.signed_copy && (
									<Button
										size="sm"
										icon={
											<ShieldCheck
												size={ 14 }
												aria-hidden="true"
											/>
										}
										onPress={ async () => {
											try {
												const where = await api.get< {
													url: string;
												} >(
													`/documents/${ uid }/signed-copy`
												);
												window.location.assign(
													where.data.url
												);
											} catch ( error ) {
												toast.error(
													( error as ApiError )
														.message
												);
											}
										} }
									>
										{ __(
											'Sealed signed copy',
											'cliezoo'
										) }
									</Button>
								) }
							</div>
						) }
						{ !! evidence.data.about && (
							<p className="text-xs text-muted">
								{ evidence.data.about }
							</p>
						) }
					</div>
				) }
			</Dialog>
		</section>
	);
}

/**
 * Naming somebody who has to sign.
 *
 * Its own component so its own state — the name, the address, the side, and
 * whether a request is in the air — lives exactly as long as the dialog does.
 * Held on the panel instead, it outlived the dialog: a second open inherited
 * what the first one left behind, and a flag left set disables the button
 * somebody is trying to press.
 *
 * @param root0          Props.
 * @param root0.document The document they are signing.
 * @param root0.onClose  Called when it should go away.
 * @param root0.onAdded  Called once somebody has been added.
 */
function AddSigner( {
	document: uid,
	onClose,
	onAdded,
}: {
	document: string;
	onClose: () => void;
	onAdded: () => void;
} ) {
	const [ name, setName ] = useState( '' );
	const [ email, setEmail ] = useState( '' );
	const [ side, setSide ] = useState( 'client' );
	// A create button that stays live while the request is in the air is a
	// create button that makes two of everything on a slow connection.
	const [ busy, setBusy ] = useState( false );

	const add = async () => {
		if ( busy ) {
			return;
		}
		setBusy( true );
		try {
			await api.post( '/document_signers', {
				document: uid,
				name,
				email,
				role: side,
			} );
			onAdded();
			onClose();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Dialog
			isOpen
			onOpenChange={ ( open: boolean ) => ! open && onClose() }
			title={ __( 'Who has to sign', 'cliezoo' ) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isDisabled={
							busy || '' === name.trim() || '' === email.trim()
						}
						onPress={ add }
					>
						{ __( 'Add them', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="flex flex-col gap-3">
				<TextField
					label={ __( 'Their name', 'cliezoo' ) }
					value={ name }
					onChange={ setName }
				/>
				<TextField
					label={ __( 'Their email', 'cliezoo' ) }
					type="email"
					value={ email }
					onChange={ setEmail }
					description={ __(
						'Their own link goes here, and which link was used is part of what the signature proves.',
						'cliezoo'
					) }
				/>
				<Select
					label={ __( 'Which side', 'cliezoo' ) }
					selectedKey={ side }
					onSelectionChange={ ( key ) => setSide( String( key ) ) }
					items={ SIDES() }
				/>
			</div>
		</Dialog>
	);
}
