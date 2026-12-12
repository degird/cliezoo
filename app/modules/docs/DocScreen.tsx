/**
 * One doc: its name, icon and cover, its blocks, the pages inside it, and
 * the team's comments beside it.
 *
 * The team writes here; everything saves as it is written. A client reads
 * the same page — a doc shared with them, or an article in the knowledge
 * base — without the tools, and says whether it helped.
 */
import {
	Suspense,
	lazy,
	useCallback,
	useEffect,
	useRef,
	useState,
	type ComponentType,
} from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { copyText } from '../../packages/app/copy';
import {
	Link,
	useNavigate,
	useParams,
	useSearch,
} from '@tanstack/react-router';
import {
	Archive,
	ArchiveRestore,
	ClipboardCheck,
	Copy,
	Download,
	FilePlus2,
	FolderInput,
	ImagePlus,
	LayoutTemplate,
	Link2,
	MessageSquare,
	MoreHorizontal,
	Printer,
	Share2,
	SmilePlus,
	Tags,
	Trash2,
	Upload,
} from 'lucide-react';
import {
	api,
	downloadSent,
	formatRelative,
	getBoot,
	useQueryClient,
	type ApiError,
	type ProFeature,
} from '@cliezoo/data';
import {
	Alert,
	Badge,
	Button,
	ConfirmDialog,
	Dialog,
	ErrorState,
	IconButton,
	Menu,
	MenuItem,
	MenuSection,
	MenuTrigger,
	ProChip,
	ProInfoBody,
	Skeleton,
	TextField,
	cx,
	proFeaturesFor,
	toast,
} from '@cliezoo/ui';
import { CommentsPanel } from '../../packages/app/composer/CommentsPanel';
import type { Message } from '../../packages/app/composer/MessageItem';
import { FavouriteButton } from '../../packages/app/FavouriteButton';
import { WatchButton } from '../../packages/app/WatchButton';
import { ShareDialog } from '../../packages/app';
import { uploadTo } from '../../packages/app/record/upload';
import { recordPath, registry } from '../../packages/app/registry';
import { Slot, useSlotFills } from '../../packages/app/slot';
import {
	untitled,
	useDocPage,
	useDocTree,
	type DocNode,
	type DocPage,
	type DocRow,
} from './bits';
import {
	IconDialog,
	MoveDialog,
	SyncedDialog,
	TagsDialog,
	TemplateDialog,
} from './DocDialogs';
import { fromMarkdown, toMarkdown } from './markdown';
import type { JSONContent } from '@tiptap/core';
import { AiMenu } from '../../packages/app/ai/AiMenu';
import { DocView } from './render';
import { useAutosave } from './useAutosave';
import type { EditorApi } from './editor/DocEditor';
import type { SuggestItem } from './editor/suggest';

const DocEditor = lazy(
	() => import( /* webpackChunkName: "docs-editor" */ './editor/DocEditor' )
);

export default function DocScreen() {
	const { uid } = useParams( { strict: false } ) as { uid: string };
	return <OneDoc key={ uid } uid={ uid } />;
}

/**
 * Downloads text as a file.
 *
 * @param name     File name.
 * @param text     Its content.
 * @param mimeType Its type.
 */
function download( name: string, text: string, mimeType: string ) {
	const url = URL.createObjectURL( new Blob( [ text ], { type: mimeType } ) );
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = name;
	link.click();
	window.setTimeout( () => URL.revokeObjectURL( url ), 1000 );
}

/**
 * A file name from a title.
 *
 * @param title The title.
 */
