/**
 * What somebody sees at /cz/f/{token} and /cz/q/{token}: the questions.
 *
 * No account, nothing to install, and no puzzle to prove they are human — the
 * two checks that keep robots out are a field nobody can see and how long the
 * page was open, neither of which asks the person anything.
 *
 * Every question type the engine allows is answered here. The list is closed
 * for exactly that reason: a question nobody can answer is a form nobody can
 * finish, and the person who meets it is a client, not a developer.
 */
import { useCallback, useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { formatDate, getBoot } from '@cliezoo/data';
import { setAccent } from '../packages/app/appearance';
import { SafeHtml } from '../packages/app/SafeHtml';
import {
	below,
	extrasNow,
	formSent,
	isAsked,
	onRegister,
	questionFor,
	setAsker,
	wordsFor,
	type Answer,
	type Field,
} from './extend';

export type { Field, Answer } from './extend';

/** The tags Forms::thanks_html keeps; the page keeps no more. */
const THANKS_TAGS = [
	'p',
	'br',
	'strong',
	'em',
	'ul',
	'ol',
	'li',
	'blockquote',
	'h3',
	'h4',
	'h5',
	'a',
];

/** Sends one file for one question; resolves to its receipt and name. */
export type Upload = (
	question: string,
	file: File
) => Promise< { receipt: string; name: string } >;

interface Form {
	needs_passcode?: boolean;
	name?: string;
	kind?: string;
	intro?: string;
	fields?: Field[];
	closed?: boolean;
	closes?: string;
	/** Its own look; empty where it takes the workspace's. */
	brand?: { accent?: string; logo?: string; header?: string };
	started?: string;
	/** A questionnaire's answers so far, saved to finish later. */
	draft?: { answers: Record< string, Answer >; saved_at: string } | null;
}

/**
 * Asks the server something about this link.
 *
 * @param path Route below the REST root.
 * @param body What to send.
 */
async function ask< T >(
	path: string,
	body: Record< string, unknown >
): Promise< T > {
	let response: Response;
	try {
		response = await fetch( `${ getBoot().rest.root }${ path }`, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( body ),
		} );
	} catch {
		throw new Error(
			__(
				'This page could not reach the site. Check your connection, then try again.',
				'cliezoo'
			)
		);
	}
	const payload = await response.json().catch( () => null );
	if ( ! response.ok ) {
		throw new Error(
			payload?.message ?? __( 'This link is not available.', 'cliezoo' )
		);
	}
	return ( payload?.data ?? {} ) as T;
}

/**
 * Which form is being asked about: the short address, the link, or
 * the record.
 *
 * @param token  The link's token.
 * @param record The form's uid.
 * @param slug   Its short address, when it is reached by one.
 */
setAsker( ask );

function whose(
	token: string,
	record: string,
	slug = ''
): Record< string, string > {
	if ( slug ) {
		return { slug };
	}
	return record ? { record } : { token };
}

const FIELD_CLASS =
	'mt-1 w-full rounded border border-line-strong bg-surface px-3 py-2 text-sm text-fg';

/**
 * The scores a rating offers: its smallest to its largest, one to five
 * unless the question says otherwise, and ten at most, as the server
 * holds them (D-0202).
 *
 * @param field The question.
 */
export function ratingScale( field: Field ): number[] {
	const low = Math.max( 1, Math.floor( Number( field.min ?? 1 ) || 1 ) );
	const high = Math.min( 10, Math.floor( Number( field.max ?? 5 ) || 5 ) );
	const out: number[] = [];
	for ( let score = low; score <= Math.max( low, high ); score++ ) {
		out.push( score );
	}
	return out;
}

/**
 * The parts of an address, asked for as separate lines.
 */
const ADDRESS = () => [
	{ id: 'line1', label: __( 'Address', 'cliezoo' ) },
	{ id: 'line2', label: __( 'Address, second line', 'cliezoo' ) },
	{ id: 'city', label: __( 'Town or city', 'cliezoo' ) },
	{ id: 'region', label: __( 'County or region', 'cliezoo' ) },
	{ id: 'postcode', label: __( 'Postcode', 'cliezoo' ) },
	{ id: 'country', label: __( 'Country', 'cliezoo' ) },
];

