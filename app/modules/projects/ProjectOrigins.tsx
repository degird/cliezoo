/**
 * Where a project came from: the deal that was won, and the quote, proposal
 * or contract that was agreed.
 *
 * Both already point at the project — a won deal and an accepted document
 * each say which project they became — and the project page said nothing of
 * either, so "what did we agree to?" meant going looking. Each is asked for
 * as the reader may see it; a kind they may not open, or a module switched
 * off, is simply not listed.
 */
import { __ } from '@wordpress/i18n';
import { api, can, getBoot, useModule, useQuery } from '@cliezoo/data';
import { RouterLink } from '../../packages/app';
import { RailPanel } from '../../packages/app/record/RecordScreen';

type Row = { uid: string; name?: string; number?: string; kind?: string };

function useOfProject( entity: string, project: string, on: boolean ) {
	return useQuery( {
		queryKey: [ entity, 'of-project', project ],
		enabled: on,
		retry: false,
		queryFn: async () =>
			(
				await api.get< Row[] >( `/${ entity }`, {
					filter: JSON.stringify( {
						and: [ { field: 'project', op: 'eq', value: project } ],
					} ),
					limit: 10,
				} )
			).data,
	} );
}

export function ProjectOrigins( { uid }: { uid: string } ) {
	const user = getBoot().user;
	const deals = useOfProject(
		'deals',
		uid,
		useModule( 'deals' ) && can.see( user, 'deals' )
	);
	const documents = useOfProject(
		'documents',
		uid,
		useModule( 'documents' ) && can.see( user, 'documents' )
	);
	const found = [
		...( deals.data ?? [] ).map( ( row ) => ( {
			key: `deal:${ row.uid }`,
			to: `/deals/${ row.uid }`,
			label: String( row.name ?? '' ),
			what: __( 'Deal', 'cliezoo' ),
		} ) ),
		...( documents.data ?? [] ).map( ( row ) => ( {
			key: `doc:${ row.uid }`,
			to: `/documents/${ row.uid }`,
			label: [ row.number, row.name ].filter( Boolean ).join( ' · ' ),
			what: String( row.kind ?? __( 'Document', 'cliezoo' ) ),
		} ) ),
	];
	if ( ! found.length ) {
		return null;
	}
	return (
		<RailPanel title={ __( 'Where it came from', 'cliezoo' ) }>
			<ul className="space-y-1.5">
				{ found.map( ( one ) => (
					<li key={ one.key } className="flex items-baseline gap-2">
						<span className="shrink-0 text-xs capitalize text-muted">
							{ one.what }
						</span>
						<RouterLink
							to={ one.to }
							className="min-w-0 truncate text-fg hover:underline"
						>
							{ one.label }
						</RouterLink>
					</li>
				) ) }
			</ul>
		</RailPanel>
	);
}

export default ProjectOrigins;
