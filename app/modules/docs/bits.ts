/**
 * What the docs screens share: the shapes the server sends, the queries
 * for them, and the tree the docs sit in.
 */
import { __ } from '@wordpress/i18n';
import { api, useQuery } from '@cliezoo/data';

export interface Ref {
	uid: string;
	label: string;
}

/** A block of a doc, as the editor writes it. */
export interface DocNode {
	type: string;
	attrs?: Record< string, unknown >;
	content?: DocNode[];
	text?: string;
	marks?: Array< { type: string; attrs?: Record< string, unknown > } >;
}

export interface DocRow {
	uid: string;
	number?: string;
	title: string;
	description?: string | null;
	icon?: string | null;
	cover_file?: Ref | null;
	content?: DocNode | null;
	parent?: Ref | null;
	client?: Ref | null;
	project?: Ref | null;
	task?: Ref | null;
	owner?: Ref | null;
	is_sop?: boolean;
	tags?: string[] | null;
	access?: string;
	access_role?: string;
	updated_at?: string;
	etag?: string;
	/** When it was put away, if it was. */
	archived_at?: string | null;
}

export interface TreeRow {
	uid: string;
	number?: string;
	title: string;
	icon?: string | null;
	parent: string | null;
	position: number | null;
	is_sop: boolean;
	tags?: string[];
	updated_at: string;
}

export interface MediaFile {
	url: string;
	name: string;
	mime: string;
	size: number;
}

export interface DocPage {
	doc: DocRow;
	media: Record< string, MediaFile >;
	path: Array< { uid: string; title: string } >;
	pages: TreeRow[];
	synced: Record<
		string,
		{ node: DocNode; title: string; media?: Record< string, MediaFile > }
	>;
	can_edit: boolean;
}

export interface Template {
	id: string;
	name: string;
	description: string;
	builtin: boolean;
}

export interface TreeNode extends TreeRow {
	children: TreeNode[];
}

/**
 * The docs as a tree: each under the one it sits in, in order. A doc whose
 * parent the reader cannot open sits at the top, rather than nowhere.
 *
 * @param rows The docs.
 */
export function buildTree( rows: TreeRow[] ): TreeNode[] {
	const nodes = new Map< string, TreeNode >(
		rows.map( ( row ) => [ row.uid, { ...row, children: [] } ] )
	);
	const top: TreeNode[] = [];
	for ( const node of nodes.values() ) {
		const parent = node.parent ? nodes.get( node.parent ) : undefined;
		( parent ? parent.children : top ).push( node );
	}
	const order = ( list: TreeNode[] ) => {
		list.sort(
			( a, b ) =>
				( a.position ?? Number.MAX_SAFE_INTEGER ) -
					( b.position ?? Number.MAX_SAFE_INTEGER ) ||
				a.title.localeCompare( b.title )
		);
		list.forEach( ( one ) => order( one.children ) );
	};
	order( top );
	return top;
}

/**
 * A doc and every page inside it, however deep: the places it cannot be
 * moved into.
 *
 * @param rows The docs.
 * @param uid  The doc.
 */
export function withPages( rows: TreeRow[], uid: string ): Set< string > {
	const out = new Set< string >( [ uid ] );
	let grew = true;
	while ( grew ) {
		grew = false;
		for ( const row of rows ) {
			if ( row.parent && out.has( row.parent ) && ! out.has( row.uid ) ) {
				out.add( row.uid );
				grew = true;
			}
		}
	}
	return out;
}

/**
 * Every doc the reader may open.
 */
export function useDocTree() {
	return useQuery( {
		queryKey: [ 'docs', 'tree' ],
		staleTime: 30_000,
		queryFn: async () =>
			(
				await api.get< { docs: TreeRow[]; more: boolean } >(
					'/docs/tree'
				)
			).data,
	} );
}

/**
 * One doc's page.
 *
 * @param uid The doc.
 */
export function useDocPage( uid: string ) {
	return useQuery( {
		queryKey: [ 'docs', 'page', uid ],
		queryFn: async () =>
			( await api.get< DocPage >( `/docs/${ uid }/page` ) ).data,
	} );
}

/**
 * What a doc is called when it has no title yet.
 */
export const untitled = () => __( 'Untitled', 'cliezoo' );

/**
 * How far in a heading sits in a doc's contents, by its level.
 *
 * @param level Heading level, 1 to 6.
 */
export function contentsIndent( level: number ): string | undefined {
	return (
		[ '', '', 'ps-4', 'ps-8', 'ps-12', 'ps-16', 'ps-20' ][
			Math.min( 6, Math.max( 1, level ) )
		] || undefined
	);
}