/**
 * Sends a file to the site.
 *
 * @param body What goes with it: the link, the question, the page's age.
 * @param file The file.
 */
async function sendFile(
	body: Record< string, string >,
	file: File
): Promise< { receipt: string; name: string } > {
	const form = new FormData();
	for ( const [ key, value ] of Object.entries( body ) ) {
		form.append( key, value );
	}
	form.append( 'file', file );
	let response: Response;
	try {
		response = await fetch( `${ getBoot().rest.root }public/forms/upload`, {
			method: 'POST',
			body: form,
		} );
	} catch {
		throw new Error(
			__(
				'This page could not reach the site. Check your connection, then try again.',
				'cliezoo'
			)
		);
	}
	const payload = await response.json().catch( () => null );
	if ( ! response.ok ) {
		throw new Error(
			payload?.message ?? __( 'That file could not be sent.', 'cliezoo' )
		);
	}
	return {
		receipt: String( payload?.data?.receipt ?? '' ),
		name: String( payload?.data?.name ?? file.name ),
	};
}

/**
 * A file question: chosen, sent at once, and answered with its receipt.
 *
 * @param root0          Props.
 * @param root0.field    The question.
 * @param root0.id       The input's id.
 * @param root0.value    The receipt so far.
 * @param root0.onChange Told the receipt.
 * @param root0.upload   Sends it; absent on a preview, which sends nothing.
 */
function FileAsk( {
	field,
	id,
	value,
	onChange,
	upload,
}: {
	field: Field;
	id: string;
	value: Answer | undefined;
	onChange: ( answer: Answer ) => void;
	upload?: Upload;
} ) {
	const [ name, setName ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ problem, setProblem ] = useState( '' );
	const accept = String( field.accept ?? '' )
		.split( /[\s,]+/ )
		.filter( Boolean )
		.map( ( one ) => ( one.startsWith( '.' ) ? one : `.${ one }` ) )
		.join( ',' );

	return (
		<div className="mt-1">
			<input
				id={ id }
				type="file"
				accept={ accept || undefined }
				disabled={ ! upload || busy }
				onChange={ async ( event ) => {
					const file = event.target.files?.[ 0 ];
					if ( ! file || ! upload ) {
						return;
					}
					setProblem( '' );
					setBusy( true );
					try {
						const sent = await upload( field.id, file );
						setName( sent.name );
						onChange( sent.receipt );
					} catch ( failure ) {
						setProblem( ( failure as Error ).message );
						onChange( '' );
					} finally {
						setBusy( false );
						event.target.value = '';
					}
				} }
				className="block w-full text-sm text-fg file:me-3 file:rounded file:border file:border-line-strong file:bg-surface file:px-3 file:py-1.5 file:text-sm"
			/>
			{ busy && (
				<p className="mt-1 text-xs text-muted" role="status">
					{ __( 'Sending the file…', 'cliezoo' ) }
				</p>
			) }
			{ ! busy && !! value && !! name && (
				<p className="mt-1 text-xs text-fg" role="status">
					{ sprintf(
						/* translators: %s: a file's name. */
						__( 'Sent: %s', 'cliezoo' ),
						name
					) }
				</p>
			) }
			{ !! problem && (
				<p className="mt-1 text-xs text-danger" role="alert">
					{ problem }
				</p>
			) }
		</div>
	);
}

/**
 * One question, in whatever shape it is asked.
 *
 * @param root0          Props.
 * @param root0.field    The question.
 * @param root0.value    What has been answered so far.
 * @param root0.onChange Called with the new answer.
 * @param root0.upload   Sends a file, where files can be sent.
 * @param root0.form
 */
