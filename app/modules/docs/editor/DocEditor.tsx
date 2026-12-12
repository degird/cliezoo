/**
 * The doc editor: a page of blocks, written the way Notion taught people
 * to — "/" for any block, "@" for people and docs, a handle beside every
 * block to move it or change it, a toolbar over selected text.
 *
 * Loaded on its own, when a doc is opened: nothing else in the app pays
 * for it.
 */
import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';
import type { Editor, JSONContent } from '@tiptap/core';
import { Plugin, PluginKey, type Transaction } from '@tiptap/pm/state';
import { Step } from '@tiptap/pm/transform';
import { EditorContent, useEditor } from '@tiptap/react';
import { Button, Dialog, TextField, toast } from '@cliezoo/ui';
import type { ApiError } from '@cliezoo/data';
import { uploadTo } from '../../../packages/app/record/upload';
import type { DocNode } from '../bits';
import { PageContext, mediaKind, type EditorPage } from './context';
import { buildExtensions, type MentionSource } from './extensions';
import { BlockHandle } from './BlockHandle';
import { InlineToolbar } from './InlineToolbar';
import { SuggestPopup } from './suggest';
import { linkable } from './nodes';
import { currentBlock, type EditorActions } from './commands';
import { EmojiPanel } from '../../../packages/app/composer/ComposerTools';

/** What the page can ask of the editor once it is ready. */
export interface EditorApi {
	getJSON: () => DocNode;
	setContent: ( doc: DocNode ) => void;
	insertAt: ( at: number, content: JSONContent | JSONContent[] ) => void;
	focus: () => void;
	/**
	 * The selected text, where it is, where the block it ends in ends, and
	 * the whole doc's text.
	 */
	selection: () => {
		from: number;
		to: number;
		after: number;
		text: string;
		all: string;
	};
	/** Puts content in place of a range. */
	replace: (
		from: number,
		to: number,
		content: JSONContent | JSONContent[]
	) => void;
	/**
	 * The editor itself and the ProseMirror classes it was built with, for
	 * an add-on that works on its steps (Pro's co-editing): the same copies,
	 * so what the add-on makes is what the editor knows.
	 */
	prosemirror: () => {
		editor: Editor;
		Plugin: typeof Plugin;
		PluginKey: typeof PluginKey;
		Step: typeof Step;
	};
}

export interface DocEditorProps {
	uid: string;
	content: DocNode | null | undefined;
	editable: boolean;
	media: EditorPage[ 'media' ];
	synced: EditorPage[ 'synced' ];
	refresh: () => void;
	onChange: ( doc: DocNode ) => void;
	actions: Omit< EditorActions, 'addFiles' | 'addEmoji' >;
	mentions: MentionSource;
	onReady?: ( api: EditorApi ) => void;
}

