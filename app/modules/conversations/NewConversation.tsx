/**
 * Starting a conversation: a thread about a client or a project. (A
 * direct message to people on the team is Cliezoo Pro's team chat.)
 */
import { __ } from '@wordpress/i18n';
import { useNavigate } from '@tanstack/react-router';
import { getBoot } from '@cliezoo/data';
import { Dialog } from '@cliezoo/ui';
import { RecordForm } from '../../packages/app/form/RecordForm';

/**
 * A new thread. What it is about is the record's own form; the first thing
 * said is written in the thread, with the composer, once it exists.
 *
 * @param root0              Props.
 * @param root0.isOpen       Whether the dialog is open.
 * @param root0.onOpenChange Opens and closes it.
 * @param root0.fixed        Values the caller already knows (its client or project).
 */
export function NewThreadDialog( {
	isOpen,
	onOpenChange,
	fixed,
}: {
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	fixed?: Record< string, unknown >;
} ) {
	const navigate = useNavigate();
	const client = 'client' === getBoot().user?.kind;

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="md"
			title={ __( 'New conversation', 'cliezoo' ) }
		>
			<RecordForm
				entity="conversations"
				fixed={ fixed }
				sections={ [
					{
						fields: client
							? [ 'title', 'project' ]
							: [
									'title',
									'client',
									'project',
									'owner',
									'priority',
									'tags',
								],
					},
					{ wide: true, fields: [ 'description' ] },
				] }
				submitLabel={ __( 'Start it', 'cliezoo' ) }
				onCancel={ () => onOpenChange( false ) }
				onSaved={ ( made ) => {
					onOpenChange( false );
					navigate( {
						to: '/conversations/$uid',
						params: { uid: String( made.uid ) },
					} );
				} }
			/>
		</Dialog>
	);
}