export function Ask( {
	field,
	value,
	onChange,
	upload,
	form = {},
}: {
	field: Field;
	value: Answer | undefined;
	onChange: ( answer: Answer ) => void;
	upload?: Upload;
	/** The form as the server sent it, for an add-on's own question types. */
	form?: Record< string, unknown >;
} ) {
	const id = `cz-${ field.id }`;
	const label = String( field.label ?? '' );

	// The things that are not questions.
	if ( 'page_break' === field.type ) {
		// Where one page ends and the next begins: its words are the next
		// page's heading.
		return (
			<h2 className="mt-6 border-t border-line pt-4 text-lg font-semibold text-fg first:mt-0 first:border-0 first:pt-0">
				{ label }
			</h2>
		);
	}
	if ( 'heading' === field.type ) {
		return (
			<h2 className="mt-6 text-lg font-semibold text-fg first:mt-0">
				{ label }
			</h2>
		);
	}
	if ( 'description' === field.type ) {
		return (
			<p className="mt-2 whitespace-pre-line text-sm text-muted">
				{ label }
			</p>
		);
	}
	if ( 'hidden' === field.type ) {
		return null;
	}

	const described = field.help ? `${ id }-help` : undefined;
	// A group of choices is named by the question through this, as a label
	// can name only one input.
	const labelled = `${ id }-label`;

	const words = (
		<>
			{ 'long_text' === field.type ? (
				<textarea
					id={ id }
					rows={ 5 }
					required={ !! field.required }
					aria-describedby={ described }
					placeholder={ field.placeholder }
					value={ String( value ?? '' ) }
					onChange={ ( event ) => onChange( event.target.value ) }
					className={ FIELD_CLASS }
				/>
			) : (
				<input
					id={ id }
					type={
						{
							email: 'email',
							phone: 'tel',
							url: 'url',
							number: 'number',
							currency: 'number',
							date: 'date',
							time: 'time',
							datetime: 'datetime-local',
						}[ field.type ] ?? 'text'
					}
					required={ !! field.required }
					aria-describedby={ described }
					placeholder={ field.placeholder }
					min={ field.min }
					max={ field.max }
					value={ String( value ?? '' ) }
					onChange={ ( event ) => onChange( event.target.value ) }
					className={ FIELD_CLASS }
				/>
			) }
		</>
	);

	let asked = words;
	// A type an add-on registered asks itself; this page labels it.
	const Own = questionFor( field.type );
	if ( Own ) {
		asked = (
			<Own
				field={ field }
				value={ value }
				onChange={ onChange }
				id={ id }
				described={ described }
				labelled={ labelled }
				form={ form }
			/>
		);
	}

	if ( 'dropdown' === field.type ) {
		asked = (
			<select
				id={ id }
				required={ !! field.required }
				aria-describedby={ described }
				value={ String( value ?? '' ) }
				onChange={ ( event ) => onChange( event.target.value ) }
				className={ FIELD_CLASS }
			>
				<option value="">{ __( 'Choose one', 'cliezoo' ) }</option>
				{ ( field.options ?? [] ).map( ( option ) => (
					<option key={ option } value={ option }>
						{ option }
					</option>
				) ) }
			</select>
		);
	}

	if ( 'choice' === field.type ) {
		asked = (
			<div
				role="radiogroup"
				aria-labelledby={ labelled }
				aria-describedby={ described }
				aria-required={ !! field.required }
				className="mt-1 flex flex-col gap-2"
			>
				{ ( field.options ?? [] ).map( ( option ) => (
					<label
						key={ option }
						htmlFor={ `${ id }-${ option }` }
						className="flex items-center gap-2 text-sm text-fg"
					>
						<input
							id={ `${ id }-${ option }` }
							type="radio"
							name={ id }
							checked={ option === value }
							onChange={ () => onChange( option ) }
						/>
						{ option }
					</label>
				) ) }
			</div>
		);
	}

	if ( 'checkboxes' === field.type ) {
		const chosen = Array.isArray( value ) ? value : [];
		asked = (
			<div
				role="group"
				aria-labelledby={ labelled }
				aria-describedby={ described }
				className="mt-1 flex flex-col gap-2"
			>
				{ ( field.options ?? [] ).map( ( option ) => (
					<label
						key={ option }
						htmlFor={ `${ id }-${ option }` }
						className="flex items-center gap-2 text-sm text-fg"
					>
						<input
							id={ `${ id }-${ option }` }
							type="checkbox"
							checked={ chosen.includes( option ) }
							onChange={ () =>
								onChange(
									chosen.includes( option )
										? chosen.filter(
												( one ) => one !== option
											)
										: [ ...chosen, option ]
								)
							}
						/>
						{ option }
					</label>
				) ) }
			</div>
		);
	}

	if ( 'rating' === field.type ) {
		asked = (
			<div
				role="radiogroup"
				aria-labelledby={ labelled }
				className="mt-1 flex gap-2"
			>
				{ ratingScale( field ).map( ( score ) => (
					<label
						key={ score }
						htmlFor={ `${ id }-${ score }` }
						className="flex items-center gap-1 text-sm text-fg"
					>
						<input
							id={ `${ id }-${ score }` }
							type="radio"
							name={ id }
							checked={
								String( score ) === String( value ?? '' )
							}
							onChange={ () => onChange( String( score ) ) }
						/>
						{ score }
					</label>
				) ) }
			</div>
		);
	}

	if ( 'consent' === field.type ) {
		return (
			<label
				htmlFor={ id }
				className="mt-4 flex items-start gap-2 text-sm text-fg"
			>
				<input
					id={ id }
					type="checkbox"
					required={ !! field.required }
					checked={ true === value }
					onChange={ ( event ) => onChange( event.target.checked ) }
				/>
				<span>{ label }</span>
			</label>
		);
	}

	if ( 'address' === field.type ) {
		const parts =
			value && 'object' === typeof value && ! Array.isArray( value )
				? ( value as Record< string, string > )
				: {};
		return (
			<fieldset className="mt-4">
				<legend className="text-sm font-medium text-fg">
					{ label }
				</legend>
				<div className="grid gap-2 sm:grid-cols-2">
					{ ADDRESS().map( ( part ) => (
						<label
							key={ part.id }
							htmlFor={ `${ id }-${ part.id }` }
							className="text-xs text-muted"
						>
							{ part.label }
							<input
								id={ `${ id }-${ part.id }` }
								type="text"
								value={ parts[ part.id ] ?? '' }
								onChange={ ( event ) =>
									onChange( {
										...parts,
										[ part.id ]: event.target.value,
									} )
								}
								className={ FIELD_CLASS }
							/>
						</label>
					) ) }
				</div>
			</fieldset>
		);
	}

	if ( 'file' === field.type ) {
		// Sent as soon as it is chosen, and held apart on the site until
		// the answers are sent (FormUploads).
		asked = (
			<FileAsk
				field={ field }
				id={ id }
				value={ value }
				onChange={ onChange }
				upload={ upload }
			/>
		);
	}

	return (
		<div className="mt-4">
			<label
				id={ labelled }
				htmlFor={ id }
				className="text-sm font-medium text-fg"
			>
				{ label }
				{ field.required && (
					<>
						<span className="ms-1 text-danger" aria-hidden="true">
							*
						</span>
						<span className="sr-only">
							{ __( '(required)', 'cliezoo' ) }
						</span>
					</>
				) }
			</label>
			{ asked }
			{ !! field.help && (
				<p id={ described } className="mt-1 text-xs text-muted">
					{ field.help }
				</p>
			) }
		</div>
	);
}

