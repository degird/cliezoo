/**
 * Deleting a project, board, folder or deal asks what happens to what is
 * inside it (E-0189): each kind goes to the trash with it, or stays — where
 * it is, one folder up, or on the board chosen. Nothing is left pointing at
 * something in the trash, and all of it can come back.
 */
import { useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { api, useQuery, type ApiError } from '@cliezoo/data';
import {
	Button,
	Checkbox,
	Dialog,
	ErrorState,
	Select,
	Skeleton,
	toast,
} from '@cliezoo/ui';

interface Inside {
	kind: string;
	label: string;
	count: number;
	/** What happens to it when it is not chosen. */
	keep: 'stay' | 'up' | 'move';
}

/**
 * What happens to a kind left behind, in words.
 *
 * @param keep stay | up | move.
 */
function keptAs( keep: Inside[ 'keep' ] ): string {
	switch ( keep ) {
		case 'up':
			return __(
				'If not, they move up into the folder above.',
				'cliezoo'
			);
		case 'move':
			return __(
				'If not, they move to the board you choose.',
				'cliezoo'
			);
		default:
			return __( 'If not, they stay where they are.', 'cliezoo' );
	}
}

export function DeleteWithChildren( {
	type,
	uid,
	name,
	onClose,
	onDeleted,
}: {
	type: 'projects' | 'boards' | 'folders' | 'deals';
	uid: string;
	name: string;
	onClose: () => void;
	onDeleted: () => void;
} ) {
	const [ chosen, setChosen ] = useState< string[] >( [] );
	const [ moveTo, setMoveTo ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const inside = useQuery( {
		queryKey: [ 'children', type, uid ],
		queryFn: async () =>
			( await api.get< Inside[] >( `/children/${ type }/${ uid }` ) )
				.data,
	} );
	// A board's tasks need another board when they do not go with it.
	const needsBoard = ( inside.data ?? [] ).some(
		( one ) => 'move' === one.keep && ! chosen.includes( one.kind )
	);
	const boards = useQuery( {
		queryKey: [ 'boards', 'list', { picker: true } ],
		enabled: needsBoard,
		queryFn: async () =>
			(
				await api.get< Array< { uid: string; name: string } > >(
					'/boards',
					{ limit: 200, fields: 'uid,name' }
				)
			).data,
	} );

	const go = async () => {
		setBusy( true );
		try {
			const result = (
				await api.post< { kept: Record< string, number > } >(
					`/children/${ type }/${ uid }/trash`,
					{
						with: chosen,
						...( needsBoard && moveTo ? { move_to: moveTo } : {} ),
					}
				)
			).data;
			toast.success(
				__(
					'In the trash. It can be brought back from the Library.',
					'cliezoo'
				)
			);
			const kept = Object.values( result.kept ?? {} ).reduce(
				( sum, n ) => sum + n,
				0
			);
			if ( kept > 0 ) {
				toast.info(
					sprintf(
						/* translators: %d: how many records stayed. */
						_n(
							'%d thing stayed where it is: you may not delete it.',
							'%d things stayed where they are: you may not delete them.',
							kept,
							'cliezoo'
						),
						kept
					)
				);
			}
			onDeleted();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
			setBusy( false );
		}
	};

	return (
		<Dialog
			isOpen
			role="alertdialog"
			onOpenChange={ ( open ) => ! open && onClose() }
			title={ sprintf(
				/* translators: %s: the name of what is being deleted. */
				__( 'Move %s to the trash?', 'cliezoo' ),
				name
			) }
			description={ __(
				'Choose what goes with it. All of it can be brought back from the trash.',
				'cliezoo'
			) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="danger"
						isPending={ busy }
						isDisabled={
							! inside.data || ( needsBoard && ! moveTo )
						}
						onPress={ go }
					>
						{ __( 'Move to trash', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			{ inside.isPending && <Skeleton className="h-20" /> }
			{ inside.isError && (
				<ErrorState
					error={ inside.error }
					title={ __(
						'What is inside could not be listed.',
						'cliezoo'
					) }
					onRetry={ () => inside.refetch() }
				/>
			) }
			{ !! inside.data && ! inside.data.length && (
				<p className="text-sm text-muted">
					{ __( 'There is nothing inside it.', 'cliezoo' ) }
				</p>
			) }
			{ !! inside.data?.length && (
				<fieldset className="space-y-3">
					<legend className="mb-1 text-sm font-medium text-fg">
						{ __( 'Put these in the trash too', 'cliezoo' ) }
					</legend>
					{ inside.data.map( ( one ) => (
						<div key={ one.kind }>
							<Checkbox
								isSelected={ chosen.includes( one.kind ) }
								onChange={ ( on: boolean ) =>
									setChosen( ( now ) =>
										on
											? [ ...now, one.kind ]
											: now.filter(
													( kind ) =>
														kind !== one.kind
												)
									)
								}
							>
								{ sprintf(
									/* translators: 1: a kind of record, 2: how many. */
									__( '%1$s (%2$d)', 'cliezoo' ),
									one.label,
									one.count
								) }
							</Checkbox>
							<p className="ms-6 text-xs text-muted">
								{ keptAs( one.keep ) }
							</p>
						</div>
					) ) }
				</fieldset>
			) }
			{ needsBoard && (
				<Select
					className="mt-3"
					label={ __( 'Move its tasks to', 'cliezoo' ) }
					placeholder={ __( 'Choose a board', 'cliezoo' ) }
					items={ ( boards.data ?? [] )
						.filter( ( one ) => one.uid !== uid )
						.map( ( one ) => ( {
							id: one.uid,
							label: one.name,
						} ) ) }
					selectedKey={ moveTo || null }
					onSelectionChange={ ( key ) =>
						setMoveTo( String( key ?? '' ) )
					}
				/>
			) }
		</Dialog>
	);
}
