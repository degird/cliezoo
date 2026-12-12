/**
 * Starting an invoice.
 *
 * Only what is needed to open the editor: who it is for, in what currency,
 * and when it is due. Everything else is decided while writing it, which
 * is what the editor is for — a form that asks twenty questions before
 * showing anything is a form people abandon.
 */
import { __ } from '@wordpress/i18n';
import { useNavigate } from '@tanstack/react-router';
import { Dialog } from '@cliezoo/ui';
import { RecordForm } from '../../packages/app/form/RecordForm';

/** What starting one asks for. */
const SECTIONS = () => [
	{
		title: __( 'Who it is for', 'cliezoo' ),
		fields: [ 'client', 'contact', 'project' ],
	},
	{
		title: __( 'When and in what', 'cliezoo' ),
		fields: [ 'currency', 'issue_date', 'due_date', 'type' ],
	},
];

/**
 * The dialog that starts one.
 *
 * @param root0         Props.
 * @param root0.isOpen  Whether it is showing.
 * @param root0.onClose Called when it should close.
 */
export function NewInvoice( {
	isOpen,
	onClose,
}: {
	isOpen: boolean;
	onClose: () => void;
} ) {
	const navigate = useNavigate();

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ ( open: boolean ) => ! open && onClose() }
			size="lg"
			title={ __( 'New invoice', 'cliezoo' ) }
		>
			<RecordForm
				entity="invoices"
				sections={ SECTIONS() }
				submitLabel={ __( 'Start it', 'cliezoo' ) }
				onCancel={ onClose }
				onSaved={ ( record: { uid?: unknown } ) => {
					onClose();
					// Straight into the editor: starting one and writing it
					// are the same act, and a list is not where anybody
					// wanted to land.
					navigate( {
						to: '/invoices/$uid',
						params: { uid: String( record.uid ?? '' ) },
					} );
				} }
			/>
		</Dialog>
	);
}
