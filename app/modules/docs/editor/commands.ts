/**
 * What can be done to a block: turn it into another, move it, copy it,
 * delete it — and the blocks the "/" menu puts in.
 */
import { __ } from '@wordpress/i18n';
import type { Editor, Range } from '@tiptap/core';
import type { Node as PMNode, Slice } from '@tiptap/pm/model';
import { NodeSelection, TextSelection } from '@tiptap/pm/state';
import {
	AtSign,
	CheckSquare,
	ChevronRight,
	Code2,
	Columns2,
	Columns3,
	FilePlus2,
	Heading1,
	Heading2,
	Heading3,
	Heading4,
	Heading5,
	Heading6,
	Smile,
	Image,
	Link2,
	List,
	ListOrdered,
	ListTree,
	Megaphone,
	Minus,
	MousePointerClick,
	Quote,
	Repeat2,
	Table,
	Type,
} from 'lucide-react';
import type { SuggestItem } from './suggest';

/** What the page around the editor does for it. */
export interface EditorActions {
	/** Asks for files, and puts each one in as a block. */
	addFiles: ( at?: number ) => void;
	/** Asks which block of which doc to show here. */
	addSynced: ( at: number ) => void;
	/** Makes a page inside this doc and links to it. */
	addPage: ( at: number ) => void;
	/** The address of a block of this doc. */
	linkTo: ( blockId: string ) => string;
	/** Opens the comments with a link to this block. */
	comment: ( blockId: string ) => void;
	/** Proposes different words for the ones selected, rather than writing them. */
	suggest: ( blockId: string, was: string ) => void;
	/** Asks for an emoji and puts it in here. */
	addEmoji: ( at: number ) => void;
}

/* ------------------------------------------------------------------ */
/* Top-level blocks                                                    */
/* ------------------------------------------------------------------ */

export interface Block {
	pos: number;
	node: PMNode;
	index: number;
}

/**
 * The top-level block holding a position.
 *
 * @param editor The editor.
 * @param pos    A position.
 */
export function blockAt( editor: Editor, pos: number ): Block | null {
	const { doc } = editor.state;
	const clamped = Math.max( 0, Math.min( pos, doc.content.size ) );
	const $pos = doc.resolve( clamped );
	if ( 0 === $pos.depth ) {
		const index = $pos.index( 0 );
		const node = doc.maybeChild( index );
		if ( ! node ) {
			return null;
		}
		let start = 0;
		for ( let i = 0; i < index; i++ ) {
			start += doc.child( i ).nodeSize;
		}
		return { pos: start, node, index };
	}
	return {
		pos: $pos.before( 1 ),
		node: $pos.node( 1 ),
		index: $pos.index( 0 ),
	};
}

/**
 * The top-level block the caret is in.
 *
 * @param editor The editor.
 */
export function currentBlock( editor: Editor ): Block | null {
	return blockAt( editor, editor.state.selection.from );
}

/**
 * Moves a block past its neighbour.
 *
 * @param editor The editor.
 * @param block  The block.
 * @param by     -1 up, 1 down.
 */
export function moveBlock( editor: Editor, block: Block, by: -1 | 1 ): boolean {
	const { doc } = editor.state;
	const other = doc.maybeChild( block.index + by );
	if ( ! other ) {
		return false;
	}
	const tr = editor.state.tr;
	tr.delete( block.pos, block.pos + block.node.nodeSize );
	const target =
		-1 === by ? block.pos - other.nodeSize : block.pos + other.nodeSize;
	tr.insert( target, block.node );
	const inside = Math.min( target + 1, tr.doc.content.size );
	tr.setSelection(
		block.node.isTextblock || block.node.childCount
			? TextSelection.near( tr.doc.resolve( inside ) )
			: NodeSelection.create( tr.doc, target )
	);
	editor.view.dispatch( tr.scrollIntoView() );
	editor.view.focus();
	return true;
}

/**
 * Starts dragging a block by its handle: selects the whole block, puts it
 * on the drag as HTML and text, and tells ProseMirror that dropping it
 * moves it, so its own drop handling does the rest.
 *
 * @param editor The editor.
 * @param pos    Where the block starts.
 * @param data   The drag's data, when there is one.
 * @return What is being dragged.
 */
