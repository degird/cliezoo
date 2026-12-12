/**
 * A project's hours and what has been billed for it.
 *
 * Both tabs are the same idea: the records already carry a
 * project, so the tab is the ordinary list with the project filled in. Nothing
 * is copied onto the project and nothing is counted twice — what the money
 * panel on the overview adds up and what these list are the same rows, so they
 * cannot drift apart.
 *
 * A client sees neither. Hours and invoices are a studio's own
 * arithmetic until a studio decides to show them: what a client may see of the
 * money is the portal's business, and it is decided per client rather than by
 * a tab being on a page.
 */
import { Suspense, lazy } from 'react';
import { __ } from '@wordpress/i18n';
import { Banknote, Timer } from 'lucide-react';
import { EmptyState, Skeleton } from '@cliezoo/ui';
import type { EntityListProps } from '../../packages/app/list/EntityList';

// Promised against spent for this project alone (D-0017): the panel was
// only on the Time page, for every project at once.
const Estimates = lazy( () =>
	import( /* webpackChunkName: "time" */ '../time/Estimates' ).then(
		( mod ) => ( { default: mod.Estimates } )
	)
);

const EntityList = lazy(
	() =>
		import(
			/* webpackChunkName: "list" */ '../../packages/app/list/EntityList'
		)
);

type Row = Parameters< NonNullable< EntityListProps[ 'rowHref' ] > >[ 0 ];

/**
 * One list, filtered to this project.
 *
 * @param root0         Props.
 * @param root0.project The project's uid.
 * @param root0.entity  Which records.
 * @param root0.label   What they are called.
 * @param root0.columns The columns to show.
 * @param root0.href    Where a row goes.
 * @param root0.empty   What to say when there are none.
 */
function OfThisProject( {
	project,
	entity,
	label,
	columns,
	href,
	empty,
}: {
	project: string;
	entity: string;
	label: string;
	columns: string[];
	href: ( row: Row ) => string;
	empty: React.ReactNode;
} ) {
	return (
		<Suspense fallback={ <Skeleton className="h-64" /> }>
			<EntityList
				entity={ entity }
				label={ label }
				columns={ columns }
				baseFilter={ {
					and: [ { field: 'project', op: 'eq', value: project } ],
				} }
				rowHref={ href }
				empty={ empty }
			/>
		</Suspense>
	);
}

/**
 * The hours somebody has put into this project.
 * @param root0
 * @param root0.record
 */
export function TimeTab( { record }: { record: Record< string, unknown > } ) {
	const project = String( record.uid ?? '' );
	return (
		<>
			<Suspense fallback={ <Skeleton className="mb-4 h-32" /> }>
				<div className="mb-4">
					<Estimates project={ project } />
				</div>
			</Suspense>
			<OfThisProject
				project={ project }
				entity="time_entries"
				label={ __( 'Time', 'cliezoo' ) }
				columns={ [
					'spent_on',
					'member',
					'task',
					'minutes',
					'billable',
					'description',
				] }
				href={ ( row: Row ) => `/time?entry=${ row.uid }` }
				empty={
					<EmptyState
						icon={ <Timer size={ 22 } aria-hidden="true" /> }
						title={ __( 'No hours on this yet', 'cliezoo' ) }
					>
						{ __(
							'Time is recorded against a task or against the project itself. Whatever turns up here is what the budget on the overview is worked out from.',
							'cliezoo'
						) }
					</EmptyState>
				}
			/>
		</>
	);
}

/**
 * What has been billed for this project, and what is still owed.
 * @param root0
 * @param root0.record
 */
export function InvoicesTab( {
	record,
}: {
	record: Record< string, unknown >;
} ) {
	const project = String( record.uid ?? '' );
	return (
		<OfThisProject
			project={ project }
			entity="invoices"
			label={ __( 'Invoices', 'cliezoo' ) }
			columns={ [
				'number',
				'issue_date',
				'due_date',
				'status',
				'total',
				'due_total',
			] }
			href={ ( row: Row ) => `/invoices/${ row.uid }` }
			empty={
				<EmptyState
					icon={ <Banknote size={ 22 } aria-hidden="true" /> }
					title={ __( 'Nothing billed for this yet', 'cliezoo' ) }
				>
					{ __(
						'An invoice can name the project it is for. Those are the ones that turn up here, and the ones the project’s own numbers count.',
						'cliezoo'
					) }
				</EmptyState>
			}
		/>
	);
}
