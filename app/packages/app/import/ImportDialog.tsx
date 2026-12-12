/**
 * Bringing a spreadsheet in.
 *
 * Three steps, in the order somebody actually needs them: what is in the file,
 * which of their columns is which of ours, and then — before anything is
 * written — exactly what would happen to every row. The preview is the point:
 * an import that surprises somebody is an import they have to undo by hand.
 *
 * The file never leaves the browser. It is read here, turned into rows, and the
 * rows are what the server sees; there is nothing to upload and nothing left on
 * disk afterwards.
 */
import { useEffect, useMemo, useRef, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Upload } from 'lucide-react';
import { api, useQuery, type ApiError } from '@cliezoo/data';
import { useUnsavedGuard } from '../form/unsaved';
import {
	Alert,
	Button,
	Checkbox,
	Dialog,
	ProBadgeSlot,
	Select,
	Skeleton,
	TextField,
	toast,
} from '@cliezoo/ui';
import { Slot } from '../slot';

type Column = {
	id: string;
	label: string;
	kind: string;
	required: boolean;
	about?: string;
};

type Preset = {
	id: string;
	tool: string;
	label: string;
	mapping: Record< string, string >;
};

type Shape = {
	columns?: Column[];
	presets?: Preset[];
	match?: string;
	/** Whether rows already here can be corrected; false for invoices, hours and costs. */
	updates?: boolean;
	label?: string;
	limit?: number;
	kinds?: Array< { id: string; label: string; match: string } >;
};

type Row = { row: number; what: string; reason?: string };

type Said = {
	made?: number;
	changed?: number;
	rows?: Row[];
	import?: string;
	/** Rows left out by a background import, which does not list them here. */
	left_out?: number;
};

/** Where a background import stands, as the server says. */
type Progress = {
	uid: string;
	status: string;
	total: number;
	received: number;
	done_rows: number;
	made: number;
	changed: number;
	left_out: number;
};

/**
 * How the import went, in one sentence.
 *
 * Coloured panels say nothing on their own, and the rows that were left out are
 * the half somebody is most likely to miss — so the count goes in the sentence
 * rather than only in the list below it.
 *
 * @param said What the server said, or null before anything was sent.
 */
export function importStatus( said: Said | null ): string {
	if ( ! said ) {
		return '';
	}
	const listed = ( said.rows ?? [] ).filter(
		( one ) => 'left' === one.what
	).length;
	const leftOut = listed || Number( said.left_out ?? 0 );
	const counted = sprintf(
		/* translators: 1: how many records were made, 2: how many were corrected. */
		__( 'Finished. %1$d made, %2$d corrected.', 'cliezoo' ),
		Number( said.made ?? 0 ),
		Number( said.changed ?? 0 )
	);
	if ( ! leftOut ) {
		return counted;
	}
	return (
		counted +
		' ' +
		sprintf(
			/* translators: %d: how many rows were left out. */
			_n(
				'%d row was left out.',
				'%d rows were left out.',
				leftOut,
				'cliezoo'
			),
			leftOut
		)
	);
}

/**
 * Whether an import put anything in.
 *
 * @param said What the server said.
 */
export function landed( said: Said | null ): boolean {
	return Number( said?.made ?? 0 ) > 0 || Number( said?.changed ?? 0 ) > 0;
}

/**
 * A comma-separated file, as rows of column => cell.
 *
 * Quotes and the commas and newlines inside them are handled, because a client
 * called "Smith, Jones & Co" is the first row of half the files in the world.
 *
 * @param text What the file said.
 */
export function readCsv( text: string ): Array< Record< string, string > > {
	const rows: string[][] = [];
	let row: string[] = [];
	let cell = '';
	let quoted = false;

	for ( let at = 0; at < text.length; at += 1 ) {
		const here = text[ at ];
		if ( quoted ) {
			if ( '"' === here && '"' === text[ at + 1 ] ) {
				cell += '"';
				at += 1;
			} else if ( '"' === here ) {
				quoted = false;
			} else {
				cell += here;
			}
			continue;
		}
		if ( '"' === here ) {
			quoted = true;
		} else if ( ',' === here || ';' === here ) {
			row.push( cell );
			cell = '';
		} else if ( '\n' === here ) {
			row.push( cell );
			rows.push( row );
			row = [];
			cell = '';
		} else if ( '\r' !== here ) {
			cell += here;
		}
	}
	if ( '' !== cell || row.length ) {
		row.push( cell );
		rows.push( row );
	}

	const head = ( rows.shift() ?? [] ).map( ( one ) => one.trim() );
	return rows
		.filter( ( one ) => one.some( ( value ) => '' !== value.trim() ) )
		.map( ( one ) => {
			const made: Record< string, string > = {};
			head.forEach( ( name, at ) => {
				made[ name || `Column ${ at + 1 }` ] = (
					one[ at ] ?? ''
				).trim();
			} );
			return made;
		} );
}