/**
 * The page.
 *
 * One of two things says which form: the token in the address, on the form's
 * own page, or the form's uid, when it is framed in a page of the studio's own.
 * A block saves the uid because a token saved into a page could never be taken
 * back; the server finds the link and the link layer does the rest.
 *
 * @param root0        Props.
 * @param root0.token  The link's token.
 * @param root0.record The form's uid, when it is embedded.
 */
/** The things in a form that are not questions. */
const QUIET = [ 'page_break', 'heading', 'description', 'hidden' ];

/**
 * The answers a form starts with: each question's default, as the studio
 * set it in the builder. Kept and never shown before, so a question given
 * "UK" opened blank.
 *
 * @param fields The form's questions.
 */
export function starting( fields: Field[] ): Record< string, Answer > {
	const out: Record< string, Answer > = {};
	for ( const field of fields ) {
		if (
			field.default &&
			! [ 'hidden', 'heading', 'description' ].includes( field.type )
		) {
			out[ field.id ] = field.default;
		}
	}
	return out;
}

/**
 * The questions in pages, split where a page break is.
 *
 * @param fields The form's questions.
 */
export function paged( fields: Field[] ): Field[][] {
	const out: Field[][] = [ [] ];
	for ( const field of fields ) {
		if ( 'page_break' === field.type && out[ out.length - 1 ].length ) {
			out.push( [] );
		}
		out[ out.length - 1 ].push( field );
	}
	return out;
}

