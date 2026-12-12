/**
 * The lines on an invoice.
 *
 * A line can be typed or picked from the catalogue. Kitchen has no picker
 * at all — its lines are free text — which is why the same service is
 * worded three ways across three invoices and no report can add it up.
 *
 * Every change is saved and the invoice is then read again, because the
 * server is what adds it up. The alternative is two sums that can
 * disagree, and the one on the page would be the wrong one.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react';
import {
	api,
	currencyDecimals,
	formatMoney,
	useQuery,
	type ApiError,
} from '@cliezoo/data';
import {
	Button,
	IconButton,
	Select,
	Skeleton,
	TextField,
	toast,
} from '@cliezoo/ui';
import {
	CatalogueFor,
	included,
	type Picked,
} from '../../packages/app/pricing';
import { Slot } from '../../packages/app/slot';
import { useListValues } from '../../packages/app/form/FieldInput';

export type Line = {
	uid: string;
	/** The heading it is grouped under, if any. */
	section?: string;
	title?: string;
	description?: string;
	/** Fixed, by the hour, or by quantity. */
	line_type?: string;
	quantity?: number | string;
	unit?: string;
	position?: number;
	rate?: { amount: number; currency: string } | number;
	amount?: { amount: number; currency: string } | number;
	/** Its own tax, from the tax library; none means the invoice's taxes. */
	tax_rate?: { uid?: string; label?: string } | null;
};

/**
 * An amount whether it came as money or as plain minor units.
 * @param value
 */
function amountOf( value: Line[ 'rate' ] ): number {
	return 'number' === typeof value ? value : ( value?.amount ?? 0 );
}

/**
 * A rate as it is typed: in pounds and pence, not the minor units it is
 * kept in. The box showed "15000" for £150 and billed £1.50 for a typed
 * "150" (F-0011).
 *
 * @param minor    Minor units.
 * @param currency The invoice's currency.
 */
export function rateTyped( minor: number, currency: string ): string {
	const decimals = currencyDecimals( currency );
	return ( minor / 10 ** decimals ).toFixed( decimals );
}

/**
 * What was typed in the rate box, as minor units; null when it is not a
 * number.
 *
 * @param typed    What was typed.
 * @param currency The invoice's currency.
 */
export function rateMinor( typed: string, currency: string ): number | null {
	const clean = typed.replace( /[\s,]/g, '' );
	if ( '' === clean || Number.isNaN( Number( clean ) ) ) {
		return null;
	}
	return Math.round( Number( clean ) * 10 ** currencyDecimals( currency ) );
}

/** How a line is charged. */
const LINE_TYPES = () => [
	{ id: 'quantity', label: __( 'By quantity', 'cliezoo' ) },
	{ id: 'hourly', label: __( 'By the hour', 'cliezoo' ) },
	{ id: 'fixed', label: __( 'Fixed', 'cliezoo' ) },
];

/**
 * The lines in their new order after one moves a place (D-0046), as the
 * positions to save: only the lines whose place changed.
 *
 * @param lines The lines, in order.
 * @param index The one that moves.
 * @param by    -1 up, 1 down.
 */
export function moved(
	lines: Line[],
	index: number,
	by: -1 | 1
): Array< { uid: string; position: number } > {
	const target = index + by;
	if ( target < 0 || target >= lines.length ) {
		return [];
	}
	const order = [ ...lines ];
	[ order[ index ], order[ target ] ] = [ order[ target ], order[ index ] ];
	return order
		.map( ( line, at ) => ( {
			uid: line.uid,
			position: at + 1,
			was: line.position,
		} ) )
		.filter( ( one ) => one.was !== one.position )
		.map( ( { uid, position } ) => ( { uid, position } ) );
}

/**
 * The editable list of lines.
 *
 * @param root0          Props.
 * @param root0.invoice  The invoice's uid.
 * @param root0.currency The currency it is in.
 * @param root0.lines    The lines it has.
 * @param root0.readOnly Whether it has been finalised.
 * @param root0.onChange Called after anything is saved.
 */
