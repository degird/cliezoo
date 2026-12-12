/**
 * Public token pages (/cz/…): a small standalone bundle with no app code.
 * Page types (sign, pay, form, share) register renderers below as their
 * modules are built, and an add-on registers its own (Cliezoo Pro's booking
 * page) on window.cliezooPublic; unknown paths show a branded "not found".
 */
import '../styles/public.css';
import {
	Suspense,
	lazy,
	useEffect,
	useState,
	useSyncExternalStore,
} from 'react';
import { createRoot } from 'react-dom/client';
import { __ } from '@wordpress/i18n';
import { applyTheme, getBoot } from '@cliezoo/data';
import { PoweredBy } from '../shell/PoweredBy';
import { onRegister, pageFor } from './extend';
import {
	accentFor,
	applyBranding,
	setAccent,
} from '../packages/app/appearance';

// Each kind of page in a file of its own, fetched when it is the page being
// opened: somebody unsubscribing does not download the payment form, and
// somebody paying does not download the signature pad.
const PayPage = lazy( () => import( /* webpackChunkName: "pay" */ './pay' ) );
const SharePage = lazy(
	() => import( /* webpackChunkName: "share" */ './share' )
);
const DocumentPage = lazy(
	() => import( /* webpackChunkName: "document" */ './document' )
);
const FormPage = lazy(
	() => import( /* webpackChunkName: "form" */ './form' )
);
const UnsubscribePage = lazy(
	() => import( /* webpackChunkName: "unsubscribe" */ './unsubscribe' )
);

function NotAvailable() {
	return (
		<div className="max-w-sm rounded-xl border border-line bg-raised p-8 text-center shadow-md">
			<h1 className="text-lg font-semibold text-fg">
				{ __( 'This link is not available', 'cliezoo' ) }
			</h1>
			<p className="mt-2 text-sm text-muted">
				{ __(
					'It may have expired or been turned off. Ask the sender for a new link.',
					'cliezoo'
				) }
			</p>
		</div>
	);
}

/**
 * The token in this page's address.
 *
 * Read from the address bar and nowhere else. On a token page the address
 * *is* the credential, so the server sends down which kind of page this is
 * and not the token itself — a second copy of it in the markup is a second
 * place it can leak from.
 *
 * @param kind The page type, e.g. "s".
 */
function tokenFor( kind: string ): string {
	const here =
		window.location.pathname + decodeURIComponent( window.location.search );
	const found = new RegExp( `/${ kind }/([A-Za-z0-9_-]{20,100})` ).exec(
		here
	);
	return found ? found[ 1 ] : '';
}

/**
 * A short address in this page's address — /cz/f/work-with-us — which the
 * studio chose for a form or a booking page. Never more than forty
 * characters, so never a token.
 *
 * @param kind The page type.
 */
function slugFor( kind: string ): string {
	const found = new RegExp( `/${ kind }/([a-z0-9]+(?:-[a-z0-9]+)*)/?$` ).exec(
		window.location.pathname
	);
	return found && found[ 1 ].length <= 40 ? found[ 1 ] : '';
}

/**
 * The record an embed frame is showing: /cz/embed/f/{uid}.
 *
 * A uid, not a token, and that is the whole point of it. What a block saves
 * lives in the page's content and in every cache in front of it, so a token
 * there could never be taken back; the server finds the record's published
 * link and hands the token to the link layer itself.
 */
function embedded(): { kind: 'form' | 'booking'; uid: string } | null {
	const here =
		window.location.pathname + decodeURIComponent( window.location.search );
	const found = /\/embed\/(f|book)\/([0-9A-HJKMNP-TV-Z]{26})/.exec( here );
	if ( ! found ) {
		return null;
	}
	return { kind: 'f' === found[ 1 ] ? 'form' : 'booking', uid: found[ 2 ] };
}

/**
 * Says how tall this page is, so the frame around it can be that tall.
 *
 * Only to the window that framed it, and only ever a number: the parent is
 * this same site (the page refuses to be framed anywhere else) and it has
 * nothing to tell it beyond its own height.
 */
function tellTheFrame(): void {
	if ( window.parent === window ) {
		return;
	}
	const say = () =>
		window.parent.postMessage(
			{
				cliezoo: 'height',
				height: Math.ceil(
					document.documentElement.getBoundingClientRect().height
				),
			},
			window.location.origin
		);
	new ResizeObserver( say ).observe( document.documentElement );
	say();
}

/**
 * A page an add-on draws (Cliezoo Pro's booking page), once its script has
 * run: `undefined` until the page has loaded, so a booking link does not say
 * "not available" for the moment before the script that answers it runs.
 *
 * @param kind The kind of page.
 */