/**
 * Whether an answer is still to be given.
 *
 * @param answer The answer so far.
 */
/**
 * Puts the keyboard on a question, once the page shows it: the one an
 * answer is missing from, or the first of a page just turned to. Without
 * it focus fell to the page itself, and a screen reader started again
 * from the top (WCAG 2.4.3).
 *
 * @param fieldId The question's id.
 */
function focusQuestion( fieldId: string ): void {
	window.setTimeout( () => {
		const control = ( label: Element | null ) =>
			label?.parentElement?.querySelector< HTMLElement >(
				'input:not([type="hidden"]), select, textarea, button, [tabindex]:not([tabindex="-1"])'
			) ?? null;
		// A question a rule hides has no label on the page: the first
		// question shown instead, else the form's heading.
		const target =
			control( document.getElementById( `cz-${ fieldId }-label` ) ) ??
			control( document.querySelector( '[id^="cz-"][id$="-label"]' ) ) ??
			document.querySelector< HTMLElement >( 'h1[tabindex="-1"]' );
		target?.focus();
	}, 0 );
}

function isEmpty( answer: Answer | undefined ): boolean {
	if ( undefined === answer || null === answer || false === answer ) {
		return true;
	}
	if ( Array.isArray( answer ) ) {
		return ! answer.length;
	}
	if ( 'object' === typeof answer ) {
		return ! Object.values( answer ).some(
			( one ) => '' !== String( one ).trim()
		);
	}
	return '' === String( answer ).trim();
}

/**
 * The top of the page: the logo, the form's name and the words before the
 * questions, plain or on a band of the accent. Shared with the form
 * builder's preview, so the preview is this page rather than a picture of it.
 *
 * @param root0           Props.
 * @param root0.name      The form's name.
 * @param root0.intro     The words before the questions.
 * @param root0.logo      This form's own logo; empty takes the workspace's.
 * @param root0.banner    Whether it sits on a band of the accent.
 * @param root0.accent    A colour for the band, where the page's accent is not it.
 * @param root0.focusable Whether it is the page's heading, focused on arrival.
 */
export function FormHeading( {
	name,
	intro,
	logo,
	banner,
	accent,
	focusable = false,
}: {
	name: string;
	intro: string;
	logo: string;
	banner: boolean;
	accent?: string;
	focusable?: boolean;
} ) {
	const picture = logo || getBoot().branding.logo || '';
	const Title = focusable ? 'h1' : 'p';
	return (
		<header
			className={
				banner
					? 'bg-accent px-6 py-7 text-accent-contrast sm:px-8 sm:py-8'
					: 'border-b border-line px-6 pb-6 pt-6 sm:px-8 sm:pt-8'
			}
			style={ banner && accent ? { backgroundColor: accent } : undefined }
		>
			{ !! picture && (
				<div
					className={
						banner
							? 'mb-5 inline-flex rounded-lg bg-white px-2 py-1.5'
							: 'mb-5 inline-flex'
					}
				>
					<img
						src={ picture }
						alt={ String( getBoot().branding.logoAlt ?? '' ) }
						className="max-h-10 max-w-[10rem] object-contain"
					/>
				</div>
			) }
			<Title
				tabIndex={ focusable ? -1 : undefined }
				className={ `text-2xl font-bold leading-tight sm:text-3xl ${
					banner ? '' : 'text-fg'
				}` }
			>
				{ name }
			</Title>
			{ !! intro && (
				<p
					className={ `mt-2 max-w-prose whitespace-pre-line text-base leading-relaxed ${
						banner ? 'opacity-90' : 'text-muted'
					}` }
				>
					{ intro }
				</p>
			) }
		</header>
	);
}

/**
 * What the page says once it is sent. Shared with the form builder's
 * preview, so the preview is this page rather than a picture of it.
 *
 * @param root0        Props.
 * @param root0.thanks The words, as the server keeps them.
 */
