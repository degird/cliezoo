/**
 * The host page's half of an embed: sizing the frame.
 *
 * A form is as tall as its questions, and a booking page is as tall as the
 * times it has to show — neither is a height anybody can write down in advance,
 * and a frame with a scrollbar in the middle of a page is a form people abandon.
 * So the framed page measures itself and says so, and this sets the height.
 *
 * It listens to nothing else. The message has to come from this same origin —
 * the framed page is served from this site, and `frame-ancestors 'self'` means
 * it can only be framed here — and it has to come from a window this page is
 * actually showing, or it is ignored. A page that took a height from any window
 * that asked could be made to hide the form.
 */
interface Said {
	cliezoo?: string;
	height?: number;
}

/**
 * The frame a message came from, if this page has it.
 *
 * @param source The window that sent it.
 */
function frameOf( source: unknown ): HTMLIFrameElement | null {
	const frames = document.querySelectorAll< HTMLIFrameElement >(
		'.cliezoo-embed iframe'
	);
	for ( const frame of frames ) {
		if ( frame.contentWindow === source ) {
			return frame;
		}
	}
	return null;
}

window.addEventListener( 'message', ( event: MessageEvent ) => {
	if ( event.origin !== window.location.origin ) {
		return;
	}
	const said = event.data as Said | null;
	if ( ! said || said.cliezoo !== 'height' ) {
		return;
	}
	const frame = frameOf( event.source );
	if ( ! frame ) {
		return;
	}
	// Bounded: a height read wrongly should make the frame awkward, never
	// make the rest of the page unreachable.
	const height = Math.round( Number( said.height ) || 0 );
	if ( height < 120 || height > 4000 ) {
		return;
	}
	frame.style.height = `${ height }px`;
} );
