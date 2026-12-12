/**
 * The clients that are part of this one, put there from the company's own
 * page (F-0099): a group was built only from each child's edit form, by
 * picking "Part of" on every one of them.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Trash2 } from 'lucide-react';
import { api, useQuery, useQueryClient, type ApiError } from '@cliezoo/data';
import { Button, IconButton, Select, toast } from '@cliezoo/ui';

type Row = { uid: string; name: string; parent?: { uid?: string } | null };

export function GroupMembers( {
	client,
	canWrite,
}: {
	client: { uid: string; name?: string; parent?: unknown };
	canWrite: boolean;
} ) {
	const queries = useQueryClient();
	const [ adding, setAdding ] = useState( '' );
	const within = useQuery( {
		queryKey: [ 'clients', 'within', client.uid ],
		queryFn: async () =>
			(
				await api.get< Row[] >( '/clients', {
					limit: 200,
					filter: JSON.stringify( {
						and: [
							{ field: 'parent', op: 'eq', value: client.uid },
						],
					} ),
				} )
			).data,
	} );
	const others = useQuery( {
		queryKey: [ 'clients', 'list', { picker: true } ],
		enabled: canWrite,
		staleTime: 60_000,
		queryFn: async () =>
			( await api.get< Row[] >( '/clients', { limit: 200 } ) ).data,
	} );

	// A group is one level deep: a company that is part of another has no
	// clients of its own to show.
	if ( client.parent ) {
		return null;
	}
	const mine = within.data ?? [];

	const file = async ( uid: string, into: string | null ) => {
		try {
			await api.patch( `/clients/${ uid }`, { parent: into } );
			toast.success(
				into
					? __( 'Added to the group.', 'cliezoo' )
					: __( 'Taken out of the group.', 'cliezoo' )
			);
			setAdding( '' );
			await queries.invalidateQueries( { queryKey: [ 'clients' ] } );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	if ( ! mine.length && ! canWrite ) {
		return null;
	}
	const free = ( others.data ?? [] ).filter(
		( one ) =>
			one.uid !== client.uid &&
			! one.parent &&
			! mine.some( ( row ) => row.uid === one.uid )
	);
	return (
		<section className="rounded-lg border border-line bg-raised p-5">
			<h2 className="text-sm font-semibold text-fg">
				{ __( 'Companies in this group', 'cliezoo' ) }
			</h2>
			{ mine.length > 0 ? (
				<ul className="mt-2 divide-y divide-line">
					{ mine.map( ( row ) => (
						<li
							key={ row.uid }
							className="flex items-center gap-2 py-2 text-sm"
						>
							<span className="flex-1 text-fg">{ row.name }</span>
							{ canWrite && (
								<IconButton
									size="sm"
									label={ sprintf(
										/* translators: %s: a client's name. */
										__(
											'Take %s out of the group',
											'cliezoo'
										),
										row.name
									) }
									icon={
										<Trash2
											size={ 14 }
											aria-hidden="true"
										/>
									}
									onPress={ () => file( row.uid, null ) }
								/>
							) }
						</li>
					) ) }
				</ul>
			) : (
				<p className="mt-2 text-sm text-muted">
					{ __( 'None yet.', 'cliezoo' ) }
				</p>
			) }
			{ canWrite && free.length > 0 && (
				<div className="mt-3 flex flex-wrap items-end gap-2">
					<Select
						label={ __( 'Add a client to it', 'cliezoo' ) }
						className="min-w-48 flex-1"
						items={ free.map( ( one ) => ( {
							id: one.uid,
							label: one.name,
						} ) ) }
						selectedKey={ adding || null }
						onSelectionChange={ ( key ) =>
							setAdding( String( key ) )
						}
					/>
					<Button
						variant="secondary"
						isDisabled={ ! adding }
						onPress={ () => file( adding, client.uid ) }
					>
						{ __( 'Add', 'cliezoo' ) }
					</Button>
				</div>
			) }
		</section>
	);
}