export function startBlockDrag(
	editor: Editor,
	pos: number,
	data: DataTransfer | null
): Slice {
	const selection = NodeSelection.create( editor.state.doc, pos );
	editor.view.dispatch( editor.state.tr.setSelection( selection ) );
	const slice = selection.content();
	if ( data ) {
		const { dom, text } = editor.view.serializeForClipboard( slice );
		data.clearData();
		data.setData( 'text/html', dom.innerHTML );
		data.setData( 'text/plain', text );
		data.effectAllowed = 'copyMove';
	}
	( editor.view as unknown as { dragging: unknown } ).dragging = {
		slice,
		move: true,
	};
	return slice;
}

/**
 * Puts a copy of a block right after it (with new ids, which the id
 * extension gives anything that arrives with an id already in use).
 *
 * @param editor The editor.
 * @param block  The block.
 */
export function duplicateBlock( editor: Editor, block: Block ): void {
	const json = block.node.toJSON() as Record< string, unknown >;
	editor
		.chain()
		.focus()
		.insertContentAt( block.pos + block.node.nodeSize, json )
		.run();
}

/**
 * Deletes a block.
 *
 * @param editor The editor.
 * @param block  The block.
 */
export function deleteBlock( editor: Editor, block: Block ): void {
	editor
		.chain()
		.focus()
		.deleteRange( { from: block.pos, to: block.pos + block.node.nodeSize } )
		.run();
}

export interface TurnInto {
	id: string;
	label: string;
	icon: SuggestItem[ 'icon' ];
	/** Whether a block already is this. */
	is: ( node: PMNode ) => boolean;
	run: ( editor: Editor ) => void;
}

/**
 * What a block of text can become.
 */
export function turnIntoOptions(): TurnInto[] {
	const heading = (
		level: 1 | 2 | 3 | 4 | 5 | 6,
		label: string,
		icon: TurnInto[ 'icon' ]
	): TurnInto => ( {
		id: `h${ level }`,
		label,
		icon,
		is: ( node ) =>
			'heading' === node.type.name && level === node.attrs.level,
		run: ( editor ) =>
			editor.chain().focus().clearNodes().setHeading( { level } ).run(),
	} );
	// A toggle whose summary is a heading (D-0170).
	const toggleHeading = ( level: 1 | 2 | 3, label: string ): TurnInto => ( {
		id: `toggle-h${ level }`,
		label,
		icon: ChevronRight,
		is: ( node ) =>
			'details' === node.type.name && level === node.attrs.heading,
		run: ( editor ) =>
			editor
				.chain()
				.focus()
				.clearNodes()
				.setDetails()
				.updateAttributes( 'details', { heading: level } )
				.run(),
	} );
	return [
		{
			id: 'text',
			label: __( 'Text', 'cliezoo' ),
			icon: Type,
			is: ( node ) => 'paragraph' === node.type.name,
			run: ( editor ) => editor.chain().focus().clearNodes().run(),
		},
		heading( 1, __( 'Heading 1', 'cliezoo' ), Heading1 ),
		heading( 2, __( 'Heading 2', 'cliezoo' ), Heading2 ),
		heading( 3, __( 'Heading 3', 'cliezoo' ), Heading3 ),
		heading( 4, __( 'Heading 4', 'cliezoo' ), Heading4 ),
		heading( 5, __( 'Heading 5', 'cliezoo' ), Heading5 ),
		heading( 6, __( 'Heading 6', 'cliezoo' ), Heading6 ),
		{
			id: 'bullets',
			label: __( 'Bulleted list', 'cliezoo' ),
			icon: List,
			is: ( node ) => 'bulletList' === node.type.name,
			run: ( editor ) =>
				editor.chain().focus().clearNodes().toggleBulletList().run(),
		},
		{
			id: 'numbers',
			label: __( 'Numbered list', 'cliezoo' ),
			icon: ListOrdered,
			is: ( node ) => 'orderedList' === node.type.name,
			run: ( editor ) =>
				editor.chain().focus().clearNodes().toggleOrderedList().run(),
		},
		{
			id: 'tasks',
			label: __( 'Checklist', 'cliezoo' ),
			icon: CheckSquare,
			is: ( node ) => 'taskList' === node.type.name,
			run: ( editor ) =>
				editor.chain().focus().clearNodes().toggleTaskList().run(),
		},
		{
			id: 'quote',
			label: __( 'Quote', 'cliezoo' ),
			icon: Quote,
			is: ( node ) => 'blockquote' === node.type.name,
			run: ( editor ) =>
				editor.chain().focus().clearNodes().toggleBlockquote().run(),
		},
		{
			id: 'code',
			label: __( 'Code', 'cliezoo' ),
			icon: Code2,
			is: ( node ) => 'codeBlock' === node.type.name,
			run: ( editor ) =>
				editor.chain().focus().clearNodes().toggleCodeBlock().run(),
		},
		{
			id: 'callout',
			label: __( 'Callout', 'cliezoo' ),
			icon: Megaphone,
			is: ( node ) => 'callout' === node.type.name,
			run: ( editor ) =>
				editor.chain().focus().clearNodes().wrapIn( 'callout' ).run(),
		},
		{
			id: 'toggle',
			label: __( 'Toggle', 'cliezoo' ),
			icon: ChevronRight,
			is: ( node ) =>
				'details' === node.type.name && ! node.attrs.heading,
			run: ( editor ) =>
				editor.chain().focus().clearNodes().setDetails().run(),
		},
		toggleHeading( 1, __( 'Toggle heading 1', 'cliezoo' ) ),
		toggleHeading( 2, __( 'Toggle heading 2', 'cliezoo' ) ),
		toggleHeading( 3, __( 'Toggle heading 3', 'cliezoo' ) ),
	];
}

