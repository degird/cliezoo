/**
 * The toolbar over selected text: what the block is, a link, the common
 * emphasis, and colour.
 *
 * Its panels open inside it rather than as separate popups, so focus
 * never leaves the toolbar and the selection it acts on stays put.
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';
import type { Editor } from '@tiptap/core';
import { useEditorState } from '@tiptap/react';
import { BubbleMenu } from '@tiptap/react/menus';
import { TextSelection } from '@tiptap/pm/state';
import {
	Bold,
	ChevronDown,
	Code,
	Highlighter,
	Italic,
	Link2,
	MessageSquareDiff,
	Strikethrough,
	Underline,
	type LucideIcon,
} from 'lucide-react';
import { Toolbar, cx } from '@cliezoo/ui';
import { COLORS } from './extensions';
import { currentBlock, turnIntoOptions } from './commands';

/**
 * What each colour is called.
 */
const colorLabels = (): Record< string, string > => ( {
	gray: __( 'Gray', 'cliezoo' ),
	red: __( 'Red', 'cliezoo' ),
	orange: __( 'Orange', 'cliezoo' ),
	yellow: __( 'Yellow', 'cliezoo' ),
	green: __( 'Green', 'cliezoo' ),
	blue: __( 'Blue', 'cliezoo' ),
	purple: __( 'Purple', 'cliezoo' ),
	pink: __( 'Pink', 'cliezoo' ),
} );

/**
 * One toolbar button.
 *
 * @param root0         Props.
 * @param root0.label   What it does.
 * @param root0.icon    Its icon.
 * @param root0.active  Whether it is on.
 * @param root0.onPress Does it.
 * @param root0.keys    Its shortcut.
 */
function Tool( {
	label,
	icon: Icon,
	active = false,
	onPress,
	keys,
}: {
	label: string;
	icon: LucideIcon;
	active?: boolean;
	onPress: () => void;
	keys?: string;
} ) {
	return (
		<button
			type="button"
			className={ cx(
				'cz-tip flex size-7 items-center justify-center rounded text-fg hover:bg-sunken',
				active && 'bg-accent-subtle text-accent-fg'
			) }
			aria-label={ label }
			aria-pressed={ active }
			data-tooltip={ keys ? `${ label } (${ keys })` : label }
			onMouseDown={ ( event ) => event.preventDefault() }
			onClick={ onPress }
		>
			<Icon size={ 15 } aria-hidden="true" />
		</button>
	);
}

