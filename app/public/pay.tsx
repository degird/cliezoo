/**
 * The page at the end of a payment link.
 *
 * Whoever opens this has no account, did not choose to be here, and is
 * usually on a phone in an inbox. So it answers one question above
 * everything else — how much, and how do I pay it — and asks for nothing
 * it does not need.
 *
 * Like the share page it is deliberately not the app: no router, no query
 * client, no design system, because shipping all of that to a stranger to
 * render one invoice is a cost the stranger pays.
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import {
	formatDate,
	formatMoney,
	getBoot,
	inputToMoney,
	moneyToInput,
	saveSent,
	type SentFile,
} from '@cliezoo/data';
import { SafeHtml } from '../packages/app/SafeHtml';

/** The tags a manual method's instructions keep (GatewaysModule). */
const INSTRUCTION_TAGS = [
	'p',
	'br',
	'strong',
	'b',
	'em',
	'i',
	'ul',
	'ol',
	'li',
	'a',
];

interface Line {
	section?: string;
	title?: string;
	description?: string;
	quantity?: number | string;
	unit?: string;
	rate?: number;
	amount?: number;
}

interface Way {
	provider: string;
	label: string;
	description: string;
	is_test: boolean;
}

interface Manual {
	uid: string;
	name: string;
	instructions: string;
	qr: string | null;
}

interface Bill {
	needs_passcode?: boolean;
	/** The studio's look, as its invoices are drawn (D-0062, B-0037). */
	look?: {
		title?: string;
		logo?: string;
		accent?: string;
		header_bg?: string;
		header_fg?: string;
	};
	number?: string;
	status?: string;
	currency?: string;
	issued_on?: string;
	due_on?: string;
	paid_on?: string;
	to?: { client?: string; contact?: string; email?: string };
	from?: Record< string, unknown >;
	lines?: Line[];
	taxes?: Array< { name?: string; amount?: number } >;
	totals?: {
		subtotal: number;
		discount_total: number;
		tax_total: number;
		shipping: number;
		total: number;
		paid: number;
		due: number;
	};
	notes?: string;
	footer?: string;
	can_pay?: boolean;
	part_pay?: boolean;
	minimum?: number;
	ways?: Way[];
	manual?: Manual[];
	/** What has been paid against it, each with its receipt. */
	receipts?: Array< {
		uid: string;
		number?: string;
		paid_on?: string;
		amount: number;
		/** Taken through a test connection: no real money moved. */
		is_test?: boolean;
		/** How it came, in words: "PayPal", "Bank transfer". */
		how?: string;
	} >;
	/** An "I have paid" the studio has not looked at yet. */
	reported?: {
		method: string;
		reference: string;
		amount: number;
		at: string;
		proof: boolean;
	} | null;
}

const CARD = 'rounded-xl border border-line bg-raised p-6 shadow-md sm:p-8';
const BUTTON =
	'inline-flex w-full items-center justify-center rounded-lg bg-accent px-4 py-2.5 text-sm font-medium text-accent-contrast transition hover:opacity-90 disabled:opacity-60';
const QUIET =
	'inline-flex items-center justify-center rounded-lg border border-line px-3 py-1.5 text-sm text-fg transition hover:bg-sunken';
const INPUT =
	'w-full rounded-lg border border-line bg-surface px-3 py-2 text-sm text-fg';

/** How many times, and how far apart, a return from the processor checks. */
export const RECHECKS = 10;
export const RECHECK_MS = 3000;

/**
 * Whether this page was opened by a processor sending the client back.
 *
 * @param search The address's query string.
 */
export function cameBack( search: string ): boolean {
	return new URLSearchParams( search ).has( 'returned' );
}

/**
 * Asks the server something about this link.
 *
 * @param path Route below the REST root.
 * @param body What to send.
 */
async function ask< T >(
	path: string,
	body: Record< string, unknown >
): Promise< T > {
	let response: Response;
	try {
		response = await fetch( `${ getBoot().rest.root }${ path }`, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( body ),
		} );
	} catch {
		// A dropped connection throws the browser's own "Failed to fetch",
		// which reads like the link is broken when nothing is.
		throw new Error(
			__(
				'This page could not reach the site. Check your connection, then try again.',
				'cliezoo'
			)
		);
	}
	const payload = await response.json().catch( () => null );
	if ( ! response.ok ) {
		throw new Error(
			payload?.message ?? __( 'This link is not available.', 'cliezoo' )
		);
	}
	return ( payload?.data ?? {} ) as T;
}

/** The one line at the top of the page that says where the bill stands. */
interface Headline {
	title: string;
	text: string;
	tone: 'success' | 'info' | 'warning' | 'neutral';
}

const TONES: Record< Headline[ 'tone' ], string > = {
	success: 'bg-success text-white',
	info: 'bg-accent text-accent-contrast',
	warning: 'bg-warning text-white',
	neutral: 'bg-sunken text-muted',
};

/** A tick, a clock and a mark: drawn here, the public bundle has no icons. */
const MARKS: Record< Headline[ 'tone' ], string > = {
	success: 'M5 12.5l4.5 4.5L19 7.5',
	info: 'M12 7.5V12l3 2M12 3.5a8.5 8.5 0 1 0 0 17 8.5 8.5 0 0 0 0-17',
	warning: 'M12 7.5v5.5M12 16.5v.01',
	neutral: 'M7 12h10',
};

