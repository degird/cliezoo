/**
 * Putting work into a milestone, from any board.
 *
 * Kitchen only lets you do this from the task, one card at a time, which
 * is the wrong way round: a person setting up a phase is looking at the
 * phase and thinking about ten cards, not opening ten cards and thinking
 * about the phase.
 */
import { useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Plus } from 'lucide-react';
import { api, useQuery, useQueryClient, type ApiError } from '@cliezoo/data';
import {
	Button,
	Checkbox,
	Dialog,
	ErrorState,
	SearchField,
	Select,
	Skeleton,
	TextField,
	reportOutcome,
	toast,
} from '@cliezoo/ui';

interface Board {
	uid: string;
	name: string;
}

interface Card {
	uid: string;
	title: string;
	number?: string;
	milestone?: { uid: string; label: string } | null;
	list?: { uid: string; label: string } | null;
}

/** How many cards one board's picker shows at a time. */
const LIMIT = 100;

export function AddWork( {
	uid,
	isOpen,
	onOpenChange,
	onChanged,
}: {
	uid: string;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	onChanged: () => void;
} ) {
	const queries = useQueryClient();
	const [ board, setBoard ] = useState( '' );
	const [ find, setFind ] = useState( '' );
	const [ picked, setPicked ] = useState< string[] >( [] );
	const [ fresh, setFresh ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const boards = useQuery( {
		queryKey: [ 'boards', 'picker' ],
		enabled: isOpen,
		staleTime: 60_000,
		queryFn: async () =>
			(
				await api.get< Board[] >( '/boards', {
					sort: 'name',
					limit: 100,
					fields: 'uid,name',
				} )
			).data,
	} );

	const chosen = board || boards.data?.[ 0 ]?.uid || '';

	const cards = useQuery( {
		queryKey: [ 'tasks', 'for-milestone', chosen, find ],
		enabled: isOpen && !! chosen,
		queryFn: async () =>
			(
				await api.get< Card[] >( '/tasks', {
					filter: JSON.stringify( {
						and: [
							{ field: 'board', op: 'eq', value: chosen },
							{ field: 'parent', op: 'empty' },
							{ field: 'completed_at', op: 'empty' },
						],
					} ),
					...( find ? { q: find } : {} ),
					sort: 'position',
					limit: LIMIT,
				} )
			).data,
	} );

	const put = async () => {
		setBusy( true );
		try {
			const out = (
				await api.post< {
					done: string[];
					failed: Record< string, string >;
				} >( `/milestones/${ uid }/tasks`, { tasks: picked } )
			).data;
			queries.invalidateQueries( { queryKey: [ 'milestones' ] } );
			setPicked( [] );
			onOpenChange( false );
			onChanged();
			reportOutcome( {
				done: out.done.length,
				reasons: Object.values( out.failed ?? {} ),
				said: sprintf(
					/* translators: %d: how many tasks were added. */
					_n(
						'%d task added.',
						'%d tasks added.',
						out.done.length,
						'cliezoo'
					),
					out.done.length
				),
				partly: ( done, failed ) =>
					sprintf(
						/* translators: 1: how many were added, 2: how many were not. */
						__( '%1$d added. %2$d could not be.', 'cliezoo' ),
						done,
						failed
					),
			} );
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
			size="md"
			title={ __( 'Add work to this milestone', 'cliezoo' ) }
			description={ __(
				'From any board. A milestone is allowed to gather work that lives in several places — that is what it is for.',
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
						isDisabled={ ! picked.length }
						onPress={ put }
					>
						{ picked.length
							? sprintf(
									/* translators: %d: how many tasks. */
									_n(
										'Add %d task',
										'Add %d tasks',
										picked.length,
										'cliezoo'
									),
									picked.length
								)
							: __( 'Add them', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="space-y-3">
				{ boards.isPending && <Skeleton className="h-10" /> }
				{ boards.isError && (
					<ErrorState
						error={ boards.error }
						onRetry={ () => boards.refetch() }
					/>
				) }
				{ boards.isSuccess && ! boards.data.length && (
					<p className="text-sm text-muted">
						{ __(
							'There is no board to take work from yet. Make one, put some cards on it, and they can be gathered here.',
							'cliezoo'
						) }
					</p>
				) }

				{ !! boards.data?.length && (
					<Select
						label={ __( 'From which board', 'cliezoo' ) }
						items={ ( boards.data ?? [] ).map( ( one ) => ( {
							id: one.uid,
							label: one.name,
						} ) ) }
						selectedKey={ chosen }
						onSelectionChange={ ( key ) => {
							setBoard( String( key ) );
							setPicked( [] );
						} }
					/>
				) }
				{ !! boards.data?.length && (
					<SearchField
						label={ __( 'Find a card', 'cliezoo' ) }
						placeholder={ __( 'By name or number…', 'cliezoo' ) }
						value={ find }
						onChange={ setFind }
					/>
				) }

				{ !! chosen && (
					<form
						className="flex items-end gap-2"
						onSubmit={ async ( event ) => {
							event.preventDefault();
							if ( busy || '' === fresh.trim() ) {
								return;
							}
							setBusy( true );
							try {
								const made = (
									await api.post< { uid: string } >(
										'/tasks',
										{
											board: chosen,
											title: fresh.trim(),
											milestone: uid,
										}
									)
								).data;
								setFresh( '' );
								setPicked( ( current ) => [
									...current,
									made.uid,
								] );
								queries.invalidateQueries( {
									queryKey: [ 'tasks' ],
								} );
								queries.invalidateQueries( {
									queryKey: [ 'milestones' ],
								} );
								onChanged();
								toast.success(
									__( 'Added to this milestone.', 'cliezoo' )
								);
							} catch ( error ) {
								toast.error( ( error as ApiError ).message );
							} finally {
								setBusy( false );
							}
						} }
					>
						<TextField
							label={ __( 'Or make a new one', 'cliezoo' ) }
							placeholder={ __( 'What needs doing?', 'cliezoo' ) }
							className="flex-1"
							value={ fresh }
							isDisabled={ busy }
							onChange={ setFresh }
						/>
						<Button
							size="sm"
							type="submit"
							isDisabled={ busy || '' === fresh.trim() }
							icon={ <Plus size={ 14 } aria-hidden="true" /> }
						>
							{ __( 'Add', 'cliezoo' ) }
						</Button>
					</form>
				) }

				{ !! chosen && cards.isPending && (
					<Skeleton className="h-40" />
				) }
				{ cards.isError && (
					<ErrorState
						error={ cards.error }
						onRetry={ () => cards.refetch() }
					/>
				) }
				{ cards.isSuccess && ! cards.data.length && (
					// The search is part of the request, so an empty answer
					// after typing says nothing about what is on the board.
					<div className="space-y-2">
						<p className="text-sm text-muted">
							{ find.trim()
								? sprintf(
										/* translators: %s: what was typed. */
										__(
											'Nothing on this board matches “%s”.',
											'cliezoo'
										),
										find.trim()
									)
								: __(
										'Nothing open on this board.',
										'cliezoo'
									) }
						</p>
						{ !! find.trim() && (
							<Button size="sm" onPress={ () => setFind( '' ) }>
								{ __( 'Clear the search', 'cliezoo' ) }
							</Button>
						) }
					</div>
				) }

				<ul className="max-h-72 space-y-1 overflow-y-auto">
					{ ( cards.data ?? [] ).map( ( card ) => {
						const already = card.milestone?.uid === uid;
						return (
							<li key={ card.uid }>
								<Checkbox
									isSelected={
										already || picked.includes( card.uid )
									}
									isReadOnly={ already }
									onChange={ ( on: boolean ) =>
										already
											? undefined
											: setPicked( ( current ) =>
													on
														? [
																...current,
																card.uid,
															]
														: current.filter(
																( one ) =>
																	one !==
																	card.uid
															)
												)
									}
								>
									<span className="text-sm text-fg">
										{ card.title }
									</span>
									{ already && (
										<span className="ms-2 text-xs text-subtle">
											{ __( 'already in it', 'cliezoo' ) }
										</span>
									) }
									{ ! already && !! card.milestone && (
										<span className="ms-2 text-xs text-subtle">
											{ sprintf(
												/* translators: %s: another milestone's name. */
												__( 'in %s', 'cliezoo' ),
												card.milestone.label
											) }
										</span>
									) }
								</Checkbox>
							</li>
						);
					} ) }
				</ul>
			</div>
		</Dialog>
	);
}
