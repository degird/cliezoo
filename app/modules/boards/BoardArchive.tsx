/**
 * What was archived off a board.
 *
 * "Archive everything in this list" has been on the list menu since the
 * module was built, and there was nowhere to look afterwards: the cards
 * left the board and the only way to find one again was the global search.
 * Archiving is meant to be reversible, so this is the other half of it.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Undo2 } from 'lucide-react';
import {
	api,
	formatRelative,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Button,
	Dialog,
	EmptyState,
	ErrorState,
	Skeleton,
	toast,
} from '@cliezoo/ui';

interface Archived {
	uid: string;
	number?: string;
	title: string;
	archived_at?: string | null;
}

export function BoardArchive( {
	board,
	isOpen,
	onOpenChange,
	onChanged,
}: {
	board: string;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	onChanged: () => void;
} ) {
	const queries = useQueryClient();

	const cards = useQuery( {
		queryKey: [ 'tasks', 'archived', board ],
		enabled: isOpen,
		queryFn: async () =>
			(
				await api.get< Archived[] >( '/tasks', {
					state: 'archived',
					filter: JSON.stringify( {
						field: 'board',
						op: 'eq',
						value: board,
					} ),
					sort: '-updated_at',
					limit: 100,
				} )
			).data,
	} );

	const back = async ( uid: string, title: string ) => {
		try {
			await api.post( `/tasks/${ uid }/unarchive` );
			queries.invalidateQueries( { queryKey: [ 'tasks' ] } );
			onChanged();
			toast.success(
				sprintf(
					/* translators: %s: the card's name. */
					__( '"%s" is back on the board.', 'cliezoo' ),
					title
				)
			);
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="md"
			title={ __( 'What has been archived', 'cliezoo' ) }
			description={ __(
				'Cards taken off this board. Nothing here has been deleted.',
				'cliezoo'
			) }
		>
			{ cards.isPending && <Skeleton className="h-40" /> }
			{ cards.isError && (
				<ErrorState
					error={ cards.error }
					onRetry={ () => cards.refetch() }
				/>
			) }
			{ cards.isSuccess && ! cards.data.length && (
				<EmptyState title={ __( 'Nothing is archived', 'cliezoo' ) }>
					{ __(
						'Archiving a card, or emptying a finished list into the archive, puts it here.',
						'cliezoo'
					) }
				</EmptyState>
			) }

			<ul className="divide-y divide-line">
				{ ( cards.data ?? [] ).map( ( card ) => (
					<li
						key={ card.uid }
						className="flex items-center justify-between gap-3 py-2"
					>
						<div className="min-w-0">
							<p className="truncate text-sm text-fg">
								{ card.title }
							</p>
							<p className="text-xs text-subtle">
								{ card.archived_at
									? sprintf(
											/* translators: %s: how long ago. */
											__( 'Archived %s', 'cliezoo' ),
											formatRelative( card.archived_at )
										)
									: ( card.number ?? '' ) }
							</p>
						</div>
						<Button
							size="sm"
							variant="secondary"
							icon={ <Undo2 size={ 14 } aria-hidden="true" /> }
							onPress={ () => back( card.uid, card.title ) }
						>
							{ __( 'Put it back', 'cliezoo' ) }
						</Button>
					</li>
				) ) }
			</ul>
		</Dialog>
	);
}
