/**
 * Every task, from every board.
 *
 * "My tasks" answers what to do next; this answers "where is that thing" —
 * a different question, and the one the universal list is already good at:
 * search, filters, sort, columns, saved views and paging, none of which
 * this module has to build again.
 */
import { Suspense, lazy, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { useNavigate, useSearch } from '@tanstack/react-router';
import { CheckSquare } from 'lucide-react';
import { EmptyState, Skeleton } from '@cliezoo/ui';
import { PageHeader } from '../../shell/Page';
import type { EntityListProps } from '../../packages/app/list/EntityList';

const EntityList = lazy(
	() =>
		import(
			/* webpackChunkName: "list" */ '../../packages/app/list/EntityList'
		)
);
const TaskOverlay = lazy(
	() => import( /* webpackChunkName: "task" */ './TaskOverlay' )
);

type Row = Parameters< NonNullable< EntityListProps[ 'rowMenu' ] > >[ 0 ];

export default function AllTasksScreen() {
	const navigate = useNavigate();
	const search = useSearch( { strict: false } ) as {
		task?: string;
		filter?: unknown;
	};
	const [ changed, setChanged ] = useState( 0 );

	const open = ( uid: string ) =>
		navigate( {
			to: '/tasks',
			// A list opened from a dashboard number keeps its filter.
			search: {
				...( search.filter ? { filter: search.filter } : {} ),
				...( uid ? { task: uid } : {} ),
			} as never,
		} );

	return (
		<>
			<PageHeader title={ __( 'All tasks', 'cliezoo' ) } />

			<Suspense fallback={ <Skeleton className="m-4 h-64" /> }>
				<EntityList
					key={ changed }
					entity="tasks"
					label={ __( 'Tasks', 'cliezoo' ) }
					columns={ [
						'title',
						'board',
						'list',
						'priority',
						'due_date',
						'owner',
					] }
					baseFilter={ {
						and: [ { field: 'parent', op: 'empty' } ],
					} }
					rowHref={ ( row: Row ) => `/tasks?task=${ row.uid }` }
					empty={
						<EmptyState
							icon={
								<CheckSquare size={ 22 } aria-hidden="true" />
							}
							title={ __( 'No tasks yet', 'cliezoo' ) }
						>
							{ __(
								'Tasks live on boards. Make a board, and everything on it turns up here too.',
								'cliezoo'
							) }
						</EmptyState>
					}
				/>
			</Suspense>

			{ !! search.task && (
				<Suspense fallback={ null }>
					<TaskOverlay
						uid={ search.task }
						onClose={ () => open( '' ) }
						onChanged={ () => setChanged( ( at ) => at + 1 ) }
					/>
				</Suspense>
			) }
		</>
	);
}
