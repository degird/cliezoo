/**
 * The invoice as the client will see it.
 *
 * Every number here comes from the server, never from adding the lines up
 * again in the browser. Two sums that can disagree is one sum too many,
 * and the one that matters is the one that will be sent — so this shows
 * that one, a moment behind, rather than a guess that is instant and
 * sometimes wrong.
 *
 * A finalised invoice is drawn from its snapshot rather than from the live
 * records, because that is the whole point of taking one: the client's
 * company can be renamed and this must not change.
 */
import { Fragment, useState, type ReactNode } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { formatDate, formatMoney, formatNumber } from '@cliezoo/data';
import { FieldInput } from '../../packages/app/form/FieldInput';

/** Saves one change made on the page itself. */
type Edit = ( patch: Record< string, unknown > ) => Promise< void > | void;

/**
 * A value on the page that can be changed where it is read.
 *
 * Shown as it prints until it is pressed, then a field in the same place:
 * Enter or leaving it keeps the change, Escape puts it back. Only ever on a
 * draft, because a finalised invoice is what the client was sent.
 *
 * @param root0          Props.
 * @param root0.label    What it is, for the field and for a screen reader.
 * @param root0.value    What it holds.
 * @param root0.type     text or date.
 * @param root0.onSave   Keeps a change.
 * @param root0.children How it reads when it is not being changed.
 */
function InPlace( {
	label,
	value,
	type = 'text',
	onSave,
	children,
}: {
	label: string;
	value: string;
	/** multiline: several lines, kept on leaving the box or with Ctrl+Enter. */
	type?: 'text' | 'date' | 'multiline';
	onSave?: ( value: string ) => void;
	children: ReactNode;
} ) {
	const [ editing, setEditing ] = useState( false );
	const [ draft, setDraft ] = useState( value );
	if ( ! onSave ) {
		return <>{ children }</>;
	}
	if ( editing ) {
		const keep = () => {
			setEditing( false );
			if ( draft !== value ) {
				onSave( draft );
			}
		};
		if ( 'multiline' === type ) {
			return (
				<textarea
					// Pressed to be changed, so it is where the typing goes.
					// eslint-disable-next-line jsx-a11y/no-autofocus
					autoFocus
					aria-label={ label }
					rows={ 4 }
					value={ draft }
					onChange={ ( event ) => setDraft( event.target.value ) }
					onBlur={ keep }
					onKeyDown={ ( event ) => {
						if ( 'Enter' === event.key && event.ctrlKey ) {
							event.preventDefault();
							keep();
						}
						if ( 'Escape' === event.key ) {
							event.preventDefault();
							setDraft( value );
							setEditing( false );
						}
					} }
					className="w-full min-w-0 rounded border border-line bg-surface px-1 text-sm text-fg"
				/>
			);
		}
		return (
			<input
				// Pressed to be changed, so it is where the typing goes.
				// eslint-disable-next-line jsx-a11y/no-autofocus
				autoFocus
				aria-label={ label }
				type={ type }
				value={ draft }
				onChange={ ( event ) => setDraft( event.target.value ) }
				onBlur={ keep }
				onKeyDown={ ( event ) => {
					if ( 'Enter' === event.key ) {
						event.preventDefault();
						keep();
					}
					if ( 'Escape' === event.key ) {
						event.preventDefault();
						setDraft( value );
						setEditing( false );
					}
				} }
				className="w-full min-w-0 rounded border border-line bg-surface px-1 text-sm text-fg"
			/>
		);
	}
	return (
		<button
			type="button"
			aria-label={ sprintf(
				/* translators: %s: what can be changed, e.g. Due. */
				__( 'Change %s', 'cliezoo' ),
				label
			) }
			onClick={ () => {
				setDraft( value );
				setEditing( true );
			} }
			className="inline-flex min-h-6 min-w-6 items-center rounded px-0.5 text-start underline decoration-dotted decoration-1 underline-offset-4 hover:bg-sunken"
		>
			{ children }
		</button>
	);
}

type Money = { amount: number; currency: string } | null | undefined;

type Line = {
	uid?: string;
	section?: string;
	title?: string;
	description?: string;
	quantity?: number | string;
	unit?: string;
	rate?: Money | number;
	amount?: Money | number;
};

