/**
 * Sending a payment back.
 *
 * Two different things wear the word "refund", and the dialog says which
 * one is about to happen: a card payment goes back down the wire it came
 * up, and a bank transfer is sent back by making another transfer, which
 * this can only write down.
 *
 * Either way the invoices it settled are owed again, which is the
 * consequence somebody has to see before they press the button rather than
 * discover afterwards.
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
import { Alert, Button, Dialog, TextField, toast } from '@cliezoo/ui';

export interface Refundable {
	uid: string;
	number?: string;
	method?: string;
	amount?: { amount: number; currency: string };
	refunded?: { amount: number; currency: string };
}

/**
 * The dialog.
 *
 * @param root0            Props.
 * @param root0.payment    The payment, or null.
 * @param root0.onClose    Called when it should close.
 * @param root0.onRefunded Called after money went back.
 */
export function RefundPayment( {
	payment,
	onClose,
	onRefunded,
}: {
	payment: Refundable | null;
	onClose: () => void;
	onRefunded: () => void;
} ) {
	const currency = payment?.amount?.currency ?? '';
	const paid = payment?.amount?.amount ?? 0;
	const back = payment?.refunded?.amount ?? 0;
	const left = Math.max( 0, paid - back );

	const [ amount, setAmount ] = useState( moneyToInput( left, currency ) );
	const [ why, setWhy ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const send = async () => {
		if ( ! payment ) {
			return;
		}
		setBusy( true );
		try {
			const { data } = await api.post< {
				refunded: number;
				through: string;
				owing: string[];
			} >( `/payments/${ payment.uid }/refund`, {
				amount: inputToMoney( amount, currency ),
				why,
			} );
			toast.success(
				data.owing.length
					? sprintf(
							/* translators: 1: an amount of money. 2: invoice numbers, comma separated. */
							__(
								'%1$s sent back. %2$s is owed again.',
								'cliezoo'
							),
							formatMoney( data.refunded, currency ),
							data.owing.join( ', ' )
						)
					: sprintf(
							/* translators: %s: an amount of money. */
							__( '%s sent back.', 'cliezoo' ),
							formatMoney( data.refunded, currency )
						)
			);
			onRefunded();
			onClose();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Dialog
			isOpen={ !! payment }
			onOpenChange={ ( open: boolean ) => ! open && onClose() }
			title={ __( 'Send this payment back', 'cliezoo' ) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isDisabled={
							busy || inputToMoney( amount, currency ) <= 0
						}
						onPress={ send }
					>
						{ __( 'Send it back', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="flex flex-col gap-3">
				<TextField
					label={ __( 'How much', 'cliezoo' ) }
					type="number"
					value={ amount }
					onChange={ setAmount }
					description={ sprintf(
						/* translators: %s: an amount of money. */
						__( 'Arrived: %s', 'cliezoo' ),
						formatMoney( left, currency )
					) }
				/>
				<TextField
					label={ __( 'Why', 'cliezoo' ) }
					value={ why }
					onChange={ setWhy }
					description={ __(
						'Kept on the payment, and sent to the processor where it takes one.',
						'cliezoo'
					) }
				/>
				<Alert tone="warning">
					{ 'gateway' === payment?.method
						? __(
								'This goes back through the processor it came through. The invoices it settled will be owed again.',
								'cliezoo'
							)
						: __(
								'This was not taken by a processor, so nothing is sent anywhere: send the money back yourself, and this writes down that you did. The invoices it settled will be owed again.',
								'cliezoo'
							) }
				</Alert>
			</div>
		</Dialog>
	);
}
