/**
 * How far a client has got with a questionnaire, in words.
 *
 * The server works it out (FormPage::progress): not started, in progress with
 * so many questions left, submitted, reviewed. This only says it, the same way
 * on the studio's list, the studio's screen and the client's own page.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatDate } from '@cliezoo/data';
import { Badge, type BadgeTone } from '@cliezoo/ui';

export type Progress = {
	state: 'not_started' | 'in_progress' | 'submitted' | 'reviewed';
	total: number;
	left: number;
	saved_at: string;
};

/**
 * Whether a record carries progress.
 *
 * @param value What the record says.
 */
export function progressOf( value: unknown ): Progress | null {
	if ( ! value || 'object' !== typeof value ) {
		return null;
	}
	const state = ( value as Progress ).state;
	return [ 'not_started', 'in_progress', 'submitted', 'reviewed' ].includes(
		state
	)
		? ( value as Progress )
		: null;
}

/**
 * The words for it.
 *
 * @param progress How far they have got.
 * @param mine     Whether the reader is the client it was sent to.
 */
export function progressWords( progress: Progress, mine = false ): string {
	switch ( progress.state ) {
		case 'in_progress':
			return sprintf(
				/* translators: %d: how many questions are left. */
				_n(
					'In progress — %d question left',
					'In progress — %d questions left',
					progress.left,
					'cliezoo'
				),
				progress.left
			);
		case 'submitted':
			return mine
				? __( 'Sent in', 'cliezoo' )
				: __( 'Submitted, not read yet', 'cliezoo' );
		case 'reviewed':
			return mine
				? __( 'Sent in and read', 'cliezoo' )
				: __( 'Reviewed', 'cliezoo' );
		default:
			return __( 'Not started', 'cliezoo' );
	}
}

/**
 * A badge saying how far they have got.
 *
 * @param root0          Props.
 * @param root0.progress How far they have got.
 * @param root0.mine     Whether the reader is the client it was sent to.
 */
export function QuestionnaireProgress( {
	progress,
	mine = false,
}: {
	progress: Progress;
	mine?: boolean;
} ) {
	const TONES: Record< Progress[ 'state' ], BadgeTone > = {
		not_started: 'neutral',
		in_progress: 'warning',
		submitted: 'success',
		reviewed: 'success',
	};
	const tone = TONES[ progress.state ];
	return (
		<span className="inline-flex flex-wrap items-center gap-2">
			<Badge tone={ tone }>{ progressWords( progress, mine ) }</Badge>
			{ 'in_progress' === progress.state && !! progress.saved_at && (
				<span className="text-xs text-muted">
					{ sprintf(
						/* translators: %s: a date. */
						__( 'Saved %s', 'cliezoo' ),
						formatDate( progress.saved_at )
					) }
				</span>
			) }
		</span>
	);
}
