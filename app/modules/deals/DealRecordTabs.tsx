/**
 * What a deal has to do with the rest of the workspace: the documents sent
 * for it, what has been billed, the meetings about it, and what happened.
 *
 * The same idea as a project's tabs: the records already carry the deal, so
 * each tab is the ordinary list with the deal filled in. Nothing is copied
 * onto the deal, so nothing can drift from the modules that own it.
 */
import { Suspense, lazy } from 'react';
import { __ } from '@wordpress/i18n';
import { Banknote, CalendarDays, FileText } from 'lucide-react';
import { EmptyState, Skeleton } from '@cliezoo/ui';
import type { EntityListProps } from '../../packages/app/list/EntityList';
import { ActivityFeed } from '../../packages/app';

const EntityList = lazy(
	() =>
		import(
			/* webpackChunkName: "list" */ '../../packages/app/list/EntityList'
		)
);

type Row = Parameters< NonNullable< EntityListProps[ 'rowHref' ] > >[ 0 ];

/**
 * One list, filtered to this deal.
 *
 * @param root0         Props.
 * @param root0.deal    The deal's uid.
 * @param root0.entity  Which records.
 * @param root0.label   What they are called.
 * @param root0.columns The columns to show.
 * @param root0.href    Where a row goes.
 * @param root0.empty   What to say when there are none.
 */
function OfThisDeal( {
	deal,
	entity,
	label,
	columns,
	href,
	empty,
}: {
	deal: string;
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
					and: [ { field: 'deal', op: 'eq', value: deal } ],
				} }
				rowHref={ href }
				empty={ empty }
			/>
		</Suspense>
	);
}

/**
 * The quotes, proposals and contracts made for this deal.
 *
 * @param root0        Props.
 * @param root0.record The deal.
 */
export function DocumentsTab( {
	record,
}: {
	record: Record< string, unknown >;
} ) {
	return (
		<OfThisDeal
			deal={ String( record.uid ?? '' ) }
			entity="documents"
			label={ __( 'Documents', 'cliezoo' ) }
			columns={ [
				'number',
				'name',
				'kind',
				'status',
				'value',
				'sent_at',
			] }
			href={ ( row: Row ) => `/documents/${ row.uid }` }
			empty={
				<EmptyState
					icon={ <FileText size={ 22 } aria-hidden="true" /> }
					title={ __( 'No documents for this deal yet', 'cliezoo' ) }
				>
					{ __(
						'A quote or proposal made from this deal starts from its products, and turns up here.',
						'cliezoo'
					) }
				</EmptyState>
			}
		/>
	);
}

/**
 * What has been billed for this deal, and what is still owed.
 *
 * @param root0        Props.
 * @param root0.record The deal.
 */
export function FinancesTab( {
	record,
}: {
	record: Record< string, unknown >;
} ) {
	return (
		<OfThisDeal
			deal={ String( record.uid ?? '' ) }
			entity="invoices"
			label={ __( 'Invoices', 'cliezoo' ) }
			columns={ [
				'number',
				'type',
				'issue_date',
				'status',
				'total',
				'due_total',
			] }
			href={ ( row: Row ) => `/invoices/${ row.uid }` }
			empty={
				<EmptyState
					icon={ <Banknote size={ 22 } aria-hidden="true" /> }
					title={ __(
						'Nothing billed for this deal yet',
						'cliezoo'
					) }
				>
					{ __(
						'An invoice made from this deal’s products, or from a document made for it — a deposit or the bill — turns up here.',
						'cliezoo'
					) }
				</EmptyState>
			}
		/>
	);
}

/**
 * The meetings about this deal.
 *
 * @param root0        Props.
 * @param root0.record The deal.
 */
export function MeetingsTab( {
	record,
}: {
	record: Record< string, unknown >;
} ) {
	return (
		<OfThisDeal
			deal={ String( record.uid ?? '' ) }
			entity="meetings"
			label={ __( 'Meetings', 'cliezoo' ) }
			columns={ [ 'title', 'starts_at', 'minutes', 'owner', 'status' ] }
			href={ ( row: Row ) => `/meetings/${ row.uid }` }
			empty={
				<EmptyState
					icon={ <CalendarDays size={ 22 } aria-hidden="true" /> }
					title={ __( 'No meetings about this deal yet', 'cliezoo' ) }
				>
					{ __(
						'A meeting that names this deal turns up here, booked or held.',
						'cliezoo'
					) }
				</EmptyState>
			}
		/>
	);
}

/**
 * What happened on this deal, in order.
 *
 * @param root0        Props.
 * @param root0.record The deal.
 */
export function EngagementTab( {
	record,
}: {
	record: Record< string, unknown >;
} ) {
	return (
		<Suspense fallback={ <Skeleton className="h-64" /> }>
			<ActivityFeed
				objectType="deals"
				uid={ String( record.uid ?? '' ) }
			/>
		</Suspense>
	);
}
