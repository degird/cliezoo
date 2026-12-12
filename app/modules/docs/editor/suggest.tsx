/**
 * The list that opens while typing "/" or "@": what can go here, or who
 * and what can be named. One popup serves both; the editor's suggestion
 * plugin tells it what to show and hands it the keys.
 */
import { useEffect, useRef } from 'react';
import type { ReactNode } from 'react';
import type { LucideIcon } from 'lucide-react';
import { __ } from '@wordpress/i18n';
import { create } from 'zustand';
import type {
	SuggestionProps,
	SuggestionKeyDownProps,
} from '@tiptap/suggestion';
import { cx } from '@cliezoo/ui';
import { suggestionsLabel } from '../../../packages/app/announce';

export interface SuggestItem {
	id: string;
	label: string;
	hint?: string;
	group?: string;
	icon?: LucideIcon;
	keywords?: string[];
}

interface SuggestState {
	kind: 'slash' | 'mention' | null;
	items: SuggestItem[];
	index: number;
	rect: DOMRect | null;
	pick: ( item: SuggestItem ) => void;
}

export const useSuggest = create< SuggestState >( () => ( {
	kind: null,
	items: [],
	index: 0,
	rect: null,
	pick: () => undefined,
} ) );

/**
 * The suggestion plugin's render hooks, speaking to the popup.
 *
 * @param kind Which list it is.
 */
export function suggestRenderer( kind: 'slash' | 'mention' ) {
	return () => {
		const show = ( props: SuggestionProps< SuggestItem > ) =>
			useSuggest.setState( ( state ) => ( {
				kind,
				items: props.items,
				index:
					state.kind === kind
						? Math.min(
								state.index,
								Math.max( 0, props.items.length - 1 )
							)
						: 0,
				rect: props.clientRect?.() ?? null,
				pick: ( item: SuggestItem ) => props.command( item ),
			} ) );
		return {
			onStart: show,
			onUpdate: show,
			onKeyDown: ( { event }: SuggestionKeyDownProps ) => {
				const state = useSuggest.getState();
				if ( state.kind !== kind ) {
					return false;
				}
				const count = state.items.length;
				if ( 'Escape' === event.key ) {
					useSuggest.setState( { kind: null } );
					return true;
				}
				if ( ! count ) {
					return false;
				}
				if ( 'ArrowDown' === event.key ) {
					useSuggest.setState( {
						index: ( state.index + 1 ) % count,
					} );
					return true;
				}
				if ( 'ArrowUp' === event.key ) {
					useSuggest.setState( {
						index: ( state.index - 1 + count ) % count,
					} );
					return true;
				}
				if ( 'Enter' === event.key || 'Tab' === event.key ) {
					state.pick( state.items[ state.index ] );
					return true;
				}
				return false;
			},
			onExit: () => useSuggest.setState( { kind: null, items: [] } ),
		};
	};
}

/**
 * Items whose name or keywords start with what was typed.
 *
 * @param items All of them.
 * @param query What was typed.
 */
export function matching( items: SuggestItem[], query: string ): SuggestItem[] {
	const q = query.trim().toLowerCase();
	if ( ! q ) {
		return items;
	}
	return items.filter( ( item ) =>
		[
			// A block's id is a name too ("/h4"); a person's or a doc's is not.
			...( item.id.includes( ':' ) ? [] : [ item.id ] ),
			item.label,
			...( item.keywords ?? [] ),
		].some(
			( word ) =>
				word
					.toLowerCase()
					.split( /\s+/ )
					.some( ( part ) => part.startsWith( q ) ) ||
				word.toLowerCase().startsWith( q )
		)
	);
}

/**
 * The popup.
 *
 * @param root0    Props.
 * @param root0.id Its id, for the editor's aria-controls.
 */
export function SuggestPopup( { id }: { id: string } ) {
	const { kind, items, index, rect, pick } = useSuggest();
	const list = useRef< HTMLDivElement >( null );
	useEffect( () => {
		list.current
			?.querySelector( '[aria-selected="true"]' )
			?.scrollIntoView( { block: 'nearest' } );
	}, [ index ] );
	// The editor keeps focus while the list is open; a screen reader is
	// told which choice the arrows are on.
	const open = !! kind && !! rect && items.length > 0;
	useEffect( () => {
		const editor = document.querySelector( `[data-suggest="${ id }"]` );
		if ( ! editor ) {
			return;
		}
		if ( open ) {
			editor.setAttribute( 'aria-controls', id );
			editor.setAttribute( 'aria-haspopup', 'listbox' );
			editor.setAttribute(
				'aria-activedescendant',
				`${ id }-${ index }`
			);
		} else {
			// Only a list that is there can be pointed at.
			editor.removeAttribute( 'aria-controls' );
			editor.removeAttribute( 'aria-haspopup' );
			editor.removeAttribute( 'aria-activedescendant' );
		}
	}, [ id, open, index ] );
	if ( ! kind || ! rect ) {
		return null;
	}
	const below = rect.bottom + 320 < window.innerHeight;
	let group = '';
	const rows: ReactNode[] = [];
	items.forEach( ( item, i ) => {
		if ( item.group && item.group !== group ) {
			group = item.group;
			rows.push(
				<div
					key={ `g-${ group }` }
					role="presentation"
					className="px-2 pb-1 pt-2 text-[11px] font-semibold uppercase tracking-wide text-subtle"
				>
					{ group }
				</div>
			);
		}
		const Icon = item.icon;
		rows.push(
			<div
				key={ item.id }
				id={ `${ id }-${ i }` }
				role="option"
				aria-selected={ i === index }
				tabIndex={ -1 }
				className={ cx(
					'flex cursor-pointer items-center gap-2.5 rounded-md px-2 py-1.5 text-sm',
					i === index ? 'bg-accent-subtle text-fg' : 'text-fg'
				) }
				onMouseDown={ ( event ) => {
					event.preventDefault();
					pick( item );
				} }
				onMouseEnter={ () => useSuggest.setState( { index: i } ) }
			>
				{ Icon && (
					<span className="flex size-7 shrink-0 items-center justify-center rounded-md border border-line bg-bg text-muted">
						<Icon size={ 15 } aria-hidden="true" />
					</span>
				) }
				<span className="min-w-0 flex-1">
					<span className="block truncate">{ item.label }</span>
					{ item.hint && (
						<span className="block truncate text-xs text-muted">
							{ item.hint }
						</span>
					) }
				</span>
			</div>
		);
	} );
	return (
		<>
			<p className="sr-only" role="status">
				{ suggestionsLabel(
					open,
					items.map( ( item ) => item.label ),
					index
				) }
			</p>
			<div
				ref={ list }
				id={ id }
				role="listbox"
				aria-label={
					'slash' === kind
						? __( 'Blocks', 'cliezoo' )
						: __( 'Mention', 'cliezoo' )
				}
				className="fixed z-50 max-h-80 w-72 overflow-auto rounded-lg border border-line bg-raised p-1 shadow-lg"
				style={ {
					left: Math.min( rect.left, window.innerWidth - 296 ),
					...( below
						? { top: rect.bottom + 6 }
						: { bottom: window.innerHeight - rect.top + 6 } ),
				} }
			>
				{ rows.length ? (
					rows
				) : (
					<p className="px-2 py-1.5 text-sm text-muted">
						{ __( 'Nothing matches', 'cliezoo' ) }
					</p>
				) }
			</div>
		</>
	);
}