export function InvoiceLines( {
	invoice,
	currency,
	lines,
	readOnly,
	onChange,
}: {
	invoice: string;
	currency: string;
	lines: Line[];
	readOnly: boolean;
	onChange: () => void;
} ) {
	const [ busy, setBusy ] = useState( false );
	const units = useListValues( 'unit_of_measure' );
	// The rates in force today, for a line's own tax (Q25). A line without
	// one is taxed by the invoice's taxes, as every line used to be.
	const rates = useQuery( {
		queryKey: [ 'tax_rates', 'in-force' ],
		queryFn: async () =>
			(
				await api.get< Array< { uid: string; name: string } > >(
					'/tax_rates/in-force'
				)
			).data,
	} );

	/**
	 * Saves a change and asks the server what the invoice says now.
	 *
	 * @param work What to do.
	 */
	const save = async ( work: () => Promise< unknown > ) => {
		setBusy( true );
		try {
			await work();
			onChange();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	/**
	 * Takes a line off, with a way back.
	 *
	 * Deleting is the one thing on this screen that cannot be typed back
	 * in from what is on it, so it is offered with an Undo rather than an
	 * "Are you sure?" — the house rule, and the kinder one: the common
	 * case costs nobody a dialog and the mistake costs nobody the line.
	 *
	 * @param line The line.
	 */
	const remove = ( line: Line ) =>
		save( async () => {
			await api.delete( `/invoice_lines/${ line.uid }` );
			toast.success( __( 'Line taken off.', 'cliezoo' ), {
				// The only way back: it stays until it is used or closed.
				timeout: 0,
				action: {
					label: __( 'Undo', 'cliezoo' ),
					onAction: () =>
						save( () =>
							api.post( '/invoice_lines', {
								invoice,
								section: line.section,
								title: line.title,
								description: line.description,
								quantity: line.quantity,
								unit: line.unit,
								currency,
								rate: amountOf( line.rate ),
							} )
						),
				},
			} );
		} );

	const move = ( index: number, by: -1 | 1 ) =>
		save( () =>
			Promise.all(
				moved( lines, index, by ).map( ( one ) =>
					api.patch( `/invoice_lines/${ one.uid }`, {
						position: one.position,
					} )
				)
			)
		);

	const add = ( fields: Record< string, unknown > ) =>
		save( () =>
			api.post( '/invoice_lines', {
				invoice,
				currency,
				position: lines.length + 1,
				...fields,
			} )
		);

	return (
		<section
			aria-label={ __( 'Lines', 'cliezoo' ) }
			className="flex flex-col gap-2"
		>
			<ul className="flex flex-col divide-y divide-line">
				{ lines.map( ( line, index ) => (
					<li
						key={ line.uid }
						className="flex flex-wrap items-start gap-2 py-2"
					>
						<div className="w-32 shrink-0">
							<TextField
								label={ __( 'Section', 'cliezoo' ) }
								defaultValue={ String( line.section ?? '' ) }
								isDisabled={ readOnly }
								onBlur={ ( event: {
									target: HTMLInputElement;
								} ) =>
									event.target.value !==
										( line.section ?? '' ) &&
									save( () =>
										api.patch(
											`/invoice_lines/${ line.uid }`,
											{ section: event.target.value }
										)
									)
								}
							/>
						</div>
						<div className="min-w-[12rem] flex-1">
							<TextField
								label={ __( 'Description', 'cliezoo' ) }
								defaultValue={ String( line.title ?? '' ) }
								isDisabled={ readOnly }
								onBlur={ ( event: {
									target: HTMLInputElement;
								} ) =>
									event.target.value !== line.title &&
									save( () =>
										api.patch(
											`/invoice_lines/${ line.uid }`,
											{ title: event.target.value }
										)
									)
								}
							/>
						</div>
						<div className="w-36 shrink-0">
							<Select
								label={ __( 'Charged', 'cliezoo' ) }
								items={ LINE_TYPES() }
								selectedKey={ line.line_type ?? 'quantity' }
								isDisabled={ readOnly }
								onSelectionChange={ ( key ) =>
									String( key ) !==
										( line.line_type ?? 'quantity' ) &&
									save( () =>
										api.patch(
											`/invoice_lines/${ line.uid }`,
											{ line_type: String( key ) }
										)
									)
								}
							/>
						</div>
						<div className="w-20 shrink-0">
							<TextField
								label={ __( 'Quantity', 'cliezoo' ) }
								type="number"
								defaultValue={ String( line.quantity ?? '' ) }
								isDisabled={ readOnly }
								onBlur={ ( event: {
									target: HTMLInputElement;
								} ) =>
									save( () =>
										api.patch(
											`/invoice_lines/${ line.uid }`,
											{ quantity: event.target.value }
										)
									)
								}
							/>
						</div>
						<div className="w-32 shrink-0">
							<Select
								label={ __( 'Unit', 'cliezoo' ) }
								items={ [
									{ id: '', label: __( 'None', 'cliezoo' ) },
									...( units.data ?? [] ).map( ( one ) => ( {
										id: one.value,
										label: one.label,
									} ) ),
								] }
								selectedKey={ line.unit ?? '' }
								isDisabled={ readOnly }
								onSelectionChange={ ( key ) =>
									String( key ) !== ( line.unit ?? '' ) &&
									save( () =>
										api.patch(
											`/invoice_lines/${ line.uid }`,
											{ unit: String( key ) }
										)
									)
								}
							/>
						</div>
						<div className="w-28 shrink-0">
							<TextField
								label={ __( 'Rate', 'cliezoo' ) }
								type="number"
								inputMode="decimal"
								defaultValue={ rateTyped(
									amountOf( line.rate ),
									currency
								) }
								isDisabled={ readOnly }
								onBlur={ ( event: {
									target: HTMLInputElement;
								} ) => {
									const minor = rateMinor(
										event.target.value,
										currency
									);
									if (
										null === minor ||
										minor === amountOf( line.rate )
									) {
										return;
									}
									save( () =>
										api.patch(
											`/invoice_lines/${ line.uid }`,
											{ rate: minor }
										)
									);
								} }
							/>
						</div>
						<div className="w-36 shrink-0">
							<Select
								label={ __( 'Tax', 'cliezoo' ) }
								items={ [
									{
										id: '',
										label: __( 'Invoice taxes', 'cliezoo' ),
									},
									...( rates.data ?? [] ).map( ( one ) => ( {
										id: one.uid,
										label: one.name,
									} ) ),
									// One named since it ended stays shown as itself.
									...( line.tax_rate?.uid &&
									! ( rates.data ?? [] ).some(
										( one ) =>
											one.uid === line.tax_rate?.uid
									)
										? [
												{
													id: line.tax_rate.uid,
													label: String(
														line.tax_rate.label ??
															''
													),
												},
											]
										: [] ),
								] }
								selectedKey={ line.tax_rate?.uid ?? '' }
								isDisabled={ readOnly }
								onSelectionChange={ ( key ) =>
									String( key ) !==
										( line.tax_rate?.uid ?? '' ) &&
									save( () =>
										api.patch(
											`/invoice_lines/${ line.uid }`,
											{ tax_rate: String( key ) || null }
										)
									)
								}
							/>
						</div>
						<p className="w-24 shrink-0 pt-7 text-end text-sm tabular-nums text-muted">
							{ formatMoney( amountOf( line.amount ), currency ) }
						</p>
						{ ! readOnly && (
							<span className="flex shrink-0 gap-1 pt-6">
								<IconButton
									size="sm"
									label={ __(
										'Move this line up',
										'cliezoo'
									) }
									icon={
										<ArrowUp
											size={ 15 }
											aria-hidden="true"
										/>
									}
									isDisabled={ busy || 0 === index }
									onPress={ () => move( index, -1 ) }
								/>
								<IconButton
									size="sm"
									label={ __(
										'Move this line down',
										'cliezoo'
									) }
									icon={
										<ArrowDown
											size={ 15 }
											aria-hidden="true"
										/>
									}
									isDisabled={
										busy || index === lines.length - 1
									}
									onPress={ () => move( index, 1 ) }
								/>
								<IconButton
									size="sm"
									label={ __(
										'Take this line off',
										'cliezoo'
									) }
									icon={
										<Trash2
											size={ 15 }
											aria-hidden="true"
										/>
									}
									isDisabled={ busy }
									onPress={ () => remove( line ) }
								/>
							</span>
						) }
					</li>
				) ) }
			</ul>

			{ busy && <Skeleton className="h-1" /> }

			{ ! readOnly && (
				<div className="flex flex-wrap gap-2">
					<Button
						icon={ <Plus size={ 15 } aria-hidden="true" /> }
						onPress={ () =>
							add( {
								title: __( 'New line', 'cliezoo' ),
								quantity: 1,
								rate: 0,
							} )
						}
					>
						{ __( 'Add a line', 'cliezoo' ) }
					</Button>
					{ /* An item from the catalogue an add-on keeps
					     (Cliezoo Pro's), priced in this invoice's currency. */ }
					<CatalogueFor.Provider
						value={ { type: 'invoices', uid: invoice } }
					>
						<Slot
							name="lines.catalogue"
							variant="chip"
							props={ {
								currency,
								onPick: ( picked: Picked ) => {
									add( {
										product: picked.uid,
										title: picked.name,
										description: included( picked ),
										unit: picked.unit,
										quantity: 1,
										// Where no price has been agreed in
										// this currency the line starts empty
										// rather than at nought: nobody meant
										// to bill nothing.
										rate: picked.price ?? 0,
										...( picked.tax_rate_id
											? { tax_rate: picked.tax_rate_id }
											: {} ),
									} );
									if ( ! picked.agreed ) {
										toast.info(
											__(
												'No price has been agreed in this currency, so the rate is yours to set.',
												'cliezoo'
											)
										);
									}
								},
							} }
						/>
					</CatalogueFor.Provider>
				</div>
			) }
		</section>
	);
}
