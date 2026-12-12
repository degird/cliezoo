/**
 * Where a form's tasks go: a board, and one of its lists.
 */
import { __ } from '@wordpress/i18n';
import { api, useQuery } from '@cliezoo/data';
import { Select } from '@cliezoo/ui';
import { FieldInput } from '../../packages/app/form/FieldInput';

type List = { uid: string; name: string };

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

export function TaskPlace( {
	board,
	list,
	onChange,
}: {
	board: string;
	list: string;
	onChange: ( board: string, list: string ) => void;
} ) {
	const lists = useQuery< List[] >( {
		queryKey: [ 'boards', board, 'lists' ],
		enabled: !! board,
		queryFn: async () =>
			( await api.get< { lists: List[] } >( `/boards/${ board }/lists` ) )
				.data.lists,
	} );

	return (
		<div className="flex flex-col gap-2">
			<FieldInput
				field={ {
					key: 'board',
					label: __( 'On the board', 'cliezoo' ),
					type: 'ref',
					ref: 'boards',
				} }
				value={ board || null }
				onChange={ ( picked: unknown ) =>
					uidOf( picked ) && onChange( uidOf( picked ), '' )
				}
			/>
			{ !! board && !! lists.data?.length && (
				<Select
					label={ __( 'In the list', 'cliezoo' ) }
					selectedKey={ list || 'first' }
					onSelectionChange={ ( key ) =>
						onChange( board, 'first' === key ? '' : String( key ) )
					}
					items={ [
						{
							id: 'first',
							label: __( 'The board’s first list', 'cliezoo' ),
						},
						...lists.data.map( ( one ) => ( {
							id: one.uid,
							label: one.name,
						} ) ),
					] }
				/>
			) }
		</div>
	);
}
