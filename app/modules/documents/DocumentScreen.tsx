/**
 * One document: what it says on the left, what has happened to it on the right.
 *
 * Once it has been sent the editor stops offering anything, because the server
 * will refuse it — a screen that offers a field the server refuses is a screen
 * that lies. Changing a sent document means copying it, and the button for that
 * is where the editor used to be.
 */
import { Suspense, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { useNavigate, useParams } from '@tanstack/react-router';
import {
	ArrowRightCircle,
	Columns2,
	Copy,
	Download,
	Eye,
	FileText,
	Link2,
	Lock,
	LayoutTemplate,
	Printer,
	Receipt,
	Send,
	ThumbsUp,
	XCircle,
} from 'lucide-react';
import {
	getBoot,
	api,
	downloadSent,
	formatDate,
	formatMoney,
	formatTime,
	pickedMoment,
	useQueryClient,
	useRecord,
	type ApiError,
} from '@cliezoo/data';
import {
	Alert,
	Badge,
	Checkbox,
	Select,
	Button,
	Dialog,
	ErrorState,
	Menu,
	MenuItem,
	MenuTrigger,
	Skeleton,
	TextField,
	toast,
} from '@cliezoo/ui';
import { PageHeader } from '../../shell/Page';
import { NotesPanel } from '../../packages/app/record/NotesPanel';
import { QuestionsPanel } from './QuestionsPanel';
import { MoveDocument } from './MoveDocument';
import { ActivityFeed } from '../../packages/app';
import { Slot } from '../../packages/app/slot';
import { contentSaver } from '../../packages/app/registry';
import { copyText } from '../../packages/app/copy';
import { BlockEditor, type Block } from './BlockEditor';
import { CatalogueFor } from '../../packages/app/pricing';
import { DocumentPreview, type Page } from './DocumentPreview';
import { PageSetup } from './PageSetup';
import { SignersPanel } from './SignersPanel';
import { VariablesPanel } from './VariablesPanel';
import { ClientRecord } from '../portal/ClientRecord';
import { ProjectFromDocument } from './ProjectFromDocument';
import { RemindersCard } from '../../packages/app/record/RemindersPanel';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { PROMISES } from './DocumentsScreen';

type Doc = Record< string, unknown > & { uid: string; name: string };

type Tone = 'neutral' | 'success' | 'danger' | 'warning' | 'accent';

const TONE: Record< string, Tone > = {
	draft: 'neutral',
	awaiting_approval: 'warning',
	approved: 'accent',
	sent: 'accent',
	viewed: 'accent',
	accepted: 'success',
	declined: 'danger',
	expired: 'warning',
	void: 'neutral',
	terminated: 'neutral',
	renewed: 'neutral',
};

const SAYS = (): Record< string, string > => ( {
	draft: __( 'Draft', 'cliezoo' ),
	awaiting_approval: __( 'Waiting to be approved', 'cliezoo' ),
	approved: __( 'Approved', 'cliezoo' ),
	sent: __( 'Sent', 'cliezoo' ),
	viewed: __( 'Opened', 'cliezoo' ),
	accepted: __( 'Accepted', 'cliezoo' ),
	declined: __( 'Declined', 'cliezoo' ),
	expired: __( 'Closed', 'cliezoo' ),
	void: __( 'Void', 'cliezoo' ),
	terminated: __( 'Ended', 'cliezoo' ),
	renewed: __( 'Renewed', 'cliezoo' ),
} );

/** Where a document's signatures stand, worked out from its signers. */
const SIGNING = (): Record< string, [ string, Tone ] > => ( {
	waiting: [ __( 'Waiting for signatures', 'cliezoo' ), 'warning' ],
	partly: [ __( 'Partly signed', 'cliezoo' ), 'accent' ],
	all: [ __( 'Signed by everybody', 'cliezoo' ), 'success' ],
	declined: [ __( 'A signer declined', 'cliezoo' ), 'danger' ],
} );

const KIND = (): Record< string, string > => ( {
	quote: __( 'Quote', 'cliezoo' ),
	proposal: __( 'Proposal', 'cliezoo' ),
	contract: __( 'Contract', 'cliezoo' ),
	sow: __( 'Statement of work', 'cliezoo' ),
} );

const SIGNABLE = [ 'contract', 'sow' ];

function StaffDocumentScreen() {
	const { uid } = useParams( { strict: false } ) as { uid: string };
	const navigate = useNavigate();
	const doc = useRecord< Doc >( '/documents', uid );
	const queries = useQueryClient();
	// Its trail too: an act done here is a line there.
	const reread = () => {
		doc.refetch();
		queries.invalidateQueries( { queryKey: [ 'activity' ] } );
	};
	const [ sending, setSending ] = useState( false );
	const [ showing, setShowing ] = useState( false );
	// The editor and the preview side by side, the preview following what
	// is typed before it is saved.
	const [ beside, setBeside ] = useState( false );
	const [ live, setLive ] = useState< Block[] | null >( null );
	const [ keeping, setKeeping ] = useState( false );
	const [ templateName, setTemplateName ] = useState( '' );
	const [ to, setTo ] = useState( '' );
	// Copied in, as addresses separated by commas.
	const [ cc, setCc ] = useState( '' );
	// The email as it will go, when asked for; and who it goes to.
	const [ looked, setLooked ] = useState< {
		subject: string;
		html: string;
		to: string;
		from: string;
		contact: string;
		portal: string;
	} | null >( null );
	// Who the email says it is from: the workspace, or the sender.
	const [ fromWhom, setFromWhom ] = useState< 'workspace' | 'me' >(
		'workspace'
	);
	const [ note, setNote ] = useState( '' );
	// A moment to send it at instead of now.
	const [ at, setAt ] = useState( '' );
	// This one's own subject line, instead of the template's.
	const [ subject, setSubject ] = useState( '' );
	// Its details, while it has not gone out: once it has, what the client
	// read is fixed, and a change is a new version.
	const [ detailing, setDetailing ] = useState( false );

	const record = doc.data;
	const status = String( record?.status ?? 'draft' );
	const sent = !! record?.sent_at;
	// Approving is an Owner's or an Admin's, as the server holds it: a writer
	// approving their own price is not a second pair of eyes. The server
	// says who may (`can_approve`), which Pro's approval rules change.
	const me = getBoot().user;
	const approver =
		'boolean' === typeof record?.can_approve
			? record.can_approve
			: !! me && ( me.admin || 'owner' === me.role );
	// Whether it has to be approved before it goes: marked so, or matched by
	// one of Pro's approval rules.
	const needsApproval =
		'boolean' === typeof record?.needs_approval
			? record.needs_approval
			: !! record?.approval_needed;
	const rule = record?.approval_rule as
		{ name: string; waiting_on: string[] } | undefined;
	const [ voiding, setVoiding ] = useState( false );
	const [ ending, setEnding ] = useState( false );
	const [ endOn, setEndOn ] = useState( '' );
	const [ why, setWhy ] = useState( '' );
	const depositLabel = depositLabelOf( record );
	const value = record?.value as
		{ amount: number; currency: string } | undefined;
	const blocks = ( record?.content ?? [] ) as Block[];
	// An agreement signed elsewhere: the file is the document, so there is no
	// wording to edit and nothing to ask anybody to sign.
	const filed = ( record?.file ?? null ) as {
		name: string;
		url: string;
		size: number;
	} | null;
	const signedOn = record?.signed_at
		? formatDate( String( record.signed_at ) )
		: '';

	const save = async (
		content: Block[],
		base: Block[]
	): Promise< Block[] > => {
		const etag = String( record?.etag ?? '' );
		// An add-on may merge with what others saved meanwhile (Pro's
		// co-editing); otherwise a save made on an older version is refused
		// rather than written over somebody else's.
		const saver = contentSaver< Block[] >( 'documents' );
		let kept: Block[] = content;
		try {
			if ( saver ) {
				kept =
					( await saver( { uid, content, base, etag } ) ) || content;
			} else {
				await api.patch(
					`/documents/${ uid }`,
					{ content },
					etag ? { ifMatch: etag } : undefined
				);
			}
		} catch ( failure ) {
			const problem = failure as ApiError;
			if (
				409 === problem.status ||
				412 === problem.status ||
				'cliezoo_stale' === problem.code
			) {
				throw new Error(
					__(
						'Somebody else saved this document since you opened it. Copy what you changed, then reload to see theirs.',
						'cliezoo'
					)
				);
			}
			throw failure;
		}
		reread();
		return kept;
	};

	const lookFirst = async () => {
		try {
			const { data } = await api.post< NonNullable< typeof looked > >(
				`/documents/${ uid }/send/preview`,
				{ to, subject, message: note, from: fromWhom }
			);
			setLooked( data );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const invite = async ( contact: string ) => {
		try {
			await api.post( `/contacts/${ contact }/invite`, { notify: true } );
			toast.success(
				__( 'Invited. They can open it in the portal too.', 'cliezoo' )
			);
			setLooked( ( was ) =>
				was ? { ...was, portal: 'invited' } : was
			);
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const send = async () => {
		try {
			const { data } = await api.post< {
				url?: string;
				scheduled_for?: string;
			} >( `/documents/${ uid }/send`, {
				to,
				cc: cc
					.split( ',' )
					.map( ( one ) => one.trim() )
					.filter( Boolean ),
				message: note,
				subject,
				from: fromWhom,
				at: pickedMoment( at ),
			} );
			toast.success(
				data.scheduled_for
					? sprintf(
							/* translators: %s: a date and time. */
							__( 'Set to go on %s.', 'cliezoo' ),
							formatDate( data.scheduled_for ) +
								' ' +
								formatTime( data.scheduled_for )
						)
					: __( 'Sent, and frozen as it was.', 'cliezoo' )
			);
			setSending( false );
			setNote( '' );
			setAt( '' );
			reread();
			if ( data.url ) {
				copyText( data.url, __( 'Link copied as well.', 'cliezoo' ) );
			}
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	// Put up for approval: the one way into "Waiting to be approved".
	const askApproval = async () => {
		try {
			await api.post( `/documents/${ uid }/submit` );
			toast.success( __( 'Asked. It waits to be approved.', 'cliezoo' ) );
			reread();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const callOff = async () => {
		try {
			await api.post( `/documents/${ uid }/void`, { why } );
			toast.success(
				__( 'Called off. It keeps its number.', 'cliezoo' )
			);
			setVoiding( false );
			setWhy( '' );
			reread();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const endIt = async () => {
		try {
			await api.post( `/documents/${ uid }/terminate`, {
				why,
				on: endOn,
			} );
			toast.success( __( 'Ended. What was signed is kept.', 'cliezoo' ) );
			setEnding( false );
			setWhy( '' );
			setEndOn( '' );
			reread();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const callBack = async () => {
		try {
			await api.post( `/documents/${ uid }/call-back` );
			toast.success( __( 'Called back. It will not go.', 'cliezoo' ) );
			reread();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const approve = async () => {
		try {
			await api.post( `/documents/${ uid }/approve`, { yes: true } );
			toast.success( __( 'Approved.', 'cliezoo' ) );
			reread();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	// The other answer (A-0128): back to whoever wrote it, with what to
	// change. The server always took it; the screen offered only yes.
	const [ sendingBack, setSendingBack ] = useState( false );
	const [ backNote, setBackNote ] = useState( '' );
	const sendBack = async () => {
		try {
			await api.post( `/documents/${ uid }/approve`, {
				yes: false,
				note: backNote,
			} );
			toast.success( __( 'Sent back to change.', 'cliezoo' ) );
			setSendingBack( false );
			setBackNote( '' );
			reread();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	// What happens after yes. Each of these is a place the same twenty
	// numbers would otherwise be typed a second time.
	const [ projecting, setProjecting ] = useState( false );
	const turn = async ( where: string ) => {
		try {
			if ( 'invoice' === where || 'deposit' === where ) {
				const { data } = await api.post< {
					invoice: { uid: string; number: string };
				} >( `/documents/${ uid }/invoice`, {
					deposit: 'deposit' === where,
				} );
				toast.success(
					sprintf(
						/* translators: %s: an invoice number. */
						__( 'Invoice %s is ready to send.', 'cliezoo' ),
						data.invoice?.number ?? ''
					)
				);
				reread();
				navigate( {
					to: '/invoices/$uid',
					params: { uid: data.invoice.uid },
				} );
				return;
			}
			if ( 'project' === where ) {
				// Asked first: from which template, and with what welcome.
				setProjecting( true );
				return;
			}
			const { data } = await api.post< { made: { uid: string } } >(
				`/documents/${ uid }/turn`,
				{ kind: where }
			);
			toast.success( __( 'Started, with the same words.', 'cliezoo' ) );
			navigate( {
				to: '/documents/$uid',
				params: { uid: data.made.uid },
			} );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const keep = async () => {
		try {
			await api.post( `/documents/${ uid }/template`, {
				name: templateName,
			} );
			toast.success(
				__( 'Kept. It is in the template list now.', 'cliezoo' )
			);
			setKeeping( false );
			setTemplateName( '' );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const copy = async () => {
		try {
			const { data } = await api.post< { uid: string } >(
				`/documents/${ uid }/copy`
			);
			toast.success( __( 'Copied as a new draft.', 'cliezoo' ) );
			navigate( { to: '/documents/$uid', params: { uid: data.uid } } );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	if ( doc.isPending ) {
		return <Skeleton className="m-4 h-96" />;
	}
	if ( doc.error ) {
		return (
			<div className="p-4">
				<ErrorState
					error={ doc.error }
					onRetry={ () => doc.refetch() }
				/>
			</div>
		);
	}

	return (
		<>
			<PageHeader
				title={ String( record?.name ?? '' ) }
				meta={
					<span className="flex flex-wrap items-center gap-2">
						<span className="text-xs tabular-nums text-muted">
							{ String( record?.number ?? '' ) }
						</span>
						<Badge tone="neutral">
							{ KIND()[ String( record?.kind ?? '' ) ] ??
								String( record?.kind ?? '' ) }
						</Badge>
						<Badge tone={ TONE[ status ] ?? 'neutral' }>
							{ SAYS()[ status ] ?? status }
						</Badge>
						{ !! SIGNING()[ String( record?.signing ?? '' ) ] &&
							! [ 'accepted', 'terminated', 'renewed' ].includes(
								status
							) && (
								<Badge
									tone={
										SIGNING()[
											String( record?.signing )
										][ 1 ]
									}
								>
									{
										SIGNING()[
											String( record?.signing )
										][ 0 ]
									}
								</Badge>
							) }
						{ !! record?.awaiting_deposit && (
							<Badge tone="warning">
								{ __( 'Waiting for the deposit', 'cliezoo' ) }
							</Badge>
						) }
						{ !! value && value.amount > 0 && (
							<span className="text-sm tabular-nums text-fg">
								{ formatMoney( value.amount, value.currency ) }
							</span>
						) }
						{ sent && (
							<span className="flex items-center gap-1 text-xs text-muted">
								<Lock size={ 12 } aria-hidden="true" />
								{ __(
									'Sent, so the wording is fixed',
									'cliezoo'
								) }
							</span>
						) }
					</span>
				}
				actions={
					<>
						<Slot
							name="document.toolbar"
							variant="chip"
							props={ { document: uid } }
						/>
						{ ! sent && !! record?.send_at && (
							<Button variant="ghost" onPress={ callBack }>
								{ sprintf(
									/* translators: %s: a date and time. */
									__(
										'Goes on %s — call it back',
										'cliezoo'
									),
									formatDate( String( record.send_at ) ) +
										' ' +
										formatTime( String( record.send_at ) )
								) }
							</Button>
						) }
						{ ! sent && !! record && (
							<Button onPress={ () => setDetailing( true ) }>
								{ __( 'Edit the details', 'cliezoo' ) }
							</Button>
						) }
						{ needsApproval && 'draft' === status && ! sent && (
							<Button
								icon={
									<ThumbsUp size={ 15 } aria-hidden="true" />
								}
								onPress={ askApproval }
							>
								{ __( 'Ask for approval', 'cliezoo' ) }
							</Button>
						) }
						{ [ 'draft', 'awaiting_approval', 'approved' ].includes(
							status
						) && <MoveDocument uid={ uid } onMoved={ reread } /> }
						{ 'accepted' === status &&
							'contract' === record?.kind && (
								<Button
									variant="ghost"
									onPress={ async () => {
										try {
											const { data } = await api.post< {
												uid: string;
											} >( `/documents/${ uid }/renew` );
											toast.success(
												__(
													'A renewal is drafted. Once it is accepted, this one reads renewed.',
													'cliezoo'
												)
											);
											navigate( {
												to: '/documents/$uid',
												params: { uid: data.uid },
											} );
										} catch ( error ) {
											toast.error(
												( error as ApiError ).message
											);
										}
									} }
								>
									{ __( 'Renew it', 'cliezoo' ) }
								</Button>
							) }
						{ 'accepted' === status &&
							'contract' === record?.kind && (
								<Button
									variant="ghost"
									onPress={ async () => {
										try {
											const { data } = await api.post< {
												uid: string;
											} >(
												`/documents/${ uid }/renewal-deal`
											);
											toast.success(
												__(
													'The renewal deal is on the pipeline.',
													'cliezoo'
												)
											);
											navigate( {
												to: '/deals/$uid',
												params: { uid: data.uid },
											} );
										} catch ( error ) {
											toast.error(
												( error as ApiError ).message
											);
										}
									} }
								>
									{ record?.renewal_deal_id
										? __( 'Its renewal deal', 'cliezoo' )
										: __(
												'Open a renewal deal',
												'cliezoo'
											) }
								</Button>
							) }
						{ 'accepted' === status && (
							<Button
								variant="ghost"
								icon={
									<XCircle size={ 15 } aria-hidden="true" />
								}
								onPress={ () => setEnding( true ) }
							>
								{ __( 'End this agreement', 'cliezoo' ) }
							</Button>
						) }
						<Dialog
							isOpen={ ending }
							onOpenChange={ ( open: boolean ) =>
								! open && setEnding( false )
							}
							title={ __( 'End this agreement?', 'cliezoo' ) }
							description={ __(
								'It was agreed and it ran; this says it has stopped. Everything about its signatures is kept, and this cannot be undone.',
								'cliezoo'
							) }
							size="sm"
							footer={ ( close ) => (
								<>
									<Button variant="ghost" onPress={ close }>
										{ __( 'Keep it running', 'cliezoo' ) }
									</Button>
									<Button variant="danger" onPress={ endIt }>
										{ __( 'End it', 'cliezoo' ) }
									</Button>
								</>
							) }
						>
							<TextField
								label={ __( 'The day it ends', 'cliezoo' ) }
								type="date"
								value={ endOn }
								onChange={ setEndOn }
								description={ __(
									'Left empty, today.',
									'cliezoo'
								) }
							/>
							<TextField
								label={ __( 'Why (optional)', 'cliezoo' ) }
								value={ why }
								onChange={ setWhy }
							/>
						</Dialog>
						{ sent &&
							! [
								'accepted',
								'declined',
								'void',
								'terminated',
							].includes( status ) && (
								<Button
									variant="ghost"
									icon={
										<XCircle
											size={ 15 }
											aria-hidden="true"
										/>
									}
									onPress={ () => setVoiding( true ) }
								>
									{ __( 'Call it off', 'cliezoo' ) }
								</Button>
							) }
						<Dialog
							isOpen={ voiding }
							onOpenChange={ ( open: boolean ) =>
								! open && setVoiding( false )
							}
							title={ __( 'Call this off?', 'cliezoo' ) }
							description={ __(
								'Its link stops working and it cannot be accepted or signed. It keeps its number, and this cannot be undone.',
								'cliezoo'
							) }
							size="sm"
							footer={ ( close ) => (
								<>
									<Button variant="ghost" onPress={ close }>
										{ __( 'Keep it', 'cliezoo' ) }
									</Button>
									<Button
										variant="danger"
										onPress={ callOff }
									>
										{ __( 'Call it off', 'cliezoo' ) }
									</Button>
								</>
							) }
						>
							<TextField
								label={ __( 'Why (optional)', 'cliezoo' ) }
								value={ why }
								onChange={ setWhy }
							/>
						</Dialog>
						{ !! rule?.waiting_on.length && (
							<span className="self-center text-sm text-muted">
								{ sprintf(
									/* translators: 1: a rule's name, 2: names. */
									__( '%1$s: waiting for %2$s', 'cliezoo' ),
									rule.name,
									rule.waiting_on.join( ', ' )
								) }
							</span>
						) }
						{ approver &&
							needsApproval &&
							! record?.approved_at &&
							! sent && (
								<Button
									icon={
										<ThumbsUp
											size={ 15 }
											aria-hidden="true"
										/>
									}
									onPress={ approve }
								>
									{ __( 'Approve it', 'cliezoo' ) }
								</Button>
							) }
						{ approver &&
							needsApproval &&
							! record?.approved_at &&
							! sent &&
							'awaiting_approval' === status && (
								<Button
									onPress={ () => setSendingBack( true ) }
								>
									{ __( 'Send it back', 'cliezoo' ) }
								</Button>
							) }
						<Dialog
							isOpen={ sendingBack }
							onOpenChange={ ( open: boolean ) =>
								! open && setSendingBack( false )
							}
							title={ __( 'Send it back to change', 'cliezoo' ) }
							footer={ ( close ) => (
								<>
									<Button variant="ghost" onPress={ close }>
										{ __( 'Cancel', 'cliezoo' ) }
									</Button>
									<Button
										variant="primary"
										onPress={ sendBack }
									>
										{ __( 'Send it back', 'cliezoo' ) }
									</Button>
								</>
							) }
						>
							<TextField
								label={ __( 'What to change', 'cliezoo' ) }
								multiline
								maxLength={ 400 }
								value={ backNote }
								onChange={ setBackNote }
							/>
						</Dialog>
						{ ! sent && ! showing && (
							<Button
								icon={
									<Columns2 size={ 15 } aria-hidden="true" />
								}
								aria-pressed={ beside }
								onPress={ () => setBeside( ! beside ) }
							>
								{ beside
									? __( 'Just the writing', 'cliezoo' )
									: __( 'Side by side', 'cliezoo' ) }
							</Button>
						) }
						<Button
							icon={ <Eye size={ 15 } aria-hidden="true" /> }
							onPress={ () => setShowing( ! showing ) }
						>
							{ showing
								? __( 'Back to writing', 'cliezoo' )
								: __( 'See it as they will', 'cliezoo' ) }
						</Button>
						<Button
							icon={
								<LayoutTemplate
									size={ 15 }
									aria-hidden="true"
								/>
							}
							onPress={ () => {
								setTemplateName( String( record?.name ?? '' ) );
								setKeeping( true );
							} }
						>
							{ __( 'Keep as a template', 'cliezoo' ) }
						</Button>
						<Button
							icon={ <Printer size={ 15 } aria-hidden="true" /> }
							onPress={ () => {
								// Printing prints the preview, so it has to be
								// on screen: printing the editor would put the
								// field labels on paper.
								setShowing( true );
								window.setTimeout( () => window.print(), 50 );
							} }
						>
							{ __( 'Print', 'cliezoo' ) }
						</Button>
						{ ! record?.external && (
							<Button
								icon={
									<Download size={ 15 } aria-hidden="true" />
								}
								onPress={ () =>
									downloadSent(
										`/documents/${ uid }/pdf`
									).catch( ( error ) =>
										toast.error(
											( error as ApiError ).message
										)
									)
								}
							>
								{ __( 'Download PDF', 'cliezoo' ) }
							</Button>
						) }
						{ ! sent && (
							<Button
								variant="primary"
								icon={ <Send size={ 15 } aria-hidden="true" /> }
								onPress={ () => setSending( true ) }
							>
								{ __( 'Send it', 'cliezoo' ) }
							</Button>
						) }
						{ 'accepted' === status && (
							<MenuTrigger>
								<Button
									variant="primary"
									icon={
										<Receipt
											size={ 15 }
											aria-hidden="true"
										/>
									}
								>
									{ __( 'What happens now', 'cliezoo' ) }
								</Button>
								<Menu
									onAction={ ( key: unknown ) =>
										turn( String( key ) )
									}
								>
									<MenuItem id="invoice">
										{ __( 'Invoice all of it', 'cliezoo' ) }
									</MenuItem>
									{ !! depositLabel && (
										<MenuItem id="deposit">
											{ depositLabel }
										</MenuItem>
									) }
									<MenuItem id="project">
										{ __( 'Start the project', 'cliezoo' ) }
									</MenuItem>
								</Menu>
							</MenuTrigger>
						) }
						{ 'contract' !== String( record?.kind ?? '' ) && (
							<MenuTrigger>
								<Button
									icon={
										<ArrowRightCircle
											size={ 15 }
											aria-hidden="true"
										/>
									}
								>
									{ __( 'Make the next one', 'cliezoo' ) }
								</Button>
								<Menu
									onAction={ ( key: unknown ) =>
										turn( String( key ) )
									}
								>
									{ 'proposal' !==
										String( record?.kind ?? '' ) && (
										<MenuItem id="proposal">
											{ __(
												'A proposal from this',
												'cliezoo'
											) }
										</MenuItem>
									) }
									<MenuItem id="contract">
										{ __(
											'A contract from this',
											'cliezoo'
										) }
									</MenuItem>
									<MenuItem id="sow">
										{ __(
											'A statement of work',
											'cliezoo'
										) }
									</MenuItem>
								</Menu>
							</MenuTrigger>
						) }
						{ sent && (
							<Button
								icon={ <Copy size={ 15 } aria-hidden="true" /> }
								onPress={ copy }
							>
								{ __( 'Copy to change it', 'cliezoo' ) }
							</Button>
						) }
						{ sent && (
							<Button
								icon={
									<Link2 size={ 15 } aria-hidden="true" />
								}
								onPress={ async () => {
									try {
										const { data } = await api.get<
											Array< {
												purpose?: string;
												url?: string | null;
											} >
										>( '/links', {
											object_type: 'documents',
											uid,
										} );
										const found = data.find(
											( one ) =>
												'document' === one.purpose &&
												!! one.url
										);
										copyText(
											found?.url ?? '',
											__( 'Link copied.', 'cliezoo' )
										);
									} catch ( error ) {
										toast.error(
											( error as ApiError ).message
										);
									}
								} }
							>
								{ __( 'Copy the link', 'cliezoo' ) }
							</Button>
						) }
					</>
				}
			/>

			<div className="grid gap-4 p-4 lg:grid-cols-[2fr_1fr]">
				<div className="flex flex-col gap-4">
					{ filed && (
						<section
							aria-label={ __(
								'The signed agreement',
								'cliezoo'
							) }
							className="rounded-lg border border-line bg-surface p-4"
						>
							<h2 className="text-sm font-semibold text-fg">
								{ __( 'Signed elsewhere', 'cliezoo' ) }
							</h2>
							<p className="mt-1 text-sm text-muted">
								{ signedOn
									? sprintf(
											/* translators: %s: the day it was signed. */
											__(
												'Filed here as the record. It was signed on %s, so nobody is asked to sign it again.',
												'cliezoo'
											),
											signedOn
										)
									: __(
											'Filed here as the record, so nobody is asked to sign it again.',
											'cliezoo'
										) }
							</p>
							{ !! filed.url && (
								<Button
									className="mt-3"
									icon={
										<FileText
											size={ 15 }
											aria-hidden="true"
										/>
									}
									onPress={ () => {
										window.open(
											String( filed.url ),
											'_blank',
											'noopener'
										);
									} }
								>
									{ String( filed.name ) }
								</Button>
							) }
						</section>
					) }
					{ ! filed && sent && (
						<Alert tone="info">
							{ __(
								'This is what the client was sent. The wording is fixed because they agreed to the words they read — copy it to write a new one.',
								'cliezoo'
							) }
						</Alert>
					) }
					{ ! filed && showing ? (
						<DocumentPreview
							blocks={ blocks }
							currency={ String( record?.currency ?? '' ) }
							total={ Number( value?.amount ?? 0 ) }
							page={ ( record?.page ?? undefined ) as Page }
							footer={ String( record?.footer ?? '' ) }
							terms={ String( record?.terms_text ?? '' ) }
							notes={ String( record?.notes ?? '' ) }
							draft={ ! sent }
							facts={ {
								delivery: String( record?.delivery_on ?? '' ),
								turnaround: Number(
									record?.turnaround_days ?? 0
								),
							} }
						/>
					) : (
						! filed && (
							<div
								className={
									beside && ! sent
										? 'grid gap-4 xl:grid-cols-2'
										: undefined
								}
							>
								<CatalogueFor.Provider
									value={ { type: 'documents', uid } }
								>
									<BlockEditor
										blocks={ blocks }
										currency={ String(
											record?.currency ?? ''
										) }
										readOnly={ sent }
										onSave={ save }
										autosave={ 'draft' === status }
										onChange={
											beside ? setLive : undefined
										}
									/>
								</CatalogueFor.Provider>
								{ beside && ! sent && (
									<DocumentPreview
										blocks={ live ?? blocks }
										currency={ String(
											record?.currency ?? ''
										) }
										total={ Number( value?.amount ?? 0 ) }
										page={
											( record?.page ??
												undefined ) as Page
										}
										footer={ String(
											record?.footer ?? ''
										) }
										terms={ String(
											record?.terms_text ?? ''
										) }
										draft
									/>
								) }
							</div>
						)
					) }
				</div>

				<div className="flex flex-col gap-4">
					<section
						aria-label={ __(
							'What has happened to it',
							'cliezoo'
						) }
						className="rounded-lg border border-line bg-surface p-4"
					>
						<h2 className="mb-2 text-sm font-semibold text-fg">
							{ __( 'What has happened to it', 'cliezoo' ) }
						</h2>
						<dl className="flex flex-col gap-2 text-sm">
							{ [
								[
									__( 'Open until', 'cliezoo' ),
									record?.expires_on
										? formatDate(
												String( record.expires_on )
											)
										: '',
								],
								[
									__( 'Put up for approval', 'cliezoo' ),
									record?.submitted_at
										? formatDate(
												String( record.submitted_at )
											)
										: '',
								],
								[
									__( 'Sent back', 'cliezoo' ),
									record?.sent_back_at
										? formatDate(
												String( record.sent_back_at )
											)
										: '',
								],
								[
									__( 'What they said', 'cliezoo' ),
									record?.sent_back_at &&
									! record?.approved_at
										? String( record?.approval_note ?? '' )
										: '',
								],
								[
									__( 'Sent', 'cliezoo' ),
									record?.sent_at
										? formatDate( String( record.sent_at ) )
										: '',
								],
								[
									__( 'First opened', 'cliezoo' ),
									record?.viewed_at
										? formatDate(
												String( record.viewed_at )
											)
										: '',
								],
								[
									__( 'Times opened', 'cliezoo' ),
									Number( record?.views ?? 0 ) > 0
										? String( record?.views )
										: '',
								],
								[
									__( 'Last opened', 'cliezoo' ),
									record?.last_viewed_at &&
									Number( record?.views ?? 0 ) > 1
										? formatDate(
												String( record.last_viewed_at )
											)
										: '',
								],
								[
									__( 'Accepted', 'cliezoo' ),
									record?.accepted_at
										? formatDate(
												String( record.accepted_at )
											)
										: '',
								],
								[
									__( 'Declined', 'cliezoo' ),
									record?.declined_at
										? formatDate(
												String( record.declined_at )
											)
										: '',
								],
								[
									__( 'Answered by', 'cliezoo' ),
									String( record?.decided_name ?? '' ),
								],
								[
									__( 'Converted', 'cliezoo' ),
									record?.converted_at
										? formatDate(
												String( record.converted_at )
											)
										: '',
								],
								[
									__( 'Why not', 'cliezoo' ),
									String( record?.decline_reason ?? '' ),
								],
								[
									__( 'Ended on', 'cliezoo' ),
									record?.terminated_on
										? formatDate(
												String( record.terminated_on )
											)
										: '',
								],
								[
									__( 'Why it ended', 'cliezoo' ),
									String( record?.terminated_why ?? '' ),
								],
							]
								.filter( ( [ , said ] ) => '' !== said )
								.map( ( [ label, said ] ) => (
									<div
										key={ label }
										className="flex justify-between gap-2"
									>
										<dt className="text-muted">
											{ label }
										</dt>
										<dd className="text-fg">{ said }</dd>
									</div>
								) ) }
						</dl>
						{ /* Where it came from, as a contract names the
						     quote it was made from (C-0259). */ }
						{ !! ( record?.source as { uid?: string } | null )
							?.uid && (
							<p className="mt-2 text-sm">
								<span className="text-muted">
									{ __( 'Made from', 'cliezoo' ) }{ ' ' }
								</span>
								<button
									type="button"
									className="text-accent-fg underline"
									onClick={ () =>
										navigate( {
											to: '/documents/$uid',
											params: {
												uid: String(
													(
														record?.source as {
															uid: string;
														}
													 ).uid
												),
											},
										} )
									}
								>
									{ String(
										( record?.source as { label?: string } )
											?.label ?? ''
									) }
								</button>
							</p>
						) }
						{ sent && ! record?.viewed_at && (
							<p className="mt-2 text-xs text-muted">
								{ __(
									'Sent, and not opened yet. Worth a call rather than another email.',
									'cliezoo'
								) }
							</p>
						) }
					</section>

					{ sent && (
						<section
							aria-label={ __( 'Its trail', 'cliezoo' ) }
							className="rounded-lg border border-line bg-surface p-4"
						>
							<h2 className="mb-2 text-sm font-semibold text-fg">
								{ __( 'Its trail', 'cliezoo' ) }
							</h2>
							<p className="mb-2 text-xs text-muted">
								{ __(
									'Sent, opened, signed by each signer and agreed, in order. An open is written down once in half an hour.',
									'cliezoo'
								) }
							</p>
							<Suspense fallback={ null }>
								<ActivityFeed
									objectType="documents"
									uid={ uid }
								/>
							</Suspense>
						</section>
					) }

					{ ! sent && (
						<PageSetup
							uid={ uid }
							page={ ( record?.page ?? undefined ) as Page }
							onChanged={ () => doc.refetch() }
						/>
					) }

					{ ! sent && <VariablesPanel uid={ uid } /> }

					{ SIGNABLE.includes( String( record?.kind ?? '' ) ) && (
						<>
							<Checkbox
								isSelected={ !! record?.verify_signers }
								isDisabled={ sent }
								onChange={ async ( on: boolean ) => {
									try {
										await api.patch(
											`/documents/${ uid }`,
											{
												verify_signers: on,
											}
										);
										reread();
									} catch ( error ) {
										toast.error(
											( error as ApiError ).message
										);
									}
								} }
							>
								{ __(
									'Signers confirm who they are with a code sent to their email',
									'cliezoo'
								) }
							</Checkbox>
							<SignersPanel
								uid={ uid }
								sent={ sent }
								blocks={ blocks }
							/>
						</>
					) }

					<Slot name="document.sidebar" props={ { document: uid } } />

					{ 'contract' === String( record?.kind ?? '' ) && (
						<Slot
							name="contract.sidebar"
							props={ { document: uid } }
						/>
					) }

					{ sent && <QuestionsPanel uid={ uid } /> }
					<NotesPanel type="documents" uid={ uid } />
					<RemindersCard type="documents" uid={ uid } />
				</div>
			</div>

			{ projecting && (
				<ProjectFromDocument
					uid={ uid }
					isOpen
					onOpenChange={ setProjecting }
					onMade={ reread }
				/>
			) }

			<Dialog
				isOpen={ keeping }
				onOpenChange={ ( open: boolean ) =>
					! open && setKeeping( false )
				}
				title={ __( 'Keep as a template', 'cliezoo' ) }
				description={ __(
					'The wording as it stands, not the copy that was sent — a template is for writing the next one, and the next one is not going to this client.',
					'cliezoo'
				) }
				footer={ ( close ) => (
					<>
						<Button variant="ghost" onPress={ close }>
							{ __( 'Cancel', 'cliezoo' ) }
						</Button>
						<Button
							variant="primary"
							isDisabled={ '' === templateName.trim() }
							onPress={ keep }
						>
							{ __( 'Keep it', 'cliezoo' ) }
						</Button>
					</>
				) }
			>
				<TextField
					label={ __( 'What to call it', 'cliezoo' ) }
					value={ templateName }
					onChange={ setTemplateName }
				/>
			</Dialog>

			<Dialog
				isOpen={ sending }
				onOpenChange={ ( open: boolean ) =>
					! open && setSending( false )
				}
				title={ __( 'Send it', 'cliezoo' ) }
				description={ __(
					'What it says now is frozen as it goes, because that is what the client will have agreed to.',
					'cliezoo'
				) }
				footer={ ( close ) => (
					<>
						<Button variant="ghost" onPress={ close }>
							{ __( 'Cancel', 'cliezoo' ) }
						</Button>
						<Button variant="primary" onPress={ send }>
							{ __( 'Send it', 'cliezoo' ) }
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
							'Left empty, it goes to the contact — or the client — this document is for.',
							'cliezoo'
						) }
					/>
					<TextField
						label={ __( 'Copy to', 'cliezoo' ) }
						value={ cc }
						onChange={ setCc }
						description={ __(
							'Other addresses, separated by commas.',
							'cliezoo'
						) }
					/>
					<Select
						label={ __( 'From', 'cliezoo' ) }
						selectedKey={ fromWhom }
						onSelectionChange={ ( key ) =>
							setFromWhom( 'me' === key ? 'me' : 'workspace' )
						}
						items={ [
							{
								id: 'workspace',
								label: __( 'The workspace', 'cliezoo' ),
							},
							{
								id: 'me',
								label: __(
									'Me, with replies coming to me',
									'cliezoo'
								),
							},
						] }
						description={ __(
							'Either way it is sent from the workspace’s own address, so it arrives.',
							'cliezoo'
						) }
					/>
					<TextField
						label={ __( 'Subject', 'cliezoo' ) }
						value={ subject }
						onChange={ setSubject }
						description={ __(
							'Left empty, the usual one from Settings → Emails.',
							'cliezoo'
						) }
					/>
					<TextField
						label={ __( 'Anything to say with it', 'cliezoo' ) }
						multiline
						value={ note }
						onChange={ setNote }
						description={ __(
							'Write {{card}} where its summary should go and {{cta}} where its button should go; left out, both come after your words.',
							'cliezoo'
						) }
					/>
					<TextField
						label={ __( 'Send it later', 'cliezoo' ) }
						type="datetime-local"
						value={ at }
						onChange={ setAt }
						description={ __(
							'Left empty, it goes now. Frozen when it goes, not before.',
							'cliezoo'
						) }
					/>
					<div>
						<Button size="sm" variant="ghost" onPress={ lookFirst }>
							{ __( 'Show the email', 'cliezoo' ) }
						</Button>
					</div>
					{ !! looked && (
						<section
							aria-label={ __(
								'The email as it will go',
								'cliezoo'
							) }
							className="flex flex-col gap-2"
						>
							<p className="text-sm text-fg">
								<span className="text-muted">
									{ __( 'From:', 'cliezoo' ) }
								</span>{ ' ' }
								{ looked.from }
							</p>
							<p className="text-sm text-fg">
								<span className="text-muted">
									{ __( 'Subject:', 'cliezoo' ) }
								</span>{ ' ' }
								{ looked.subject }
							</p>
							{ /* Its own frame, scripts off: the email's own
							   styles stay inside it. */ }
							<iframe
								title={ __(
									'The email as it will go',
									'cliezoo'
								) }
								srcDoc={ looked.html }
								sandbox=""
								className="h-80 w-full rounded border border-line bg-white"
							/>
							{ !! looked.contact &&
								! [ 'active', 'invited' ].includes(
									looked.portal
								) && (
									<Alert
										tone="warning"
										actions={
											<Button
												size="sm"
												onPress={ () =>
													invite( looked.contact )
												}
											>
												{ __(
													'Invite them',
													'cliezoo'
												) }
											</Button>
										}
									>
										{ sprintf(
											/* translators: %s: an email address. */
											__(
												'%s cannot open the portal yet, so they will read this from the link alone.',
												'cliezoo'
											),
											looked.to
										) }
									</Alert>
								) }
						</section>
					) }
					{ Number( value?.amount ?? 0 ) > 0 && (
						<Alert tone="info">
							{ sprintf(
								/* translators: %s: an amount of money. */
								__(
									'They will see a total of %s, worked out from what is on the document.',
									'cliezoo'
								),
								formatMoney(
									Number( value?.amount ?? 0 ),
									String( value?.currency ?? '' )
								)
							) }
						</Alert>
					) }
				</div>
			</Dialog>
			<Dialog
				isOpen={ detailing }
				onOpenChange={ setDetailing }
				size="lg"
				title={ __( 'The details', 'cliezoo' ) }
			>
				{ !! record && (
					<RecordForm
						entity="documents"
						record={ record }
						sections={ [
							{ fields: [ 'name', 'client', 'contact', 'deal' ] },
							{
								title: __( 'In what', 'cliezoo' ),
								fields: [
									'currency',
									'language',
									'expires_on',
								],
							},
							...PROMISES( String( record.kind ?? '' ) ),
							{
								title: __( 'Notes to the client', 'cliezoo' ),
								fields: [ 'notes' ],
								wide: true,
							},
							{
								title: __( 'Anything else', 'cliezoo' ),
								fields: [
									'owner',
									'approval_needed',
									'show_accept',
								],
							},
						] }
						custom={ false }
						onCancel={ () => setDetailing( false ) }
						onSaved={ () => {
							setDetailing( false );
							reread();
						} }
					/>
				) }
			</Dialog>
		</>
	);
}

/**
 * The page at this address: the studio's screen, or — for the client it was
 * sent to — what it is and the one thing to do with it.
 */
/**
 * What the menu says to invoice the deposit, or '' when there is none to
 * ask for: none set, or all of it invoiced already. The server refuses a
 * deposit after the whole (F-0034), so the menu does not offer one.
 *
 * @param record The document.
 */
export function depositLabelOf(
	record: Record< string, unknown > | undefined
): string {
	const became = ( record?.became ?? {} ) as Record<
		string,
		{ uid?: string } | undefined
	>;
	if ( became.invoice?.uid ) {
		return '';
	}
	const amount = Number(
		( record?.deposit_amount as { amount?: number } | undefined )?.amount ??
			0
	);
	if ( amount > 0 ) {
		return __( 'Invoice the deposit', 'cliezoo' );
	}
	const share = Number( record?.deposit_percent ?? 0 );
	return share > 0
		? sprintf(
				/* translators: %d: a percentage. */
				__( 'Invoice the %d%% deposit', 'cliezoo' ),
				share
			)
		: '';
}

export default function DocumentScreen() {
	const { uid } = useParams( { strict: false } ) as { uid: string };
	if ( getBoot().user?.client ) {
		return <ClientRecord type="documents" uid={ uid } />;
	}
	return <StaffDocumentScreen />;
}