/**
 * One value from an export, as the text a cell would hold.
 *
 * A reference comes out of most tools as a small object — the customer a
 * project belongs to, say — and the name is the part a person would have
 * typed into a spreadsheet, so that is what the column holds.
 *
 * @param value The value.
 */
function cellOf( value: unknown ): string {
	if ( null === value || undefined === value ) {
		return '';
	}
	if ( 'object' === typeof value ) {
		const named = value as Record< string, unknown >;
		for ( const key of [ 'name', 'title', 'company', 'email' ] ) {
			if ( 'string' === typeof named[ key ] ) {
				return String( named[ key ] ).trim();
			}
		}
		return JSON.stringify( value );
	}
	return String( value ).trim();
}

/**
 * What a file said, as rows of column => cell: a spreadsheet, or a JSON
 * export.
 *
 * Kitchen exports JSON — a list of records, or an object holding one — and
 * the same mapping reads both, because a column is a column whichever way
 * round it was written down. Anything that is not a list of records is read
 * as a spreadsheet, which says plainly what it found.
 *
 * @param text What the file said.
 */
export function readRows( text: string ): Array< Record< string, string > > {
	const trimmed = text.trim();
	if ( ! trimmed.startsWith( '[' ) && ! trimmed.startsWith( '{' ) ) {
		return readCsv( text );
	}
	let parsed: unknown;
	try {
		parsed = JSON.parse( trimmed );
	} catch {
		return readCsv( text );
	}
	const records = ( value: unknown ): Array< Record< string, unknown > > =>
		Array.isArray( value )
			? value.filter(
					( one ): one is Record< string, unknown > =>
						!! one &&
						'object' === typeof one &&
						! Array.isArray( one )
				)
			: [];
	// An export that wraps its records in an object may hold other lists
	// too — tags, users — so the one with the most records in it is the one.
	const list = Array.isArray( parsed )
		? records( parsed )
		: Object.values( parsed as Record< string, unknown > )
				.map( records )
				.reduce(
					( most, one ) => ( one.length > most.length ? one : most ),
					[] as Array< Record< string, unknown > >
				);
	// Every column any record has, on every row: a field only some records
	// carry is still a column to map, and the mapping reads the first row.
	const columns: string[] = [];
	list.forEach( ( one ) =>
		Object.keys( one ).forEach( ( key ) => {
			if ( ! columns.includes( key ) ) {
				columns.push( key );
			}
		} )
	);
	return list.map( ( one ) => {
		const made: Record< string, string > = {};
		columns.forEach( ( key ) => {
			made[ key ] = cellOf( one[ key ] );
		} );
		return made;
	} );
}

/**
 * What other people call the things we call something else.
 *
 * Carried over from the importer this one replaced, which knew that "Company"
 * is a client's name and "VAT" is a tax number. Widened to the other kinds and
 * written once, rather than a table per module drifting apart.
 */
const ALSO_CALLED: Record< string, string > = {
	// A name, by any of its names.
	fullname: 'name',
	contact: 'name',
	client: 'name',
	clientname: 'name',
	company: 'name',
	companyname: 'name',
	organisation: 'name',
	organization: 'name',
	business: 'name',
	businessname: 'name',
	project: 'name',
	title: 'name',
	subject: 'name',
	// The ways of reaching somebody.
	emailaddress: 'email',
	mail: 'email',
	telephone: 'phone',
	mobile: 'phone',
	phonenumber: 'phone',
	tel: 'phone',
	web: 'website',
	url: 'website',
	site: 'website',
	// The rest.
	legalname: 'legal_name',
	vat: 'tax_number',
	vatnumber: 'tax_number',
	taxnumber: 'tax_number',
	taxid: 'tax_number',
	region: 'territory',
	notes: 'description',
	note: 'description',
	jobtitle: 'job_title',
	position: 'job_title',
	value: 'amount',
	price: 'unit_price',
	rate: 'unit_price',
};

