/**
 * Every payment the studio has received.
 *
 * The gross and the net are both shown, because they are different numbers
 * and only one of them reached the bank. A list that shows the gross alone
 * overstates what the studio has by whatever the gateway kept.
 *
 * A client reads this too, as their own record of what they have paid, so
 * the one thing here that moves money is the studio's alone.
 */
import { Suspense, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Link } from '@tanstack/react-router';
import { Banknote, MoreHorizontal, Paperclip } from 'lucide-react';
import {
	downloadSent,
	getBoot,
	useList,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Alert,
	Badge,
	EmptyState,
	IconButton,
	Menu,
	MenuItem,
	MenuTrigger,
	Skeleton,
	toast,
} from '@cliezoo/ui';
import EntityList, {
	type EntityListProps,
} from '../../packages/app/list/EntityList';
import { PageHeader } from '../../shell/Page';
import { recordPath } from '../../packages/app/registry';
import { Slot } from '../../packages/app/slot';
import { RefundPayment, type Refundable } from './RefundPayment';

type Row = Parameters< NonNullable< EntityListProps[ 'rowMenu' ] > >[ 0 ];

export default function PaymentsScreen() {
	const staff = 'client' !== getBoot().user?.kind;
	const finance =
		!! getBoot().user?.owner ||
		!! getBoot().user?.permissions.toggles.finance_credit_notes;
	const [ refunding, setRefunding ] = useState< Refundable | null >( null );
	const queries = useQueryClient();

	// What clients say they have paid by hand and nobody has looked at yet:
	// each waits on its invoice, and this says where.
	const claimed = useList< {
		uid: string;
		invoice?: { uid?: string; label?: string } | null;
	} >(
		'/payment_attempts',
		{
			sort: '-created_at',
			filter: JSON.stringify( {
				and: [ { field: 'status', op: 'eq', value: 'reported' } ],
			} ),
		},
		{ limit: 20, enabled: staff }
	);
	const waiting = ( claimed.data?.pages ?? [] ).flatMap(
		( page ) => page.data
	);

	/**
	 * What can be done with one row.
	 *
	 * @param row The payment.
	 */
	const menu = ( row: Row ) => {
		const paid =
			( row.amount as { amount: number } | undefined )?.amount ?? 0;
		const back =
			( row.refunded as { amount: number } | undefined )?.amount ?? 0;
		// Nothing left to send back, or not this person's to send; the
		// receipt is anybody's who can see the payment.
		const refundable = staff && finance && paid - back > 0;
		return (
			<MenuTrigger>
				<IconButton
					size="sm"
					label={ __( 'What to do with this', 'cliezoo' ) }
					icon={ <MoreHorizontal size={ 16 } aria-hidden="true" /> }
				/>
				<Menu
					onAction={ ( key: unknown ) => {
						if ( 'refund' === String( key ) ) {
							setRefunding( row as unknown as Refundable );
						}
						if ( 'receipt' === String( key ) ) {
							downloadSent(
								`/payments/${ String( row.uid ) }/receipt`
							).catch( ( error ) =>
								toast.error( ( error as ApiError ).message )
							);
						}
					} }
				>
					<MenuItem id="receipt">
						{ __( 'Download receipt', 'cliezoo' ) }
					</MenuItem>
					{ refundable && (
						<MenuItem id="refund">
							{ __( 'Send it back', 'cliezoo' ) }
						</MenuItem>
					) }
				</Menu>
			</MenuTrigger>
		);
	};

	return (
		<>
			<PageHeader
				title={ __( 'Payments', 'cliezoo' ) }
				actions={
					staff ? (
						// Matching a bank statement to the invoices it pays
						// (Cliezoo Pro's), told how to refresh the list after.
						<Slot
							name="payments.toolbar"
							variant="chip"
							props={ {
								onRecorded: () => {
									queries.invalidateQueries( {
										queryKey: [ 'payments' ],
									} );
									queries.invalidateQueries( {
										queryKey: [ 'invoices' ],
									} );
								},
							} }
						/>
					) : undefined
				}
			/>
			{ !! waiting.length && (
				<div className="px-4 pt-4">
					<Alert
						tone="warning"
						title={ sprintf(
							/* translators: %d: how many payments clients have reported. */
							_n(
								'%d payment a client reported is waiting for you',
								'%d payments clients reported are waiting for you',
								waiting.length,
								'cliezoo'
							),
							waiting.length
						) }
					>
						<span className="flex flex-wrap gap-x-3 gap-y-1">
							{ waiting.map( ( one ) =>
								one.invoice?.uid ? (
									<Link
										key={ one.uid }
										to={ recordPath(
											'invoices',
											one.invoice.uid
										) }
										className="text-accent-fg hover:underline"
									>
										{ one.invoice.label }
									</Link>
								) : null
							) }
						</span>
					</Alert>
				</div>
			) }
			<Suspense fallback={ <Skeleton className="m-4 h-64" /> }>
				<EntityList
					entity="payments"
					label={ __( 'Payments', 'cliezoo' ) }
					columns={ [
						'number',
						'client',
						'paid_on',
						'amount',
						'method',
						'reference',
						'net',
						'refunded',
					] }
					// How it came by name, with a test marked as one; and the
					// processor's own id where there is one, which is what a
					// studio searches the processor's screens for.
					render={ {
						method: ( row ) => (
							<span className="inline-flex items-center gap-1.5">
								<span>
									{ String(
										row.method_label ?? row.method ?? ''
									) }
								</span>
								{ !! row.is_test && (
									<Badge tone="warning">
										{ __( 'Test', 'cliezoo' ) }
									</Badge>
								) }
								{ !! row.receipt_file && (
									<Paperclip
										size={ 12 }
										className="text-muted"
										aria-label={ __(
											'Proof of payment kept',
											'cliezoo'
										) }
									/>
								) }
							</span>
						),
						reference: ( row ) => (
							<span className="truncate font-mono text-xs">
								{ String(
									row.their_ref || row.reference || '—'
								) }
							</span>
						),
					} }
					rowMenu={ menu }
					empty={
						<EmptyState
							icon={ <Banknote size={ 22 } aria-hidden="true" /> }
							title={ __( 'No payments yet', 'cliezoo' ) }
						>
							{ __(
								'Money is recorded against the invoice it settles, and one payment can settle several. It shows up here once it has.',
								'cliezoo'
							) }
						</EmptyState>
					}
				/>
			</Suspense>

			{ /* Only while it is open, so the amount starts from what is
			     left of this payment rather than the last one's. */ }
			{ !! refunding && (
				<RefundPayment
					payment={ refunding }
					onClose={ () => setRefunding( null ) }
					onRefunded={ () => {
						queries.invalidateQueries( {
							queryKey: [ 'payments' ],
						} );
						queries.invalidateQueries( {
							queryKey: [ 'invoices' ],
						} );
					} }
				/>
			) }
		</>
	);
}