/**
 * What the top of the page says, to the person paying: one header above
 * the invoice rather than a stack of boxes inside it.
 *
 * @param bill           The invoice.
 * @param state          What this visit has seen.
 * @param state.checking Asking the processor about a payment just made.
 * @param state.thanks   What arrived while they were here, or null.
 * @param state.waited   Asked, and the processor has said nothing yet.
 * @param state.told     The way they have just said they paid by hand.
 */
export function headline(
	bill: Bill,
	state: {
		checking: boolean;
		thanks: number | null;
		waited: boolean;
		told: string;
	}
): Headline | null {
	const currency = bill.currency ?? '';
	const due = bill.totals?.due ?? 0;
	if ( state.checking ) {
		return {
			title: __( 'Checking your payment', 'cliezoo' ),
			text:
				__(
					'Checking with the processor that your payment arrived…',
					'cliezoo'
				) +
				' ' +
				__( 'There is no need to pay again.', 'cliezoo' ),
			tone: 'info',
		};
	}
	if ( null !== state.thanks ) {
		return {
			title:
				due > 0
					? __( 'Payment received', 'cliezoo' )
					: __( 'Paid', 'cliezoo' ),
			text:
				( state.thanks > 0
					? sprintf(
							/* translators: %s: an amount of money. */
							__(
								'Thank you. Your payment of %s has been received.',
								'cliezoo'
							),
							formatMoney( state.thanks, currency )
						)
					: __(
							'Thank you. Your payment has been received.',
							'cliezoo'
						) ) +
				' ' +
				( due > 0
					? sprintf(
							/* translators: %s: an amount of money. */
							__( '%s is still owing.', 'cliezoo' ),
							formatMoney( due, currency )
						)
					: __( 'Your receipt is below.', 'cliezoo' ) ),
			tone: 'success',
		};
	}
	if ( ( state.told || bill.reported ) && due > 0 ) {
		return {
			title: __( 'Payment reported', 'cliezoo' ),
			text: sprintf(
				/* translators: %s: who the invoice is from. */
				__(
					'Thank you — %s has been told, and will confirm it once the money arrives. You will get a receipt by email. There is no need to pay again.',
					'cliezoo'
				),
				String( bill.from?.name ?? '' ) || __( 'the studio', 'cliezoo' )
			),
			tone: 'info',
		};
	}
	if ( state.waited && due > 0 ) {
		return {
			title: __( 'Not confirmed yet', 'cliezoo' ),
			text: __(
				'We have not heard from the processor yet. If you paid, your payment may still be on its way: check your email for a receipt before paying again.',
				'cliezoo'
			),
			tone: 'warning',
		};
	}
	if ( 'paid' === bill.status ) {
		return {
			title: __( 'Paid', 'cliezoo' ),
			text: bill.paid_on
				? sprintf(
						/* translators: %s: a date. */
						__( 'This invoice was paid on %s.', 'cliezoo' ),
						formatDate( bill.paid_on )
					)
				: __( 'This invoice has been paid.', 'cliezoo' ),
			tone: 'success',
		};
	}
	if ( 'void' === bill.status || 'uncollectible' === bill.status ) {
		return {
			title: __( 'Cancelled', 'cliezoo' ),
			text: __( 'This invoice has been cancelled.', 'cliezoo' ),
			tone: 'neutral',
		};
	}
	const paid = bill.totals?.paid ?? 0;
	if ( paid > 0 ) {
		return {
			title: __( 'Part paid', 'cliezoo' ),
			text: sprintf(
				/* translators: 1: an amount of money paid, 2: an amount still owed. */
				__(
					'%1$s has been paid so far, and %2$s is still owing.',
					'cliezoo'
				),
				formatMoney( paid, currency ),
				formatMoney( due, currency )
			),
			tone: 'info',
		};
	}
	return null;
}

/**
 * The passcode form, for a link whose sender asked for one.
 *
 * @param root0          Props.
 * @param root0.busy     Whether the answer is being checked.
 * @param root0.error    What went wrong last time.
 * @param root0.onSubmit Called with the passcode.
 */
function AskPasscode( {
	busy,
	error,
	onSubmit,
}: {
	busy: boolean;
	error: string;
	onSubmit: ( value: string ) => void;
} ) {
	const [ value, setValue ] = useState( '' );
	return (
		<form
			className={ `${ CARD } w-full max-w-sm space-y-3` }
			onSubmit={ ( event ) => {
				event.preventDefault();
				onSubmit( value );
			} }
		>
			<h1 className="text-lg font-semibold text-fg">
				{ __( 'This invoice has a passcode', 'cliezoo' ) }
			</h1>
			<p className="text-sm text-muted">
				{ __(
					'Whoever sent you the link will have given it to you.',
					'cliezoo'
				) }
			</p>
			<label
				className="block text-sm font-medium text-fg"
				htmlFor="cliezoo-passcode"
			>
				{ __( 'Passcode', 'cliezoo' ) }
			</label>
			<input
				id="cliezoo-passcode"
				className={ INPUT }
				type="password"
				autoComplete="off"
				value={ value }
				onChange={ ( event ) => setValue( event.target.value ) }
			/>
			{ /* The standalone bundle has no Toaster, so this paragraph is
			     the only word a wrong passcode gets. */ }
			{ !! error && (
				<p role="alert" className="text-sm text-danger">
					{ error }
				</p>
			) }
			<button className={ BUTTON } type="submit" disabled={ busy }>
				{ __( 'Open the invoice', 'cliezoo' ) }
			</button>
		</form>
	);
}

