/**
 * Recording money that arrived against an invoice.
 *
 * The amount is what the client sent, not what the invoice asked for, and
 * the two are different often enough that the form starts from what is
 * owed and lets it be changed. Anything above what is owed becomes a
 * credit note — said here before it happens, because somebody typing a
 * larger number usually means it.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import {
	api,
	formatMoney,
	inputToMoney,
	moneyToInput,
	type ApiError,
} from '@cliezoo/data';
import {
	Alert,
	Button,
	Checkbox,
	Dialog,
	Select,
	TextField,
	toast,
} from '@cliezoo/ui';

const METHODS = () => [
	{ id: 'bank_transfer', label: __( 'Bank transfer', 'cliezoo' ) },
	{ id: 'gateway', label: __( 'Card, online', 'cliezoo' ) },
	{ id: 'card_offline', label: __( 'Card, in person', 'cliezoo' ) },
	{ id: 'cash', label: __( 'Cash', 'cliezoo' ) },
	{ id: 'cheque', label: __( 'Cheque', 'cliezoo' ) },
	{ id: 'other', label: __( 'Something else', 'cliezoo' ) },
];

/**
 * The dialog.
 *
 * @param root0            Props.
 * @param root0.invoice    The invoice's uid.
 * @param root0.currency   The currency it is in.
 * @param root0.due        What is owed, in minor units.
 * @param root0.isOpen     Whether it is showing.
 * @param root0.onClose    Called when it should close.
 * @param root0.onRecorded Called after money was recorded.
 */
export function RecordPayment( {
	invoice,
	currency,
	due,
	isOpen,
	onClose,
	onRecorded,
}: {
	invoice: string;
	currency: string;
	due: number;
	isOpen: boolean;
	onClose: () => void;
	onRecorded: () => void;
} ) {
	// In the money a person types, not the minor units it is stored in.
	// A box reading 50000 under a line reading '£500.00' is a box somebody
	// types 500 into.
	const [ amount, setAmount ] = useState( moneyToInput( due, currency ) );
	const [ method, setMethod ] = useState( 'bank_transfer' );
	const [ reference, setReference ] = useState( '' );
	const [ fee, setFee ] = useState( '' );
	// On unless somebody says otherwise: a client who paid expects to hear
	// it arrived. Off is for money recorded long after the fact.
	const [ receipt, setReceipt ] = useState( true );
	const [ busy, setBusy ] = useState( false );

	const arriving = inputToMoney( amount, currency );
	const over = Math.max( 0, arriving - due );

	const record = async () => {
		setBusy( true );
		try {
			await api.post( '/payments/record', {
				amount: arriving,
				currency,
				method,
				reference,
				gateway_fee: inputToMoney( fee, currency ),
				allocations: [ { invoice, amount: Math.min( arriving, due ) } ],
				receipt,
			} );
			toast.success(
				over > 0
					? __(
							'Recorded, and the extra is a credit note.',
							'cliezoo'
						)
					: __( 'Recorded.', 'cliezoo' )
			);
			onRecorded();
			onClose();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ ( open: boolean ) => ! open && onClose() }
			title={ __( 'Record a payment', 'cliezoo' ) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isDisabled={ busy || arriving <= 0 }
						onPress={ record }
					>
						{ __( 'Record it', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="flex flex-col gap-3">
				<TextField
					label={ __( 'Amount', 'cliezoo' ) }
					type="number"
					value={ amount }
					onChange={ setAmount }
					description={ sprintf(
						/* translators: %s: an amount of money. */
						__( 'Owed: %s', 'cliezoo' ),
						formatMoney( due, currency )
					) }
				/>
				<Select
					label={ __( 'How it arrived', 'cliezoo' ) }
					selectedKey={ method }
					onSelectionChange={ ( key ) => setMethod( String( key ) ) }
					items={ METHODS() }
				/>
				<TextField
					label={ __( 'Reference', 'cliezoo' ) }
					value={ reference }
					onChange={ setReference }
					description={ __(
						'What it says on the statement.',
						'cliezoo'
					) }
				/>
				<TextField
					label={ __( 'Fee kept by the processor', 'cliezoo' ) }
					type="number"
					value={ fee }
					onChange={ setFee }
					description={ sprintf(
						/* translators: %s: a currency code, e.g. GBP. */
						__(
							'In %s. What the studio actually received is the amount less this.',
							'cliezoo'
						),
						currency
					) }
				/>
				<Checkbox
					isSelected={ receipt }
					onChange={ ( on: boolean ) => setReceipt( on ) }
				>
					{ __( 'Email them a receipt', 'cliezoo' ) }
				</Checkbox>
				{ over > 0 && (
					<Alert tone="info">
						{ sprintf(
							/* translators: %s: an amount of money. */
							__(
								'That is %s more than is owed. The extra becomes a credit note you can put against a later invoice or refund.',
								'cliezoo'
							),
							formatMoney( over, currency )
						) }
					</Alert>
				) }
			</div>
		</Dialog>
	);
}
