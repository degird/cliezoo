/**
 * Docs: every doc the reader may open, as the tree they sit in, with the
 * standard procedures a click away (and the views an add-on adds).
 */
import { useMemo, useState } from 'react';
import { useCreating } from '../../packages/app/useAskedToCreate';
import { __, sprintf } from '@wordpress/i18n';
import { Plus } from 'lucide-react';
import { can, getBoot } from '@cliezoo/data';
import {
	Button,
	EmptyState,
	ErrorState,
	SearchField,
	Select,
	Skeleton,
} from '@cliezoo/ui';
import { PageHeader } from '../../shell/Page';
import { buildTree, useDocTree, type TreeRow } from './bits';
import { docsViews } from './views';
import { Slot } from '../../packages/app/slot';
import { DocList } from './DocList';
import { DocTree } from './DocTree';
import { NewDocDialog } from './NewDoc';

type View = string;

const OPEN_KEY = 'cliezoo:docs:open';

/**
 * Which docs are open in the tree, kept in this browser.
 */
function readOpen(): Set< string > {
	try {
		return new Set(
			JSON.parse( window.localStorage.getItem( OPEN_KEY ) ?? '[]' )
		);
	} catch {
		return new Set();
	}
}

/**
 * Why the list is empty, said of whatever is actually narrowing it.
 *
 * @param q   What has been typed, lower-cased and trimmed.
 * @param tag The tag picked, if any.
 */
export function narrowingNote( q: string, tag: string ): string {
	if ( q && tag ) {
		return sprintf(
			/* translators: 1: what was typed, 2: a tag name. */
			__( 'Nothing matches “%1$s” with the tag “%2$s”.', 'cliezoo' ),
			q,
			tag
		);
	}
	if ( tag ) {
		return sprintf(
			/* translators: %s: a tag name. */
			__( 'Nothing here has the tag “%s”.', 'cliezoo' ),
			tag
		);
	}
	return sprintf(
		/* translators: %s: what was typed. */
		__( 'Nothing matches “%s”.', 'cliezoo' ),
		q
	);
}

/**
 * What an empty docs list says: why it is empty, or what docs are for.
 *
 * @param q    What has been typed, lower-cased and trimmed.
 * @param tag  The tag picked, if any.
 * @param view Which docs are being shown.
 */
export function emptyNote( q: string, tag: string, view: View ): string {
	if ( q || tag ) {
		return narrowingNote( q, tag );
	}
	const added = docsViews().find( ( one ) => one.id === view );
	return added
		? added.note
		: __(
				'Start one from a template: a standard procedure, meeting notes, a project brief…',
				'cliezoo'
			);
}

