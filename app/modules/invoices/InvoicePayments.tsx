/**
 * What has been paid against one invoice.
 *
 * The invoice's own total is worked out from this list rather than typed
 * on it, so showing the list is showing the reason the invoice says what
 * it says. A row taken off here is money taken back off, and the invoice
 * is owed again — which is why it asks first.
 *
 * A client's "I have paid" waits here with what they sent as proof, which
 * opens in the file viewer the rest of the workspace uses, and stays with
 * the payment once the studio agrees the money arrived.
 */
import { lazy, Suspense, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Paperclip, Trash2 } from 'lucide-react';
import {
	api,
	formatDate,
	formatMoney,
	useList,
	type ApiError,
} from '@cliezoo/data';
import {
	Alert,
	Badge,
	Button,
	ConfirmDialog,
	EmptyState,
	ErrorState,
	IconButton,
	Skeleton,
	toast,
} from '@cliezoo/ui';
import { RecordPayment } from './RecordPayment';

// Opened when somebody asks to see a proof, not with every invoice.
const FileViewer = lazy(
	() => import( /* webpackChunkName: "viewer" */ '../files/FileViewer' )
);

type Reported = {
	uid: string;
	reference?: string;
	/** The way they say they paid, as the pay page named it. */
	message?: string;
	amount?: { amount: number; currency: string } | null;
	created_at?: string | null;
	/** The picture or PDF they sent with it. */
	receipt_file?: { uid?: string; label?: string } | null;
};

type Allocation = {
	uid: string;
	amount?: { amount: number; currency: string } | null;
	payment?: { uid?: string; label?: string; number?: string | null } | null;
	created_at?: string | null;
	/** How the payment came, in words (PaymentsModule::how). */
	how?: string;
	/** The processor's own id for it. */
	their?: string;
	/** Taken through a test connection. */
	test?: boolean;
	/** The client's proof, kept with the payment. */
	proof?: string;
};

/**
 * The panel.
 *
 * @param root0          Props.
 * @param root0.invoice  The invoice's uid.
 * @param root0.currency The currency it is in.
 * @param root0.due      What is still owed, in minor units.
 * @param root0.canPay   Whether money can be recorded against it yet.
 * @param root0.onChange Called after anything moved.
 */
