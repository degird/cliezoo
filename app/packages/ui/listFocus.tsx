/**
 * Keeps a person where they were in a list they reorder or remove from with
 * buttons (WCAG 2.4.3, 4.1.3): after a move, the same button on the row
 * that moved; after a removal, the row that took its place (or what is
 * named instead, when none is left); and the change said out loud.
 *
 * Each row is marked `data-row={ index }`, a direct child of the element
 * `ref` points at (so a list inside a row keeps its own); a button to land
 * on again is marked `data-focus="up"` (or any word).
 */
import { useEffect, useRef, useState, type ReactElement } from 'react';
import { __, sprintf } from '@wordpress/i18n';

interface Pending {
	row: number;
	/** The button to land on in that row (its data-focus); else its first control. */
	button?: string;
	/** Where to go when there is no such row. */
	fallback?: () => HTMLElement | null;
	/** Rows there will be once the list has caught up (a removal the server makes). */
	until?: number;
}

export function useListFocus< T extends HTMLElement = HTMLElement >(): {
	ref: React.RefObject< T >;
	status: ReactElement;
	moved: ( to: number, button: string, what: string, total: number ) => void;
	removed: (
		at: number,
		what: string,
		fallback?: () => HTMLElement | null,
		until?: number
	) => void;
} {
	const ref = useRef< T >( null );
	const pending = useRef< Pending | null >( null );
	const [ said, setSaid ] = useState( '' );

	useEffect( () => {
		const want = pending.current;
		if ( ! want || ! ref.current ) {
			return;
		}
		const rows = ref.current.querySelectorAll< HTMLElement >(
			':scope > [data-row]'
		);
		// Not yet: the row is still there until the list is fetched again.
		if ( undefined !== want.until && rows.length > want.until ) {
			return;
		}
		pending.current = null;
		const row = rows[ Math.min( want.row, rows.length - 1 ) ] ?? null;
		const controls = row
			? Array.from(
					row.querySelectorAll< HTMLElement >(
						'button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex="0"]'
					)
				)
			: [];
		const named = want.button
			? controls.find(
					( one ) => one.getAttribute( 'data-focus' ) === want.button
				)
			: undefined;
		( named ?? controls[ 0 ] ?? want.fallback?.() )?.focus();
	} );

	return {
		ref,
		status: (
			<p role="status" className="sr-only">
				{ said }
			</p>
		),
		moved: ( to, button, what, total ) => {
			pending.current = { row: to, button };
			setSaid(
				sprintf(
					/* translators: 1: what was moved, 2: its place now, 3: how many there are. */
					__( '%1$s moved to %2$d of %3$d.', 'cliezoo' ),
					what,
					to + 1,
					total
				)
			);
		},
		removed: ( at, what, fallback, until ) => {
			pending.current = { row: Math.max( 0, at ), fallback, until };
			setSaid(
				sprintf(
					/* translators: %s: what was removed. */
					__( '%s removed.', 'cliezoo' ),
					what
				)
			);
		},
	};
}
