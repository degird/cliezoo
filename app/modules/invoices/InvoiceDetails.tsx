/**
 * Everything about an invoice that is not a line on it.
 *
 * The editor is deliberately about the lines, because that is where the
 * money is and where the work is. But an invoice also has a name, a number
 * the client's finance department will quote back, a PO number without which
 * some clients will not pay at all, the terms it was agreed on, and the
 * words at the bottom — and a studio that cannot change those on a screen
 * has to call the API by hand, which is not a feature.
 *
 * Only while it is open. A finalised invoice is not edited, and a form that
 * offers a field the server will refuse is a form that lies.
 */
import { __ } from '@wordpress/i18n';
import { getBoot } from '@cliezoo/data';
import { Dialog, toast } from '@cliezoo/ui';
import { RecordForm } from '../../packages/app/form/RecordForm';

/**
 * What an invoice says about itself.
 *
 * @param modules The modules that are on: the deal it came from is offered
 *                only where there are deals (D-0041).
 */
export const SECTIONS = ( modules: string[] = getBoot().modules ?? [] ) => [
	{
		title: __( 'Who it is for', 'cliezoo' ),
		fields: [
			'client',
			'contact',
			'project',
			...( modules.includes( 'deals' ) ? [ 'deal' ] : [] ),
			'billing_profile',
		],
	},
	{
		title: __( 'Written out for this invoice', 'cliezoo' ),
		description: __(
			'Left empty, it is billed to the client — with the billing profile, where one is chosen — and from your workspace. Frozen with everything else when it is finalised.',
			'cliezoo'
		),
		fields: [ 'bill_to_text', 'bill_from_text' ],
		wide: true,
	},
	{
		title: __( 'What it is called', 'cliezoo' ),
		description: __(
			'The number is yours to change. Finalising gives one to an invoice that has none, and the series never reuses a number it has already given out.',
			'cliezoo'
		),
		fields: [ 'name', 'number', 'po_number', 'type' ],
	},
	{
		title: __( 'When it is due', 'cliezoo' ),
		description: __(
			'Choosing terms works the due date out from the issue date. A date you type yourself is kept as you typed it.',
			'cliezoo'
		),
		fields: [ 'issue_date', 'terms', 'due_date' ],
	},
	{
		title: __( 'In what', 'cliezoo' ),
		fields: [ 'currency', 'language' ],
	},
	{
		title: __( 'What it says', 'cliezoo' ),
		fields: [
			'header',
			'notes',
			'terms_text',
			'payment_instructions',
			'footer',
		],
		wide: true,
	},
];

/**
 * The dialog.
 *
 * @param root0         Props.
 * @param root0.record  The invoice.
 * @param root0.isOpen  Whether it is showing.
 * @param root0.onClose Called when it should close.
 * @param root0.onSaved Called after it was saved.
 */
export function InvoiceDetails( {
	record,
	isOpen,
	onClose,
	onSaved,
}: {
	record: Record< string, unknown >;
	isOpen: boolean;
	onClose: () => void;
	onSaved: () => void;
} ) {
	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ ( open: boolean ) => ! open && onClose() }
			size="lg"
			title={ __( 'Invoice details', 'cliezoo' ) }
		>
			<RecordForm
				entity="invoices"
				record={ record }
				sections={ SECTIONS() }
				rich={ [ 'notes', 'terms_text', 'payment_instructions' ] }
				submitLabel={ __( 'Save', 'cliezoo' ) }
				onCancel={ onClose }
				onSaved={ () => {
					// Said out loud: a dialog that shuts is not the same as
					// a save that happened, and everywhere else in the app
					// says so when it has saved something.
					toast.success( __( 'Saved.', 'cliezoo' ) );
					onClose();
					onSaved();
				} }
			/>
		</Dialog>
	);
}