type Snapshot = {
	currency?: string;
	bill_to?: {
		client?: string;
		contact?: string;
		email?: string;
		/** The lines it is printed as, worked out by the server. */
		lines?: string[];
	};
	bill_from?: Record< string, unknown >;
	lines?: Line[];
	taxes?: Array< { name?: string; amount?: number; inclusive?: boolean } >;
	totals?: Record< string, number >;
};

export type PreviewInvoice = {
	number?: string;
	name?: string;
	status?: string;
	currency?: string;
	issue_date?: string | null;
	due_date?: string | null;
	po_number?: string;
	header?: string;
	notes?: string;
	terms?: string;
	/** What the workspace calls that term, translated with the rest of it. */
	terms_label?: string;
	terms_text?: string;
	payment_instructions?: string;
	footer?: string;
	client?: { uid?: string; label?: string } | null;
	/** Who it is to, written out for this invoice in place of the client. */
	bill_to_text?: string;
	/** Who it is from, written out for this invoice in place of the workspace. */
	bill_from_text?: string;
	subtotal?: Money;
	discount_total?: Money;
	tax_total?: Money;
	shipping?: Money;
	total?: Money;
	due_total?: Money;
	snapshot?: Snapshot | string | null;
};

/**
 * An amount whether it arrived as money or as plain minor units.
 * @param value
 */
function amountOf( value: Money | number | undefined ): number {
	if ( 'number' === typeof value ) {
		return value;
	}
	return value?.amount ?? 0;
}

/**
 * The snapshot, whichever way it came back.
 * @param invoice
 */
function snapshotOf( invoice: PreviewInvoice ): Snapshot | null {
	const raw = invoice.snapshot;
	if ( ! raw ) {
		return null;
	}
	if ( 'string' === typeof raw ) {
		try {
			return JSON.parse( raw ) as Snapshot;
		} catch {
			return null;
		}
	}
	return raw;
}

/**
 * The document.
 *
 * @param root0         Props.
 * @param root0.invoice The invoice.
 * @param root0.lines   Its lines, while it is still a draft.
 */
export interface InvoiceLook {
	title?: string;
	accent?: string;
	header_bg?: string;
	header_fg?: string;
	logo?: string;
}

