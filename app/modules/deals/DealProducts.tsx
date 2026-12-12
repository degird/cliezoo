/**
 * What a deal sells: its products, a discount on the lot, and what they
 * come to.
 *
 * The deal's value is these lines less the discount, worked out by the
 * server — the number on the board is never a figure typed beside the
 * products. And the invoice made from a won deal is these lines, so what
 * was sold is what is billed without anybody typing it again.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { useNavigate } from '@tanstack/react-router';
import { Receipt, Trash2 } from 'lucide-react';
import {
	api,
	formatMoney,
	inputToMoney,
	keys,
	moneyToInput,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Button,
	EmptyState,
	ErrorState,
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

type Money = { amount: number; currency: string } | number | null;

type Line = {
	uid: string;
	title?: string;
	quantity?: number | string;
	rate?: Money;
	amount?: Money;
};

/**
 * An amount whether it came as money or as plain minor units.
 *
 * @param value The value.
 */
function amountOf( value: Money | undefined ): number {
	if ( 'number' === typeof value ) {
		return value;
	}
	return value?.amount ?? 0;
}

/**
 * The tab.
 *
 * @param root0        Props.
 * @param root0.record The deal.
 */
export default function DealProducts( {
	record,
}: {
	record: Record< string, unknown >;
} ) {
	const deal = String( record.uid );
	const currency = String( record.currency ?? '' );
	const queries = useQueryClient();
	const navigate = useNavigate();
	const [ busy, setBusy ] = useState( false );

	const lines = useQuery< Line[] >( {
		queryKey: [ 'deal_lines', deal ],
		queryFn: async () =>
			(
				await api.get< Line[] >( '/deal_lines', {
					sort: 'position',
					limit: 200,
					filter: JSON.stringify( {
						field: 'deal',
						op: 'eq',
						value: deal,
					} ),
				} )
			).data,
	} );

	// A line changes the deal's value too, so both are read again.
	const refresh = async () => {
		await Promise.all( [
			lines.refetch(),
			queries.invalidateQueries( {
				queryKey: keys.one( 'deals', deal ),
			} ),
		] );
	};

	const save = async ( work: () => Promise< unknown > ) => {
		setBusy( true );
		try {
			await work();
			await refresh();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const add = ( fields: Record< string, unknown > ) =>
		save( () =>
			api.post( '/deal_lines', {
				deal,
				position: ( lines.data?.length ?? 0 ) + 1,
				...fields,
			} )
		);

	// Taken off with a way back rather than an "Are you sure?".
	const remove = ( line: Line ) =>
		save( async () => {
			await api.delete( `/deal_lines/${ line.uid }` );
			toast.success( __( 'Taken off the deal.', 'cliezoo' ), {
				// The only way back: it stays until it is used or closed.
				timeout: 0,
				action: {
					label: __( 'Undo', 'cliezoo' ),
					onAction: () =>
						add( {
							title: line.title,
							quantity: line.quantity,
							rate: amountOf( line.rate ),
						} ),
				},
			} );
		} );

	const invoice = () =>
		save( async () => {
			const { data } = await api.post< {
				invoice: { uid: string; number?: string };
			} >( `/deals/${ deal }/invoice` );
			toast.success(
				__( 'The invoice is ready as a draft.', 'cliezoo' )
			);
			navigate( {
				to: '/invoices/$uid',
				params: { uid: data.invoice.uid },
			} );
		} );

	if ( lines.isPending ) {
		return <Skeleton className="m-4 h-48" />;
	}
	if ( lines.error ) {
		return (
			<div className="p-4">
				<ErrorState
					error={ lines.error }
					onRetry={ () => lines.refetch() }
				/>
			</div>
		);
	}

	const rows = lines.data ?? [];
	const discountType = String( record.discount_type ?? '' );
	const discountValue = Number( record.discount_value ?? 0 );

	return (
		<section
			aria-label={ __( 'Products', 'cliezoo' ) }
			className="flex flex-col gap-4 p-4"
		>
			{ ! rows.length ? (
				<EmptyState
					title={ __( 'Nothing on this deal yet', 'cliezoo' ) }
				>
					{ __(
						'Add what the deal sells, from the catalogue or typed. The deal is then worth what they come to, and they are what its invoice bills.',
						'cliezoo'
					) }
				</EmptyState>
			) : (
				<ul className="flex flex-col divide-y divide-line">
					{ rows.map( ( line ) => (
						<li
							key={ line.uid }
							className="flex flex-wrap items-start gap-2 py-2"
						>
							<div className="min-w-0 flex-1">
								<TextField
									label={ __( 'Item', 'cliezoo' ) }
									defaultValue={ String( line.title ?? '' ) }
									onBlur={ ( event: {
										target: HTMLInputElement;
									} ) =>
										event.target.value !== line.title &&
										save( () =>
											api.patch(
												`/deal_lines/${ line.uid }`,
												{ title: event.target.value }
											)
										)
									}
								/>
							</div>
							<div className="w-20">
								<TextField
									label={ __( 'Quantity', 'cliezoo' ) }
									type="number"
									defaultValue={ String(
										line.quantity ?? ''
									) }
									onBlur={ ( event: {
										target: HTMLInputElement;
									} ) =>
										save( () =>
											api.patch(
												`/deal_lines/${ line.uid }`,
												{ quantity: event.target.value }
											)
										)
									}
								/>
							</div>
							<div className="w-28">
								<TextField
									label={ __( 'Rate', 'cliezoo' ) }
									type="number"
									defaultValue={ moneyToInput(
										amountOf( line.rate ),
										currency
									) }
									onBlur={ ( event: {
										target: HTMLInputElement;
									} ) =>
										save( () =>
											api.patch(
												`/deal_lines/${ line.uid }`,
												{
													rate: inputToMoney(
														event.target.value,
														currency
													),
												}
											)
										)
									}
								/>
							</div>
							<p className="w-28 pt-7 text-end text-sm tabular-nums text-muted">
								{ formatMoney(
									amountOf( line.amount ),
									currency
								) }
							</p>
							<span className="pt-6">
								<IconButton
									size="sm"
									label={ sprintf(
										/* translators: %s: what the line sells. */
										__( 'Take %s off the deal', 'cliezoo' ),
										String( line.title ?? '' )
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
						</li>
					) ) }
				</ul>
			) }

			{ busy && <Skeleton className="h-1" /> }

			<div className="flex flex-wrap gap-2">
				{ /* An item from the catalogue an add-on keeps (Cliezoo
				     Pro's), priced in this deal's currency. */ }
				<CatalogueFor.Provider value={ { type: 'deals', uid: deal } }>
					<Slot
						name="lines.catalogue"
						variant="chip"
						props={ {
							currency,
							plus: true,
							onPick: ( picked: Picked ) => {
								add( {
									product: picked.uid,
									title: picked.name,
									description: included( picked ),
									unit: picked.unit,
									quantity: 1,
									rate: picked.price ?? 0,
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
				<Button
					onPress={ () =>
						add( {
							title: __( 'New item', 'cliezoo' ),
							quantity: 1,
							rate: 0,
						} )
					}
				>
					{ __( 'Add a line', 'cliezoo' ) }
				</Button>
			</div>

			{ !! rows.length && (
				<div className="flex flex-col gap-3 rounded-lg border border-line p-4">
					<div className="flex flex-wrap items-end gap-2">
						<div className="w-40">
							<Select
								label={ __( 'Discount on the lot', 'cliezoo' ) }
								selectedKey={ discountType || 'none' }
								onSelectionChange={ ( key: unknown ) =>
									save( () =>
										api.patch( `/deals/${ deal }`, {
											discount_type:
												'none' === key
													? null
													: String( key ),
										} )
									)
								}
								items={ [
									{
										id: 'none',
										label: __( 'None', 'cliezoo' ),
									},
									{
										id: 'percent',
										label: __( 'A percentage', 'cliezoo' ),
									},
									{
										id: 'fixed',
										label: __( 'An amount', 'cliezoo' ),
									},
								] }
							/>
						</div>
						{ '' !== discountType && (
							<div className="w-28">
								<TextField
									label={
										'percent' === discountType
											? __( 'Percent off', 'cliezoo' )
											: __( 'Amount off', 'cliezoo' )
									}
									type="number"
									defaultValue={
										'percent' === discountType
											? String( discountValue )
											: moneyToInput(
													discountValue,
													currency
												)
									}
									onBlur={ ( event: {
										target: HTMLInputElement;
									} ) =>
										save( () =>
											api.patch( `/deals/${ deal }`, {
												discount_value:
													'percent' === discountType
														? Number(
																event.target
																	.value
															)
														: inputToMoney(
																event.target
																	.value,
																currency
															),
											} )
										)
									}
								/>
							</div>
						) }
					</div>
					<dl className="grid grid-cols-[1fr_auto] gap-x-6 gap-y-1 text-sm">
						<dt className="text-muted">
							{ __( 'Total items', 'cliezoo' ) }
						</dt>
						<dd className="text-end tabular-nums">
							{ formatMoney(
								amountOf( record.items_total as Money ),
								currency
							) }
						</dd>
						<dt className="text-muted">
							{ __( 'Total discount', 'cliezoo' ) }
						</dt>
						<dd className="text-end tabular-nums">
							{ formatMoney(
								amountOf( record.discount_total as Money ),
								currency
							) }
						</dd>
						<dt className="font-medium text-fg">
							{ __( 'Total amount', 'cliezoo' ) }
						</dt>
						<dd className="text-end font-medium tabular-nums">
							{ formatMoney(
								amountOf( record.value as Money ),
								currency
							) }
						</dd>
					</dl>
					<div>
						<Button
							icon={ <Receipt size={ 15 } aria-hidden="true" /> }
							isDisabled={ busy || ! record.client }
							onPress={ invoice }
						>
							{ __( 'Invoice these', 'cliezoo' ) }
						</Button>
						{ ! record.client && (
							<p className="mt-1 text-xs text-muted">
								{ __(
									'An invoice is to a client; give the deal one first.',
									'cliezoo'
								) }
							</p>
						) }
					</div>
				</div>
			) }
		</section>
	);
}
