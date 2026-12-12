/**
 * Keeping a doc saved while it is written.
 *
 * Changes are sent a moment after typing stops, one save at a time, each
 * naming the version it was made on (If-Match). When somebody else saved
 * in between, nothing is overwritten: the page says so and lets the writer
 * choose. Live editing together is Cliezoo Pro's; this is the guarantee
 * that working apart never loses anyone's work.
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { api, type ApiError } from '@cliezoo/data';
import type { DocRow } from './bits';

export type SaveState = 'saved' | 'waiting' | 'saving' | 'conflict' | 'failed';

const DELAY = 900;

export function useAutosave( uid: string, etag: string | undefined ) {
	const version = useRef( etag ?? '' );
	const pending = useRef< Record< string, unknown > >( {} );
	const busy = useRef( false );
	const inFlight = useRef< Promise< unknown > | null >( null );
	const timer = useRef< number >();
	// Whether the doc is still on screen, and whether the writer has yet to
	// choose a way out of a conflict: both are read after an await, when
	// state has not caught up or there is nothing left to tell.
	const alive = useRef( true );
	const stuck = useRef( false );
	// While an add-on keeps the doc's body saved itself (Pro's co-editing),
	// only the other fields are sent from here.
	const held = useRef( false );
	const [ state, setState ] = useState< SaveState >( 'saved' );
	const [ error, setError ] = useState( '' );

	// The version the page was loaded at. Later reloads of the page do not
	// move it: only this writer's own saves do, so a change made elsewhere
	// is noticed rather than silently written over.
	if ( etag && ! version.current ) {
		version.current = etag;
	}

	/**
	 * Says how the save is going. A doc that has been closed is not told:
	 * a save still on its way has nobody left to say it to.
	 *
	 * @param next    How it is going.
	 * @param message What went wrong, where something did.
	 */
	const say = useCallback( ( next: SaveState, message = '' ) => {
		stuck.current = 'conflict' === next;
		if ( ! alive.current ) {
			return;
		}
		setState( next );
		setError( message );
	}, [] );

	/**
	 * Sends what is waiting, after any save already on its way: whoever
	 * asks — leaving the page, copying the doc — gets the doc as saved.
	 */
	const flush = useCallback( async (): Promise< DocRow | null > => {
		window.clearTimeout( timer.current );
		while ( inFlight.current ) {
			await inFlight.current.catch( () => undefined );
		}
		if ( ! Object.keys( pending.current ).length ) {
			return null;
		}
		const changes = pending.current;
		pending.current = {};
		busy.current = true;
		say( 'saving' );
		const sending = api.patch< DocRow >( `/docs/${ uid }`, changes, {
			ifMatch: version.current,
		} );
		inFlight.current = sending;
		try {
			const saved = ( await sending ).data;
			version.current = saved.etag ?? version.current;
			busy.current = false;
			inFlight.current = null;
			if ( Object.keys( pending.current ).length ) {
				timer.current = window.setTimeout( () => flush(), DELAY );
				say( 'waiting' );
			} else {
				say( 'saved' );
			}
			return saved;
		} catch ( failure ) {
			busy.current = false;
			inFlight.current = null;
			// Put it back under whatever came since, which is newer.
			pending.current = { ...changes, ...pending.current };
			const problem = failure as ApiError;
			say(
				'cliezoo_stale' === problem.code || 409 === problem.status
					? 'conflict'
					: 'failed',
				problem.message
			);
			return null;
		}
	}, [ say, uid ] );

	/**
	 * Queues changes to be saved.
	 *
	 * @param changes Field values.
	 * @param now     Save at once rather than after a pause.
	 */
	const change = useCallback(
		( changes: Record< string, unknown >, now = false ) => {
			const { content, ...rest } = changes;
			pending.current = {
				...pending.current,
				...( held.current ? rest : changes ),
			};
			if (
				held.current &&
				undefined !== content &&
				! Object.keys( rest ).length
			) {
				return;
			}
			// While the writer is choosing between two versions, sending
			// would only be refused again. It is kept, not dropped: whichever
			// way out is taken carries everything typed since with it.
			if ( 'conflict' === state ) {
				return;
			}
			say( 'waiting' );
			window.clearTimeout( timer.current );
			timer.current = window.setTimeout( () => flush(), now ? 0 : DELAY );
		},
		[ flush, say, state ]
	);

	/**
	 * After a conflict: save these changes over the newer version anyway.
	 */
	const overwrite = useCallback( async () => {
		try {
			const latest = ( await api.get< DocRow >( `/docs/${ uid }` ) ).data;
			version.current = latest.etag ?? '';
			say( 'waiting' );
			await flush();
		} catch ( failure ) {
			say( 'failed', ( failure as ApiError ).message );
		}
	}, [ flush, say, uid ] );

	/**
	 * After a conflict: let go of what was typed and follow the version
	 * that is on the server now. The caller has put that version on screen,
	 * and has handed the writer their own back first.
	 *
	 * @param next The ETag of the version now on screen.
	 */
	const discard = useCallback(
		( next: string | undefined ) => {
			window.clearTimeout( timer.current );
			pending.current = {};
			busy.current = false;
			version.current = next ?? version.current;
			say( 'saved' );
		},
		[ say ]
	);

	// Unsaved work is not lost to a closed tab without a warning, and
	// leaving the page sends whatever is waiting.
	useEffect( () => {
		alive.current = true;
		const warn = ( event: BeforeUnloadEvent ) => {
			if ( Object.keys( pending.current ).length || busy.current ) {
				event.preventDefault();
			}
		};
		window.addEventListener( 'beforeunload', warn );
		return () => {
			window.removeEventListener( 'beforeunload', warn );
			alive.current = false;
			// A save the server has already refused would only be refused
			// again, at a page that is no longer there to say so.
			if ( ! stuck.current ) {
				flush();
			}
		};
	}, [ flush ] );

	const label: Record< SaveState, string > = {
		saved: __( 'Saved', 'cliezoo' ),
		waiting: __( 'Editing…', 'cliezoo' ),
		saving: __( 'Saving…', 'cliezoo' ),
		conflict: __( 'Changed elsewhere', 'cliezoo' ),
		failed: __( 'Not saved', 'cliezoo' ),
	};

	return {
		state,
		label: label[ state ],
		error,
		change,
		flush,
		overwrite,
		discard,
		/**
		 * Takes the version a change made from this page left the doc at —
		 * publishing it, moving it — so the next save is not taken for
		 * somebody else's.
		 *
		 * @param next The doc's new ETag.
		 */
		adopt: ( next: string | undefined ) => {
			if ( next ) {
				version.current = next;
			}
		},
		/**
		 * Leaves the doc's body to an add-on that saves it another way
		 * (Pro's co-editing), or takes it back. Anything of the body still
		 * waiting is dropped on the way in: the add-on has it.
		 *
		 * @param on Whether the add-on has it.
		 */
		hold: ( on: boolean ) => {
			held.current = on;
			if ( on ) {
				const { content, ...rest } = pending.current;
				pending.current = rest;
				if ( undefined !== content && ! Object.keys( rest ).length ) {
					window.clearTimeout( timer.current );
					say( 'saved' );
				}
			}
		},
	};
}
