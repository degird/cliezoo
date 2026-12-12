/**
 * What an add-on may add to a public form or document page, registered on
 * `window.cliezooPublic` by a script of its own that the page loads after
 * this one. Nothing here does anything until something is registered: a
 * question type this page does not know is otherwise asked as words, and
 * every question is asked.
 *
 * What is decided here is only what the page shows. The server checks the
 * answers again, question by question, whatever the page sent.
 */
import type { ComponentType } from 'react';
import type { QuantityProps } from '../packages/app/documents/Drawn';

/** One question, as the server sends it. */
export type Field = {
	id: string;
	type: string;
	label?: string;
	placeholder?: string;
	help?: string;
	required?: boolean;
	options?: string[];
	/** A number, or for a date question the earliest and latest days (Y-m-d). */
	min?: number | string;
	max?: number | string;
	default?: string;
	/** For a file: the extensions it takes, as the form says them. */
	accept?: string;
	max_size?: number;
	/** Anything an add-on keeps on its own questions. */
	[ key: string ]: unknown;
};

export type Answer =
	string | string[] | boolean | number | Record< string, string | number >;

/** What a question of an add-on's type is given. */
export interface QuestionProps {
	field: Field;
	value: Answer | undefined;
	onChange: ( answer: Answer ) => void;
	/** The input's id, which the page's label points at. */
	id: string;
	/** The id of its help text, when it has some. */
	described?: string;
	/**
	 * The id of the question's own label, for a group of inputs to be named
	 * by (aria-labelledby): a label names only one input.
	 */
	labelled?: string;
	/** The form as the server sent it (an add-on's own data included). */
	form: Record< string, unknown >;
}

/** What is given to something shown under the questions. */
export interface BelowProps {
	form: Record< string, unknown >;
	answers: Record< string, Answer >;
	/** Sets a value sent with the answers, for the add-on (`extras`). */
	setExtra: ( key: string, value: string ) => void;
	/** Says something to the person, as the page's own messages do. */
	say: ( message: string ) => void;
	/** Whether this is the last page, where the answers are sent from. */
	last: boolean;
	/** Which form this is (token, record or slug) and its passcode, as the page's own calls send them. */
	link: Record< string, string >;
	/** The page's signed age, as the page's own calls send it. */
	started: string;
}

/**
 * What a whole page an add-on draws is given (a booking page, Cliezoo
 * Pro's): which one, as the address says, and where the site answers.
 */
export interface PageProps {
	token?: string;
	/** The record's uid, when the page is framed in one of the site's pages. */
	record?: string;
	/** Its short address, when it is reached by one. */
	slug?: string;
	/** The REST root the page's calls go to. */
	root: string;
	/** The workspace's look, as its Branding settings say it (logo, name). */
	brand?: { logo?: string; name?: string };
}

interface Registered {
	/** Whole pages, by kind (`booking`). */
	pages: Record< string, ComponentType< PageProps > >;
	questions: Record< string, ComponentType< QuestionProps > >;
	asked: Array<
		(
			field: Field,
			answers: Record< string, Answer >,
			fields: Field[]
		) => boolean
	>;
	words: Array<
		(
			text: string,
			answers: Record< string, Answer >,
			fields: Field[]
		) => string
	>;
	below: Array< ComponentType< BelowProps > >;
	extras: Array< () => Record< string, string > >;
	/** Told when a form's answers have been sent (an add-on's analytics, say). */
	sent: Array< ( form: Record< string, unknown > ) => void >;
	/** On a document page: how a priced row's quantity is drawn, where the client may change it. */
	quantity?: ComponentType< QuantityProps >;
}

const registered: Registered = {
	pages: {},
	questions: {},
	asked: [],
	words: [],
	below: [],
	extras: [],
	sent: [],
};

/**
 * Adds to the page.
 *
 * @param more What to add.
 */
const listeners = new Set< () => void >();

/**
 * Hears when something is added, so a page drawn before an add-on's script
 * ran is drawn again with it.
 *
 * @param listener Told after each registration.
 * @return Stops listening.
 */
export function onRegister( listener: () => void ): () => void {
	listeners.add( listener );
	return () => listeners.delete( listener );
}

