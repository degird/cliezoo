/**
 * Writing the questions.
 *
 * A column of questions, each editable in place, for the same reasons the
 * document builder is: it can be reordered with two keys, read out in order by
 * a screen reader, and drawn identically by the page somebody fills in.
 *
 * Saving is explicit. A form that autosaved every keystroke would be a form
 * with half a question on it, live, in front of whoever has the link open.
 */
import { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import {
	ArrowDown,
	ArrowUp,
	GripVertical,
	ChevronDown,
	ChevronRight,
	Plus,
	Trash2,
} from 'lucide-react';
import { api, useQuery, type ApiError } from '@cliezoo/data';
import {
	Alert,
	Button,
	Checkbox,
	IconButton,
	Menu,
	MenuItem,
	MenuTrigger,
	Select,
	Skeleton,
	TextField,
	toast,
	useListFocus,
} from '@cliezoo/ui';
import { Slot } from '../../packages/app/slot';
import { useEntityMeta } from '../../packages/app/list/meta';

export type Question = Record< string, unknown > & {
	id: string;
	type: string;
};

type Kind = {
	id: string;
	label: string;
	options: boolean;
	asks: boolean;
};

/**
 * A name for the answers to hang on, made from the label once.
 *
 * Given rather than derived on every save, because rewording a question would
 * otherwise orphan every answer already given to it.
 *
 * @param label What the question says.
 * @param taken Names already used.
 */
/**
 * Where an answer can be written, by what the form is for: only the fields
 * the answers are actually written to, so nothing is offered that would
 * quietly do nothing.
 */
const FILLS = (): Record<
	string,
	Array< { id: string; label: string } >
> => ( {
	lead: [
		{ id: 'business_name', label: __( 'The lead’s company', 'cliezoo' ) },
		{ id: 'website', label: __( 'The lead’s website', 'cliezoo' ) },
	],
	questionnaire: [
		{ id: 'legal_name', label: __( 'The client’s legal name', 'cliezoo' ) },
		{ id: 'website', label: __( 'The client’s website', 'cliezoo' ) },
		{ id: 'tax_number', label: __( 'The client’s tax number', 'cliezoo' ) },
		{ id: 'phone', label: __( 'The client’s phone', 'cliezoo' ) },
		{ id: 'head_count', label: __( 'How many they are', 'cliezoo' ) },
		{ id: 'industry', label: __( 'The client’s industry', 'cliezoo' ) },
		{ id: 'timezone', label: __( 'The client’s time zone', 'cliezoo' ) },
		{ id: 'language', label: __( 'The client’s language', 'cliezoo' ) },
		{ id: 'description', label: __( 'About the client', 'cliezoo' ) },
	],
} );

/** The kinds of question a smallest and a largest answer mean something for. */
const RANGED = [ 'number', 'currency', 'rating', 'date' ];

/** The kinds of question that are asked in words, and so can start filled in. */
const DEFAULTED = [
	'short_text',
	'long_text',
	'name',
	'email',
	'phone',
	'url',
	'number',
	'currency',
	'date',
	'time',
	'dropdown',
	'choice',
];

function nameFor( label: string, taken: string[] ): string {
	let id =
		label
			.toLowerCase()
			.replace( /[^a-z0-9]+/g, '_' )
			.replace( /^_+|_+$/g, '' )
			.slice( 0, 30 ) || 'q';
	while ( taken.includes( id ) ) {
		id += '_';
	}
	return id;
}

/**
 * The editor.
 *
 * @param root0           Props.
 * @param root0.uid       The form.
 * @param root0.questions What it asks.
 * @param root0.kind      What the form is for: lead, questionnaire or request.
 * @param root0.saveTo    Where they are kept, when not on a form.
 * @param root0.field     The field they are kept in there.
 * @param root0.only      The question types that place can draw.
 */
export function QuestionEditor( {
	uid,
	questions,
	kind: formKind = '',
	saveTo,
	field = 'fields',
	only,
}: {
	uid: string;
	questions: Question[];
	kind?: string;
	/** Where the questions are kept, when not on a form (a booking page). */
	saveTo?: string;
	/** The field they are kept in there. */
	field?: string;
	/** The question types this place can draw, when not all of them. */
	only?: string[];
} ) {
	// Which question's further settings are open, if any.
	const [ open, setOpen ] = useState< string | null >( null );
	// The studio's own fields on the record an answer lands on, as well as
	// the built-in ones: a lead's for an enquiry, the client's for a
	// questionnaire.
	const lands = 'lead' === formKind ? 'leads' : 'clients';
	const own = useEntityMeta( lands );
	const fills = FILLS()[ formKind ]
		? [
				...( FILLS()[ formKind ] ?? [] ),
				...( own.data?.custom ?? [] )
					.filter(
						( theirs ) =>
							! theirs.scope || 'global' === theirs.scope
					)
					.map( ( theirs ) => ( {
						id: theirs.key,
						label: sprintf(
							/* translators: %s: one of the studio's own fields. */
							__( 'Your field: %s', 'cliezoo' ),
							theirs.label
						),
					} ) ),
			]
		: [];
	const [ rows, setRows ] = useState< Question[] >( questions );
	const [ dirty, setDirty ] = useState( false );
	const [ busy, setBusy ] = useState( false );

	useEffect( () => {
		if ( ! dirty ) {
			setRows( questions );
		}
		// The stored questions are the truth until somebody changes something.
	}, [ questions, dirty ] );

	const kinds = useQuery< { types?: Kind[] } >( {
		queryKey: [ 'forms', 'question-types' ],
		staleTime: 5 * 60_000,
		queryFn: async () =>
			( await api.get< { types?: Kind[] } >( '/forms/question-types' ) )
				.data,
	} );
	const types = ( kinds.data?.types ?? [] ).filter(
		( one ) => ! only || only.includes( one.id )
	);
	const list = useListFocus< HTMLOListElement >();
	const named = ( row: Question ) =>
		String( row.label ?? '' ) ||
		( types.find( ( one ) => one.id === row.type )?.label ??
			String( row.type ) );

	const change = ( at: number, patch: Partial< Question > ) => {
		setRows( ( was ) =>
			was.map( ( one, index ) =>
				index === at ? { ...one, ...patch } : one
			)
		);
		setDirty( true );
	};

	const add = ( type: string ) => {
		const kind = types.find( ( one ) => one.id === type );
		const made: Question = {
			id: nameFor(
				type,
				rows.map( ( one ) => String( one.id ) )
			),
			type,
			label: '',
		};
		if ( kind?.options ) {
			made.options = [ '', '' ];
		}
		setRows( ( was ) => [ ...was, made ] );
		setDirty( true );
	};

	const move = ( at: number, by: number ) => {
		const to = at + by;
		if ( to < 0 || to >= rows.length ) {
			return;
		}
		const next = [ ...rows ];
		[ next[ at ], next[ to ] ] = [ next[ to ], next[ at ] ];
		setRows( next );
		setDirty( true );
		list.moved(
			to,
			by < 0 ? 'up' : 'down',
			named( rows[ at ] ),
			rows.length
		);
	};

	// Dragged by its handle to where it is dropped; the arrows beside it do
	// the same a step at a time, which is what a keyboard has.
	const [ dragging, setDragging ] = useState< number | null >( null );
	const [ over, setOver ] = useState< number | null >( null );
	const drop = ( to: number ) => {
		if ( null === dragging || dragging === to ) {
			setDragging( null );
			setOver( null );
			return;
		}
		const next = [ ...rows ];
		const [ moved ] = next.splice( dragging, 1 );
		next.splice( to, 0, moved );
		setRows( next );
		setDirty( true );
		setDragging( null );
		setOver( null );
	};

	const remove = ( at: number ) => {
		setRows( ( was ) => was.filter( ( one, index ) => index !== at ) );
		setDirty( true );
		list.removed(
			at < rows.length - 1 ? at : at - 1,
			named( rows[ at ] ),
			undefined,
			undefined
		);
	};

	const save = async () => {
		setBusy( true );
		try {
			await api.patch( saveTo ?? `/forms/${ uid }`, { [ field ]: rows } );
			toast.success( __( 'Saved.', 'cliezoo' ) );
			setDirty( false );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	if ( kinds.isPending ) {
		return <Skeleton className="h-48" />;
	}

	return (
		<section
			aria-label={ __( 'The questions', 'cliezoo' ) }
			className="rounded-lg border border-line bg-surface p-4"
		>
			<div className="mb-3 flex flex-wrap items-center gap-2">
				<h2 className="flex-1 text-sm font-semibold text-fg">
					{ __( 'The questions', 'cliezoo' ) }
				</h2>
				<MenuTrigger>
					<Button
						size="sm"
						icon={ <Plus size={ 15 } aria-hidden="true" /> }
					>
						{ __( 'Add a question', 'cliezoo' ) }
					</Button>
					<Menu onAction={ ( key: unknown ) => add( String( key ) ) }>
						{ types.map( ( one ) => (
							<MenuItem key={ one.id } id={ one.id }>
								{ one.label }
							</MenuItem>
						) ) }
					</Menu>
				</MenuTrigger>
				<Slot name="form.field-palette" variant="chip" />
				<Button
					size="sm"
					variant="primary"
					isDisabled={ busy || ! dirty }
					onPress={ save }
				>
					{ dirty
						? __( 'Save the questions', 'cliezoo' )
						: __( 'Saved', 'cliezoo' ) }
				</Button>
			</div>

			{ dirty && (
				<Alert tone="info">
					{ __(
						'Nothing is saved until you ask for it. Somebody may have this form open right now.',
						'cliezoo'
					) }
				</Alert>
			) }

			{ ! rows.length && (
				<p className="text-sm text-muted">
					{ __(
						'No questions yet. Add the first and the form can be opened.',
						'cliezoo'
					) }
				</p>
			) }

			<ol ref={ list.ref } className="flex flex-col gap-3">
				{ rows.map( ( row, at ) => {
					const kind = types.find( ( one ) => one.id === row.type );
					return (
						<li
							key={ String( row.id ) }
							data-row={ at }
							onDragOver={ ( event ) => {
								if ( null !== dragging ) {
									event.preventDefault();
									setOver( at );
								}
							} }
							onDrop={ ( event ) => {
								event.preventDefault();
								drop( at );
							} }
							className={
								'rounded border p-3 ' +
								( over === at && dragging !== at
									? 'border-accent'
									: 'border-line' )
							}
						>
							<div className="mb-2 flex items-center gap-2">
								<span
									draggable
									onDragStart={ ( event ) => {
										event.dataTransfer.setData(
											'text/plain',
											String( at )
										);
										setDragging( at );
									} }
									onDragEnd={ () => {
										setDragging( null );
										setOver( null );
									} }
									title={ __( 'Drag to move', 'cliezoo' ) }
									aria-hidden="true"
									className="cursor-grab text-subtle"
								>
									<GripVertical size={ 14 } />
								</span>
								<span className="flex-1 text-xs font-medium uppercase text-muted">
									{ kind?.label ?? String( row.type ) }
								</span>
								<span className="flex gap-1">
									<IconButton
										size="sm"
										variant="ghost"
										data-focus="up"
										label={ sprintf(
											/* translators: %d: which question, counting from one. */
											__(
												'Move question %d up',
												'cliezoo'
											),
											at + 1
										) }
										icon={
											<ArrowUp
												size={ 14 }
												aria-hidden="true"
											/>
										}
										onPress={ () => move( at, -1 ) }
									/>
									<IconButton
										size="sm"
										variant="ghost"
										data-focus="down"
										label={ sprintf(
											/* translators: %d: which question, counting from one. */
											__(
												'Move question %d down',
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
										onPress={ () => move( at, 1 ) }
									/>
									{ ! row.locked && (
										<IconButton
											size="sm"
											variant="ghost"
											label={ sprintf(
												/* translators: %d: which question, counting from one. */
												__(
													'Remove question %d',
													'cliezoo'
												),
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
									) }
								</span>
							</div>

							<TextField
								label={
									false === kind?.asks
										? __( 'The words', 'cliezoo' )
										: __( 'The question', 'cliezoo' )
								}
								value={ String( row.label ?? '' ) }
								onChange={ ( said: string ) =>
									change( at, { label: said } )
								}
							/>

							{ false !== kind?.asks && (
								<div className="mt-2 grid gap-2 sm:grid-cols-2">
									<TextField
										label={ __(
											'Faint text in the box',
											'cliezoo'
										) }
										value={ String(
											row.placeholder ?? ''
										) }
										onChange={ ( said: string ) =>
											change( at, { placeholder: said } )
										}
									/>
									<TextField
										label={ __(
											'A word of help underneath',
											'cliezoo'
										) }
										value={ String( row.help ?? '' ) }
										onChange={ ( said: string ) =>
											change( at, { help: said } )
										}
									/>
								</div>
							) }

							{ !! kind?.options && (
								<div className="mt-2 flex flex-col gap-2">
									{ ( ( row.options ?? [] ) as string[] ).map(
										( option, which ) => (
											<TextField
												key={ which }
												label={ sprintf(
													/* translators: %d: which choice, counting from one. */
													__(
														'Choice %d',
														'cliezoo'
													),
													which + 1
												) }
												value={ option }
												onChange={ ( said: string ) =>
													change( at, {
														options: (
															row.options as string[]
														 ).map(
															( one, index ) =>
																index === which
																	? said
																	: one
														),
													} )
												}
											/>
										)
									) }
									<Button
										size="sm"
										variant="ghost"
										icon={
											<Plus
												size={ 14 }
												aria-hidden="true"
											/>
										}
										onPress={ () =>
											change( at, {
												options: [
													...( ( row.options ??
														[] ) as string[] ),
													'',
												],
											} )
										}
									>
										{ __( 'Add a choice', 'cliezoo' ) }
									</Button>
								</div>
							) }

							{ 'file' === row.type && (
								<div className="mt-2 grid gap-2 sm:grid-cols-2">
									<TextField
										label={ __(
											'Types it takes',
											'cliezoo'
										) }
										description={ __(
											'Such as pdf, jpg, docx. Left empty: documents, pictures, spreadsheets, slides, text and zips.',
											'cliezoo'
										) }
										value={ String( row.accept ?? '' ) }
										onChange={ ( said: string ) =>
											change( at, { accept: said } )
										}
									/>
									<TextField
										label={ __(
											'Largest file, in MB',
											'cliezoo'
										) }
										description={ __(
											'Up to 25. Left empty, 10.',
											'cliezoo'
										) }
										type="number"
										value={
											row.max_size
												? String(
														Math.round(
															Number(
																row.max_size
															) / 1048576
														)
													)
												: ''
										}
										onChange={ ( said: string ) =>
											change( at, {
												max_size:
													Math.min(
														25,
														Math.max(
															0,
															Number( said ) || 0
														)
													) * 1048576,
											} )
										}
									/>
								</div>
							) }

							{ false !== kind?.asks && (
								<div className="mt-2">
									<Checkbox
										isSelected={ !! row.required }
										isDisabled={ !! row.locked }
										onChange={ ( yes: boolean ) =>
											change( at, { required: yes } )
										}
									>
										{ __(
											'This has to be answered',
											'cliezoo'
										) }
									</Checkbox>
								</div>
							) }

							{ /* An add-on's own settings for this question: when it is
							     asked, what each answer scores, a grid's rows. */ }
							<Slot
								name="form.question"
								badge={ false }
								props={ {
									question: row,
									questions: rows,
									kind: formKind,
									change: ( patch: Partial< Question > ) =>
										change( at, patch ),
								} }
							/>

							{ false !== kind?.asks &&
								( DEFAULTED.includes( row.type ) ||
									RANGED.includes( row.type ) ||
									!! fills.length ) && (
									<div className="mt-2">
										<Button
											size="sm"
											variant="ghost"
											aria-expanded={ open === row.id }
											icon={
												open === row.id ? (
													<ChevronDown
														size={ 14 }
														aria-hidden="true"
													/>
												) : (
													<ChevronRight
														size={ 14 }
														aria-hidden="true"
													/>
												)
											}
											onPress={ () =>
												setOpen(
													open === row.id
														? null
														: row.id
												)
											}
											// One of these per question: the
											// name says which, and starts with
											// what the button shows.
											aria-label={ sprintf(
												/* translators: 1: "More about this question", 2: the question. */
												__( '%1$s: %2$s', 'cliezoo' ),
												__(
													'More about this question',
													'cliezoo'
												),
												String( row.label ?? '' )
											) }
										>
											{ __(
												'More about this question',
												'cliezoo'
											) }
										</Button>
										{ open === row.id && (
											<div className="mt-2 grid gap-3 sm:grid-cols-2">
												{ DEFAULTED.includes(
													row.type
												) && (
													<TextField
														label={ __(
															'Filled in to start with',
															'cliezoo'
														) }
														value={ String(
															row.default ?? ''
														) }
														onChange={ (
															said: string
														) =>
															change( at, {
																default: said,
															} )
														}
													/>
												) }
												{ RANGED.includes(
													row.type
												) && (
													<>
														<TextField
															label={ __(
																'The smallest answer',
																'cliezoo'
															) }
															type={
																'date' ===
																row.type
																	? 'date'
																	: 'number'
															}
															value={ String(
																row.min ?? ''
															) }
															onChange={ (
																said: string
															) =>
																change( at, {
																	min: said,
																} )
															}
														/>
														<TextField
															label={ __(
																'The largest answer',
																'cliezoo'
															) }
															type={
																'date' ===
																row.type
																	? 'date'
																	: 'number'
															}
															value={ String(
																row.max ?? ''
															) }
															onChange={ (
																said: string
															) =>
																change( at, {
																	max: said,
																} )
															}
														/>
													</>
												) }
												{ !! fills.length && (
													<Select
														label={ __(
															'Fills in',
															'cliezoo'
														) }
														description={ __(
															'Where the answer is written as well as kept with the answers.',
															'cliezoo'
														) }
														selectedKey={
															String(
																row.maps_to ??
																	''
															).replace(
																/^client\./,
																''
															) || 'none'
														}
														onSelectionChange={ (
															key: unknown
														) =>
															change( at, {
																maps_to:
																	'none' ===
																	key
																		? ''
																		: String(
																				key
																			),
															} )
														}
														items={ [
															{
																id: 'none',
																label: __(
																	'Nothing else',
																	'cliezoo'
																),
															},
															...fills,
														] }
													/>
												) }
											</div>
										) }
									</div>
								) }
						</li>
					);
				} ) }
			</ol>
			{ list.status }

			<p className="mt-3 text-xs text-muted">
				{ __(
					'Rewording a question is safe: every answer keeps the question as it was asked, so what has already come in still reads correctly.',
					'cliezoo'
				) }
			</p>
		</section>
	);
}
