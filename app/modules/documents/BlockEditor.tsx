/**
 * Writing a document: a column of blocks, each editable in place.
 *
 * Not a canvas. A canvas looks impressive in a demo and is unusable on a
 * laptop trackpad, unreachable by keyboard, and impossible to translate — and
 * the document it produces only renders correctly in the editor that made it.
 * A column of blocks can be reordered with two keys, read out in order by a
 * screen reader, and drawn identically by the page a client opens.
 *
 * Saving is explicit. A document is the thing a studio is most careful about
 * wording, and autosaving every keystroke into a record other people are
 * reading is how half a sentence ends up in front of a client.
 */
import {
	lazy,
	Suspense,
	useEffect,
	useRef,
	useState,
	type ReactNode,
} from 'react';
import { __, sprintf } from '@wordpress/i18n';
import {
	ArrowDown,
	ArrowUp,
	CalendarClock,
	Columns2,
	FileDown,
	Heading1,
	Image as ImageIcon,
	Link2,
	Minus,
	MessageSquareQuote,
	Milestone,
	PenLine,
	Plus,
	Redo2,
	PoundSterling,
	ScrollText,
	Scissors,
	Space,
	Table as TableIcon,
	Trash2,
	Type,
	Undo2,
	Users,
	Video,
	PanelTop,
	TextCursorInput,
} from 'lucide-react';
import {
	api,
	formatMoney,
	inputToMoney,
	moneyToInput,
	useQuery,
	type ApiError,
} from '@cliezoo/data';
import { Slot } from '../../packages/app/slot';
import { ContainerLook, StyleLook } from './BlockLook';
import type { JSONContent } from '@tiptap/core';
import {
	blockParts,
	pickedRows,
	type Look,
} from '../../packages/app/documents/Drawn';
import { AiForText } from '../../packages/app/ai/AiMenu';
import type { Picked } from '../../packages/app/pricing';
import {
	Button,
	Checkbox,
	IconButton,
	Menu,
	MenuItem,
	MenuTrigger,
	Select,
	Tab,
	TabList,
	TabPanel,
	Tabs,
	TextField,
	toast,
	useListFocus,
} from '@cliezoo/ui';

// The formatting editor is a word processor: loaded when a text block is
// on screen, in the editor chunk that shares the doc editor's libraries.
const RichTextField = lazy( () =>
	import( /* webpackChunkName: "text-editor" */ './RichTextField' ).then(
		( loaded ) => ( { default: loaded.RichTextField } )
	)
);

export type Block = Record< string, unknown > & { type: string };

/**
 * A block's own id, made once and kept with it, so a block is the same
 * block wherever it moves (Pro's co-editing merges by it).
 */
function newId(): string {
	return `b${ Math.random().toString( 36 ).slice( 2, 10 ) }${ Date.now().toString( 36 ).slice( -4 ) }`;
}

/**
 * The blocks, each with an id of its own: one missing or shared with an
 * earlier block is given a new one.
 *
 * @param list The blocks.
 */
export function withIds( list: Block[] ): Block[] {
	const seen = new Set< string >();
	let changed = false;
	const out = list.map( ( block ) => {
		const id = typeof block.id === 'string' ? block.id : '';
		if ( id && ! seen.has( id ) ) {
			seen.add( id );
			return block;
		}
		changed = true;
		const made = newId();
		seen.add( made );
		return { ...block, id: made };
	} );
	return changed ? out : list;
}

type Row = {
	title?: string;
	quantity?: number;
	rate?: number;
	optional?: boolean;
	chosen?: boolean;
	/** The catalogue item it was picked from. */
	product?: string;
};