export function InlineToolbar( {
	editor,
	askLink,
	askSuggestion,
}: {
	editor: Editor;
	askLink: () => void;
	/** Proposes other words for the selected ones. */
	askSuggestion: () => void;
} ) {
	const [ panel, setPanel ] = useState< '' | 'turn' | 'color' >( '' );
	const state = useEditorState( {
		editor,
		selector: ( { editor: now } ) => ( {
			bold: now.isActive( 'bold' ),
			italic: now.isActive( 'italic' ),
			underline: now.isActive( 'underline' ),
			strike: now.isActive( 'strike' ),
			code: now.isActive( 'code' ),
			link: now.isActive( 'link' ),
			highlight: now.isActive( 'highlight' ),
			block:
				turnIntoOptions().find( ( one ) => {
					const block = currentBlock( now );
					return block ? one.is( block.node ) : false;
				} )?.label ?? __( 'Text', 'cliezoo' ),
		} ),
	} );
	const chain = () => editor.chain().focus();
	const bar = useRef< HTMLDivElement | null >( null );
	// The toolbar is React Aria's, which takes no key handler of its own,
	// so Escape is listened for on the element it hands back.
	const hold = useCallback(
		( node: HTMLDivElement | null ) => {
			const back = ( event: KeyboardEvent ) => {
				if ( 'Escape' === event.key ) {
					editor.commands.focus();
				}
			};
			bar.current?.removeEventListener( 'keydown', back );
			bar.current = node;
			node?.addEventListener( 'keydown', back );
		},
		[ editor ]
	);

	// Alt+F10 reaches the toolbar from the text, as in other editors;
	// Escape goes back.
	useEffect( () => {
		const dom = editor.view.dom;
		const onKey = ( event: KeyboardEvent ) => {
			if ( event.altKey && 'F10' === event.key ) {
				const first =
					bar.current?.querySelector< HTMLButtonElement >( 'button' );
				if ( first ) {
					event.preventDefault();
					first.focus();
				}
			}
		};
		dom.addEventListener( 'keydown', onKey );
		return () => dom.removeEventListener( 'keydown', onKey );
	}, [ editor ] );
	const mod = /Mac|iPhone|iPad/.test( window.navigator.platform )
		? '⌘'
		: 'Ctrl+';

	return (
		<BubbleMenu
			editor={ editor }
			className="cz-no-print z-20 rounded-lg border border-line bg-raised p-1 shadow-lg"
			options={ { placement: 'top', offset: 8, flip: true } }
			shouldShow={ ( { editor: now, state: pm } ) =>
				now.isEditable &&
				pm.selection instanceof TextSelection &&
				! pm.selection.empty &&
				! now.isActive( 'codeBlock' )
			}
		>
			{ /*
			 * A real toolbar, so the arrow keys walk it. It used to be a
			 * plain div wearing the toolbar role, leaving every button its
			 * own tab stop — a promise to a screen reader that the
			 * keyboard did not keep.
			 */ }
			<Toolbar
				ref={ hold }
				aria-keyshortcuts="Alt+F10"
				aria-label={ __( 'Text formatting', 'cliezoo' ) }
				className="flex items-center gap-0.5"
			>
				<button
					type="button"
					className="flex h-7 items-center gap-1 rounded px-2 text-sm text-fg hover:bg-sunken"
					aria-expanded={ 'turn' === panel }
					onMouseDown={ ( event ) => event.preventDefault() }
					onClick={ () => setPanel( 'turn' === panel ? '' : 'turn' ) }
				>
					{ state.block }
					<ChevronDown size={ 13 } aria-hidden="true" />
				</button>
				<span className="mx-0.5 h-5 w-px bg-line" aria-hidden="true" />
				<Tool
					label={ __( 'Link', 'cliezoo' ) }
					icon={ Link2 }
					active={ state.link }
					keys={ `${ mod }K` }
					onPress={ askLink }
				/>
				<Tool
					label={ __( 'Suggest an edit', 'cliezoo' ) }
					icon={ MessageSquareDiff }
					onPress={ askSuggestion }
				/>
				<Tool
					label={ __( 'Bold', 'cliezoo' ) }
					icon={ Bold }
					active={ state.bold }
					keys={ `${ mod }B` }
					onPress={ () => chain().toggleBold().run() }
				/>
				<Tool
					label={ __( 'Italic', 'cliezoo' ) }
					icon={ Italic }
					active={ state.italic }
					keys={ `${ mod }I` }
					onPress={ () => chain().toggleItalic().run() }
				/>
				<Tool
					label={ __( 'Underline', 'cliezoo' ) }
					icon={ Underline }
					active={ state.underline }
					keys={ `${ mod }U` }
					onPress={ () => chain().toggleUnderline().run() }
				/>
				<Tool
					label={ __( 'Strikethrough', 'cliezoo' ) }
					icon={ Strikethrough }
					active={ state.strike }
					keys={ `${ mod }Shift+S` }
					onPress={ () => chain().toggleStrike().run() }
				/>
				<Tool
					label={ __( 'Inline code', 'cliezoo' ) }
					icon={ Code }
					active={ state.code }
					keys={ `${ mod }E` }
					onPress={ () => chain().toggleCode().run() }
				/>
				<Tool
					label={ __( 'Colour and highlight', 'cliezoo' ) }
					icon={ Highlighter }
					active={ state.highlight || 'color' === panel }
					onPress={ () =>
						setPanel( 'color' === panel ? '' : 'color' )
					}
				/>
			</Toolbar>

			{ 'turn' === panel && (
				<div
					role="group"
					aria-label={ __( 'Turn into', 'cliezoo' ) }
					className="mt-1 grid max-h-64 grid-cols-2 gap-0.5 overflow-auto border-t border-line pt-1"
				>
					{ turnIntoOptions().map( ( option ) => {
						const Icon = option.icon;
						return (
							<button
								key={ option.id }
								type="button"
								className="flex items-center gap-2 rounded px-2 py-1 text-start text-sm text-fg hover:bg-sunken"
								onMouseDown={ ( event ) =>
									event.preventDefault()
								}
								onClick={ () => {
									// Everything selected, across blocks.
									option.run( editor );
									setPanel( '' );
								} }
							>
								{ Icon && (
									<Icon size={ 14 } aria-hidden="true" />
								) }
								{ option.label }
							</button>
						);
					} ) }
				</div>
			) }

			{ 'color' === panel && (
				<div className="mt-1 space-y-1 border-t border-line pt-1">
					{ (
						[
							[ 'text', __( 'Text colour', 'cliezoo' ) ],
							[ 'highlight', __( 'Highlight', 'cliezoo' ) ],
						] as const
					 ).map( ( [ kind, heading ] ) => (
						<div key={ kind } role="group" aria-label={ heading }>
							<p className="px-1 text-[11px] font-semibold uppercase tracking-wide text-subtle">
								{ heading }
							</p>
							<div className="flex flex-wrap gap-1 p-1">
								<button
									type="button"
									className="flex size-6 items-center justify-center rounded border border-line text-xs text-muted hover:bg-sunken"
									aria-label={ __( 'None', 'cliezoo' ) }
									onMouseDown={ ( event ) =>
										event.preventDefault()
									}
									onClick={ () => {
										if ( 'text' === kind ) {
											chain()
												.setMark( 'textStyle', {
													color: null,
												} )
												.removeEmptyTextStyle()
												.run();
										} else {
											chain().unsetHighlight().run();
										}
										setPanel( '' );
									} }
								>
									⌀
								</button>
								{ COLORS.map( ( color ) => (
									<button
										key={ color }
										type="button"
										className="cz-doc flex size-6 items-center justify-center rounded border border-line text-sm font-semibold hover:bg-sunken"
										aria-label={ colorLabels()[ color ] }
										onMouseDown={ ( event ) =>
											event.preventDefault()
										}
										onClick={ () => {
											// Shut afterwards, as "Turn into"
											// does: the panel belongs to the
											// selection it was opened for, and
											// leaving it up over the next one
											// makes the button look dead.
											if ( 'text' === kind ) {
												chain()
													.setMark( 'textStyle', {
														color,
													} )
													.run();
											} else {
												chain()
													.setHighlight( { color } )
													.run();
											}
											setPanel( '' );
										} }
									>
										<span
											data-color={
												'text' === kind
													? color
													: undefined
											}
											data-hl={
												'highlight' === kind
													? color
													: undefined
											}
											className="rounded px-0.5"
										>
											A
										</span>
									</button>
								) ) }
							</div>
						</div>
					) ) }
				</div>
			) }
		</BubbleMenu>
	);
}
