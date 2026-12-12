/**
 * Moving a task somewhere else: another board or list, or inside another
 * task as a subtask.
 */
import { useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { api, useQuery, type ApiError } from '@cliezoo/data';
import { Alert, Button, Dialog, toast } from '@cliezoo/ui';
import { FieldInput } from '../../packages/app/form/FieldInput';
import type { TaskRow } from './TaskCard';

/**
 * The uid inside a chip or a plain uid.
 *
 * @param value A chip or a uid.
 */
const uidOf = ( value: unknown ): string =>
	value && 'object' === typeof value
		? String( ( value as { uid?: string } ).uid ?? '' )
		: String( value ?? '' );

/**
 * Where to move a task to.
 *
 * @param root0         Props.
 * @param root0.uid     The task.
 * @param root0.board   The board it is on now.
 * @param root0.mode    What is being chosen: a board and list, or a parent.
 * @param root0.onClose Closes it.
 * @param root0.onMoved Called once it has moved.
 */
export function TaskMoveDialog( {
	uid,
	board,
	mode,
	onClose,
	onMoved,
}: {
	uid: string;
	board: string;
	mode: 'board' | 'parent';
	onClose: () => void;
	onMoved: () => void;
} ) {
	const [ where, setWhere ] = useState< unknown >( board || null );
	const [ list, setList ] = useState< unknown >( null );
	const [ parent, setParent ] = useState< unknown >( null );
	const [ busy, setBusy ] = useState( false );
	const target = uidOf( where );

	// The same ask the overlay makes, so opening this from a card costs
	// nothing. What it is here for is the count below: a move carries the
	// whole tree under the task, and nothing said so.
	const task = useQuery( {
		queryKey: [ 'tasks', 'one', uid ],
		queryFn: async () =>
			( await api.get< TaskRow >( `/tasks/${ uid }` ) ).data,
	} );
	const carried = task.data?.subtree ?? 0;
	const client = task.data?.client?.label ?? '';
	// The board it is on, as a chip with its name once the task is read. A
	// bare uid is chosen only if it is in the picker's first page, which on
	// a site with more boards than that it is not, and the picker said
	// "Select an item" for the board the task was plainly on.
	const now =
		where === board && task.data?.board?.uid === board
			? task.data.board
			: where;

	const save = async () => {
		setBusy( true );
		try {
			await api.patch(
				`/tasks/${ uid }`,
				'parent' === mode
					? { parent: uidOf( parent ) }
					: {
							board: target,
							...( uidOf( list ) ? { list: uidOf( list ) } : {} ),
							parent: null,
						}
			);
			toast.success(
				'parent' === mode
					? __( 'It is a subtask now.', 'cliezoo' )
					: __( 'Moved.', 'cliezoo' )
			);
			onMoved();
			onClose();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const ready =
		'parent' === mode
			? !! uidOf( parent ) && uidOf( parent ) !== uid
			: !! target && ( target !== board || !! uidOf( list ) );

	return (
		<Dialog
			isOpen
			onOpenChange={ ( open ) => ! open && onClose() }
			size="sm"
			title={
				'parent' === mode
					? __( 'Make it a subtask', 'cliezoo' )
					: __( 'Move it', 'cliezoo' )
			}
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						isDisabled={ ! ready }
						onPress={ save }
					>
						{ 'parent' === mode
							? __( 'Put it inside', 'cliezoo' )
							: __( 'Move it', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="space-y-4">
				{ 'parent' === mode ? (
					<FieldInput
						field={ {
							key: 'parent',
							label: __( 'The task it is part of', 'cliezoo' ),
							type: 'ref',
							ref: 'tasks',
							required: true,
						} }
						value={ parent }
						onChange={ setParent }
						refQuery={ {
							filter: JSON.stringify( {
								and: [
									{ field: 'board', op: 'eq', value: board },
									{ field: 'parent', op: 'empty' },
								],
							} ),
						} }
					/>
				) : (
					<>
						<FieldInput
							field={ {
								key: 'board',
								label: __( 'Board', 'cliezoo' ),
								type: 'ref',
								ref: 'boards',
								required: true,
							} }
							value={ now }
							onChange={ ( value ) => {
								setWhere( value );
								setList( null );
							} }
						/>
						{ !! target && (
							<FieldInput
								key={ target }
								field={ {
									key: 'list',
									label: __( 'List', 'cliezoo' ),
									type: 'ref',
									ref: 'board_lists',
									help: __(
										'Left empty, it goes in the first list.',
										'cliezoo'
									),
								} }
								value={ list }
								onChange={ setList }
								refQuery={ {
									filter: JSON.stringify( {
										field: 'board',
										op: 'eq',
										value: target,
									} ),
									sort: 'position',
								} }
							/>
						) }
						{ /*
						   A move is not only this card: everything under it
						   follows, and picks up the new board's client and
						   sharing on the way. Said before the move, not
						   discovered afterwards by whoever can no longer
						   find their subtasks.
						 */ }
						{ carried > 0 && !! target && target !== board && (
							<Alert
								tone="warning"
								title={ sprintf(
									/* translators: %d: how many subtasks there are. */
									_n(
										'%d subtask moves with it',
										'%d subtasks move with it',
										carried,
										'cliezoo'
									),
									carried
								) }
							>
								{ client
									? sprintf(
											/* translators: %s: the client the task belongs to now. */
											__(
												'They belong to %s now. On the new board they take its project, client and sharing, so who can see them changes too.',
												'cliezoo'
											),
											client
										)
									: __(
											'On the new board they take its project, client and sharing, so who can see them changes too.',
											'cliezoo'
										) }
							</Alert>
						) }
					</>
				) }
			</div>
		</Dialog>
	);
}
