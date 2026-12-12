/**
 * Connecting a payment processor: the dialog that takes one processor's
 * keys, and the words that say how it is connected.
 *
 * Its own file because two places connect one — Settings → Payments, and
 * the setup wizard — and the wizard should not carry the whole settings
 * screen to offer one dialog.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { api, type ApiError } from '@cliezoo/data';
import { Button, Dialog, Select, TextField, toast } from '@cliezoo/ui';

export type Processor = {
	id: string;
	label: string;
	description: string;
	takes_keys: boolean;
	charges: boolean;
	credentials: Array< { name: string; label: string; secret?: boolean } >;
	/** Whether a webhook address has to be pasted into the processor. */
	webhook?: boolean;
	/** Which events to choose in the processor's webhook settings. */
	webhook_events?: string;
};

export type Account = {
	uid: string;
	provider: string;
	label?: string;
	mode?: string;
	status?: string;
	account_name?: string;
	/** What the processor pays out in, where it says so. */
	settles_in?: string;
	last_error?: string;
	/** Why it cannot be used as it is, such as keys that cannot be read. */
	problem?: string;
	webhook_url?: string;
};

export type GatewaySetup = { processors: Processor[]; accounts: Account[] };

export const TONE: Record< string, 'neutral' | 'success' | 'danger' > = {
	not_connected: 'neutral',
	connected: 'success',
	needs_attention: 'danger',
};

/**
 * What is known about a connected account, in one line.
 *
 * Only what the processor actually said: PayPal and Razorpay do not tell us
 * what they settle in through the keys a studio pastes, and a guess on a
 * payments screen is worse than a blank.
 *
 * @param account The account, where there is one.
 */
export function connectedAs( account?: Account ): string {
	if ( ! account ) {
		return '';
	}
	const parts: string[] = [];
	if ( account.account_name ) {
		parts.push(
			sprintf(
				/* translators: %s: the name the processor gives the account. */
				__( 'Connected as %s', 'cliezoo' ),
				account.account_name
			)
		);
	}
	if ( account.settles_in ) {
		parts.push(
			sprintf(
				/* translators: %s: a currency code, e.g. USD. */
				__( 'settles in %s', 'cliezoo' ),
				account.settles_in
			)
		);
	}
	parts.push(
		'live' === account.mode
			? __( 'live', 'cliezoo' )
			: __( 'test mode', 'cliezoo' )
	);
	return parts.join( ' · ' );
}

export const SAYS = (): Record< string, string > => ( {
	not_connected: __( 'Not connected', 'cliezoo' ),
	connected: __( 'Connected', 'cliezoo' ),
	needs_attention: __( 'Needs attention', 'cliezoo' ),
} );

/**
 * The dialog for pasting one processor's keys.
 *
 * @param root0             Props.
 * @param root0.processor   Which processor, or null when it is shut.
 * @param root0.account     What is already connected, if anything.
 * @param root0.onClose     Called when it should close.
 * @param root0.onConnected Called after it connected.
 */
export function Connect( {
	processor,
	account,
	onClose,
	onConnected,
}: {
	processor: Processor | null;
	account?: Account;
	onClose: () => void;
	onConnected: () => void;
} ) {
	const [ keys, setKeys ] = useState< Record< string, string > >( {} );
	const [ mode, setMode ] = useState( account?.mode ?? 'test' );
	const [ busy, setBusy ] = useState( false );

	const connect = async () => {
		setBusy( true );
		try {
			await api.post( '/gateways/connect', {
				provider: processor?.id,
				mode,
				credentials: keys,
			} );
			toast.success( __( 'Connected.', 'cliezoo' ) );
			setKeys( {} );
			onConnected();
			onClose();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Dialog
			isOpen={ !! processor }
			onOpenChange={ ( open: boolean ) => ! open && onClose() }
			title={ sprintf(
				/* translators: %s: a payment processor, e.g. Stripe. */
				__( 'Connect %s', 'cliezoo' ),
				processor?.label ?? ''
			) }
			description={ __(
				'The keys are encrypted here and never shown again. Connecting asks the processor once whether the keys work; after that it is contacted only when somebody pays or a payment is refunded.',
				'cliezoo'
			) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isDisabled={ busy }
						onPress={ connect }
					>
						{ __( 'Connect it', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="flex flex-col gap-3">
				<Select
					label={ __( 'Mode', 'cliezoo' ) }
					description={ __(
						'A payment taken in test mode is marked as one, and never recorded as money.',
						'cliezoo'
					) }
					selectedKey={ mode }
					onSelectionChange={ ( key ) => setMode( String( key ) ) }
					items={ [
						{ id: 'test', label: __( 'Test', 'cliezoo' ) },
						{ id: 'live', label: __( 'Live', 'cliezoo' ) },
					] }
				/>
				{ ( processor?.credentials ?? [] ).map( ( field ) => (
					<TextField
						key={ field.name }
						label={ field.label }
						type={ false === field.secret ? 'text' : 'password' }
						autoComplete="off"
						value={ keys[ field.name ] ?? '' }
						description={
							'connected' === account?.status
								? __(
										'Already set. Leave it empty to keep it.',
										'cliezoo'
									)
								: undefined
						}
						onChange={ ( value: string ) =>
							setKeys( ( was ) => ( {
								...was,
								[ field.name ]: value,
							} ) )
						}
					/>
				) ) }
				{ !! account?.webhook_url && false !== processor?.webhook && (
					<TextField
						label={ __(
							'Give the processor this address',
							'cliezoo'
						) }
						description={ [
							__(
								'Where it tells this site what happened. Paste it into the processor’s webhook settings.',
								'cliezoo'
							),
							processor?.webhook_events ?? '',
						]
							.filter( Boolean )
							.join( ' ' ) }
						value={ account.webhook_url }
						isReadOnly
						onChange={ () => undefined }
					/>
				) }
			</div>
		</Dialog>
	);
}