function useAddOnPage( kind: string ) {
	const found = useSyncExternalStore( onRegister, () => pageFor( kind ) );
	const [ loaded, setLoaded ] = useState(
		() => 'complete' === document.readyState
	);
	useEffect( () => {
		if ( loaded ) {
			return;
		}
		const done = () => setLoaded( true );
		window.addEventListener( 'load', done, { once: true } );
		return () => window.removeEventListener( 'load', done );
	}, [ loaded ] );
	return found ?? ( loaded ? null : undefined );
}

/**
 * Which page this address is. The shell says the kind; the address says
 * which one.
 */
function Page() {
	const kind = getBoot().routes.path;
	const Booking = useAddOnPage( 'booking' );
	const root = getBoot().rest.root;
	/**
	 * A booking page, where Cliezoo Pro draws one.
	 *
	 * @param which        Which one: token, slug or record.
	 * @param which.token
	 * @param which.slug
	 * @param which.record
	 */
	const booking = ( which: {
		token?: string;
		slug?: string;
		record?: string;
	} ) => {
		if ( undefined === Booking ) {
			return null;
		}
		return Booking ? (
			<Booking
				{ ...which }
				root={ root }
				brand={ {
					logo: String( getBoot().branding.logo ?? '' ),
					name: String( getBoot().branding.logoAlt ?? '' ),
				} }
			/>
		) : (
			<NotAvailable />
		);
	};
	// A short address first: one of twenty to forty characters would also
	// pass for a token, and a token is never that short.
	const slug = 'f' === kind || 'book' === kind ? slugFor( kind ) : '';
	const token = slug ? '' : tokenFor( kind );

	// Framed in one of the studio's own WordPress pages, by a block or a
	// shortcode: the same form and the same booking page, asked for by the
	// record rather than by the link.
	if ( 'embed' === kind ) {
		const embed = embedded();
		if ( embed?.kind === 'form' ) {
			return <FormPage record={ embed.uid } />;
		}
		if ( embed?.kind === 'booking' ) {
			return booking( { record: embed.uid } );
		}
		return <NotAvailable />;
	}
	// The way out of marketing email: signed by address, not a token.
	if ( 'unsubscribe' === kind ) {
		return <UnsubscribePage />;
	}
	if ( 's' === kind && token ) {
		return <SharePage token={ token } />;
	}
	if ( 'pay' === kind && token ) {
		return <PayPage token={ token } />;
	}
	if ( 'd' === kind && token ) {
		return <DocumentPage token={ token } />;
	}
	// A signer's own link: the same document, with their name against it.
	if ( 'sign' === kind && token ) {
		return <DocumentPage token={ token } signing />;
	}

	// A form, and a questionnaire: the same questions, asked of anybody or
	// asked of one client.
	if ( ( 'f' === kind || 'q' === kind ) && token ) {
		return <FormPage token={ token } />;
	}
	if ( 'f' === kind && slug ) {
		return <FormPage slug={ slug } />;
	}

	// A booking page, and — at the link whoever booked was given — the
	// booking they made (Cliezoo Pro's).
	if ( 'book' === kind && token ) {
		return booking( { token } );
	}
	if ( 'book' === kind && slug ) {
		return booking( { slug } );
	}
	return <NotAvailable />;
}

function start() {
	const element = document.getElementById( 'cliezoo-root' );
	if ( ! element ) {
		return;
	}
	applyTheme( getBoot().theme );
	// The workspace's own look, as its app wears it; a page with a look of
	// its own (a form) puts its accent over this once it has loaded.
	applyBranding( getBoot().branding );
	setAccent( accentFor( getBoot().branding ) );
	// A framed page is as tall as what is in it, so it is not centred in a
	// viewport it does not have: filling the height it was given and then
	// reporting that height back is how a frame ends up sized to nothing.
	const framed = 'embed' === getBoot().routes.path;
	createRoot( element ).render(
		<main
			className={
				framed
					? 'flex flex-col items-stretch px-1 py-2'
					: 'flex min-h-dvh flex-col items-center justify-center bg-surface px-4 py-10'
			}
		>
			<Suspense fallback={ null }>
				<Page />
			</Suspense>
			{ /* Only when the workspace has turned the credit on. */ }
			<PoweredBy className="mt-6" />
		</main>
	);
	element.removeAttribute( 'aria-busy' );
	if ( framed ) {
		tellTheFrame();
	}
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', start, { once: true } );
} else {
	start();
}