export default function DocEditor( {
	uid,
	content,
	editable,
	media,
	synced,
	refresh,
	onChange,
	actions,
	mentions,
	onReady,
}: DocEditorProps ) {
	const frame = useRef< HTMLDivElement >( null );
	const files = useRef< HTMLInputElement >( null );
	const fileAt = useRef< number | null >( null );
	const popupId = useId();
	const [ menuRequest, setMenuRequest ] = useState( 0 );
	const [ linking, setLinking ] = useState< string | null >( null );
	const [ emojiAt, setEmojiAt ] = useState< number | null >( null );
	// Where the emoji goes, kept in step with the doc while the picker is
	// open: an upload that lands meanwhile moves everything after it.
	const emojiPos = useRef< number | null >( null );
	useEffect( () => {
		emojiPos.current = emojiAt;
	}, [ emojiAt ] );

	// The editor is made once; what it calls out to changes, so it reads
	// the latest through refs.
	const latest = useRef( { actions, onChange, mentions } );
	latest.current = { actions, onChange, mentions };

	const upload = async ( file: File ) => {
		const done = await uploadTo( 'docs', uid, file );
		return { uid: done.uid, mime: done.mime ?? file.type, name: done.name };
	};

	/**
	 * Uploads files and puts each one in as a block.
	 *
	 * @param list Files.
	 * @param at   Where (the caret by default).
	 */
	const putFiles = async ( list: File[], at?: number | null ) => {
		for ( const file of list ) {
			try {
				const done = await upload( file );
				const node = {
					type: 'media',
					attrs: {
						file: done.uid,
						kind: mediaKind( done.mime ),
						name: done.name,
					},
				};

				const target = editor;
				if ( ! target ) {
					return;
				}
				if ( typeof at === 'number' ) {
					target.chain().focus().insertContentAt( at, node ).run();
				} else {
					target.chain().focus().insertContent( node ).run();
				}
			} catch ( error ) {
				toast.error( ( error as ApiError ).message );
			}
		}
		refresh();
	};
	const putFilesRef = useRef( putFiles );
	putFilesRef.current = putFiles;

	const extensions = useMemo(
		() =>
			buildExtensions( {
				editable,
				actions: () => ( {
					...latest.current.actions,
					addFiles: ( at?: number ) => {
						fileAt.current = at ?? null;
						files.current?.click();
					},
					addEmoji: ( at: number ) => setEmojiAt( at ),
				} ),
				mentions: {
					find: ( query ) => latest.current.mentions.find( query ),
					path: ( kind, id ) =>
						latest.current.mentions.path( kind, id ),
				},
				openBlockMenu: () => setMenuRequest( ( n ) => n + 1 ),
				askLink: ( now: Editor ) =>
					setLinking(
						String( now.getAttributes( 'link' ).href ?? '' )
					),
			} ),
		// Made once per doc: the doc's editability is fixed while it is open.
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[]
	);

	const editor = useEditor( {
		extensions,
		content: ( content ?? {
			type: 'doc',
			content: [ { type: 'paragraph' } ],
		} ) as JSONContent,
		editable,
		editorProps: {
			attributes: {
				class: 'cz-doc',
				'aria-label': __( 'Doc', 'cliezoo' ),
				'data-suggest': popupId,
				role: 'textbox',
				'aria-multiline': 'true',
				'aria-autocomplete': 'list',
				...( editable ? {} : { 'aria-readonly': 'true' } ),
			},
			handlePaste: ( _view, event ) => {
				const data = event.clipboardData;
				const list = Array.from( data?.files ?? [] );
				// Word and Excel put a picture of what was copied beside the
				// text itself: the text is what was meant.
				const words =
					!! data?.getData( 'text/html' ) ||
					!! data?.getData( 'text/plain' );
				if ( ! editable || ! list.length || words ) {
					return false;
				}
				putFilesRef.current( list );
				return true;
			},
			handleDrop: ( view, event, _slice, moved ) => {
				const list = Array.from( event.dataTransfer?.files ?? [] );
				if ( moved || ! editable || ! list.length ) {
					return false;
				}
				const at = view.posAtCoords( {
					left: event.clientX,
					top: event.clientY,
				} );
				putFilesRef.current( list, at?.pos ?? null );
				return true;
			},
		},
		onUpdate: ( { editor: now } ) =>
			latest.current.onChange( now.getJSON() as DocNode ),
	} );

	useEffect( () => {
		if ( ! editor || ! onReady ) {
			return;
		}
		onReady( {
			getJSON: () => editor.getJSON() as DocNode,
			setContent: ( doc ) =>
				editor.commands.setContent( doc as JSONContent, {
					emitUpdate: true,
				} ),
			insertAt: ( at, node ) =>
				editor
					.chain()
					.focus()
					.insertContentAt(
						Math.min( at, editor.state.doc.content.size ),
						node
					)
					.run(),
			focus: () => editor.commands.focus(),
			selection: () => {
				const { from, to, $to } = editor.state.selection;
				const doc = editor.state.doc;
				return {
					from,
					to,
					// After the top-level block, so a new block never splits
					// a sentence in two.
					after: $to.depth > 0 ? $to.after( 1 ) : doc.content.size,
					text: doc.textBetween( from, to, '\n\n' ),
					all: doc.textBetween( 0, doc.content.size, '\n\n' ),
				};
			},
			replace: ( from, to, node ) =>
				editor
					.chain()
					.focus()
					.insertContentAt( { from, to }, node )
					.run(),
			prosemirror: () => ( { editor, Plugin, PluginKey, Step } ),
		} );
	}, [ editor, onReady ] );

	useEffect( () => {
		if ( ! editor || null === emojiAt ) {
			return;
		}
		const follow = ( { transaction }: { transaction: Transaction } ) => {
			if ( null !== emojiPos.current ) {
				emojiPos.current = transaction.mapping.map( emojiPos.current );
			}
		};
		editor.on( 'transaction', follow );
		return () => {
			editor.off( 'transaction', follow );
		};
	}, [ editor, emojiAt ] );

	const page = useMemo< EditorPage >(
		() => ( {
			uid,
			media,
			synced,
			refresh,
			upload,
			path: ( kind: string, id: string ) =>
				latest.current.mentions.path( kind, id ),
		} ),
		// upload only closes over uid.
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[ uid, media, synced, refresh ]
	);

	const saveLink = ( href: string ) => {
		if ( ! editor ) {
			return;
		}
		const chain = editor.chain().focus().extendMarkRange( 'link' );
		if ( '' === href.trim() ) {
			chain.unsetLink().run();
		} else {
			chain.setLink( { href: href.trim() } ).run();
		}
		setLinking( null );
	};

	return (
		<PageContext.Provider value={ page }>
			<div ref={ frame } className="relative">
				{ editor && editable && (
					<>
						<BlockHandle
							editor={ editor }
							frame={ frame }
							actions={ {
								...actions,
								addFiles: () => files.current?.click(),
								addEmoji: ( at: number ) => setEmojiAt( at ),
							} }
							menuRequest={ menuRequest }
							docUid={ uid }
						/>
						<InlineToolbar
							editor={ editor }
							askSuggestion={ () => {
								// The words as they read now, and the
								// block they sit in: what the suggestion
								// is about, so it can be found again
								// after the doc has moved on.
								const { from, to } = editor.state.selection;
								const was = editor.state.doc.textBetween(
									from,
									to,
									' '
								);
								if ( '' === was.trim() ) {
									return;
								}
								actions.suggest(
									String(
										currentBlock( editor )?.node.attrs
											?.id ?? ''
									),
									was
								);
							} }
							askLink={ () =>
								setLinking(
									String(
										editor.getAttributes( 'link' ).href ??
											''
									)
								)
							}
						/>
					</>
				) }
				<EditorContent editor={ editor } />
				<SuggestPopup id={ popupId } />
				<input
					ref={ files }
					type="file"
					multiple
					hidden
					onChange={ ( event ) => {
						const list = Array.from( event.target.files ?? [] );
						event.target.value = '';
						putFiles( list, fileAt.current );
						fileAt.current = null;
					} }
				/>
			</div>
			<Dialog
				isOpen={ null !== emojiAt }
				onOpenChange={ ( open ) => ! open && setEmojiAt( null ) }
				size="sm"
				title={ __( 'Emoji', 'cliezoo' ) }
			>
				<EmojiPanel
					onPick={ ( char ) => {
						const at = emojiPos.current;
						if ( editor && null !== at ) {
							try {
								editor
									.chain()
									.focus()
									.insertContentAt(
										Math.min(
											Math.max( 0, at ),
											editor.state.doc.content.size
										),
										char
									)
									.run();
							} catch {
								editor
									.chain()
									.focus()
									.insertContent( char )
									.run();
							}
						}
						setEmojiAt( null );
					} }
					onClose={ () => setEmojiAt( null ) }
				/>
			</Dialog>
			<LinkDialog
				key={ linking ?? 'shut' }
				value={ linking }
				onClose={ () => setLinking( null ) }
				onSave={ saveLink }
			/>
		</PageContext.Provider>
	);
}