/** What can be added, and what each one starts as. */
const KINDS = () => [
	{
		id: 'heading',
		label: __( 'A heading', 'cliezoo' ),
		icon: <Heading1 size={ 15 } aria-hidden="true" />,
		make: () => ( { type: 'heading', text: '' } ),
	},
	{
		id: 'text',
		label: __( 'Some words', 'cliezoo' ),
		icon: <Type size={ 15 } aria-hidden="true" />,
		make: () => ( { type: 'text', text: '' } ),
	},
	{
		id: 'field',
		label: __( 'A field to fill in', 'cliezoo' ),
		icon: <TextCursorInput size={ 15 } aria-hidden="true" />,
		make: () => ( {
			type: 'field',
			kind: 'text',
			label: '',
			role: 'client',
		} ),
	},
	{
		id: 'band',
		label: __( 'A highlighted band', 'cliezoo' ),
		icon: <PanelTop size={ 15 } aria-hidden="true" />,
		make: () => ( {
			type: 'band',
			timeframe: '',
			show: [ 'timeframe', 'delivery', 'total' ],
		} ),
	},
	{
		id: 'pricing',
		label: __( 'What it costs', 'cliezoo' ),
		icon: <PoundSterling size={ 15 } aria-hidden="true" />,
		make: () => ( {
			type: 'pricing',
			rows: [ { title: '', quantity: 1, rate: 0 } ],
		} ),
	},
	{
		id: 'terms',
		label: __( 'Terms', 'cliezoo' ),
		icon: <ScrollText size={ 15 } aria-hidden="true" />,
		make: () => ( { type: 'terms', title: '', text: '' } ),
	},
	{
		id: 'image',
		label: __( 'A picture', 'cliezoo' ),
		icon: <ImageIcon size={ 15 } aria-hidden="true" />,
		make: () => ( { type: 'image', url: '', caption: '' } ),
	},
	{
		id: 'divider',
		label: __( 'A line', 'cliezoo' ),
		icon: <Minus size={ 15 } aria-hidden="true" />,
		make: () => ( { type: 'divider' } ),
	},
	{
		id: 'spacer',
		label: __( 'Some room', 'cliezoo' ),
		icon: <Space size={ 15 } aria-hidden="true" />,
		make: () => ( { type: 'spacer' } ),
	},
	{
		id: 'page_break',
		label: __( 'A new page when printed', 'cliezoo' ),
		icon: <Scissors size={ 15 } aria-hidden="true" />,
		make: () => ( { type: 'page_break' } ),
	},
	{
		id: 'cover',
		label: __( 'A cover', 'cliezoo' ),
		icon: <Heading1 size={ 15 } aria-hidden="true" />,
		make: () => ( { type: 'cover', title: '', caption: '' } ),
	},
	{
		id: 'columns',
		label: __( 'Two columns', 'cliezoo' ),
		icon: <Columns2 size={ 15 } aria-hidden="true" />,
		make: () => ( {
			type: 'columns',
			columns: [
				{ title: '', text: '' },
				{ title: '', text: '' },
			],
		} ),
	},
	{
		id: 'table',
		label: __( 'A table', 'cliezoo' ),
		icon: <TableIcon size={ 15 } aria-hidden="true" />,
		make: () => ( {
			type: 'table',
			title: '',
			head: [ '', '' ],
			rows: [ [ '', '' ] ],
		} ),
	},
	{
		id: 'schedule',
		label: __( 'When it is paid', 'cliezoo' ),
		icon: <CalendarClock size={ 15 } aria-hidden="true" />,
		make: () => ( {
			type: 'schedule',
			title: '',
			rows: [ { what: '', when: '', percent: 50 } ],
		} ),
	},
	{
		id: 'timeline',
		label: __( 'What happens when', 'cliezoo' ),
		icon: <Milestone size={ 15 } aria-hidden="true" />,
		make: () => ( { type: 'timeline', rows: [ { when: '', what: '' } ] } ),
	},
	{
		id: 'team',
		label: __( 'Who is doing it', 'cliezoo' ),
		icon: <Users size={ 15 } aria-hidden="true" />,
		make: () => ( {
			type: 'team',
			people: [ { name: '', role: '', photo: '' } ],
		} ),
	},
	{
		id: 'testimonials',
		label: __( 'What others said', 'cliezoo' ),
		icon: <MessageSquareQuote size={ 15 } aria-hidden="true" />,
		make: () => ( {
			type: 'testimonials',
			quotes: [ { said: '', who: '' } ],
		} ),
	},
	{
		id: 'video',
		label: __( 'A video', 'cliezoo' ),
		icon: <Video size={ 15 } aria-hidden="true" />,
		make: () => ( { type: 'video', url: '', caption: '' } ),
	},
	{
		id: 'embed',
		label: __( 'Something from elsewhere', 'cliezoo' ),
		icon: <Link2 size={ 15 } aria-hidden="true" />,
		make: () => ( { type: 'embed', url: '', title: '' } ),
	},
	{
		id: 'attachment',
		label: __( 'A file to download', 'cliezoo' ),
		icon: <FileDown size={ 15 } aria-hidden="true" />,
		make: () => ( { type: 'attachment', url: '', title: '' } ),
	},
	{
		id: 'signature',
		label: __( 'Where it is signed', 'cliezoo' ),
		icon: <PenLine size={ 15 } aria-hidden="true" />,
		make: () => ( { type: 'signature', title: '', who: '' } ),
	},
	{
		id: 'accept',
		label: __( 'A word about accepting', 'cliezoo' ),
		icon: <ScrollText size={ 15 } aria-hidden="true" />,
		make: () => ( { type: 'accept', text: '' } ),
	},
];

/** Blocks whose whole editor is one address and one label. */
const LINKISH: Record< string, { url: string; label: string } > = {
	video: {
		url: __( 'Address of the video', 'cliezoo' ),
		label: __( 'What it shows', 'cliezoo' ),
	},
	embed: {
		url: __( 'Address to show', 'cliezoo' ),
		label: __( 'What it is called', 'cliezoo' ),
	},
	attachment: {
		url: __( 'Address of the file', 'cliezoo' ),
		label: __( 'What it is called', 'cliezoo' ),
	},
};

/** Blocks that are a list of rows with two words each. */
const PAIRS: Record<
	string,
	{ list: string; first: string; second: string; add: string }
> = {
	timeline: {
		list: 'rows',
		first: __( 'When', 'cliezoo' ),
		second: __( 'What happens', 'cliezoo' ),
		add: __( 'Add a step', 'cliezoo' ),
	},
	team: {
		list: 'people',
		first: __( 'Their name', 'cliezoo' ),
		second: __( 'What they do', 'cliezoo' ),
		add: __( 'Add somebody', 'cliezoo' ),
	},
	testimonials: {
		list: 'quotes',
		first: __( 'What they said', 'cliezoo' ),
		second: __( 'Who said it', 'cliezoo' ),
		add: __( 'Add another', 'cliezoo' ),
	},
	schedule: {
		list: 'rows',
		first: __( 'What for', 'cliezoo' ),
		second: __( 'When, and how much', 'cliezoo' ),
		add: __( 'Add a stage', 'cliezoo' ),
	},
};

/** Which two keys each of those lists keeps its words under. */
const PAIR_KEYS: Record< string, [ string, string ] > = {
	timeline: [ 'when', 'what' ],
	team: [ 'name', 'role' ],
	testimonials: [ 'said', 'who' ],
	schedule: [ 'what', 'when' ],
};

/**
 * What a priced block comes to, the same way the server works it out.
 *
 * Shown rather than trusted: the server's figure is what is stored, and this
 * is here so somebody typing a price can see the total move.
 *
 * @param block The block.
 */
function totalOf( block: Block ): number {
	// As the client's page adds it up: of each set of alternatives the one
	// chosen (or the first), each line's own discount and tax, then the
	// block's.
	return blockParts( block, pickedRows( block ) ).total;
}

/**
 * The editor.
 *
 * @param root0          Props.
 * @param root0.blocks   The blocks as they are stored.
 * @param root0.currency What money the prices are in.
 * @param root0.readOnly Whether it has gone out and cannot change.
 * @param root0.onSave   Called with the blocks to store.
 * @param root0.autosave Whether it saves itself a moment after a change:
 *                       only a draft, which no client reads — what a client
 *                       reads is the copy frozen when it was sent.
 * @param root0.onChange Told the blocks as they stand, saved or not — for a
 *                       preview drawn beside the editor.
 */
