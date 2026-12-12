/**
 * A doc, read: its blocks turned straight into the page, without the
 * editor.
 *
 * Whoever cannot change a doc — a client reading an article, a teammate
 * with view access — gets this instead of the editor, so reading costs a
 * few kilobytes rather than a word processor. Nothing is set as HTML: the
 * blocks become elements, their text stays text, and a link goes only
 * where the server already agreed it may (DocContent.php).
 */
import { Fragment, createContext, useContext } from 'react';
import type { ReactNode } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { FileText } from 'lucide-react';
import { safeHref } from '@cliezoo/data';
import {
	contentsIndent,
	type DocNode,
	type DocPage,
	type MediaFile,
} from './bits';

export interface ViewContext {
	media: Record< string, MediaFile >;
	synced: DocPage[ 'synced' ];
	/** Where a mention goes. */
	path: ( kind: string, uid: string ) => string;
}

const View = createContext< ViewContext >( {
	media: {},
	synced: {},
	path: () => '#',
} );

/**
 * A run of text, with its marks around it.
 *
 * @param root0      Props.
 * @param root0.node A text node.
 */
function Text( { node }: { node: DocNode } ) {
	let out: ReactNode = node.text ?? '';
	for ( const mark of node.marks ?? [] ) {
		const color = String( mark.attrs?.color ?? '' ) || undefined;
		switch ( mark.type ) {
			case 'bold':
				out = <strong>{ out }</strong>;
				break;
			case 'italic':
				out = <em>{ out }</em>;
				break;
			case 'underline':
				out = <u>{ out }</u>;
				break;
			case 'strike':
				out = <s>{ out }</s>;
				break;
			case 'code':
				out = <code>{ out }</code>;
				break;
			case 'highlight':
				out = <mark data-hl={ color }>{ out }</mark>;
				break;
			case 'textStyle':
				out = <span data-color={ color }>{ out }</span>;
				break;
			case 'link': {
				const href = safeHref( mark.attrs?.href );
				out = href ? (
					<a
						href={ href }
						rel="noopener noreferrer"
						target={
							/^https?:/.test( href ) ? '_blank' : undefined
						}
					>
						{ out }
					</a>
				) : (
					out
				);
				break;
			}
		}
	}
	return <>{ out }</>;
}

/**
 * A node's children.
 *
 * @param root0      Props.
 * @param root0.node The node.
 */
function Children( { node }: { node: DocNode } ) {
	return (
		<>
			{ ( node.content ?? [] ).map( ( child, i ) => (
				// Blocks keep their own ids; text does not, and never moves.
				<Block key={ String( child.attrs?.id ?? i ) } node={ child } />
			) ) }
		</>
	);
}

/**
 * One node of a doc.
 *
 * @param root0      Props.
 * @param root0.node The node.
 */
