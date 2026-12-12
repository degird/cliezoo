/**
 * The ways the Docs screen can show the docs, beside its own two: an
 * add-on adds one (Cliezoo Pro's knowledge base) with what it shows, the
 * order it shows them in, and what it says when there are none.
 */
import type { TreeRow } from './bits';

export interface DocsView {
	id: string;
	label: string;
	/** Whether a doc is in it. The row carries what an add-on reads with the tree. */
	shows: ( row: TreeRow & Record< string, unknown > ) => boolean;
	/** The order, when not the most recently updated first. */
	sort?: (
		a: TreeRow & Record< string, unknown >,
		b: TreeRow & Record< string, unknown >
	) => number;
	/** What the empty view is called, and what it suggests. */
	empty: string;
	note: string;
}

const added: DocsView[] = [];

/**
 * Adds a view to the Docs screen; a later one with the same id replaces it.
 *
 * @param view The view.
 */
export function registerDocsView( view: DocsView ): void {
	const at = added.findIndex( ( one ) => one.id === view.id );
	if ( at < 0 ) {
		added.push( view );
	} else {
		added[ at ] = view;
	}
}

/** The views added, in the order they were. */
export function docsViews(): DocsView[] {
	return added;
}
