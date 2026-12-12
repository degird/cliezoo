/**
 * A long text written with formatting: bold, italic, lists, quotes, code,
 * links and emoji, in the same markdown the composer writes, with a preview
 * that shows it as it will read.
 *
 * What is typed is markdown; what is kept is the HTML the composer keeps
 * (`toHtml`), so it is sanitised like every message and reads the same
 * wherever it is shown. Older plain or HTML text opens as markdown.
 */
import { useEffect, useId, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { api, useQuery } from '@cliezoo/data';
import {
	Bold,
	Code,
	Eye,
	Heading2,
	ListIndentDecrease,
	ListIndentIncrease,
	Italic,
	Redo2,
	Undo2,
	Link2,
	List,
	ListOrdered,
	Pencil,
	Quote,
	Smile,
	Strikethrough,
	Underline,
	Image as ImageIcon,
} from 'lucide-react';
import { IconButton, Popover, Toolbar, cx, toast } from '@cliezoo/ui';
import { applyFormat, fromHtml, toHtml, mentionAt } from '../composer/markdown';
import { MessageBody } from '../composer/MessageBody';
import { EmojiPanel } from '../composer/ComposerTools';

type Format = Parameters< typeof applyFormat >[ 3 ];

/**
 * Puts a link around what is selected, or the address itself when nothing is.
 *
 * @param text  The text.
 * @param start Selection start.
 * @param end   Selection end.
 * @param url   The address.
 */
export function linkAt(
	text: string,
	start: number,
	end: number,
	url: string
): { text: string; start: number; end: number } {
	const chosen = text.slice( start, end ) || url;
	const made = `[${ chosen }](${ url })`;
	return {
		text: text.slice( 0, start ) + made + text.slice( end ),
		start: start + 1,
		end: start + 1 + chosen.length,
	};
}

/**
 * Moves the lines a selection touches in by two spaces, or out by up to
 * two (C-0327): nesting a list item under the one above.
 *
 * @param text  The text.
 * @param start Selection start.
 * @param end   Selection end.
 * @param by    1 in, -1 out.
 */
export function indentAt(
	text: string,
	start: number,
	end: number,
	by: 1 | -1
): { text: string; start: number; end: number } {
	const from = text.lastIndexOf( '\n', start - 1 ) + 1;
	const lines = text.slice( from, end ).split( '\n' );
	const moved = lines.map( ( line ) =>
		1 === by ? '  ' + line : line.replace( /^ {1,2}/, '' )
	);
	const block = moved.join( '\n' );
	const first = moved[ 0 ].length - lines[ 0 ].length;
	return {
		text: text.slice( 0, from ) + block + text.slice( end ),
		start: Math.max( from, start + first ),
		end: from + block.length,
	};
}

/** Somebody who can be @mentioned. */
interface Person {
	uid: string;
	name: string;
}

/**
 * The people an @-word could be, looked up as it is typed. A component of
 * its own so the lookup exists only while somebody is naming someone.
 *
 * @param root0          Props.
 * @param root0.query    What has been typed after the @.
 * @param root0.id       The list's id, for the box's aria attributes.
 * @param root0.pick     Which one is picked.
 * @param root0.onFound  Told who was found.
 * @param root0.onChoose Told who was chosen.
 */
function MentionList( {
	query,
	id,
	pick,
	onFound,
	onChoose,
}: {
	query: string;
	id: string;
	pick: number;
	onFound: ( people: Person[] ) => void;
	onChoose: ( person: Person ) => void;
} ) {
	const people = useQuery( {
		queryKey: [ 'members', 'mention', query ],
		staleTime: 30_000,
		queryFn: async () =>
			(
				await api.get< Person[] >( '/members', {
					q: query,
					limit: 8,
					fields: 'uid,name',
				} )
			).data,
	} );
	const found = people.data;
	useEffect( () => {
		onFound( found ?? [] );
	}, [ found, onFound ] );
	if ( ! found?.length ) {
		return null;
	}
	return (
		<ul
			id={ id }
			role="listbox"
			aria-label={ __( 'People to mention', 'cliezoo' ) }
			className="w-64 overflow-hidden rounded-lg border border-line bg-raised py-1 shadow-lg"
		>
			{ found.map( ( person, i ) => (
				// The box keeps the keyboard; a pointer picks with a
				// mousedown that leaves the caret where it was.
				// eslint-disable-next-line jsx-a11y/click-events-have-key-events
				<li
					key={ person.uid }
					id={ `${ id }-${ i }` }
					role="option"
					aria-selected={ i === pick }
					className={ cx(
						'cursor-default px-3 py-1.5 text-sm',
						i === pick ? 'bg-accent-subtle text-fg' : 'text-muted'
					) }
					onMouseDown={ ( event ) => {
						event.preventDefault();
						onChoose( person );
					} }
					onClick={ () => onChoose( person ) }
				>
					{ person.name }
				</li>
			) ) }
		</ul>
	);
}

export function MarkdownField( {
	label,
	value,
	onChange,
	description,
	errorMessage,
	isDisabled,
	mentions = false,
	pictures,
}: {
	label?: string;
	value: string;
	onChange: ( next: string ) => void;
	description?: string;
	errorMessage?: string;
	isDisabled?: boolean;
	/** Whether typing "@" offers people to name (C-0327). */
	mentions?: boolean;
	/**
	 * Pictures put on the record: the signed addresses it has, and how to
	 * put another one on it (C-0327). Without it there is no picture button.
	 */
	pictures?: {
		map: Record< string, string >;
		upload: ( file: File ) => Promise< { uid: string; name: string } >;
	};
} ) {
	const box = useRef< HTMLTextAreaElement >( null );
	const smile = useRef< HTMLButtonElement >( null );
	const picker = useRef< HTMLInputElement >( null );
	const [ uploading, setUploading ] = useState( false );
	const [ looking, setLooking ] = useState( false );
	const [ emoji, setEmoji ] = useState( false );
	const id = useId();
	const help = useId();
	const listId = useId();
	// The @-word being typed, and which suggestion is picked, as the
	// message composer does it.
	const [ mention, setMention ] = useState< {
		query: string;
		start: number;
	} | null >( null );
	const [ pick, setPick ] = useState( 0 );
	// Who the @-word could be, as the list below found them.
	const [ people, setPeople ] = useState< Person[] >( [] );
	const found = mention ? people : [];
	// The markdown being written, and the stored value it was last turned
	// into: a value that changes from outside (an AI draft, a reset) is
	// read again, one this field sent is not.
	const [ text, setText ] = useState( () => fromHtml( value ?? '' ) );
	const sent = useRef( value ?? '' );
	// The value last seen, kept in state rather than in the ref: a render
	// React throws away keeps a ref's change and loses the state's, and
	// that left a filled-in value (a saved email, an AI draft) showing as
	// an empty box.
	const [ seen, setSeen ] = useState( value ?? '' );
	if ( ( value ?? '' ) !== seen ) {
		setSeen( value ?? '' );
		if ( ( value ?? '' ) !== sent.current ) {
			setText( fromHtml( value ?? '' ) );
		}
	}
	// What it said before each change, and what an undo took away (C-0327):
	// kept here so the buttons work wherever the field is.
	const past = useRef< string[] >( [] );
	const future = useRef< string[] >( [] );
	const keep = ( next: string ) => {
		setText( next );
		const html = '' === next.trim() ? '' : toHtml( next );
		sent.current = html;
		onChange( html );
	};
	const undo = () => {
		const was = past.current.pop();
		if ( undefined === was ) {
			return;
		}
		future.current.push( text );
		keep( was );
	};
	const redo = () => {
		const next = future.current.pop();
		if ( undefined === next ) {
			return;
		}
		past.current.push( text );
		keep( next );
	};
	const write = ( next: string ) => {
		past.current = [ ...past.current.slice( -99 ), text ];
		future.current = [];
		setText( next );
		const html = '' === next.trim() ? '' : toHtml( next );
		sent.current = html;
		onChange( html );
	};

	const put = ( next: { text: string; start: number; end: number } ) => {
		write( next.text );
		window.requestAnimationFrame( () => {
			box.current?.focus();
			box.current?.setSelectionRange( next.start, next.end );
		} );
	};
	const format = ( what: Format ) => {
		const el = box.current;
		put(
			applyFormat(
				text,
				el?.selectionStart ?? text.length,
				el?.selectionEnd ?? text.length,
				what
			)
		);
	};
	const link = () => {
		// eslint-disable-next-line no-alert -- A one-line question needs no dialog.
		const url = window.prompt( __( 'Link to', 'cliezoo' ), 'https://' );
		if ( ! url || ! /^https?:\/\//i.test( url ) ) {
			return;
		}
		const el = box.current;
		put(
			linkAt(
				text,
				el?.selectionStart ?? text.length,
				el?.selectionEnd ?? text.length,
				url
			)
		);
	};
	const insert = ( char: string ) => {
		const el = box.current;
		const start = el?.selectionStart ?? text.length;
		const end = el?.selectionEnd ?? text.length;
		put( {
			text: text.slice( 0, start ) + char + text.slice( end ),
			start: start + char.length,
			end: start + char.length,
		} );
	};

	const choose = ( person: Person ) => {
		if ( ! mention ) {
			return;
		}
		const caret = box.current?.selectionStart ?? text.length;
		const tag = `@[${ person.name }](${ person.uid }) `;
		put( {
			text: text.slice( 0, mention.start ) + tag + text.slice( caret ),
			start: mention.start + tag.length,
			end: mention.start + tag.length,
		} );
		setMention( null );
	};

	const addPicture = async ( file: File | undefined ) => {
		if ( ! file || ! pictures ) {
			return;
		}
		setUploading( true );
		try {
			const made = await pictures.upload( file );
			insert(
				`![${ made.name.replace( /[\[\]]/g, '' ) }](file:${ made.uid })`
			);
		} catch ( error ) {
			toast.error( ( error as Error ).message );
		} finally {
			setUploading( false );
		}
	};

	const tools: Array< [ Format, string, JSX.Element ] > = [
		[ 'bold', __( 'Bold', 'cliezoo' ), <Bold key="b" size={ 15 } /> ],
		[ 'italic', __( 'Italic', 'cliezoo' ), <Italic key="i" size={ 15 } /> ],
		[
			'underline',
			__( 'Underline', 'cliezoo' ),
			<Underline key="u" size={ 15 } />,
		],
		[
			'strike',
			__( 'Strike through', 'cliezoo' ),
			<Strikethrough key="s" size={ 15 } />,
		],
		[ 'bullets', __( 'A list', 'cliezoo' ), <List key="l" size={ 15 } /> ],
		[
			'numbers',
			__( 'A numbered list', 'cliezoo' ),
			<ListOrdered key="n" size={ 15 } />,
		],
		[ 'quote', __( 'A quote', 'cliezoo' ), <Quote key="q" size={ 15 } /> ],
		[ 'code', __( 'Code', 'cliezoo' ), <Code key="c" size={ 15 } /> ],
		[
			'heading',
			__( 'A heading', 'cliezoo' ),
			<Heading2 key="h" size={ 15 } />,
		],
	];
	const indent = ( by: 1 | -1 ) => {
		const el = box.current;
		put(
			indentAt(
				text,
				el?.selectionStart ?? text.length,
				el?.selectionEnd ?? text.length,
				by
			)
		);
	};

	return (
		<div className="space-y-1.5">
			{ !! label && (
				<label
					id={ `${ id }-label` }
					htmlFor={ id }
					className="block text-sm font-medium text-fg"
				>
					{ label }
				</label>
			) }
			<div
				className={ cx(
					'rounded-md border bg-raised',
					errorMessage ? 'border-danger' : 'border-line'
				) }
			>
				{ /* Arrow keys walk it, as a toolbar's are meant to. */ }
				<Toolbar
					className="flex flex-wrap items-center gap-0.5 border-b border-line p-1"
					aria-label={ __( 'Formatting', 'cliezoo' ) }
				>
					{ tools.map( ( [ what, name, icon ] ) => (
						<IconButton
							key={ what }
							size="sm"
							variant="ghost"
							label={ name }
							icon={ icon }
							isDisabled={ isDisabled || looking }
							onPress={ () => format( what ) }
						/>
					) ) }
					<IconButton
						size="sm"
						variant="ghost"
						label={ __( 'Indent', 'cliezoo' ) }
						icon={ <ListIndentIncrease size={ 15 } /> }
						isDisabled={ isDisabled || looking }
						onPress={ () => indent( 1 ) }
					/>
					<IconButton
						size="sm"
						variant="ghost"
						label={ __( 'Outdent', 'cliezoo' ) }
						icon={ <ListIndentDecrease size={ 15 } /> }
						isDisabled={ isDisabled || looking }
						onPress={ () => indent( -1 ) }
					/>
					<IconButton
						size="sm"
						variant="ghost"
						label={ __( 'Undo', 'cliezoo' ) }
						icon={ <Undo2 size={ 15 } /> }
						isDisabled={ isDisabled || looking }
						onPress={ undo }
					/>
					<IconButton
						size="sm"
						variant="ghost"
						label={ __( 'Redo', 'cliezoo' ) }
						icon={ <Redo2 size={ 15 } /> }
						isDisabled={ isDisabled || looking }
						onPress={ redo }
					/>
					<IconButton
						size="sm"
						variant="ghost"
						label={ __( 'A link', 'cliezoo' ) }
						icon={ <Link2 size={ 15 } /> }
						isDisabled={ isDisabled || looking }
						onPress={ link }
					/>
					{ !! pictures && (
						<IconButton
							size="sm"
							variant="ghost"
							label={ __( 'A picture', 'cliezoo' ) }
							icon={ <ImageIcon size={ 15 } /> }
							isDisabled={ isDisabled || looking || uploading }
							onPress={ () => picker.current?.click() }
						/>
					) }
					<IconButton
						ref={ smile }
						size="sm"
						variant="ghost"
						label={ __( 'An emoji', 'cliezoo' ) }
						icon={ <Smile size={ 15 } /> }
						isDisabled={ isDisabled || looking }
						onPress={ () => setEmoji( true ) }
					/>
					<IconButton
						size="sm"
						variant={ looking ? 'secondary' : 'ghost' }
						className="ms-auto"
						aria-pressed={ looking }
						label={
							looking
								? __( 'Write', 'cliezoo' )
								: __( 'See how it reads', 'cliezoo' )
						}
						icon={
							looking ? (
								<Pencil size={ 15 } />
							) : (
								<Eye size={ 15 } />
							)
						}
						onPress={ () => setLooking( ! looking ) }
					/>
				</Toolbar>
				{ looking ? (
					<div
						className="min-h-24 p-3"
						role="region"
						aria-labelledby={ label ? `${ id }-label` : undefined }
					>
						<MessageBody
							body={ value || '' }
							pictures={ pictures?.map }
						/>
					</div>
				) : (
					<textarea
						ref={ box }
						id={ id }
						rows={ 6 }
						value={ text }
						disabled={ isDisabled }
						aria-describedby={
							errorMessage || description ? help : undefined
						}
						onChange={ ( event ) => {
							write( event.target.value );
							if ( mentions ) {
								setMention(
									mentionAt(
										event.target.value,
										event.target.selectionStart
									)
								);
								setPick( 0 );
							}
						} }
						aria-autocomplete={ mentions ? 'list' : undefined }
						aria-controls={ found.length ? listId : undefined }
						aria-activedescendant={
							found.length
								? `${ listId }-${ Math.min(
										pick,
										found.length - 1
									) }`
								: undefined
						}
						onKeyDown={ ( event ) => {
							if ( found.length ) {
								if (
									'ArrowDown' === event.key ||
									'ArrowUp' === event.key
								) {
									event.preventDefault();
									const step =
										'ArrowDown' === event.key ? 1 : -1;
									setPick(
										( n ) =>
											( n + step + found.length ) %
											found.length
									);
									return;
								}
								if (
									'Enter' === event.key ||
									'Tab' === event.key
								) {
									event.preventDefault();
									choose(
										found[
											Math.min( pick, found.length - 1 )
										] as Person
									);
									return;
								}
							}
							if ( 'Escape' === event.key && mention ) {
								event.preventDefault();
								setMention( null );
								return;
							}
							if (
								( event.metaKey || event.ctrlKey ) &&
								! event.shiftKey
							) {
								const key = event.key.toLowerCase();
								if ( 'b' === key || 'i' === key ) {
									event.preventDefault();
									format( 'b' === key ? 'bold' : 'italic' );
								}
							}
						} }
						aria-invalid={ !! errorMessage }
						className="block w-full resize-y bg-transparent p-3 text-sm text-fg outline-none"
					/>
				) }
			</div>
			{ mentions && mention && (
				<MentionList
					query={ mention.query }
					id={ listId }
					pick={ pick }
					onFound={ setPeople }
					onChoose={ choose }
				/>
			) }
			{ !! pictures && (
				<input
					ref={ picker }
					type="file"
					accept="image/*"
					className="hidden"
					aria-hidden="true"
					tabIndex={ -1 }
					onChange={ ( event ) => {
						addPicture( event.target.files?.[ 0 ] );
						event.target.value = '';
					} }
				/>
			) }
			<Popover
				triggerRef={ smile }
				isOpen={ emoji }
				onOpenChange={ setEmoji }
				placement="bottom start"
			>
				<EmojiPanel
					onPick={ ( char ) => {
						insert( char );
						setEmoji( false );
					} }
					onClose={ () => setEmoji( false ) }
				/>
			</Popover>
			{ !! errorMessage && (
				<p id={ help } className="text-xs text-danger">
					{ errorMessage }
				</p>
			) }
			{ ! errorMessage && !! description && (
				<p id={ help } className="text-xs text-muted">
					{ description }
				</p>
			) }
		</div>
	);
}