export default function DocsScreen() {
	const user = getBoot().user;
	const writer = can.write( user );
	const tree = useDocTree();
	const [ view, setView ] = useState< View >( 'all' );
	const [ query, setQuery ] = useState( '' );
	const [ tag, setTag ] = useState( '' );
	const [ open, setOpen ] = useState( readOpen );
	const [ starting, setStarting ] = useCreating< Record<
		string,
		string
	> | null >( {}, null );

	const rows = useMemo( () => tree.data?.docs ?? [], [ tree.data ] );
	const nested = useMemo( () => buildTree( rows ), [ rows ] );
	const titles = useMemo(
		() => new Map( rows.map( ( row ) => [ row.uid, row.title ] ) ),
		[ rows ]
	);
	const added = docsViews().find( ( one ) => one.id === view );

	const toggle = ( uid: string ) =>
		setOpen( ( now ) => {
			const next = new Set( now );
			if ( next.has( uid ) ) {
				next.delete( uid );
			} else {
				next.add( uid );
			}
			try {
				window.localStorage.setItem(
					OPEN_KEY,
					JSON.stringify( [ ...next ] )
				);
			} catch {
				// Not kept: the tree opens as it was only for this visit.
			}
			return next;
		} );

	const allTags = [
		...new Set( rows.flatMap( ( row ) => row.tags ?? [] ) ),
	].sort();
	const q = query.trim().toLowerCase();
	const shown: TreeRow[] = rows
		.filter( ( row ) => {
			if ( 'sop' === view && ! row.is_sop ) {
				return false;
			}
			if (
				added &&
				! added.shows( row as TreeRow & Record< string, unknown > )
			) {
				return false;
			}
			if ( tag && ! ( row.tags ?? [] ).includes( tag ) ) {
				return false;
			}
			return ! q || row.title.toLowerCase().includes( q );
		} )
		.sort( ( a, b ) =>
			added?.sort
				? added.sort(
						a as TreeRow & Record< string, unknown >,
						b as TreeRow & Record< string, unknown >
					)
				: b.updated_at.localeCompare( a.updated_at )
		);

	const views: Array< [ View, string ] > = [
		[ 'all', __( 'Recently updated', 'cliezoo' ) ],
		[ 'sop', __( 'Standard procedures', 'cliezoo' ) ],
		...docsViews().map( ( one ): [ View, string ] => [
			one.id,
			one.label,
		] ),
	];

	return (
		<>
			<PageHeader
				title={ __( 'Docs', 'cliezoo' ) }
				actions={
					<>
						<Slot name="docs.toolbar" variant="chip" />
						{ writer && (
							<Button
								variant="primary"
								icon={ <Plus size={ 15 } aria-hidden="true" /> }
								onPress={ () => setStarting( {} ) }
							>
								{ __( 'New doc', 'cliezoo' ) }
							</Button>
						) }
					</>
				}
			/>
			<div className="flex flex-col gap-4 p-4 md:flex-row">
				{ /*
				 * A third of the row at most. w-64 is sixteen rem, so
				 * somebody who has doubled their text size has a 512px
				 * sidebar on a 1280px screen and a list squeezed into
				 * what is left — which is how a doc's title came out one
				 * letter wide at 200%.
				 */ }
				<nav
					aria-label={ __( 'All docs', 'cliezoo' ) }
					className="min-w-0 md:w-64 md:max-w-[33%] md:shrink-0"
				>
					{ tree.isPending && <Skeleton className="h-40" /> }
					{ tree.isError && (
						<ErrorState
							error={ tree.error }
							onRetry={ () => tree.refetch() }
						/>
					) }
					{ tree.isSuccess && (
						<DocTree
							nodes={ nested }
							rows={ rows }
							open={ open }
							onToggle={ toggle }
							onAdd={ ( parent ) => setStarting( { parent } ) }
							canEdit={ writer }
						/>
					) }
					{ tree.data?.more && (
						<p className="mt-2 text-xs text-muted">
							{ __(
								'Showing the first 2,000 docs. Search to find the rest.',
								'cliezoo'
							) }
						</p>
					) }
				</nav>

				<section className="min-w-0 flex-1 space-y-3">
					<div className="flex flex-wrap items-center gap-2">
						<div
							role="group"
							aria-label={ __( 'Which docs', 'cliezoo' ) }
							className="flex flex-wrap gap-1"
						>
							{ views.map( ( [ id, label ] ) => (
								<Button
									key={ id }
									size="sm"
									variant={
										view === id ? 'primary' : 'ghost'
									}
									aria-pressed={ view === id }
									onPress={ () => setView( id ) }
								>
									{ label }
								</Button>
							) ) }
						</div>
						{ !! allTags.length && (
							<div className="w-40">
								<Select
									aria-label={ __( 'Tag', 'cliezoo' ) }
									items={ [
										{
											id: 'any',
											label: __( 'Any tag', 'cliezoo' ),
										},
										...allTags.map( ( one ) => ( {
											id: one,
											label: one,
										} ) ),
									] }
									selectedKey={ tag || 'any' }
									onSelectionChange={ ( key ) =>
										setTag(
											'any' === key ? '' : String( key )
										)
									}
								/>
							</div>
						) }
						<div className="ms-auto w-full sm:w-64">
							<SearchField
								label={ __( 'Find a doc', 'cliezoo' ) }
								value={ query }
								onChange={ setQuery }
							/>
						</div>
					</div>

					{ tree.isSuccess && ! shown.length && (
						<EmptyState
							title={
								// A tag narrows the list as surely as a
								// search does: "No docs yet" over a list
								// that has been narrowed blames the wrong
								// thing, and leaves no way back.
								q || tag
									? __( 'No docs match', 'cliezoo' )
									: ( added?.empty ??
										{
											all: __( 'No docs yet', 'cliezoo' ),
											sop: __(
												'No standard procedures yet',
												'cliezoo'
											),
										}[ view ] )
							}
							actions={
								( q || tag ) && (
									<Button
										size="sm"
										onPress={ () => {
											setQuery( '' );
											setTag( '' );
										} }
									>
										{ __(
											'Clear what is narrowing this',
											'cliezoo'
										) }
									</Button>
								)
							}
						>
							{ emptyNote( q, tag, view ) }
						</EmptyState>
					) }

					{ !! shown.length && (
						<DocList
							rows={ shown }
							titles={ titles }
							numbered={ 'sop' === view }
							writer={ writer }
						/>
					) }
				</section>
			</div>
			<NewDocDialog
				key={ starting ? JSON.stringify( starting ) : 'shut' }
				isOpen={ null !== starting }
				onOpenChange={ ( isOpen ) => ! isOpen && setStarting( null ) }
				fixed={ starting ?? {} }
			/>
		</>
	);
}
