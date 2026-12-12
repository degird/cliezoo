/**
 * Moves an invoice to another of its client's projects. Which project an
 * invoice is filed under is not something the invoice says, so it can move
 * after it is finalised; who it is to cannot.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { api, type ApiError } from '@cliezoo/data';
import { Button, Dialog, toast } from '@cliezoo/ui';
import { FieldInput } from '../../packages/app/form/FieldInput';

export function MoveInvoice( {
	uid,
	client,
	onClose,
	onMoved,
}: {
	uid: string;
	/** The client's uid, so only their projects are offered. */
	client: string;
	onClose: () => void;
	onMoved: () => void;
} ) {
	const [ project, setProject ] = useState< unknown >( null );
	const picked =
		project && 'object' === typeof project
			? String( ( project as { uid?: string } ).uid ?? '' )
			: String( project ?? '' );

	return (
		<Dialog
			isOpen
			onOpenChange={ ( open: boolean ) => ! open && onClose() }
			title={ __( 'Move to another project', 'cliezoo' ) }
			size="sm"
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isDisabled={ ! picked }
						onPress={ async () => {
							try {
								await api.patch( `/invoices/${ uid }`, {
									project: picked,
								} );
								toast.success( __( 'Moved.', 'cliezoo' ) );
								onMoved();
								onClose();
							} catch ( error ) {
								toast.error( ( error as ApiError ).message );
							}
						} }
					>
						{ __( 'Move it', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<FieldInput
				field={ {
					key: 'project',
					label: __( 'Project', 'cliezoo' ),
					type: 'ref',
					ref: 'projects',
				} }
				value={ project }
				refQuery={ {
					filter: JSON.stringify( {
						and: [
							{ field: 'client_id', op: 'eq', value: client },
						],
					} ),
				} }
				onChange={ setProject }
			/>
		</Dialog>
	);
}
