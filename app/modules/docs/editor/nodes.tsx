/**
 * The blocks a doc has that a plain rich-text editor does not: callouts,
 * columns, pictures and recordings, embedded pages, buttons, a table of
 * contents, and blocks shown from another doc.
 *
 * Every one of them matches what the server keeps (DocContent.php): the
 * same names, the same attributes. Anything else would be dropped on
 * save.
 */
import { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Node, mergeAttributes } from '@tiptap/core';
import {
	NodeViewWrapper,
	ReactNodeViewRenderer,
	type NodeViewProps,
} from '@tiptap/react';
import { FileText, Link2, ListTree } from 'lucide-react';
import { api, type ApiError } from '@cliezoo/data';
import { cx } from '@cliezoo/ui';
import { BlockView } from '../render';
import { contentsIndent } from '../bits';
import { usePage } from './context';

/* ------------------------------------------------------------------ */
/* Callout                                                             */
/* ------------------------------------------------------------------ */

export const TONES = [ 'info', 'success', 'warning', 'danger', 'note' ];

export const Callout = Node.create( {
	name: 'callout',
	group: 'block',
	content: 'block+',
	defining: true,
	addAttributes() {
		return {
			tone: {
				default: 'info',
				parseHTML: ( el ) => el.getAttribute( 'data-tone' ) ?? 'info',
				renderHTML: ( attrs ) => ( { 'data-tone': attrs.tone } ),
			},
		};
	},
	parseHTML() {
		return [ { tag: 'div[data-type="callout"]' } ];
	},
	renderHTML( { HTMLAttributes } ) {
		return [
			'div',
			mergeAttributes( HTMLAttributes, {
				'data-type': 'callout',
				class: 'cz-callout',
			} ),
			0,
		];
	},
} );

/* ------------------------------------------------------------------ */
/* Columns                                                             */
/* ------------------------------------------------------------------ */

export const Column = Node.create( {
	name: 'column',
	content: 'block+',
	isolating: true,
	parseHTML() {
		return [ { tag: 'div[data-type="column"]' } ];
	},
	renderHTML( { HTMLAttributes } ) {
		return [
			'div',
			mergeAttributes( HTMLAttributes, {
				'data-type': 'column',
				class: 'cz-column',
			} ),
			0,
		];
	},
} );

export const Columns = Node.create( {
	name: 'columns',
	group: 'block',
	content: 'column{2,4}',
	defining: true,
	addAttributes() {
		return {
			count: {
				default: 2,
				parseHTML: ( el ) =>
					Number( el.getAttribute( 'data-count' ) ) || 2,
				renderHTML: ( attrs ) => ( { 'data-count': attrs.count } ),
			},
		};
	},
	parseHTML() {
		return [ { tag: 'div[data-type="columns"]' } ];
	},
	renderHTML( { HTMLAttributes } ) {
		return [
			'div',
			mergeAttributes( HTMLAttributes, {
				'data-type': 'columns',
				class: 'cz-columns',
			} ),
			0,
		];
	},
} );

/* ------------------------------------------------------------------ */
/* Media                                                               */
/* ------------------------------------------------------------------ */

/**
 * A caption, editable where the doc is.
 *
 * @param root0          Props.
 * @param root0.value    The caption.
 * @param root0.editable Whether it can be changed.
 * @param root0.onChange Told the new caption.
 * @param root0.alt      Whether it is the picture's description instead.
 */