export function BlockEditor( {
	blocks: stored,
	currency,
	readOnly,
	onSave,
	autosave = false,
	onChange,
}: {
	blocks: Block[];
	currency: string;
	readOnly?: boolean;
	/** Saves the blocks, made from base (the blocks this stretch of edits started from). */
	onSave: ( blocks: Block[], base: Block[] ) => Promise< Block[] | void >;
	autosave?: boolean;
	onChange?: ( blocks: Block[] ) => void;
} ) {
	const [ blocks, setBlocks ] = useState< Block[] >( () =>
		withIds( stored )
	);
	const [ dirty, setDirty ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	// The blocks as they were when this stretch of editing began.
	const base = useRef< Block[] >( stored );

	// Read again when the record is read again, unless somebody is midway
	// through typing: throwing away an unsaved paragraph to show the same
	// paragraph from the server is the worst of both.
	// Only when a record arrives: run again as a save finished, it put the
	// copy read before the save back over what had been typed since.
	const typing = useRef( dirty );
	typing.current = dirty;
	useEffect( () => {
		if ( ! typing.current ) {
			base.current = stored;
			setBlocks( withIds( stored ) );
		}
	}, [ stored ] );

	// What it said before each change, and what an undo took back, so both
	// can be walked. Typing into one block for a moment is one step, not one
	// per letter — the way every editor people know counts it.
	const past = useRef< Block[][] >( [] );
	const future = useRef< Block[][] >( [] );
	const last = useRef( { at: -1, when: 0 } );
	const [ , steps ] = useState( 0 );

	const remember = ( at = -1 ) => {
		const now = Date.now();
		const sameTyping =
			at >= 0 && last.current.at === at && now - last.current.when < 1000;
		last.current = { at, when: now };
		if ( ! sameTyping ) {
			past.current = [ ...past.current, blocks ].slice( -100 );
		}
		future.current = [];
		steps( ( n ) => n + 1 );
	};

	const back = () => {
		const was = past.current[ past.current.length - 1 ];
		if ( ! was ) {
			return;
		}
		past.current = past.current.slice( 0, -1 );
		future.current = [ ...future.current, blocks ];
		last.current = { at: -1, when: 0 };
		setDirty( true );
		setBlocks( was );
		steps( ( n ) => n + 1 );
	};

	const forward = () => {
		const next = future.current[ future.current.length - 1 ];
		if ( ! next ) {
			return;
		}
		future.current = future.current.slice( 0, -1 );
		past.current = [ ...past.current, blocks ];
		last.current = { at: -1, when: 0 };
		setDirty( true );
		setBlocks( next );
		steps( ( n ) => n + 1 );
	};

	const change = ( at: number, values: Partial< Block > ) => {
		remember( at );
		setDirty( true );
		setBlocks( ( was ) =>
			was.map( ( one, index ) =>
				index === at ? { ...one, ...values } : one
			)
		);
	};

	const add = ( kind: string ) => {
		const made = KINDS().find( ( one ) => one.id === kind );
		if ( ! made ) {
			return;
		}
		remember();
		setDirty( true );
		setBlocks( ( was ) => [
			...was,
			{ ...( made.make() as Block ), id: newId() },
		] );
	};

	const list = useListFocus< HTMLOListElement >();
	const adding = useRef< HTMLButtonElement >( null );
	const kindOf = ( block: Block ) =>
		KINDS().find( ( one ) => one.id === block.type )?.label ??
		String( block.type );
	const nameOf = ( at: number ) =>
		sprintf(
			/* translators: 1: which block, counting from one, 2: its kind (Heading). */
			__( 'Block %1$d, %2$s', 'cliezoo' ),
			at + 1,
			kindOf( blocks[ at ] )
		);

	const move = ( at: number, by: number ) => {
		const to = at + by;
		if ( to < 0 || to >= blocks.length ) {
			return;
		}
		list.moved(
			to,
			by < 0 ? 'up' : 'down',
			kindOf( blocks[ at ] ),
			blocks.length
		);
		remember();
		setDirty( true );
		setBlocks( ( was ) => {
			const next = [ ...was ];
			const [ one ] = next.splice( at, 1 );
			next.splice( to, 0, one );
			return next;
		} );
	};

	const remove = ( at: number ) => {
		// None left: on adding one.
		list.removed(
			at < blocks.length - 1 ? at : at - 1,
			nameOf( at ),
			() => adding.current
		);
		remember();
		setDirty( true );
		setBlocks( ( was ) => was.filter( ( _one, index ) => index !== at ) );
	};

	const save = async ( quietly = false ) => {
		setBusy( true );
		try {
			const sent = withIds( blocks );
			const kept = await onSave( sent, base.current );
			// What is stored now is where the next stretch of edits starts:
			// left at the last read, a keystroke landing before the read came
			// back made the next save clash with this person's own.
			base.current = kept || sent;
			setDirty( false );
			if ( ! quietly ) {
				toast.success( __( 'Saved.', 'cliezoo' ) );
			}
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	useEffect( () => {
		onChange?.( blocks );
	}, [ blocks, onChange ] );

	// A draft saves itself two seconds after the last change.
	useEffect( () => {
		if ( ! autosave || readOnly || ! dirty || busy ) {
			return;
		}
		const timer = window.setTimeout( () => save( true ), 2000 );
		return () => window.clearTimeout( timer );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- save reads the blocks it is given now.
	}, [ blocks, dirty, autosave, readOnly, busy ] );

	return (
		<section
			aria-label={ __( 'What the document says', 'cliezoo' ) }
			className="flex flex-col gap-3"
		>
			{ ! readOnly && (
				<div className="flex flex-wrap items-center gap-2">
					<MenuTrigger>
						<Button
							ref={ adding }
							size="sm"
							icon={ <Plus size={ 15 } aria-hidden="true" /> }
						>
							{ __( 'Add a block', 'cliezoo' ) }
						</Button>
						<Menu
							onAction={ ( key: unknown ) =>
								add( String( key ) )
							}
						>
							{ KINDS().map( ( one ) => (
								<MenuItem key={ one.id } id={ one.id }>
									{ one.label }
								</MenuItem>
							) ) }
						</Menu>
					</MenuTrigger>
					<Slot name="document.blocks" variant="chip" />
					<IconButton
						size="sm"
						variant="ghost"
						label={ __( 'Undo', 'cliezoo' ) }
						icon={ <Undo2 size={ 15 } aria-hidden="true" /> }
						isDisabled={ ! past.current.length }
						onPress={ back }
					/>
					<IconButton
						size="sm"
						variant="ghost"
						label={ __( 'Redo', 'cliezoo' ) }
						icon={ <Redo2 size={ 15 } aria-hidden="true" /> }
						isDisabled={ ! future.current.length }
						onPress={ forward }
					/>
					<Button
						size="sm"
						variant="primary"
						isDisabled={ busy || ! dirty }
						onPress={ () => save() }
					>
						{ dirty
							? __( 'Save the wording', 'cliezoo' )
							: __( 'Saved', 'cliezoo' ) }
					</Button>
					{ dirty && autosave && (
						<span className="text-xs text-muted" role="status">
							{ __(
								'Saving in a moment — a draft saves itself, and no client reads a draft.',
								'cliezoo'
							) }
						</span>
					) }
					{ dirty && ! autosave && (
						<span className="text-xs text-muted">
							{ __(
								'Nothing is saved until you press it — a document is the one thing worth being careful about.',
								'cliezoo'
							) }
						</span>
					) }
				</div>
			) }

			{ ! blocks.length && (
				<p className="rounded-lg border border-line bg-surface p-4 text-sm text-muted">
					{ __(
						'Nothing in it yet. Add a heading, some words, and what it costs.',
						'cliezoo'
					) }
				</p>
			) }

			<ol ref={ list.ref } className="flex flex-col gap-3">
				{ blocks.map( ( block, at ) => (
					<li
						key={ String( block.id ?? at ) }
						data-row={ at }
						data-block-id={ String( block.id ?? '' ) }
						className="rounded-lg border border-line bg-surface p-3"
					>
						<div className="mb-2 flex items-center justify-between gap-2">
							<h3 className="text-xs font-medium uppercase tracking-wide text-muted">
								{ KINDS().find(
									( one ) => one.id === block.type
								)?.label ?? String( block.type ) }
							</h3>
							{ ! readOnly && (
								<span className="flex gap-1">
									<IconButton
										size="sm"
										variant="ghost"
										label={ sprintf(
											/* translators: %d: which block, counting from one. */
											__( 'Move block %d up', 'cliezoo' ),
											at + 1
										) }
										icon={
											<ArrowUp
												size={ 14 }
												aria-hidden="true"
											/>
										}
										data-focus="up"
										isDisabled={ 0 === at }
										onPress={ () => move( at, -1 ) }
									/>
									<IconButton
										size="sm"
										variant="ghost"
										label={ sprintf(
											/* translators: %d: which block, counting from one. */
											__(
												'Move block %d down',
												'cliezoo'
											),
											at + 1
										) }
										icon={
											<ArrowDown
												size={ 14 }
												aria-hidden="true"
											/>
										}
										data-focus="down"
										isDisabled={ at === blocks.length - 1 }
										onPress={ () => move( at, 1 ) }
									/>
									<IconButton
										size="sm"
										variant="ghost"
										label={ sprintf(
											/* translators: %d: which block, counting from one. */
											__( 'Remove block %d', 'cliezoo' ),
											at + 1
										) }
										icon={
											<Trash2
												size={ 14 }
												aria-hidden="true"
											/>
										}
										onPress={ () => remove( at ) }
									/>
								</span>
							) }
						</div>

						<BlockTabs
							block={ block }
							readOnly={ !! readOnly }
							onLook={ ( look ) =>
								change( at, {
									style: Object.keys( look ).length
										? look
										: undefined,
								} )
							}
						>
							{ 'field' === block.type && (
								<FieldSettings
									block={ block }
									readOnly={ !! readOnly }
									onChange={ ( patch ) =>
										change( at, patch )
									}
								/>
							) }
							{ 'band' === block.type && (
								<Band
									block={ block }
									readOnly={ !! readOnly }
									onChange={ ( patch ) =>
										change( at, patch )
									}
								/>
							) }
							{ 'text' === block.type && ! readOnly && (
								<div className="flex justify-end">
									<AiForText
										place="documents"
										value={ String( block.text ?? '' ) }
										onChange={ ( said ) =>
											// Rewritten as plain words, so
											// the formatting goes with them.
											change( at, {
												text: said,
												doc: undefined,
											} )
										}
									/>
								</div>
							) }
							{ 'text' === block.type && (
								<Suspense fallback={ null }>
									<RichTextField
										doc={
											block.doc as JSONContent | undefined
										}
										text={ String( block.text ?? '' ) }
										readOnly={ !! readOnly }
										onChange={ ( doc, text ) =>
											change( at, { doc, text } )
										}
									/>
								</Suspense>
							) }
							{ 'heading' === block.type && (
								<TextField
									label={ __( 'Words', 'cliezoo' ) }
									value={ String( block.text ?? '' ) }
									isDisabled={ readOnly }
									onChange={ ( said: string ) =>
										change( at, { text: said } )
									}
									description={ __(
										'{{client.name}} and {{document.number}} are filled in when the client reads it.',
										'cliezoo'
									) }
								/>
							) }

							{ 'terms' === block.type && (
								<div className="flex flex-col gap-2">
									<TextField
										label={ __( 'Heading', 'cliezoo' ) }
										value={ String( block.title ?? '' ) }
										isDisabled={ readOnly }
										onChange={ ( said: string ) =>
											change( at, { title: said } )
										}
									/>
									<TextField
										label={ __( 'The terms', 'cliezoo' ) }
										value={ String( block.text ?? '' ) }
										isDisabled={ readOnly }
										onChange={ ( said: string ) =>
											change( at, { text: said } )
										}
									/>
								</div>
							) }

							{ 'image' === block.type && (
								<div className="flex flex-col gap-2">
									<TextField
										label={ __(
											'Address of the picture',
											'cliezoo'
										) }
										value={ String( block.url ?? '' ) }
										isDisabled={ readOnly }
										onChange={ ( said: string ) =>
											change( at, { url: said } )
										}
									/>
									<TextField
										label={ __(
											'What it shows',
											'cliezoo'
										) }
										value={ String( block.caption ?? '' ) }
										isDisabled={ readOnly }
										onChange={ ( said: string ) =>
											change( at, { caption: said } )
										}
										description={ __(
											'Read out to anybody who cannot see it.',
											'cliezoo'
										) }
									/>
								</div>
							) }

							{ 'pricing' === block.type && (
								<PricedRows
									block={ block }
									currency={ currency }
									readOnly={ readOnly }
									onChange={ ( rows ) =>
										change( at, { rows } )
									}
									onChoose={ ( on ) =>
										change( at, { choose_one: on } )
									}
								/>
							) }

							{ 'divider' === block.type && (
								<p className="text-xs text-muted">
									{ __(
										'A line across the page.',
										'cliezoo'
									) }
								</p>
							) }

							{ 'spacer' === block.type && (
								<p className="text-xs text-muted">
									{ __(
										'A gap, for when two things need to breathe.',
										'cliezoo'
									) }
								</p>
							) }

							{ 'page_break' === block.type && (
								<p className="text-xs text-muted">
									{ __(
										'Nothing on screen; printed, what follows starts a new page.',
										'cliezoo'
									) }
								</p>
							) }

							{ 'cover' === block.type && (
								<div className="flex flex-col gap-2">
									<TextField
										label={ __( 'Title', 'cliezoo' ) }
										value={ String( block.title ?? '' ) }
										isDisabled={ readOnly }
										onChange={ ( said: string ) =>
											change( at, { title: said } )
										}
									/>
									<TextField
										label={ __(
											'Underneath it',
											'cliezoo'
										) }
										value={ String( block.caption ?? '' ) }
										isDisabled={ readOnly }
										onChange={ ( said: string ) =>
											change( at, { caption: said } )
										}
									/>
								</div>
							) }

							{ 'accept' === block.type && (
								<TextField
									label={ __( 'What it says', 'cliezoo' ) }
									value={ String( block.text ?? '' ) }
									isDisabled={ readOnly }
									onChange={ ( said: string ) =>
										change( at, { text: said } )
									}
									description={ __(
										'A word pointing at the answer buttons, not a second set of them: two places to accept and nobody knows which one counted.',
										'cliezoo'
									) }
								/>
							) }

							{ 'signature' === block.type && (
								<div className="flex flex-col gap-2">
									<TextField
										label={ __( 'Heading', 'cliezoo' ) }
										value={ String( block.title ?? '' ) }
										isDisabled={ readOnly }
										onChange={ ( said: string ) =>
											change( at, { title: said } )
										}
									/>
									<Select
										label={ __( 'Signed for', 'cliezoo' ) }
										selectedKey={ String(
											block.role ?? ''
										) }
										isDisabled={ readOnly }
										onSelectionChange={ ( key ) =>
											change( at, {
												role: String( key ),
											} )
										}
										items={ [
											{
												id: '',
												label: __(
													'Not said',
													'cliezoo'
												),
											},
											{
												id: 'client',
												label: __(
													'The client',
													'cliezoo'
												),
											},
											{
												id: 'us',
												label: __(
													'Us, the studio',
													'cliezoo'
												),
											},
										] }
									/>
									<div className="flex flex-wrap gap-4">
										{ (
											[
												[
													'title',
													__(
														'Ask for their title',
														'cliezoo'
													),
												],
												[
													'company',
													__(
														'Ask for their company',
														'cliezoo'
													),
												],
											] as const
										 ).map( ( [ part, words ] ) => (
											<Checkbox
												key={ part }
												isSelected={ (
													( block.ask ??
														[] ) as string[]
												 ).includes( part ) }
												isDisabled={ readOnly }
												onChange={ ( yes: boolean ) =>
													change( at, {
														ask: [
															'title',
															'company',
														].filter( ( one ) =>
															one === part
																? yes
																: (
																		( block.ask ??
																			[] ) as string[]
																	 ).includes(
																		one
																	)
														),
													} )
												}
											>
												{ words }
											</Checkbox>
										) ) }
									</div>
									<TextField
										label={ __(
											'Under the line',
											'cliezoo'
										) }
										value={ String( block.who ?? '' ) }
										isDisabled={ readOnly }
										onChange={ ( said: string ) =>
											change( at, { who: said } )
										}
										description={ __(
											'Where a signature goes on the printed page. Signing itself happens on each signer’s own link.',
											'cliezoo'
										) }
									/>
								</div>
							) }

							{ !! LINKISH[ block.type ] && (
								<div className="flex flex-col gap-2">
									<TextField
										label={ LINKISH[ block.type ].url }
										value={ String( block.url ?? '' ) }
										isDisabled={ readOnly }
										onChange={ ( said: string ) =>
											change( at, { url: said } )
										}
										description={
											'attachment' === block.type
												? undefined
												: __(
														'Offered as a link that says where it goes. Nothing is embedded: a client opening your quote should not have their browser talking to anybody else.',
														'cliezoo'
													)
										}
									/>
									<TextField
										label={ LINKISH[ block.type ].label }
										value={ String(
											( 'video' === block.type
												? block.caption
												: block.title ) ?? ''
										) }
										isDisabled={ readOnly }
										onChange={ ( said: string ) =>
											change(
												at,
												'video' === block.type
													? { caption: said }
													: { title: said }
											)
										}
									/>
								</div>
							) }

							{ 'columns' === block.type && (
								<div className="grid gap-3 sm:grid-cols-2">
									{ (
										( block.columns ?? [] ) as Array<
											Record< string, unknown >
										>
									 ).map( ( column, which ) => (
										<div
											key={ which }
											className="flex flex-col gap-2"
										>
											<TextField
												label={ sprintf(
													/* translators: %d: which column, counting from one. */
													__(
														'Column %d heading',
														'cliezoo'
													),
													which + 1
												) }
												value={ String(
													column.title ?? ''
												) }
												isDisabled={ readOnly }
												onChange={ ( said: string ) =>
													change( at, {
														columns: (
															block.columns as Array<
																Record<
																	string,
																	unknown
																>
															>
														 ).map(
															( one, index ) =>
																index === which
																	? {
																			...one,
																			title: said,
																		}
																	: one
														),
													} )
												}
											/>
											<TextField
												label={ sprintf(
													/* translators: %d: which column, counting from one. */
													__(
														'Column %d words',
														'cliezoo'
													),
													which + 1
												) }
												value={ String(
													column.text ?? ''
												) }
												isDisabled={ readOnly }
												onChange={ ( said: string ) =>
													change( at, {
														columns: (
															block.columns as Array<
																Record<
																	string,
																	unknown
																>
															>
														 ).map(
															( one, index ) =>
																index === which
																	? {
																			...one,
																			text: said,
																		}
																	: one
														),
													} )
												}
											/>
										</div>
									) ) }
								</div>
							) }

							{ 'table' === block.type && (
								<Grid
									block={ block }
									readOnly={ !! readOnly }
									onChange={ ( patch ) =>
										change( at, patch )
									}
								/>
							) }

							{ !! PAIRS[ block.type ] && (
								<Pairs
									block={ block }
									readOnly={ !! readOnly }
									onChange={ ( patch ) =>
										change( at, patch )
									}
								/>
							) }
							{ ! readOnly && (
								<ShowWhen
									block={ block }
									onChange={ ( patch ) =>
										change( at, patch )
									}
								/>
							) }
						</BlockTabs>
					</li>
				) ) }
			</ol>
			{ list.status }
		</section>
	);
}

type Offered = { variables?: Array< { path: string; label: string } > };

/**
 * When a block is shown: always, or only when something is known about the
 * client or the document — a purchase-order number, a contact — or only
 * when it is not. Decided when the client reads it (DocumentSending::shown).
 *
 * @param root0          Props.
 * @param root0.block    The block.
 * @param root0.onChange Told what changed.
 */
function ShowWhen( {
	block,
	onChange,
}: {
	block: Block;
	onChange: ( patch: Partial< Block > ) => void;
} ) {
	const offered = useQuery< Offered >( {
		queryKey: [ 'documents', 'variables', '' ],
		queryFn: async () =>
			( await api.get< Offered >( '/documents/variables' ) ).data,
		staleTime: 5 * 60 * 1000,
	} );
	const when = String( block.show_if ?? '' );
	return (
		<div className="mt-2 flex flex-wrap items-end gap-3 border-t border-line pt-2">
			<Select
				label={ __( 'Shown', 'cliezoo' ) }
				selectedKey={ when || 'always' }
				onSelectionChange={ ( key ) =>
					onChange(
						'always' === String( key )
							? { show_if: undefined, show_unless: undefined }
							: { show_if: String( key ) }
					)
				}
				items={ [
					{ id: 'always', label: __( 'Always', 'cliezoo' ) },
					...( offered.data?.variables ?? [] ).map( ( one ) => ( {
						id: one.path,
						label: sprintf(
							/* translators: %s: something the document can mention, such as "The client's name". */
							__( 'Only when there is: %s', 'cliezoo' ),
							one.label
						),
					} ) ),
				] }
			/>
			{ !! when && (
				<Checkbox
					isSelected={ !! block.show_unless }
					onChange={ ( yes: boolean ) =>
						onChange( { show_unless: yes || undefined } )
					}
				>
					{ __(
						'The other way round: only when there is not',
						'cliezoo'
					) }
				</Checkbox>
			) }
		</div>
	);
}

/** Blocks that carry a look of their own, and which parts of one. */
const LOOKS: Record< string, Array< 'container' | 'style' > > = {
	heading: [ 'container', 'style' ],
	text: [ 'container', 'style' ],
	band: [ 'container' ],
};

/**
 * A block's settings in three tabs — what it says (Block), the box it sits
 * in (Container) and how its words look (Style) — for the blocks that have
 * a look; every other block shows only what it says.
 *
 * @param root0          Props.
 * @param root0.block    The block.
 * @param root0.readOnly Whether it can change.
 * @param root0.onLook   Told the new look.
 * @param root0.children What the block says.
 */
function BlockTabs( {
	block,
	readOnly,
	onLook,
	children,
}: {
	block: Block;
	readOnly: boolean;
	onLook: ( look: Look ) => void;
	children: ReactNode;
} ) {
	const parts = LOOKS[ block.type ];
	if ( ! parts ) {
		return <>{ children }</>;
	}
	const look = ( block.style ?? {} ) as Look;
	return (
		<Tabs>
			<TabList
				aria-label={ __( 'This block’s settings', 'cliezoo' ) }
				className="mb-2"
			>
				<Tab id="block">{ __( 'Block', 'cliezoo' ) }</Tab>
				{ parts.includes( 'container' ) && (
					<Tab id="container">{ __( 'Container', 'cliezoo' ) }</Tab>
				) }
				{ parts.includes( 'style' ) && (
					<Tab id="style">{ __( 'Style', 'cliezoo' ) }</Tab>
				) }
			</TabList>
			<TabPanel id="block">{ children }</TabPanel>
			{ parts.includes( 'container' ) && (
				<TabPanel id="container">
					<ContainerLook
						look={ look }
						readOnly={ readOnly }
						onChange={ onLook }
					/>
				</TabPanel>
			) }
			{ parts.includes( 'style' ) && (
				<TabPanel id="style">
					<StyleLook
						look={ look }
						readOnly={ readOnly }
						onChange={ onLook }
					/>
				</TabPanel>
			) }
		</Tabs>
	);
}

/**
 * A field the client or a signer fills in: what it asks, what kind of
 * answer, whether it must be answered, and whose it is to fill.
 *
 * @param root0          Props.
 * @param root0.block    The field.
 * @param root0.readOnly Whether it can change.
 * @param root0.onChange Told what changed.
 */
function FieldSettings( {
	block,
	readOnly,
	onChange,
}: {
	block: Block;
	readOnly: boolean;
	onChange: ( patch: Partial< Block > ) => void;
} ) {
	return (
		<div className="grid gap-2 sm:grid-cols-2">
			<TextField
				label={ __( 'What it asks', 'cliezoo' ) }
				value={ String( block.label ?? '' ) }
				isDisabled={ readOnly }
				onChange={ ( said: string ) => onChange( { label: said } ) }
			/>
			<Select
				label={ __( 'Kind of answer', 'cliezoo' ) }
				selectedKey={ String( block.kind ?? 'text' ) }
				isDisabled={ readOnly }
				onSelectionChange={ ( key ) =>
					onChange( { kind: String( key ) } )
				}
				items={ [
					{ id: 'text', label: __( 'Words', 'cliezoo' ) },
					{ id: 'date', label: __( 'A date', 'cliezoo' ) },
					{ id: 'checkbox', label: __( 'A tick', 'cliezoo' ) },
					{ id: 'initials', label: __( 'Initials', 'cliezoo' ) },
				] }
			/>
			<Select
				label={ __( 'Filled in by', 'cliezoo' ) }
				selectedKey={ String( block.role || 'anyone' ) }
				isDisabled={ readOnly }
				onSelectionChange={ ( key ) =>
					onChange( {
						role: 'anyone' === String( key ) ? '' : String( key ),
					} )
				}
				items={ [
					{ id: 'client', label: __( 'The client', 'cliezoo' ) },
					{ id: 'us', label: __( 'The studio', 'cliezoo' ) },
					{ id: 'anyone', label: __( 'Whoever answers', 'cliezoo' ) },
				] }
			/>
			<Checkbox
				isSelected={ !! block.required }
				isDisabled={ readOnly }
				onChange={ ( yes: boolean ) => onChange( { required: yes } ) }
			>
				{ __( 'It has to be filled in', 'cliezoo' ) }
			</Checkbox>
			<p className="text-xs text-muted sm:col-span-2">
				{ __(
					'Filled in when it is accepted or signed, and kept with that answer — the words stay as they were sent.',
					'cliezoo'
				) }
			</p>
		</div>
	);
}

/**
 * The highlighted band: the time it takes, and which of the three it names.
 * The delivery date and the total are worked out, never typed.
 *
 * @param root0          Props.
 * @param root0.block    The band.
 * @param root0.readOnly Whether it can change.
 * @param root0.onChange Told what changed.
 */
function Band( {
	block,
	readOnly,
	onChange,
}: {
	block: Block;
	readOnly: boolean;
	onChange: ( patch: Partial< Block > ) => void;
} ) {
	const show = ( block.show ?? [] ) as string[];
	const toggle = ( part: string, yes: boolean ) =>
		onChange( {
			show: [ 'timeframe', 'delivery', 'total' ].filter( ( one ) =>
				one === part ? yes : show.includes( one )
			),
		} );
	return (
		<div className="flex flex-col gap-2">
			<TextField
				label={ __( 'Timeframe', 'cliezoo' ) }
				value={ String( block.timeframe ?? '' ) }
				isDisabled={ readOnly }
				onChange={ ( said: string ) => onChange( { timeframe: said } ) }
				description={ __(
					'Such as "Six weeks from the go-ahead".',
					'cliezoo'
				) }
			/>
			<div className="flex flex-wrap gap-4">
				<Checkbox
					isSelected={ show.includes( 'timeframe' ) }
					isDisabled={ readOnly }
					onChange={ ( yes: boolean ) => toggle( 'timeframe', yes ) }
				>
					{ __( 'The timeframe', 'cliezoo' ) }
				</Checkbox>
				<Checkbox
					isSelected={ show.includes( 'delivery' ) }
					isDisabled={ readOnly }
					onChange={ ( yes: boolean ) => toggle( 'delivery', yes ) }
				>
					{ __( 'The delivery date', 'cliezoo' ) }
				</Checkbox>
				<Checkbox
					isSelected={ show.includes( 'total' ) }
					isDisabled={ readOnly }
					onChange={ ( yes: boolean ) => toggle( 'total', yes ) }
				>
					{ __( 'The total', 'cliezoo' ) }
				</Checkbox>
			</div>
		</div>
	);
}

/**
 * A plain table: a row of headings and rows of cells.
 *
 * @param root0          Props.
 * @param root0.block    The block.
 * @param root0.readOnly Whether it can change.
 * @param root0.onChange Called with what changed.
 */
function Grid( {
	block,
	readOnly,
	onChange,
}: {
	block: Block;
	readOnly: boolean;
	onChange: ( patch: Partial< Block > ) => void;
} ) {
	const head = ( block.head ?? [] ) as string[];
	const rows = ( block.rows ?? [] ) as string[][];

	return (
		<div className="flex flex-col gap-3">
			<TextField
				label={ __( 'What the table is called', 'cliezoo' ) }
				value={ String( block.title ?? '' ) }
				isDisabled={ readOnly }
				onChange={ ( said: string ) => onChange( { title: said } ) }
			/>
			<div className="grid gap-2 sm:grid-cols-2">
				{ head.map( ( cell, which ) => (
					<TextField
						key={ which }
						label={ sprintf(
							/* translators: %d: which column, counting from one. */
							__( 'Heading %d', 'cliezoo' ),
							which + 1
						) }
						value={ cell }
						isDisabled={ readOnly }
						onChange={ ( said: string ) =>
							onChange( {
								head: head.map( ( one, index ) =>
									index === which ? said : one
								),
							} )
						}
					/>
				) ) }
			</div>
			{ rows.map( ( row, which ) => (
				<div key={ which } className="grid gap-2 sm:grid-cols-2">
					{ row.map( ( cell, cellAt ) => (
						<TextField
							key={ cellAt }
							label={ sprintf(
								/* translators: 1: which row, 2: which column, both counting from one. */
								__( 'Row %1$d, column %2$d', 'cliezoo' ),
								which + 1,
								cellAt + 1
							) }
							value={ cell }
							isDisabled={ readOnly }
							onChange={ ( said: string ) =>
								onChange( {
									rows: rows.map( ( one, index ) =>
										index === which
											? one.map( ( was, spot ) =>
													spot === cellAt ? said : was
												)
											: one
									),
								} )
							}
						/>
					) ) }
				</div>
			) ) }
			{ ! readOnly && (
				<Button
					size="sm"
					variant="ghost"
					icon={ <Plus size={ 14 } aria-hidden="true" /> }
					onPress={ () =>
						onChange( {
							rows: [ ...rows, head.map( () => '' ) ],
						} )
					}
				>
					{ __( 'Add a row', 'cliezoo' ) }
				</Button>
			) }
		</div>
	);
}

/**
 * A list of rows with two words each: a timeline, a team, quotes, a schedule.
 *
 * @param root0          Props.
 * @param root0.block    The block.
 * @param root0.readOnly Whether it can change.
 * @param root0.onChange Called with what changed.
 */
function Pairs( {
	block,
	readOnly,
	onChange,
}: {
	block: Block;
	readOnly: boolean;
	onChange: ( patch: Partial< Block > ) => void;
} ) {
	const said = PAIRS[ block.type ];
	const keys = PAIR_KEYS[ block.type ];
	const list = ( block[ said.list ] ?? [] ) as Array<
		Record< string, unknown >
	>;

	const put = ( which: number, key: string, value: string ) =>
		onChange( {
			[ said.list ]: list.map( ( one, index ) =>
				index === which ? { ...one, [ key ]: value } : one
			),
		} );

	return (
		<div className="flex flex-col gap-3">
			{ list.map( ( one, which ) => (
				<div key={ which } className="grid gap-2 sm:grid-cols-2">
					<TextField
						label={ said.first }
						value={ String( one[ keys[ 0 ] ] ?? '' ) }
						isDisabled={ readOnly }
						onChange={ ( what: string ) =>
							put( which, keys[ 0 ], what )
						}
					/>
					<TextField
						label={ said.second }
						value={ String( one[ keys[ 1 ] ] ?? '' ) }
						isDisabled={ readOnly }
						onChange={ ( what: string ) =>
							put( which, keys[ 1 ], what )
						}
					/>
				</div>
			) ) }
			{ ! readOnly && (
				<Button
					size="sm"
					variant="ghost"
					icon={ <Plus size={ 14 } aria-hidden="true" /> }
					onPress={ () =>
						onChange( {
							[ said.list ]: [ ...list, {} ],
						} )
					}
				>
					{ said.add }
				</Button>
			) }
		</div>
	);
}

/**
 * A rate, typed as money and kept in minor units. Kept as typed, the box
 * stored 1500 as £15.00 and the invoice made from it billed that, while the
 * invoice's own lines take pounds (F-0035).
 *
 * @param root0          Props.
 * @param root0.rate     The rate, in minor units.
 * @param root0.currency The money it is in.
 * @param root0.readOnly Whether it can change.
 * @param root0.onChange Called with the rate in minor units.
 */
export function RateField( {
	rate,
	currency,
	readOnly,
	onChange,
}: {
	rate: number;
	currency: string;
	readOnly?: boolean;
	onChange: ( minor: number ) => void;
} ) {
	const [ typed, setTyped ] = useState( () =>
		moneyToInput( rate, currency )
	);
	// Follows a rate set from elsewhere (a catalogue item picked), and
	// leaves alone what is being typed when it already means the same.
	useEffect( () => {
		if ( inputToMoney( typed, currency ) !== rate ) {
			setTyped( moneyToInput( rate, currency ) );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ rate, currency ] );
	return (
		<TextField
			label={ __( 'Rate', 'cliezoo' ) }
			type="number"
			value={ typed }
			isDisabled={ readOnly }
			onChange={ ( said: string ) => {
				setTyped( said );
				onChange( inputToMoney( said, currency ) );
			} }
		/>
	);
}

/**
 * The lines of a priced block.
 *
 * @param root0          Props.
 * @param root0.block    The block.
 * @param root0.currency What money the prices are in.
 * @param root0.readOnly Whether it can change.
 * @param root0.onChange Called with the new rows.
 * @param root0.onChoose Called when it becomes, or stops being, a choice of one.
 */
function PricedRows( {
	block,
	currency,
	readOnly,
	onChange,
	onChoose,
}: {
	block: Block;
	currency: string;
	readOnly?: boolean;
	onChange: ( rows: Row[] ) => void;
	onChoose: ( on: boolean ) => void;
} ) {
	const rows = ( block.rows ?? [] ) as Row[];
	// Alternatives: the client takes one of these lines, and only that one
	// is priced. Otherwise any line can be an extra the client puts in.
	const alternatives = !! block.choose_one;
	// A line from the catalogue: the item's own name and its price in this
	// document's currency, or an empty price where none is agreed in it.
	const fromCatalogue = ( picked: Picked ) => {
		onChange( [
			...rows,
			{
				title: picked.name,
				quantity: 1,
				rate: picked.price ?? 0,
				product: picked.uid,
			},
		] );
		if ( ! picked.agreed ) {
			toast.info(
				__(
					'No price has been agreed in this currency, so the rate is yours to set.',
					'cliezoo'
				)
			);
		}
	};

	const set = ( at: number, values: Partial< Row > ) =>
		onChange(
			rows.map( ( one, index ) =>
				index === at ? { ...one, ...values } : one
			)
		);

	return (
		<div className="flex flex-col gap-2">
			{ rows.map( ( row, at ) => (
				<div
					key={ at }
					className="grid gap-2 sm:grid-cols-[1fr_5rem_7rem_auto]"
				>
					<TextField
						label={ __( 'What', 'cliezoo' ) }
						value={ String( row.title ?? '' ) }
						isDisabled={ readOnly }
						onChange={ ( said: string ) =>
							set( at, { title: said } )
						}
					/>
					<TextField
						label={ __( 'Quantity', 'cliezoo' ) }
						type="number"
						value={ String( row.quantity ?? 1 ) }
						isDisabled={ readOnly }
						onChange={ ( said: string ) =>
							set( at, { quantity: Number( said ) || 0 } )
						}
					/>
					<RateField
						rate={ Number( row.rate ?? 0 ) }
						currency={ currency }
						readOnly={ readOnly }
						onChange={ ( minor ) => set( at, { rate: minor } ) }
					/>
					<div className="empty:hidden sm:col-span-4">
						<Slot
							name="document.pricing-row"
							props={ {
								row,
								alternatives,
								readOnly: !! readOnly,
								change: ( values: Partial< Row > ) =>
									set( at, values ),
							} }
						/>
					</div>
					{ ! alternatives && (
						<div className="sm:col-span-4">
							<Checkbox
								isSelected={ !! row.optional }
								isDisabled={ readOnly }
								onChange={ ( on: boolean ) =>
									set( at, { optional: on, chosen: false } )
								}
							>
								{ __(
									'An extra the client can put in',
									'cliezoo'
								) }
							</Checkbox>
						</div>
					) }
					{ ! readOnly && (
						<IconButton
							size="sm"
							variant="ghost"
							label={ sprintf(
								/* translators: %d: which line, counting from one. */
								__( 'Remove line %d', 'cliezoo' ),
								at + 1
							) }
							icon={ <Trash2 size={ 14 } aria-hidden="true" /> }
							onPress={ () =>
								onChange(
									rows.filter(
										( _one, index ) => index !== at
									)
								)
							}
						/>
					) }
				</div>
			) ) }

			<Checkbox
				isSelected={ alternatives }
				isDisabled={ readOnly }
				onChange={ onChoose }
			>
				{ __(
					'These are alternatives: the client picks one',
					'cliezoo'
				) }
			</Checkbox>

			<div className="flex flex-wrap items-center justify-between gap-2">
				{ ! readOnly && (
					<Button
						size="sm"
						variant="ghost"
						icon={ <Plus size={ 14 } aria-hidden="true" /> }
						onPress={ () =>
							onChange( [
								...rows,
								{ title: '', quantity: 1, rate: 0 },
							] )
						}
					>
						{ __( 'Another line', 'cliezoo' ) }
					</Button>
				) }
				{ /* An item from the catalogue an add-on keeps (Cliezoo
				     Pro's), priced in this document's currency. */ }
				{ ! readOnly && (
					<Slot
						name="lines.catalogue"
						variant="chip"
						props={ {
							currency,
							size: 'sm',
							variant: 'ghost',
							onPick: fromCatalogue,
						} }
					/>
				) }
				<p className="text-sm tabular-nums text-fg">
					{ sprintf(
						/* translators: %s: an amount of money. */
						__( 'Comes to %s', 'cliezoo' ),
						formatMoney( totalOf( block ), currency )
					) }
				</p>
			</div>
		</div>
	);
}
