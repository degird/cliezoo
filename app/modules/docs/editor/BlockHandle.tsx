/**
 * The handle beside the block under the pointer: "+" adds a block below
 * it, and the grip moves it by dragging or opens what can be done to it.
 *
 * Everything here can be done from the keyboard too: Alt+Shift+Up/Down
 * moves a block, Ctrl/Cmd+D copies it, Ctrl/Cmd+/ opens this menu on the
 * block the caret is in.
 */
import { copyText } from '../../../packages/app/copy';
import { useCallback, useEffect, useRef, useState } from 'react';
import type { RefObject } from 'react';
import { __ } from '@wordpress/i18n';
import type { Editor } from '@tiptap/core';
import {
	ArrowDown,
	ArrowUp,
	Copy,
	GripVertical,
	Link2,
	MessageSquare,
	Plus,
	Trash2,
} from 'lucide-react';
import { AriaMenu, MenuItem, MenuSection, Popover } from '@cliezoo/ui';
import {
	blockAt,
	blockById,
	deleteBlock,
	duplicateBlock,
	moveBlock,
	startBlockDrag,
	turnInto,
	turnIntoOptions,
	type Block,
	type EditorActions,
} from './commands';

interface Placed {
	block: Block;
	top: number;
}

/** Blocks whose kind can be changed from the menu. */
const TURNABLE = [
	'paragraph',
	'heading',
	'bulletList',
	'orderedList',
	'taskList',
	'blockquote',
	'codeBlock',
	'callout',
	'details',
];

