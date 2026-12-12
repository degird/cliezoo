/**
 * The boards of one client or one project, on its own page.
 *
 * A project usually has one board and people expect to land on it, so a
 * single board opens straight away rather than making somebody click
 * through a list of one.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { Link } from '@tanstack/react-router';
import { Plus } from 'lucide-react';
import { api, can, getBoot, useQuery, type ApiError } from '@cliezoo/data';
import {
	Button,
	Dialog,
	EmptyState,
	ErrorState,
	Skeleton,
	TextField,
	toast,
} from '@cliezoo/ui';

interface BoardRow {
	uid: string;
	name: string;
	description?: string;
}

export function BoardsTab( {
	type,
	record,
}: {
	/** The entity this tab is on: clients or projects. */
	type: string;
	record: Record< string, unknown >;
} ) {
	const uid = String( record.uid );
	const [ adding, setAdding ] = useState( false );
	const canMake = can.toggle( getBoot().user, 'create_boards' );
	const field = 'projects' === type ? 'project' : 'client';

	const boards = useQuery( {
		queryKey: [ 'boards', 'of', type, uid ],
		queryFn: async () =>
			(
				await api.get< BoardRow[] >( '/boards', {
					filter: JSON.stringify( {
						field,
						op: 'eq',
						value: uid,
					} ),
					sort: 'name',
					limit: 50,
				} )
			).data,
	} );

	const make = async ( name: string ) => {
		const board = (
			await api.post< { uid: string } >( '/boards', {
				name,
				[ field ]: uid,
			} )
		).data;
		await boards.refetch();
		return board;
	};

	return (
		<div className="space-y-4">
			{ boards.isPending && <Skeleton className="h-32" /> }
			{ boards.isError && (
				<ErrorState
					error={ boards.error }
					onRetry={ () => boards.refetch() }
				/>
			) }

			{ !! boards.data && ! boards.data.length && (
				<EmptyState title={ __( 'No board here yet', 'cliezoo' ) }>
					{ 'projects' === type
						? __(
								"A board is where this project's work lives: a column per status, a card per job.",
								'cliezoo'
							)
						: __(
								"A board here is for work that is this client's but not one project's.",
								'cliezoo'
							) }
				</EmptyState>
			) }

			{ !! boards.data?.length && (
				<ul className="grid gap-3 sm:grid-cols-2">
					{ boards.data.map( ( board ) => (
						<li key={ board.uid }>
							<Link
								to="/boards/$uid"
								params={ { uid: board.uid } }
								className="block rounded-xl border border-line bg-raised p-4 transition hover:border-accent/60"
							>
								<span className="font-medium text-fg">
									{ board.name }
								</span>
								{ !! board.description && (
									<span className="mt-1 line-clamp-2 block text-sm text-muted">
										{ board.description }
									</span>
								) }
							</Link>
						</li>
					) ) }
				</ul>
			) }

			{ canMake && (
				<Button
					icon={ <Plus size={ 15 } aria-hidden="true" /> }
					onPress={ () => setAdding( true ) }
				>
					{ __( 'New board', 'cliezoo' ) }
				</Button>
			) }

			<NewBoard
				isOpen={ adding }
				onOpenChange={ setAdding }
				onMake={ make }
			/>
		</div>
	);
}

/**
 * A board for this record.
 *
 * @param root0              Props.
 * @param root0.isOpen       Whether the dialog is open.
 * @param root0.onOpenChange Opens and closes it.
 * @param root0.onMake       Makes it.
 */
function NewBoard( {
	isOpen,
	onOpenChange,
	onMake,
}: {
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	onMake: ( name: string ) => Promise< unknown >;
} ) {
	const [ name, setName ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="sm"
			title={ __( 'New board', 'cliezoo' ) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						isDisabled={ '' === name.trim() }
						onPress={ async () => {
							setBusy( true );
							try {
								await onMake( name.trim() );
								setName( '' );
								onOpenChange( false );
								toast.success( __( 'Board made.', 'cliezoo' ) );
							} catch ( error ) {
								toast.error( ( error as ApiError ).message );
							} finally {
								setBusy( false );
							}
						} }
					>
						{ __( 'Make it', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<TextField
				label={ __( 'Name', 'cliezoo' ) }
				value={ name }
				isRequired
				onChange={ setName }
			/>
		</Dialog>
	);
}

export default BoardsTab;
