/**
 * The setup wizard's payment step: how this studio's clients will pay.
 *
 * Both halves of Settings → Payments, cut down to the first time: connect a
 * processor with your own keys, or write down a way to be paid by hand —
 * which is how most of the world is paid, so it is not the lesser option.
 * Either, both or neither; the step can be passed and set up later.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { api, useQuery, type ApiError } from '@cliezoo/data';
import {
	Badge,
	Button,
	ErrorState,
	Skeleton,
	TextField,
	toast,
} from '@cliezoo/ui';
import {
	Connect,
	SAYS,
	TONE,
	type GatewaySetup,
	type Processor,
} from '../settings/sections/ConnectProcessor';

type Method = { uid: string; name: string; is_active?: boolean };

export function SetupPayments() {
	const [ connecting, setConnecting ] = useState< Processor | null >( null );
	const [ name, setName ] = useState( '' );
	const [ how, setHow ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const gateways = useQuery< GatewaySetup >( {
		queryKey: [ 'gateways' ],
		queryFn: async () =>
			( await api.get< GatewaySetup >( '/gateways' ) ).data,
	} );
	const methods = useQuery< Method[] >( {
		queryKey: [ 'manual_payment_methods', 'setup' ],
		queryFn: async () =>
			(
				await api.get< Method[] >( '/manual_payment_methods', {
					limit: 20,
				} )
			).data,
	} );

	const add = async () => {
		setBusy( true );
		try {
			await api.post( '/manual_payment_methods', {
				name,
				instructions: how,
				is_active: true,
			} );
			toast.success(
				sprintf(
					/* translators: %s: a way of paying, e.g. Bank transfer. */
					__( '%s added.', 'cliezoo' ),
					name
				)
			);
			setName( '' );
			setHow( '' );
			methods.refetch();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	if ( gateways.isPending ) {
		return <Skeleton className="h-48" />;
	}
	if ( gateways.isError ) {
		return (
			<ErrorState
				error={ gateways.error }
				onRetry={ () => gateways.refetch() }
			/>
		);
	}

	const says = SAYS();
	const accountFor = ( id: string ) =>
		( gateways.data?.accounts ?? [] ).find(
			( one ) => one.provider === id
		);
	const active = ( methods.data ?? [] ).filter(
		( one ) => false !== one.is_active
	);

	return (
		<div className="space-y-6">
			<p className="text-sm text-muted">
				{ __(
					'Cards online through your own processor account, or a way to be paid by hand. Cliezoo takes no cut of either, and you can change both in Settings → Payments.',
					'cliezoo'
				) }
			</p>

			<section
				aria-label={ __( 'Payment processors', 'cliezoo' ) }
				className="space-y-3"
			>
				<h2 className="text-sm font-semibold text-fg">
					{ __( 'Card payments online', 'cliezoo' ) }
				</h2>
				<ul className="divide-y divide-line rounded-lg border border-line">
					{ ( gateways.data?.processors ?? [] )
						.filter( ( one ) => one.charges )
						.map( ( one ) => {
							const status =
								accountFor( one.id )?.status ?? 'not_connected';
							return (
								<li
									key={ one.id }
									className="flex flex-wrap items-center gap-3 p-3"
								>
									<span className="font-medium text-fg">
										{ one.label }
									</span>
									<Badge tone={ TONE[ status ] }>
										{ says[ status ] }
									</Badge>
									{ one.takes_keys && (
										<Button
											className="ms-auto"
											size="sm"
											variant="secondary"
											onPress={ () =>
												setConnecting( one )
											}
										>
											{ sprintf(
												/* translators: %s: a payment processor, e.g. Stripe. */
												__( 'Connect %s', 'cliezoo' ),
												one.label
											) }
										</Button>
									) }
								</li>
							);
						} ) }
				</ul>
			</section>

			<section
				aria-label={ __( 'A way to be paid by hand', 'cliezoo' ) }
				className="space-y-3"
			>
				<h2 className="text-sm font-semibold text-fg">
					{ __( 'A way to be paid by hand', 'cliezoo' ) }
				</h2>
				{ !! active.length && (
					<p className="text-sm text-fg">
						{ sprintf(
							/* translators: %s: ways of paying, separated by commas. */
							__( 'Offered now: %s', 'cliezoo' ),
							active.map( ( one ) => one.name ).join( ', ' )
						) }
					</p>
				) }
				<TextField
					label={ __( 'Name', 'cliezoo' ) }
					description={ __(
						'What the client sees, e.g. Bank transfer.',
						'cliezoo'
					) }
					value={ name }
					onChange={ setName }
				/>
				<TextField
					label={ __( 'How to pay', 'cliezoo' ) }
					description={ __(
						'The details they need: an account number, a phone number, a reference to use.',
						'cliezoo'
					) }
					multiline
					rows={ 3 }
					value={ how }
					onChange={ setHow }
				/>
				<Button
					variant="secondary"
					isPending={ busy }
					isDisabled={ ! name.trim() || ! how.trim() }
					onPress={ add }
				>
					{ __( 'Add it', 'cliezoo' ) }
				</Button>
			</section>

			<Connect
				processor={ connecting }
				account={ connecting ? accountFor( connecting.id ) : undefined }
				onClose={ () => setConnecting( null ) }
				onConnected={ () => gateways.refetch() }
			/>
		</div>
	);
}