/**
 * Our column whose name is nearest to one of theirs, or ''.
 *
 * An exact match first, then the table of other names. Nothing cleverer: a
 * clever guess that is wrong is worse than no guess, because somebody trusts it
 * — and every guess is shown as an ordinary mapping they can correct.
 *
 * @param theirs  Their column heading.
 * @param columns Ours.
 */
/**
 * The whole sheet's mapping, as well as it can be guessed, one heading to a
 * field. Guessed one by one, "Full name" and "Company" both became the
 * name and the later column won (E-0161): a heading that is the field's own
 * name now goes first, and a field is not given twice.
 *
 * @param theirs  The sheet's headings.
 * @param columns The fields.
 */
export function guessMapping(
	theirs: string[],
	columns: Column[]
): Record< string, string > {
	const flat = ( said: string ) =>
		said.toLowerCase().replace( /[^a-z0-9]/g, '' );
	const own = ( heading: string, field: string ) =>
		columns.some(
			( one ) =>
				one.id === field &&
				( flat( one.id ) === flat( heading ) ||
					flat( one.label ) === flat( heading ) )
		);
	const guessed = theirs
		.map( ( heading ) => ( { heading, field: guess( heading, columns ) } ) )
		.filter( ( one ) => '' !== one.field );
	guessed.sort(
		( a, b ) =>
			Number( own( b.heading, b.field ) ) -
			Number( own( a.heading, a.field ) )
	);
	const made: Record< string, string > = {};
	const taken = new Set< string >();
	for ( const one of guessed ) {
		if ( ! taken.has( one.field ) ) {
			made[ one.heading ] = one.field;
			taken.add( one.field );
		}
	}
	return made;
}

function guess( theirs: string, columns: Column[] ): string {
	const flat = ( said: string ) =>
		said.toLowerCase().replace( /[^a-z0-9]/g, '' );
	const want = flat( theirs );

	const exact = columns.find(
		( one ) => flat( one.id ) === want || flat( one.label ) === want
	);
	if ( exact ) {
		return exact.id;
	}

	const also = ALSO_CALLED[ want ];
	return also && columns.some( ( one ) => one.id === also ) ? also : '';
}

/**
 * The dialog.
 *
 * @param root0         Props.
 * @param root0.entity  Which kind of record.
 * @param root0.label   What they are called, for the wording.
 * @param root0.onClose Called when it should go away.
 * @param root0.onDone  Called once something has been imported.
 */
