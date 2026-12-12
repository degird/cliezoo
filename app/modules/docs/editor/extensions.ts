/**
 * The editor's parts: every block and mark a doc may hold (and no other —
 * see DocContent.php), the "/" and "@" menus, ids on blocks, and the
 * keyboard shortcuts for moving blocks around.
 */
import { __ } from '@wordpress/i18n';
import { Extension, type Editor, type AnyExtension } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import { TaskItem, TaskList } from '@tiptap/extension-list';
import { TableKit } from '@tiptap/extension-table';
import { TextStyle } from '@tiptap/extension-text-style';
import Highlight from '@tiptap/extension-highlight';
import {
	Details,
	DetailsContent,
	DetailsSummary,
} from '@tiptap/extension-details';
import Mention from '@tiptap/extension-mention';
import { CodeBlockLowlight } from '@tiptap/extension-code-block-lowlight';
import { UniqueID } from '@tiptap/extension-unique-id';
import { Placeholder } from '@tiptap/extensions';
import Suggestion from '@tiptap/suggestion';
import { PluginKey } from '@tiptap/pm/state';
import { createLowlight } from 'lowlight';
import bash from 'highlight.js/lib/languages/bash';
import css from 'highlight.js/lib/languages/css';
import javascript from 'highlight.js/lib/languages/javascript';
import json from 'highlight.js/lib/languages/json';
import markdown from 'highlight.js/lib/languages/markdown';
import php from 'highlight.js/lib/languages/php';
import python from 'highlight.js/lib/languages/python';
import sql from 'highlight.js/lib/languages/sql';
import typescript from 'highlight.js/lib/languages/typescript';
import xml from 'highlight.js/lib/languages/xml';
import yaml from 'highlight.js/lib/languages/yaml';
import {
	ButtonBlock,
	Callout,
	Column,
	Columns,
	Embed,
	Media,
	Synced,
	TableOfContentsBlock,
} from './nodes';
import { blockId } from './context';
import {
	currentBlock,
	duplicateBlock,
	moveBlock,
	slashItems,
	type EditorActions,
	type SlashItem,
} from './commands';
import { matching, suggestRenderer, type SuggestItem } from './suggest';

export const LANGUAGES: Record< string, string > = {
	bash: 'Bash',
	css: 'CSS',
	javascript: 'JavaScript',
	json: 'JSON',
	markdown: 'Markdown',
	php: 'PHP',
	python: 'Python',
	sql: 'SQL',
	typescript: 'TypeScript',
	xml: 'HTML',
	yaml: 'YAML',
};

const lowlight = createLowlight( {
	bash,
	css,
	javascript,
	json,
	markdown,
	php,
	python,
	sql,
	typescript,
	xml,
	yaml,
} );

/** The blocks that keep an id, as the server does. */
const WITH_ID = [
	'paragraph',
	'heading',
	'blockquote',
	'bulletList',
	'orderedList',
	'taskList',
	'codeBlock',
	'table',
	'details',
	'callout',
	'media',
	'embed',
	'columns',
	'button',
	'synced',
	'tableOfContents',
	'horizontalRule',
];

/** Colours a doc may use: named, so they suit light and dark alike. */
export const COLORS = [
	'gray',
	'red',
	'orange',
	'yellow',
	'green',
	'blue',
	'purple',
	'pink',
];

/**
 * Highlighting, with its colour as a name rather than a style.
 */
const NamedHighlight = Highlight.extend( {
	addAttributes() {
		return {
			color: {
				default: null,
				parseHTML: ( el ) => el.getAttribute( 'data-hl' ),
				renderHTML: ( attrs ) =>
					attrs.color ? { 'data-hl': attrs.color } : {},
			},
		};
	},
} ).configure( { multicolor: true } );

/**
 * Text colour, as a name rather than a style.
 */
const NamedTextStyle = TextStyle.extend( {
	addAttributes() {
		return {
			color: {
				default: null,
				parseHTML: ( el ) => el.getAttribute( 'data-color' ),
				renderHTML: ( attrs ) =>
					attrs.color ? { 'data-color': attrs.color } : {},
			},
		};
	},
} );

export interface MentionSource {
	/** People and docs whose name starts with what was typed. */
	find: ( query: string ) => Promise< SuggestItem[] >;
	/** Where a mention goes. */
	path: ( kind: string, uid: string ) => string;
}

/**
 * The "/" menu.
 *
 * @param actions What the page does for the editor.
 */
function slashMenu( actions: () => EditorActions ) {
	return Extension.create( {
		name: 'slashMenu',
		addProseMirrorPlugins() {
			return [
				Suggestion< SlashItem, SlashItem >( {
					editor: this.editor,
					char: '/',
					pluginKey: new PluginKey( 'slashMenu' ),
					startOfLine: false,
					allowSpaces: false,
					allow: ( { state, range } ) => {
						const $from = state.doc.resolve( range.from );
						// Not inside code, where "/" is just a slash.
						return 'codeBlock' !== $from.parent.type.name;
					},
					items: ( { query } ) =>
						matching( slashItems(), query ) as SlashItem[],
					command: ( { editor, range, props } ) =>
						props.run( editor, range, actions() ),
					render: suggestRenderer( 'slash' ),
				} ),
			];
		},
	} );
}