export function Thanks( { thanks }: { thanks: string } ) {
	return (
		<div className="w-full max-w-lg rounded-xl border border-line bg-raised p-8 text-center">
			<h1 className="text-lg font-semibold text-fg">
				{ __( 'Sent', 'cliezoo' ) }
			</h1>
			{ /* Formatted where it was written so: the server keeps only
			safe tags (Forms::thanks_html), and the page cleans it again to
			the same list (G-0474). Plain words stay plain. */ }
			{ thanks.includes( '<' ) ? (
				<SafeHtml
					html={ thanks }
					tags={ THANKS_TAGS }
					attrs={ [ 'href', 'target', 'rel', 'start' ] }
					className="mt-2 text-start text-sm text-fg [&_a]:text-accent-fg [&_a]:underline [&_ol]:list-decimal [&_ol]:ps-5 [&_p]:mb-2 [&_ul]:list-disc [&_ul]:ps-5"
				/>
			) : (
				<p className="mt-2 whitespace-pre-line text-sm text-fg">
					{ thanks }
				</p>
			) }
		</div>
	);
}

export default function FormPage( {
	token = '',
	record = '',
	slug = '',
}: {
	token?: string;
	record?: string;
	/** The page's short address, when it is reached by one. */
	slug?: string;
} ) {
	const [ form, setForm ] = useState< Form | null >( null );
	const [ passcode, setPasscode ] = useState( '' );
	const [ answers, setAnswers ] = useState< Record< string, Answer > >( {} );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ thanks, setThanks ] = useState( '' );
	// When the answers so far were last kept, to finish later.
	const [ keptAt, setKeptAt ] = useState( '' );
	// A long form is asked a page at a time; the answers are kept across
	// pages and sent together.
	const [ page, setPage ] = useState( 0 );
	// Values an add-on sends with the answers (a CAPTCHA's answer, say).
	const [ extras, setExtras ] = useState< Record< string, string > >( {} );

	const load = useCallback(
		async ( code = '' ) => {
			setError( '' );
			try {
				const read = await ask< Form >( 'public/forms', {
					...whose( token, record, slug ),
					passcode: code,
					extras: extrasNow(),
				} );
				setForm( read );
				setAccent( read.brand?.accent );
				// Picked up where they left off, or from the defaults.
				if ( read.draft?.answers ) {
					setAnswers( read.draft.answers );
					setKeptAt( read.draft.saved_at );
				} else {
					setAnswers( starting( read.fields ?? [] ) );
				}
			} catch ( failure ) {
				setError( ( failure as Error ).message );
			}
		},
		[ token, record, slug ]
	);

	useEffect( () => {
		load();
	}, [ load ] );

	// An add-on's script may run after this page first drew: drawn again
	// with it, and opened again when it has something to send as it opens.
	const [ , redraw ] = useState( 0 );
	useEffect( () => {
		let sent = JSON.stringify( extrasNow() );
		return onRegister( () => {
			redraw( ( n ) => n + 1 );
			const now = JSON.stringify( extrasNow() );
			if ( now !== sent ) {
				sent = now;
				load( passcode );
			}
		} );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- Once; the passcode is read when it is needed.
	}, [ load ] );

	// The questions asked now, given the answers so far (every one, unless an
	// add-on's rule says otherwise), with earlier answers put into their words.
	const all = form?.fields ?? [];
	const shown = all
		.filter( ( field ) => isAsked( field, answers, all ) )
		.map( ( field ) => ( {
			...field,
			label: wordsFor( String( field.label ?? '' ), answers, all ),
			...( field.help
				? { help: wordsFor( String( field.help ), answers, all ) }
				: {} ),
		} ) );

	const send = async () => {
		setBusy( true );
		setError( '' );
		try {
			const said = await ask< { thanks?: string; go_to?: string } >(
				'public/forms/answer',
				{
					...whose( token, record, slug ),
					passcode,
					// Only what was asked: a question an add-on's rule hid is not
					// answered, whatever was typed in it before.
					answers: Object.fromEntries(
						Object.entries( answers ).filter( ( [ id ] ) =>
							shown.some( ( field ) => field.id === id )
						)
					),
					extras: { ...extrasNow(), ...extras },
					started: form?.started ?? '',
					// The field nobody can see. Left empty by anybody with
					// eyes, filled in by anything reading the markup.
					website: '',
				}
			);
			if ( form ) {
				formSent( form as unknown as Record< string, unknown > );
			}
			if ( said.go_to ) {
				window.location.href = said.go_to;
				return;
			}
			setThanks(
				said.thanks ||
					__( 'Thank you — that has been sent.', 'cliezoo' )
			);
		} catch ( failure ) {
			setError( ( failure as Error ).message );
		} finally {
			setBusy( false );
		}
	};

	const keep = async () => {
		setBusy( true );
		setError( '' );
		try {
			const said = await ask< { saved_at: string } >(
				'public/forms/progress',
				{
					...whose( token, record, slug ),
					passcode,
					answers,
				}
			);
			setKeptAt( said.saved_at );
		} catch ( failure ) {
			setError( ( failure as Error ).message );
		} finally {
			setBusy( false );
		}
	};

	if ( error && ! form ) {
		return (
			<div className="max-w-md rounded-xl border border-line bg-raised p-8 text-center">
				<h1 className="text-lg font-semibold text-fg">
					{ __( 'This form is not available', 'cliezoo' ) }
				</h1>
				<p className="mt-2 text-sm text-muted">{ error }</p>
			</div>
		);
	}

	if ( ! form ) {
		return (
			<p className="text-sm text-muted">
				{ __( 'Loading…', 'cliezoo' ) }
			</p>
		);
	}

	if ( form.needs_passcode ) {
		return (
			<form
				className="w-full max-w-sm rounded-xl border border-line bg-raised p-6"
				onSubmit={ ( event ) => {
					event.preventDefault();
					load( passcode );
				} }
			>
				<h1 className="text-lg font-semibold text-fg">
					{ __( 'This form has a passcode', 'cliezoo' ) }
				</h1>
				<label
					htmlFor="cz-passcode"
					className="mt-4 block text-sm font-medium text-fg"
				>
					{ __( 'Passcode', 'cliezoo' ) }
				</label>
				<input
					id="cz-passcode"
					type="text"
					value={ passcode }
					onChange={ ( event ) => setPasscode( event.target.value ) }
					className={ FIELD_CLASS }
				/>
				<button
					type="submit"
					className="mt-4 rounded bg-accent px-4 py-2 text-sm font-medium text-accent-contrast"
				>
					{ __( 'Open it', 'cliezoo' ) }
				</button>
				{ !! error && (
					<p role="alert" className="mt-3 text-sm text-danger">
						{ error }
					</p>
				) }
			</form>
		);
	}

	if ( thanks ) {
		return <Thanks thanks={ thanks } />;
	}

	const pages = paged( shown ).filter(
		// A page whose every question a rule hid is skipped.
		( one, at ) =>
			0 === at || one.some( ( field ) => ! QUIET.includes( field.type ) )
	);
	return (
		<div className="w-full max-w-2xl overflow-hidden rounded-xl border border-line bg-raised">
			<FormHeading
				name={ String( form.name ?? '' ) }
				intro={ String( form.intro ?? '' ) }
				logo={ form.brand?.logo ?? '' }
				banner={ 'banner' === form.brand?.header }
				focusable
			/>
			<div className="px-6 pb-6 pt-6 sm:px-8 sm:pb-8">
				{ form.closed && (
					<p className="rounded border border-line bg-surface p-4 text-sm text-fg">
						{ form.closes
							? sprintf(
									/* translators: %s: a date. */
									__(
										'This closed on %s and is not taking answers. Get in touch and somebody will help.',
										'cliezoo'
									),
									formatDate( String( form.closes ) )
								)
							: __(
									'This is not taking answers at the moment. Get in touch and somebody will help.',
									'cliezoo'
								) }
					</p>
				) }

				{ ! form.closed && (
					<form
						onSubmit={ ( event ) => {
							event.preventDefault();
							send();
						} }
					>
						{ pages.length > 1 && (
							<p
								role="status"
								className="mb-4 text-xs text-muted"
							>
								{ sprintf(
									/* translators: 1: this page, 2: how many pages. */
									__( 'Page %1$d of %2$d', 'cliezoo' ),
									page + 1,
									pages.length
								) }
							</p>
						) }
						{ ( pages[ page ] ?? [] ).map( ( field ) => (
							<Ask
								key={ field.id }
								field={ field }
								form={ form as Record< string, unknown > }
								value={ answers[ field.id ] }
								onChange={ ( answer ) =>
									setAnswers( ( was ) => ( {
										...was,
										[ field.id ]: answer,
									} ) )
								}
								upload={ ( question, file ) =>
									sendFile(
										{
											...whose( token, record, slug ),
											passcode,
											question,
											started: form?.started ?? '',
										},
										file
									)
								}
							/>
						) ) }

						{ below().map( ( Below, at ) => (
							<Below
								key={ at }
								form={ form as Record< string, unknown > }
								answers={ answers }
								setExtra={ ( key, value ) =>
									setExtras( ( was ) => ( {
										...was,
										[ key ]: value,
									} ) )
								}
								say={ setError }
								last={ page >= pages.length - 1 }
								link={ {
									...whose( token, record, slug ),
									passcode,
								} }
								started={ String( form?.started ?? '' ) }
							/>
						) ) }

						{ !! error && (
							<p
								role="alert"
								className="mt-4 rounded border border-danger p-3 text-sm text-danger"
							>
								{ error }
							</p>
						) }

						{ page > 0 && (
							<button
								type="button"
								onClick={ () => {
									setError( '' );
									setPage( page - 1 );
									const first = (
										pages[ page - 1 ] ?? []
									).find(
										( field ) =>
											! QUIET.includes( field.type )
									);
									if ( first ) {
										focusQuestion( first.id );
									}
								} }
								className="me-3 mt-6 rounded border border-line px-4 py-2 text-sm font-medium text-fg"
							>
								{ __( 'Back', 'cliezoo' ) }
							</button>
						) }
						{ page < pages.length - 1 ? (
							<button
								// Its own element, never the Send button re-used: a
								// button turned into Send while it is being pressed
								// sends the form before the last page is seen.
								key="next"
								type="button"
								onClick={ () => {
									// What this page needs is asked for here,
									// rather than at the end, pages later.
									const missing = (
										pages[ page ] ?? []
									).find(
										( field ) =>
											field.required &&
											isEmpty( answers[ field.id ] )
									);
									if ( missing ) {
										setError(
											sprintf(
												/* translators: %s: a question. */
												__(
													'"%s" is needed before going on.',
													'cliezoo'
												),
												String( missing.label ?? '' )
											)
										);
										focusQuestion( missing.id );
										return;
									}
									setError( '' );
									setPage( page + 1 );
									const first = (
										pages[ page + 1 ] ?? []
									).find(
										( field ) =>
											! QUIET.includes( field.type )
									);
									if ( first ) {
										focusQuestion( first.id );
									}
								} }
								className="mt-6 rounded bg-accent px-4 py-2 text-sm font-medium text-accent-contrast"
							>
								{ __( 'Next', 'cliezoo' ) }
							</button>
						) : (
							<button
								key="send"
								type="submit"
								disabled={ busy }
								className="mt-6 rounded bg-accent px-4 py-2 text-sm font-medium text-accent-contrast disabled:opacity-50"
							>
								{ busy
									? __( 'Sending…', 'cliezoo' )
									: __( 'Send this', 'cliezoo' ) }
							</button>
						) }
						{ 'questionnaire' === form.kind && !! token && (
							<button
								type="button"
								disabled={ busy }
								onClick={ keep }
								className="ms-3 mt-6 rounded border border-line px-4 py-2 text-sm font-medium text-fg disabled:opacity-50"
							>
								{ __( 'Save and finish later', 'cliezoo' ) }
							</button>
						) }
						{ !! keptAt && (
							<p
								role="status"
								className="mt-3 text-sm text-muted"
							>
								{ sprintf(
									/* translators: %s: when the answers were saved. */
									__(
										'Your answers so far were saved %s. Open this same link again to carry on.',
										'cliezoo'
									),
									new Date( keptAt ).toLocaleString()
								) }
							</p>
						) }
					</form>
				) }
			</div>
		</div>
	);
}
