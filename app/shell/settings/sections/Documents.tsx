/**
 * Settings → Documents: what every new quote, proposal and contract starts as.
 *
 * These are defaults rather than rules. Each one is copied onto a document
 * when it is made, so changing a default here never changes what somebody
 * already sent — which is the whole point of freezing a document on its way
 * out.
 */
import { __ } from '@wordpress/i18n';
import { Button, Select, Switch, TextField } from '@cliezoo/ui';
import { api, currencyDecimals, getBoot, useQuery } from '@cliezoo/data';
import { Fieldset, SettingsForm, useSettings } from '../useSettings';

const SIZES = () => [
	{ id: 'a4', label: __( 'A4', 'cliezoo' ) },
	{ id: 'letter', label: __( 'Letter', 'cliezoo' ) },
	{ id: 'legal', label: __( 'Legal', 'cliezoo' ) },
];

/** The days most quotes stay open, as one press each. */
const PRESETS = [ 5, 10, 15, 20, 30 ];

/** Every time zone this browser knows. */
function zones(): string[] {
	try {
		return (
			Intl as unknown as { supportedValuesOf: ( k: string ) => string[] }
		 ).supportedValuesOf( 'timeZone' );
	} catch {
		return [ 'UTC' ];
	}
}

export default function Documents() {
	const s = useSettings( 'documents' );
	const unit =
		10 ** currencyDecimals( getBoot().workspace.currency ?? 'USD' );
	const v = s.values;
	// Who could be named to approve: an owner or an admin, as the gate is theirs.
	const approvers = useQuery( {
		queryKey: [ 'members', 'list', { approvers: true } ],
		staleTime: 60_000,
		enabled: !! v.approval_required,
		queryFn: async () =>
			(
				await api.get<
					Array< { uid: string; name: string; role: string } >
				>( '/members', {
					kind: 'staff',
					status: 'active',
					limit: 100,
					fields: 'uid,name,role',
				} )
			).data.filter( ( m ) => [ 'owner', 'admin' ].includes( m.role ) ),
	} );

	return (
		<SettingsForm state={ s }>
			<Fieldset
				title={ __( 'How long one stays open', 'cliezoo' ) }
				description={ __(
					'A date is put on every new document from this, and it lapses by arithmetic rather than by a job that might not have run — read it the day after and it says so.',
					'cliezoo'
				) }
			>
				<TextField
					label={ __( 'Days', 'cliezoo' ) }
					type="number"
					description={ __(
						'Nought means they do not expire, which is a choice rather than a default.',
						'cliezoo'
					) }
					value={ String( ( v.open_for_days as number ) ?? 0 ) }
					onChange={ ( x: string ) =>
						s.set( 'open_for_days', Number( x ) || 0 )
					}
				/>
				<div
					className="flex flex-wrap items-center gap-2 self-end"
					role="group"
					aria-label={ __( 'Common choices', 'cliezoo' ) }
				>
					{ PRESETS.map( ( days ) => (
						<Button
							key={ days }
							size="sm"
							variant={
								days === Number( v.open_for_days )
									? 'primary'
									: 'ghost'
							}
							onPress={ () => s.set( 'open_for_days', days ) }
						>
							{ String( days ) }
						</Button>
					) ) }
				</div>
			</Fieldset>

			<Fieldset
				title={ __( 'Delivery dates', 'cliezoo' ) }
				description={ __(
					'A turnaround becomes a delivery date the day it is accepted, counted in working days. Which day "today" is depends on where you count from.',
					'cliezoo'
				) }
			>
				<Select
					label={ __( 'Time zone', 'cliezoo' ) }
					selectedKey={ String( v.delivery_timezone ?? '' ) }
					onSelectionChange={ ( key ) =>
						s.set( 'delivery_timezone', String( key ) )
					}
					items={ [
						{
							id: '',
							label: __( 'The workspace’s own', 'cliezoo' ),
						},
						...zones().map( ( zone ) => ( {
							id: zone,
							label: zone.replace( /_/g, ' ' ),
						} ) ),
					] }
				/>
			</Fieldset>

			<Fieldset title={ __( 'Before it goes out', 'cliezoo' ) }>
				{ /* One cell: in a two-column card the hint stays under its switch. */ }
				<div className="space-y-2">
					<Switch
						isSelected={ !! v.approval_required }
						onChange={ ( x: boolean ) =>
							s.set( 'approval_required', x )
						}
					>
						{ __(
							'Somebody has to approve a document before it can be sent',
							'cliezoo'
						) }
					</Switch>
					<p className="text-sm text-muted">
						{ __(
							'Off unless you say: a studio of one would be asking itself for permission. With it on, an owner or admin other than its author approves, and what they said is kept with the document.',
							'cliezoo'
						) }
					</p>
				</div>
				{ !! v.approval_required && (
					<>
						<TextField
							label={ __(
								'Only when it is worth more than',
								'cliezoo'
							) }
							type="number"
							description={ __(
								'In the workspace currency. Nought means every one.',
								'cliezoo'
							) }
							// In the workspace currency's own minor units: always a
							// hundredth, a yen threshold was a hundred times too
							// big and a dinar one ten times too small (F-0026).
							value={ String(
								( Number( v.approval_over ) || 0 ) / unit
							) }
							onChange={ ( x: string ) =>
								s.set(
									'approval_over',
									Math.max(
										0,
										Math.round( Number( x ) * unit ) || 0
									)
								)
							}
						/>
						<Select
							label={ __( 'Who approves', 'cliezoo' ) }
							selectedKey={ String( v.approver ?? '' ) }
							onSelectionChange={ ( key ) =>
								s.set( 'approver', String( key ) )
							}
							items={ [
								{
									id: '',
									label: __(
										'Any owner or admin but its author',
										'cliezoo'
									),
								},
								...( approvers.data ?? [] ).map( ( m ) => ( {
									id: m.uid,
									label: m.name,
								} ) ),
							] }
						/>
					</>
				) }
			</Fieldset>

			<Fieldset
				title={ __( 'When a contract nears its end', 'cliezoo' ) }
			>
				{ /* One cell: in a two-column card the hint stays under its switch. */ }
				<div className="space-y-2">
					<Switch
						isSelected={ !! v.renewal_deals }
						onChange={ ( x: boolean ) =>
							s.set( 'renewal_deals', x )
						}
					>
						{ __(
							'Open a renewal deal on the pipeline once its notice period begins',
							'cliezoo'
						) }
					</Switch>
					<p className="text-sm text-muted">
						{ __(
							'Thirty days ahead at least, or its own notice period when that is longer. One deal per contract, with its client and value; you can also open one by hand from the contract.',
							'cliezoo'
						) }
					</p>
				</div>
			</Fieldset>

			<Fieldset
				title={ __( 'The page', 'cliezoo' ) }
				description={ __(
					'What a new document is laid out for. It can be changed on any document while it is still a draft.',
					'cliezoo'
				) }
			>
				<Select
					label={ __( 'Size', 'cliezoo' ) }
					selectedKey={ String( ( v.page_size as string ) ?? 'a4' ) }
					onSelectionChange={ ( key ) =>
						s.set( 'page_size', String( key ) )
					}
					items={ SIZES() }
				/>
				<Switch
					isSelected={ !! v.page_landscape }
					onChange={ ( x: boolean ) => s.set( 'page_landscape', x ) }
				>
					{ __( 'The long way round', 'cliezoo' ) }
				</Switch>
			</Fieldset>

			<Fieldset
				title={ __( 'What every one of them says', 'cliezoo' ) }
				description={ __(
					'Copied onto a document as it is made, so changing these never changes a document that has already gone out.',
					'cliezoo'
				) }
			>
				<TextField
					label={ __( 'Along the bottom', 'cliezoo' ) }
					value={ String( ( v.footer as string ) ?? '' ) }
					onChange={ ( x: string ) => s.set( 'footer', x ) }
					description={ __(
						'{{workspace.name}} and the other names a document can mention work here too.',
						'cliezoo'
					) }
				/>
				<TextField
					label={ __( 'Terms and conditions', 'cliezoo' ) }
					value={ String( ( v.terms_text as string ) ?? '' ) }
					onChange={ ( x: string ) => s.set( 'terms_text', x ) }
					description={ __(
						'Shown at the foot of what the client reads. A document can say something different instead.',
						'cliezoo'
					) }
				/>
			</Fieldset>
		</SettingsForm>
	);
}
