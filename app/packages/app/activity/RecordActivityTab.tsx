/**
 * The Activity tab of any record page: its timeline, by day (B-0276). One
 * component for every record type, told which type it is on.
 */
import { Suspense } from 'react';
import { Skeleton } from '@cliezoo/ui';
import ActivityFeed from './ActivityFeed';

export default function RecordActivityTab( {
	record,
	type,
}: {
	record: Record< string, unknown >;
	type: string;
} ) {
	return (
		<Suspense fallback={ <Skeleton className="h-64" /> }>
			<ActivityFeed
				objectType={ type }
				uid={ String( record.uid ?? '' ) }
			/>
		</Suspense>
	);
}
