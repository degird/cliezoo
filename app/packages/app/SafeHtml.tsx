/**
 * HTML other people wrote, shown.
 *
 * The one place the app puts HTML into a page (G-0474). The server keeps
 * only the tags each kind of text may have; this cleans it again on the
 * way in, because the page is where it would do harm. Whoever uses it
 * names the tags and attributes, which are the server's list for that
 * text.
 */
import { useMemo } from 'react';
import DOMPurify from 'dompurify';

// A link opens elsewhere and cannot reach back into the page.
DOMPurify.addHook( 'afterSanitizeAttributes', ( node ) => {
	if ( 'A' === node.tagName ) {
		node.setAttribute( 'target', '_blank' );
		node.setAttribute( 'rel', 'noopener noreferrer' );
	}
} );

/**
 * HTML cleaned down to the given tags and attributes.
 *
 * @param html  What was written.
 * @param tags  The tags it may keep.
 * @param attrs The attributes it may keep.
 */
export function cleanHtml(
	html: string,
	tags: string[],
	attrs: string[]
): string {
	return DOMPurify.sanitize( html, {
		ALLOWED_TAGS: tags,
		ALLOWED_ATTR: attrs,
	} );
}

export function SafeHtml( {
	html,
	tags,
	attrs = [ 'href', 'target', 'rel' ],
	className,
}: {
	html: string;
	tags: string[];
	attrs?: string[];
	className?: string;
} ) {
	const clean = useMemo(
		() => cleanHtml( html, tags, attrs ),
		// The lists are constants where they are used.
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[ html ]
	);
	return (
		<div
			className={ className }
			// Cleaned above; this is the only place HTML goes in.
			dangerouslySetInnerHTML={ { __html: clean } }
		/>
	);
}