/**
 * Moving and copying blocks from the keyboard.
 *
 * @param openBlockMenu Opens the block menu on the current block.
 */
function blockKeys( openBlockMenu: ( editor: Editor ) => void ) {
	return Extension.create( {
		name: 'blockKeys',
		addKeyboardShortcuts() {
			const move = ( by: -1 | 1 ) => () => {
				const block = currentBlock( this.editor );
				return block ? moveBlock( this.editor, block, by ) : false;
			};
			return {
				'Alt-Shift-ArrowUp': move( -1 ),
				'Alt-Shift-ArrowDown': move( 1 ),
				'Mod-d': () => {
					const block = currentBlock( this.editor );
					if ( block ) {
						duplicateBlock( this.editor, block );
					}
					return true;
				},
				'Mod-/': () => {
					openBlockMenu( this.editor );
					return true;
				},
			};
		},
	} );
}

/**
 * Links: Mod-K asks for one.
 *
 * @param askLink Asks for an address for the selection.
 */
function linkKey( askLink: ( editor: Editor ) => void ) {
	return Extension.create( {
		name: 'linkKey',
		addKeyboardShortcuts() {
			return {
				'Mod-k': () => {
					askLink( this.editor );
					return true;
				},
			};
		},
	} );
}

/**
 * All of the editor's parts.
 *
 * @param options               Options.
 * @param options.actions       What the page does for the editor.
 * @param options.mentions      Where "@" finds people and docs.
 * @param options.openBlockMenu Opens the block menu from the keyboard.
 * @param options.askLink       Asks for a link for the selection.
 * @param options.editable      Whether the doc can be changed.
 */
export function buildExtensions( options: {
	actions: () => EditorActions;
	mentions: MentionSource;
	openBlockMenu: ( editor: Editor ) => void;
	askLink: ( editor: Editor ) => void;
	editable: boolean;
} ): AnyExtension[] {
	return [
		StarterKit.configure( {
			codeBlock: false,
			heading: { levels: [ 1, 2, 3, 4, 5, 6 ] },
			link: {
				openOnClick: ! options.editable,
				autolink: true,
				defaultProtocol: 'https',
				protocols: [ 'mailto', 'tel' ],
				HTMLAttributes: { rel: 'noopener noreferrer', target: null },
			},
			dropcursor: { color: 'var(--cz-accent)', width: 2 },
		} ),
		TaskList,
		TaskItem.configure( { nested: true } ),
		TableKit.configure( { table: { resizable: options.editable } } ),
		NamedTextStyle,
		NamedHighlight,
		// A toggle can be a heading too, levels 1 to 3 (D-0170): kept as an
		// attribute the server already accepts, and drawn as one.
		Details.extend( {
			addAttributes() {
				return {
					...this.parent?.(),
					heading: {
						default: null,
						parseHTML: ( element: HTMLElement ) =>
							Number( element.getAttribute( 'data-heading' ) ) ||
							null,
						renderHTML: ( attributes: {
							heading?: number | null;
						} ) =>
							attributes.heading
								? {
										'data-heading': String(
											attributes.heading
										),
									}
								: {},
					},
				};
			},
		} ).configure( { persist: true } ),
		DetailsSummary,
		DetailsContent,
		CodeBlockLowlight.configure( { lowlight, defaultLanguage: null } ),
		Callout,
		Columns,
		Column,
		Media,
		Embed,
		ButtonBlock,
		TableOfContentsBlock,
		Synced,
		Mention.extend( {
			addAttributes() {
				return {
					...this.parent?.(),
					kind: {
						default: 'members',
						parseHTML: ( el ) => el.getAttribute( 'data-kind' ),
						renderHTML: ( attrs ) => ( {
							'data-kind': attrs.kind,
						} ),
					},
				};
			},
		} ).configure( {
			renderHTML: ( { node } ) => [
				'a',
				{
					'data-mention': '',
					'data-type': 'mention',
					'data-id': node.attrs.id,
					'data-kind': node.attrs.kind,
					href: options.mentions.path(
						String( node.attrs.kind ),
						String( node.attrs.id )
					),
				},
				`@${ node.attrs.label ?? '' }`,
			],
			renderText: ( { node } ) => `@${ node.attrs.label ?? '' }`,
			suggestion: {
				char: '@',
				items: ( { query } ) => options.mentions.find( query ),
				command: ( { editor, range, props } ) => {
					const item = props as unknown as SuggestItem;
					const [ kind, id ] = item.id.split( ':' );
					editor
						.chain()
						.focus()
						.insertContentAt( range, [
							{
								type: 'mention',
								attrs: { id, label: item.label, kind },
							},
							{ type: 'text', text: ' ' },
						] )
						.run();
				},
				render: suggestRenderer( 'mention' ),
			},
		} ),
		UniqueID.configure( {
			attributeName: 'id',
			types: WITH_ID,
			generateID: blockId,
		} ),
		Placeholder.configure( {
			placeholder: ( { node } ) =>
				'heading' === node.type.name
					? __( 'Heading', 'cliezoo' )
					: __( 'Write, or type "/" for blocks…', 'cliezoo' ),
			showOnlyCurrent: true,
			includeChildren: false,
		} ),
		slashMenu( options.actions ),
		blockKeys( options.openBlockMenu ),
		linkKey( options.askLink ),
	];
}
