/**
 * Moves a document that has not been sent to another client.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { ArrowRightLeft } from 'lucide-react';
import { api, type ApiError } from '@cliezoo/data';
import { Button, Dialog, toast } from '@cliezoo/ui';
import { FieldInput } from '../../packages/app/form/FieldInput';

/**
 * A ref field's value as a uid.
 *
 * @param picked What the field said.
 */
function uidOf( picked: unknown ): string {
	if ( picked && 'object' === typeof picked ) {
		return String( ( picked as { uid?: string } ).uid ?? '' );
	}
	return String( picked ?? '' );
}

export function MoveDocument( {
	uid,
	onMoved,
}: {
	uid: string;
	onMoved: () => void;
} ) {
	const [ open, setOpen ] = useState( false );
	const [ client, setClient ] = useState< unknown >( null );
	const [ contact, setContact ] = useState< unknown >( null );

	const move = async () => {
		try {
			await api.post( `/documents/${ uid }/move`, {
				client: uidOf( client ),
				contact: uidOf( contact ) || undefined,
			} );
			toast.success( __( 'Moved.', 'cliezoo' ) );
			setOpen( false );
			onMoved();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	return (
		<>
			<Button
				variant="ghost"
				icon={ <ArrowRightLeft size={ 15 } aria-hidden="true" /> }
				onPress={ () => setOpen( true ) }
			>
				{ __( 'Move to another client', 'cliezoo' ) }
			</Button>
			<Dialog
				isOpen={ open }
				onOpenChange={ ( yes: boolean ) => ! yes && setOpen( false ) }
				title={ __( 'Move to another client', 'cliezoo' ) }
				description={ __(
					'Only until it is sent. Its deal and project belonged to the other client, so they are cleared.',
					'cliezoo'
				) }
				size="sm"
				footer={ ( close ) => (
					<>
						<Button variant="ghost" onPress={ close }>
							{ __( 'Cancel', 'cliezoo' ) }
						</Button>
						<Button
							variant="primary"
							isDisabled={ ! uidOf( client ) }
							onPress={ move }
						>
							{ __( 'Move it', 'cliezoo' ) }
						</Button>
					</>
				) }
			>
				<FieldInput
					field={ {
						key: 'client',
						label: __( 'Client', 'cliezoo' ),
						type: 'ref',
						ref: 'clients',
					} }
					value={ client }
					onChange={ ( picked: unknown ) => {
						setClient( picked );
						setContact( null );
					} }
				/>
				{ !! uidOf( client ) && (
					<FieldInput
						field={ {
							key: 'contact',
							label: __( 'Contact (optional)', 'cliezoo' ),
							type: 'ref',
							ref: 'contacts',
						} }
						value={ contact }
						refQuery={ {
							filter: JSON.stringify( {
								and: [
									{
										field: 'client_id',
										op: 'eq',
										value: uidOf( client ),
									},
								],
							} ),
						} }
						onChange={ setContact }
					/>
				) }
			</Dialog>
		</>
	);
}
