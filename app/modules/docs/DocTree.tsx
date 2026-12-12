/**
 * The docs as a tree, which the team can rearrange by dragging: a doc
 * dropped on the top or bottom edge of another goes beside it, dropped
 * on its middle goes inside it. "Move to…" on a doc does the same from
 * the keyboard.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Link } from '@tanstack/react-router';
import { ChevronRight, GripVertical, Plus } from 'lucide-react';
import { api, useQueryClient, type ApiError } from '@cliezoo/data';
import { cx, toast } from '@cliezoo/ui';
import { untitled, withPages, type TreeNode, type TreeRow } from './bits';

export type Where = 'before' | 'after' | 'inside';

/**
 * Where a doc dropped on another ends up: the doc it goes inside (null:
 * the top) and its place among the pages there — counted without the
 * doc itself, as the server counts. Null when it cannot go there.
 *
 * @param rows    Every doc in the tree.
 * @param dragged The doc being moved.
 * @param target  The doc it was dropped on.
 * @param where   Which part of it.
 */
export function dropTarget(
	rows: TreeRow[],
	dragged: string,
	target: string,
	where: Where
): { parent: string | null; position: number } | null {
	if ( withPages( rows, dragged ).has( target ) ) {
		return null;
	}
	const on = rows.find( ( row ) => row.uid === target );
	if ( ! on ) {
		return null;
	}
	const known = new Set( rows.map( ( row ) => row.uid ) );
	const parentOf = ( row: TreeRow ) =>
		row.parent && known.has( row.parent ) ? row.parent : null;
	const siblings = ( parent: string | null ) =>
		rows
			.filter(
				( row ) => parentOf( row ) === parent && row.uid !== dragged
			)
			.sort(
				( a, b ) =>
					( a.position ?? Number.MAX_SAFE_INTEGER ) -
						( b.position ?? Number.MAX_SAFE_INTEGER ) ||
					a.title.localeCompare( b.title )
			);
	if ( 'inside' === where ) {
		return { parent: target, position: siblings( target ).length };
	}
	const parent = parentOf( on );
	const index = siblings( parent ).findIndex( ( row ) => row.uid === target );
	return {
		parent,
		position: 'before' === where ? index : index + 1,
	};
}

interface Dragging {
	uid: string;
	over: string;
	where: Where;
}