function register( more: Partial< Registered > ): void {
	Object.assign( registered.pages, more.pages ?? {} );
	Object.assign( registered.questions, more.questions ?? {} );
	registered.asked.push( ...( more.asked ?? [] ) );
	registered.words.push( ...( more.words ?? [] ) );
	registered.below.push( ...( more.below ?? [] ) );
	registered.extras.push( ...( more.extras ?? [] ) );
	registered.sent.push( ...( more.sent ?? [] ) );
	registered.quantity = more.quantity ?? registered.quantity;
	listeners.forEach( ( listener ) => listener() );
}

/** Asks the site something, as the page's own calls do; set by the page. */
let asker: < T >(
	path: string,
	body: Record< string, unknown >
) => Promise< T > = () => Promise.reject( new Error( 'Not ready.' ) );

/**
 * The page hands over how it reaches the site.
 *
 * @param ask The page's own fetch helper.
 */
export function setAsker( ask: typeof asker ): void {
	asker = ask;
}

/** The page as the server last sent it (a document page's), for an add-on. */
let shown: Record< string, unknown > | null = null;
const watchers = new Set< ( page: Record< string, unknown > ) => void >();

/**
 * The page hands over what the server sent, each time it is loaded.
 *
 * @param page What the server sent.
 */
export function setPage( page: Record< string, unknown > ): void {
	shown = page;
	watchers.forEach( ( watcher ) => watcher( page ) );
}

/**
 * Hears each time the page is loaded; told at once when it already has been.
 *
 * @param watcher Told the page.
 * @return Stops listening.
 */
function onPage(
	watcher: ( page: Record< string, unknown > ) => void
): () => void {
	watchers.add( watcher );
	if ( shown ) {
		watcher( shown );
	}
	return () => watchers.delete( watcher );
}

declare global {
	interface Window {
		cliezooPublic?: {
			register: typeof register;
			ask: typeof asker;
			onPage: typeof onPage;
		};
	}
}
window.cliezooPublic = {
	register,
	ask: ( path, body ) => asker( path, body ),
	onPage,
};

/**
 * An add-on's own question type, if one was registered for this type.
 * @param type
 */
export const questionFor = (
	type: string
): ComponentType< QuestionProps > | undefined => registered.questions[ type ];

/**
 * A whole page of an add-on's, if one was registered for this kind.
 *
 * @param kind The kind of page (`booking`).
 */
export const pageFor = (
	kind: string
): ComponentType< PageProps > | undefined => registered.pages[ kind ];

/**
 * Whether a question is asked, given the answers so far.
 *
 * @param field   The question.
 * @param answers The answers so far.
 * @param fields  Every question.
 */
export const isAsked = (
	field: Field,
	answers: Record< string, Answer >,
	fields: Field[]
): boolean =>
	registered.asked.every( ( one ) => one( field, answers, fields ) );

/**
 * Words as they are shown, earlier answers put in where an add-on says.
 *
 * @param text    The words.
 * @param answers The answers so far.
 * @param fields  Every question.
 */
export const wordsFor = (
	text: string,
	answers: Record< string, Answer >,
	fields: Field[]
): string =>
	registered.words.reduce(
		( said, one ) => one( said, answers, fields ),
		text
	);

/** What is shown under the questions. */
export const below = (): Array< ComponentType< BelowProps > > =>
	registered.below;

/** How a priced row's quantity is drawn where the client may change it, if an add-on says. */
export const quantityEditor = (): ComponentType< QuantityProps > | undefined =>
	registered.quantity;

/** The values the add-ons send with the page, as it opens. */
export const extrasNow = (): Record< string, string > =>
	registered.extras.reduce(
		( all, one ) => ( { ...all, ...one() } ),
		{} as Record< string, string >
	);

/**
 * Tells the add-ons a form's answers have been sent. One that fails does
 * not stop the page thanking the person.
 *
 * @param form The form as the server sent it.
 */
export const formSent = ( form: Record< string, unknown > ): void =>
	registered.sent.forEach( ( one ) => {
		try {
			one( form );
		} catch {
			// An add-on's own business.
		}
	} );