export function Block( { node }: { node: DocNode } ) {
	const view = useContext( View );
	const attrs = node.attrs ?? {};
	const id = attrs.id ? String( attrs.id ) : undefined;
	switch ( node.type ) {
		case 'doc':
			return <Children node={ node } />;
		case 'text':
			return <Text node={ node } />;
		case 'hardBreak':
			return <br />;
		case 'paragraph':
			return (
				<p id={ id }>
					<Children node={ node } />
				</p>
			);
		case 'heading': {
			const level = Math.min(
				6,
				Math.max( 1, Number( attrs.level ) || 1 )
			);
			const Tag = `h${ level }` as
				'h1' | 'h2' | 'h3' | 'h4' | 'h5' | 'h6';
			return (
				<Tag id={ id }>
					<Children node={ node } />
				</Tag>
			);
		}
		case 'blockquote':
			return (
				<blockquote id={ id }>
					<Children node={ node } />
				</blockquote>
			);
		case 'bulletList':
			return (
				<ul id={ id }>
					<Children node={ node } />
				</ul>
			);
		case 'orderedList':
			return (
				<ol id={ id } start={ Number( attrs.start ) || undefined }>
					<Children node={ node } />
				</ol>
			);
		case 'listItem':
			return (
				<li>
					<Children node={ node } />
				</li>
			);
		case 'taskList':
			return (
				<ul id={ id } data-type="taskList">
					<Children node={ node } />
				</ul>
			);
		case 'taskItem':
			return (
				<li data-checked={ attrs.checked ? 'true' : 'false' }>
					<span className="cz-check">
						<input
							type="checkbox"
							checked={ !! attrs.checked }
							readOnly
							disabled
							aria-label={
								attrs.checked
									? __( 'Done', 'cliezoo' )
									: __( 'Not done', 'cliezoo' )
							}
						/>
					</span>
					<div>
						<Children node={ node } />
					</div>
				</li>
			);
		case 'codeBlock':
			return (
				<pre id={ id }>
					<code>
						{ ( node.content ?? [] )
							.map( ( one ) => one.text ?? '' )
							.join( '' ) }
					</code>
				</pre>
			);
		case 'horizontalRule':
			return <hr id={ id } />;
		case 'table':
			return (
				<div className="tableWrapper">
					<table id={ id }>
						<tbody>
							<Children node={ node } />
						</tbody>
					</table>
				</div>
			);
		case 'tableRow':
			return (
				<tr>
					<Children node={ node } />
				</tr>
			);
		case 'tableHeader':
		case 'tableCell': {
			const Cell = 'tableHeader' === node.type ? 'th' : 'td';
			return (
				<Cell
					colSpan={ Number( attrs.colspan ) || undefined }
					rowSpan={ Number( attrs.rowspan ) || undefined }
				>
					<Children node={ node } />
				</Cell>
			);
		}
		case 'details': {
			const summary = ( node.content ?? [] ).find(
				( one ) => 'detailsSummary' === one.type
			);
			const body = ( node.content ?? [] ).find(
				( one ) => 'detailsContent' === one.type
			);
			return (
				<details
					id={ id }
					open={ !! attrs.open }
					className="cz-details"
					data-heading={
						Number( attrs.heading ) > 0
							? String( attrs.heading )
							: undefined
					}
				>
					<summary>
						{ summary ? <Children node={ summary } /> : null }
					</summary>
					{ body ? <Children node={ body } /> : null }
				</details>
			);
		}
		case 'callout':
			return (
				<div
					id={ id }
					className="cz-callout"
					data-tone={ String( attrs.tone ?? 'info' ) }
				>
					<Children node={ node } />
				</div>
			);
		case 'columns':
			return (
				<div
					id={ id }
					className="cz-columns"
					data-count={ Number( attrs.count ) || 2 }
				>
					<Children node={ node } />
				</div>
			);
		case 'column':
			return (
				<div className="cz-column">
					<Children node={ node } />
				</div>
			);
		case 'mention': {
			const kind = String( attrs.kind ?? '' );
			const uid = String( attrs.id ?? '' );
			return (
				<a
					href={ view.path( kind, uid ) }
					data-mention=""
					data-kind={ kind }
					data-id={ uid }
				>
					@{ String( attrs.label ?? '' ) }
				</a>
			);
		}
		case 'media': {
			const file = view.media[ String( attrs.file ?? '' ) ];
			const caption = attrs.caption ? String( attrs.caption ) : '';
			if ( ! file ) {
				return null;
			}
			let body: ReactNode;
			if ( 'image' === attrs.kind ) {
				body = (
					<img
						src={ file.url }
						alt={ caption || file.name }
						className="mx-auto max-h-[70vh] rounded-md"
						loading="lazy"
					/>
				);
			} else if ( 'video' === attrs.kind ) {
				body = (
					<video
						src={ file.url }
						controls
						preload="metadata"
						className="w-full rounded-md"
					/>
				);
			} else if ( 'audio' === attrs.kind ) {
				body = <audio src={ file.url } controls className="w-full" />;
			} else {
				body = (
					<a
						href={ file.url }
						className="flex items-center gap-2 rounded-md border border-line px-3 py-2 text-sm text-fg no-underline hover:bg-sunken"
						target="_blank"
						rel="noopener noreferrer"
					>
						<FileText size={ 16 } aria-hidden="true" />
						<span className="truncate">{ file.name }</span>
					</a>
				);
			}
			return (
				<figure id={ id } className="my-3">
					{ body }
					{ caption && 'file' !== attrs.kind && (
						<figcaption className="mt-1 text-center text-sm text-muted">
							{ caption }
						</figcaption>
					) }
				</figure>
			);
		}
		case 'embed': {
			const url = String( attrs.url ?? '' );
			let host = '';
			try {
				host = new URL( url ).host;
			} catch {
				return null;
			}
			if (
				! url.startsWith( 'https://' ) ||
				host === window.location.host
			) {
				return null;
			}
			return (
				<iframe
					id={ id }
					src={ url }
					title={ sprintf(
						/* translators: %s: an address. */
						__( 'Embedded page: %s', 'cliezoo' ),
						url
					) }
					height={ Number( attrs.height ) || 400 }
					className="my-3 w-full rounded-md border border-line bg-bg"
					sandbox="allow-scripts allow-same-origin allow-popups allow-forms allow-presentation"
					referrerPolicy="no-referrer"
					loading="lazy"
					allowFullScreen
				/>
			);
		}
		case 'button': {
			const href = safeHref( attrs.href );
			return href ? (
				<p id={ id }>
					<a
						href={ href }
						className="inline-flex items-center rounded-md bg-accent px-4 py-2 text-sm font-medium text-accent-contrast no-underline"
						rel="noopener noreferrer"
						target={
							/^https?:/.test( href ) ? '_blank' : undefined
						}
					>
						{ String( attrs.label ?? '' ) }
					</a>
				</p>
			) : null;
		}
		case 'synced': {
			const source = view.synced[ `${ attrs.doc }#${ attrs.block }` ];
			return source ? (
				<View.Provider
					value={ {
						...view,
						media: { ...view.media, ...( source.media ?? {} ) },
					} }
				>
					<div id={ id }>
						<Block node={ source.node } />
					</div>
				</View.Provider>
			) : null;
		}
		case 'tableOfContents':
			return null;
		default:
			return node.content ? <Children node={ node } /> : null;
	}
}

