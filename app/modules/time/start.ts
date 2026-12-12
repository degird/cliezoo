/**
 * Starting a timer from somewhere that is not the timer.
 *
 * Kept in its own file so the command palette can reach it without
 * pulling the Time screen in behind it.
 */
import { __, sprintf } from '@wordpress/i18n';
import { api, queryClient, type ApiError } from '@cliezoo/data';
import { toast } from '@cliezoo/ui';
import { labelOf, type Entry } from './TimerButton';

/**
 * Starts one, says what it stopped, and tells the top bar: started from
 * the palette, the old timer kept counting there for a minute.
 *
 * @param on What it is for: project, task, client, title.
 */
export async function startTimer(
	on: Record< string, unknown > = {}
): Promise< void > {
	try {
		const { data } = await api.post< { stopped: Entry | null } >(
			'/time/start',
			on
		);
		toast.success(
			data?.stopped
				? sprintf(
						/* translators: %s: what the previous timer was for. */
						__( 'Started, and %s was stopped.', 'cliezoo' ),
						labelOf( data.stopped )
					)
				: __( 'Timer started.', 'cliezoo' )
		);
		queryClient.invalidateQueries( { queryKey: [ 'time' ] } );
		queryClient.invalidateQueries( { queryKey: [ 'time_entries' ] } );
	} catch ( error ) {
		toast.error( ( error as ApiError ).message );
	}
}