/**
 * Asks for the address a link goes to.
 *
 * @param root0         Props.
 * @param root0.value   The current address; null when closed.
 * @param root0.onClose Closes it.
 * @param root0.onSave  Told the address ('' removes the link).
 */
function LinkDialog( {
	value,
	onClose,
	onSave,
}: {
	value: string | null;
	onClose: () => void;
	onSave: ( href: string ) => void;
} ) {
	const [ href, setHref ] = useState( value ?? '' );
	const valid = '' === href.trim() || linkable( href.trim() );
	return (
		<Dialog
			isOpen={ null !== value }
			onOpenChange={ ( open ) => ! open && onClose() }
			title={ __( 'Link', 'cliezoo' ) }
			size="sm"
			footer={ ( close ) => (
				<>
					{ !! value && (
						<Button
							variant="ghost"
							onPress={ () => {
								onSave( '' );
								close();
							} }
						>
							{ __( 'Remove link', 'cliezoo' ) }
						</Button>
					) }
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isDisabled={ ! valid }
						onPress={ () => {
							onSave( href );
							close();
						} }
					>
						{ __( 'Save', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<form
				onSubmit={ ( event ) => {
					event.preventDefault();
					if ( valid ) {
						onSave( href );
					}
				} }
			>
				<TextField
					label={ __( 'Address', 'cliezoo' ) }
					value={ href }
					onChange={ setHref }
					placeholder="https://"
					// eslint-disable-next-line jsx-a11y/no-autofocus -- The dialog exists to type this.
					autoFocus
					errorMessage={
						valid
							? undefined
							: __(
									'Use a web address, an email (mailto:) or a phone number (tel:).',
									'cliezoo'
								)
					}
					isInvalid={ ! valid }
				/>
			</form>
		</Dialog>
	);
}