/**
 * Turns a block into another kind.
 *
 * @param editor The editor.
 * @param block  The block.
 * @param option What it becomes.
 */
export function turnInto(
	editor: Editor,
	block: Block,
	option: TurnInto
): void {
	// The whole block — every item of a list, all of a callout — not the
	// first line of it; and a selection ProseMirror can hold, whatever the
	// block starts with.
	const { doc } = editor.state;
	const selection = TextSelection.between(
		doc.resolve( Math.min( block.pos + 1, doc.content.size ) ),
		doc.resolve(
			Math.max( block.pos + 1, block.pos + block.node.nodeSize - 1 )
		)
	);
	editor.view.dispatch( editor.state.tr.setSelection( selection ) );
	option.run( editor );
}

/**
 * The top-level block with this id, where it is now.
 *
 * @param editor The editor.
 * @param id     The block's id.
 */
export function blockById( editor: Editor, id: string ): Block | null {
	if ( ! id ) {
		return null;
	}
	let found: Block | null = null;
	editor.state.doc.forEach( ( node, offset, index ) => {
		if ( ! found && node.attrs.id === id ) {
			found = { pos: offset, node, index };
		}
	} );
	return found;
}

/* ------------------------------------------------------------------ */
/* The "/" menu                                                        */
/* ------------------------------------------------------------------ */

export interface SlashItem extends SuggestItem {
	run: ( editor: Editor, range: Range, actions: EditorActions ) => void;
}

const paragraph = { type: 'paragraph' };

/**
 * Everything the "/" menu offers.
 */
