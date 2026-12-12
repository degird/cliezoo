/**
 * A deal moved to another pipeline — to a stage of it, because a deal is
 * always somewhere in a pipeline, and the pipeline follows the stage.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { api, useQuery, type ApiError } from '@cliezoo/data';
import { Button, Dialog, Select, toast } from '@cliezoo/ui';

type Named = { uid: string; name: string };

/**
 * The dialog.
 *
 * @param root0           Props.
 * @param root0.deal      The deal.
 * @param root0.deal.uid  Its uid.
 * @param root0.deal.name What it is called.
 * @param root0.onClose   Told when it closes.
 * @param root0.onMoved   Told when the deal has moved.
 */
export function MoveToPipeline( {
	deal,
	onClose,
	onMoved,
}: {
	deal: { uid: string; name?: unknown };
	onClose: () => void;
	onMoved: () => void;
} ) {
	const [ pipeline, setPipeline ] = useState( '' );
	const [ stage, setStage ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const pipelines = useQuery( {
		queryKey: [ 'pipelines', 'all' ],
		queryFn: async () =>
			(
				await api.get< Named[] >( '/pipelines', {
					sort: 'position',
					limit: 100,
				} )
			).data,
	} );
	const stages = useQuery( {
		queryKey: [ 'pipelines', pipeline, 'stages' ],
		enabled: '' !== pipeline,
		queryFn: async () =>
			(
				await api.get< Named[] >( '/pipeline_stages', {
					sort: 'position',
					limit: 100,
					filter: JSON.stringify( {
						and: [
							{ field: 'pipeline', op: 'eq', value: pipeline },
						],
					} ),
				} )
			).data,
	} );

	const move = async () => {
		setBusy( true );
		try {
			await api.post( `/deals/${ deal.uid }/move`, { stage } );
			toast.success( __( 'Moved.', 'cliezoo' ) );
			onMoved();
			onClose();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Dialog
			isOpen
			onOpenChange={ ( open: boolean ) => ! open && onClose() }
			title={ sprintf(
				/* translators: %s: a deal. */
				__( 'Move %s to another pipeline', 'cliezoo' ),
				String( deal.name ?? '' )
			) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						isDisabled={ '' === stage }
						onPress={ move }
					>
						{ __( 'Move it', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="flex flex-col gap-3">
				<Select
					label={ __( 'Pipeline', 'cliezoo' ) }
					selectedKey={ pipeline || null }
					onSelectionChange={ ( key ) => {
						setPipeline( String( key ?? '' ) );
						setStage( '' );
					} }
					items={ ( pipelines.data ?? [] ).map( ( one ) => ( {
						id: one.uid,
						label: one.name,
					} ) ) }
				/>
				{ '' !== pipeline && (
					<Select
						label={ __( 'Stage', 'cliezoo' ) }
						selectedKey={ stage || null }
						onSelectionChange={ ( key ) =>
							setStage( String( key ?? '' ) )
						}
						items={ ( stages.data ?? [] ).map( ( one ) => ( {
							id: one.uid,
							label: one.name,
						} ) ) }
					/>
				) }
			</div>
		</Dialog>
	);
}
