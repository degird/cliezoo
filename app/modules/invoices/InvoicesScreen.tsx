/**
 * Every invoice, and what is owed across them.
 *
 * The number a studio actually wants from this screen is not "how many
 * invoices" but "how much is outstanding and how much of it is late", so
 * that is said at the top rather than left to be added up by eye.
 */
import { Suspense, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Plus, Receipt } from 'lucide-react';
import { api, formatMoney, useQuery } from '@cliezoo/data';
import {
	Button,
	EmptyState,
	Menu,
	MenuItem,
	MenuTrigger,
	Skeleton,
} from '@cliezoo/ui';
import EntityList from '../../packages/app/list/EntityList';
import { Slot } from '../../packages/app/slot';
import { PageHeader } from '../../shell/Page';
import { useCreating } from '../../packages/app/useAskedToCreate';
import { NewInvoice } from './NewInvoice';
import { FromInvoiceTemplate, RecordExternalInvoice } from './InvoiceStarts';

type Row = { uid: string };

type Owed = { currency: string; outstanding: number; late: number };

/**
 * What is owed, per currency, across every invoice the reader may see.
 * Added up from the list's first hundred rows it left the rest out and
 * read the same whatever the list was filtered to (F-0234).
 */
export function useOwed() {
	return useQuery( {
		queryKey: [ 'invoices', 'overview' ],
		queryFn: async () =>
			(
				await api.get< { money: Owed[] } >( '/invoices/overview' )
			).data.money.filter( ( one ) => one.outstanding > 0 ),
	} );
}

export default function InvoicesScreen() {
	const [ adding, setAdding ] = useCreating( true, false );
	const [ other, setOther ] = useState< '' | 'template' | 'external' >( '' );

	const sum = useOwed().data ?? [];

	return (
		<>
			<PageHeader
				title={ __( 'Invoices', 'cliezoo' ) }
				meta={
					sum.length ? (
						<span className="text-sm text-muted">
							{ __( 'Outstanding on all invoices', 'cliezoo' ) }{ ' ' }
							{ sum.map( ( one, at ) => (
								<span key={ one.currency }>
									{ at > 0 && ' · ' }
									<strong className="text-fg">
										{ formatMoney(
											one.outstanding,
											one.currency
										) }
									</strong>
									{ one.late > 0 && (
										<span className="text-danger">
											{ ' ' }
											{ sprintf(
												/* translators: %s: an amount of money. */
												__( '(%s overdue)', 'cliezoo' ),
												formatMoney(
													one.late,
													one.currency
												)
											) }
										</span>
									) }
								</span>
							) ) }
							{ ' · ' }
							{ __( 'of the 100 most recent', 'cliezoo' ) }
						</span>
					) : undefined
				}
				actions={
					<>
						<Slot name="invoices.toolbar" variant="chip" />
						<Slot name="invoice.create-options" variant="chip" />
						<MenuTrigger>
							<Button>{ __( 'Other ways', 'cliezoo' ) }</Button>
							<Menu
								onAction={ ( key: unknown ) =>
									setOther(
										String( key ) as 'template' | 'external'
									)
								}
							>
								<MenuItem id="template">
									{ __( 'From a template…', 'cliezoo' ) }
								</MenuItem>
								<MenuItem id="external">
									{ __( 'One made elsewhere…', 'cliezoo' ) }
								</MenuItem>
							</Menu>
						</MenuTrigger>
						<Button
							variant="primary"
							icon={ <Plus size={ 16 } aria-hidden="true" /> }
							onPress={ () => setAdding( true ) }
						>
							{ __( 'New invoice', 'cliezoo' ) }
						</Button>
					</>
				}
			/>
			<Suspense fallback={ <Skeleton className="m-4 h-64" /> }>
				<EntityList
					entity="invoices"
					label={ __( 'Invoices', 'cliezoo' ) }
					columns={ [
						'number',
						'client',
						'issue_date',
						'due_date',
						'status',
						'total',
						'due_total',
					] }
					rowHref={ ( row: Row ) => `/invoices/${ row.uid }` }
					empty={
						<EmptyState
							icon={ <Receipt size={ 22 } aria-hidden="true" /> }
							title={ __( 'No invoices yet', 'cliezoo' ) }
							actions={
								<Button
									variant="primary"
									onPress={ () => setAdding( true ) }
								>
									{ __( 'Write the first one', 'cliezoo' ) }
								</Button>
							}
						>
							{ __(
								'An invoice is a draft until you finalise it. Drafts can be changed and take no number, so nothing you abandon leaves a gap in the series.',
								'cliezoo'
							) }
						</EmptyState>
					}
				/>
			</Suspense>

			<NewInvoice
				isOpen={ adding }
				onClose={ () => setAdding( false ) }
			/>
			<FromInvoiceTemplate
				isOpen={ 'template' === other }
				onClose={ () => setOther( '' ) }
			/>
			<RecordExternalInvoice
				isOpen={ 'external' === other }
				onClose={ () => setOther( '' ) }
			/>
		</>
	);
}
