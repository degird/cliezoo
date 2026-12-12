/**
 * Settings → Invoicing: how an invoice looks, and what a new one starts
 * from.
 *
 * Two different things share this screen and the wording keeps them apart,
 * because conflating them is how a studio rewrites its own history. What
 * is set under "the look" is read every time an invoice is drawn. What is
 * set under "what a new one starts with" is read once, when it is made,
 * and then never again — so changing the footer next spring does not
 * appear on what a client was sent last autumn.
 */
import { useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Link } from '@tanstack/react-router';
import { getBoot, useQuery, api, type ApiError } from '@cliezoo/data';
import { Button, Checkbox, Select, TextField, toast } from '@cliezoo/ui';
import { Fieldset, SettingsForm, useSettings } from '../useSettings';
import { Slot } from '../../../packages/app/slot';
import { ImagePicker } from '../../../packages/app/form/ImagePicker';
import { InvoicePreview } from '../../../modules/invoices/InvoicePreview';
import { languageName } from '../../screens/account/Profile';

/** What "Restore the defaults" puts back: the look as it came (D-0064). */
export const LOOK_DEFAULTS: Record< string, string > = {
	title: '',
	accent: '',
	header_bg: '',
	header_fg: '',
	logo: '',
	header_image: '',
};

/** The made-up invoice the sample is drawn from (D-0097). */
export const SAMPLE = () => ( {
	invoice: {
		number: 'INV-0042',
		currency: getBoot().workspace?.currency ?? 'USD',
		issue_date: '2026-03-01',
		due_date: '2026-03-31',
		client: { label: __( 'A client of yours', 'cliezoo' ) },
		status: 'draft',
	},
	lines: [
		{
			uid: 'sample-1',
			title: __( 'Design work', 'cliezoo' ),
			quantity: 10,
			rate: 9500,
			amount: 95000,
		},
		{
			uid: 'sample-2',
			title: __( 'A month of hosting', 'cliezoo' ),
			quantity: 1,
			rate: 2500,
			amount: 2500,
		},
	],
} );

type Layout = { id: string; label: string; description?: string };

