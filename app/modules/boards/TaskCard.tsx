/**
 * The face of a card: what you can tell about a task without opening it.
 *
 * Kitchen shows a title, labels and a checklist count. ClientManager shows
 * a title and an avatar. Between them they leave out the two things people
 * scan a board for — whether it is late, and whether it matters — so both
 * are here, and both are words as well as colours.
 */
import type { ReactNode } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	CalendarClock,
	AlignLeft,
	CheckSquare,
	ListTree,
	MessageSquare,
	Paperclip,
	Timer,
} from 'lucide-react';
import { formatDate, todayHere } from '@cliezoo/data';
import { Avatar, Badge, cx } from '@cliezoo/ui';
import { RecordIcon } from '../../packages/app/RecordIcon';
import { hours } from '../time/hours';

export interface TaskRow {
	uid: string;
	number?: string;
	title: string;
	priority?: string;
	/** Its type, from the workspace's list. */
	type?: string | null;
	start_date?: string | null;
	due_date?: string | null;
	completed_at?: string | null;
	client_visible?: boolean;
	list?: { uid: string; label: string } | null;
	owner?: { uid: string; label: string } | null;
	assignees?: Array< { uid: string; label: string } >;
	/** People told what happens to it without being asked to do it. */
	watchers?: Array< { uid: string; label: string } >;
	/**
	 * Whether the person reading is following it. Only answered when a task
	 * is opened on its own — a board asks about everyone's cards at once and
	 * cannot answer a question about one person.
	 */
	watching?: boolean;
	labels?: Array< { uid: string; label: string; color?: string } >;
	checklist?: { done: number; total: number };
	/** The repeat rule, when there is one. */
	recurrence?: unknown;
	next_repeat?: string | null;
	board?: { uid: string; label: string } | null;
	project?: { uid: string; label: string } | null;
	/** When it was made. */
	created_at?: string | null;
	client?: { uid: string; label: string } | null;
	milestone?: { uid: string; label: string } | null;
	comments?: number;
	files?: number;
	/** Minutes tracked on it, for somebody who may see time. */
	minutes?: number;
	/**
	 * The cover file, as a reference the serializer resolved. The REST key
	 * drops only the `_id` of `cover_file_id`, so it is not `cover`.
	 */
	cover_file?: { uid: string; label: string } | null;
	/** A ready-to-use address for it, when the board supplied one. */
	cover_url?: string | null;
	/** What it is about, as markdown or the older HTML. */
	description?: string | null;
	icon?: string | null;
	completed_by?: { uid: string; label: string } | null;
	parent?: { uid: string; label: string } | null;
	custom?: Record< string, unknown >;
	/** Whether it has a description, for the card's small signs. */
	described?: boolean;
	subtasks?: { done: number; total: number };
	/**
	 * Everything under it, subtasks of subtasks included — what a move to
	 * another board would carry. Only answered when a task is opened on its
	 * own; a board does not ask.
	 */
	subtree?: number;
	/** Whether something happened to it the reader has not seen. */
	unread?: boolean;
}

const TONE: Record< string, string > = {
	urgent: 'border-danger/60 bg-danger/5',
	high: 'border-warning/60',
};

/**
 * What a priority is called. Colour alone is not a label.
 *
 * @param priority The priority.
 */
export function priorityLabel( priority: string ): string {
	const names: Record< string, string > = {
		urgent: __( 'Urgent', 'cliezoo' ),
		high: __( 'High', 'cliezoo' ),
		normal: __( 'Normal', 'cliezoo' ),
		low: __( 'Low', 'cliezoo' ),
	};
	return names[ priority ] ?? priority;
}

/**
 * Whether a date has gone by, for a task that is not finished.
 *
 * @param task The task.
 */
export function isLate( task: TaskRow ): boolean {
	if ( ! task.due_date || task.completed_at ) {
		return false;
	}
	// Past the workspace's day, as the server counts it, not the reader's
	// browser's: a card was late in one office and not in the other.
	return task.due_date.slice( 0, 10 ) < todayHere();
}

