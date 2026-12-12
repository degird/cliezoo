/**
 * The discounts, the taxes and the shipping on an invoice.
 *
 * All three have been in the arithmetic and in the API since M2-02, and on
 * no screen at all: a studio could not take 10% off a bill without calling
 * the REST route by hand. They are together here because they are the same
 * kind of thing — a line that is not a line — and because a studio adding a
 * discount usually wants to see what tax it lands on.
 *
 * Several of each, in order, because one discount and one tax is a
 * simplification neither competitor gets away with: a retainer credit and a
 * goodwill reduction are two discounts, and VAT plus a city tax are two
 * taxes that may or may not compound.
 */
import { useEffect, useId, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Plus, Trash2 } from 'lucide-react';
import {
	api,
	formatMoney,
	inputToMoney,
	moneyToInput,
	useList,
	type ApiError,
} from '@cliezoo/data';
import {
	Button,
	Checkbox,
	ErrorState,
	IconButton,
	RowHint,
	Select,
	Skeleton,
	TextField,
	toast,
} from '@cliezoo/ui';

type Discount = {
	uid: string;
	name?: string;
	type?: string;
	value?: number | string;
};

type Tax = {
	uid: string;
	name?: string;
	rate?: number | string;
	amount?: { amount: number; currency: string } | number;
	compound?: boolean;
	inclusive?: boolean;
};

/**
 * A number out of a field that may hold a string.
 *
 * @param value What is in it.
 */
function num( value: unknown ): number {
	return 'number' === typeof value ? value : Number( value ?? 0 ) || 0;
}

/**
 * A fixed tax's amount in minor units, whether it came as money or not.
 *
 * @param value The tax's amount.
 */
export function taxAmount( value: Tax[ 'amount' ] ): number {
	return 'number' === typeof value ? value : ( value?.amount ?? 0 );
}

/**
 * A field that holds what is being typed and saves when it is left.
 *
 * Saving on every keystroke is a write per character: chatty, racy, and it
 * fights somebody halfway through typing "12.5" by rounding what they have
 * so far and sending it.
 *
 * @param root0             Props.
 * @param root0.label       What it is.
 * @param root0.value       What it holds now.
 * @param root0.onCommit    Called with the finished value.
 * @param root0.type        Input type.
 * @param root0.className   Width.
 * @param root0.description Anything under it.
 */
function Held( {
	label,
	value,
	onCommit,
	type,
	className,
	description,
}: {
	label: string;
	value: string;
	onCommit: ( next: string ) => void;
	type?: string;
	className?: string;
	description?: string;
} ) {
	const [ typed, setTyped ] = useState( value );
	const [ touched, setTouched ] = useState( false );
	// Follows the record while nobody is typing into it.
	useEffect( () => {
		if ( ! touched ) {
			setTyped( value );
		}
	}, [ value, touched ] );
	return (
		<TextField
			label={ label }
			type={ type }
			className={ className }
			description={ description }
			value={ typed }
			onChange={ ( next: string ) => {
				setTouched( true );
				setTyped( next );
			} }
			onBlur={ () => {
				setTouched( false );
				if ( typed !== value ) {
					onCommit( typed );
				}
			} }
		/>
	);
}

/**
 * The panel.
 *
 * @param root0          Props.
 * @param root0.invoice  The invoice's uid.
 * @param root0.currency What it is in.
 * @param root0.shipping What shipping is set to, in minor units.
 * @param root0.readOnly Whether it has been finalised.
 * @param root0.onChange Called after anything is saved.
 */