/**
 * What the invoice says, as a document rather than a table of fields.
 *
 * @param root0      Props.
 * @param root0.bill The invoice.
 */
function Document( { bill }: { bill: Bill } ) {
	const currency = bill.currency ?? '';
	const totals = bill.totals;
	const from = bill.from ?? {};
	// The studio's address is lines on some invoices and one block on
	// others; either way it is written as lines here.
	const address = Array.isArray( from.address )
		? from.address.map( String )
		: String( from.address ?? '' )
				.split( /\n/ )
				.filter( ( one ) => one.trim() );
	const parties: Array< [ string, string[] ] > = [
		[
			__( 'From', 'cliezoo' ),
			[
				String( from.name ?? '' ),
				...address,
				String( from.email ?? '' ),
				String( from.tax_number ?? '' ),
			],
		],
		[
			__( 'Billed to', 'cliezoo' ),
			[
				bill.to?.client ?? '',
				bill.to?.contact ?? '',
				bill.to?.email ?? '',
			],
		],
	];
	return (
		<div className="mt-6 border-t border-line pt-4">
			<dl className="mb-4 grid gap-4 text-sm sm:grid-cols-2">
				{ parties.map( ( [ label, lines ] ) => (
					<div key={ label }>
						<dt className="text-xs font-semibold uppercase tracking-wider text-muted">
							{ label }
						</dt>
						{ lines
							.filter( ( one ) => one.trim() )
							.map( ( one, at ) => (
								<dd
									key={ at }
									className={
										0 === at
											? 'mt-1 font-medium text-fg'
											: 'text-muted'
									}
								>
									{ one }
								</dd>
							) ) }
					</div>
				) ) }
				{ !! bill.issued_on && (
					<div>
						<dt className="text-xs text-muted">
							{ __( 'Issued', 'cliezoo' ) }
						</dt>
						<dd className="text-fg">
							{ formatDate( bill.issued_on ) }
						</dd>
					</div>
				) }
				{ !! bill.due_on && (
					<div>
						<dt className="text-xs text-muted">
							{ __( 'Due', 'cliezoo' ) }
						</dt>
						<dd className="text-fg">
							{ formatDate( bill.due_on ) }
						</dd>
					</div>
				) }
			</dl>
			<h2 className="text-sm font-semibold text-fg">
				{ __( 'What this is for', 'cliezoo' ) }
			</h2>
			<ul className="mt-2 divide-y divide-line">
				{ ( bill.lines ?? [] ).map( ( line, at, all ) => (
					// Snapshot lines have no id of their own: they are a
					// copy taken on the day, not records. A section's heading
					// is written once, above the lines that share it.
					<li key={ at } className="py-2 text-sm">
						{ !! line.section &&
							line.section !== all[ at - 1 ]?.section && (
								<span className="mb-1 block pt-2 font-semibold text-fg">
									{ line.section }
								</span>
							) }
						<span className="flex gap-3">
							<span className="min-w-0 flex-1">
								<span className="block text-fg">
									{ line.title }
								</span>
								{ !! line.description && (
									<span className="block text-xs text-muted">
										{ line.description }
									</span>
								) }
							</span>
							<span className="whitespace-nowrap text-muted">
								{ line.quantity } ×{ ' ' }
								{ formatMoney( line.rate ?? 0, currency ) }
							</span>
							<span className="whitespace-nowrap tabular-nums text-fg">
								{ formatMoney( line.amount ?? 0, currency ) }
							</span>
						</span>
					</li>
				) ) }
			</ul>
			{ !! totals && (
				<dl className="mt-3 space-y-1 border-t border-line pt-3 text-sm">
					<div className="flex justify-between">
						<dt className="text-muted">
							{ __( 'Subtotal', 'cliezoo' ) }
						</dt>
						<dd className="tabular-nums">
							{ formatMoney( totals.subtotal, currency ) }
						</dd>
					</div>
					{ totals.discount_total > 0 && (
						<div className="flex justify-between">
							<dt className="text-muted">
								{ __( 'Discount', 'cliezoo' ) }
							</dt>
							<dd className="tabular-nums">
								−
								{ formatMoney(
									totals.discount_total,
									currency
								) }
							</dd>
						</div>
					) }
					{ ( bill.taxes ?? [] ).map( ( tax, at ) => (
						<div key={ at } className="flex justify-between">
							<dt className="text-muted">{ tax.name }</dt>
							<dd className="tabular-nums">
								{ formatMoney( tax.amount ?? 0, currency ) }
							</dd>
						</div>
					) ) }
					{ totals.shipping > 0 && (
						<div className="flex justify-between">
							<dt className="text-muted">
								{ __( 'Shipping', 'cliezoo' ) }
							</dt>
							<dd className="tabular-nums">
								{ formatMoney( totals.shipping, currency ) }
							</dd>
						</div>
					) }
					<div className="flex justify-between border-t border-line pt-1 font-medium">
						<dt>{ __( 'Total', 'cliezoo' ) }</dt>
						<dd className="tabular-nums">
							{ formatMoney( totals.total, currency ) }
						</dd>
					</div>
					{ totals.paid > 0 && (
						<>
							<div className="flex justify-between">
								<dt className="text-muted">
									{ __( 'Paid so far', 'cliezoo' ) }
								</dt>
								<dd className="tabular-nums">
									−{ formatMoney( totals.paid, currency ) }
								</dd>
							</div>
							<div className="flex justify-between font-medium">
								<dt>{ __( 'Amount due', 'cliezoo' ) }</dt>
								<dd className="tabular-nums">
									{ formatMoney( totals.due, currency ) }
								</dd>
							</div>
						</>
					) }
				</dl>
			) }
		</div>
	);
}