export function slashItems(): SlashItem[] {
	const basic = __( 'Basic', 'cliezoo' );
	const media = __( 'Media', 'cliezoo' );
	const layout = __( 'Layout', 'cliezoo' );
	const links = __( 'Links', 'cliezoo' );
	const turn = ( id: string ) =>
		turnIntoOptions().find( ( one ) => one.id === id ) as TurnInto;
	const from = ( id: string, keywords: string[] ): SlashItem => {
		const option = turn( id );
		return {
			id,
			label: option.label,
			icon: option.icon,
			group: basic,
			keywords,
			run: ( editor, range ) => {
				editor.chain().focus().deleteRange( range ).run();
				option.run( editor );
			},
		};
	};
	const insert =
		( content: Record< string, unknown > ): SlashItem[ 'run' ] =>
		( editor, range ) =>
			editor
				.chain()
				.focus()
				.deleteRange( range )
				.insertContent( content )
				.run();
	const columns = ( count: number ) =>
		insert( {
			type: 'columns',
			attrs: { count },
			content: Array.from( { length: count }, () => ( {
				type: 'column',
				content: [ paragraph ],
			} ) ),
		} );

	return [
		from( 'text', [ 'paragraph', 'plain' ] ),
		from( 'h1', [ 'title', 'big' ] ),
		from( 'h2', [ 'subtitle' ] ),
		from( 'h3', [ 'small' ] ),
		from( 'h4', [ 'heading', 'minor' ] ),
		from( 'h5', [ 'heading' ] ),
		from( 'h6', [ 'heading', 'smallest' ] ),
		{
			id: 'emoji',
			label: __( 'Emoji', 'cliezoo' ),
			icon: Smile,
			group: basic,
			keywords: [ 'smiley', 'face', 'icon', 'reaction' ],
			run: ( editor, range, actions ) => {
				editor.chain().focus().deleteRange( range ).run();
				actions.addEmoji( range.from );
			},
		},
		from( 'bullets', [ 'ul', 'unordered' ] ),
		from( 'numbers', [ 'ol', 'ordered', 'steps' ] ),
		from( 'tasks', [ 'todo', 'check', 'task' ] ),
		from( 'quote', [ 'blockquote', 'citation' ] ),
		from( 'code', [ 'snippet', 'pre' ] ),
		from( 'callout', [ 'note', 'warning', 'tip', 'info' ] ),
		from( 'toggle', [ 'details', 'collapse', 'accordion', 'faq' ] ),
		from( 'toggle-h1', [ 'toggle heading', 'collapsible heading' ] ),
		from( 'toggle-h2', [ 'toggle heading', 'collapsible heading' ] ),
		from( 'toggle-h3', [ 'toggle heading', 'collapsible heading' ] ),
		{
			id: 'divider',
			label: __( 'Divider', 'cliezoo' ),
			icon: Minus,
			group: basic,
			keywords: [ 'hr', 'line', 'rule', 'separator' ],
			run: ( editor, range ) =>
				editor
					.chain()
					.focus()
					.deleteRange( range )
					.setHorizontalRule()
					.run(),
		},
		{
			id: 'table',
			label: __( 'Table', 'cliezoo' ),
			icon: Table,
			group: basic,
			keywords: [ 'grid', 'rows', 'columns' ],
			run: ( editor, range ) =>
				editor
					.chain()
					.focus()
					.deleteRange( range )
					.insertTable( { rows: 3, cols: 3, withHeaderRow: true } )
					.run(),
		},
		{
			id: 'file',
			label: __( 'Image, video or file', 'cliezoo' ),
			icon: Image,
			group: media,
			keywords: [
				'image',
				'picture',
				'photo',
				'video',
				'audio',
				'upload',
				'pdf',
			],
			run: ( editor, range, actions ) => {
				editor.chain().focus().deleteRange( range ).run();
				actions.addFiles( range.from );
			},
		},
		{
			id: 'embed',
			label: __( 'Embed', 'cliezoo' ),
			hint: __( 'A page from another site', 'cliezoo' ),
			icon: Link2,
			group: media,
			keywords: [ 'iframe', 'youtube', 'figma', 'loom', 'video', 'map' ],
			run: insert( { type: 'embed' } ),
		},
		{
			id: 'columns2',
			label: __( 'Two columns', 'cliezoo' ),
			icon: Columns2,
			group: layout,
			keywords: [ 'columns', 'side' ],
			run: columns( 2 ),
		},
		{
			id: 'columns3',
			label: __( 'Three columns', 'cliezoo' ),
			icon: Columns3,
			group: layout,
			keywords: [ 'columns' ],
			run: columns( 3 ),
		},
		{
			id: 'toc',
			label: __( 'Table of contents', 'cliezoo' ),
			icon: ListTree,
			group: layout,
			keywords: [ 'contents', 'outline', 'toc' ],
			run: insert( { type: 'tableOfContents' } ),
		},
		{
			id: 'button',
			label: __( 'Button', 'cliezoo' ),
			icon: MousePointerClick,
			group: layout,
			keywords: [ 'link', 'cta', 'call' ],
			run: insert( { type: 'button' } ),
		},
		{
			id: 'page',
			label: __( 'Page inside this doc', 'cliezoo' ),
			icon: FilePlus2,
			group: links,
			keywords: [ 'subpage', 'child', 'new', 'nested' ],
			run: ( editor, range, actions ) => {
				editor.chain().focus().deleteRange( range ).run();
				actions.addPage( range.from );
			},
		},
		{
			id: 'mention',
			label: __( 'Mention a person or doc', 'cliezoo' ),
			icon: AtSign,
			group: links,
			keywords: [ 'person', 'people', 'link', 'page' ],
			run: ( editor, range ) =>
				editor
					.chain()
					.focus()
					.deleteRange( range )
					.insertContent( '@' )
					.run(),
		},
		{
			id: 'synced',
			label: __( 'Block from another doc', 'cliezoo' ),
			hint: __( 'Stays the same as the original', 'cliezoo' ),
			icon: Repeat2,
			group: links,
			keywords: [ 'synced', 'reuse', 'transclude', 'mirror' ],
			run: ( editor, range, actions ) => {
				editor.chain().focus().deleteRange( range ).run();
				actions.addSynced( range.from );
			},
		},
	];
}