/**
 * Who a card is on, as a sentence.
 *
 * Everybody is named, not only the three the row has room to draw: the
 * stack of faces is a picture, and "+2" is a picture of a number.
 *
 * @param people The people it is on.
 */
export function assigneesLabel(
	people: Array< { label: string } > = []
): string {
	if ( ! people.length ) {
		return '';
	}
	return sprintf(
		/* translators: %s: a list of names, separated by commas. */
		__( 'On it: %s', 'cliezoo' ),
		people.map( ( one ) => one.label ).join( ', ' )
	);
}

export function TaskCard( {
	task,
	tint,
	where,
	menu,
}: {
	task: TaskRow;
	/** The colour this list paints its cards, when it has one. */
	tint?: string | null;
	/**
	 * Where the card lives, for the screens that gather work from several
	 * places: on a milestone spanning three boards you cannot otherwise
	 * tell which board any card is on.
	 */
	where?: string | null;
	/** The card's own "…" menu, shown on hover and focus. */
	menu?: ReactNode;
} ) {
	const late = isLate( task );
	const done = !! task.completed_at;
	const checks = task.checklist;

	return (
		<article
			className={ cx(
				'group relative w-full rounded-lg border border-line bg-raised p-3 text-start shadow-sm transition hover:border-accent/60',
				TONE[ String( task.priority ) ],
				done && 'opacity-70'
			) }
			style={ tint ? { backgroundColor: `${ tint }1f` } : undefined }
		>
			{ !! menu && (
				<div className="absolute end-1.5 top-1.5 z-10 [&_button]:group-focus-within:opacity-100 [@media(hover:none)]:[&_button]:opacity-100">
					{ menu }
				</div>
			) }

			{ !! task.cover_url && (
				<img
					src={ task.cover_url }
					alt=""
					className="mb-2 h-20 w-full rounded object-cover"
				/>
			) }

			{ !! task.labels?.length && (
				<ul className="mb-1.5 flex flex-wrap gap-1">
					{ task.labels.map( ( label ) => (
						<li key={ label.uid }>
							<span
								className="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium text-fg"
								style={ {
									backgroundColor: `${
										label.color ?? '#64748B'
									}22`,
								} }
							>
								<span
									aria-hidden="true"
									className="size-2 shrink-0 rounded-full"
									style={ {
										backgroundColor:
											label.color ?? '#64748B',
									} }
								/>
								{ label.label }
							</span>
						</li>
					) ) }
				</ul>
			) }

			<p
				className={ cx(
					'text-sm font-medium text-fg',
					done && 'line-through'
				) }
			>
				{ !! task.icon && (
					<RecordIcon
						name={ task.icon }
						size={ 14 }
						className="me-1 inline align-[-2px] text-muted"
					/>
				) }
				{ task.title }
				{ !! task.unread && (
					<span className="ms-1.5 inline-block size-2 rounded-full bg-accent align-middle">
						<span className="sr-only">
							{ __( 'Something new on it', 'cliezoo' ) }
						</span>
					</span>
				) }
			</p>

			<div className="mt-2 flex flex-wrap items-center gap-2 text-xs text-muted">
				{ !! task.number && (
					<span className="tabular-nums text-subtle">
						{ task.number }
					</span>
				) }

				{ !! where && (
					<span className="truncate text-subtle">{ where }</span>
				) }

				{ 'normal' !== task.priority && !! task.priority && (
					<Badge
						tone={
							'urgent' === task.priority ? 'danger' : 'warning'
						}
					>
						{ priorityLabel( String( task.priority ) ) }
					</Badge>
				) }

				{ !! task.due_date && (
					<span
						className={ cx(
							'inline-flex items-center gap-1',
							late && 'font-medium text-danger'
						) }
					>
						<CalendarClock size={ 13 } aria-hidden="true" />
						{ late
							? sprintf(
									/* translators: %s: a date. */
									__( 'Late — was due %s', 'cliezoo' ),
									formatDate( task.due_date )
								)
							: sprintf(
									/* translators: %s: a date. */
									__( 'Due %s', 'cliezoo' ),
									formatDate( task.due_date )
								) }
					</span>
				) }

				{ !! task.described && (
					<span
						className="inline-flex items-center"
						title={ __( 'It has a description', 'cliezoo' ) }
					>
						<AlignLeft size={ 13 } aria-hidden="true" />
						<span className="sr-only">
							{ __( 'It has a description', 'cliezoo' ) }
						</span>
					</span>
				) }

				{ !! task.subtasks?.total && (
					<span
						className="inline-flex items-center gap-1"
						title={ sprintf(
							/* translators: 1: how many are done, 2: how many there are. */
							__( '%1$d of %2$d subtasks done', 'cliezoo' ),
							task.subtasks.done,
							task.subtasks.total
						) }
					>
						<ListTree size={ 13 } aria-hidden="true" />
						{ `${ task.subtasks.done }/${ task.subtasks.total }` }
					</span>
				) }

				{ !! checks?.total && (
					<span
						className="inline-flex items-center gap-1"
						title={ sprintf(
							/* translators: 1: how many are done, 2: how many there are. */
							__( '%1$d of %2$d done', 'cliezoo' ),
							checks.done,
							checks.total
						) }
					>
						<CheckSquare size={ 13 } aria-hidden="true" />
						{ `${ checks.done }/${ checks.total }` }
					</span>
				) }

				{ !! task.comments && (
					<span className="inline-flex items-center gap-1">
						<MessageSquare size={ 13 } aria-hidden="true" />
						<span className="sr-only">
							{ sprintf(
								/* translators: %d: how many comments. */
								_n(
									'%d comment',
									'%d comments',
									task.comments,
									'cliezoo'
								),
								task.comments
							) }
						</span>
						<span aria-hidden="true">{ task.comments }</span>
					</span>
				) }

				{ !! task.files && (
					<span className="inline-flex items-center gap-1">
						<Paperclip size={ 13 } aria-hidden="true" />
						{ /* Said as well as shown, the way the comment
						     count above it is: a paperclip and a bare
						     number announce as nothing at all. */ }
						<span className="sr-only">
							{ sprintf(
								/* translators: %d: how many files. */
								_n(
									'%d file',
									'%d files',
									task.files,
									'cliezoo'
								),
								task.files
							) }
						</span>
						<span aria-hidden="true">{ task.files }</span>
					</span>
				) }

				{ !! task.minutes && (
					<span className="inline-flex items-center gap-1">
						<Timer size={ 13 } aria-hidden="true" />
						<span className="sr-only">
							{ sprintf(
								/* translators: %s: time tracked, e.g. 2h 30m. */
								__( '%s tracked', 'cliezoo' ),
								hours( task.minutes )
							) }
						</span>
						<span aria-hidden="true">
							{ hours( task.minutes ) }
						</span>
					</span>
				) }

				{ !! task.client_visible && (
					<Badge tone="neutral">
						{ __( 'Client sees this', 'cliezoo' ) }
					</Badge>
				) }

				{ !! task.assignees?.length && (
					<span className="ms-auto flex -space-x-1.5">
						{ /* Avatars are decoration — they are aria-hidden
						     wherever they appear — so whose card this is
						     has to be said here, and everybody is named,
						     including the ones the row has no room for. */ }
						<span className="sr-only">
							{ assigneesLabel( task.assignees ) }
						</span>
						{ task.assignees.slice( 0, 3 ).map( ( person ) => (
							<Avatar
								key={ person.uid }
								name={ person.label }
								size="xs"
							/>
						) ) }
						{ task.assignees.length > 3 && (
							<span
								aria-hidden="true"
								className="ps-2 text-xs text-subtle"
							>
								{ sprintf(
									/* translators: %d: how many more people. */
									__( '+%d', 'cliezoo' ),
									task.assignees.length - 3
								) }
							</span>
						) }
					</span>
				) }
			</div>
		</article>
	);
}