export function InvoicePreview( {
	invoice,
	lines = [],
	look,
	onEdit,
	parties,
}: {
	invoice: PreviewInvoice;
	lines?: Line[];
	/** From and Bill to as the PDF prints them, when the server said. */
	parties?: {
		from: string[];
		to: string[];
		/** The studio's name and tagline, as the PDF's header prints them. */
		name?: string;
		tagline?: string;
	};
	/**
	 * Given where the page may be changed in place — a draft, on the
	 * invoice's own screen — and told each change.
	 */
	onEdit?: Edit;
	// The studio’s own colours. Optional, because the preview is drawn in
	// places that have not read them yet and a missing colour is the
	// default rather than a blank.
	look?: InvoiceLook;
} ) {
	const frozen = snapshotOf( invoice );
	const edit = onEdit && ! frozen ? onEdit : undefined;
	const save = ( key: string ) =>
		edit ? ( value: string ) => edit( { [ key ]: value } ) : undefined;
	const [ billing, setBilling ] = useState( false );
	const currency = frozen?.currency ?? invoice.currency ?? '';
	const shown = frozen?.lines ?? lines;
	const to = frozen?.bill_to?.client ?? invoice.client?.label ?? '';
	// The rest of who it is to: the billing profile's lines once frozen, or
	// what was written out for a draft.
	const toLines = (
		parties?.to ??
		frozen?.bill_to?.lines ??
		String( invoice.bill_to_text ?? '' ).split( '\n' )
	).filter( ( line ) => '' !== line.trim() && line !== to );
	const fromLines = ( parties?.from ?? [] ).filter(
		( line ) => '' !== line.trim()
	);
	const totals = frozen?.totals;

	const money = ( from: Money, key: string ): number =>
		totals ? Number( totals[ key ] ?? 0 ) : amountOf( from );

	const subtotal = money( invoice.subtotal, 'subtotal' );
	const discount = money( invoice.discount_total, 'discount_total' );
	const tax = money( invoice.tax_total, 'tax_total' );
	const shipping = money( invoice.shipping, 'shipping' );
	const total = money( invoice.total, 'total' );

	// On a coloured band the quiet words are the band's own colour, softened,
	// as the title above them is: the workspace grey was set for a white
	// page and vanished into a blue one.
	const quiet = look?.header_bg ? 'opacity-80' : 'text-muted';

	return (
		<article
			aria-label={ __( 'Invoice preview', 'cliezoo' ) }
			className="mx-auto w-full max-w-2xl rounded-lg border border-line bg-raised p-6 text-fg shadow-sm print:border-0 print:shadow-none"
		>
			<header
				className="flex flex-wrap items-start justify-between gap-4 border-b border-line pb-4"
				style={
					look?.header_bg
						? {
								background: look.header_bg,
								color: look.header_fg || undefined,
								// The band reaches the edges of the page the
								// way a printed header does, rather than
								// stopping at the text.
								margin: '-1.5rem -1.5rem 0',
								padding: '1.5rem 1.5rem 1rem',
							}
						: undefined
				}
			>
				<div className="min-w-0">
					{ /* The title and logo the PDF prints, so the preview
					     and the settings sample say what the page will. */ }
					{ !! look?.logo && (
						<img
							src={ look.logo }
							alt=""
							className="mb-2 max-h-12 max-w-[10rem] object-contain"
						/>
					) }
					{ !! parties?.name && (
						<p className="text-sm font-semibold">
							{ parties.name }
							{ !! parties.tagline && (
								<span className="block text-xs font-normal opacity-80">
									{ parties.tagline }
								</span>
							) }
						</p>
					) }
					<p className="text-xs font-semibold uppercase tracking-wider opacity-80">
						{ look?.title?.trim() || __( 'Invoice', 'cliezoo' ) }
					</p>
					<h2
						className="text-lg font-semibold"
						style={
							look?.accent && ! look?.header_bg
								? { color: look.accent }
								: undefined
						}
					>
						<InPlace
							label={ __( 'Number', 'cliezoo' ) }
							value={ invoice.number ?? '' }
							onSave={ save( 'number' ) }
						>
							{ invoice.number || __( 'Draft', 'cliezoo' ) }
						</InPlace>
					</h2>
					{ ( !! invoice.name || !! edit ) && (
						<p className={ `text-sm ${ quiet }` }>
							<InPlace
								label={ __( 'Name', 'cliezoo' ) }
								value={ invoice.name ?? '' }
								onSave={ save( 'name' ) }
							>
								{ invoice.name ||
									__( 'Add a name', 'cliezoo' ) }
							</InPlace>
						</p>
					) }
				</div>
				<dl className="text-end text-sm">
					{ ( !! invoice.issue_date || !! edit ) && (
						<div className="flex justify-end gap-2">
							<dt className={ quiet }>
								{ __( 'Issued', 'cliezoo' ) }
							</dt>
							<dd>
								<InPlace
									label={ __( 'Issued', 'cliezoo' ) }
									type="date"
									value={ invoice.issue_date ?? '' }
									onSave={ save( 'issue_date' ) }
								>
									{ invoice.issue_date
										? formatDate( invoice.issue_date )
										: __( 'Not yet', 'cliezoo' ) }
								</InPlace>
							</dd>
						</div>
					) }
					{ ( !! invoice.due_date || !! edit ) && (
						<div className="flex justify-end gap-2">
							<dt className={ quiet }>
								{ __( 'Due', 'cliezoo' ) }
							</dt>
							<dd>
								<InPlace
									label={ __( 'Due', 'cliezoo' ) }
									type="date"
									value={ invoice.due_date ?? '' }
									onSave={ save( 'due_date' ) }
								>
									{ invoice.due_date
										? formatDate( invoice.due_date )
										: __( 'Not set', 'cliezoo' ) }
								</InPlace>
							</dd>
						</div>
					) }
					{ /* What was agreed, in the studio's own words for it:
					     "Net 30" is on the invoice on purpose, because a due
					     date on its own does not say what the client agreed
					     to. */ }
					{ !! ( invoice.terms_label || invoice.terms ) && (
						<div className="flex justify-end gap-2">
							<dt className={ quiet }>
								{ __( 'Terms', 'cliezoo' ) }
							</dt>
							<dd>{ invoice.terms_label || invoice.terms }</dd>
						</div>
					) }
					{ ( !! invoice.po_number || !! edit ) && (
						<div className="flex justify-end gap-2">
							<dt className={ quiet }>
								{ __( 'PO', 'cliezoo' ) }
							</dt>
							<dd>
								<InPlace
									label={ __( 'PO', 'cliezoo' ) }
									value={ invoice.po_number ?? '' }
									onSave={ save( 'po_number' ) }
								>
									{ invoice.po_number ||
										__( 'None', 'cliezoo' ) }
								</InPlace>
							</dd>
						</div>
					) }
				</dl>
			</header>

			{ fromLines.length > 0 && (
				<section className="pt-4">
					<h3 className="text-xs font-semibold uppercase tracking-wide text-subtle">
						{ __( 'From', 'cliezoo' ) }
					</h3>
					{ fromLines.map( ( line, at ) => (
						<p
							key={ at }
							className={
								0 === at ? 'text-sm' : 'text-sm text-muted'
							}
						>
							{ line }
						</p>
					) ) }
				</section>
			) }

			{ !! to && (
				<section className="py-4">
					<h3 className="text-xs font-semibold uppercase tracking-wide text-subtle">
						{ __( 'Bill to', 'cliezoo' ) }
					</h3>
					{ edit && billing ? (
						<FieldInput
							field={ {
								key: 'client',
								label: __( 'Bill to', 'cliezoo' ),
								type: 'ref',
								ref: 'clients',
							} }
							value={ invoice.client ?? null }
							onChange={ ( picked: unknown ) => {
								setBilling( false );
								const uid =
									picked && 'object' === typeof picked
										? String(
												( picked as { uid?: string } )
													.uid ?? ''
											)
										: String( picked ?? '' );
								if ( uid && uid !== invoice.client?.uid ) {
									edit( { client: uid } );
								}
							} }
						/>
					) : (
						<p className="text-sm">
							{ edit ? (
								<button
									type="button"
									aria-label={ sprintf(
										/* translators: %s: what can be changed, e.g. Due. */
										__( 'Change %s', 'cliezoo' ),
										__( 'Bill to', 'cliezoo' )
									) }
									onClick={ () => setBilling( true ) }
									className="inline-flex min-h-6 min-w-6 items-center rounded px-0.5 text-start underline decoration-dotted decoration-1 underline-offset-4 hover:bg-sunken"
								>
									{ to }
								</button>
							) : (
								to
							) }
						</p>
					) }
					{ toLines.map( ( line, at ) => (
						<p key={ at } className="text-sm text-muted">
							{ line }
						</p>
					) ) }
					{ !! edit && (
						<div className="mt-2 flex flex-col gap-1 text-xs">
							<InPlace
								label={ __(
									'Bill to, written out',
									'cliezoo'
								) }
								type="multiline"
								value={ invoice.bill_to_text ?? '' }
								onSave={ save( 'bill_to_text' ) }
							>
								{ invoice.bill_to_text
									? __(
											'Change what it says it is to',
											'cliezoo'
										)
									: __(
											'Write who it is to, in your own words',
											'cliezoo'
										) }
							</InPlace>
							<InPlace
								label={ __( 'From, written out', 'cliezoo' ) }
								type="multiline"
								value={ invoice.bill_from_text ?? '' }
								onSave={ save( 'bill_from_text' ) }
							>
								{ invoice.bill_from_text
									? __(
											'Change who it says it is from',
											'cliezoo'
										)
									: __(
											'Write who it is from, in your own words',
											'cliezoo'
										) }
							</InPlace>
						</div>
					) }
				</section>
			) }

			{ !! invoice.header && (
				<p className="pb-3 text-sm text-muted">{ invoice.header }</p>
			) }

			{ /* Four columns, a long description and a long unit: on a phone
			   this is wider than the screen. Scrollable, and reachable by
			   keyboard, the way the reports and email-log tables already
			   are. */ }
			<div
				role="region"
				aria-label={ __( 'What is being charged for', 'cliezoo' ) }
				tabIndex={ 0 }
				className="overflow-x-auto focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
			>
				<table className="w-full border-collapse text-sm">
					<caption className="sr-only">
						{ __( 'What is being charged for', 'cliezoo' ) }
					</caption>
					<thead>
						<tr className="border-b border-line text-start text-xs text-muted">
							<th scope="col" className="py-2 text-start">
								{ __( 'Description', 'cliezoo' ) }
							</th>
							<th
								scope="col"
								className="whitespace-nowrap py-2 ps-4 text-end"
							>
								{ __( 'Quantity', 'cliezoo' ) }
							</th>
							<th
								scope="col"
								className="whitespace-nowrap py-2 ps-4 text-end"
							>
								{ __( 'Rate', 'cliezoo' ) }
							</th>
							<th
								scope="col"
								className="whitespace-nowrap py-2 ps-4 text-end"
							>
								{ __( 'Amount', 'cliezoo' ) }
							</th>
						</tr>
					</thead>
					<tbody>
						{ ! shown.length && (
							<tr>
								<td
									colSpan={ 4 }
									className="py-6 text-center text-muted"
								>
									{ __( 'Nothing on it yet.', 'cliezoo' ) }
								</td>
							</tr>
						) }
						{ shown.map( ( line, at ) => (
							<Fragment key={ line.uid ?? at }>
								{ /* A heading once, above the lines that share it. */ }
								{ !! line.section &&
									line.section !==
										shown[ at - 1 ]?.section && (
										<tr>
											<th
												scope="rowgroup"
												colSpan={ 4 }
												className="pb-1 pt-4 text-start text-sm font-semibold text-fg"
											>
												{ line.section }
											</th>
										</tr>
									) }
								<tr className="border-b border-line align-top">
									<td className="py-2">
										<span className="block">
											{ line.title }
										</span>
										{ !! line.description && (
											<span className="block text-xs text-muted">
												{ line.description }
											</span>
										) }
									</td>
									<td className="whitespace-nowrap py-2 ps-4 text-end tabular-nums">
										{ formatNumber(
											Number( line.quantity ?? 0 ),
											2
										) }
										{ !! line.unit && ` ${ line.unit }` }
									</td>
									<td className="whitespace-nowrap py-2 ps-4 text-end tabular-nums">
										{ formatMoney(
											amountOf( line.rate ),
											currency
										) }
									</td>
									<td className="whitespace-nowrap py-2 ps-4 text-end tabular-nums">
										{ formatMoney(
											amountOf( line.amount ),
											currency
										) }
									</td>
								</tr>
							</Fragment>
						) ) }
					</tbody>
				</table>
			</div>

			<dl className="ms-auto mt-4 w-full max-w-xs text-sm">
				<div className="flex justify-between py-1">
					<dt className="text-muted">
						{ __( 'Subtotal', 'cliezoo' ) }
					</dt>
					<dd className="tabular-nums">
						{ formatMoney( subtotal, currency ) }
					</dd>
				</div>
				{ discount > 0 && (
					<div className="flex justify-between py-1">
						<dt className="text-muted">
							{ __( 'Discount', 'cliezoo' ) }
						</dt>
						<dd className="tabular-nums">
							−{ formatMoney( discount, currency ) }
						</dd>
					</div>
				) }
				{ shipping > 0 && (
					<div className="flex justify-between py-1">
						<dt className="text-muted">
							{ __( 'Shipping', 'cliezoo' ) }
						</dt>
						<dd className="tabular-nums">
							{ formatMoney( shipping, currency ) }
						</dd>
					</div>
				) }
				{ ( frozen?.taxes ?? [] ).map( ( one, at ) => (
					<div key={ at } className="flex justify-between py-1">
						<dt className="text-muted">
							{ one.name }
							{ one.inclusive && (
								<span className="ms-1 text-xs">
									{ __( '(included)', 'cliezoo' ) }
								</span>
							) }
						</dt>
						<dd className="tabular-nums">
							{ formatMoney( one.amount ?? 0, currency ) }
						</dd>
					</div>
				) ) }
				{ ! frozen && tax > 0 && (
					<div className="flex justify-between py-1">
						<dt className="text-muted">
							{ __( 'Tax', 'cliezoo' ) }
						</dt>
						<dd className="tabular-nums">
							{ formatMoney( tax, currency ) }
						</dd>
					</div>
				) }
				<div className="flex justify-between border-t border-line py-2 font-semibold">
					<dt>{ __( 'Total', 'cliezoo' ) }</dt>
					<dd className="tabular-nums">
						{ formatMoney( total, currency ) }
					</dd>
				</div>
			</dl>

			{ !! invoice.payment_instructions && (
				<section className="mt-4 border-t border-line pt-3">
					<h3 className="text-xs font-semibold uppercase tracking-wide text-subtle">
						{ __( 'How to pay', 'cliezoo' ) }
					</h3>
					<p className="whitespace-pre-line text-sm text-muted">
						{ invoice.payment_instructions }
					</p>
				</section>
			) }
			{ !! invoice.notes && (
				<p className="mt-3 whitespace-pre-line text-sm text-muted">
					{ invoice.notes }
				</p>
			) }
			{ !! invoice.footer && (
				<p className="mt-3 border-t border-line pt-3 text-xs text-subtle">
					{ invoice.footer }
				</p>
			) }
		</article>
	);
}
