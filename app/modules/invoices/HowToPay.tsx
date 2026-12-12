/**
 * How this invoice can be paid.
 *
 * Kept apart from everything else about the invoice on purpose. What the
 * invoice *says* — the amounts, the lines, the dates, who it is to — is
 * frozen when it is finalised, because that is what a client was told.
 * Which processors they may use is the studio's own plumbing: the payment
 * page reads it live, and a studio that connects Stripe the week after
 * sending an invoice should be able to let that client use it.
 *
 * Empty means every connected way, which is what a studio means by not
 * choosing.
 */
import { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import {
	api,
	formatMoney,
	inputToMoney,
	moneyToInput,
	useQuery,
	type ApiError,
} from '@cliezoo/data';
import {
	Button,
	Checkbox,
	ErrorState,
	Skeleton,
	Switch,
	TextField,
	toast,
} from '@cliezoo/ui';

type Way = { provider: string; label: string; is_test?: boolean };

/**
 * The panel.
 *
 * @param root0          Props.
 * @param root0.uid      The invoice.
 * @param root0.currency What it is in.
 * @param root0.chosen   The ways already chosen, or null for all.
 * @param root0.partial  Whether part payment is allowed.
 * @param root0.minimum  The least that can be paid, in minor units.
 * @param root0.onSaved  Called after saving.
 */
export function HowToPay( {
	uid,
	currency,
	chosen,
	partial,
	minimum,
	onSaved,
}: {
	uid: string;
	currency: string;
	chosen: string[] | null;
	partial: boolean;
	minimum: number;
	onSaved: () => void;
} ) {
	const ways = useQuery< { ways: Way[] } >( {
		queryKey: [ 'invoices', uid, 'payment-ways' ],
		queryFn: async () =>
			(
				await api.get< { ways: Way[] } >(
					`/invoices/${ uid }/payment-ways`
				)
			).data,
	} );

	const [ picked, setPicked ] = useState< string[] >( chosen ?? [] );
	const [ part, setPart ] = useState( partial );
	const [ least, setLeast ] = useState( moneyToInput( minimum, currency ) );
	const [ busy, setBusy ] = useState( false );

	// The invoice is read again after anything that changes it, so what is
	// on screen follows what was saved rather than drifting from it.
	useEffect( () => {
		setPicked( chosen ?? [] );
		setPart( partial );
		setLeast( moneyToInput( minimum, currency ) );
	}, [ chosen, partial, minimum, currency ] );

	const save = async () => {
		setBusy( true );
		try {
			await api.patch( `/invoices/${ uid }`, {
				// Empty means every connected way, which is what a studio
				// means by not choosing any.
				gateways: picked,
				allow_partial: part,
				minimum_payment: part ? inputToMoney( least, currency ) : 0,
			} );
			toast.success( __( 'Saved.', 'cliezoo' ) );
			onSaved();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const all = ways.data?.ways ?? [];

	return (
		<section
			aria-label={ __( 'How it can be paid', 'cliezoo' ) }
			className="rounded-lg border border-line bg-raised"
		>
			<header className="border-b border-line px-4 py-3">
				<h3 className="text-sm font-semibold text-fg">
					{ __( 'How it can be paid', 'cliezoo' ) }
				</h3>
			</header>

			<div className="flex flex-col gap-3 p-4">
				{ ways.isPending && <Skeleton className="h-24" /> }
				{ ways.isError && (
					<ErrorState
						error={ ways.error }
						onRetry={ () => ways.refetch() }
					/>
				) }

				{ ! ways.isPending && ! ways.isError && ! all.length && (
					<p className="text-sm text-muted">
						{ __(
							'No way of being paid is set up yet. Add one in Settings → Payments and it will be offered here.',
							'cliezoo'
						) }
					</p>
				) }

				{ !! all.length && (
					<>
						<p className="text-xs text-muted">
							{ __(
								'Tick none and every way you have set up is offered.',
								'cliezoo'
							) }
						</p>
						{ all.map( ( way ) => (
							<Checkbox
								key={ way.provider }
								isSelected={ picked.includes( way.provider ) }
								onChange={ ( on: boolean ) =>
									setPicked( ( was ) =>
										on
											? [ ...was, way.provider ]
											: was.filter(
													( one ) =>
														one !== way.provider
												)
									)
								}
							>
								{ way.is_test
									? sprintf(
											/* translators: %s: a way of paying, e.g. Stripe. */
											__( '%s (test mode)', 'cliezoo' ),
											way.label
										)
									: way.label }
							</Checkbox>
						) ) }
					</>
				) }

				<Switch isSelected={ part } onChange={ setPart }>
					{ __( 'Let them pay part of it', 'cliezoo' ) }
				</Switch>
				{ part && (
					<TextField
						label={ __( 'Least they can pay', 'cliezoo' ) }
						type="number"
						value={ least }
						onChange={ setLeast }
						description={ sprintf(
							/* translators: %s: a currency code, e.g. GBP. */
							__( 'In %s. Nought for no minimum.', 'cliezoo' ),
							currency
						) }
					/>
				) }

				<div className="flex justify-end">
					<Button
						variant="secondary"
						isDisabled={ busy }
						onPress={ save }
					>
						{ __( 'Save', 'cliezoo' ) }
					</Button>
				</div>

				{ part && inputToMoney( least, currency ) > 0 && (
					<p className="text-xs text-muted">
						{ sprintf(
							/* translators: %s: an amount of money. */
							__(
								'A client will be asked for at least %s.',
								'cliezoo'
							),
							formatMoney(
								inputToMoney( least, currency ),
								currency
							)
						) }
					</p>
				) }
			</div>
		</section>
	);
}
