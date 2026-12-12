/**
 * Two things done to a deal straight from its row: book a meeting about it,
 * and write down a to-do on it.
 *
 * Both are the ordinary records — a meeting that names the deal, a to-do on
 * the deal — so they turn up on the deal's own tabs and wherever else those
 * records are listed. The row only saves opening the deal first.
 */
import { useState } from 'react';
import { useNavigate } from '@tanstack/react-router';
import { __, sprintf } from '@wordpress/i18n';
import { api, type ApiError, useQueryClient } from '@cliezoo/data';
import { Button, Dialog, TextField, toast } from '@cliezoo/ui';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { MoveToPipeline } from './MoveToPipeline';

type Deal = {
	uid: string;
	name?: unknown;
	client?: { uid?: string } | null;
};

/**
 * The row's extra acts, and the dialogs they open.
 *
 * @return `extras` for EntityList's rowExtras, and `dialogs` to render.
 */
export function useDealRowActions() {
	const queries = useQueryClient();
	const [ meeting, setMeeting ] = useState< Deal | null >( null );
	const [ todo, setTodo ] = useState< Deal | null >( null );
	const [ moving, setMoving ] = useState< Deal | null >( null );
	const navigate = useNavigate();

	// A copy to sell the same again, opened straight away.
	const duplicate = async ( deal: Deal ) => {
		try {
			const { data } = await api.post< { uid: string } >(
				`/deals/${ deal.uid }/duplicate`
			);
			await queries.invalidateQueries( { queryKey: [ 'deals' ] } );
			navigate( { to: `/deals/${ data.uid }` } );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};
	const [ title, setTitle ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const extras = ( row: Record< string, unknown > ) => {
		const deal = row as unknown as Deal;
		return [
			{
				id: 'meeting',
				label: __( 'Add a meeting', 'cliezoo' ),
				run: () => setMeeting( deal ),
			},
			{
				id: 'duplicate',
				label: __( 'Duplicate', 'cliezoo' ),
				run: () => duplicate( deal ),
			},
			{
				id: 'pipeline',
				label: __( 'Move to another pipeline', 'cliezoo' ),
				run: () => setMoving( deal ),
			},
			{
				id: 'todo',
				label: __( 'New to-do', 'cliezoo' ),
				run: () => {
					setTitle( '' );
					setTodo( deal );
				},
			},
		];
	};

	const addTodo = async () => {
		if ( ! todo || ! title.trim() ) {
			return;
		}
		setBusy( true );
		try {
			await api.post( '/todos', {
				object_type: 'deals',
				object: todo.uid,
				title: title.trim(),
			} );
			await queries.invalidateQueries( { queryKey: [ 'todos' ] } );
			toast.success( __( 'To-do added.', 'cliezoo' ) );
			setTodo( null );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const dialogs = (
		<>
			{ !! moving && (
				<MoveToPipeline
					deal={ moving }
					onClose={ () => setMoving( null ) }
					onMoved={ () =>
						queries.invalidateQueries( { queryKey: [ 'deals' ] } )
					}
				/>
			) }
			<Dialog
				isOpen={ !! meeting }
				onOpenChange={ ( open: boolean ) =>
					! open && setMeeting( null )
				}
				title={ sprintf(
					/* translators: %s: a deal. */
					__( 'A meeting about %s', 'cliezoo' ),
					String( meeting?.name ?? '' )
				) }
			>
				{ !! meeting && (
					<RecordForm
						entity="meetings"
						sections={ [
							{
								title: __( 'The meeting', 'cliezoo' ),
								fields: [
									'title',
									'starts_at',
									'minutes',
									'place',
									'place_detail',
									'agenda',
								],
							},
						] }
						fixed={ {
							deal: meeting.uid,
							...( meeting.client?.uid
								? { client: meeting.client.uid }
								: {} ),
						} }
						custom={ false }
						submitLabel={ __( 'Book it', 'cliezoo' ) }
						onCancel={ () => setMeeting( null ) }
						onSaved={ () => {
							toast.success( __( 'Meeting booked.', 'cliezoo' ) );
							queries.invalidateQueries( {
								queryKey: [ 'meetings' ],
							} );
							setMeeting( null );
						} }
					/>
				) }
			</Dialog>
			<Dialog
				isOpen={ !! todo }
				onOpenChange={ ( open: boolean ) => ! open && setTodo( null ) }
				title={ sprintf(
					/* translators: %s: a deal. */
					__( 'A to-do on %s', 'cliezoo' ),
					String( todo?.name ?? '' )
				) }
				footer={ ( close ) => (
					<>
						<Button variant="ghost" onPress={ close }>
							{ __( 'Cancel', 'cliezoo' ) }
						</Button>
						<Button
							variant="primary"
							isPending={ busy }
							isDisabled={ ! title.trim() }
							onPress={ addTodo }
						>
							{ __( 'Add it', 'cliezoo' ) }
						</Button>
					</>
				) }
			>
				<TextField
					label={ __( 'What needs doing', 'cliezoo' ) }
					value={ title }
					onChange={ setTitle }
				/>
			</Dialog>
		</>
	);

	return { extras, dialogs };
}