export function BlockHandle( {
	editor,
	frame,
	actions,
	menuRequest,
	docUid,
}: {
	editor: Editor;
	/** The element the editor sits in, which the handle is placed against. */
	frame: RefObject< HTMLDivElement | null >;
	actions: EditorActions;
	/** Bumped to open the menu on the block the caret is in. */
	menuRequest: number;
	docUid: string;
} ) {
	const [ placed, setPlaced ] = useState< Placed | null >( null );
	const [ open, setOpen ] = useState( false );
	const grip = useRef< HTMLButtonElement >( null );

	const place = useCallback(
		( block: Block | null ) => {
			const wrap = frame.current;
			if ( ! block || ! wrap ) {
				return null;
			}
			const dom = editor.view.nodeDOM( block.pos ) as HTMLElement | null;
			if ( ! dom?.getBoundingClientRect ) {
				return null;
			}
			const next = {
				block,
				top:
					dom.getBoundingClientRect().top -
					wrap.getBoundingClientRect().top,
			};
			setPlaced( next );
			return next;
		},
		[ editor, frame ]
	);

	useEffect( () => {
		const wrap = frame.current;
		if ( ! wrap ) {
			return;
		}
		const onMove = ( event: MouseEvent ) => {
			if ( open ) {
				return;
			}
			const content = editor.view.dom.getBoundingClientRect();
			const found = editor.view.posAtCoords( {
				left: Math.max(
					content.left + 8,
					Math.min( event.clientX, content.right - 8 )
				),
				top: event.clientY,
			} );
			if ( found ) {
				place(
					blockAt(
						editor,
						found.inside >= 0 ? found.inside : found.pos
					)
				);
			}
		};
		wrap.addEventListener( 'mousemove', onMove );
		return () => wrap.removeEventListener( 'mousemove', onMove );
	}, [ editor, frame, open, place ] );

	// As the doc changes under it, the handle follows its block — by the
	// block's id, since its position moves — or lets go of it.
	useEffect( () => {
		const follow = () =>
			setPlaced( ( now ) => {
				if ( ! now ) {
					return now;
				}
				const same = blockById(
					editor,
					String( now.block.node.attrs.id ?? '' )
				);
				const dom = same
					? ( editor.view.nodeDOM( same.pos ) as HTMLElement | null )
					: null;
				const wrap = frame.current;
				if ( ! same || ! dom?.getBoundingClientRect || ! wrap ) {
					return null;
				}
				return {
					block: same,
					top:
						dom.getBoundingClientRect().top -
						wrap.getBoundingClientRect().top,
				};
			} );
		editor.on( 'update', follow );
		return () => {
			editor.off( 'update', follow );
		};
	}, [ editor, frame ] );

	// From the keyboard: the block the caret is in.
	useEffect( () => {
		if ( ! menuRequest ) {
			return;
		}
		if ( place( blockAt( editor, editor.state.selection.from ) ) ) {
			setOpen( true );
		}
	}, [ menuRequest, editor, place ] );

	if ( ! placed || ! editor.isEditable ) {
		return null;
	}
	const { block } = placed;
	const id = String( block.node.attrs.id ?? '' );
	const turnable = TURNABLE.includes( block.node.type.name );
	const fresh = () =>
		blockById( editor, id ) ?? blockAt( editor, block.pos + 1 ) ?? block;

	const addBelow = () => {
		const empty =
			'paragraph' === block.node.type.name &&
			0 === block.node.content.size;
		if ( empty ) {
			editor
				.chain()
				.focus()
				.setTextSelection( block.pos + 1 )
				.insertContent( '/' )
				.run();
			return;
		}
		const end = block.pos + block.node.nodeSize;
		editor
			.chain()
			.focus()
			.insertContentAt( end, { type: 'paragraph' } )
			.setTextSelection( end + 1 )
			.insertContent( '/' )
			.run();
	};

	const run = ( key: string ) => {
		setOpen( false );
		const now = fresh();
		const option = turnIntoOptions().find( ( one ) => one.id === key );
		if ( option ) {
			turnInto( editor, now, option );
			return;
		}
		switch ( key ) {
			case 'up':
				moveBlock( editor, now, -1 );
				break;
			case 'down':
				moveBlock( editor, now, 1 );
				break;
			case 'duplicate':
				duplicateBlock( editor, now );
				break;
			case 'link': {
				copyText(
					actions.linkTo( id ),
					__( 'Link to the block copied.', 'cliezoo' )
				);
				break;
			}
			case 'synced': {
				copyText(
					`${ docUid }#${ id }`,
					__(
						'Copied. Paste it into "Block from another doc" in any doc.',
						'cliezoo'
					)
				);
				break;
			}
			case 'comment':
				actions.comment( id );
				break;
			case 'delete':
				deleteBlock( editor, now );
				break;
		}
	};

	return (
		<div
			className="cz-no-print absolute -start-14 z-10 flex items-center gap-0.5"
			style={ { top: placed.top } }
		>
			<button
				type="button"
				className="flex size-6 items-center justify-center rounded text-subtle hover:bg-sunken hover:text-fg"
				aria-label={ __( 'Add a block below', 'cliezoo' ) }
				onClick={ addBelow }
			>
				<Plus size={ 16 } aria-hidden="true" />
			</button>
			<button
				ref={ grip }
				type="button"
				draggable
				className="flex h-6 w-5 cursor-grab items-center justify-center rounded text-subtle hover:bg-sunken hover:text-fg active:cursor-grabbing"
				aria-label={ __(
					'Drag to move, or open the block menu',
					'cliezoo'
				) }
				aria-haspopup="menu"
				aria-expanded={ open }
				onClick={ () => setOpen( true ) }
				onDragStart={ ( event ) => {
					const now = fresh();
					startBlockDrag( editor, now.pos, event.dataTransfer );
					const shown = editor.view.nodeDOM( now.pos );
					if ( shown instanceof HTMLElement ) {
						event.dataTransfer.setDragImage( shown, 0, 0 );
					}
				} }
				onDragEnd={ () => {
					// A drag that ended anywhere but in the doc must not be
					// dropped later by the next thing dropped in.
					(
						editor.view as unknown as { dragging: unknown }
					 ).dragging = null;
					setPlaced( null );
				} }
			>
				<GripVertical size={ 16 } aria-hidden="true" />
			</button>
			<Popover
				triggerRef={ grip }
				isOpen={ open }
				onOpenChange={ setOpen }
				placement="bottom start"
			>
				<AriaMenu
					aria-label={ __( 'Block', 'cliezoo' ) }
					className="max-h-[70vh] overflow-auto p-1 outline-none"
					onAction={ ( key: unknown ) => run( String( key ) ) }
					// Opening the menu is asking to choose from it.
					// eslint-disable-next-line jsx-a11y/no-autofocus
					autoFocus="first"
				>
					{ turnable && (
						<MenuSection
							id="turn"
							title={ __( 'Turn into', 'cliezoo' ) }
						>
							{ turnIntoOptions().map( ( option ) => {
								const Icon = option.icon;
								return (
									<MenuItem
										key={ option.id }
										id={ option.id }
										icon={
											Icon && (
												<Icon
													size={ 15 }
													aria-hidden="true"
												/>
											)
										}
									>
										{ option.label }
									</MenuItem>
								);
							} ) }
						</MenuSection>
					) }
					<MenuSection id="do">
						<MenuItem
							id="up"
							shortcut="Alt+Shift+↑"
							icon={ <ArrowUp size={ 15 } aria-hidden="true" /> }
							isDisabled={ 0 === block.index }
						>
							{ __( 'Move up', 'cliezoo' ) }
						</MenuItem>
						<MenuItem
							id="down"
							shortcut="Alt+Shift+↓"
							icon={
								<ArrowDown size={ 15 } aria-hidden="true" />
							}
							isDisabled={
								block.index >= editor.state.doc.childCount - 1
							}
						>
							{ __( 'Move down', 'cliezoo' ) }
						</MenuItem>
						<MenuItem
							id="duplicate"
							shortcut="Ctrl+D"
							icon={ <Copy size={ 15 } aria-hidden="true" /> }
						>
							{ __( 'Duplicate', 'cliezoo' ) }
						</MenuItem>
						<MenuItem
							id="link"
							icon={ <Link2 size={ 15 } aria-hidden="true" /> }
							isDisabled={ ! id }
						>
							{ __( 'Copy link to block', 'cliezoo' ) }
						</MenuItem>
						<MenuItem
							id="synced"
							icon={ <Copy size={ 15 } aria-hidden="true" /> }
							isDisabled={ ! id }
						>
							{ __( 'Copy to use in another doc', 'cliezoo' ) }
						</MenuItem>
						<MenuItem
							id="comment"
							icon={
								<MessageSquare size={ 15 } aria-hidden="true" />
							}
							isDisabled={ ! id }
						>
							{ __( 'Comment', 'cliezoo' ) }
						</MenuItem>
					</MenuSection>
					<MenuSection id="remove">
						<MenuItem
							id="delete"
							danger
							icon={ <Trash2 size={ 15 } aria-hidden="true" /> }
						>
							{ __( 'Delete', 'cliezoo' ) }
						</MenuItem>
					</MenuSection>
				</AriaMenu>
			</Popover>
		</div>
	);
}