export function ImportDialog( {
	entity,
	label,
	onClose,
	onDone,
}: {
	entity: string;
	label: string;
	onClose: () => void;
	onDone: () => void;
} ) {
	const [ text, setText ] = useState( '' );
	const [ mapping, setMapping ] = useState< Record< string, string > >( {} );
	const [ update, setUpdate ] = useState( false );
	const [ said, setSaid ] = useState< Said | null >( null );
	const [ done, setDone ] = useState< Said | null >( null );
	const [ busy, setBusy ] = useState( false );
	// A file bigger than one import: sent in parts, imported in the
	// background, and followed here until it finishes.
	const [ big, setBig ] = useState< Progress | null >( null );
	const [ stalled, setStalled ] = useState( false );
	const finished = useRef< HTMLButtonElement | null >( null );

	// Pressing Import takes that button off the screen, which used to send
	// focus back to the top of the page.
	useEffect( () => {
		if ( done ) {
			finished.current?.focus();
		}
	}, [ done ] );

	const { dismiss, guard } = useUnsavedGuard(
		'' !== text && ! done && ! big,
		onClose,
		{
			title: __( 'Leave the import?', 'cliezoo' ),
			description: __(
				'The file and the columns you matched will be thrown away. Nothing has been written yet.',
				'cliezoo'
			),
		}
	);

	const shape = useQuery< Shape >( {
		queryKey: [ 'import', 'columns', entity ],
		queryFn: async () =>
			( await api.get< Shape >( '/import/columns', { entity } ) ).data,
	} );

	const rows = useMemo( () => readRows( text ), [ text ] );
	const theirs = useMemo(
		() => ( rows.length ? Object.keys( rows[ 0 ] ) : [] ),
		[ rows ]
	);
	const columns = shape.data?.columns ?? [];

	/**
	 * Fills the mapping in as well as it can be guessed.
	 */
	const guessAll = () => setMapping( guessMapping( theirs, columns ) );

	const applyPreset = ( id: string ) => {
		const found = ( shape.data?.presets ?? [] ).find(
			( one ) => one.id === id
		);
		if ( found ) {
			// Shown as an ordinary mapping so it can be corrected: a tool that
			// has renamed a column since would otherwise fail quietly.
			setMapping( { ...found.mapping } );
		}
	};

	const limit = shape.data?.limit ?? 1000;
	const tooBig = rows.length > limit;

	const ask = async () => {
		setBusy( true );
		try {
			const { data } = await api.post< Said >( '/import/preview', {
				entity,
				// A big file is previewed on its first part, as a sample:
				// the rest is read the same way.
				rows: tooBig ? rows.slice( 0, limit ) : rows,
				mapping,
				update,
			} );
			setSaid( data );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	/**
	 * Sends the parts the server does not have yet, then starts it.
	 *
	 * @param from Where the import stands, when carrying on.
	 */
	const send = async ( from: Progress ) => {
		setStalled( false );
		let at = from;
		try {
			while ( at.received < rows.length ) {
				const { data } = await api.post< Progress >(
					`/import/background/${ at.uid }/rows`,
					{
						offset: at.received,
						rows: rows.slice( at.received, at.received + limit ),
					}
				);
				at = data;
				setBig( data );
			}
			const { data } = await api.post< Progress >(
				`/import/background/${ at.uid }/start`
			);
			setBig( data );
		} catch ( error ) {
			// Carried on from where the server says it got to.
			setStalled( true );
			toast.error( ( error as ApiError ).message );
		}
	};

	const carryOn = async () => {
		if ( ! big ) {
			return;
		}
		const { data } = await api.get< Progress >(
			`/import/background/${ big.uid }`
		);
		setBig( data );
		await send( data );
	};

	const doBig = async () => {
		setBusy( true );
		try {
			const { data } = await api.post< Progress >( '/import/background', {
				entity,
				total: rows.length,
				mapping,
				update,
			} );
			setBig( data );
			await send( data );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	// Followed while it runs in the background.
	const running = !! big && 'running' === big.status;
	useEffect( () => {
		if ( ! running || ! big ) {
			return;
		}
		const timer = window.setInterval( async () => {
			try {
				const { data } = await api.get< Progress >(
					`/import/background/${ big.uid }`
				);
				setBig( data );
				if ( 'done' === data.status ) {
					setDone( {
						made: data.made,
						changed: data.changed,
						import: data.uid,
						left_out: data.left_out,
					} );
					onDone();
				}
			} catch {
				// Asked again on the next beat.
			}
		}, 2000 );
		return () => window.clearInterval( timer );
	}, [ running, big, onDone ] );

	const leftOut = async () => {
		if ( ! done?.import ) {
			return;
		}
		try {
			const { data } = await api.get< { name: string; csv: string } >(
				`/imports/${ done.import }/left-out.csv`
			);
			const blob = new Blob( [ '\uFEFF' + data.csv ], {
				type: 'text/csv;charset=utf-8',
			} );
			const url = URL.createObjectURL( blob );
			const link = document.createElement( 'a' );
			link.href = url;
			link.download = data.name;
			link.click();
			URL.revokeObjectURL( url );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const doIt = async () => {
		if ( tooBig ) {
			await doBig();
			return;
		}
		setBusy( true );
		try {
			const { data } = await api.post< Said >( '/import', {
				entity,
				rows,
				mapping,
				update,
			} );
			setDone( data );
			onDone();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const undo = async () => {
		if ( ! done?.import ) {
			return;
		}
		setBusy( true );
		try {
			const { data } = await api.post< { binned: number } >(
				`/imports/${ done.import }/undo`
			);
			toast.success(
				sprintf(
					/* translators: %d: how many records went in the bin. */
					__( '%d put in the bin.', 'cliezoo' ),
					Number( data.binned )
				)
			);
			onDone();
			onClose();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const left = ( said?.rows ?? [] ).filter( ( one ) => 'left' === one.what );

	return (
		<Dialog
			isOpen
			onOpenChange={ dismiss }
			size="lg"
			description={ __(
				'Read in your browser, mapped by you, and shown back before anything is written.',
				'cliezoo'
			) }
			title={ sprintf(
				/* translators: %s: what is being imported, e.g. Clients. */
				__( 'Import %s', 'cliezoo' ),
				label
			) }
		>
			<ProBadgeSlot id="import.dialog" />

			{ /* Said out loud, because a coloured panel is not an answer. */ }
			<p role="status" className="sr-only">
				{ importStatus( done ) }
			</p>

			{ guard }

			{ shape.isPending && <Skeleton className="h-40" /> }

			{ !! done && (
				<div className="flex flex-col gap-3">
					<Alert tone="success">
						{ sprintf(
							/* translators: 1: how many were made, 2: how many were corrected. */
							__( '%1$d made, %2$d corrected.', 'cliezoo' ),
							Number( done.made ?? 0 ),
							Number( done.changed ?? 0 )
						) }
					</Alert>
					<p className="text-sm text-muted">
						{ __(
							'Not what you wanted? Putting it back bins what it made and restores what it changed.',
							'cliezoo'
						) }
					</p>
					<div className="flex flex-wrap gap-2">
						<Button isDisabled={ busy } onPress={ undo }>
							{ __( 'Put it back', 'cliezoo' ) }
						</Button>
						{ Number( done.left_out ?? 0 ) > 0 && (
							<Button variant="ghost" onPress={ leftOut }>
								{ __(
									'The rows left out, as a spreadsheet',
									'cliezoo'
								) }
							</Button>
						) }
						<Button
							ref={ finished }
							variant="primary"
							onPress={ onClose }
						>
							{ __( 'Done', 'cliezoo' ) }
						</Button>
					</div>
				</div>
			) }

			{ ! done && !! big && (
				<div className="flex flex-col gap-3">
					<p className="text-sm text-fg">
						{ 'staging' === big.status
							? sprintf(
									/* translators: 1: rows sent, 2: rows in the file. */
									__(
										'Sending the file: %1$d of %2$d rows.',
										'cliezoo'
									),
									big.received,
									big.total
								)
							: sprintf(
									/* translators: 1: rows imported, 2: rows in the file. */
									__(
										'Importing: %1$d of %2$d rows.',
										'cliezoo'
									),
									big.done_rows,
									big.total
								) }
					</p>
					<div
						role="progressbar"
						aria-label={ __(
							'How far the import has got',
							'cliezoo'
						) }
						aria-valuemin={ 0 }
						aria-valuemax={ big.total }
						aria-valuenow={
							'staging' === big.status
								? big.received
								: big.done_rows
						}
						className="h-2 overflow-hidden rounded bg-sunken"
					>
						<div
							className="h-full bg-accent transition-all"
							style={ {
								width: `${ Math.round(
									( ( 'staging' === big.status
										? big.received
										: big.done_rows ) /
										Math.max( 1, big.total ) ) *
										100
								) }%`,
							} }
						/>
					</div>
					{ running && (
						<p className="text-sm text-muted">
							{ __(
								'It carries on if you close this, and you are told when it has finished.',
								'cliezoo'
							) }
						</p>
					) }
					{ stalled && (
						<div>
							<Button variant="primary" onPress={ carryOn }>
								{ __( 'Carry on sending', 'cliezoo' ) }
							</Button>
						</div>
					) }
				</div>
			) }

			{ ! done && ! big && ! shape.isPending && (
				<div className="flex flex-col gap-4">
					<div>
						<label
							htmlFor={ `cliezoo-import-file-${ entity }` }
							className="text-sm font-medium text-fg"
						>
							{ __( 'Choose a CSV or JSON file', 'cliezoo' ) }
						</label>
						<input
							id={ `cliezoo-import-file-${ entity }` }
							type="file"
							accept=".csv,.json,text/csv,application/json,text/plain"
							className="mt-1 block w-full text-sm text-fg"
							onChange={ async ( event ) => {
								const file = event.target.files?.[ 0 ];
								if ( ! file ) {
									return;
								}
								const read = await file.text();
								setText( read );
								setSaid( null );
							} }
						/>
						<p className="mt-1 text-xs text-muted">
							{ __(
								'Read here in your browser; there is nothing to upload.',
								'cliezoo'
							) }
						</p>
						{ /* An add-on's other ways in (an Excel workbook):
						     it hands back rows, as JSON text, to map here. */ }
						<Slot
							name="import.source"
							badge={ false }
							props={ {
								entity,
								load: ( read: string ) => {
									setText( read );
									setSaid( null );
								},
							} }
						/>
					</div>

					<TextField
						label={ __( 'Or paste it', 'cliezoo' ) }
						// Several lines, because a spreadsheet is several lines: a
						// single-line field swallows the newlines and leaves one
						// very long row.
						multiline
						rows={ 6 }
						value={ text }
						onChange={ ( said2: string ) => {
							setText( said2 );
							setSaid( null );
						} }
						description={ __(
							'The first line is the column names. A JSON export pastes in as it is.',
							'cliezoo'
						) }
					/>

					{ !! rows.length && (
						<>
							<p className="text-sm text-fg">
								{ sprintf(
									/* translators: 1: how many rows, 2: how many columns. */
									__( '%1$d rows, %2$d columns.', 'cliezoo' ),
									rows.length,
									theirs.length
								) }
							</p>

							<div className="flex flex-wrap gap-2">
								<Button size="sm" onPress={ guessAll }>
									{ __( 'Guess the columns', 'cliezoo' ) }
								</Button>
								{ /* An add-on's help matching the columns: shown
								     as an ordinary mapping, to check. */ }
								<Slot
									name="import.mapping"
									badge={ false }
									props={ {
										entity,
										theirs,
										sample: rows.slice( 0, 3 ),
										apply: (
											made: Record< string, string >
										) => setMapping( made ),
									} }
								/>
								{ ( shape.data?.presets ?? [] ).map(
									( one ) => (
										<Button
											key={ one.id }
											size="sm"
											variant="ghost"
											onPress={ () =>
												applyPreset( one.id )
											}
										>
											{ one.label }
										</Button>
									)
								) }
							</div>

							<ul className="flex max-h-64 flex-col gap-2 overflow-y-auto">
								{ theirs.map( ( one ) => (
									<li key={ one }>
										<Select
											label={ one }
											selectedKey={ mapping[ one ] ?? '' }
											onSelectionChange={ ( key ) => {
												setMapping( ( was ) => ( {
													...was,
													[ one ]: String( key ),
												} ) );
												setSaid( null );
											} }
											items={ [
												{
													id: '',
													label: __(
														'Leave this column out',
														'cliezoo'
													),
												},
												...columns.map( ( field ) => ( {
													id: field.id,
													label: field.label,
													description: field.about,
												} ) ),
											] }
										/>
									</li>
								) ) }
							</ul>

							{ false !== shape.data?.updates && (
								<Checkbox
									isSelected={ update }
									onChange={ ( yes: boolean ) => {
										setUpdate( yes );
										setSaid( null );
									} }
								>
									{ sprintf(
										/* translators: %s: the column rows are matched on, e.g. email. */
										__(
											'Correct the ones already here, matched on %s',
											'cliezoo'
										),
										String( shape.data?.match ?? '' )
									) }
								</Checkbox>
							) }

							{ ! said && (
								<div>
									<Button
										variant="primary"
										icon={
											<Upload
												size={ 15 }
												aria-hidden="true"
											/>
										}
										isDisabled={
											busy ||
											0 ===
												Object.values( mapping ).filter(
													( value ) => '' !== value
												).length
										}
										onPress={ ask }
									>
										{ __(
											'Show me what would happen',
											'cliezoo'
										) }
									</Button>
								</div>
							) }

							{ !! said && (
								<div className="flex flex-col gap-3 rounded border border-line p-3">
									{ tooBig && (
										<p className="text-sm text-muted">
											{ sprintf(
												/* translators: 1: rows in the sample, 2: rows in the file. */
												__(
													'The first %1$d of %2$d rows, as a sample. The whole file is sent in parts and imported in the background, and can be put back in one go.',
													'cliezoo'
												),
												limit,
												rows.length
											) }
										</p>
									) }
									<p className="text-sm text-fg">
										{ sprintf(
											/* translators: 1: how many would be made, 2: how many corrected, 3: how many left. */
											__(
												'%1$d would be made, %2$d corrected, %3$d left alone.',
												'cliezoo'
											),
											Number( said.made ?? 0 ),
											Number( said.changed ?? 0 ),
											left.length
										) }
									</p>

									{ !! left.length && (
										<ul className="max-h-40 overflow-y-auto text-xs text-muted">
											{ left
												.slice( 0, 50 )
												.map( ( one ) => (
													<li key={ one.row }>
														{ sprintf(
															/* translators: 1: a row number, 2: why it was left. */
															__(
																'Row %1$d: %2$s',
																'cliezoo'
															),
															one.row,
															one.reason ?? ''
														) }
													</li>
												) ) }
										</ul>
									) }

									<div>
										<Button
											variant="primary"
											isDisabled={ busy }
											onPress={ doIt }
										>
											{ __( 'Import it', 'cliezoo' ) }
										</Button>
									</div>
								</div>
							) }
						</>
					) }
				</div>
			) }
		</Dialog>
	);
}