function fileName( title: string ): string {
	return (
		title
			.replace( /[\\/:*?"<>|]+/g, '' )
			.trim()
			.slice( 0, 80 ) || 'doc'
	);
}

/**
 * Whether a doc has anything in it to lose: any words, a picture, a file —
 * anything but the one empty paragraph a new doc starts as.
 *
 * @param node The doc's blocks.
 */
function hasWriting( node: DocNode | null | undefined ): boolean {
	return ( node?.content ?? [] ).some(
		( block ) =>
			'paragraph' !== block.type || !! ( block.content ?? [] ).length
	);
}

/**
 * The full address of a place in the app, for a link in a doc.
 *
 * @param path The app path ("/docs/…").
 */
function appHref( path: string ): string {
	if ( ! path ) {
		return '#';
	}
	const { appUrl, pretty } = getBoot().routes;
	return pretty
		? appUrl.replace( /\/$/, '' ) + path
		: `${ appUrl }#${ path }`;
}

/**
 * The first words of a block, for a comment about it.
 *
 * @param id The block's id.
 */
export function blockSnippet( id: string ): string {
	const text = ( blockElement( id )?.textContent ?? '' )
		.replace( /\s+/g, ' ' )
		.trim();
	return text.length > 60 ? text.slice( 0, 57 ) + '…' : text;
}

/**
 * The block a doc's id belongs to, whichever way it is written down.
 *
 * The reader gives a block a real `id`; the editor's own extension
 * writes it as `data-id`. Looking only for the first meant every
 * comment made from inside the editor quoted "this part" rather than
 * the words it was about.
 *
 * @param id The block's id.
 */
export function blockElement( id: string ): Element | null {
	if ( '' === id ) {
		return null;
	}
	return (
		document.getElementById( id ) ??
		document.querySelector( `[data-id="${ id }"]` )
	);
}

/**
 * A comment that proposes different words, and the button that makes
 * the change. Accepting it is an ordinary edit to the doc, so the
 * history, the activity line and the search index all see it; the
 * comment is then settled, so the rail keeps what was decided.
 *
 * @param root0          Props.
 * @param root0.comment  The comment.
 * @param root0.onAccept Makes the change and settles the comment.
 */
function Suggestion( {
	comment,
	onAccept,
}: {
	comment: Message;
	onAccept: () => Promise< void >;
} ) {
	const [ busy, setBusy ] = useState( false );
	const anchor = comment.anchor ?? null;
	if ( ! anchor || 'suggestion' !== anchor.kind ) {
		return null;
	}
	const was = String( anchor.was ?? '' );
	const now = String( anchor.now ?? '' );
	return (
		<div className="ms-10 mb-2 rounded-lg border border-line bg-sunken p-2 text-sm">
			<p className="mb-1 text-xs font-semibold uppercase tracking-wide text-subtle">
				{ __( 'Suggested edit', 'cliezoo' ) }
			</p>
			<p className="text-muted line-through">{ was }</p>
			<p className="text-fg">{ now }</p>
			{ comment.resolved ? (
				<p className="mt-1 text-xs text-muted">
					{ __( 'Settled.', 'cliezoo' ) }
				</p>
			) : (
				<Button
					size="sm"
					className="mt-2"
					isPending={ busy }
					onPress={ async () => {
						setBusy( true );
						try {
							await onAccept();
							toast.success(
								__( 'The edit is made.', 'cliezoo' )
							);
						} catch ( error ) {
							toast.error( ( error as ApiError ).message );
						} finally {
							setBusy( false );
						}
					} }
				>
					{ __( 'Accept', 'cliezoo' ) }
				</Button>
			) }
		</div>
	);
}

function OneDoc( { uid }: { uid: string } ) {
	const queries = useQueryClient();
	const navigate = useNavigate();
	const user = getBoot().user;
	const staff = 'staff' === user?.kind;
	const page = useDocPage( uid );
	const tree = useDocTree();
	const editorApi = useRef< EditorApi | null >( null );
	const markdownInput = useRef< HTMLInputElement >( null );
	const coverInput = useRef< HTMLInputElement >( null );
	const [ open, setOpen ] = useState( '' );
	const [ comments, setComments ] = useState( false );
	const [ seed, setSeed ] = useState< string | undefined >();
	// A change proposed rather than made: the words it is about, and
	// the ones being offered in their place.
	const [ suggesting, setSuggesting ] = useState< {
		block: string;
		was: string;
	} | null >( null );
	const [ proposed, setProposed ] = useState( '' );
	const [ why, setWhy ] = useState( '' );
	const [ syncedAt, setSyncedAt ] = useState< number | null >( null );
	const [ asking, setAsking ] = useState< ProFeature | null >( null );
	const [ title, setTitle ] = useState< string | null >( null );
	const [ description, setDescription ] = useState< string | null >( null );
	// A Markdown file read and waiting, while the writer is asked whether it
	// may replace what is already in the doc.
	const [ importing, setImporting ] = useState< {
		title: string;
		doc: DocNode;
	} | null >( null );
	const save = useAutosave( uid, page.data?.doc.etag );
	const refreshPage = useCallback(
		() =>
			queries.invalidateQueries( { queryKey: [ 'docs', 'page', uid ] } ),
		[ queries, uid ]
	);
	const refreshAll = () =>
		queries.invalidateQueries( { queryKey: [ 'docs' ] } );

	// A link to a block (?block=…) scrolls to it once the doc is on screen,
	// in the editor or the reader alike.
	const { block: linked } = useSearch( { strict: false } ) as {
		block?: string;
	};
	// Where an AI draft goes back to: the selection it was made from.
	const aiRange = useRef< {
		from: number;
		to: number;
		after: number;
	} | null >( null );
	const onReady = useCallback( ( ready: EditorApi ) => {
		editorApi.current = ready;
	}, [] );
	const shown = !! page.data;
	useEffect( () => {
		const id = String( linked ?? '' );
		if ( ! shown || ! /^[A-Za-z0-9_-]{1,40}$/.test( id ) ) {
			return;
		}
		let tries = 0;
		const timer = window.setInterval( () => {
			const target = document.getElementById( id );
			if ( target || ++tries > 20 ) {
				window.clearInterval( timer );
			}
			if ( target ) {
				target.scrollIntoView( { block: 'center' } );
				target.setAttribute( 'data-block-target', '' );
				window.setTimeout(
					() => target.removeAttribute( 'data-block-target' ),
					2500
				);
			}
		}, 150 );
		return () => window.clearInterval( timer );
	}, [ linked, shown ] );

	// An add-on's items in the doc's menu (Cliezoo Pro's knowledge base):
	// read before anything below can return, as every hook must be.
	const fills = useSlotFills( 'doc.menu-items' );

	// A failed refresh in the background keeps the doc on screen, and the
	// writing in it; only a doc that never arrived shows the error.
	if ( page.isError && ! page.data ) {
		return (
			<div className="p-4">
				<ErrorState
					error={ page.error }
					onRetry={ () => page.refetch() }
				/>
			</div>
		);
	}
	if ( ! page.data ) {
		return (
			<div className="mx-auto max-w-3xl space-y-3 p-6">
				<Skeleton className="h-10 w-2/3" />
				<Skeleton className="h-64" />
			</div>
		);
	}

	const view: DocPage = page.data;
	const doc = view.doc;
	const editable = view.can_edit && staff;
	const pro = proFeaturesFor( 'doc.menu' );
	const Opened = fills.find( ( fill ) => `fill:${ fill.id }` === open )
		?.component as
		| ComponentType< {
				page: DocPage;
				onDone: ( done: DocPage ) => void;
				onClose: () => void;
		  } >
		| undefined;
	// Where a client goes back to: the knowledge base, where there is one.
	const hasKb = registry.routes.some( ( one ) => '/kb' === one.path );
	const clientHome = hasKb ? '/kb' : '/';
	const clientHomeLabel = hasKb
		? __( 'Knowledge base', 'cliezoo' )
		: __( 'Home', 'cliezoo' );

	const newPage = async ( at?: number ) => {
		try {
			const made = (
				await api.post< { uid: string; title: string } >( '/docs', {
					title: untitled(),
					parent: uid,
				} )
			).data;
			if ( typeof at === 'number' ) {
				editorApi.current?.insertAt( at, {
					type: 'paragraph',
					content: [
						{
							type: 'mention',
							attrs: {
								id: made.uid,
								label: made.title,
								kind: 'docs',
							},
						},
					],
				} );
			}
			await save.flush();
			refreshAll();
			navigate( { to: '/docs/$uid', params: { uid: made.uid } } );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const act = async ( action: string ) => {
		if ( action.startsWith( 'pro:' ) ) {
			setAsking(
				pro.find( ( one ) => one.id === action.slice( 4 ) ) ?? null
			);
			return;
		}
		switch ( action ) {
			case 'page':
				newPage();
				return;
			case 'duplicate':
				try {
					await save.flush();
					const copy = (
						await api.post< { uid: string } >(
							`/docs/${ uid }/duplicate`
						)
					).data;
					refreshAll();
					navigate( { to: '/docs/$uid', params: { uid: copy.uid } } );
				} catch ( error ) {
					toast.error( ( error as ApiError ).message );
				}
				return;
			case 'sop':
				save.change( { is_sop: ! doc.is_sop }, true );
				queries.setQueryData< DocPage >(
					[ 'docs', 'page', uid ],
					( now ) =>
						now && {
							...now,
							doc: { ...now.doc, is_sop: ! doc.is_sop },
						}
				);
				return;
			case 'export':
				download(
					`${ fileName( doc.title ) }.md`,
					toMarkdown(
						doc.title,
						editorApi.current?.getJSON() ?? doc.content
					),
					'text/markdown'
				);
				return;
			case 'pdf':
				downloadSent( `/docs/${ uid }/pdf` ).catch( ( error ) =>
					toast.error( ( error as ApiError ).message )
				);
				return;
			case 'import':
				markdownInput.current?.click();
				return;
			case 'print':
				window.print();
				return;
			case 'link':
				copyText( appHref( `/docs/${ uid }` ) );
				return;
			case 'archive':
			case 'unarchive':
				try {
					await save.flush();
					await api.post( `/docs/${ uid }/${ action }` );
					refreshAll();
					refreshPage();
					toast.success(
						'archive' === action
							? __(
									'Archived. It is out of the list; the Library’s archive brings it back.',
									'cliezoo'
								)
							: __( 'Brought back.', 'cliezoo' )
					);
				} catch ( error ) {
					toast.error( ( error as ApiError ).message );
				}
				return;
			case 'cover':
				coverInput.current?.click();
				return;
			case 'move':
				// What the dialog changes is saved on top of this writer's
				// latest, not beside it.
				await save.flush();
				setOpen( action );
				return;
			default:
				if ( action.startsWith( 'fill:' ) ) {
					// An add-on's dialog changes the doc too: the same.
					await save.flush();
				}
				setOpen( action );
		}
	};

	/**
	 * The address of one block of this doc.
	 *
	 * @param id The block.
	 */
	const blockLink = ( id: string ) =>
		appHref( `/docs/${ uid }?block=${ encodeURIComponent( id ) }` );

	const mentions = {
		find: async ( query: string ): Promise< SuggestItem[] > => {
			const q = query.trim().toLowerCase();
			const docs = ( tree.data?.docs ?? [] )
				.filter(
					( one ) =>
						one.uid !== uid &&
						( ! q || one.title.toLowerCase().includes( q ) )
				)
				.slice( 0, 5 )
				.map( ( one ) => ( {
					id: `docs:${ one.uid }`,
					label: one.title || untitled(),
					group: __( 'Docs', 'cliezoo' ),
				} ) );
			let people: SuggestItem[] = [];
			try {
				people = (
					await api.get< Array< { uid: string; name: string } > >(
						'/members',
						{
							q: query,
							limit: 6,
							fields: 'uid,name',
							filter: JSON.stringify( {
								field: 'kind',
								op: 'eq',
								value: 'staff',
							} ),
						}
					)
				).data.map( ( one ) => ( {
					id: `members:${ one.uid }`,
					label: one.name,
					group: __( 'People', 'cliezoo' ),
				} ) );
			} catch {
				// Nobody to offer: the docs are still there.
			}
			return [ ...people, ...docs ];
		},
		path: ( kind: string, id: string ) => appHref( recordPath( kind, id ) ),
	};

	/**
	 * The writer's own version, handed back as a file before either way out
	 * of a conflict is taken: one of the two versions is always the one that
	 * goes, and this is the only copy of theirs that exists.
	 */
	const keepACopy = () => {
		const mine = title ?? doc.title;
		download(
			sprintf(
				/* translators: %s: the doc's name. */
				__( '%s (my version).md', 'cliezoo' ),
				fileName( mine )
			),
			toMarkdown( mine, editorApi.current?.getJSON() ?? doc.content ),
			'text/markdown'
		);
		toast.success(
			__( 'Your version has been downloaded as Markdown.', 'cliezoo' )
		);
	};

	/**
	 * The other person's version, put on screen in place of this one. The
	 * page is not reloaded: a reload would ask the browser's own "Leave
	 * site?" over a button that promised a version.
	 */
	const loadTheirs = async () => {
		const fresh = await page.refetch();
		if ( ! fresh.data ) {
			toast.error(
				( fresh.error as ApiError | null )?.message ??
					__( 'The latest version could not be loaded.', 'cliezoo' )
			);
			return;
		}
		setTitle( null );
		setDescription( null );
		editorApi.current?.setContent(
			fresh.data.doc.content ?? {
				type: 'doc',
				content: [ { type: 'paragraph' } ],
			}
		);
		save.discard( fresh.data.doc.etag );
		toast.success( __( 'Their version is on screen now.', 'cliezoo' ) );
	};

	/**
	 * Makes a suggested edit.
	 *
	 * Anything typed and not yet sent goes first, so the change is made
	 * to the doc as it reads rather than as it read a moment ago. What
	 * comes back then goes into the open editor and its version is
	 * adopted: without that, the next autosave would quietly write the
	 * old sentence back over the new one.
	 *
	 * @param comment The suggestion.
	 * @param after   Asks the rail for the comments again.
	 */
	const acceptSuggestion = async ( comment: string, after: () => void ) => {
		await save.flush();
		const made = (
			await api.post< DocRow >(
				`/docs/${ uid }/suggestions/${ comment }/accept`
			)
		).data;
		editorApi.current?.setContent(
			made.content ?? {
				type: 'doc',
				content: [ { type: 'paragraph' } ],
			}
		);
		save.adopt( made.etag );
		after();
		refreshPage();
	};

	/**
	 * Takes a copy of the doc an add-on changed on the server (Pro's
	 * restored version) into the open editor, and adopts its version, as
	 * an accepted suggestion is.
	 *
	 * @param made The doc as the server now has it.
	 */
	const adopt = ( made: DocRow ) => {
		setTitle( null );
		editorApi.current?.setContent(
			made.content ?? {
				type: 'doc',
				content: [ { type: 'paragraph' } ],
			}
		);
		save.adopt( made.etag );
		refreshPage();
	};

	/**
	 * Puts an imported Markdown file in place of the doc's body.
	 *
	 * @param file       What was read from it.
	 * @param file.title The heading it opened with, if it had one.
	 * @param file.doc   Its blocks.
	 */
	const putImport = ( file: { title: string; doc: DocNode } ) => {
		const editor = editorApi.current;
		if ( ! editor ) {
			toast.error(
				__(
					'The doc is not open yet. Try the import again in a moment.',
					'cliezoo'
				)
			);
			return;
		}
		editor.setContent( file.doc );
		if ( file.title && ( ! doc.title || untitled() === doc.title ) ) {
			setTitle( file.title );
			save.change( { title: file.title } );
		}
		toast.success( __( 'Imported.', 'cliezoo' ) );
	};

	const uploadCover = async ( file: File ) => {
		try {
			const done = await uploadTo( 'docs', uid, file );
			save.change( { cover_file: done.uid }, true );
			await save.flush();
			refreshPage();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};
	const cover = doc.cover_file ? view.media[ doc.cover_file.uid ] : null;

	return (
		<div className="flex min-h-full">
			<article className="cz-print min-w-0 flex-1">
				{ cover && (
					<div className="h-40 w-full overflow-hidden bg-sunken sm:h-52">
						<img
							src={ cover.url }
							alt=""
							className="size-full object-cover"
						/>
					</div>
				) }
				<div className="mx-auto max-w-3xl px-4 pb-16 pt-6 sm:ps-16 sm:pe-6">
					{ /* Where it sits, and what can be done with it. */ }
					<div className="cz-no-print mb-4 flex flex-wrap items-center gap-2">
						<nav
							aria-label={ __( 'Breadcrumb', 'cliezoo' ) }
							className="min-w-0 flex-1 truncate text-xs text-muted"
						>
							<Link
								to={ staff ? '/docs' : clientHome }
								className="hover:text-fg"
							>
								{ staff
									? __( 'Docs', 'cliezoo' )
									: clientHomeLabel }
							</Link>
							{ view.path.map( ( one ) => (
								<span key={ one.uid }>
									{ ' / ' }
									<Link
										to="/docs/$uid"
										params={ { uid: one.uid } }
										className="hover:text-fg"
									>
										{ one.title || untitled() }
									</Link>
								</span>
							) ) }
						</nav>
						{ editable && (
							<span
								className={ cx(
									'text-xs',
									'failed' === save.state ||
										'conflict' === save.state
										? 'text-danger'
										: 'text-subtle'
								) }
								aria-live="polite"
							>
								{ save.label }
							</span>
						) }
						{ editable && (
							<AiMenu
								place="docs"
								record={ { type: 'docs', uid: doc.uid } }
								extras={ [ 'summarise' ] }
								selectionOnly
								source={ () => {
									const now = editorApi.current?.selection();
									// Kept, so the draft goes back where it
									// came from even if the cursor moves.
									aiRange.current = now
										? {
												from: now.from,
												to: now.to,
												after: now.after,
											}
										: null;
									return now && now.from !== now.to
										? { text: now.text, selected: true }
										: { text: '', selected: false };
								} }
								apply={ ( written, how ) => {
									const editor = editorApi.current;
									const at =
										aiRange.current ?? editor?.selection();
									if ( ! editor || ! at ) {
										return false;
									}
									const { title: heading, doc: parsed } =
										fromMarkdown( written );
									// A draft opening with a heading keeps it:
									// here it is not the doc's title.
									const blocks = [
										...( heading
											? [
													{
														type: 'heading',
														attrs: { level: 2 },
														content: [
															{
																type: 'text',
																text: heading,
															},
														],
													},
												]
											: [] ),
										...( ( parsed.content ??
											[] ) as JSONContent[] ),
									] as JSONContent[];
									if ( ! blocks.length ) {
										return false;
									}
									// The doc as it stands, so Undo puts back
									// exactly what the draft went over.
									const before = editor.getJSON();
									// One paragraph goes in as text, so a phrase
									// rewritten stays inside its sentence.
									const inline =
										1 === blocks.length &&
										'paragraph' === blocks[ 0 ].type
											? ( blocks[ 0 ].content ?? [] )
											: null;
									if (
										'replace' === how &&
										at.from !== at.to
									) {
										editor.replace(
											at.from,
											at.to,
											inline ?? blocks
										);
									} else {
										editor.insertAt( at.after, blocks );
									}
									return () => editor.setContent( before );
								} }
							/>
						) }
						<Slot
							name="doc.toolbar"
							variant="chip"
							props={ {
								doc: uid,
								title: doc.title,
								editable,
								// Anything typed goes first, so an add-on
								// works on the doc as it reads.
								flush: () => save.flush(),
								adopt,
								put: putImport,
								// For co-editing: the open editor, and leaving
								// the body's saving to the add-on.
								editor: () => editorApi.current,
								hold: ( on: boolean ) => save.hold( on ),
								adoptVersion: ( etag: string ) =>
									save.adopt( etag ),
							} }
						/>
						{ staff && (
							<IconButton
								label={ __( 'Comments', 'cliezoo' ) }
								icon={
									<MessageSquare
										size={ 16 }
										aria-hidden="true"
									/>
								}
								variant={ comments ? 'secondary' : 'ghost' }
								onPress={ () => {
									setSeed( undefined );
									setComments( ! comments );
								} }
							/>
						) }
						<WatchButton
							type="docs"
							uid={ uid }
							label={ doc.title || untitled() }
						/>
						{ staff && (
							<FavouriteButton
								type="docs"
								uid={ uid }
								label={ doc.title || untitled() }
							/>
						) }
						{ editable && (
							<Button
								size="sm"
								icon={
									<Share2 size={ 14 } aria-hidden="true" />
								}
								onPress={ () => setOpen( 'share' ) }
							>
								{ __( 'Share', 'cliezoo' ) }
							</Button>
						) }
						<MenuTrigger>
							<IconButton
								label={ __( 'More', 'cliezoo' ) }
								icon={
									<MoreHorizontal
										size={ 16 }
										aria-hidden="true"
									/>
								}
							/>
							<Menu onAction={ ( key ) => act( String( key ) ) }>
								{ editable ? (
									<MenuSection id="make">
										<MenuItem
											id="page"
											icon={
												<FilePlus2
													size={ 16 }
													aria-hidden="true"
												/>
											}
										>
											{ __(
												'New page inside',
												'cliezoo'
											) }
										</MenuItem>
										<MenuItem
											id="duplicate"
											icon={
												<Copy
													size={ 16 }
													aria-hidden="true"
												/>
											}
										>
											{ __( 'Duplicate', 'cliezoo' ) }
										</MenuItem>
										<MenuItem
											id="move"
											icon={
												<FolderInput
													size={ 16 }
													aria-hidden="true"
												/>
											}
										>
											{ __( 'Move to…', 'cliezoo' ) }
										</MenuItem>
										<MenuItem
											id="template"
											icon={
												<LayoutTemplate
													size={ 16 }
													aria-hidden="true"
												/>
											}
										>
											{ __(
												'Save as template',
												'cliezoo'
											) }
										</MenuItem>
										<MenuItem
											id="sop"
											icon={
												<ClipboardCheck
													size={ 16 }
													aria-hidden="true"
												/>
											}
										>
											{ doc.is_sop
												? __(
														'Not a standard procedure',
														'cliezoo'
													)
												: __(
														'Mark as standard procedure',
														'cliezoo'
													) }
										</MenuItem>
										{ fills.map( ( fill ) => (
											<MenuItem
												key={ fill.id }
												id={ `fill:${ fill.id }` }
												icon={ fill.icon }
											>
												{ fill.describe?.( {
													page: view,
												} ) ?? fill.label }
											</MenuItem>
										) ) }
										<MenuItem
											id="tags"
											icon={
												<Tags
													size={ 16 }
													aria-hidden="true"
												/>
											}
										>
											{ __( 'Tags', 'cliezoo' ) }
										</MenuItem>
										<MenuItem
											id="icon"
											icon={
												<SmilePlus
													size={ 16 }
													aria-hidden="true"
												/>
											}
										>
											{ __( 'Icon', 'cliezoo' ) }
										</MenuItem>
										<MenuItem
											id="cover"
											icon={
												<ImagePlus
													size={ 16 }
													aria-hidden="true"
												/>
											}
										>
											{ cover
												? __(
														'Change cover',
														'cliezoo'
													)
												: __( 'Add cover', 'cliezoo' ) }
										</MenuItem>
									</MenuSection>
								) : null }
								<MenuSection id="out">
									<MenuItem
										id="print"
										icon={
											<Printer
												size={ 16 }
												aria-hidden="true"
											/>
										}
										description={ __(
											'Choose "Save as PDF" to keep a copy',
											'cliezoo'
										) }
									>
										{ __(
											'Print or save as PDF',
											'cliezoo'
										) }
									</MenuItem>
									<MenuItem
										id="link"
										icon={
											<Link2
												size={ 16 }
												aria-hidden="true"
											/>
										}
									>
										{ __( 'Copy link', 'cliezoo' ) }
									</MenuItem>
									<MenuItem
										id="export"
										icon={
											<Download
												size={ 16 }
												aria-hidden="true"
											/>
										}
									>
										{ __(
											'Export as Markdown',
											'cliezoo'
										) }
									</MenuItem>
									<MenuItem
										id="pdf"
										icon={
											<Download
												size={ 16 }
												aria-hidden="true"
											/>
										}
									>
										{ __( 'Export as PDF', 'cliezoo' ) }
									</MenuItem>
									{ editable && (
										<MenuItem
											id="import"
											icon={
												<Upload
													size={ 16 }
													aria-hidden="true"
												/>
											}
										>
											{ __(
												'Import Markdown',
												'cliezoo'
											) }
										</MenuItem>
									) }
									{ staff &&
										pro.map( ( feature ) => (
											<MenuItem
												key={ feature.id }
												id={ `pro:${ feature.id }` }
											>
												{ feature.label }
												<ProChip />
											</MenuItem>
										) ) }
								</MenuSection>
								{ editable ? (
									<MenuSection id="remove">
										<MenuItem
											id={
												doc.archived_at
													? 'unarchive'
													: 'archive'
											}
											icon={
												doc.archived_at ? (
													<ArchiveRestore
														size={ 16 }
														aria-hidden="true"
													/>
												) : (
													<Archive
														size={ 16 }
														aria-hidden="true"
													/>
												)
											}
										>
											{ doc.archived_at
												? __( 'Bring back', 'cliezoo' )
												: __( 'Archive', 'cliezoo' ) }
										</MenuItem>
										<MenuItem
											id="delete"
											danger
											icon={
												<Trash2
													size={ 16 }
													aria-hidden="true"
												/>
											}
										>
											{ __( 'Move to trash', 'cliezoo' ) }
										</MenuItem>
									</MenuSection>
								) : null }
							</Menu>
						</MenuTrigger>
					</div>

					{ 'conflict' === save.state && (
						<div className="cz-no-print mb-4">
							<Alert tone="warning">
								<p>{ save.error }</p>
								<p className="mt-1">
									{ __(
										'What you have written is still on screen and is not saved. Take a copy of it first: whichever of the other two buttons you choose, one of the versions goes.',
										'cliezoo'
									) }
								</p>
								<div className="mt-2 flex flex-wrap gap-2">
									<Button
										size="sm"
										variant="primary"
										icon={
											<Download
												size={ 14 }
												aria-hidden="true"
											/>
										}
										onPress={ keepACopy }
									>
										{ __(
											'Save a copy of mine',
											'cliezoo'
										) }
									</Button>
									<Button
										size="sm"
										onPress={ () => loadTheirs() }
									>
										{ __(
											'Load theirs and drop mine',
											'cliezoo'
										) }
									</Button>
									<Button
										size="sm"
										variant="ghost"
										onPress={ () => save.overwrite() }
									>
										{ __(
											'Save mine over theirs',
											'cliezoo'
										) }
									</Button>
								</div>
							</Alert>
						</div>
					) }
					{ 'failed' === save.state && (
						<div className="cz-no-print mb-4">
							<Alert tone="error">
								<p>{ save.error }</p>
								<Button
									size="sm"
									className="mt-2"
									onPress={ () => save.flush() }
								>
									{ __( 'Try again', 'cliezoo' ) }
								</Button>
							</Alert>
						</div>
					) }

					{ /* Name, icon and what it is. */ }
					<header className="mb-6 space-y-2">
						{ doc.icon && (
							<button
								type="button"
								className="text-5xl leading-none disabled:cursor-default"
								disabled={ ! editable }
								aria-label={ __( 'Change icon', 'cliezoo' ) }
								onClick={ () => setOpen( 'icon' ) }
							>
								{ doc.icon }
							</button>
						) }
						{ editable ? (
							<textarea
								className="block w-full resize-none bg-transparent text-3xl font-bold leading-tight tracking-tight text-fg outline-none placeholder:text-subtle"
								rows={ 1 }
								value={ title ?? doc.title }
								placeholder={ untitled() }
								aria-label={ __( 'Title', 'cliezoo' ) }
								onChange={ ( event ) => {
									const value = event.target.value.replace(
										/\n/g,
										' '
									);
									setTitle( value );
									save.change( {
										title: value || untitled(),
									} );
								} }
								onBlur={ () => refreshAll() }
								onKeyDown={ ( event ) => {
									if ( 'Enter' === event.key ) {
										event.preventDefault();
										editorApi.current?.focus();
									}
								} }
								ref={ ( el ) => {
									if ( el ) {
										el.style.height = 'auto';
										el.style.height = `${ el.scrollHeight }px`;
									}
								} }
							/>
						) : (
							<h1 className="text-3xl font-bold leading-tight tracking-tight text-fg">
								{ doc.title || untitled() }
							</h1>
						) }
						{ editable ? (
							<textarea
								className="block w-full resize-none bg-transparent text-base text-muted outline-none placeholder:text-subtle"
								rows={ 1 }
								value={ description ?? doc.description ?? '' }
								placeholder={ __(
									'Add a description',
									'cliezoo'
								) }
								aria-label={ __( 'Description', 'cliezoo' ) }
								onChange={ ( event ) => {
									setDescription( event.target.value );
									save.change( {
										description: event.target.value,
									} );
								} }
								ref={ ( el ) => {
									if ( el ) {
										el.style.height = 'auto';
										el.style.height = `${ el.scrollHeight }px`;
									}
								} }
							/>
						) : (
							!! doc.description && (
								<p className="text-base text-muted">
									{ doc.description }
								</p>
							)
						) }
						<div className="cz-no-print flex flex-wrap items-center gap-2 text-xs text-muted">
							{ ( doc.tags ?? [] ).map( ( one ) => (
								<Badge key={ one } tone="neutral">
									{ one }
								</Badge>
							) ) }
							{ doc.is_sop && (
								<Badge tone="accent">
									{ __( 'Standard procedure', 'cliezoo' ) }
								</Badge>
							) }
							{ /* What an add-on says about it (in the knowledge base). */ }
							<Slot
								name="doc.badges"
								badge={ false }
								props={ { doc, staff } }
							/>
							{ staff &&
								(
									[
										[ 'clients', doc.client ],
										[ 'projects', doc.project ],
										[ 'tasks', doc.task ],
									] as const
								 ).map(
									( [ kind, ref ] ) =>
										ref && (
											<a
												key={ kind }
												href={ mentions.path(
													kind,
													ref.uid
												) }
												className="rounded-md bg-sunken px-1.5 py-0.5 hover:text-fg"
											>
												{ ref.label }
											</a>
										)
								) }
							{ doc.updated_at && (
								<span>
									{ sprintf(
										/* translators: %s: when, e.g. "2 hours ago". */
										__( 'Updated %s', 'cliezoo' ),
										formatRelative( doc.updated_at )
									) }
								</span>
							) }
							{ /* A line of text is not a target: WCAG 2.5.8 asks
							     for 24px and this was sixteen, sitting close
							     enough to the description above to be tapped
							     by mistake. It gets the height and the room
							     rather than borrowing either back. */ }
							{ editable && ! doc.icon && (
								<button
									type="button"
									className="my-1 inline-flex min-h-6 items-center rounded px-1 hover:bg-sunken hover:text-fg"
									onClick={ () => setOpen( 'icon' ) }
								>
									{ __( 'Add icon', 'cliezoo' ) }
								</button>
							) }
						</div>
					</header>

					{ /* Links to people and docs open in the app, not with a new page load. */ }
					{ /* eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions -- The links inside handle the keyboard themselves. */ }
					<div
						onClick={ ( event ) => {
							const link = (
								event.target as HTMLElement
							 ).closest( 'a[data-mention]' );
							if (
								! link ||
								event.metaKey ||
								event.ctrlKey ||
								event.shiftKey
							) {
								return;
							}
							const path = recordPath(
								link.getAttribute( 'data-kind' ) ?? '',
								link.getAttribute( 'data-id' ) ?? ''
							);
							if ( path ) {
								event.preventDefault();
								navigate( { to: path } );
							}
						} }
					>
						{ editable ? (
							<Suspense
								fallback={
									<div className="space-y-2">
										<Skeleton className="h-5" />
										<Skeleton className="h-5 w-5/6" />
										<Skeleton className="h-5 w-2/3" />
									</div>
								}
							>
								<DocEditor
									uid={ uid }
									content={ doc.content }
									editable={ editable }
									media={ view.media }
									synced={ view.synced }
									refresh={ refreshPage }
									onChange={ ( content: DocNode ) =>
										save.change( { content } )
									}
									mentions={ mentions }
									onReady={ onReady }
									actions={ {
										addSynced: ( at: number ) =>
											setSyncedAt( at ),
										addPage: ( at: number ) =>
											newPage( at ),
										linkTo: blockLink,
										suggest: (
											id: string,
											was: string
										) => {
											setSuggesting( {
												block: id,
												was,
											} );
											setProposed( was );
											setWhy( '' );
										},
										comment: ( id: string ) => {
											const snippet = blockSnippet( id );
											setSeed(
												`[${ snippet || __( 'this part', 'cliezoo' ) }](${ blockLink( id ) })`
											);
											setComments( true );
										},
									} }
								/>
							</Suspense>
						) : (
							<DocView
								doc={ doc.content }
								context={ {
									media: view.media,
									synced: view.synced,
									path: mentions.path,
								} }
							/>
						) }
					</div>

					{ !! view.pages.length && (
						<section className="cz-no-print mt-10">
							<h2 className="mb-2 text-xs font-semibold uppercase tracking-wide text-muted">
								{ __( 'Pages inside', 'cliezoo' ) }
							</h2>
							<ul className="divide-y divide-line rounded-lg border border-line">
								{ view.pages.map( ( one ) => (
									<li key={ one.uid }>
										<Link
											to="/docs/$uid"
											params={ { uid: one.uid } }
											className="flex items-center gap-2 px-3 py-2 text-sm text-fg hover:bg-sunken"
										>
											<span aria-hidden="true">
												{ one.icon || '📄' }
											</span>
											{ one.title || untitled() }
										</Link>
									</li>
								) ) }
							</ul>
						</section>
					) }

					{ /* What an add-on puts under it ("Was this helpful?"). */ }
					<Slot
						name="doc.footer"
						badge={ false }
						props={ { doc, staff } }
					/>
				</div>
			</article>

			{ staff && comments && (
				<aside
					className="cz-no-print w-full max-w-sm shrink-0 border-s border-line bg-bg p-4 max-lg:fixed max-lg:inset-y-0 max-lg:end-0 max-lg:z-30 max-lg:shadow-lg"
					aria-label={ __( 'Comments', 'cliezoo' ) }
				>
					<div className="mb-2 flex justify-end">
						<Button
							size="sm"
							variant="ghost"
							onPress={ () => setComments( false ) }
						>
							{ __( 'Close', 'cliezoo' ) }
						</Button>
					</div>
					<CommentsPanel
						type="docs"
						uid={ uid }
						seed={ seed }
						below={ ( one, refreshComments ) => (
							<Suggestion
								comment={ one }
								onAccept={ () =>
									acceptSuggestion( one.uid, refreshComments )
								}
							/>
						) }
						heading={ __( 'Comments', 'cliezoo' ) }
						empty={ __(
							'No comments yet. Only your team sees them.',
							'cliezoo'
						) }
					/>
				</aside>
			) }

			<Dialog
				isOpen={ !! suggesting }
				onOpenChange={ ( showing ) =>
					! showing && setSuggesting( null )
				}
				title={ __( 'Suggest an edit', 'cliezoo' ) }
				description={ __(
					'A change proposed rather than made. Whoever looks after the doc decides.',
					'cliezoo'
				) }
				footer={ ( close ) => (
					<>
						<Button variant="ghost" onPress={ close }>
							{ __( 'Cancel', 'cliezoo' ) }
						</Button>
						<Button
							variant="primary"
							isDisabled={
								proposed === ( suggesting?.was ?? '' ) ||
								'' === proposed.trim()
							}
							onPress={ async () => {
								if ( ! suggesting ) {
									return;
								}
								try {
									await api.post( '/comments', {
										object_type: 'docs',
										object: uid,
										body:
											why.trim() ||
											sprintf(
												/* translators: %s: the words being proposed. */
												__(
													'Suggested instead: %s',
													'cliezoo'
												),
												proposed
											),
										internal: true,
										anchor: {
											kind: 'suggestion',
											block: suggesting.block,
											was: suggesting.was,
											now: proposed,
										},
									} );
									queries.invalidateQueries( {
										queryKey: [ 'comments', 'docs', uid ],
									} );
									setComments( true );
									setSuggesting( null );
									toast.success(
										__(
											'Your suggestion is on the doc.',
											'cliezoo'
										)
									);
								} catch ( error ) {
									toast.error(
										( error as ApiError ).message
									);
								}
							} }
						>
							{ __( 'Suggest it', 'cliezoo' ) }
						</Button>
					</>
				) }
			>
				<div className="space-y-3">
					<p className="rounded bg-sunken p-2 text-sm text-muted">
						{ suggesting?.was ?? '' }
					</p>
					<TextField
						label={ __( 'Instead, it should read', 'cliezoo' ) }
						value={ proposed }
						onChange={ setProposed }
						multiline
						rows={ 3 }
					/>
					<TextField
						label={ __( 'Why (optional)', 'cliezoo' ) }
						value={ why }
						onChange={ setWhy }
					/>
				</div>
			</Dialog>

			<input
				ref={ markdownInput }
				type="file"
				accept=".md,.markdown,text/markdown,text/plain"
				hidden
				onChange={ async ( event ) => {
					const file = event.target.files?.[ 0 ];
					event.target.value = '';
					if ( ! file ) {
						return;
					}
					const read = fromMarkdown( await file.text() );
					// An import replaces the whole body: a doc with anything
					// in it is not overwritten without being asked.
					if ( hasWriting( editorApi.current?.getJSON() ) ) {
						setImporting( read );
						return;
					}
					putImport( read );
				} }
			/>
			<input
				ref={ coverInput }
				type="file"
				accept="image/png,image/jpeg,image/gif,image/webp"
				hidden
				onChange={ ( event ) => {
					const file = event.target.files?.[ 0 ];
					event.target.value = '';
					if ( file ) {
						uploadCover( file );
					}
				} }
			/>

			{ 'share' === open && (
				<Suspense fallback={ null }>
					<ShareDialog
						type="docs"
						uid={ uid }
						isOpen
						onOpenChange={ () => setOpen( '' ) }
					/>
				</Suspense>
			) }
			{ 'move' === open && (
				<MoveDialog
					uid={ uid }
					parent={ doc.parent?.uid ?? null }
					isOpen
					onOpenChange={ () => setOpen( '' ) }
					onMoved={ ( moved ) => {
						save.adopt( moved.etag );
						refreshAll();
						toast.success( __( 'Moved.', 'cliezoo' ) );
					} }
				/>
			) }
			{ Opened && (
				<Suspense fallback={ null }>
					<Opened
						page={ view }
						onClose={ () => setOpen( '' ) }
						onDone={ ( done ) => {
							save.adopt( done.doc.etag );
							refreshAll();
						} }
					/>
				</Suspense>
			) }
			{ 'template' === open && (
				<TemplateDialog
					uid={ uid }
					title={ doc.title }
					isOpen
					onOpenChange={ () => setOpen( '' ) }
				/>
			) }
			{ 'tags' === open && (
				<TagsDialog
					isOpen
					tags={ doc.tags ?? [] }
					onOpenChange={ () => setOpen( '' ) }
					onSave={ ( tags ) => {
						save.change( { tags }, true );
						queries.setQueryData< DocPage >(
							[ 'docs', 'page', uid ],
							( now ) =>
								now && { ...now, doc: { ...now.doc, tags } }
						);
						refreshAll();
					} }
				/>
			) }
			{ 'icon' === open && (
				<IconDialog
					isOpen
					hasIcon={ !! doc.icon }
					onOpenChange={ () => setOpen( '' ) }
					onPick={ ( icon ) => {
						save.change( { icon }, true );
						queries.setQueryData< DocPage >(
							[ 'docs', 'page', uid ],
							( now ) =>
								now && { ...now, doc: { ...now.doc, icon } }
						);
					} }
				/>
			) }
			<SyncedDialog
				isOpen={ null !== syncedAt }
				onOpenChange={ ( isOpen ) => ! isOpen && setSyncedAt( null ) }
				onPick={ ( source, block ) => {
					editorApi.current?.insertAt( syncedAt ?? 0, {
						type: 'synced',
						attrs: { doc: source, block },
					} );
					setSyncedAt( null );
					// The page signs what the block shows once it is saved.
					save.flush().then( refreshPage );
				} }
			/>
			<ConfirmDialog
				isOpen={ null !== importing }
				onOpenChange={ () => setImporting( null ) }
				title={ __( 'Replace what is in this doc?', 'cliezoo' ) }
				description={ __(
					'Everything written here is replaced by the Markdown file. The pages inside this doc and its comments stay.',
					'cliezoo'
				) }
				confirmLabel={ __( 'Replace it', 'cliezoo' ) }
				onConfirm={ () => importing && putImport( importing ) }
			/>
			<ConfirmDialog
				isOpen={ 'delete' === open }
				onOpenChange={ () => setOpen( '' ) }
				title={ __( 'Move this doc to the trash?', 'cliezoo' ) }
				description={ __(
					'Its pages stay, one level up. It can be restored from the trash.',
					'cliezoo'
				) }
				confirmLabel={ __( 'Move to trash', 'cliezoo' ) }
				onConfirm={ async () => {
					try {
						await api.delete( `/docs/${ uid }` );
						refreshAll();
						navigate( { to: '/docs' } );
					} catch ( error ) {
						toast.error( ( error as ApiError ).message );
					}
				} }
			/>
			<Dialog
				isOpen={ null !== asking }
				onOpenChange={ ( isOpen ) => ! isOpen && setAsking( null ) }
				size="sm"
				title={ asking?.label ?? '' }
			>
				{ !! asking && <ProInfoBody feature={ asking } /> }
			</Dialog>
		</div>
	);
}
