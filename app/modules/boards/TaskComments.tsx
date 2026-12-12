/**
 * The conversation on a task.
 *
 * The platform's comments on the task, shown by the panel every record's
 * discussion uses. Keyed by task, so opening another task starts afresh —
 * its own draft, and nothing half-answered from the last one.
 */
import { CommentsPanel } from '../../packages/app/composer/CommentsPanel';

export function TaskComments( { uid }: { uid: string } ) {
	return <CommentsPanel key={ uid } type="tasks" uid={ uid } />;
}
