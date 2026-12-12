/**
 * A text block's words, formatted: a toolbar over a small editor, and a
 * picker that puts a variable or a condition where this editor's cursor is
 * — this one, never whichever field was last near the mouse.
 */
import { useEffect, useId, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { EditorContent, useEditor, type Editor } from '@tiptap/react';
import type { JSONContent } from '@tiptap/core';
import {
	AlignCenter,
	AlignJustify,
	AlignLeft,
	AlignRight,
	Bold,
	Braces,
	Code,
	IndentDecrease,
	IndentIncrease,
	Italic,
	Link2,
	List,
	ListOrdered,
	Split,
	Strikethrough,
	Subscript,
	Superscript,
	Underline,
} from 'lucide-react';
import { api, useQuery } from '@cliezoo/data';
import {
	Button,
	IconButton,
	Menu,
	MenuItem,
	MenuTrigger,
	RowHint,
	TextField,
	Toolbar,
} from '@cliezoo/ui';
import { documentExtensions } from './richExtensions';

type Offered = {
	variables?: Array< { path: string; label: string } >;
};

/** The sizes offered, in pixels. */
const SIZES = [ 8, 10, 12, 14, 16, 18, 20, 24, 28, 32, 40, 48, 56, 64, 72 ];

/**
 * The words in an editor's document, a paragraph a line.
 *
 * @param doc The document.
 */
export function plainOf( doc: JSONContent ): string {
	if ( 'text' === doc.type ) {
		return doc.text ?? '';
	}
	if ( 'hardBreak' === doc.type ) {
		return '\n';
	}
	const inner = ( doc.content ?? [] ).map( plainOf ).join( '' );
	return 'paragraph' === doc.type || 'listItem' === doc.type
		? `${ inner }\n`
		: inner;
}

/**
 * A document from plain words, one paragraph a line.
 *
 * @param text The words.
 */
function fromPlain( text: string ): JSONContent {
	return {
		type: 'doc',
		content: text.split( '\n' ).map( ( line ) =>
			line
				? {
						type: 'paragraph',
						content: [ { type: 'text', text: line } ],
					}
				: { type: 'paragraph' }
		),
	};
}

/**
 * One toolbar button.
 *
 * @param root0        Props.
 * @param root0.label  What it does.
 * @param root0.icon   Its icon.
 * @param root0.active Whether it is on where the cursor is.
 * @param root0.run    What it does.
 */
function Tool( {
	label,
	icon,
	active,
	run,
}: {
	label: string;
	icon: React.ReactNode;
	active?: boolean;
	run: () => void;
} ) {
	return (
		<IconButton
			size="sm"
			variant={ active ? 'secondary' : 'ghost' }
			label={ label }
			icon={ icon }
			aria-pressed={ !! active }
			onPress={ run }
		/>
	);
}

/**
 * The toolbar.
 *
 * @param root0           Props.
 * @param root0.editor    The editor.
 * @param root0.variables What can be mentioned.
 */
function Formatting( {
	editor,
	variables,
}: {
	editor: Editor;
	variables: Array< { path: string; label: string } >;
} ) {
	const [ linking, setLinking ] = useState< string | null >( null );
	const linkHintId = useId();
	const chain = () => editor.chain().focus();
	const size = String( editor.getAttributes( 'textStyle' ).fontSize ?? '' );

	return (
		<div className="flex flex-col gap-1 border-b border-line pb-1">
			{ /* Arrow keys walk it, as a toolbar's are meant to. */ }
			<Toolbar
				aria-label={ __( 'Formatting', 'cliezoo' ) }
				className="flex flex-wrap items-center gap-0.5"
			>
				<Tool
					label={ __( 'Bold', 'cliezoo' ) }
					icon={ <Bold size={ 14 } aria-hidden="true" /> }
					active={ editor.isActive( 'bold' ) }
					run={ () => chain().toggleBold().run() }
				/>
				<Tool
					label={ __( 'Italic', 'cliezoo' ) }
					icon={ <Italic size={ 14 } aria-hidden="true" /> }
					active={ editor.isActive( 'italic' ) }
					run={ () => chain().toggleItalic().run() }
				/>
				<Tool
					label={ __( 'Underline', 'cliezoo' ) }
					icon={ <Underline size={ 14 } aria-hidden="true" /> }
					active={ editor.isActive( 'underline' ) }
					run={ () => chain().toggleUnderline().run() }
				/>
				<Tool
					label={ __( 'Struck through', 'cliezoo' ) }
					icon={ <Strikethrough size={ 14 } aria-hidden="true" /> }
					active={ editor.isActive( 'strike' ) }
					run={ () => chain().toggleStrike().run() }
				/>
				<Tool
					label={ __( 'Code', 'cliezoo' ) }
					icon={ <Code size={ 14 } aria-hidden="true" /> }
					active={ editor.isActive( 'code' ) }
					run={ () => chain().toggleCode().run() }
				/>
				<Tool
					label={ __( 'Superscript', 'cliezoo' ) }
					icon={ <Superscript size={ 14 } aria-hidden="true" /> }
					active={ editor.isActive( 'superscript' ) }
					run={ () => chain().toggleSuperscript().run() }
				/>
				<Tool
					label={ __( 'Subscript', 'cliezoo' ) }
					icon={ <Subscript size={ 14 } aria-hidden="true" /> }
					active={ editor.isActive( 'subscript' ) }
					run={ () => chain().toggleSubscript().run() }
				/>
				<Tool
					label={ __( 'A link', 'cliezoo' ) }
					icon={ <Link2 size={ 14 } aria-hidden="true" /> }
					active={ editor.isActive( 'link' ) }
					run={ () =>
						setLinking(
							String( editor.getAttributes( 'link' ).href ?? '' )
						)
					}
				/>
				<span className="mx-1 h-4 w-px bg-line" aria-hidden="true" />
				<Tool
					label={ __( 'A list', 'cliezoo' ) }
					icon={ <List size={ 14 } aria-hidden="true" /> }
					active={ editor.isActive( 'bulletList' ) }
					run={ () => chain().toggleBulletList().run() }
				/>
				<Tool
					label={ __( 'A numbered list', 'cliezoo' ) }
					icon={ <ListOrdered size={ 14 } aria-hidden="true" /> }
					active={ editor.isActive( 'orderedList' ) }
					run={ () => chain().toggleOrderedList().run() }
				/>
				<Tool
					label={ __( 'Indent less', 'cliezoo' ) }
					icon={ <IndentDecrease size={ 14 } aria-hidden="true" /> }
					run={ () => chain().indent( -1 ).run() }
				/>
				<Tool
					label={ __( 'Indent more', 'cliezoo' ) }
					icon={ <IndentIncrease size={ 14 } aria-hidden="true" /> }
					run={ () => chain().indent( 1 ).run() }
				/>
				<span className="mx-1 h-4 w-px bg-line" aria-hidden="true" />
				{ (
					[
						[
							null,
							__( 'Line up at the start', 'cliezoo' ),
							AlignLeft,
						],
						[
							'center',
							__( 'Line up in the middle', 'cliezoo' ),
							AlignCenter,
						],
						[
							'right',
							__( 'Line up at the end', 'cliezoo' ),
							AlignRight,
						],
						[
							'justify',
							__( 'Line up at both edges', 'cliezoo' ),
							AlignJustify,
						],
					] as const
				 ).map( ( [ align, label, Icon ] ) => (
					<Tool
						key={ String( align ) }
						label={ label }
						icon={ <Icon size={ 14 } aria-hidden="true" /> }
						active={
							( editor.getAttributes( 'paragraph' ).textAlign ??
								null ) === align
						}
						run={ () => chain().setAlign( align ).run() }
					/>
				) ) }
				<span className="mx-1 h-4 w-px bg-line" aria-hidden="true" />
				<span className="flex items-center">
					<input
						type="color"
						aria-label={ __( 'Text colour', 'cliezoo' ) }
						value={ String(
							editor.getAttributes( 'textStyle' ).color ??
								'#0f172a'
						) }
						onChange={ ( event ) =>
							chain().setColor( event.target.value ).run()
						}
						className="h-6 w-7 cursor-pointer rounded border border-line"
					/>
				</span>
				<select
					aria-label={ __( 'Text size', 'cliezoo' ) }
					value={ size }
					onChange={ ( event ) =>
						event.target.value
							? chain().setFontSize( event.target.value ).run()
							: chain().unsetFontSize().run()
					}
					className="h-7 rounded border border-line bg-surface px-1 text-xs text-fg"
				>
					<option value="">{ __( 'Size', 'cliezoo' ) }</option>
					{ SIZES.map( ( px ) => (
						<option key={ px } value={ `${ px }px` }>
							{ px }
						</option>
					) ) }
				</select>
				<select
					aria-label={ __( 'Typeface', 'cliezoo' ) }
					value={ String(
						editor.getAttributes( 'textStyle' ).fontFamily ?? ''
					) }
					onChange={ ( event ) =>
						event.target.value
							? chain().setFontFamily( event.target.value ).run()
							: chain().unsetFontFamily().run()
					}
					className="h-7 rounded border border-line bg-surface px-1 text-xs text-fg"
				>
					<option value="">
						{ __( 'Your workspace’s', 'cliezoo' ) }
					</option>
					<option value="monospace">
						{ __( 'Fixed width', 'cliezoo' ) }
					</option>
				</select>
				<span className="mx-1 h-4 w-px bg-line" aria-hidden="true" />
				<MenuTrigger>
					<Button
						size="sm"
						variant="ghost"
						icon={ <Braces size={ 14 } aria-hidden="true" /> }
					>
						{ __( 'Insert a name', 'cliezoo' ) }
					</Button>
					<Menu
						onAction={ ( key: unknown ) =>
							chain()
								.insertContent( `{{${ String( key ) }}}` )
								.run()
						}
					>
						{ variables.map( ( one ) => (
							<MenuItem key={ one.path } id={ one.path }>
								{ one.label }
							</MenuItem>
						) ) }
					</Menu>
				</MenuTrigger>
				<MenuTrigger>
					<Button
						size="sm"
						variant="ghost"
						icon={ <Split size={ 14 } aria-hidden="true" /> }
					>
						{ __( 'Only when…', 'cliezoo' ) }
					</Button>
					<Menu
						onAction={ ( key: unknown ) => {
							const path = String( key );
							const { from, to } = editor.state.selection;
							const chosen = editor.state.doc.textBetween(
								from,
								to,
								' '
							);
							chain()
								.insertContent(
									`{{#if ${ path }}}${
										chosen ||
										__(
											'words shown only when it is known',
											'cliezoo'
										)
									}{{/if}}`
								)
								.run();
						} }
					>
						{ variables.map( ( one ) => (
							<MenuItem key={ one.path } id={ one.path }>
								{ one.label }
							</MenuItem>
						) ) }
					</Menu>
				</MenuTrigger>
			</Toolbar>
			{ null !== linking && (
				<div className="flex flex-wrap items-end gap-2">
					<TextField
						label={ __( 'Where it goes', 'cliezoo' ) }
						value={ linking }
						onChange={ setLinking }
						aria-describedby={ linkHintId }
					/>
					<Button
						size="sm"
						onPress={ () => {
							if ( linking.trim() ) {
								chain()
									.extendMarkRange( 'link' )
									.setLink( { href: linking.trim() } )
									.run();
							} else {
								chain()
									.extendMarkRange( 'link' )
									.unsetLink()
									.run();
							}
							setLinking( null );
						} }
					>
						{ linking.trim()
							? __( 'Set the link', 'cliezoo' )
							: __( 'Take the link off', 'cliezoo' ) }
					</Button>
					<Button
						size="sm"
						variant="ghost"
						onPress={ () => setLinking( null ) }
					>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
				</div>
			) }
			{ null !== linking && (
				<RowHint id={ linkHintId }>
					{ __( 'https:// or mailto: only.', 'cliezoo' ) }
				</RowHint>
			) }
		</div>
	);
}

/**
 * The field.
 *
 * @param root0          Props.
 * @param root0.doc      The block's formatted words, where it has them.
 * @param root0.text     Its plain words, used when it has none formatted.
 * @param root0.readOnly Whether it can change.
 * @param root0.onChange Told the document and its plain words.
 */
export function RichTextField( {
	doc,
	text,
	readOnly,
	onChange,
}: {
	doc?: JSONContent;
	text: string;
	readOnly: boolean;
	onChange: ( doc: JSONContent, text: string ) => void;
} ) {
	const offered = useQuery< Offered >( {
		queryKey: [ 'documents', 'variables', '' ],
		queryFn: async () =>
			( await api.get< Offered >( '/documents/variables' ) ).data,
		staleTime: 5 * 60 * 1000,
	} );
	// What this editor last said, so a change from outside it — undo, redo,
	// a rewrite — is shown, and its own typing is not sent back into it.
	const said = useRef< { doc?: JSONContent; text: string } >( {
		doc,
		text,
	} );
	const editor = useEditor( {
		extensions: documentExtensions(),
		content: doc ?? fromPlain( text ),
		editable: ! readOnly,
		immediatelyRender: false,
		editorProps: {
			attributes: {
				class: 'cz-rich min-h-[4rem] px-2 py-1.5 text-sm text-fg outline-none',
				'aria-label': __( 'Words', 'cliezoo' ),
			},
		},
		onUpdate: ( { editor: changed } ) => {
			const json = changed.getJSON();
			said.current = { doc: json, text: plainOf( json ).trim() };
			onChange( json, said.current.text );
		},
	} );

	useEffect( () => {
		editor?.setEditable( ! readOnly );
	}, [ editor, readOnly ] );

	useEffect( () => {
		if (
			! editor ||
			( doc === said.current.doc &&
				( doc || text === said.current.text ) )
		) {
			return;
		}
		said.current = { doc, text };
		editor.commands.setContent( doc ?? fromPlain( text ), {
			emitUpdate: false,
		} );
	}, [ editor, doc, text ] );

	if ( ! editor ) {
		return null;
	}
	return (
		<div className="rounded border border-line-strong bg-surface focus-within:border-accent">
			{ ! readOnly && (
				<Formatting
					editor={ editor }
					variables={ offered.data?.variables ?? [] }
				/>
			) }
			<EditorContent editor={ editor } />
			<p className="px-2 pb-1.5 text-xs text-muted">
				{ __(
					'Names in double braces are filled in when the client reads it; “Only when…” leaves words out when there is nothing to say.',
					'cliezoo'
				) }
			</p>
		</div>
	);
}
