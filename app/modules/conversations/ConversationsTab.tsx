/**
 * The conversations of one client or one project.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { Plus } from 'lucide-react';
import { can, getBoot } from '@cliezoo/data';
import { Button, ErrorState, Skeleton } from '@cliezoo/ui';
import { ConversationList, NoConversations } from './ConversationList';
import { NewThreadDialog } from './NewConversation';
import { useInbox } from './useInbox';

export default function ConversationsTab( {
	type,
	record,
}: {
	type: string;
	record: Record< string, unknown >;
} ) {
	const uid = String( record.uid );
	const key = 'projects' === type ? 'project' : 'client';
	const user = getBoot().user;
	const canStart =
		'client' === user?.kind
			? can.add( user, 'conversations' )
			: can.toggle( user, 'create_conversations' );
	const [ adding, setAdding ] = useState( false );
	const list = useInbox( { box: 'all', [ key ]: uid } );
	const rows = ( list.data?.pages ?? [] ).flatMap( ( page ) => page.data );

	return (
		<div className="space-y-3">
			{ canStart && (
				<div className="flex justify-end">
					<Button
						variant="primary"
						size="sm"
						icon={ <Plus size={ 14 } aria-hidden="true" /> }
						onPress={ () => setAdding( true ) }
					>
						{ __( 'New conversation', 'cliezoo' ) }
					</Button>
				</div>
			) }
			<div className="overflow-hidden rounded-lg border border-line bg-raised">
				{ list.isPending && <Skeleton className="h-24" /> }
				{ list.isError && (
					<ErrorState
						error={ list.error }
						onRetry={ () => list.refetch() }
					/>
				) }
				{ list.isSuccess && ! rows.length && (
					<NoConversations
						actions={
							canStart && (
								<Button
									size="sm"
									variant="primary"
									onPress={ () => setAdding( true ) }
								>
									{ __( 'New conversation', 'cliezoo' ) }
								</Button>
							)
						}
					/>
				) }
				{ !! rows.length && <ConversationList rows={ rows } compact /> }
			</div>
			{ list.hasNextPage && (
				<Button
					variant="ghost"
					isPending={ list.isFetchingNextPage }
					onPress={ () => list.fetchNextPage() }
				>
					{ __( 'Show more', 'cliezoo' ) }
				</Button>
			) }
			<NewThreadDialog
				key={ adding ? 'open' : 'shut' }
				isOpen={ adding }
				onOpenChange={ setAdding }
				fixed={ { [ key ]: uid } }
			/>
		</div>
	);
}
