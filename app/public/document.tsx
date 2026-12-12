/**
 * What a client sees at /cz/d/{token}: the document, and the two buttons.
 *
 * This is the page the whole engine exists for, and the only one a client
 * will ever judge a studio by. So it draws the frozen copy — the words that
 * were sent, not the working document — and it asks for nothing before it
 * shows them: no account, no password, nothing to install.
 *
 * Accepting is a decision, so it asks who is making it. Declining asks why,
 * because a studio that knows it lost on price learns something and a studio
 * that hears nothing does not.
 */
import { useCallback, useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import {
	formatDate,
	formatMoney,
	getBoot,
	saveSent,
	type SentFile,
} from '@cliezoo/data';
import { Drawn, pickedRows, type Block } from '../packages/app/documents/Drawn';
import { SignHere, readyToSign, type Way } from './SignHere';
import { Questions, type Said } from './Questions';
import { onRegister, quantityEditor, setAsker, setPage } from './extend';
import { FillField, type Filled } from './FillField';

interface Signing {
	name?: string;
	role?: string;
	status?: string;
	others?: Array< { name?: string; status?: string } >;
	/** Whether they confirm who they are with a code sent to their email. */
	verify?: boolean;
	/** Where the code goes: their email, or (sent another way) their phone. */
	code_to?: 'email' | 'phone';
}

interface Doc {
	needs_passcode?: boolean;
	/** False when the studio answers it off the page. */
	can_answer?: boolean;
	/** Where to pay the deposit, when accepting asked for it there and then. */
	pay_url?: string;
	/** Present when this link is somebody's own, to sign with. */
	signing?: Signing;
	kind?: string;
	number?: string;
	name?: string;
	status?: string;
	value?: number;
	currency?: string;
	blocks?: Block[];
	footer?: string;
	terms?: string;
	notes?: string;
	expires_on?: string;
	answered?: boolean;
	/** An agreement signed elsewhere is the file itself, not blocks. */
	external?: boolean;
	file?: { name: string; url: string; size: number } | null;
	signed_at?: string;
	/** What the client asked on this page, and the studio's answers. */
	questions?: Said[];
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

setAsker( ask );

/**
 * How a signer is asked for their code, by where it goes.
 *
 * @param to email or phone.
 */
function codeAsk( to: Signing[ 'code_to' ] ): string {
	return 'phone' === to
		? __(
				'To sign, confirm it is you with a code sent to your phone by text message.',
				'cliezoo'
			)
		: __(
				'To sign, confirm it is you with a code sent to your email.',
				'cliezoo'
			);
}

/**
 * The button that sends the code, by where it goes.
 *
 * @param to email or phone.
 */
function codeButton( to: Signing[ 'code_to' ] ): string {
	return 'phone' === to
		? __( 'Text me a code', 'cliezoo' )
		: __( 'Email me a code', 'cliezoo' );
}

/**
 * What is said about the file a document is: signed, signed elsewhere, or
 * the PDF the reader is about to fill in and sign.
 *
 * @param doc           The document.
 * @param doc.external  Signed elsewhere and filed here.
 * @param doc.signed_at When it was signed, if it was.
 */
function aboutTheFile( doc: { external?: unknown; signed_at?: unknown } ) {
	if ( doc.signed_at ) {
		return sprintf(
			/* translators: %s: the day it was signed. */
			__( 'Signed on %s.', 'cliezoo' ),
			formatDate( String( doc.signed_at ) )
		);
	}
	return doc.external
		? __( 'This agreement was signed away from here.', 'cliezoo' )
		: __(
				'Read it first. What you fill in and sign below is written onto this file, and you are sent the signed copy.',
				'cliezoo'
			);
}

/**
 * What a signer's state is called.
 *
 * @param status pending, signed or declined.
 */
function stateOf( status: string ): string {
	if ( 'signed' === status ) {
		return __( 'signed', 'cliezoo' );
	}
	if ( 'declined' === status ) {
		return __( 'declined', 'cliezoo' );
	}
	return __( 'waiting', 'cliezoo' );
}

/**
 * What the form asking for a decision is called.
 *
 * @param saying  accepted or declined.
 * @param signing Whether this is a signature rather than an acceptance.
 */
function heading( saying: string, signing: boolean ): string {
	if ( 'accepted' !== saying ) {
		return __( 'Letting them know', 'cliezoo' );
	}
	return signing
		? __( 'Signing this', 'cliezoo' )
		: __( 'Accepting this', 'cliezoo' );
}

/**
 * What the button that finishes it says.
 *
 * @param saying  accepted or declined.
 * @param signing Whether this is a signature rather than an acceptance.
 */
function confirmLabel( saying: string, signing: boolean ): string {
	if ( 'accepted' !== saying ) {
		return __( 'Send that', 'cliezoo' );
	}
	return signing ? __( 'Sign it', 'cliezoo' ) : __( 'Accept it', 'cliezoo' );
}

/**
 * The page.
 *
 * @param root0         Props.
 * @param root0.token   The link's token.
 * @param root0.signing Whether this link is somebody's own, to sign with.
 */
export default function DocumentPage( {
	token,
	signing,
}: {
	token: string;
	signing?: boolean;
} ) {
	const [ doc, setDoc ] = useState< Doc | null >( null );
	const [ passcode, setPasscode ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ gone, setGone ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ saying, setSaying ] = useState< '' | 'accepted' | 'declined' >(
		''
	);
	const [ name, setName ] = useState( '' );
	// How this person is signing, and the drawing or image when there is one.
	const [ way, setWay ] = useState< Way >( 'typed' );
	const [ mark, setMark ] = useState( '' );
	const [ email, setEmail ] = useState( '' );
	const [ why, setWhy ] = useState( '' );
	// What they write into the fields, and beside a signature.
	const [ filled, setFilled ] = useState< Filled >( {} );
	const [ title, setTitle ] = useState( '' );
	const [ company, setCompany ] = useState( '' );
	// The code sent to a signer, and where it went, when one is asked for.
	const [ signCode, setSignCode ] = useState( '' );
	const [ codeSent, setCodeSent ] = useState( '' );
	const [ told, setTold ] = useState( '' );
	// What the client has put in and chosen, by block: the extras they
	// ticked and, of alternatives, the one they picked.
	// Keyed by where each block stands among all of them (`position`), which
	// is how the site reads them back.
	const [ picks, setPicks ] = useState< Record< number, number[] > >( {} );
	// The quantities they changed, by block and row, where an add-on lets them.
	const [ amounts, setAmounts ] = useState<
		Record< number, Record< number, number > >
	>( {} );
	const [ , redraw ] = useState( 0 );
	useEffect( () => onRegister( () => redraw( ( n ) => n + 1 ) ), [] );
	useEffect( () => {
		if ( doc ) {
			setPage( doc as Record< string, unknown > );
		}
	}, [ doc ] );

	const load = useCallback(
		async ( code: string ) => {
			setBusy( true );
			setError( '' );
			try {
				setDoc(
					await ask< Doc >(
						signing ? 'public/sign' : 'public/documents',
						{ token, passcode: code }
					)
				);
			} catch ( failure ) {
				if ( code ) {
					setError( ( failure as Error ).message );
				} else {
					setGone( ( failure as Error ).message );
				}
			} finally {
				setBusy( false );
			}
		},
		[ token, signing ]
	);

	useEffect( () => {
		load( '' );
	}, [ load ] );

	// Signing is its own act with its own evidence, so it is its own route
	// rather than a kind of "accepted".
	const signIt = async ( yes: boolean ) => {
		setBusy( true );
		setError( '' );
		try {
			if ( yes ) {
				await ask( 'public/sign/done', {
					token,
					passcode,
					way,
					name,
					data: mark,
					code: signCode,
					title,
					company,
					fields: filled,
				} );
				setTold(
					__(
						'Signed — thank you. The sender has been told.',
						'cliezoo'
					)
				);
			} else {
				await ask( 'public/sign/refuse', {
					token,
					passcode,
					reason: why,
				} );
				setTold( __( 'Thank you for letting them know.', 'cliezoo' ) );
			}
			setSaying( '' );
			await load( passcode );
		} catch ( failure ) {
			setError( ( failure as Error ).message );
		} finally {
			setBusy( false );
		}
	};

	const answer = async () => {
		setBusy( true );
		setError( '' );
		try {
			const said = await ask< Doc >( 'public/documents/answer', {
				token,
				passcode,
				said: saying,
				name,
				email,
				reason: why,
				...( 'accepted' === saying && Object.keys( picks ).length
					? { choices: picks }
					: {} ),
				...( 'accepted' === saying && Object.keys( amounts ).length
					? { quantities: amounts }
					: {} ),
				...( 'accepted' === saying ? { fields: filled } : {} ),
			} );
			setDoc( said );
			setSaying( '' );
			setTold(
				'accepted' === said.status
					? __( 'Thank you — the sender has been told.', 'cliezoo' )
					: __( 'Thank you for letting them know.', 'cliezoo' )
			);
		} catch ( failure ) {
			setError( ( failure as Error ).message );
		} finally {
			setBusy( false );
		}
	};

	/**
	 * Whether this reader fills a field: theirs, unfilled, and while the
	 * document is still theirs to answer or to sign.
	 *
	 * @param block The block.
	 */
	const canFill = ( block: Block ): boolean =>
		'field' === block.type &&
		undefined === block.value &&
		( ! block.role ||
			block.role === ( doc?.signing ? doc.signing.role : 'client' ) ) &&
		( doc?.signing
			? 'pending' === doc.signing.status
			: ! doc?.answered && false !== doc?.can_answer );

	// What a signature block on the signer's side asks them to write beside it.
	const asked = ( doc?.blocks ?? [] )
		.filter(
			( block ) =>
				'signature' === block.type &&
				( ! block.role || block.role === doc?.signing?.role )
		)
		.flatMap( ( block ) => ( block.ask ?? [] ) as string[] );

	if ( gone ) {
		return (
			<div className="max-w-sm rounded-xl border border-line bg-raised p-8 text-center shadow-md">
				<h1 className="text-lg font-semibold text-fg">
					{ __( 'This link is not available', 'cliezoo' ) }
				</h1>
				<p className="mt-2 text-sm text-muted">{ gone }</p>
			</div>
		);
	}

	if ( doc?.needs_passcode ) {
		return (
			<form
				className="w-full max-w-sm rounded-xl border border-line bg-raised p-6 shadow-md"
				onSubmit={ ( event ) => {
					event.preventDefault();
					load( passcode );
				} }
			>
				<h1 className="text-lg font-semibold text-fg">
					{ __( 'This document has a passcode', 'cliezoo' ) }
				</h1>
				<label
					className="mt-4 block text-sm text-muted"
					htmlFor="cliezoo-passcode"
				>
					{ __( 'Passcode', 'cliezoo' ) }
				</label>
				<input
					id="cliezoo-passcode"
					type="password"
					value={ passcode }
					onChange={ ( event ) => setPasscode( event.target.value ) }
					className="mt-1 w-full rounded border border-line-strong bg-bg px-3 py-2 text-sm text-fg"
				/>
				{ !! error && (
					<p role="alert" className="mt-2 text-sm text-danger">
						{ error }
					</p>
				) }
				<button
					type="submit"
					disabled={ busy }
					className="mt-4 w-full rounded bg-accent px-3 py-2 text-sm font-medium text-accent-contrast"
				>
					{ __( 'Open it', 'cliezoo' ) }
				</button>
			</form>
		);
	}

	if ( ! doc ) {
		return (
			<p className="text-sm text-muted" aria-live="polite">
				{ __( 'Opening…', 'cliezoo' ) }
			</p>
		);
	}

	const money = String( doc.currency ?? '' );
	const over = 'expired' === doc.status;
	// Called off by the sender: nothing here can be answered or signed any
	// more, and the page says so rather than offering buttons that refuse.
	const off = 'void' === doc.status;
	// Signed, ran, and brought to an end by the sender.
	const ended = 'terminated' === doc.status;

	return (
		<article className="cz-print w-full max-w-3xl rounded-xl border border-line bg-raised p-6 shadow-md sm:p-10">
			<header className="flex flex-wrap items-baseline justify-between gap-2 border-b border-line pb-4">
				<div>
					<h1 className="text-xl font-semibold text-fg">
						{ String( doc.name ?? '' ) }
					</h1>
					<p className="mt-1 text-xs text-muted">
						{ String( doc.number ?? '' ) }
					</p>
				</div>
				{ 'number' === typeof doc.value && doc.value > 0 && (
					<p className="text-lg font-semibold tabular-nums text-fg">
						{ formatMoney( doc.value, money ) }
					</p>
				) }
			</header>

			{ !! doc.expires_on && ! doc.answered && (
				<p
					className={ `mt-4 rounded border p-3 text-sm ${
						over
							? 'border-danger text-danger'
							: 'border-line text-muted'
					}` }
					role={ over ? 'alert' : undefined }
				>
					{ over
						? sprintf(
								/* translators: %s: a date. */
								__(
									'This closed on %s. Ask the sender for a new one.',
									'cliezoo'
								),
								formatDate( String( doc.expires_on ) )
							)
						: sprintf(
								/* translators: %s: a date. */
								__( 'Open until %s.', 'cliezoo' ),
								formatDate( String( doc.expires_on ) )
							) }
				</p>
			) }

			{ !! doc.file && (
				<section
					className="mt-4 rounded-lg border border-line bg-surface p-4"
					aria-labelledby="cliezoo-document-file"
				>
					<h2
						id="cliezoo-document-file"
						className="text-sm font-semibold text-fg"
					>
						{ doc.external
							? __( 'The signed agreement', 'cliezoo' )
							: __( 'The document', 'cliezoo' ) }
					</h2>
					<p className="mt-1 text-sm text-muted">
						{ aboutTheFile( doc ) }
					</p>
					{ !! doc.file.url && (
						<a
							className="mt-3 inline-block rounded border border-line px-3 py-2 text-sm font-medium text-fg hover:bg-sunken"
							href={ doc.file.url }
							rel="noopener noreferrer"
							target="_blank"
						>
							{ doc.file.name }
						</a>
					) }
				</section>
			) }

			<div className="mt-2" data-cliezoo-document="">
				{ ( doc.blocks ?? [] ).map( ( block, shownAt ) => {
					const at = Number( block.position ?? shownAt );
					// A field for this reader to fill, while it is still
					// theirs to answer or to sign.
					if ( canFill( block ) ) {
						return (
							<FillField
								key={ at }
								block={ block }
								value={ filled[ String( block.key ) ] }
								onChange={ ( value ) =>
									setFilled( ( was ) => ( {
										...was,
										[ String( block.key ) ]: value,
									} ) )
								}
							/>
						);
					}
					// Choices are the client's while it is theirs to answer.
					if (
						! doc.answered &&
						false !== doc.can_answer &&
						'pricing' === block.type
					) {
						return (
							<Drawn
								key={ at }
								block={ block }
								money={ money }
								picks={ picks[ at ] ?? pickedRows( block ) }
								onPick={ ( rows ) =>
									setPicks( ( was ) => ( {
										...was,
										[ at ]: rows,
									} ) )
								}
								amounts={ amounts[ at ] }
								Quantity={ quantityEditor() }
								onAmount={ ( row, quantity ) =>
									setAmounts( ( was ) => ( {
										...was,
										[ at ]: {
											...was[ at ],
											[ row ]: quantity,
										},
									} ) )
								}
							/>
						);
					}
					return <Drawn key={ at } block={ block } money={ money } />;
				} ) }
			</div>

			{ ! doc.external && (
				<Questions
					said={ doc.questions ?? [] }
					onAsk={ async ( question ) =>
						(
							await ask< { questions: Said[] } >(
								'public/documents/questions',
								{
									token,
									passcode,
									signing: !! signing,
									question,
								}
							)
						).questions
					}
				/>
			) }

			{ !! doc.notes && (
				<section className="mt-8 border-t border-line pt-4">
					<h2 className="text-sm font-semibold text-fg">
						{ __( 'Notes', 'cliezoo' ) }
					</h2>
					<p className="mt-2 whitespace-pre-line text-sm text-muted">
						{ doc.notes }
					</p>
				</section>
			) }

			{ !! doc.terms && (
				<section className="mt-8 border-t border-line pt-4">
					<h2 className="text-sm font-semibold text-fg">
						{ __( 'Terms', 'cliezoo' ) }
					</h2>
					<p className="mt-2 whitespace-pre-line text-xs text-muted">
						{ doc.terms }
					</p>
				</section>
			) }

			{ !! doc.footer && (
				<p className="mt-6 text-center text-xs text-muted">
					{ doc.footer }
				</p>
			) }

			{ /* What they were sent, to keep: the same words as a PDF made by
			   the site, or printed by their own browser. An agreement signed
			   elsewhere is its own file, shown above. */ }
			<div className="cz-no-print mt-8 flex flex-wrap justify-center gap-2 border-t border-line pt-4">
				{ ! doc.external && (
					<button
						type="button"
						disabled={ busy }
						onClick={ async () => {
							setBusy( true );
							try {
								saveSent(
									await ask< SentFile >(
										'/public/documents/pdf',
										{
											token,
											passcode,
											signing: !! signing,
										}
									)
								);
							} catch ( caught ) {
								setError( ( caught as Error ).message );
							} finally {
								setBusy( false );
							}
						} }
						className="rounded border border-line-strong px-4 py-2 text-sm text-fg"
					>
						{ __( 'Download a PDF', 'cliezoo' ) }
					</button>
				) }
				<button
					type="button"
					onClick={ () => window.print() }
					className="rounded border border-line-strong px-4 py-2 text-sm text-fg"
				>
					{ __( 'Print', 'cliezoo' ) }
				</button>
			</div>

			{ !! told && (
				<p
					role="status"
					className="mt-6 rounded border border-line bg-surface p-3 text-sm text-fg"
				>
					{ told }
				</p>
			) }

			{ !! doc.pay_url && (
				<a
					href={ doc.pay_url }
					className="mt-3 inline-flex w-full items-center justify-center rounded-lg bg-accent px-4 py-2.5 text-sm font-medium text-accent-contrast transition hover:opacity-90"
				>
					{ __( 'Pay the deposit', 'cliezoo' ) }
				</a>
			) }

			{ doc.answered && ! told && (
				<p className="mt-6 rounded border border-line bg-surface p-3 text-sm text-muted">
					{ 'accepted' === doc.status
						? __( 'You have accepted this.', 'cliezoo' )
						: __( 'You have declined this.', 'cliezoo' ) }
				</p>
			) }

			{ !! doc.signing?.others?.length && (
				<section className="mt-6 border-t border-line pt-4">
					<h2 className="text-sm font-semibold text-fg">
						{ __( 'Who is signing', 'cliezoo' ) }
					</h2>
					<ul className="mt-2 flex flex-col gap-1 text-sm">
						{ doc.signing.others.map( ( one, at ) => (
							<li
								key={ at }
								className="flex justify-between gap-3"
							>
								<span className="text-fg">
									{ String( one.name ?? '' ) }
								</span>
								<span className="text-muted">
									{ stateOf( String( one.status ?? '' ) ) }
								</span>
							</li>
						) ) }
					</ul>
				</section>
			) }

			{ off && (
				<p
					className="mt-6 rounded border border-danger p-3 text-sm text-danger"
					role="alert"
				>
					{ __(
						'The sender has called this off, so it can no longer be accepted or signed. Ask them for a new one.',
						'cliezoo'
					) }
				</p>
			) }

			{ ended && (
				<p className="mt-6 rounded border border-line bg-surface p-3 text-sm text-muted">
					{ __(
						'This agreement has ended. What was signed is kept here as it was.',
						'cliezoo'
					) }
				</p>
			) }

			{ !! doc.signing && 'pending' !== doc.signing.status && ! told && (
				<p className="mt-6 rounded border border-line bg-surface p-3 text-sm text-muted">
					{ 'signed' === doc.signing.status
						? __( 'You have signed this.', 'cliezoo' )
						: __( 'You declined to sign this.', 'cliezoo' ) }
				</p>
			) }

			{ ! doc.answered &&
				! over &&
				! off &&
				'' === saying &&
				!! doc.signing &&
				'pending' === doc.signing.status && (
					<div className="mt-8 flex flex-wrap gap-3 border-t border-line pt-6">
						<button
							type="button"
							onClick={ () => setSaying( 'accepted' ) }
							className="rounded bg-accent px-4 py-2 text-sm font-medium text-accent-contrast"
						>
							{ __( 'Sign it', 'cliezoo' ) }
						</button>
						<button
							type="button"
							onClick={ () => setSaying( 'declined' ) }
							className="rounded border border-line-strong px-4 py-2 text-sm text-fg"
						>
							{ __( 'I cannot sign this', 'cliezoo' ) }
						</button>
					</div>
				) }

			{ ! doc.answered &&
				! over &&
				! off &&
				'' === saying &&
				! doc.signing &&
				false !== doc.can_answer && (
					<div className="mt-8 flex flex-wrap gap-3 border-t border-line pt-6">
						<button
							type="button"
							onClick={ () => setSaying( 'accepted' ) }
							className="rounded bg-accent px-4 py-2 text-sm font-medium text-accent-contrast"
						>
							{ __( 'Accept', 'cliezoo' ) }
						</button>
						<button
							type="button"
							onClick={ () => setSaying( 'declined' ) }
							className="rounded border border-line-strong px-4 py-2 text-sm text-fg"
						>
							{ __( 'Not this time', 'cliezoo' ) }
						</button>
					</div>
				) }

			{ '' !== saying && (
				<form
					className="mt-8 border-t border-line pt-6"
					onSubmit={ ( event ) => {
						event.preventDefault();
						if ( doc.signing ) {
							signIt( 'accepted' === saying );
							return;
						}
						answer();
					} }
				>
					<h2 className="text-sm font-semibold text-fg">
						{ heading( saying, !! doc.signing ) }
					</h2>
					<p className="mt-1 text-xs text-muted">
						{ 'accepted' === saying
							? __(
									'So the sender knows who agreed to it.',
									'cliezoo'
								)
							: __(
									'A word about why helps more than you might think.',
									'cliezoo'
								) }
					</p>
					{ doc.signing && 'accepted' === saying ? (
						<>
							<SignHere
								name={ name }
								onName={ setName }
								way={ way }
								onWay={ setWay }
								mark={ mark }
								onMark={ setMark }
							/>
							{ asked.includes( 'title' ) && (
								<>
									<label
										className="mt-3 block text-sm text-muted"
										htmlFor="cliezoo-title"
									>
										{ __( 'Your title', 'cliezoo' ) }
									</label>
									<input
										id="cliezoo-title"
										required
										value={ title }
										onChange={ ( event ) =>
											setTitle( event.target.value )
										}
										className="mt-1 w-full rounded border border-line-strong bg-bg px-3 py-2 text-sm text-fg"
									/>
								</>
							) }
							{ asked.includes( 'company' ) && (
								<>
									<label
										className="mt-3 block text-sm text-muted"
										htmlFor="cliezoo-company"
									>
										{ __(
											'The company you sign for',
											'cliezoo'
										) }
									</label>
									<input
										id="cliezoo-company"
										required
										value={ company }
										onChange={ ( event ) =>
											setCompany( event.target.value )
										}
										className="mt-1 w-full rounded border border-line-strong bg-bg px-3 py-2 text-sm text-fg"
									/>
								</>
							) }
							{ /* Said before, not after: a signature is the
							   one thing on this page that cannot be undone. */ }
							<p className="mt-3 rounded border border-line bg-surface p-3 text-sm text-fg">
								{ __(
									'A signature is final. Once you sign, it cannot be changed or taken back: what you signed, and when, is kept exactly as it is now.',
									'cliezoo'
								) }
							</p>
						</>
					) : (
						<>
							<label
								className="mt-3 block text-sm text-muted"
								htmlFor="cliezoo-name"
							>
								{ __( 'Your name', 'cliezoo' ) }
							</label>
							<input
								id="cliezoo-name"
								value={ name }
								onChange={ ( event ) =>
									setName( event.target.value )
								}
								className="mt-1 w-full rounded border border-line-strong bg-bg px-3 py-2 text-sm text-fg"
							/>
						</>
					) }
					{ doc.signing?.verify && 'accepted' === saying && (
						<div className="mt-3 rounded border border-line p-3">
							<p className="text-sm text-muted">
								{ codeSent
									? sprintf(
											/* translators: %s: part of an email address. */
											__(
												'A code went to %s. It works for ten minutes.',
												'cliezoo'
											),
											codeSent
										)
									: codeAsk( doc.signing.code_to ) }
							</p>
							<button
								type="button"
								disabled={ busy }
								onClick={ async () => {
									setError( '' );
									try {
										const said = await ask< {
											sent_to: string;
										} >( 'public/sign/code', {
											token,
											passcode,
										} );
										setCodeSent( said.sent_to );
									} catch ( failure ) {
										setError(
											( failure as Error ).message
										);
									}
								} }
								className="mt-2 rounded border border-line-strong px-3 py-1.5 text-sm text-fg"
							>
								{ codeSent
									? __( 'Send another code', 'cliezoo' )
									: codeButton( doc.signing.code_to ) }
							</button>
							<label
								className="mt-3 block text-sm text-muted"
								htmlFor="cliezoo-code"
							>
								{ __( 'The code', 'cliezoo' ) }
							</label>
							<input
								id="cliezoo-code"
								inputMode="numeric"
								autoComplete="one-time-code"
								value={ signCode }
								onChange={ ( event ) =>
									setSignCode( event.target.value )
								}
								className="mt-1 w-40 rounded border border-line-strong bg-bg px-3 py-2 text-sm tracking-widest text-fg"
							/>
						</div>
					) }
					<label
						className="mt-3 block text-sm text-muted"
						htmlFor="cliezoo-email"
					>
						{ __( 'Your email', 'cliezoo' ) }
					</label>
					<input
						id="cliezoo-email"
						type="email"
						value={ email }
						onChange={ ( event ) => setEmail( event.target.value ) }
						className="mt-1 w-full rounded border border-line-strong bg-bg px-3 py-2 text-sm text-fg"
					/>
					{ 'declined' === saying && (
						<>
							<label
								className="mt-3 block text-sm text-muted"
								htmlFor="cliezoo-why"
							>
								{ __( 'Why, if you can', 'cliezoo' ) }
							</label>
							<textarea
								id="cliezoo-why"
								value={ why }
								onChange={ ( event ) =>
									setWhy( event.target.value )
								}
								rows={ 3 }
								className="mt-1 w-full rounded border border-line-strong bg-bg px-3 py-2 text-sm text-fg"
							/>
						</>
					) }
					{ !! error && (
						<p role="alert" className="mt-2 text-sm text-danger">
							{ error }
						</p>
					) }
					<div className="mt-4 flex flex-wrap gap-3">
						<button
							type="submit"
							disabled={
								busy ||
								( doc.signing && 'accepted' === saying
									? ! readyToSign( name, way, mark ) ||
										( !! doc.signing.verify &&
											'' === signCode.trim() )
									: '' === name.trim() )
							}
							className="rounded bg-accent px-4 py-2 text-sm font-medium text-accent-contrast disabled:opacity-60"
						>
							{ confirmLabel( saying, !! doc.signing ) }
						</button>
						<button
							type="button"
							onClick={ () => setSaying( '' ) }
							className="rounded border border-line-strong px-4 py-2 text-sm text-fg"
						>
							{ __( 'Cancel', 'cliezoo' ) }
						</button>
					</div>
				</form>
			) }
		</article>
	);
}