export default function Invoicing() {
	const s = useSettings( 'invoices' );
	const v = s.values;
	const text = ( key: string ) => ( v[ key ] as string ) ?? '';

	// How many steps there are already, so the button says whether there
	// is anything to set up rather than offering to do it twice.
	const [ busy, setBusy ] = useState( false );
	const schedule = useQuery< Array< unknown > >( {
		queryKey: [ 'reminder_rules', 'invoices' ],
		queryFn: async () =>
			(
				await api.get< Array< unknown > >( '/reminder_rules', {
					filter: JSON.stringify( {
						and: [
							{
								field: 'target_type',
								op: 'eq',
								value: 'invoices',
							},
						],
					} ),
				} )
			).data,
	} );
	const steps = ( schedule.data ?? [] ).length;

	/** Writes the suggested schedule, once. */
	const suggest = async () => {
		setBusy( true );
		try {
			await api.post( '/invoices/reminder-schedule' );
			toast.success(
				__( 'Set up. Change any step you like.', 'cliezoo' )
			);
			schedule.refetch();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const layouts = useQuery< Layout[] >( {
		queryKey: [ 'invoices', 'layouts' ],
		queryFn: async () =>
			( await api.get< Layout[] >( '/invoices/layouts' ) ).data,
	} );

	return (
		<SettingsForm state={ s }>
			<Slot name="invoice.design" variant="row" />
			<Slot name="settings.finance" variant="row" />
			<Fieldset
				title={ __( 'The look', 'cliezoo' ) }
				description={ __(
					'Read every time an invoice is drawn, including ones already sent.',
					'cliezoo'
				) }
			>
				<TextField
					label={ __( 'What to call it', 'cliezoo' ) }
					description={ __(
						'“Invoice” unless your trade calls it something else.',
						'cliezoo'
					) }
					value={ text( 'title' ) }
					onChange={ ( x ) => s.set( 'title', x ) }
				/>
				<TextField
					label={ __( 'Accent colour', 'cliezoo' ) }
					description={ __(
						'The invoice number and the line under the total.',
						'cliezoo'
					) }
					type="color"
					value={ text( 'accent' ) || '#1f6feb' }
					onChange={ ( x ) => s.set( 'accent', x ) }
				/>
				{ /* Separate from the accent, because one colour cannot be
				     both a band and the words on it: a studio with a dark
				     brand got dark words on a dark band and no way to say
				     so. */ }
				<TextField
					label={ __( 'Header band', 'cliezoo' ) }
					description={ __(
						'Left unset, the header has no band at all.',
						'cliezoo'
					) }
					type="color"
					value={ text( 'header_bg' ) || '#ffffff' }
					onChange={ ( x ) => s.set( 'header_bg', x ) }
				/>
				<TextField
					label={ __( 'Words on the band', 'cliezoo' ) }
					type="color"
					value={ text( 'header_fg' ) || '#101828' }
					onChange={ ( x ) => s.set( 'header_fg', x ) }
				/>
				<ImagePicker
					label={ __( 'Logo', 'cliezoo' ) }
					value={ text( 'logo' ) }
					onChange={ ( x ) => s.set( 'logo', x ) }
				/>
				<ImagePicker
					label={ __( 'Header image', 'cliezoo' ) }
					value={ text( 'header_image' ) }
					onChange={ ( x ) => s.set( 'header_image', x ) }
				/>
				<TextField
					label={ __( 'Who it is from', 'cliezoo' ) }
					description={ __(
						'Left empty, the workspace’s own address is used. Fill it in if you bill through another company.',
						'cliezoo'
					) }
					value={ text( 'bill_from' ) }
					onChange={ ( x ) => s.set( 'bill_from', x ) }
				/>
			</Fieldset>

			<Fieldset
				title={ __( 'How it looks', 'cliezoo' ) }
				description={ __(
					'A made-up invoice, drawn with what is on this screen now, before you save it.',
					'cliezoo'
				) }
			>
				<div className="overflow-hidden rounded-lg border border-line">
					<InvoicePreview
						invoice={ SAMPLE().invoice }
						lines={ SAMPLE().lines }
						look={ {
							title: text( 'title' ),
							accent: text( 'accent' ),
							header_bg: text( 'header_bg' ),
							header_fg: text( 'header_fg' ),
							logo: text( 'logo' ),
						} }
					/>
				</div>
				<div>
					<Button
						variant="ghost"
						onPress={ () => {
							for ( const [ key, value ] of Object.entries(
								LOOK_DEFAULTS
							) ) {
								s.set( key, value );
							}
						} }
					>
						{ __( 'Restore the defaults', 'cliezoo' ) }
					</Button>
				</div>
			</Fieldset>

			<Fieldset
				title={ __( 'What a new one starts with', 'cliezoo' ) }
				description={ __(
					'Filled in when an invoice is made, and not read again. Changing these never alters an invoice you have already written.',
					'cliezoo'
				) }
			>
				<Select
					label={ __( 'Layout', 'cliezoo' ) }
					description={ __(
						'Every invoice can be shown in any of these, and switching loses nothing. Each one is yours — none of them costs extra.',
						'cliezoo'
					) }
					selectedKey={ text( 'layout' ) || 'standard' }
					onSelectionChange={ ( key ) =>
						s.set( 'layout', String( key ) )
					}
					items={ ( layouts.data ?? [] ).map( ( one ) => ( {
						id: one.id,
						label: one.label,
						description: one.description,
					} ) ) }
				/>
				<TextField
					label={ __( 'Payment terms', 'cliezoo' ) }
					description={ __(
						'For example net_30, or on_receipt.',
						'cliezoo'
					) }
					value={ text( 'terms' ) }
					onChange={ ( x ) => s.set( 'terms', x ) }
				/>
				<Select
					label={ __( 'Language', 'cliezoo' ) }
					description={ __(
						'Used when the client has no language of its own.',
						'cliezoo'
					) }
					items={ [
						{ id: '', label: __( 'The workspace’s', 'cliezoo' ) },
						...(
							getBoot().workspace?.languages ?? [ 'en_US' ]
						).map( ( code ) => ( {
							id: code,
							label: languageName( code ),
						} ) ),
					] }
					selectedKey={ text( 'language' ) }
					onSelectionChange={ ( key ) =>
						s.set( 'language', String( key ) )
					}
				/>
				<TextField
					label={ __( 'How to pay', 'cliezoo' ) }
					value={ text( 'payment_instructions' ) }
					onChange={ ( x ) => s.set( 'payment_instructions', x ) }
				/>
				<TextField
					label={ __( 'Notes', 'cliezoo' ) }
					value={ text( 'notes' ) }
					onChange={ ( x ) => s.set( 'notes', x ) }
				/>
				<TextField
					label={ __( 'Terms and conditions', 'cliezoo' ) }
					value={ text( 'terms_text' ) }
					onChange={ ( x ) => s.set( 'terms_text', x ) }
				/>
				<TextField
					label={ __( 'Footer', 'cliezoo' ) }
					description={ __(
						'A company number, a registered address — the small line at the foot of the page.',
						'cliezoo'
					) }
					value={ text( 'footer' ) }
					onChange={ ( x ) => s.set( 'footer', x ) }
				/>
			</Fieldset>

			<Fieldset
				title={ __( 'Sending an invoice', 'cliezoo' ) }
				description={ __(
					'The email always carries the link to the invoice, which says what is owed now. A PDF can go with it, for the client’s records.',
					'cliezoo'
				) }
			>
				<Checkbox
					isSelected={ false !== v.attach_pdf }
					onChange={ ( yes: boolean ) => s.set( 'attach_pdf', yes ) }
				>
					{ __( 'Attach the invoice as a PDF', 'cliezoo' ) }
				</Checkbox>
			</Fieldset>

			<Fieldset
				title={ __( 'Chasing an invoice', 'cliezoo' ) }
				description={ __(
					'Reminders go out on a schedule you build, of any shape, and stop the moment an invoice is paid, voided, written off or disputed. Nothing is chased until you set one up: emailing your clients on your behalf is not something to start doing because nobody turned it off.',
					'cliezoo'
				) }
			>
				<div className="flex flex-wrap items-center gap-3">
					<Button
						variant={ steps > 0 ? 'ghost' : 'primary' }
						isDisabled={ busy || steps > 0 }
						onPress={ suggest }
					>
						{ __( 'Use the suggested schedule', 'cliezoo' ) }
					</Button>
					<Link
						to="/settings/$section"
						params={ { section: 'reminders' } }
						className="text-sm text-accent-fg hover:underline"
					>
						{ steps > 0
							? sprintf(
									/* translators: %d: how many reminder steps. */
									_n(
										'%d step — open the schedule',
										'%d steps — open the schedule',
										steps,
										'cliezoo'
									),
									steps
								)
							: __( 'Or build your own', 'cliezoo' ) }
					</Link>
				</div>
				<p className="text-xs text-muted">
					{ __(
						'The suggested one is four steps in three wordings: a note a week before it is due and again the day before, one on the day, and a chaser a week late. A courtesy before anything is late reads as organised; the same sentence a month afterwards reads as a studio that has not noticed.',
						'cliezoo'
					) }
				</p>
			</Fieldset>
		</SettingsForm>
	);
}