function Caption( {
	value,
	editable,
	onChange,
	alt = false,
}: {
	value: string;
	editable: boolean;
	onChange: ( value: string ) => void;
	/** The picture's description for people who cannot see it, not its caption. */
	alt?: boolean;
} ) {
	const [ draft, setDraft ] = useState( value );
	useEffect( () => setDraft( value ), [ value ] );
	if ( ! editable ) {
		if ( alt ) {
			return null;
		}
		return value ? (
			<figcaption className="mt-1 text-center text-sm text-muted">
				{ value }
			</figcaption>
		) : null;
	}
	return (
		<input
			className="mt-1 h-6 w-full bg-transparent text-center text-sm text-muted outline-none placeholder:text-subtle"
			value={ draft }
			placeholder={
				alt
					? __(
							'Describe the picture for people who cannot see it',
							'cliezoo'
						)
					: __( 'Add a caption', 'cliezoo' )
			}
			aria-label={
				alt
					? __( 'Describe the picture', 'cliezoo' )
					: __( 'Caption', 'cliezoo' )
			}
			onChange={ ( event ) => setDraft( event.target.value ) }
			onBlur={ () => draft !== value && onChange( draft ) }
			onKeyDown={ ( event ) => {
				if ( 'Enter' === event.key ) {
					event.preventDefault();
					( event.target as HTMLInputElement ).blur();
				}
			} }
		/>
	);
}

function MediaView( {
	node,
	editor,
	selected,
	updateAttributes,
}: NodeViewProps ) {
	const page = usePage();
	const attrs = node.attrs as {
		file: string;
		kind: string;
		caption?: string;
		alt?: string;
		name?: string;
	};
	const file = page.media[ attrs.file ];
	const { refresh } = page;
	const [ tries, setTries ] = useState( 0 );
	// A file put in a moment ago may not have an address yet: ask for the
	// page again, a little later each time, then stop and say so.
	useEffect( () => {
		if ( file || tries >= 4 ) {
			return;
		}
		const timer = window.setTimeout( () => {
			refresh();
			setTries( ( n ) => n + 1 );
		}, [ 400, 1200, 3000, 6000 ][ tries ] );
		return () => window.clearTimeout( timer );
	}, [ file, refresh, tries ] );

	let body;
	if ( ! file ) {
		body = (
			<div className="flex h-32 items-center justify-center rounded-md bg-sunken px-4 text-center text-sm text-muted">
				{ tries >= 4
					? __(
							'This file is not available here. It may belong to another doc, or have been deleted.',
							'cliezoo'
						)
					: __( 'Loading…', 'cliezoo' ) }
			</div>
		);
	} else if ( 'image' === attrs.kind ) {
		body = (
			<img
				src={ file.url }
				// Its own description; never the file's name, which says
				// nothing about what is in it.
				alt={ attrs.alt ?? '' }
				className="mx-auto max-h-[70vh] rounded-md"
				loading="lazy"
				draggable={ false }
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
				className="flex items-center gap-2 rounded-md border border-line px-3 py-2 text-sm text-fg hover:bg-sunken"
				target="_blank"
				rel="noopener noreferrer"
			>
				<FileText size={ 16 } aria-hidden="true" />
				<span className="truncate">{ file.name }</span>
			</a>
		);
	}
	return (
		<NodeViewWrapper
			as="figure"
			className={ cx(
				'my-3 rounded-md',
				selected && 'ring-2 ring-accent'
			) }
			data-drag-handle=""
		>
			{ body }
			{ 'image' === attrs.kind && (
				<Caption
					alt
					value={ attrs.alt ?? '' }
					editable={ editor.isEditable }
					onChange={ ( text ) => updateAttributes( { alt: text } ) }
				/>
			) }
			{ 'file' !== attrs.kind && (
				<Caption
					value={ attrs.caption ?? '' }
					editable={ editor.isEditable }
					onChange={ ( caption ) => updateAttributes( { caption } ) }
				/>
			) }
		</NodeViewWrapper>
	);
}

export const Media = Node.create( {
	name: 'media',
	group: 'block',
	atom: true,
	draggable: true,
	addAttributes() {
		return {
			file: { default: null },
			kind: { default: 'file' },
			caption: { default: null },
			alt: { default: null },
			name: { default: null },
		};
	},
	parseHTML() {
		return [ { tag: 'figure[data-type="media"]' } ];
	},
	renderHTML( { HTMLAttributes } ) {
		return [
			'figure',
			mergeAttributes( HTMLAttributes, { 'data-type': 'media' } ),
		];
	},
	addNodeView() {
		return ReactNodeViewRenderer( MediaView );
	},
} );

