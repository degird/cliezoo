/**
 * Every board, and the two lists that cut across them.
 */
import { useState } from 'react';
import { useCreating } from '../../packages/app/useAskedToCreate';
import { __ } from '@wordpress/i18n';
import { Link, useNavigate } from '@tanstack/react-router';
import { Columns3, Plus } from 'lucide-react';
import {
	api,
	can,
	getBoot,
	useList,
	useQuery,
	type ApiError,
} from '@cliezoo/data';
import {
	Button,
	Dialog,
	EmptyState,
	ErrorState,
	Select,
	Skeleton,
	TextField,
	buttonClass,
	cx,
	toast,
} from '@cliezoo/ui';
import { PageHeader } from '../../shell/Page';

interface BoardRow {
	uid: string;
	name: string;
	description?: string;
	color?: string | null;
	client?: { uid: string; label: string } | null;
	project?: { uid: string; label: string } | null;
}

export default function BoardsScreen() {
	const [ adding, setAdding ] = useCreating( true, false );
	const canMake = can.toggle( getBoot().user, 'create_boards' );

	const boards = useList< BoardRow >(
		'/boards',
		{ sort: 'name' },
		{
			limit: 100,
		}
	);
	const rows = ( boards.data?.pages ?? [] ).flatMap( ( page ) => page.data );

	return (
		<>
			<PageHeader
				title={ __( 'Boards', 'cliezoo' ) }
				actions={
					<>
						{ /*
						 * A link that looks like a button, rather than a
						 * link inside one: the pair is two tab stops and
						 * announces as a button containing a link, which
						 * is neither of the things it is.
						 */ }
						<Link
							to="/my-tasks"
							className={ buttonClass( 'ghost', 'sm' ) }
						>
							{ __( 'My tasks', 'cliezoo' ) }
						</Link>
						{ canMake && (
							<Button
								variant="primary"
								icon={ <Plus size={ 15 } aria-hidden="true" /> }
								onPress={ () => setAdding( true ) }
							>
								{ __( 'New board', 'cliezoo' ) }
							</Button>
						) }
					</>
				}
			/>

			<div className="space-y-4 p-4">
				{ boards.isPending && <Skeleton className="h-40" /> }
				{ boards.isError && (
					<ErrorState
						error={ boards.error }
						onRetry={ () => boards.refetch() }
					/>
				) }

				{ ! boards.isPending && ! boards.isError && ! rows.length && (
					<EmptyState title={ __( 'No boards yet', 'cliezoo' ) }>
						{ /*
						 * Advice for a button that is not there reads as a
						 * broken screen, so somebody who may not make a
						 * board is told that instead.
						 */ }
						{ canMake
							? __(
									'A board is a set of lists, and a list is a status. Make one for a project, or one for the studio, and drag the work across it.',
									'cliezoo'
								)
							: __(
									'A board is a set of lists, and a list is a status. Your role does not include making one — ask somebody who can, and it will show up here.',
									'cliezoo'
								) }
					</EmptyState>
				) }

				{ rows.length > 0 && (
					<ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
						{ rows.map( ( board ) => (
							<li key={ board.uid }>
								<Link
									to="/boards/$uid"
									params={ { uid: board.uid } }
									className={ cx(
										'flex h-full flex-col gap-1 rounded-xl border border-line bg-raised p-4 transition hover:border-accent/60'
									) }
								>
									<span className="flex items-center gap-2">
										<span
											aria-hidden="true"
											className="size-2.5 rounded-full"
											style={ {
												backgroundColor:
													board.color ?? '#0458FB',
											} }
										/>
										<span className="font-medium text-fg">
											{ board.name }
										</span>
									</span>
									{ !! board.description && (
										<span className="line-clamp-2 text-sm text-muted">
											{ board.description }
										</span>
									) }
									<span className="mt-auto pt-2 text-xs text-subtle">
										{ board.project?.label ??
											board.client?.label ??
											__(
												"The studio's own",
												'cliezoo'
											) }
									</span>
								</Link>
							</li>
						) ) }
					</ul>
				) }

				{ boards.hasNextPage && (
					<Button
						variant="secondary"
						isPending={ boards.isFetchingNextPage }
						onPress={ () => boards.fetchNextPage() }
					>
						{ __( 'Show more', 'cliezoo' ) }
					</Button>
				) }
			</div>

			<NewBoardDialog isOpen={ adding } onOpenChange={ setAdding } />
		</>
	);
}

/**
 * A new board, which lands on it.
 *
 * @param root0              Props.
 * @param root0.isOpen       Whether the dialog is open.
 * @param root0.onOpenChange Opens and closes it.
 */
function NewBoardDialog( {
	isOpen,
	onOpenChange,
}: {
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
} ) {
	const navigate = useNavigate();
	const [ name, setName ] = useState( '' );
	const [ template, setTemplate ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const templates = useQuery( {
		queryKey: [ 'list_templates', 'list', {} ],
		enabled: isOpen,
		queryFn: async () =>
			(
				await api.get< Array< { uid: string; name: string } > >(
					'/list_templates',
					{ sort: 'name', limit: 50 }
				)
			).data,
	} );

	const make = async () => {
		if ( busy || '' === name.trim() ) {
			return;
		}
		setBusy( true );
		try {
			const board = (
				await api.post< { uid: string } >( '/boards', {
					name: name.trim(),
					...( template ? { list_template: template } : {} ),
				} )
			).data;
			setName( '' );
			onOpenChange( false );
			toast.success( __( 'Board made.', 'cliezoo' ) );
			navigate( { to: '/boards/$uid', params: { uid: board.uid } } );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="sm"
			title={ __( 'New board', 'cliezoo' ) }
			description={ __(
				'It starts with the lists your workspace uses. You can change them.',
				'cliezoo'
			) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						isDisabled={ '' === name.trim() }
						icon={ <Columns3 size={ 15 } aria-hidden="true" /> }
						onPress={ make }
					>
						{ __( 'Make it', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="space-y-3">
				<TextField
					label={ __( 'Name', 'cliezoo' ) }
					value={ name }
					isRequired
					onChange={ setName }
				/>
				{ !! templates.data?.length && (
					<Select
						label={ __( 'Start from', 'cliezoo' ) }
						description={ __(
							'A set of lists somebody saved.',
							'cliezoo'
						) }
						items={ [
							{
								id: '',
								label: __( 'The usual lists', 'cliezoo' ),
							},
							...templates.data.map( ( one ) => ( {
								id: one.uid,
								label: one.name,
							} ) ),
						] }
						selectedKey={ template }
						onSelectionChange={ ( key ) =>
							setTemplate( String( key ) )
						}
					/>
				) }
			</div>
		</Dialog>
	);
}