/** What the server takes as proof (PayPage::keep_receipt). */
const PROOF_TYPES = [ 'jpg', 'jpeg', 'png', 'webp', 'heic', 'pdf' ];
const PROOF_MAX = 5 * 1024 * 1024;

/**
 * Why a file cannot be sent as proof, or '' when it can. Said here, before
 * the client presses anything, rather than after the upload is refused.
 *
 * @param file The file chosen.
 */
export function proofProblem( file: File ): string {
	const type = file.name.split( '.' ).pop()?.toLowerCase() ?? '';
	if ( ! PROOF_TYPES.includes( type ) ) {
		return __(
			'Only a picture (JPG, PNG, WebP or HEIC) or a PDF can be sent.',
			'cliezoo'
		);
	}
	if ( file.size > PROOF_MAX ) {
		return __(
			'That file is over 5 MB. A screenshot is usually much smaller.',
			'cliezoo'
		);
	}
	return '';
}

/**
 * Choosing a screenshot or PDF of the payment: a place to drop it, then the
 * file itself, with a picture of it where it is one.
 *
 * @param root0          Props.
 * @param root0.id       The input's id.
 * @param root0.file     What is chosen.
 * @param root0.onChange Called with the new choice, or null to take it off.
 */
function ProofPicker( {
	id,
	file,
	onChange,
}: {
	id: string;
	file: File | undefined;
	onChange: ( file: File | null ) => void;
} ) {
	const [ problem, setProblem ] = useState( '' );
	const [ over, setOver ] = useState( false );
	const [ preview, setPreview ] = useState( '' );
	const isPdf = !! file && /.pdf$/i.test( file.name );

	// A picture of the picture, while it is chosen. HEIC is not drawn by
	// most browsers, so it gets the same tile a PDF does.
	useEffect( () => {
		if ( ! file || ! /.(jpe?g|png|webp)$/i.test( file.name ) ) {
			setPreview( '' );
			return;
		}
		const url = URL.createObjectURL( file );
		setPreview( url );
		return () => URL.revokeObjectURL( url );
	}, [ file ] );

	const take = ( chosen: File | undefined ) => {
		if ( ! chosen ) {
			return;
		}
		const wrong = proofProblem( chosen );
		setProblem( wrong );
		if ( ! wrong ) {
			onChange( chosen );
		}
	};

	return (
		<div className="space-y-1.5">
			<span className="block text-xs font-medium text-fg">
				{ __( 'Proof of payment (optional)', 'cliezoo' ) }
			</span>
			<input
				id={ id }
				type="file"
				accept=".jpg,.jpeg,.png,.webp,.heic,.pdf"
				className="peer sr-only"
				onChange={ ( event ) => {
					take( event.target.files?.[ 0 ] );
					// The same file chosen again after Remove still counts.
					event.target.value = '';
				} }
			/>
			{ file ? (
				<div className="flex items-center gap-3 rounded-lg border border-success/30 bg-success-subtle p-2.5">
					{ preview ? (
						<img
							src={ preview }
							alt=""
							className="h-16 w-14 flex-none rounded border border-line bg-surface object-cover"
						/>
					) : (
						<span
							aria-hidden="true"
							className="flex h-16 w-14 flex-none items-center justify-center rounded border border-line bg-surface text-xs font-semibold text-muted"
						>
							{ isPdf ? 'PDF' : 'IMG' }
						</span>
					) }
					<span className="min-w-0 flex-1">
						<span className="block truncate text-sm font-medium text-fg">
							{ file.name }
						</span>
						<span className="block text-xs text-muted">
							{ sprintf(
								/* translators: %s: a file size, e.g. 248 KB. */
								__( '%s · ready to send', 'cliezoo' ),
								file.size < 1024 * 1024
									? `${ Math.max( 1, Math.round( file.size / 1024 ) ) } KB`
									: `${ ( file.size / 1024 / 1024 ).toFixed( 1 ) } MB`
							) }
						</span>
						<span className="mt-1.5 flex gap-2">
							<label
								htmlFor={ id }
								className={ `${ QUIET } cursor-pointer text-xs` }
							>
								{ __( 'Replace', 'cliezoo' ) }
							</label>
							<button
								type="button"
								className={ `${ QUIET } text-xs` }
								onClick={ () => onChange( null ) }
							>
								{ __( 'Remove', 'cliezoo' ) }
							</button>
						</span>
					</span>
				</div>
			) : (
				<label
					htmlFor={ id }
					aria-label={ __(
						'Upload a screenshot or PDF of your payment',
						'cliezoo'
					) }
					className={ `flex cursor-pointer items-center gap-3 rounded-lg border-2 border-dashed p-4 transition peer-focus-visible:outline-2 peer-focus-visible:outline-focus ${
						over
							? 'border-accent bg-accent-subtle'
							: 'border-line-strong bg-surface hover:bg-sunken'
					}` }
					onDragOver={ ( event ) => {
						event.preventDefault();
						setOver( true );
					} }
					onDragLeave={ () => setOver( false ) }
					onDrop={ ( event ) => {
						event.preventDefault();
						setOver( false );
						take( event.dataTransfer.files?.[ 0 ] );
					} }
				>
					<svg
						aria-hidden="true"
						viewBox="0 0 24 24"
						className="size-6 flex-none text-accent-fg"
						fill="none"
						stroke="currentColor"
						strokeWidth="1.8"
						strokeLinecap="round"
						strokeLinejoin="round"
					>
						<path d="M12 16V4M7 9l5-5 5 5M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3" />
					</svg>
					<span>
						<span className="block text-sm font-medium text-fg">
							{ __(
								'Upload a screenshot or PDF of your payment',
								'cliezoo'
							) }
						</span>
						<span className="block text-xs text-muted">
							{ __(
								'Drop it here or choose a file · JPG, PNG, HEIC or PDF, up to 5 MB',
								'cliezoo'
							) }
						</span>
					</span>
				</label>
			) }
			{ !! problem && (
				<p role="alert" className="text-xs text-danger">
					{ problem }
				</p>
			) }
		</div>
	);
}

