/**
 * Settings → Payments: how a studio gets paid.
 *
 * Two lists, because they are two different kinds of thing. A processor is
 * an account somewhere else, connected with keys, that moves money by
 * itself. A manual method is a set of instructions the studio writes down
 * — a bank transfer, bKash, a cheque — where the money moves without
 * anybody's API. Most of the world is paid the second way, so it is on the
 * same screen and not hidden under "advanced".
 *
 * Keys are typed in and never read back. A field that shows what is
 * already saved is a field that shows it to anybody who gets as far as
 * this screen, so saved keys appear as "already set" and nothing else.
 */
import { Suspense, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { Link } from '@tanstack/react-router';
import { Landmark, Plus } from 'lucide-react';
import {
	api,
	currencyDecimals,
	getBoot,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Badge,
	Button,
	Checkbox,
	ConfirmDialog,
	Dialog,
	EmptyState,
	ErrorState,
	Skeleton,
	Switch,
	TextField,
	toast,
} from '@cliezoo/ui';
import { Fieldset, SettingsForm, useSettings } from '../useSettings';
import EntityList from '../../../packages/app/list/EntityList';
import { RecordForm } from '../../../packages/app/form/RecordForm';
import { copyText } from '../../../packages/app/copy';
import {
	Connect,
	connectedAs,
	SAYS,
	TONE,
	type Account,
	type GatewaySetup,
	type Processor,
} from './ConnectProcessor';
import { Slot } from '../../../packages/app/slot';

/**
 * What a new invoice offers by default (D-0095): which processors, part
 * payment and its least amount, and the words on the client's statement.
 *
 * @param root0          Props.
 * @param root0.accounts The processors that are connected.
 */
export function PaymentDefaults( { accounts }: { accounts: Account[] } ) {
	const s = useSettings( 'payments' );
	const chosen = ( s.values.default_gateways as string[] | undefined ) ?? [];
	const currency = getBoot().workspace?.currency ?? 'USD';
	const scale = 10 ** currencyDecimals( currency );
	const connected = accounts.filter( ( one ) => 'connected' === one.status );
	return (
		<SettingsForm state={ s }>
			<Fieldset
				title={ __( 'New invoices', 'cliezoo' ) }
				description={ __(
					'What a new invoice offers until somebody changes it on the invoice. Invoices already written keep their own.',
					'cliezoo'
				) }
			>
				{ connected.length > 0 && (
					<div className="flex flex-col gap-1">
						<p className="text-sm font-medium text-fg">
							{ __( 'Ways to pay offered', 'cliezoo' ) }
						</p>
						<p className="text-xs text-muted">
							{ __(
								'None ticked offers every connected processor.',
								'cliezoo'
							) }
						</p>
						{ connected.map( ( one ) => (
							<Checkbox
								key={ one.provider }
								isSelected={ chosen.includes( one.provider ) }
								onChange={ ( on: boolean ) =>
									s.set(
										'default_gateways',
										on
											? [ ...chosen, one.provider ]
											: chosen.filter(
													( id ) =>
														id !== one.provider
												)
									)
								}
							>
								{ one.label || one.provider }
							</Checkbox>
						) ) }
					</div>
				) }
				<Switch
					isSelected={ !! s.values.allow_partial }
					onChange={ ( on: boolean ) => s.set( 'allow_partial', on ) }
				>
					{ __( 'Clients may pay part of an invoice', 'cliezoo' ) }
				</Switch>
				{ !! s.values.allow_partial && (
					<TextField
						label={ __(
							'The least they can pay at once',
							'cliezoo'
						) }
						type="number"
						inputMode="decimal"
						description={ __(
							'Empty or 0 for any amount.',
							'cliezoo'
						) }
						value={
							Number( s.values.minimum_payment ?? 0 ) > 0
								? String(
										Number( s.values.minimum_payment ) /
											scale
									)
								: ''
						}
						onChange={ ( x ) =>
							s.set(
								'minimum_payment',
								'' === x
									? 0
									: Math.max(
											0,
											Math.round( Number( x ) * scale )
										)
							)
						}
						errorMessage={ s.errors.minimum_payment }
					/>
				) }
				<TextField
					label={ __( 'On the client’s card statement', 'cliezoo' ) }
					description={ __(
						'Up to 22 letters, after your business name. Stripe only.',
						'cliezoo'
					) }
					maxLength={ 22 }
					value={ String( s.values.statement_descriptor ?? '' ) }
					onChange={ ( x ) => s.set( 'statement_descriptor', x ) }
					errorMessage={ s.errors.statement_descriptor }
				/>
			</Fieldset>
		</SettingsForm>
	);
}

export default function Payments() {
	const queries = useQueryClient();
	const [ connecting, setConnecting ] = useState< Processor | null >( null );
	const [ dropping, setDropping ] = useState< Account | null >( null );
	const [ adding, setAdding ] = useState( false );

	const setup = useQuery< GatewaySetup >( {
		queryKey: [ 'gateways' ],
		queryFn: async () =>
			( await api.get< GatewaySetup >( '/gateways' ) ).data,
	} );

	const refresh = () =>
		queries.invalidateQueries( { queryKey: [ 'gateways' ] } );

	const accountFor = ( id: string ) =>
		( setup.data?.accounts ?? [] ).find( ( one ) => one.provider === id );

	const check = async ( account: Account ) => {
		try {
			const { data } = await api.post< { ok: boolean; message: string } >(
				`/gateway_accounts/${ account.uid }/check`
			);
			if ( data.ok ) {
				toast.success( __( 'Still working.', 'cliezoo' ) );
			} else {
				toast.error(
					data.message || __( 'The processor refused it.', 'cliezoo' )
				);
			}
			refresh();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const drop = async ( account: Account ) => {
		try {
			await api.post( `/gateway_accounts/${ account.uid }/disconnect` );
			toast.success( __( 'Disconnected.', 'cliezoo' ) );
			refresh();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	if ( setup.isPending ) {
		return <Skeleton className="h-64" />;
	}

	// This is the screen where a studio sets up being paid at all. An
	// empty list here reads as 'there are no processors', which is a
	// reason to go and look for another plugin.
	if ( setup.isError ) {
		return (
			<ErrorState
				error={ setup.error }
				onRetry={ () => setup.refetch() }
			/>
		);
	}

	const says = SAYS();

	return (
		<div className="flex flex-col gap-8">
			<section aria-label={ __( 'Payment processors', 'cliezoo' ) }>
				<h3 className="text-sm font-semibold text-fg">
					{ __( 'Payment processors', 'cliezoo' ) }
				</h3>
				<p className="mt-1 text-sm text-muted">
					{ __(
						'Your own account at each one, connected with your own keys. Cliezoo takes no cut of anything paid through them.',
						'cliezoo'
					) }
				</p>
				<ul className="mt-3 divide-y divide-line rounded-lg border border-line">
					{ ( setup.data?.processors ?? [] )
						.filter( ( one ) => one.charges )
						.map( ( one ) => {
							const account = accountFor( one.id );
							const status = account?.status ?? 'not_connected';
							return (
								<li
									key={ one.id }
									className="flex flex-wrap items-center gap-3 p-3"
								>
									<span className="min-w-0 flex-1">
										<span className="flex flex-wrap items-center gap-2">
											<span className="font-medium text-fg">
												{ one.label }
											</span>
											<Badge tone={ TONE[ status ] }>
												{ says[ status ] }
											</Badge>
											{ 'connected' === status &&
												'live' !== account?.mode && (
													<Badge tone="neutral">
														{ __(
															'Test',
															'cliezoo'
														) }
													</Badge>
												) }
										</span>
										<span className="block text-sm text-muted">
											{ account?.problem ||
												account?.last_error ||
												one.description }
										</span>
										{ /* Which account, in what money, and
										     whether this is the real thing.
										     Said in one line because the
										     three together are the question
										     "am I about to charge a client
										     through the right account?" */ }
										{ 'connected' === status &&
											!! connectedAs( account ) && (
												<span className="block text-sm text-fg">
													{ connectedAs( account ) }
												</span>
											) }
									</span>
									<span className="ms-auto flex flex-wrap gap-2">
										{ 'connected' === status && (
											<>
												<Button
													size="sm"
													variant="secondary"
													onPress={ () =>
														copyText(
															account?.webhook_url ??
																'',
															__(
																'Webhook address copied.',
																'cliezoo'
															)
														)
													}
												>
													{ __(
														'Copy webhook address',
														'cliezoo'
													) }
												</Button>
												<Button
													size="sm"
													variant="secondary"
													onPress={ () =>
														check(
															account as Account
														)
													}
												>
													{ __(
														'Check it',
														'cliezoo'
													) }
												</Button>
												<Button
													size="sm"
													variant="secondary"
													onPress={ () =>
														setDropping(
															account as Account
														)
													}
												>
													{ __(
														'Disconnect',
														'cliezoo'
													) }
												</Button>
											</>
										) }
										<Button
											size="sm"
											variant={
												'connected' === status
													? 'ghost'
													: 'primary'
											}
											onPress={ () =>
												setConnecting( one )
											}
										>
											{ 'not_connected' === status
												? __( 'Connect', 'cliezoo' )
												: __( 'Manage', 'cliezoo' ) }
										</Button>
									</span>
								</li>
							);
						} ) }
				</ul>
				<div className="mt-2 flex flex-wrap gap-2">
					<Slot name="payments.processors" variant="chip" />
				</div>
			</section>

			<section aria-label={ __( 'Manual methods', 'cliezoo' ) }>
				<div className="flex flex-wrap items-center gap-2">
					<h3 className="text-sm font-semibold text-fg">
						{ __( 'Manual methods', 'cliezoo' ) }
					</h3>
					<Button
						className="ms-auto"
						size="sm"
						variant="secondary"
						icon={ <Plus size={ 14 } aria-hidden="true" /> }
						onPress={ () => setAdding( true ) }
					>
						{ __( 'Add a method', 'cliezoo' ) }
					</Button>
				</div>
				<p className="mt-1 text-sm text-muted">
					{ __(
						'Bank transfer, mobile banking, cheque or cash. Whatever you write here is what the client reads on the payment page, with an optional QR code.',
						'cliezoo'
					) }
				</p>
				<div className="mt-3">
					<Suspense fallback={ <Skeleton className="h-40" /> }>
						<EntityList
							entity="manual_payment_methods"
							label={ __( 'Manual methods', 'cliezoo' ) }
							columns={ [ 'name', 'is_active', 'position' ] }
							empty={
								<EmptyState
									icon={
										<Landmark
											size={ 22 }
											aria-hidden="true"
										/>
									}
									title={ __(
										'No manual methods yet',
										'cliezoo'
									) }
								>
									{ __(
										'A studio can be paid perfectly well without a processor. Write down how, and the payment page will say it.',
										'cliezoo'
									) }
								</EmptyState>
							}
						/>
					</Suspense>
				</div>
			</section>

			{ /* Being paid and being priced are two halves of the same job,
			     and somebody setting up how money arrives is a press away
			     from wondering what they charge for. */ }
			<section aria-label={ __( 'What you sell', 'cliezoo' ) }>
				<h3 className="text-sm font-semibold text-fg">
					{ __( 'What you sell', 'cliezoo' ) }
				</h3>
				<p className="mt-1 text-sm text-muted">
					{ __(
						'Tax rates and discounts live in the catalogue, so the same job is taxed the same way on every invoice.',
						'cliezoo'
					) }
				</p>
				<Link
					to="/catalogue/tax-rates"
					className="mt-2 inline-flex text-sm text-accent-fg hover:underline"
				>
					{ __( 'Open the catalogue', 'cliezoo' ) }
				</Link>
			</section>

			{ /* Only while it is open. Kept mounted, its Mode switch read
			   the account once — before there was an account to read — so
			   opening Manage on a connected live processor showed Test, and
			   pressing Connect quietly moved a studio's live payments to a
			   test account. */ }
			{ !! connecting && (
				<Connect
					processor={ connecting }
					account={ accountFor( connecting.id ) }
					onClose={ () => setConnecting( null ) }
					onConnected={ refresh }
				/>
			) }

			<PaymentDefaults accounts={ setup.data?.accounts ?? [] } />

			<ConfirmDialog
				isOpen={ !! dropping }
				onOpenChange={ ( open: boolean ) =>
					! open && setDropping( null )
				}
				title={ __( 'Disconnect this processor?', 'cliezoo' ) }
				description={ __(
					'The keys are forgotten and clients stop being offered it. The payments already taken through it keep saying so.',
					'cliezoo'
				) }
				confirmLabel={ __( 'Disconnect', 'cliezoo' ) }
				onConfirm={ () => {
					if ( dropping ) {
						drop( dropping );
					}
					setDropping( null );
				} }
			/>

			<Dialog
				isOpen={ adding }
				onOpenChange={ ( open: boolean ) =>
					! open && setAdding( false )
				}
				title={ __( 'New manual method', 'cliezoo' ) }
			>
				<RecordForm
					entity="manual_payment_methods"
					sections={ [
						{
							fields: [
								'name',
								'instructions',
								'currencies',
								'qr_file',
								'is_active',
								'position',
							],
						},
					] }
					rich={ [ 'instructions' ] }
					submitLabel={ __( 'Add it', 'cliezoo' ) }
					onCancel={ () => setAdding( false ) }
					onSaved={ () => setAdding( false ) }
				/>
			</Dialog>
		</div>
	);
}
