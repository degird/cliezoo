/**
 * Start a timer against this project, from the project.
 *
 * The top bar can start one from anywhere, and that is the right place when
 * somebody sits down to work. It is the wrong place when they are already
 * looking at the project: a timer started from the top bar has to be told
 * which project it is for, and being asked that while the project is on
 * screen is the software not paying attention.
 *
 * Started here it already knows, which is the whole reason a running timer
 * is a time entry rather than a stopwatch.
 *
 * It is deliberately not called what the top bar's button is called. Both
 * are on screen at once and neither is inside a dialog, so two buttons
 * reading "Start a timer" would have a screen reader announce the same thing
 * twice and mean something different each time.
 */
import { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { ClockPlus, Timer, Square } from 'lucide-react';
import { useQueryClient } from '@cliezoo/data';
import { Button, Dialog, toast } from '@cliezoo/ui';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { elapsed, useRunning, useTimer } from './TimerButton';

/**
 * The button.
 *
 * @param root0         Props.
 * @param root0.project The project's uid.
 * @param root0.client  The client's uid, where the project has one.
 */
/**
 * Time already spent, written down against this project.
 *
 * The timer is for work about to start; this is for the hour that went on
 * the phone before anybody thought of a timer. The project and its client
 * are filled in, for the same reason the timer's are.
 *
 * @param root0         Props.
 * @param root0.project The project's uid.
 * @param root0.client  The client's uid, where the project has one.
 */
function LogTime( { project, client }: { project: string; client?: string } ) {
	const [ open, setOpen ] = useState( false );
	const queries = useQueryClient();
	return (
		<>
			<Button
				variant="ghost"
				icon={ <ClockPlus size={ 14 } aria-hidden="true" /> }
				onPress={ () => setOpen( true ) }
			>
				{ __( 'Log time', 'cliezoo' ) }
			</Button>
			<Dialog
				isOpen={ open }
				onOpenChange={ setOpen }
				title={ __( 'Log time on this project', 'cliezoo' ) }
			>
				<RecordForm
					entity="time_entries"
					fixed={ { project, ...( client ? { client } : {} ) } }
					sections={ [
						{
							fields: [
								'title',
								'spent_on',
								'minutes',
								'billable',
							],
						},
						{
							title: __(
								'Or when it started and stopped',
								'cliezoo'
							),
							fields: [ 'started_at', 'ended_at' ],
						},
						{
							title: __( 'What it was for', 'cliezoo' ),
							fields: [
								'task',
								'service',
								'description',
								'tags',
							],
						},
					] }
					submitLabel={ __( 'Save it', 'cliezoo' ) }
					onCancel={ () => setOpen( false ) }
					onSaved={ async () => {
						setOpen( false );
						await queries.invalidateQueries( {
							queryKey: [ 'time_entries' ],
						} );
						await queries.invalidateQueries( {
							queryKey: [ '/time_entries' ],
						} );
						toast.success( __( 'Logged.', 'cliezoo' ) );
					} }
				/>
			</Dialog>
		</>
	);
}

export function ProjectTimer( {
	project,
	client,
}: {
	project: string;
	client?: string;
} ) {
	const running = useRunning();
	const { start, stop } = useTimer();
	const [ now, setNow ] = useState( () => Date.now() );
	const entry = running.data?.entry ?? null;
	const mine = !! entry && entry.project?.uid === project;
	const started = mine ? ( entry?.started_at ?? '' ) : '';

	useEffect( () => {
		if ( '' === started ) {
			return undefined;
		}
		// Counted only while this project's own timer runs: a tick every
		// second on a screen with nothing to count is a re-render nobody
		// asked for.
		const tick = window.setInterval( () => setNow( Date.now() ), 1000 );
		return () => window.clearInterval( tick );
	}, [ started ] );

	if ( running.isPending ) {
		return null;
	}

	if ( '' !== started ) {
		const since = elapsed( started, now );
		return (
			<>
				<Button
					variant="secondary"
					icon={ <Square size={ 14 } aria-hidden="true" /> }
					onPress={ stop }
				>
					<span className="tabular-nums">{ since }</span>
					{ /* A duration on its own says nothing about what pressing
				     it would do. */ }
					<span className="sr-only">
						{ sprintf(
							/* translators: %s: how long it has been running, e.g. 1h 20m. */
							__(
								'Stop the timer on this project: %s',
								'cliezoo'
							),
							since
						) }
					</span>
				</Button>
				<LogTime project={ project } client={ client } />
			</>
		);
	}

	return (
		<>
			<Button
				variant="ghost"
				icon={ <Timer size={ 14 } aria-hidden="true" /> }
				onPress={ () =>
					start( {
						project,
						...( client ? { client } : {} ),
					} )
				}
			>
				{ __( 'Track time', 'cliezoo' ) }
			</Button>
			<LogTime project={ project } client={ client } />
		</>
	);
}