/**
 * The invoice, and the ways to pay it.
 *
 * @param root0       Props.
 * @param root0.token The token from the address.
 */
export default function PayPage( { token }: { token: string } ) {
	const [ bill, setBill ] = useState< Bill | null >( null );
	const [ passcode, setPasscode ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ gone, setGone ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ details, setDetails ] = useState( false );
	// Kept per method. One box behind every way of paying meant typing a
	// bank reference also filled the bKash one.
	const [ said, setSaid ] = useState< Record< string, string > >( {} );
	// A picture or PDF of the payment, sent with "I have paid".
	const [ receipts, setReceipts ] = useState< Record< string, File > >( {} );
	const [ part, setPart ] = useState( '' );
	// Which way of paying is open: one at a time, chosen from a list,
	// rather than every way's button and form at once.
	const [ picked, setPicked ] = useState( '' );
	const [ told, setTold ] = useState( '' );
	// Back from the processor, the payment is usually a moment behind the
	// client: the page asks again a few times rather than saying it is
	// still owed (G-0264).
	const [ checking, setChecking ] = useState( () =>
		cameBack( window.location.search )
	);
	// Checked, and the processor has not said the payment arrived. It may
	// still be on its way (a late webhook, or one the studio has not set
	// up): the client is told so before they are offered the button again,
	// or they pay twice.
	const [ waited, setWaited ] = useState( false );
	// What had been paid when the client came back, so what arrives after
	// it is theirs (a part payment leaves the invoice owing, and is still a
	// payment that arrived).
	const before = useRef< number | null >( null );
	// Their payment has arrived: how much (0 when it had already landed by
	// the time the page opened, so the amount is not known here).
	const [ thanks, setThanks ] = useState< number | null >( null );

	const load = useCallback(
		async ( code: string ) => {
			setBusy( true );
			setError( '' );
			try {
				// The page first, at once; the processor is asked about the
				// payment straight after, while the page says it is checking.
				setBill(
					await ask< Bill >( 'public/pay', {
						token,
						passcode: code,
					} )
				);
			} catch ( failure ) {
				if ( code ) {
					setError( ( failure as Error ).message );
				} else {
					setGone( ( failure as Error ).message );
				}
			} finally {
				setBusy( false );
			}
		},
		[ token ]
	);

	useEffect( () => {
		load( '' );
	}, [ load ] );

	const settled = !! bill && ( bill.totals?.due ?? 1 ) <= 0;
	useEffect( () => {
		if ( ! checking || ! bill || bill.needs_passcode ) {
			return;
		}
		if ( null === before.current ) {
			before.current = bill.totals?.paid ?? 0;
		}
		if ( settled ) {
			// Landed before the page opened (a quick webhook).
			setChecking( false );
			setThanks( 0 );
			return;
		}
		let left = RECHECKS;
		let stopped = false;
		let timer = 0;
		const stop = ( arrived: boolean, gained: number ) => {
			stopped = true;
			window.clearInterval( timer );
			setChecking( false );
			setWaited( ! arrived );
			if ( arrived ) {
				setThanks( Math.max( 0, gained ) );
			}
		};
		const look = async () => {
			left--;
			try {
				const now = await ask< Bill >( 'public/pay', {
					token,
					passcode,
					// Back from the processor: the server asks it about the
					// payment rather than only waiting for its note.
					returned: true,
				} );
				if ( stopped ) {
					return;
				}
				setBill( now );
				const gained =
					( now.totals?.paid ?? 0 ) - ( before.current ?? 0 );
				const arrived = gained > 0 || ( now.totals?.due ?? 1 ) <= 0;
				if ( arrived || left <= 0 ) {
					stop( arrived, gained );
				}
			} catch {
				if ( ! stopped ) {
					stop( false, 0 );
				}
			}
		};
		// Asked at once, then every few seconds while it waits.
		look();
		timer = window.setInterval( look, RECHECK_MS );
		return () => {
			stopped = true;
			window.clearInterval( timer );
		};
		// Started once per return; the bill it reads changes as it goes.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ checking, !! bill ] );

	// The buttons that set this are below the ways of paying, which on a
	// phone is a screen further down than the message. A refusal nobody
	// can see is a button that did nothing.
	const shout = useRef< HTMLParagraphElement >( null );
	useEffect( () => {
		if ( error ) {
			shout.current?.scrollIntoView( {
				block: 'center',
				behavior: 'smooth',
			} );
		}
	}, [ error ] );

	if ( gone ) {
		return (
			<div className={ `${ CARD } w-full max-w-sm text-center` }>
				<h1 className="text-lg font-semibold text-fg">
					{ __( 'This link is not available', 'cliezoo' ) }
				</h1>
				<p className="mt-2 text-sm text-muted">{ gone }</p>
				{ /* Half the reasons this card appears are a connection that
				   dropped, and the sentence under it says to try again — so
				   there has to be something to press. */ }
				<button
					type="button"
					className={ `${ QUIET } mt-4` }
					onClick={ () => {
						setGone( '' );
						load( passcode );
					} }
				>
					{ __( 'Try again', 'cliezoo' ) }
				</button>
			</div>
		);
	}

	if ( ! bill ) {
		return (
			<p role="status" className="text-sm text-muted">
				{ __( 'Loading…', 'cliezoo' ) }
			</p>
		);
	}

	if ( bill.needs_passcode ) {
		return (
			<AskPasscode
				busy={ busy }
				error={ error }
				onSubmit={ ( value ) => {
					setPasscode( value );
					load( value );
				} }
			/>
		);
	}

	const currency = bill.currency ?? '';
	const due = bill.totals?.due ?? 0;
	const top = headline( bill, { checking, thanks, waited, told } );
	// Every way of paying, processors first: the one a client can finish
	// here and now.
	const choices = [
		...( bill.ways ?? [] ).map( ( way ) => ( {
			id: `way:${ way.provider }`,
			label: way.label,
			way,
		} ) ),
		...( bill.manual ?? [] ).map( ( method ) => ( {
			id: `manual:${ method.uid }`,
			label: method.name,
			method,
		} ) ),
	];
	const chosen = choices.find( ( one ) => one.id === picked ) ?? choices[ 0 ];
	const way = chosen && 'way' in chosen ? chosen.way : undefined;
	const manual = chosen && 'method' in chosen ? chosen.method : undefined;

	const pay = async ( provider: string ) => {
		setBusy( true );
		setError( '' );
		try {
			const went = await ask< { redirect?: string } >(
				'public/pay/charge',
				{
					token,
					passcode,
					provider,
					// The box is in the money the client reads above it;
					// what goes over the wire is minor units. Somebody who
					// types 50 against a $125.00 bill means fifty dollars.
					amount:
						bill.part_pay && part
							? inputToMoney( part, currency )
							: 0,
				}
			);
			if ( went.redirect ) {
				window.location.href = went.redirect;
				return;
			}
			await load( passcode );
		} catch ( failure ) {
			setError( ( failure as Error ).message );
		} finally {
			setBusy( false );
		}
	};

	const report = async ( method: string, uid: string ) => {
		setBusy( true );
		setError( '' );
		try {
			const fields = {
				token,
				passcode,
				method,
				reference: said[ uid ] ?? '',
			};
			const receipt = receipts[ uid ];
			if ( receipt ) {
				// With a file it goes as a form, the file beside the words.
				const form = new FormData();
				for ( const [ key, value ] of Object.entries( fields ) ) {
					form.append( key, value );
				}
				form.append( 'receipt', receipt );
				const response = await fetch(
					`${ getBoot().rest.root }public/pay/report-paid`,
					{ method: 'POST', body: form }
				);
				if ( ! response.ok ) {
					const payload = await response.json().catch( () => null );
					throw new Error(
						payload?.message ??
							__( 'That could not be sent.', 'cliezoo' )
					);
				}
			} else {
				await ask( 'public/pay/report-paid', fields );
			}
			setReceipts( ( was ) => {
				const next = { ...was };
				delete next[ uid ];
				return next;
			} );
			setSaid( ( was ) => ( { ...was, [ uid ]: '' } ) );
			setTold( method );
		} catch ( failure ) {
			setError( ( failure as Error ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<div className="w-full max-w-lg">
			{ !! top && (
				<div role="status" className="mb-4 flex items-start gap-3 px-1">
					<span
						aria-hidden="true"
						className={ `flex size-10 flex-none items-center justify-center rounded-full ${ TONES[ top.tone ] }` }
					>
						<svg
							viewBox="0 0 24 24"
							className="size-5"
							fill="none"
							stroke="currentColor"
							strokeWidth="2.4"
							strokeLinecap="round"
							strokeLinejoin="round"
						>
							<path d={ MARKS[ top.tone ] } />
						</svg>
					</span>
					<span className="min-w-0">
						<span className="block text-xl font-semibold text-fg">
							{ top.title }
						</span>
						<span className="block text-sm text-muted">
							{ top.text }
						</span>
					</span>
				</div>
			) }
			<div className={ `cz-print ${ CARD }` }>
				<header
					className="flex flex-wrap items-baseline justify-between gap-2"
					style={
						bill.look?.header_bg
							? {
									background: bill.look.header_bg,
									color: bill.look.header_fg || undefined,
									// A band inside the card: the card's padding changes
									// with the screen, so it does not reach the edges.
									padding: '0.75rem 1rem',
									borderRadius: '0.5rem',
								}
							: undefined
					}
				>
					<div className="min-w-0">
						{ !! bill.look?.logo && (
							<img
								src={ bill.look.logo }
								alt={ String( bill.from?.name ?? '' ) }
								className="mb-2 max-h-12 max-w-[10rem] object-contain"
							/>
						) }
						<p className="text-xs font-semibold uppercase tracking-wider opacity-80">
							{ bill.look?.title?.trim() ||
								__( 'Invoice', 'cliezoo' ) }
						</p>
						{ /* On a band, the band's own ink, as on the PDF; the page's
						     text colour was dark on any band. */ }
						<h1
							className={
								bill.look?.header_bg
									? 'text-lg font-semibold'
									: 'text-lg font-semibold text-fg'
							}
							style={
								bill.look?.accent && ! bill.look?.header_bg
									? { color: bill.look.accent }
									: undefined
							}
						>
							{ bill.number }
						</h1>
					</div>
					{ !! bill.due_on && (
						<p
							className={
								bill.look?.header_bg
									? 'text-sm opacity-80'
									: 'text-sm text-muted'
							}
						>
							{ sprintf(
								/* translators: %s: a date. */
								__( 'Due %s', 'cliezoo' ),
								formatDate( bill.due_on )
							) }
						</p>
					) }
				</header>

				<p className="mt-4 text-3xl font-semibold tabular-nums text-fg">
					{ formatMoney( due, currency ) }
				</p>
				<p className="text-sm text-muted">
					{ due > 0
						? sprintf(
								/* translators: %s: who the invoice is from. */
								__( 'owed to %s', 'cliezoo' ),
								String( bill.from?.name ?? '' )
							)
						: __( 'Nothing is owing.', 'cliezoo' ) }
				</p>
				{ !! bill.to?.client && (
					<p className="mt-1 text-sm text-muted">
						{ sprintf(
							/* translators: %s: the client's name. */
							__( 'Billed to %s', 'cliezoo' ),
							bill.to.client
						) }
					</p>
				) }

				<button
					type="button"
					className={ `${ QUIET } mt-4` }
					aria-expanded={ details }
					onClick={ () => setDetails( ! details ) }
				>
					{ details
						? __( 'Hide invoice details', 'cliezoo' )
						: __( 'View invoice details', 'cliezoo' ) }
				</button>
				{ details && <Document bill={ bill } /> }

				{ !! bill.receipts?.length && (
					<section className="cz-no-print mt-6 border-t border-line pt-4">
						<h2 className="text-sm font-semibold text-fg">
							{ __( 'Receipts', 'cliezoo' ) }
						</h2>
						<ul className="mt-2 divide-y divide-line">
							{ bill.receipts.map( ( one ) => (
								<li
									key={ one.uid }
									className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm"
								>
									<span className="text-fg">
										{ formatMoney(
											one.amount,
											bill.currency ?? ''
										) }
										{ !! one.paid_on && (
											<span className="ms-2 text-xs text-muted">
												{ formatDate( one.paid_on ) }
											</span>
										) }
										{ one.is_test && (
											<span className="ms-2 rounded border border-warning/30 bg-warning-subtle px-1.5 text-xs text-fg">
												{ __(
													'Test payment',
													'cliezoo'
												) }
											</span>
										) }
									</span>
									<button
										type="button"
										disabled={ busy }
										onClick={ async () => {
											setBusy( true );
											try {
												saveSent(
													await ask< SentFile >(
														'public/pay/receipt',
														{
															token,
															passcode,
															payment: one.uid,
														}
													)
												);
											} catch ( failure ) {
												setError(
													( failure as Error ).message
												);
											} finally {
												setBusy( false );
											}
										} }
										className="rounded border border-line-strong px-3 py-1 text-xs text-fg"
									>
										{ sprintf(
											/* translators: %s: a payment number. */
											__( 'Receipt %s', 'cliezoo' ),
											one.number ?? ''
										) }
									</button>
								</li>
							) ) }
						</ul>
					</section>
				) }

				{ !! error && (
					<p
						ref={ shout }
						role="alert"
						className="mt-4 text-sm text-danger"
					>
						{ error }
					</p>
				) }

				{ bill.can_pay && (
					<section className="mt-6 space-y-3 border-t border-line pt-4">
						<h2 className="text-sm font-semibold text-fg">
							{ __( 'Pay this invoice', 'cliezoo' ) }
						</h2>

						{ bill.part_pay && (
							<div className="space-y-1.5">
								<label
									className="block text-sm font-medium text-fg"
									htmlFor="cliezoo-part"
								>
									{ __( 'How much to pay now', 'cliezoo' ) }
								</label>
								<input
									id="cliezoo-part"
									className={ INPUT }
									type="number"
									value={ part }
									step="any"
									inputMode="decimal"
									placeholder={ moneyToInput(
										due,
										currency
									) }
									onChange={ ( event ) =>
										setPart( event.target.value )
									}
								/>
								{ !! bill.minimum && (
									<p className="text-xs text-muted">
										{ sprintf(
											/* translators: %s: an amount of money. */
											__( 'At least %s.', 'cliezoo' ),
											formatMoney(
												bill.minimum,
												currency
											)
										) }
									</p>
								) }
							</div>
						) }

						{ choices.length > 1 && (
							<div className="space-y-1.5">
								<label
									className="block text-sm font-medium text-fg"
									htmlFor="cliezoo-way"
								>
									{ __( 'Payment method', 'cliezoo' ) }
								</label>
								<select
									id="cliezoo-way"
									className={ INPUT }
									value={ chosen?.id }
									onChange={ ( event ) => {
										setPicked( event.target.value );
										setError( '' );
									} }
								>
									{ choices.map( ( one ) => (
										<option key={ one.id } value={ one.id }>
											{ one.label }
										</option>
									) ) }
								</select>
							</div>
						) }

						{ !! way && (
							<div className="space-y-2 rounded-lg border border-line p-3">
								<p className="text-sm text-muted">
									{ way.description }
									{ way.is_test &&
										' ' +
											__(
												'This is a test connection, so no money will change hands.',
												'cliezoo'
											) }
								</p>
								<button
									type="button"
									className={ BUTTON }
									// Not while the payment just made is being
									// looked for: a second press is a second charge.
									disabled={ busy || checking }
									onClick={ () => pay( way.provider ) }
								>
									{ sprintf(
										/* translators: %s: a payment processor, e.g. Stripe. */
										__( 'Pay with %s', 'cliezoo' ),
										way.label
									) }
								</button>
								<p className="text-xs text-muted">
									{ sprintf(
										/* translators: %s: a payment processor, e.g. Stripe. */
										__(
											'You finish on %s’s secure page, then come back here for your receipt.',
											'cliezoo'
										),
										way.label
									) }
								</p>
							</div>
						) }

						{ !! manual && (
							<section
								aria-label={ manual.name }
								className="rounded-lg border border-line p-3"
							>
								{ /* Formatted where the studio formatted it (D-0104),
							     cleaned again to the server's own short list. */ }
								{ manual.instructions.includes( '<' ) ? (
									<SafeHtml
										html={ manual.instructions }
										tags={ INSTRUCTION_TAGS }
										className="mt-1 whitespace-pre-line text-sm text-muted [&_a]:text-accent-fg [&_a]:underline [&_ol]:list-decimal [&_ol]:ps-5 [&_ul]:list-disc [&_ul]:ps-5"
									/>
								) : (
									<p className="mt-1 whitespace-pre-line text-sm text-muted">
										{ manual.instructions }
									</p>
								) }
								{ !! manual.qr && (
									<img
										className="mt-2 h-40 w-40 rounded border border-line"
										src={ manual.qr }
										alt={ sprintf(
											/* translators: %s: a way of paying, e.g. bKash. */
											__( 'QR code for %s', 'cliezoo' ),
											manual.name
										) }
									/>
								) }
								{ told === manual.name ||
								bill.reported?.method === manual.name ? (
									<p
										role="status"
										className="mt-2 rounded-lg border border-success/30 bg-success-subtle px-3 py-2 text-sm text-fg"
									>
										{ __(
											'Thank you — they have been told, and will confirm it once the money arrives.',
											'cliezoo'
										) }
									</p>
								) : (
									<div className="mt-2 space-y-1.5">
										<label
											className="block text-xs font-medium text-fg"
											htmlFor={ `cliezoo-ref-${ manual.uid }` }
										>
											{ __(
												'Your reference',
												'cliezoo'
											) }
										</label>
										<input
											id={ `cliezoo-ref-${ manual.uid }` }
											className={ INPUT }
											value={ said[ manual.uid ] ?? '' }
											onChange={ ( event ) =>
												setSaid( ( was ) => ( {
													...was,
													[ manual.uid ]:
														event.target.value,
												} ) )
											}
										/>
										<ProofPicker
											id={ `cliezoo-receipt-${ manual.uid }` }
											file={ receipts[ manual.uid ] }
											onChange={ ( file ) =>
												setReceipts( ( was ) => {
													const next = { ...was };
													if ( file ) {
														next[ manual.uid ] =
															file;
													} else {
														delete next[
															manual.uid
														];
													}
													return next;
												} )
											}
										/>
										<button
											type="button"
											className={ BUTTON }
											disabled={ busy }
											onClick={ () =>
												report(
													manual.name,
													manual.uid
												)
											}
										>
											{ __(
												'I have sent the payment',
												'cliezoo'
											) }
										</button>
									</div>
								) }
							</section>
						) }

						{ ! choices.length && (
							<p className="text-sm text-muted">
								{ __(
									'No way of paying online has been set up. Reply to the email this came from and they will tell you how.',
									'cliezoo'
								) }
							</p>
						) }
					</section>
				) }

				{ !! bill.notes && (
					<p className="mt-6 whitespace-pre-line border-t border-line pt-4 text-sm text-muted">
						{ bill.notes }
					</p>
				) }
				{ !! bill.footer && (
					<p className="mt-2 text-xs text-subtle">{ bill.footer }</p>
				) }

				{ /* In many places the person who receives an invoice has to keep
			   it: the site makes the PDF, or their own browser prints the page. */ }
				<div className="cz-no-print mt-6 flex flex-wrap justify-center gap-2 border-t border-line pt-4">
					<button
						type="button"
						disabled={ busy }
						onClick={ async () => {
							setBusy( true );
							try {
								saveSent(
									await ask< SentFile >( 'public/pay/pdf', {
										token,
										passcode,
									} )
								);
							} catch ( failure ) {
								setError( ( failure as Error ).message );
							} finally {
								setBusy( false );
							}
						} }
						className="rounded border border-line-strong px-4 py-2 text-sm text-fg"
					>
						{ __( 'Download a PDF', 'cliezoo' ) }
					</button>
					<button
						type="button"
						onClick={ () => window.print() }
						className="rounded border border-line-strong px-4 py-2 text-sm text-fg"
					>
						{ __( 'Print', 'cliezoo' ) }
					</button>
				</div>
			</div>
		</div>
	);
}
