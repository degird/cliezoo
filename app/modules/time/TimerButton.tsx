/**
 * The timer, wherever somebody is standing.
 *
 * It is in the top bar because that is the only place that is on every
 * screen, and somebody who has just started work is not going to navigate
 * to a Time page first. When nothing is running it is a quiet button; when
 * something is, it counts, because a timer that does not visibly move is a
 * timer people stop believing.
 */
import { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Pause, Play, Square } from 'lucide-react';
import { api, useQuery, useQueryClient, type ApiError } from '@cliezoo/data';
import { Button, IconButton, toast } from '@cliezoo/ui';

export type Entry = {
	uid: string;
	title?: string;
	started_at?: string | null;
	/** When it was paused, while it is (D-0001). */
	paused_at?: string | null;
	/** How long it has stood still before now, in seconds. */
	paused_seconds?: number;
	project?: { uid?: string; label?: string } | null;
	task?: { label?: string } | null;
};

/**
 * What a running timer is called, from whatever it knows about itself.
 * @param entry
 */
export function labelOf( entry: Entry ): string {
	return (
		entry.title ||
		entry.task?.label ||
		entry.project?.label ||
		__( 'Working', 'cliezoo' )
	);
}

/**
 * How long it has been running, as a clock.
 *
 * @param since                When it started, ISO.
 * @param now                  The moment to measure to.
 * @param still                How long it has stood still.
 * @param still.paused_at      When it was paused, while it is.
 * @param still.paused_seconds Seconds it stood still before now.
 */
export function elapsed(
	since: string,
	now: number,
	still: { paused_at?: string | null; paused_seconds?: number } = {}
): string {
	const from = Date.parse( since );
	if ( Number.isNaN( from ) ) {
		return '0:00';
	}
	// The time it stood still is not counted, and a paused clock stops at
	// the moment it was paused.
	const pausedAt = still.paused_at ? Date.parse( still.paused_at ) : NaN;
	const until = Number.isNaN( pausedAt ) ? now : Math.min( now, pausedAt );
	const seconds = Math.max(
		0,
		Math.floor( ( until - from ) / 1000 ) - ( still.paused_seconds ?? 0 )
	);
	const hours = Math.floor( seconds / 3600 );
	const minutes = Math.floor( ( seconds % 3600 ) / 60 );
	const rest = seconds % 60;
	const pad = ( value: number ) => String( value ).padStart( 2, '0' );
	return hours > 0
		? `${ hours }:${ pad( minutes ) }:${ pad( rest ) }`
		: `${ minutes }:${ pad( rest ) }`;
}

/** Reads what this person has running. */
export function useRunning() {
	return useQuery< { entry: Entry | null } >( {
		queryKey: [ 'time', 'running' ],
		queryFn: async () =>
			( await api.get< { entry: Entry | null } >( '/time/running' ) )
				.data,
		// Not polled: what is running changes when this person starts or
		// stops it, and a request every few seconds on every open tab is a
		// cost paid by the server for a number the browser can count.
		staleTime: 60_000,
	} );
}

/** Starts or stops a timer and tells the rest of the app. */
export function useTimer() {
	const queries = useQueryClient();
	const after = () => {
		queries.invalidateQueries( { queryKey: [ 'time' ] } );
		queries.invalidateQueries( { queryKey: [ 'time_entries' ] } );
	};

	const start = async ( on: Record< string, unknown > = {} ) => {
		try {
			const { data } = await api.post< { stopped: Entry | null } >(
				'/time/start',
				on
			);
			toast.success(
				data.stopped
					? sprintf(
							/* translators: %s: what the previous timer was for. */
							__( 'Started, and %s was stopped.', 'cliezoo' ),
							labelOf( data.stopped )
						)
					: __( 'Timer started.', 'cliezoo' )
			);
			after();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const stop = async () => {
		try {
			await api.post( '/time/stop' );
			toast.success( __( 'Timer stopped.', 'cliezoo' ) );
			after();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	// A pause is not a stop (D-0001): the timer stays, and stands still.
	const pause = async ( paused: boolean ) => {
		try {
			await api.post( paused ? '/time/resume' : '/time/pause' );
			toast.success(
				paused
					? __( 'Picked up again.', 'cliezoo' )
					: __( 'Paused.', 'cliezoo' )
			);
			after();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	return { start, stop, pause };
}

/**
 * The top bar's own timer.
 */
export default function TimerButton() {
	const running = useRunning();
	const { start, stop, pause } = useTimer();
	const [ now, setNow ] = useState( () => Date.now() );
	const entry = running.data?.entry ?? null;

	useEffect( () => {
		if ( ! entry?.started_at || entry.paused_at ) {
			return undefined;
		}
		// Counted in the browser rather than asked for: the server already
		// said when it started, and that is all anybody needs to know how
		// long ago that was.
		const tick = window.setInterval( () => setNow( Date.now() ), 1000 );
		return () => window.clearInterval( tick );
	}, [ entry?.started_at, entry?.paused_at ] );

	if ( running.isPending ) {
		return null;
	}

	if ( ! entry ) {
		return (
			<>
				<Button
					size="sm"
					variant="ghost"
					icon={ <Play size={ 14 } aria-hidden="true" /> }
					onPress={ () => start() }
				>
					{ __( 'Start a timer', 'cliezoo' ) }
				</Button>
			</>
		);
	}

	const since = entry.started_at
		? elapsed( entry.started_at, now, entry )
		: '0:00';
	const paused = !! entry.paused_at;
	return (
		<span className="inline-flex items-center gap-1">
			<IconButton
				size="sm"
				variant="ghost"
				label={
					paused
						? __( 'Pick the timer up again', 'cliezoo' )
						: __( 'Pause the timer', 'cliezoo' )
				}
				icon={
					paused ? (
						<Play size={ 14 } aria-hidden="true" />
					) : (
						<Pause size={ 14 } aria-hidden="true" />
					)
				}
				onPress={ () => pause( paused ) }
			/>
			<Button
				size="sm"
				variant="secondary"
				icon={ <Square size={ 14 } aria-hidden="true" /> }
				onPress={ stop }
			>
				<span className="tabular-nums">{ since }</span>
				<span className="ms-2 hidden max-w-32 truncate sm:inline">
					{ labelOf( entry ) }
				</span>
				{ /* The clock is the point, so it is what a screen reader is
			     told as well — with what it is for, which the visible
			     label hides on a phone. */ }
				<span className="sr-only">
					{ sprintf(
						/* translators: 1: a duration. 2: what the timer is for. */
						__( 'Stop the timer: %1$s on %2$s', 'cliezoo' ),
						since,
						labelOf( entry )
					) }
				</span>
			</Button>
		</span>
	);
}
