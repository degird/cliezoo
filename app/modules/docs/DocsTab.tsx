/**
 * The docs of one client, project or task — on its page, with a way to
 * start another.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { Link } from '@tanstack/react-router';
import { FileText, Plus } from 'lucide-react';
import { api, can, getBoot, useQuery } from '@cliezoo/data';
import { Button, ErrorState, Skeleton } from '@cliezoo/ui';
import { untitled, type DocRow } from './bits';
import { NewDocDialog } from './NewDoc';

const KEY: Record< string, string > = {
	clients: 'client',
	projects: 'project',
	tasks: 'task',
};

export default function DocsTab( {
	type,
	record,
	uid: given,
}: {
	type: string;
	record?: Record< string, unknown >;
	uid?: string;
} ) {
	const uid = given ?? String( record?.uid ?? '' );
	const key = KEY[ type ] ?? 'project';
	const [ starting, setStarting ] = useState( false );
	const writer =
		can.write( getBoot().user ) && 'staff' === getBoot().user?.kind;
	const docs = useQuery( {
		queryKey: [ 'docs', 'of', type, uid ],
		enabled: !! uid,
		queryFn: async () =>
			(
				await api.get< DocRow[] >( '/docs', {
					limit: 100,
					sort: '-updated_at',
					fields: 'uid,title,icon,updated_at,is_sop',
					filter: JSON.stringify( {
						field: key,
						op: 'eq',
						value: uid,
					} ),
				} )
			).data,
	} );
	const compact = 'tasks' === type;

	return (
		<section aria-label={ __( 'Docs', 'cliezoo' ) } className="space-y-2">
			<div className="flex items-center justify-between gap-2">
				{ compact ? (
					<h3 className="text-sm font-semibold text-fg">
						{ __( 'Docs', 'cliezoo' ) }
					</h3>
				) : (
					<span />
				) }
				{ writer && (
					<Button
						size="sm"
						variant={ compact ? 'ghost' : 'primary' }
						icon={ <Plus size={ 14 } aria-hidden="true" /> }
						onPress={ () => setStarting( true ) }
					>
						{ __( 'New doc', 'cliezoo' ) }
					</Button>
				) }
			</div>
			{ docs.isPending && <Skeleton className="h-12" /> }
			{ docs.isError && (
				<ErrorState
					error={ docs.error }
					onRetry={ () => docs.refetch() }
				/>
			) }
			{ docs.isSuccess && ! docs.data.length && (
				<p className="text-sm text-muted">
					{ __( 'No docs yet.', 'cliezoo' ) }
				</p>
			) }
			{ !! docs.data?.length && (
				<ul className="divide-y divide-line rounded-lg border border-line">
					{ docs.data.map( ( one ) => (
						<li key={ one.uid }>
							<Link
								to="/docs/$uid"
								params={ { uid: one.uid } }
								className="flex items-center gap-2 px-3 py-2 text-sm text-fg hover:bg-sunken"
							>
								{ one.icon ? (
									<span aria-hidden="true">{ one.icon }</span>
								) : (
									<FileText
										size={ 15 }
										className="text-muted"
										aria-hidden="true"
									/>
								) }
								<span className="truncate">
									{ one.title || untitled() }
								</span>
							</Link>
						</li>
					) ) }
				</ul>
			) }
			{ writer && (
				<NewDocDialog
					key={ starting ? 'open' : 'shut' }
					isOpen={ starting }
					onOpenChange={ setStarting }
					fixed={ { [ key ]: uid } }
				/>
			) }
		</section>
	);
}
