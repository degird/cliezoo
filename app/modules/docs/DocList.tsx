/**
 * Docs as a list: number, name, where each sits, its tags — and, on each
 * row, a look without leaving the list, sharing, and the trash.
 */
import { Suspense, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Link } from '@tanstack/react-router';
import { Eye, Share2, Trash2 } from 'lucide-react';
import {
	api,
	formatRelative,
	getBoot,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Badge,
	ConfirmDialog,
	ErrorState,
	IconButton,
	Sheet,
	Skeleton,
	toast,
} from '@cliezoo/ui';
import { ShareDialog } from '../../packages/app';
import { recordPath } from '../../packages/app/registry';
import { Slot } from '../../packages/app/slot';
import { untitled, useDocPage, type TreeRow } from './bits';
import { DocView } from './render';

/**
 * A doc, read, in a side panel.
 *
 * @param root0     Props.
 * @param root0.uid The doc.
 */
function Preview( { uid }: { uid: string } ) {
	const page = useDocPage( uid );
	if ( page.isError ) {
		return (
			<ErrorState error={ page.error } onRetry={ () => page.refetch() } />
		);
	}
	if ( ! page.data ) {
		return <Skeleton className="h-64" />;
	}
	const { appUrl, pretty } = getBoot().routes;
	return (
		<div className="space-y-3">
			{ !! page.data.doc.description && (
				<p className="text-sm text-muted">
					{ page.data.doc.description }
				</p>
			) }
			<DocView
				doc={ page.data.doc.content }
				context={ {
					media: page.data.media,
					synced: page.data.synced,
					path: ( kind, id ) => {
						const path = recordPath( kind, id );
						if ( ! path ) {
							return '#';
						}
						return pretty
							? appUrl.replace( /\/$/, '' ) + path
							: `${ appUrl }#${ path }`;
					},
				} }
			/>
		</div>
	);
}

export function DocList( {
	rows,
	titles,
	numbered,
	writer,
}: {
	rows: TreeRow[];
	titles: Map< string, string >;
	/** Show each doc's number first, as a procedure list does. */
	numbered: boolean;
	writer: boolean;
} ) {
	const queries = useQueryClient();
	const [ previewing, setPreviewing ] = useState< TreeRow | null >( null );
	const [ sharing, setSharing ] = useState< TreeRow | null >( null );
	const [ trashing, setTrashing ] = useState< TreeRow | null >( null );

	return (
		<>
			<ul className="divide-y divide-line rounded-lg border border-line bg-bg">
				{ rows.slice( 0, 300 ).map( ( row ) => (
					<li
						key={ row.uid }
						className="group flex flex-wrap items-center gap-1 pe-2 hover:bg-sunken"
					>
						<Link
							to="/docs/$uid"
							params={ { uid: row.uid } }
							className="flex min-w-0 flex-1 items-center gap-3 px-3 py-2.5"
						>
							{ numbered && !! row.number && (
								<span className="w-16 shrink-0 font-mono text-xs text-muted">
									{ row.number }
								</span>
							) }
							<span
								aria-hidden="true"
								className="w-5 text-center"
							>
								{ row.icon || '📄' }
							</span>
							<span className="min-w-0 flex-1">
								<span className="block truncate text-sm font-medium text-fg">
									{ row.title || untitled() }
								</span>
								{ row.parent && titles.has( row.parent ) && (
									<span className="block truncate text-xs text-muted">
										{ sprintf(
											/* translators: %s: a doc's title. */
											__( 'In %s', 'cliezoo' ),
											titles.get( row.parent ) ||
												untitled()
										) }
									</span>
								) }
							</span>
							{ /*
							 * Room for the title first. A badge does not
							 * wrap inside itself, so without leave to
							 * shrink this group sets the row's smallest
							 * width — and at twice the text size that was
							 * wider than the list it sits in.
							 */ }
							<span className="hidden min-w-0 shrink flex-wrap justify-end gap-1 overflow-hidden md:flex">
								{ ( row.tags ?? [] )
									.slice( 0, 3 )
									.map( ( tag ) => (
										<Badge key={ tag } tone="neutral">
											{ tag }
										</Badge>
									) ) }
								{ row.is_sop && ! numbered && (
									<Badge tone="accent">
										{ __( 'SOP', 'cliezoo' ) }
									</Badge>
								) }
								{ /* What an add-on says of it (its knowledge base category). */ }
								<Slot
									name="doc.row-badges"
									badge={ false }
									props={ { row } }
								/>
							</span>
							<span className="hidden shrink-0 text-xs text-muted sm:block">
								{ formatRelative( row.updated_at ) }
							</span>
						</Link>
						<IconButton
							size="sm"
							variant="ghost"
							label={ sprintf(
								/* translators: %s: a doc's title. */
								__( 'Preview %s', 'cliezoo' ),
								row.title || untitled()
							) }
							icon={ <Eye size={ 15 } aria-hidden="true" /> }
							onPress={ () => setPreviewing( row ) }
						/>
						{ writer && (
							<>
								<IconButton
									size="sm"
									variant="ghost"
									label={ sprintf(
										/* translators: %s: a doc's title. */
										__( 'Share %s', 'cliezoo' ),
										row.title || untitled()
									) }
									icon={
										<Share2
											size={ 15 }
											aria-hidden="true"
										/>
									}
									onPress={ () => setSharing( row ) }
								/>
								<IconButton
									size="sm"
									variant="ghost"
									label={ sprintf(
										/* translators: %s: the name of the record being moved. */
										__( 'Move %s to the trash', 'cliezoo' ),
										row.title || untitled()
									) }
									icon={
										<Trash2
											size={ 15 }
											aria-hidden="true"
										/>
									}
									onPress={ () => setTrashing( row ) }
								/>
							</>
						) }
					</li>
				) ) }
			</ul>
			{ rows.length > 300 && (
				<p className="text-xs text-muted">
					{ __(
						'Showing the first 300. Search to narrow the list.',
						'cliezoo'
					) }
				</p>
			) }

			<Sheet
				isOpen={ null !== previewing }
				onOpenChange={ ( open ) => ! open && setPreviewing( null ) }
				title={ previewing?.title || untitled() }
				width="xl"
				actions={
					previewing && (
						<Link
							to="/docs/$uid"
							params={ { uid: previewing.uid } }
							className="text-sm text-accent-fg hover:underline"
						>
							{ __( 'Open', 'cliezoo' ) }
						</Link>
					)
				}
			>
				{ previewing ? <Preview uid={ previewing.uid } /> : null }
			</Sheet>
			{ sharing && (
				<Suspense fallback={ null }>
					<ShareDialog
						type="docs"
						uid={ sharing.uid }
						isOpen
						onOpenChange={ () => setSharing( null ) }
					/>
				</Suspense>
			) }
			<ConfirmDialog
				isOpen={ null !== trashing }
				onOpenChange={ ( open ) => ! open && setTrashing( null ) }
				title={ __( 'Move this doc to the trash?', 'cliezoo' ) }
				description={ __(
					'Its pages stay, one level up. It can be restored from the trash.',
					'cliezoo'
				) }
				confirmLabel={ __( 'Move to trash', 'cliezoo' ) }
				onConfirm={ async () => {
					if ( ! trashing ) {
						return;
					}
					try {
						await api.delete( `/docs/${ trashing.uid }` );
						await queries.invalidateQueries( {
							queryKey: [ 'docs' ],
						} );
						toast.success( __( 'Moved to the trash.', 'cliezoo' ) );
					} catch ( error ) {
						toast.error( ( error as ApiError ).message );
					}
				} }
			/>
		</>
	);
}