export function DocTree( {
	nodes,
	rows,
	open,
	onToggle,
	onAdd,
	canEdit,
}: {
	nodes: TreeNode[];
	rows: TreeRow[];
	open: Set< string >;
	onToggle: ( uid: string ) => void;
	onAdd: ( uid: string ) => void;
	canEdit: boolean;
} ) {
	const queries = useQueryClient();
	const [ drag, setDrag ] = useState< Dragging | null >( null );

	const drop = async ( state: Dragging ) => {
		const to = dropTarget( rows, state.uid, state.over, state.where );
		setDrag( null );
		if ( ! to ) {
			return;
		}
		try {
			await api.post( `/docs/${ state.uid }/move`, {
				...( to.parent ? { parent: to.parent } : {} ),
				position: to.position,
			} );
			if ( to.parent && ! open.has( to.parent ) ) {
				onToggle( to.parent );
			}
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			queries.invalidateQueries( { queryKey: [ 'docs' ] } );
		}
	};

	const level = ( list: TreeNode[], depth: number ) => (
		<ul>
			{ list.map( ( node ) => {
				const expanded = open.has( node.uid );
				const here = drag?.over === node.uid ? drag.where : null;
				return (
					<li key={ node.uid }>
						<div
							className={ cx(
								// On a touch screen the two buttons on each row are
								// always showing rather than waiting for a hover, so
								// the rows need the room a finger asks for: 24px of
								// clear space around each one, which a 32px row does
								// not leave.
								'group flex items-center gap-0.5 rounded-md border-y-2 border-transparent pe-1 hover:bg-sunken [@media(hover:none)]:py-1',
								'before' === here && 'border-t-accent',
								'after' === here && 'border-b-accent',
								'inside' === here && 'bg-accent-subtle',
								drag?.uid === node.uid && 'opacity-50'
							) }
							style={ { paddingInlineStart: depth * 12 } }
							onDragOver={ ( event ) => {
								if ( ! drag || drag.uid === node.uid ) {
									return;
								}
								const box =
									event.currentTarget.getBoundingClientRect();
								const y =
									( event.clientY - box.top ) / box.height;
								let where: Where = 'inside';
								if ( y < 0.25 ) {
									where = 'before';
								} else if ( y > 0.75 ) {
									where = 'after';
								}
								if (
									! dropTarget(
										rows,
										drag.uid,
										node.uid,
										where
									)
								) {
									return;
								}
								event.preventDefault();
								event.dataTransfer.dropEffect = 'move';
								if (
									drag.over !== node.uid ||
									drag.where !== where
								) {
									setDrag( {
										...drag,
										over: node.uid,
										where,
									} );
								}
							} }
							onDrop={ ( event ) => {
								event.preventDefault();
								if ( drag && drag.over === node.uid ) {
									drop( drag );
								}
							} }
						>
							<button
								type="button"
								className={ cx(
									'flex size-6 shrink-0 items-center justify-center rounded text-subtle hover:text-fg',
									! node.children.length && 'invisible'
								) }
								aria-label={
									expanded
										? sprintf(
												/* translators: %s: a doc's title. */
												__(
													'Hide the pages in %s',
													'cliezoo'
												),
												node.title || untitled()
											)
										: sprintf(
												/* translators: %s: a doc's title. */
												__(
													'Show the pages in %s',
													'cliezoo'
												),
												node.title || untitled()
											)
								}
								aria-expanded={ expanded }
								tabIndex={ node.children.length ? 0 : -1 }
								onClick={ () => onToggle( node.uid ) }
							>
								<ChevronRight
									size={ 14 }
									aria-hidden="true"
									className={ cx(
										'transition-transform',
										expanded && 'rotate-90'
									) }
								/>
							</button>
							<Link
								to="/docs/$uid"
								params={ { uid: node.uid } }
								className="flex min-w-0 flex-1 items-center gap-1.5 py-1 text-sm text-fg"
								activeProps={ { className: 'font-semibold' } }
								draggable={ false }
							>
								<span
									aria-hidden="true"
									className="w-5 shrink-0 text-center"
								>
									{ node.icon || '📄' }
								</span>
								<span className="truncate">
									{ node.title || untitled() }
								</span>
							</Link>
							{ canEdit && (
								<>
									<span
										// Dragging is for the pointer; "Move to…" on the
										// doc is the same for the keyboard, and the same
										// again on a touch screen, which cannot drag this
										// at all — so the handle stays away there rather
										// than offering something that does nothing.
										aria-hidden="true"
										draggable
										className="flex size-6 shrink-0 cursor-grab items-center justify-center text-subtle opacity-0 group-hover:opacity-100 [@media(hover:none)]:hidden"
										onDragStart={ ( event ) => {
											event.dataTransfer.effectAllowed =
												'move';
											event.dataTransfer.setData(
												'text/plain',
												node.title
											);
											setDrag( {
												uid: node.uid,
												over: '',
												where: 'inside',
											} );
										} }
										onDragEnd={ () => setDrag( null ) }
									>
										<GripVertical size={ 14 } />
									</span>
									<button
										type="button"
										className="flex size-6 shrink-0 items-center justify-center rounded text-subtle opacity-0 hover:text-fg focus:opacity-100 group-hover:opacity-100 [@media(hover:none)]:opacity-100"
										aria-label={ sprintf(
											/* translators: %s: a doc's title. */
											__(
												'Add a page inside %s',
												'cliezoo'
											),
											node.title || untitled()
										) }
										onClick={ () => onAdd( node.uid ) }
									>
										<Plus size={ 14 } aria-hidden="true" />
									</button>
								</>
							) }
						</div>
						{ expanded &&
							!! node.children.length &&
							level( node.children, depth + 1 ) }
					</li>
				);
			} ) }
		</ul>
	);

	return level( nodes, 0 );
}
