/**
 * A client's meetings with the studio, and where to book another.
 *
 * A client could open one meeting from its notification and had nowhere to
 * see the rest. This is their meetings — the ordinary list, which already
 * shows a client only their own company's — and, where the studio has
 * booking pages (Cliezoo Pro), the ones they can book another through.
 */
import { Suspense, lazy } from 'react';
import { __ } from '@wordpress/i18n';
import { CalendarClock } from 'lucide-react';
import { EmptyState, Skeleton } from '@cliezoo/ui';
import { Page, PageHeader } from '../../shell/Page';
import { Slot } from '../../packages/app/slot';

const EntityList = lazy(
	() =>
		import(
			/* webpackChunkName: "list" */ '../../packages/app/list/EntityList'
		)
);

export default function MyMeetings() {
	return (
		<>
			<PageHeader title={ __( 'Meetings', 'cliezoo' ) } />
			<Page>
				<div className="space-y-6">
					{ /* Where to book another (Cliezoo Pro's booking pages). */ }
					<Slot name="meetings.book" badge={ false } />

					<Suspense fallback={ <Skeleton className="h-64" /> }>
						<EntityList
							entity="meetings"
							label={ __( 'Meetings', 'cliezoo' ) }
							columns={ [
								'title',
								'starts_at',
								'minutes',
								'status',
							] }
							rowHref={ ( row ) => `/meetings/${ row.uid }` }
							empty={
								<EmptyState
									icon={
										<CalendarClock
											size={ 22 }
											aria-hidden="true"
										/>
									}
									title={ __( 'No meetings yet', 'cliezoo' ) }
								>
									{ __(
										'A meeting booked with the studio is listed here, with a way to move it or call it off.',
										'cliezoo'
									) }
								</EmptyState>
							}
						/>
					</Suspense>
				</div>
			</Page>
		</>
	);
}
