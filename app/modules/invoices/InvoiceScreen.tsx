/**
 * One invoice: the form on the left, what the client will see on the right.
 *
 * The two panes are the same invoice, not two ideas of it. Everything
 * typed is saved and the record is read again, so the preview shows the
 * server's arithmetic rather than the browser's — what is on the page is
 * what will be sent.
 *
 * Once it is finalised the left pane stops offering anything: a finalised
 * invoice is not edited, and a screen that offers a field the server will
 * refuse is a screen that lies.
 */
import { Suspense, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { useNavigate, useParams } from '@tanstack/react-router';
import { MoreHorizontal, Lock } from 'lucide-react';
import {
	getBoot,
	api,
	downloadSent,
	formatMoney,
	useList,
	useQuery,
	useRecord,
	type ApiError,
} from '@cliezoo/data';
import {
	Badge,
	Button,
	ConfirmDialog,
	ErrorState,
	Menu,
	MenuItem,
	MenuTrigger,
	IconButton,
	Skeleton,
	toast,
} from '@cliezoo/ui';
import { copyText } from '../../packages/app/copy';
import { Slot } from '../../packages/app/slot';
import { PageHeader } from '../../shell/Page';
import { AddUnbilledTime } from './AddUnbilledTime';
import { InvoiceDetails } from './InvoiceDetails';
import { InvoiceLines, type Line } from './InvoiceLines';
import { EndInvoice } from './EndInvoice';
import { HowToPay } from './HowToPay';
import { InvoiceExtras } from './InvoiceExtras';
import { InvoicePayments } from './InvoicePayments';
import {
	InvoicePreview,
	type InvoiceLook,
	type PreviewInvoice,
} from './InvoicePreview';
import { SendInvoice } from './SendInvoice';
import { EmailThem } from '../emails/EmailThem';
import { ClientRecord } from '../portal/ClientRecord';
import { KeepInvoiceAsTemplate } from './InvoiceStarts';
import { MoveInvoice } from './MoveInvoice';
import { ActivityFeed, ShareDialog } from '../../packages/app';

type Link = { uid: string; purpose?: string; url?: string };

type Invoice = PreviewInvoice & {
	uid: string;
	finalized_at?: string | null;
	sent_at?: string | null;
	archived_at?: string | null;
	// How it can be paid. Null means every way the studio has set up, which
	// is what not choosing means.
	gateways?: string[] | null;
	allow_partial?: boolean;
	minimum_payment?: { amount: number; currency: string };
	cancel_reason?: string | null;
	shipping?: { amount: number; currency: string };
};

/** The three ways an invoice ends. */
type Ending = 'void' | 'uncollectible' | 'disputed';

/** What each one asks before it happens. */
const ENDINGS = (): Record<
	Ending,
	{ title: string; description: string; confirm: string }
> => ( {
	void: {
		title: __( 'Void this invoice?', 'cliezoo' ),
		description: __(
			'It keeps its number, because a gap in a series is a question from a tax inspector, and it will owe nothing from now on. Use this for an invoice that should never have existed.',
			'cliezoo'
		),
		confirm: __( 'Void it', 'cliezoo' ),
	},
	uncollectible: {
		title: __( 'Write this invoice off?', 'cliezoo' ),
		description: __(
			'What was billed stays billed and what is owed is cleared, so the gap between the two is still there to see. Use this when the money is not coming.',
			'cliezoo'
		),
		confirm: __( 'Write it off', 'cliezoo' ),
	},
	disputed: {
		title: __( 'Mark this invoice disputed?', 'cliezoo' ),
		description: __(
			'Nothing is written off and nobody is chased while the argument is open. It goes back to what it was when the argument is over.',
			'cliezoo'
		),
		confirm: __( 'Mark it disputed', 'cliezoo' ),
	},
} );

const TONE: Record< string, 'neutral' | 'accent' | 'success' | 'danger' > = {
	draft: 'neutral',
	open: 'accent',
	sent: 'accent',
	viewed: 'accent',
	partly_paid: 'accent',
	paid: 'success',
	overdue: 'danger',
	disputed: 'danger',
	void: 'neutral',
	uncollectible: 'danger',
	refunded: 'neutral',
};

// What each of those is called. A status is a key in the database and a
// sentence on the screen, and they are not the same thing: nobody outside
// this codebase calls an invoice "partly_paid".
const SAYS = (): Record< string, string > => ( {
	draft: __( 'Draft', 'cliezoo' ),
	open: __( 'Open', 'cliezoo' ),
	sent: __( 'Sent', 'cliezoo' ),
	viewed: __( 'Viewed', 'cliezoo' ),
	partly_paid: __( 'Partly paid', 'cliezoo' ),
	paid: __( 'Paid', 'cliezoo' ),
	overdue: __( 'Overdue', 'cliezoo' ),
	disputed: __( 'Disputed', 'cliezoo' ),
	void: __( 'Void', 'cliezoo' ),
	uncollectible: __( 'Uncollectible', 'cliezoo' ),
	refunded: __( 'Refunded', 'cliezoo' ),
} );

function StaffInvoiceScreen() {
	const { uid } = useParams( { strict: false } ) as { uid: string };
	const [ working, setWorking ] = useState( false );
	const [ sending, setSending ] = useState( false );
	const [ billing, setBilling ] = useState( false );
	const [ detailing, setDetailing ] = useState( false );
	// Chasing somebody for money is an email to a client, sent from a menu
	// item one line below Print. It is asked about first, and the question
	// says who it goes to.
	const [ reminding, setReminding ] = useState( false );
	// Which ending is being asked about, or '' for none. Three different
	// endings rather than one "cancel", because a void invoice, one
	// written off and one being argued about are three different facts
	// about the money and only one of them is reversible.
	const [ ending, setEnding ] = useState< '' | Ending >( '' );
	const [ keeping, setKeeping ] = useState( false );
	// Who may see it (the portal included), and where it is filed.
	const [ sharing, setSharing ] = useState( false );
	const [ moving, setMoving ] = useState( false );
	const navigate = useNavigate();
	// A copy is a new draft, dated today, with the same lines.
	const duplicate = async () => {
		try {
			const { data } = await api.post< { uid: string } >(
				`/invoices/${ uid }/duplicate`
			);
			toast.success( __( 'Copied, as a new draft.', 'cliezoo' ) );
			navigate( { to: '/invoices/$uid', params: { uid: data.uid } } );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	/**
	 * Ends the invoice the way that was asked for.
	 *
	 * @param how Which ending.
	 * @param why What to write down.
	 */
	const end = ( how: Ending, why: string ) => {
		setEnding( '' );
		api.post( `/invoices/${ uid }/cancel`, { how, why } )
			.then( () => {
				toast.success( __( 'Done.', 'cliezoo' ) );
				refresh();
			} )
			.catch( ( error: ApiError ) => toast.error( error.message ) );
	};

	/**
	 * Takes a dispute back off.
	 */
	const settle = () => {
		api.post( `/invoices/${ uid }/undispute` )
			.then( () => {
				toast.success( __( 'Taken off.', 'cliezoo' ) );
				refresh();
			} )
			.catch( ( error: ApiError ) => toast.error( error.message ) );
	};

	/**
	 * Sends the reminder.
	 */
	const remind = () => {
		setReminding( false );
		api.post( `/invoices/${ uid }/remind` )
			.then( ( { data } ) =>
				toast.success(
					( data as { reminded?: boolean } ).reminded
						? __( 'Reminder sent.', 'cliezoo' )
						: __(
								'Nothing is owing, so nobody was chased.',
								'cliezoo'
							)
				)
			)
			.catch( ( error: ApiError ) => toast.error( error.message ) );
	};

	// The studio's own colours, read once for the preview. A colour
	// picker whose colour never appears anywhere is the same kind of lie as
	// a switch with nothing on the end of it, and these were exactly that.
	const look = useQuery< InvoiceLook >( {
		queryKey: [ 'invoices', 'design' ],
		queryFn: async () =>
			( await api.get< InvoiceLook >( '/invoices/design' ) ).data,
	} );

	// Who it is from and to, line by line, as its PDF prints them: the
	// preview showed no From at all, and a draft's Bill to without its
	// billing profile (F-0220).
	const parties = useQuery< {
		from: string[];
		to: string[];
		name?: string;
		tagline?: string;
	} >( {
		queryKey: [ 'invoices', uid, 'parties' ],
		queryFn: async () =>
			(
				await api.get< {
					from: string[];
					to: string[];
					name?: string;
					tagline?: string;
				} >( `/invoices/${ uid }/parties` )
			).data,
	} );
	const invoice = useRecord< Invoice >( '/invoices', uid );
	const lines = useList< Line >(
		'/invoice_lines',
		{
			sort: 'position',
			filter: JSON.stringify( {
				and: [ { field: 'invoice_id', op: 'eq', value: uid } ],
			} ),
		},
		{ limit: 200 }
	);
	const rows = ( lines.data?.pages ?? [] ).flatMap( ( page ) => page.data );

	/** Reads both again, after anything that changes what is owed. */
	const refresh = () => {
		invoice.refetch();
		lines.refetch();
	};

	if ( invoice.isPending ) {
		return <Skeleton className="m-4 h-96" />;
	}
	if ( invoice.error ) {
		return <ErrorState error={ invoice.error } />;
	}

	const record = invoice.data as Invoice;
	const finalised = !! record.finalized_at;
	// Void, written off and refunded are endings; disputed is not, because
	// it can be settled either way.
	const closed = [ 'void', 'uncollectible', 'refunded' ].includes(
		String( record.status ?? '' )
	);
	const currency = record.currency ?? '';

	// The address a client pays at. Made once and kept, so the link in an
	// email sent a month ago still opens — which is why this looks for one
	// before making another.
	const paymentPage = async () => {
		try {
			const { data } = await api.get< Link[] >( '/links', {
				object_type: 'invoices',
				uid,
			} );
			const found = data.find(
				( one ) => 'invoice' === one.purpose && !! one.url
			);
			if ( found?.url ) {
				copyText( found.url, __( 'Payment link copied.', 'cliezoo' ) );
				return;
			}
			const made = await api.post< Link >( '/links', {
				object_type: 'invoices',
				uid,
				purpose: 'invoice',
			} );
			copyText(
				made.data.url ?? '',
				__( 'Payment link copied.', 'cliezoo' )
			);
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const finalize = async () => {
		setWorking( true );
		try {
			await api.post( `/invoices/${ uid }/finalize` );
			toast.success( __( 'Finalised.', 'cliezoo' ) );
			refresh();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setWorking( false );
		}
	};

	return (
		<>
			<PageHeader
				title={ record.number || __( 'Draft invoice', 'cliezoo' ) }
				meta={
					<span className="flex flex-wrap items-center gap-2">
						<Badge
							tone={
								TONE[ record.status ?? 'draft' ] ?? 'neutral'
							}
						>
							{ SAYS()[ record.status ?? 'draft' ] ??
								record.status }
						</Badge>
						{ finalised && (
							<span className="flex items-center gap-1 text-xs text-muted">
								<Lock size={ 12 } aria-hidden="true" />
								{ __(
									'Finalised, so it cannot be changed',
									'cliezoo'
								) }
							</span>
						) }
					</span>
				}
				actions={
					<>
						<EmailThem
							about="invoices"
							uid={ uid }
							client={
								( record?.client as { uid?: string } | null )
									?.uid
							}
						/>
						<Slot
							name="invoice.actions"
							variant="chip"
							props={ { invoice: uid } }
						/>
						{ /* Its name, number, PO number, terms and the words
						     at the bottom. Only while it is open: a
						     finalised invoice is not edited. */ }
						{ ! finalised && (
							<Button onPress={ () => setDetailing( true ) }>
								{ __( 'Details', 'cliezoo' ) }
							</Button>
						) }
						{ ! finalised && (
							<Button
								variant="primary"
								isDisabled={ working || ! rows.length }
								onPress={ finalize }
							>
								{ __( 'Finalise', 'cliezoo' ) }
							</Button>
						) }
						{ finalised && (
							<Button
								variant="primary"
								onPress={ () => setSending( true ) }
							>
								{ record.sent_at
									? __( 'Send again', 'cliezoo' )
									: __( 'Send', 'cliezoo' ) }
							</Button>
						) }
						<MenuTrigger>
							<IconButton
								label={ __(
									'More for this invoice',
									'cliezoo'
								) }
								icon={
									<MoreHorizontal
										size={ 16 }
										aria-hidden="true"
									/>
								}
							/>
							<Menu
								onAction={ ( key: unknown ) => {
									if ( 'copy' === String( key ) ) {
										copyText(
											window.location.href,
											__( 'Link copied.', 'cliezoo' )
										);
									}
									if ( 'duplicate' === String( key ) ) {
										duplicate();
									}
									if ( 'template' === String( key ) ) {
										setKeeping( true );
									}
									if ( 'share' === String( key ) ) {
										setSharing( true );
									}
									if ( 'move' === String( key ) ) {
										setMoving( true );
									}
									if (
										'archive' === String( key ) ||
										'unarchive' === String( key )
									) {
										api.post(
											`/invoices/${ uid }/${ String( key ) }`
										)
											.then( () => {
												toast.success(
													'archive' === String( key )
														? __(
																'Archived. It is kept, out of the way.',
																'cliezoo'
															)
														: __(
																'Back with the others.',
																'cliezoo'
															)
												);
												refresh();
											} )
											.catch( ( error ) =>
												toast.error(
													( error as ApiError )
														.message
												)
											);
									}
									if ( 'print' === String( key ) ) {
										window.print();
									}
									if ( 'pdf' === String( key ) ) {
										downloadSent(
											`/invoices/${ uid }/pdf`
										).catch( ( error ) =>
											toast.error(
												( error as ApiError ).message
											)
										);
									}
									if ( 'pay-page' === String( key ) ) {
										paymentPage();
									}
									if ( 'remind' === String( key ) ) {
										setReminding( true );
									}
									if (
										'void' === String( key ) ||
										'uncollectible' === String( key )
									) {
										setEnding( String( key ) as Ending );
									}
									if ( 'disputed' === String( key ) ) {
										// Already arguing? Then this is the
										// other direction, and settling an
										// argument takes nothing away.
										if ( 'disputed' === record.status ) {
											settle();
										} else {
											setEnding( 'disputed' );
										}
									}
								} }
							>
								<MenuItem id="copy">
									{ __( 'Copy link', 'cliezoo' ) }
								</MenuItem>
								<MenuItem id="duplicate">
									{ __( 'Duplicate', 'cliezoo' ) }
								</MenuItem>
								<MenuItem id="share">
									{ __(
										'Share, and who sees it in the portal',
										'cliezoo'
									) }
								</MenuItem>
								<MenuItem id="move">
									{ __(
										'Move to another project',
										'cliezoo'
									) }
								</MenuItem>
								<MenuItem
									id={
										record.archived_at
											? 'unarchive'
											: 'archive'
									}
								>
									{ record.archived_at
										? __(
												'Restore from the archive',
												'cliezoo'
											)
										: __( 'Archive', 'cliezoo' ) }
								</MenuItem>
								<MenuItem id="template">
									{ __( 'Keep as a template…', 'cliezoo' ) }
								</MenuItem>
								<MenuItem id="pdf">
									{ __( 'Download PDF', 'cliezoo' ) }
								</MenuItem>
								<MenuItem id="print">
									{ __( 'Print', 'cliezoo' ) }
								</MenuItem>
								{ finalised && (
									<MenuItem id="pay-page">
										{ __(
											'Copy the payment link',
											'cliezoo'
										) }
									</MenuItem>
								) }
								{ !! record.sent_at && (
									<MenuItem id="remind">
										{ __( 'Send a reminder', 'cliezoo' ) }
									</MenuItem>
								) }
								{ /* A draft is deleted rather than cancelled,
								     and an invoice already closed has nothing
								     left to close. */ }
								{ finalised && ! closed && (
									<MenuItem id="disputed">
										{ 'disputed' === record.status
											? __(
													'The argument is over',
													'cliezoo'
												)
											: __(
													'Mark it disputed',
													'cliezoo'
												) }
									</MenuItem>
								) }
								{ finalised && ! closed && (
									<MenuItem id="uncollectible">
										{ __( 'Write it off', 'cliezoo' ) }
									</MenuItem>
								) }
								{ finalised && ! closed && (
									<MenuItem id="void">
										{ __( 'Void it', 'cliezoo' ) }
									</MenuItem>
								) }
							</Menu>
						</MenuTrigger>
					</>
				}
			/>

			<div className="grid grid-cols-1 gap-4 p-4 lg:grid-cols-2">
				<section
					aria-label={ __( 'What is on it', 'cliezoo' ) }
					className="flex flex-col gap-4"
				>
					<InvoiceLines
						invoice={ uid }
						currency={ currency }
						lines={ rows }
						readOnly={ finalised }
						onChange={ refresh }
					/>
					{ ! finalised && (
						<div className="flex flex-wrap gap-2">
							<Button onPress={ () => setBilling( true ) }>
								{ __( 'Add unbilled time', 'cliezoo' ) }
							</Button>
							{ /* Other kinds of work waiting to be billed, from
							     the modules that keep them (an add-on's costs). */ }
							<Slot
								name="invoice.add-lines"
								variant="chip"
								props={ {
									invoice: uid,
									client: record.client?.uid,
									currency: String( record.currency ?? '' ),
									onAdded: refresh,
								} }
							/>
						</div>
					) }
					{ /* Discounts, taxes and shipping have been in the
					     arithmetic and the API since M2-02 and on no screen
					     at all, so a studio could not take 10% off a bill
					     without calling REST by hand. */ }
					<InvoiceExtras
						invoice={ uid }
						currency={ currency }
						shipping={ record.shipping?.amount ?? 0 }
						readOnly={ finalised }
						onChange={ refresh }
					/>
					{ /* Kept with the bill rather than in an email: the
					     signed order form, the client's PO, or the PDF of an
					     invoice raised somewhere else. Still offered after
					     finalising, because the snapshot freezes what the
					     invoice says and a file beside it is not that. */ }
					<Slot
						name="record.attachments"
						props={ {
							type: 'invoices',
							uid,
							hint: __(
								'Kept with this invoice. A file attached here can be sent with it.',
								'cliezoo'
							),
						} }
						badge={ false }
					/>
					<InvoicePayments
						invoice={ uid }
						currency={ currency }
						due={ record.due_total?.amount ?? 0 }
						canPay={ finalised }
						onChange={ refresh }
					/>
					{ /* Still editable after finalising, on purpose: the
					     snapshot freezes what the invoice says, and which
					     processors a client may use is not part of that. */ }
					<HowToPay
						uid={ uid }
						currency={ currency }
						chosen={
							Array.isArray( record.gateways )
								? ( record.gateways as string[] )
								: null
						}
						partial={ !! record.allow_partial }
						minimum={ record.minimum_payment?.amount ?? 0 }
						onSaved={ refresh }
					/>
				</section>
				<section
					aria-label={ __( 'What the client sees', 'cliezoo' ) }
					className="lg:sticky lg:top-20 lg:self-start"
				>
					<InvoicePreview
						invoice={ record }
						lines={ rows }
						look={ look.data }
						parties={ parties.data }
						// A draft is changed where it is read: the number,
						// the dates, the PO and who it is to.
						onEdit={
							finalised
								? undefined
								: async ( patch ) => {
										try {
											await api.patch(
												`/invoices/${ uid }`,
												patch
											);
											refresh();
										} catch ( error ) {
											toast.error(
												( error as ApiError ).message
											);
										}
									}
						}
					/>
					<div className="mt-3 flex flex-wrap gap-2">
						<Slot
							name="invoice.sidebar"
							variant="chip"
							props={ { invoice: uid } }
						/>
					</div>
				</section>
			</div>

			{ /* What happened to this invoice, by day (B-0276). */ }
			<details className="mx-4 mb-4 rounded-lg border border-line bg-raised p-4">
				<summary className="cursor-pointer text-sm font-semibold text-fg">
					{ __( 'Activity', 'cliezoo' ) }
				</summary>
				<div className="mt-3">
					<Suspense fallback={ null }>
						<ActivityFeed objectType="invoices" uid={ uid } />
					</Suspense>
				</div>
			</details>

			<InvoiceDetails
				record={ record }
				isOpen={ detailing }
				onClose={ () => setDetailing( false ) }
				onSaved={ refresh }
			/>

			<AddUnbilledTime
				invoice={ uid }
				client={ record.client?.uid }
				currency={ String( record.currency ?? '' ) }
				isOpen={ billing }
				onClose={ () => setBilling( false ) }
				onAdded={ refresh }
			/>

			<ShareDialog
				type="invoices"
				uid={ uid }
				isOpen={ sharing }
				onOpenChange={ setSharing }
			/>
			{ moving && (
				<MoveInvoice
					uid={ uid }
					client={ String(
						( record.client as { uid?: string } | null )?.uid ?? ''
					) }
					onClose={ () => setMoving( false ) }
					onMoved={ refresh }
				/>
			) }

			{ keeping && (
				<KeepInvoiceAsTemplate
					uid={ uid }
					title={ String( record.name ?? record.number ?? '' ) }
					onClose={ () => setKeeping( false ) }
				/>
			) }

			<SendInvoice
				uid={ uid }
				isOpen={ sending }
				onClose={ () => setSending( false ) }
				onSent={ refresh }
			/>

			<ConfirmDialog
				isOpen={ reminding }
				onOpenChange={ ( open: boolean ) =>
					! open && setReminding( false )
				}
				title={ __( 'Send a reminder?', 'cliezoo' ) }
				description={ sprintf(
					/* translators: 1: a client's name. 2: an amount of money. */
					__(
						'%1$s will be emailed about the %2$s still owing on this invoice.',
						'cliezoo'
					),
					String( record.client?.label ?? '' ),
					formatMoney(
						record.due_total?.amount ?? 0,
						record.due_total?.currency ?? record.currency
					)
				) }
				confirmLabel={ __( 'Send it', 'cliezoo' ) }
				onConfirm={ remind }
			/>

			{ /* Only while it is open, so the reason box starts empty each
			     time rather than holding the last invoice's answer. */ }
			{ '' !== ending && (
				<EndInvoice
					words={ ENDINGS()[ ending ] }
					isOpen
					onClose={ () => setEnding( '' ) }
					onEnd={ ( why: string ) => end( ending, why ) }
				/>
			) }
		</>
	);
}

/**
 * The page at this address: the studio's screen, or — for the client it was
 * sent to — what it is and the one thing to do with it.
 */
export default function InvoiceScreen() {
	const { uid } = useParams( { strict: false } ) as { uid: string };
	if ( getBoot().user?.client ) {
		return <ClientRecord type="invoices" uid={ uid } />;
	}
	return <StaffInvoiceScreen />;
}