/* ------------------------------------------------------------------ */
/* Embed                                                               */
/* ------------------------------------------------------------------ */

/**
 * Whether an address may be shown in a frame: the web, over https.
 *
 * @param value The address.
 */
export function embeddable( value: string ): boolean {
	try {
		const url = new URL( value );
		// Never this site itself, framed inside one of its own pages.
		return 'https:' === url.protocol && url.host !== window.location.host;
	} catch {
		return false;
	}
}

function EmbedView( {
	node,
	editor,
	selected,
	updateAttributes,
}: NodeViewProps ) {
	const url = String( node.attrs.url ?? '' );
	const [ draft, setDraft ] = useState( url );
	const [ note, setNote ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const height = Number( node.attrs.height ) || 400;

	// The same check the Embeds area makes: a share link becomes the
	// address a frame can show, and a site that refuses frames is said so.
	const embed = async () => {
		if ( ! embeddable( draft ) ) {
			return;
		}
		setBusy( true );
		try {
			const found = (
				await api.post< {
					embed_url: string;
					blocked: boolean;
					reason: string;
				} >( '/embeds/check', { url: draft } )
			).data;
			setNote( found.blocked ? found.reason : '' );
			// A site that will not be framed answers with no address of
			// its own. What was typed is still the address: keeping it
			// is the difference between "this one will not show here"
			// and losing it, because a block with no address is dropped
			// when the doc is saved.
			updateAttributes( { url: found.embed_url || draft } );
		} catch ( error ) {
			const problem = error as ApiError;
			// The check is a courtesy — whether the other site allows
			// itself to be framed — and the address is the person's own
			// work. Keeping it on every failure, and saying what went
			// wrong, is the difference between "we could not check this"
			// and losing what they typed: a block with no address is
			// dropped when the doc is saved.
			updateAttributes( { url: draft } );
			// Without the Embeds module, or for somebody not on the team,
			// there is no check to make and nothing to report.
			if ( 404 !== problem.status && 403 !== problem.status ) {
				setNote( problem.message );
			}
		} finally {
			setBusy( false );
		}
	};
	return (
		<NodeViewWrapper
			className={ cx(
				'my-3 rounded-md',
				selected && 'ring-2 ring-accent'
			) }
		>
			{ url && embeddable( url ) ? (
				<iframe
					src={ url }
					title={ sprintf(
						/* translators: %s: an address. */
						__( 'Embedded page: %s', 'cliezoo' ),
						url
					) }
					height={ height }
					className="w-full rounded-md border border-line bg-bg"
					sandbox="allow-scripts allow-same-origin allow-popups allow-forms allow-presentation"
					referrerPolicy="no-referrer"
					loading="lazy"
					allowFullScreen
				/>
			) : (
				editor.isEditable && (
					<form
						className="flex gap-2 rounded-md border border-dashed border-line p-3"
						onSubmit={ ( event ) => {
							event.preventDefault();
							embed();
						} }
					>
						<Link2
							size={ 16 }
							className="mt-2 text-muted"
							aria-hidden="true"
						/>
						<input
							className="min-w-0 flex-1 rounded-md border border-line-strong bg-bg px-2 py-1 text-sm"
							type="url"
							placeholder="https://"
							aria-label={ __( 'Address to embed', 'cliezoo' ) }
							value={ draft }
							onChange={ ( event ) =>
								setDraft( event.target.value )
							}
						/>
						<button
							type="submit"
							className="rounded-md bg-accent px-3 py-1 text-sm text-accent-contrast disabled:opacity-50"
							disabled={ busy || ! embeddable( draft ) }
						>
							{ __( 'Embed', 'cliezoo' ) }
						</button>
					</form>
				)
			) }
			{ !! note && (
				<p className="mt-1 text-xs text-warning" role="status">
					{ note }
				</p>
			) }
		</NodeViewWrapper>
	);
}

export const Embed = Node.create( {
	name: 'embed',
	group: 'block',
	atom: true,
	draggable: true,
	addAttributes() {
		return {
			url: { default: null },
			height: { default: 400 },
		};
	},
	parseHTML() {
		return [ { tag: 'div[data-type="embed"]' } ];
	},
	renderHTML( { HTMLAttributes } ) {
		return [
			'div',
			mergeAttributes( HTMLAttributes, { 'data-type': 'embed' } ),
		];
	},
	addNodeView() {
		return ReactNodeViewRenderer( EmbedView );
	},
} );

/* ------------------------------------------------------------------ */
/* Button                                                              */
/* ------------------------------------------------------------------ */

/**
 * Whether a button may go to an address: the web, mail, a phone, or a
 * place in the app.
 *
 * @param value The address.
 */
export function linkable( value: string ): boolean {
	if ( /^(\/(?!\/)|#)\S*$/.test( value ) ) {
		return true;
	}
	try {
		return [ 'http:', 'https:', 'mailto:', 'tel:' ].includes(
			new URL( value ).protocol
		);
	} catch {
		return false;
	}
}

function ButtonView( {
	node,
	editor,
	selected,
	updateAttributes,
}: NodeViewProps ) {
	const label = String( node.attrs.label ?? '' );
	const href = String( node.attrs.href ?? '' );
	const [ editing, setEditing ] = useState( ! label && editor.isEditable );
	const [ draft, setDraft ] = useState( { label, href } );
	const pill =
		'inline-flex items-center rounded-md bg-accent px-4 py-2 text-sm font-medium text-accent-contrast';
	return (
		<NodeViewWrapper
			className={ cx(
				'my-3 rounded-md',
				selected && 'ring-2 ring-accent'
			) }
		>
			{ editing ? (
				<form
					className="flex flex-wrap gap-2 rounded-md border border-dashed border-line p-3"
					onSubmit={ ( event ) => {
						event.preventDefault();
						if ( draft.label.trim() && linkable( draft.href ) ) {
							updateAttributes( {
								label: draft.label.trim(),
								href: draft.href,
							} );
							setEditing( false );
						}
					} }
				>
					<input
						className="min-w-0 flex-1 rounded-md border border-line-strong bg-bg px-2 py-1 text-sm"
						placeholder={ __( 'Label', 'cliezoo' ) }
						aria-label={ __( 'Button label', 'cliezoo' ) }
						value={ draft.label }
						onChange={ ( event ) =>
							setDraft( { ...draft, label: event.target.value } )
						}
					/>
					<input
						className="min-w-0 flex-[2] rounded-md border border-line-strong bg-bg px-2 py-1 text-sm"
						placeholder="https://"
						aria-label={ __( 'Where it goes', 'cliezoo' ) }
						value={ draft.href }
						onChange={ ( event ) =>
							setDraft( { ...draft, href: event.target.value } )
						}
					/>
					<button type="submit" className={ pill }>
						{ __( 'Done', 'cliezoo' ) }
					</button>
				</form>
			) : (
				<span className="flex items-center gap-2">
					<a
						href={ linkable( href ) ? href : undefined }
						className={ pill }
						target={
							href.startsWith( 'http' ) ? '_blank' : undefined
						}
						rel="noopener noreferrer"
					>
						{ label }
					</a>
					{ editor.isEditable && (
						<button
							type="button"
							className="inline-flex min-h-6 items-center px-1 text-xs text-muted underline"
							onClick={ () => setEditing( true ) }
						>
							{ __( 'Edit', 'cliezoo' ) }
						</button>
					) }
				</span>
			) }
		</NodeViewWrapper>
	);
}

export const ButtonBlock = Node.create( {
	name: 'button',
	group: 'block',
	atom: true,
	draggable: true,
	addAttributes() {
		return {
			label: { default: null },
			href: { default: null },
		};
	},
	parseHTML() {
		return [ { tag: 'div[data-type="button"]' } ];
	},
	renderHTML( { HTMLAttributes } ) {
		return [
			'div',
			mergeAttributes( HTMLAttributes, { 'data-type': 'button' } ),
		];
	},
	addNodeView() {
		return ReactNodeViewRenderer( ButtonView );
	},
} );

/* ------------------------------------------------------------------ */
/* Table of contents                                                   */
/* ------------------------------------------------------------------ */

function TocView( { editor, selected }: NodeViewProps ) {
	const read = () => {
		const out: Array< { id: string; level: number; text: string } > = [];
		editor.state.doc.descendants( ( one ) => {
			if ( 'heading' === one.type.name && one.textContent.trim() ) {
				out.push( {
					id: String( one.attrs.id ?? '' ),
					level: Number( one.attrs.level ) || 1,
					text: one.textContent,
				} );
			}
			return true;
		} );
		return out;
	};
	const [ headings, setHeadings ] = useState( read );
	useEffect( () => {
		const update = () => setHeadings( read() );
		editor.on( 'update', update );
		return () => {
			editor.off( 'update', update );
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- read() only reads the editor.
	}, [ editor ] );
	return (
		<NodeViewWrapper
			as="nav"
			aria-label={ __( 'Contents', 'cliezoo' ) }
			className={ cx(
				'my-3 rounded-md border border-line p-3',
				selected && 'ring-2 ring-accent'
			) }
		>
			<p className="mb-1 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-muted">
				<ListTree size={ 14 } aria-hidden="true" />
				{ __( 'Contents', 'cliezoo' ) }
			</p>
			{ headings.length ? (
				<ul className="space-y-0.5 text-sm">
					{ headings.map( ( one, i ) => (
						<li
							key={ one.id || i }
							className={ contentsIndent( one.level ) }
						>
							<a
								href={ `#${ one.id }` }
								className="inline-flex min-h-6 items-center text-accent-fg hover:underline"
								onClick={ ( event ) => {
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
			) : (
				<p className="text-sm text-muted">
					{ __( 'Headings you add will be listed here.', 'cliezoo' ) }
				</p>
			) }
		</NodeViewWrapper>
	);
}

export const TableOfContentsBlock = Node.create( {
	name: 'tableOfContents',
	group: 'block',
	atom: true,
	draggable: true,
	parseHTML() {
		return [ { tag: 'nav[data-type="toc"]' } ];
	},
	renderHTML( { HTMLAttributes } ) {
		return [
			'nav',
			mergeAttributes( HTMLAttributes, { 'data-type': 'toc' } ),
		];
	},
	addNodeView() {
		return ReactNodeViewRenderer( TocView );
	},
} );

/* ------------------------------------------------------------------ */
/* Synced block                                                        */
/* ------------------------------------------------------------------ */

function SyncedView( { node, selected }: NodeViewProps ) {
	const page = usePage();
	const key = `${ node.attrs.doc }#${ node.attrs.block }`;
	const source = page.synced[ key ];
	return (
		<NodeViewWrapper
			className={ cx(
				'my-3 rounded-md border-s-2 border-accent/60 ps-3',
				selected && 'ring-2 ring-accent'
			) }
		>
			<p className="mb-1 text-xs text-muted">
				{ source
					? sprintf(
							/* translators: %s: a doc's title. */
							__( 'From "%s"', 'cliezoo' ),
							source.title
						)
					: __(
							'This block comes from a doc you cannot open, or that no longer has it.',
							'cliezoo'
						) }
			</p>
			{ source && (
				<div className="cz-doc pointer-events-none">
					<BlockView
						node={ source.node }
						context={ {
							media: { ...page.media, ...( source.media ?? {} ) },
							synced: {},
							path: page.path,
						} }
					/>
				</div>
			) }
		</NodeViewWrapper>
	);
}

export const Synced = Node.create( {
	name: 'synced',
	group: 'block',
	atom: true,
	draggable: true,
	addAttributes() {
		return {
			doc: { default: null },
			block: { default: null },
		};
	},
	parseHTML() {
		return [ { tag: 'div[data-type="synced"]' } ];
	},
	renderHTML( { HTMLAttributes } ) {
		return [
			'div',
			mergeAttributes( HTMLAttributes, { 'data-type': 'synced' } ),
		];
	},
	addNodeView() {
		return ReactNodeViewRenderer( SyncedView );
	},
} );
