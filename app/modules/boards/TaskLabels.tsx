/**
 * Labels on a task.
 *
 * Kitchen has labels, ClientManager has tags, and they are the same idea
 * twice: a coloured word you put on a card so a board can be read at a
 * glance. One of them, then — made on a board when it is that board's
 * vocabulary, or without one when it is the whole studio's.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Plus, X } from 'lucide-react';
import { api, useQuery, useQueryClient, type ApiError } from '@cliezoo/data';
import {
	Button,
	Dialog,
	ErrorState,
	Select,
	Skeleton,
	TextField,
	toast,
} from '@cliezoo/ui';

interface Label {
	uid: string;
	name: string;
	color?: string | null;
}

interface Join {
	uid: string;
	label: { uid: string; label: string } | string | null;
}

/** What a new label can be, so somebody is not asked for a hex code. */
const COLOURS = (): Array< { id: string; label: string } > => [
	{ id: '#0458FB', label: __( 'Blue', 'cliezoo' ) },
	{ id: '#16A34A', label: __( 'Green', 'cliezoo' ) },
	{ id: '#CA8A04', label: __( 'Amber', 'cliezoo' ) },
	{ id: '#DC2626', label: __( 'Red', 'cliezoo' ) },
	{ id: '#8B5CF6', label: __( 'Violet', 'cliezoo' ) },
	{ id: '#64748B', label: __( 'Grey', 'cliezoo' ) },
];