/**
 * The headings of a doc, for its contents.
 *
 * @param doc The doc.
 */
function headings( doc: DocNode ) {
	const out: Array< { id: string; level: number; text: string } > = [];
	const walk = ( node: DocNode ) => {
		if ( 'heading' === node.type && node.attrs?.id ) {
			const text = ( node.content ?? [] )
				.map( ( one ) => one.text ?? '' )
				.join( '' )
				.trim();
			if ( text ) {
				out.push( {
					id: String( node.attrs.id ),
					level: Number( node.attrs.level ) || 1,
					text,
				} );
			}
		}
		( node.content ?? [] ).forEach( walk );
	};
	walk( doc );
	return out;
}

/**
 * A whole doc, read.
 *
 * @param root0         Props.
 * @param root0.doc     The doc's blocks.
 * @param root0.context Its pictures, borrowed blocks and links.
 */
export function DocView( {
	doc,
	context,
}: {
	doc: DocNode | null | undefined;
	context: ViewContext;
} ) {
	const root = doc ?? { type: 'doc', content: [] };
	const hasContents = ( root.content ?? [] ).some(
		( one ) => 'tableOfContents' === one.type
	);
	const list = hasContents ? headings( root ) : [];
	return (
		<View.Provider value={ context }>
			<div className="cz-doc">
				{ ( root.content ?? [] ).map( ( node, i ) =>
					'tableOfContents' === node.type ? (
						<nav
							key={ String( node.attrs?.id ?? i ) }
							aria-label={ __( 'Contents', 'cliezoo' ) }
							className="my-3 rounded-md border border-line p-3"
						>
							<ul className="space-y-0.5 text-sm">
								{ list.map( ( one ) => (
									<li
										key={ one.id }
										className={ contentsIndent(
											one.level
										) }
									>
										<a
											href={ `#${ one.id }` }
											className="inline-flex min-h-6 items-center"
											onClick={ ( event ) => {
												// In the page, not the address:
												// the app may route by the hash.
												event.preventDefault();
												document
													.getElementById( one.id )
													?.scrollIntoView( {
														behavior: 'smooth',
														block: 'start',
													} );
											} }
										>
											{ one.text }
										</a>
									</li>
								) ) }
							</ul>
						</nav>
					) : (
						<Fragment key={ String( node.attrs?.id ?? i ) }>
							<Block node={ node } />
						</Fragment>
					)
				) }
			</div>
		</View.Provider>
	);
}

/**
 * One borrowed block, inside the editor: read, not edited here.
 *
 * @param root0         Props.
 * @param root0.node    The block.
 * @param root0.context Its pictures and links.
 */
export function BlockView( {
	node,
	context,
}: {
	node: DocNode;
	context: ViewContext;
} ) {
	return (
		<View.Provider value={ context }>
			<Block node={ node } />
		</View.Provider>
	);
}