export function InvoiceExtras( {
	invoice,
	currency,
	shipping,
	readOnly,
	onChange,
}: {
	invoice: string;
	currency: string;
	shipping: number;
	readOnly: boolean;
	onChange: () => void;
} ) {
	const filter = JSON.stringify( {
		and: [ { field: 'invoice_id', op: 'eq', value: invoice } ],
	} );

	const discounts = useList< Discount >(
		'/invoice_discounts',
		{ sort: 'position', filter },
		{ limit: 50 }
	);
	const taxes = useList< Tax >(
		'/invoice_taxes',
		{ sort: 'position', filter },
		{ limit: 50 }
	);

	const [ busy, setBusy ] = useState( false );
	// A tax charged as an amount rather than a rate (F-0223, D-0046): the
	// server took one and the screen offered only a rate. Chosen here
	// before an amount is typed, then read from the amount.
	const [ fixedTaxes, setFixedTaxes ] = useState< Record< string, boolean > >(
		{}
	);
	const shippingHintId = useId();
	const [ freight, setFreight ] = useState(
		moneyToInput( shipping, currency )
	);

	const rows = < T, >( list: { data?: { pages: Array< { data: T[] } > } } ) =>
		( list.data?.pages ?? [] ).flatMap( ( page ) => page.data );

	/**
	 * Does something, then asks the server what the invoice says now.
	 *
	 * @param work What to do.
	 */
	const save = async ( work: () => Promise< unknown > ) => {
		setBusy( true );
		try {
			await work();
			discounts.refetch();
			taxes.refetch();
			onChange();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	if ( readOnly ) {
		// A finalised invoice says what it says. The figures are on the
		// preview beside this, so an empty panel here would be a puzzle.
		return null;
	}

	return (
		<section
			aria-label={ __( 'Discounts, taxes and shipping', 'cliezoo' ) }
			className="rounded-lg border border-line bg-raised"
		>
			<header className="border-b border-line px-4 py-3">
				<h3 className="text-sm font-semibold text-fg">
					{ __( 'Discounts, taxes and shipping', 'cliezoo' ) }
				</h3>
			</header>

			<div className="flex flex-col gap-4 p-4">
				{ /* Discounts ------------------------------------------- */ }
				<div className="flex flex-col gap-2">
					<div className="flex items-center justify-between">
						<h4 className="text-xs font-semibold uppercase tracking-wide text-muted">
							{ __( 'Discounts', 'cliezoo' ) }
						</h4>
						<Button
							size="sm"
							variant="ghost"
							icon={ <Plus size={ 14 } aria-hidden="true" /> }
							isDisabled={ busy }
							onPress={ () =>
								save( () =>
									api.post( '/invoice_discounts', {
										invoice,
										name: __( 'Discount', 'cliezoo' ),
										type: 'percent',
										value: 0,
									} )
								)
							}
						>
							{ __( 'Add a discount', 'cliezoo' ) }
						</Button>
					</div>

					{ discounts.isPending && <Skeleton className="h-10" /> }
					{ discounts.isError && (
						<ErrorState
							error={ discounts.error }
							onRetry={ () => discounts.refetch() }
						/>
					) }
					{ ! discounts.isPending &&
						! discounts.isError &&
						! rows( discounts ).length && (
							<p className="text-sm text-muted">
								{ __(
									'Nothing off this one. A discount never takes a total below nothing.',
									'cliezoo'
								) }
							</p>
						) }

					{ rows< Discount >( discounts ).map( ( row ) => (
						<div
							key={ row.uid }
							className="flex flex-wrap items-end gap-2"
						>
							<Held
								label={ __( 'What it is', 'cliezoo' ) }
								className="min-w-40 flex-1"
								value={ String( row.name ?? '' ) }
								onCommit={ ( next: string ) =>
									save( () =>
										api.patch(
											`/invoice_discounts/${ row.uid }`,
											{ name: next }
										)
									)
								}
							/>
							<Select
								label={ __( 'Type', 'cliezoo' ) }
								selectedKey={ String( row.type ?? 'percent' ) }
								onSelectionChange={ ( key ) =>
									save( () =>
										api.patch(
											`/invoice_discounts/${ row.uid }`,
											{ type: String( key ) }
										)
									)
								}
								items={ [
									{
										id: 'percent',
										label: __( 'Per cent', 'cliezoo' ),
									},
									{
										id: 'fixed',
										label: __( 'An amount', 'cliezoo' ),
									},
								] }
							/>
							{ /* Named for what it is rather than "Per cent":
							     the tax below has a percentage too, and two
							     fields with one name are two things a screen
							     reader cannot tell apart. */ }
							<Held
								label={
									'fixed' === row.type
										? sprintf(
												/* translators: %s: a currency code. */
												__( 'Off (%s)', 'cliezoo' ),
												currency
											)
										: __( 'Off (%)', 'cliezoo' )
								}
								type="number"
								className="w-28"
								// An amount off is typed as money and kept in minor
								// units: sent as typed, "50" meant to be £50 took
								// 50p off (F-0223).
								value={
									'fixed' === row.type
										? moneyToInput(
												num( row.value ),
												currency
											)
										: String( num( row.value ) )
								}
								onCommit={ ( next: string ) =>
									save( () =>
										api.patch(
											`/invoice_discounts/${ row.uid }`,
											{
												value:
													'fixed' === row.type
														? inputToMoney(
																next,
																currency
															)
														: Number( next ) || 0,
											}
										)
									)
								}
							/>
							<span className="pb-1">
								<IconButton
									size="sm"
									label={ __( 'Take this off', 'cliezoo' ) }
									icon={
										<Trash2
											size={ 15 }
											aria-hidden="true"
										/>
									}
									isDisabled={ busy }
									onPress={ () =>
										save( () =>
											api.delete(
												`/invoice_discounts/${ row.uid }`
											)
										)
									}
								/>
							</span>
						</div>
					) ) }
				</div>

				{ /* Taxes ------------------------------------------------ */ }
				<div className="flex flex-col gap-2 border-t border-line pt-4">
					<div className="flex items-center justify-between">
						<h4 className="text-xs font-semibold uppercase tracking-wide text-muted">
							{ __( 'Taxes', 'cliezoo' ) }
						</h4>
						<Button
							size="sm"
							variant="ghost"
							icon={ <Plus size={ 14 } aria-hidden="true" /> }
							isDisabled={ busy }
							onPress={ () =>
								save( () =>
									api.post( '/invoice_taxes', {
										invoice,
										name: __( 'Tax', 'cliezoo' ),
										rate: 0,
										currency,
									} )
								)
							}
						>
							{ __( 'Add a tax', 'cliezoo' ) }
						</Button>
					</div>

					{ taxes.isPending && <Skeleton className="h-10" /> }
					{ taxes.isError && (
						<ErrorState
							error={ taxes.error }
							onRetry={ () => taxes.refetch() }
						/>
					) }
					{ ! taxes.isPending &&
						! taxes.isError &&
						! rows( taxes ).length && (
							<p className="text-sm text-muted">
								{ __( 'No tax on this one.', 'cliezoo' ) }
							</p>
						) }

					{ rows< Tax >( taxes ).map( ( row ) => (
						<div
							key={ row.uid }
							className="flex flex-wrap items-end gap-2"
						>
							<Held
								label={ __( 'What it is', 'cliezoo' ) }
								className="min-w-40 flex-1"
								value={ String( row.name ?? '' ) }
								onCommit={ ( next: string ) =>
									save( () =>
										api.patch(
											`/invoice_taxes/${ row.uid }`,
											{ name: next }
										)
									)
								}
							/>
							<Select
								label={ __( 'Charged as', 'cliezoo' ) }
								className="w-36"
								selectedKey={
									( fixedTaxes[ row.uid ] ??
									taxAmount( row.amount ) > 0 )
										? 'fixed'
										: 'rate'
								}
								onSelectionChange={ ( key ) => {
									const fixed = 'fixed' === String( key );
									setFixedTaxes( ( was ) => ( {
										...was,
										[ row.uid ]: fixed,
									} ) );
									// Back to a rate, the amount goes: an
									// amount left behind would still win.
									if (
										! fixed &&
										taxAmount( row.amount ) > 0
									) {
										save( () =>
											api.patch(
												`/invoice_taxes/${ row.uid }`,
												{ amount: null }
											)
										);
									}
								} }
								items={ [
									{
										id: 'rate',
										label: __( 'A rate', 'cliezoo' ),
									},
									{
										id: 'fixed',
										label: __( 'An amount', 'cliezoo' ),
									},
								] }
							/>
							{ ( fixedTaxes[ row.uid ] ??
							taxAmount( row.amount ) > 0 ) ? (
								<Held
									label={ sprintf(
										/* translators: %s: a currency code. */
										__( 'Tax (%s)', 'cliezoo' ),
										currency
									) }
									type="number"
									className="w-28"
									value={ moneyToInput(
										taxAmount( row.amount ),
										currency
									) }
									onCommit={ ( next: string ) =>
										save( () =>
											api.patch(
												`/invoice_taxes/${ row.uid }`,
												{
													amount: inputToMoney(
														next,
														currency
													),
													currency,
												}
											)
										)
									}
								/>
							) : (
								<Held
									label={ __( 'Rate (%)', 'cliezoo' ) }
									type="number"
									className="w-24"
									value={ String( num( row.rate ) ) }
									onCommit={ ( next: string ) =>
										save( () =>
											api.patch(
												`/invoice_taxes/${ row.uid }`,
												{ rate: Number( next ) || 0 }
											)
										)
									}
								/>
							) }
							<span className="flex flex-wrap items-center gap-3 pb-2">
								{ /* Compound is whether it is charged on
								     top of the tax above it, which is a
								     real thing in several countries and a
								     silent error in both competitors. */ }
								<Checkbox
									isSelected={ !! row.compound }
									onChange={ ( on: boolean ) =>
										save( () =>
											api.patch(
												`/invoice_taxes/${ row.uid }`,
												{ compound: on }
											)
										)
									}
								>
									{ __(
										'On top of the one above',
										'cliezoo'
									) }
								</Checkbox>
								<Checkbox
									isSelected={ !! row.inclusive }
									onChange={ ( on: boolean ) =>
										save( () =>
											api.patch(
												`/invoice_taxes/${ row.uid }`,
												{ inclusive: on }
											)
										)
									}
								>
									{ __( 'Already in the price', 'cliezoo' ) }
								</Checkbox>
								<IconButton
									size="sm"
									label={ __( 'Take this off', 'cliezoo' ) }
									icon={
										<Trash2
											size={ 15 }
											aria-hidden="true"
										/>
									}
									isDisabled={ busy }
									onPress={ () =>
										save( () =>
											api.delete(
												`/invoice_taxes/${ row.uid }`
											)
										)
									}
								/>
							</span>
						</div>
					) ) }
				</div>

				{ /* Shipping --------------------------------------------- */ }
				<div className="flex flex-wrap items-end gap-2 border-t border-line pt-4">
					<TextField
						label={ __( 'Shipping', 'cliezoo' ) }
						type="number"
						className="w-40"
						value={ freight }
						onChange={ setFreight }
						aria-describedby={ shippingHintId }
					/>
					<span className="pb-1">
						<Button
							size="sm"
							variant="secondary"
							isDisabled={ busy }
							onPress={ () =>
								save( () =>
									api.patch( `/invoices/${ invoice }`, {
										shipping: inputToMoney(
											freight,
											currency
										),
									} )
								)
							}
						>
							{ __( 'Save', 'cliezoo' ) }
						</Button>
					</span>
					{ shipping > 0 && (
						<span className="pb-3 text-xs text-muted">
							{ sprintf(
								/* translators: %s: an amount of money. */
								__( 'Now %s.', 'cliezoo' ),
								formatMoney( shipping, currency )
							) }
						</span>
					) }
				</div>
				<RowHint id={ shippingHintId }>
					{ sprintf(
						/* translators: %s: a currency code. */
						__( 'In %s.', 'cliezoo' ),
						currency
					) }
				</RowHint>
			</div>
		</section>
	);
}