export function TaskLabels( {
	uid,
	board,
	onChanged,
}: {
	uid: string;
	board: string;
	onChanged: () => void;
} ) {
	const queries = useQueryClient();
	const [ busy, setBusy ] = useState( false );
	const [ making, setMaking ] = useState( false );
	const [ picked, setPicked ] = useState( '' );

	// Every label this board can use: its own, and the workspace's.
	const labels = useQuery( {
		queryKey: [ 'labels', 'for', board ],
		queryFn: async () =>
			(
				await api.get< Label[] >( '/labels', {
					filter: JSON.stringify( {
						or: [
							{ field: 'board', op: 'eq', value: board },
							{ field: 'board', op: 'empty' },
						],
					} ),
					sort: 'position',
					limit: 200,
				} )
			).data,
	} );

	const on = useQuery( {
		queryKey: [ 'task_labels', 'of', uid ],
		queryFn: async () =>
			(
				await api.get< Join[] >( '/task_labels', {
					filter: JSON.stringify( {
						field: 'task',
						op: 'eq',
						value: uid,
					} ),
					limit: 50,
				} )
			).data,
	} );

	const refresh = async () => {
		await queries.invalidateQueries( { queryKey: [ 'task_labels' ] } );
		await queries.invalidateQueries( { queryKey: [ 'labels' ] } );
		onChanged();
	};

	const run = async ( work: Promise< unknown >, said: string ) => {
		setBusy( true );
		try {
			await work;
			await refresh();
			toast.success( said );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const uidOf = ( join: Join ): string =>
		typeof join.label === 'string' ? join.label : ( join.label?.uid ?? '' );
	const here = ( on.data ?? [] ).map( uidOf );
	const known = new Map(
		( labels.data ?? [] ).map( ( one ) => [ one.uid, one ] )
	);

	return (
		<section aria-labelledby="task-labels" className="space-y-2">
			<h3 id="task-labels" className="text-sm font-semibold text-fg">
				{ __( 'Labels', 'cliezoo' ) }
			</h3>

			{ ( on.isPending || labels.isPending ) && (
				<Skeleton className="h-6" />
			) }
			{ ( on.isError || labels.isError ) && (
				<ErrorState
					error={ on.error ?? labels.error }
					title={ __( 'The labels could not be loaded.', 'cliezoo' ) }
					onRetry={ () => {
						on.refetch();
						labels.refetch();
					} }
				/>
			) }

			<ul className="flex flex-wrap gap-2">
				{ ( on.data ?? [] ).map( ( join ) => {
					const label = known.get( uidOf( join ) );
					if ( ! label ) {
						return null;
					}
					return (
						<li key={ join.uid }>
							<span
								className="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium text-fg"
								style={ {
									backgroundColor: `${
										label.color ?? '#64748B'
									}22`,
								} }
							>
								<span
									aria-hidden="true"
									className="size-2 shrink-0 rounded-full"
									style={ {
										backgroundColor:
											label.color ?? '#64748B',
									} }
								/>
								{ label.name }
								<Button
									size="sm"
									variant="ghost"
									isDisabled={ busy }
									// Which label, by name: a row of them all
									// saying "Take this label off" is a row
									// of controls nobody can tell apart.
									aria-label={ sprintf(
										/* translators: %s: a label's name. */
										__(
											'Take the %s label off',
											'cliezoo'
										),
										label.name
									) }
									onPress={ () =>
										run(
											api.delete(
												`/task_labels/${ join.uid }`
											),
											__( 'Taken off.', 'cliezoo' )
										)
									}
								>
									<X size={ 12 } aria-hidden="true" />
								</Button>
							</span>
						</li>
					);
				} ) }
				{ ! here.length && on.isSuccess && (
					<li className="text-sm text-muted">
						{ __( 'None on this one.', 'cliezoo' ) }
					</li>
				) }
			</ul>

			<div className="flex flex-wrap items-end gap-2">
				<Select
					label={ __( 'Put a label on', 'cliezoo' ) }
					className="min-w-44"
					items={ ( labels.data ?? [] )
						.filter( ( one ) => ! here.includes( one.uid ) )
						.map( ( one ) => ( {
							id: one.uid,
							label: one.name,
						} ) ) }
					selectedKey={ picked }
					onSelectionChange={ ( key ) => setPicked( String( key ) ) }
				/>
				<Button
					size="sm"
					isDisabled={ ! picked || busy }
					onPress={ () => {
						run(
							api.post( '/task_labels', {
								task: uid,
								label: picked,
							} ),
							__( 'Labelled.', 'cliezoo' )
						);
						setPicked( '' );
					} }
				>
					{ __( 'Add', 'cliezoo' ) }
				</Button>
				<Button
					size="sm"
					variant="ghost"
					icon={ <Plus size={ 14 } aria-hidden="true" /> }
					onPress={ () => setMaking( true ) }
				>
					{ __( 'New label', 'cliezoo' ) }
				</Button>
			</div>

			<NewLabel
				board={ board }
				isOpen={ making }
				onOpenChange={ setMaking }
				onMade={ async ( made ) => {
					await run(
						api.post( '/task_labels', {
							task: uid,
							label: made,
						} ),
						__( 'Labelled.', 'cliezoo' )
					);
				} }
			/>
		</section>
	);
}

/**
 * A label that did not exist yet.
 *
 * @param root0              Props.
 * @param root0.board        The board it belongs to.
 * @param root0.isOpen       Whether the dialog is open.
 * @param root0.onOpenChange Opens and closes it.
 * @param root0.onMade       Called with the new label's uid.
 */
function NewLabel( {
	board,
	isOpen,
	onOpenChange,
	onMade,
}: {
	board: string;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	onMade: ( uid: string ) => void;
} ) {
	const [ name, setName ] = useState( '' );
	const [ color, setColor ] = useState( COLOURS()[ 0 ].id );
	const [ everywhere, setEverywhere ] = useState( false );
	const [ busy, setBusy ] = useState( false );

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="sm"
			title={ __( 'New label', 'cliezoo' ) }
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
								const made = (
									await api.post< { uid: string } >(
										'/labels',
										{
											name: name.trim(),
											color,
											...( everywhere ? {} : { board } ),
										}
									)
								).data;
								setName( '' );
								onOpenChange( false );
								onMade( made.uid );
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
			<div className="space-y-3">
				<TextField
					label={ __( 'What does it say?', 'cliezoo' ) }
					value={ name }
					isRequired
					onChange={ setName }
				/>
				<Select
					label={ __( 'Colour', 'cliezoo' ) }
					items={ COLOURS() }
					selectedKey={ color }
					onSelectionChange={ ( key ) => setColor( String( key ) ) }
				/>
				<Select
					label={ __( 'Who can use it', 'cliezoo' ) }
					items={ [
						{ id: 'board', label: __( 'This board', 'cliezoo' ) },
						{
							id: 'all',
							label: __( 'Every board', 'cliezoo' ),
						},
					] }
					selectedKey={ everywhere ? 'all' : 'board' }
					onSelectionChange={ ( key ) =>
						setEverywhere( 'all' === String( key ) )
					}
				/>
			</div>
		</Dialog>
	);
}