export function InvoicePayments( {
	invoice,
	currency,
	due,
	canPay,
	onChange,
}: {
	invoice: string;
	currency: string;
	due: number;
	canPay: boolean;
	onChange: () => void;
} ) {
	const [ recording, setRecording ] = useState( false );
	const [ removing, setRemoving ] = useState< Allocation | null >( null );
	const [ viewing, setViewing ] = useState< string | null >( null );

	const paid = useList< Allocation >(
		'/payment_allocations',
		{
			sort: 'id',
			filter: JSON.stringify( {
				and: [ { field: 'invoice_id', op: 'eq', value: invoice } ],
			} ),
		},
		{ limit: 100 }
	);
	const rows = ( paid.data?.pages ?? [] ).flatMap( ( page ) => page.data );

	// What a client said they had paid by hand. Only the studio can look at
	// its own bank, so this waits here until somebody agrees with it.
	const claimed = useList< Reported >(
		'/payment_attempts',
		{
			sort: '-created_at',
			filter: JSON.stringify( {
				and: [
					{ field: 'invoice_id', op: 'eq', value: invoice },
					{ field: 'status', op: 'eq', value: 'reported' },
				],
			} ),
		},
		{ limit: 20 }
	);
	const said = ( claimed.data?.pages ?? [] ).flatMap( ( page ) => page.data );

	const refresh = () => {
		paid.refetch();
		claimed.refetch();
		onChange();
	};

	const agree = async ( row: Reported ) => {
		try {
			await api.post( `/payment_attempts/${ row.uid }/confirm` );
			toast.success( __( 'Recorded.', 'cliezoo' ) );
			refresh();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const decline = async ( row: Reported ) => {
		try {
			await api.post( `/payment_attempts/${ row.uid }/decline` );
			toast.success( __( 'Marked as not received.', 'cliezoo' ) );
			refresh();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const remove = async ( row: Allocation ) => {
		try {
			await api.delete( `/payment_allocations/${ row.uid }` );
			toast.success( __( 'Taken off.', 'cliezoo' ) );
			refresh();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	return (
		<section
			aria-label={ __( 'What has been paid', 'cliezoo' ) }
			className="rounded-lg border border-line bg-raised"
		>
			<header className="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3">
				{ /* "Payments" rather than "Paid": this panel lists what
				   arrived, and the invoice's own status badge a few lines
				   above already says Paid. Two of the same word on one screen
				   meaning two different things is one too many. */ }
				<h3 className="text-sm font-semibold">
					{ __( 'Payments', 'cliezoo' ) }
				</h3>
				<span className="text-xs text-muted">
					{ sprintf(
						/* translators: %s: an amount of money. */
						__( '%s still owing', 'cliezoo' ),
						formatMoney( due, currency )
					) }
				</span>
				{ canPay && due > 0 && (
					<Button
						className="ms-auto"
						variant="secondary"
						onPress={ () => setRecording( true ) }
					>
						{ __( 'Record a payment', 'cliezoo' ) }
					</Button>
				) }
			</header>

			{ said.map( ( one ) => (
				<div key={ one.uid } className="p-3">
					<Alert
						tone="info"
						title={ __(
							'The client says they have paid',
							'cliezoo'
						) }
						actions={
							<>
								{ !! one.receipt_file?.uid && (
									<Button
										size="sm"
										variant="ghost"
										onPress={ () =>
											setViewing(
												one.receipt_file?.uid ?? null
											)
										}
									>
										{ __( 'See their proof', 'cliezoo' ) }
									</Button>
								) }
								<Button
									size="sm"
									variant="ghost"
									onPress={ () => decline( one ) }
								>
									{ __( 'Not received', 'cliezoo' ) }
								</Button>
								<Button
									size="sm"
									variant="primary"
									onPress={ () => agree( one ) }
								>
									{ __( 'Record it', 'cliezoo' ) }
								</Button>
							</>
						}
					>
						{ [
							one.amount
								? formatMoney(
										one.amount.amount,
										one.amount.currency || currency
									)
								: '',
							one.message,
							one.reference
								? sprintf(
										/* translators: %s: what the client says their payment says. */
										__( 'Reference: %s', 'cliezoo' ),
										one.reference
									)
								: '',
							one.created_at ? formatDate( one.created_at ) : '',
							one.receipt_file?.label
								? sprintf(
										/* translators: %s: a file name. */
										__( 'Proof: %s', 'cliezoo' ),
										one.receipt_file.label
									)
								: '',
						]
							.filter( Boolean )
							.join( ' · ' ) }
					</Alert>
				</div>
			) ) }

			{ paid.isPending && <Skeleton className="m-4 h-16" /> }
			{ paid.isError && (
				<ErrorState
					error={ paid.error }
					onRetry={ () => paid.refetch() }
				/>
			) }

			{ ! paid.isPending && ! paid.isError && ! rows.length && (
				<EmptyState
					title={ __( 'Nothing has arrived yet', 'cliezoo' ) }
				>
					{ canPay
						? __(
								'When the client pays, record it here and the invoice settles itself.',
								'cliezoo'
							)
						: __(
								'An invoice can be paid once it has been finalised.',
								'cliezoo'
							) }
				</EmptyState>
			) }

			{ !! rows.length && (
				// A table, the way the invoice's own lines are drawn: each payment
				// reads across, and every row says the same things in the same
				// place. Narrow, it scrolls rather than wraps into a muddle.
				<div
					role="region"
					aria-label={ __(
						'Payments against this invoice',
						'cliezoo'
					) }
					tabIndex={ 0 }
					className="overflow-x-auto focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
				>
					<table className="w-full border-collapse text-sm">
						<caption className="sr-only">
							{ __( 'Payments against this invoice', 'cliezoo' ) }
						</caption>
						<thead>
							<tr className="border-b border-line text-xs text-muted">
								<th
									scope="col"
									className="whitespace-nowrap px-3 py-2 font-medium text-start"
								>
									{ __( 'Number', 'cliezoo' ) }
								</th>
								<th
									scope="col"
									className="whitespace-nowrap px-3 py-2 font-medium text-start"
								>
									{ __( 'Date', 'cliezoo' ) }
								</th>
								<th
									scope="col"
									className="whitespace-nowrap px-3 py-2 font-medium text-start"
								>
									{ __( 'How', 'cliezoo' ) }
								</th>
								<th
									scope="col"
									className="whitespace-nowrap px-3 py-2 font-medium text-start"
								>
									{ __( 'Processor ID', 'cliezoo' ) }
								</th>
								<th
									scope="col"
									className="whitespace-nowrap px-3 py-2 font-medium text-end"
								>
									{ __( 'Amount', 'cliezoo' ) }
								</th>
								<th scope="col" className="w-px px-2 py-2">
									<span className="sr-only">
										{ __( 'What to do', 'cliezoo' ) }
									</span>
								</th>
							</tr>
						</thead>
						<tbody className="divide-y divide-line">
							{ rows.map( ( row ) => (
								<tr key={ row.uid }>
									<td className="whitespace-nowrap px-3 py-2 font-medium">
										{ row.payment?.number ||
											row.payment?.label ||
											__( 'Payment', 'cliezoo' ) }
									</td>
									<td className="whitespace-nowrap px-3 py-2 text-muted">
										{ row.created_at
											? formatDate( row.created_at )
											: '—' }
									</td>
									<td className="px-3 py-2">
										<span className="inline-flex items-center gap-1.5 whitespace-nowrap">
											{ row.how || '—' }
											{ row.test && (
												<Badge tone="warning">
													{ __( 'Test', 'cliezoo' ) }
												</Badge>
											) }
											{ !! row.proof && (
												<Button
													size="sm"
													variant="ghost"
													onPress={ () =>
														setViewing(
															row.proof ?? null
														)
													}
												>
													<Paperclip
														size={ 14 }
														aria-hidden="true"
													/>
													{ __( 'Proof', 'cliezoo' ) }
												</Button>
											) }
										</span>
									</td>
									<td className="max-w-[12rem] truncate px-3 py-2 font-mono text-xs text-muted">
										{ row.their || '—' }
									</td>
									<td className="whitespace-nowrap px-3 py-2 text-end font-medium tabular-nums">
										{ formatMoney(
											row.amount?.amount ?? 0,
											row.amount?.currency || currency
										) }
									</td>
									<td className="px-2 py-2">
										<IconButton
											label={ __(
												'Take this off',
												'cliezoo'
											) }
											icon={
												<Trash2
													size={ 14 }
													aria-hidden="true"
												/>
											}
											size="sm"
											onPress={ () => setRemoving( row ) }
										/>
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			) }

			{ /* Only while it is open, so it starts from what is owed now
			   rather than from what was owed when this screen first drew.
			   Kept mounted, its amount box still held the last payment's
			   figure — and pressing Record again booked money that never
			   arrived. */ }
			{ recording && (
				<RecordPayment
					invoice={ invoice }
					currency={ currency }
					due={ due }
					isOpen={ recording }
					onClose={ () => setRecording( false ) }
					onRecorded={ refresh }
				/>
			) }

			{ !! viewing && (
				<Suspense fallback={ null }>
					<FileViewer
						uid={ viewing }
						onClose={ () => setViewing( null ) }
						onChanged={ refresh }
					/>
				</Suspense>
			) }

			<ConfirmDialog
				isOpen={ !! removing }
				onOpenChange={ ( open: boolean ) =>
					! open && setRemoving( null )
				}
				title={ __( 'Take this payment off?', 'cliezoo' ) }
				description={ __(
					'The invoice will be owed this much again. The payment itself is kept, so it can be put somewhere else.',
					'cliezoo'
				) }
				confirmLabel={ __( 'Take it off', 'cliezoo' ) }
				onConfirm={ () => {
					if ( removing ) {
						remove( removing );
					}
					setRemoving( null );
				} }
			/>
		</section>
	);
}
