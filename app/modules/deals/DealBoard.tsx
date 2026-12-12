/**
 * The pipeline, as a board that says what each column is worth.
 *
 * A column showing eight deals says less than a column showing eight deals
 * worth £40,000 of which £20,000 is likely, and a studio reading a board
 * without those numbers is reading a to-do list. So every column carries its
 * count, its total and what that total is worth allowing for the chance of
 * each deal happening — and the totals are the server's arithmetic, because
 * three screens each adding up their own version is three chances to disagree
 * about the number a studio plans its year on.
 *
 * Dragging a card is moving the deal, which may also close it: the stage says
 * whether a deal is over, so the board and the record cannot disagree.
 */
import { useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { useNavigate } from '@tanstack/react-router';
import {
	api,
	formatMoney,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Alert,
	Badge,
	Button,
	Dialog,
	DragList,
	ErrorState,
	Skeleton,
	TextField,
	toast,
} from '@cliezoo/ui';

type Money = { amount: number; currency: string } | null;

type Card = {
	uid: string;
	name: string;
	number?: string | null;
	value?: Money;
	expected_value?: Money;
	probability?: number;
	client?: { uid: string; label: string } | null;
	is_committed?: boolean;
	expected_close?: string | null;
};

type Column = {
	uid: string;
	name: string;
	kind: string;
	color?: string | null;
	probability: number;
	deals: Card[];
	count: number;
	value: number;
	expected: number;
};

export type Board = {
	pipeline: { uid: string; label?: string; name?: string };
	stages: Column[];
	currency: string;
	mixed: boolean;
	/** Open deals the team has said it will close, added up. */
	committed?: number;
};

/**
 * The board.
 *
 * @param root0          Props.
 * @param root0.pipeline Which pipeline, or '' for the default one.
 */
export function DealBoard( { pipeline }: { pipeline?: string } ) {
	const navigate = useNavigate();
	const queries = useQueryClient();
	const [ moving, setMoving ] = useState( '' );
	// A deal dropped on a Lost column is lost with why (C-0199): asked
	// here, then closed, rather than moved without a word.
	const [ losing, setLosing ] = useState( '' );
	const [ why, setWhy ] = useState( '' );
	const [ whoElse, setWhoElse ] = useState( '' );
	const lose = async () => {
		const deal = losing;
		setLosing( '' );
		setMoving( deal );
		try {
			await api.post( `/deals/${ deal }/close`, {
				status: 'lost',
				reason: why,
				competitor: whoElse,
			} );
			setWhy( '' );
			setWhoElse( '' );
			await queries.invalidateQueries( { queryKey: [ 'deals' ] } );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setMoving( '' );
		}
	};

	const board = useQuery< Board >( {
		queryKey: [ 'deals', 'board', pipeline ?? '' ],
		queryFn: async () =>
			(
				await api.get< Board >(
					'/deals/board',
					pipeline ? { pipeline } : {}
				)
			).data,
	} );

	const move = async ( deal: string, stage: string ) => {
		setMoving( deal );
		try {
			await api.post( `/deals/${ deal }/move`, { stage } );
			// Read again rather than moved on screen and hoped: the stage
			// decides the chances, the expected value and whether the deal is
			// over, and a card drawn from what the browser guessed would say
			// something the record does not.
			await queries.invalidateQueries( { queryKey: [ 'deals' ] } );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setMoving( '' );
		}
	};

	if ( board.isPending ) {
		return <Skeleton className="m-4 h-64" />;
	}
	if ( board.isError ) {
		return (
			<div className="p-4">
				<ErrorState
					error={ board.error }
					onRetry={ () => board.refetch() }
					title={ __(
						'The pipeline could not be drawn.',
						'cliezoo'
					) }
				/>
			</div>
		);
	}

	const said = board.data as Board;
	const money = said.currency;

	return (
		<div className="flex flex-col gap-3 p-4">
			{ !! said.mixed && (
				<Alert tone="info" role="status">
					{ __(
						'This pipeline holds deals in more than one currency, so the column totals are left in their own money rather than added together — adding them would invent an exchange rate nobody agreed.',
						'cliezoo'
					) }
				</Alert>
			) }

			{ ! said.mixed && !! money && (
				<p className="text-sm text-muted">
					{ sprintf(
						/* translators: %s: an amount of money. */
						__(
							'Committed: %s — the open deals the team has said it will close.',
							'cliezoo'
						),
						formatMoney( said.committed ?? 0, money )
					) }
				</p>
			) }

			<div
				className="flex gap-3 overflow-x-auto pb-2"
				role="group"
				aria-label={ __( 'Pipeline stages', 'cliezoo' ) }
			>
				{ said.stages.map( ( column ) => (
					<section
						key={ column.uid }
						aria-label={ column.name }
						className="flex w-72 shrink-0 flex-col rounded-lg border border-line bg-surface"
					>
						<header className="border-b border-line p-3">
							<div className="flex items-baseline justify-between gap-2">
								<h3 className="flex items-center gap-2 text-sm font-semibold text-fg">
									{ !! column.color && (
										<span
											aria-hidden="true"
											className="inline-block size-2 rounded-full"
											style={ {
												background: column.color,
											} }
										/>
									) }
									{ column.name }
								</h3>
								<span className="text-xs tabular-nums text-muted">
									{ sprintf(
										/* translators: %d: how many deals are in this stage. */
										_n(
											'%d deal',
											'%d deals',
											column.count,
											'cliezoo'
										),
										column.count
									) }
								</span>
							</div>
							{ ! said.mixed && (
								<p className="mt-1 text-xs text-muted">
									{ sprintf(
										/* translators: 1: what the stage is worth. 2: what it is worth allowing for the chances. */
										__( '%1$s · %2$s likely', 'cliezoo' ),
										formatMoney( column.value, money ),
										formatMoney( column.expected, money )
									) }
								</p>
							) }
							{ 'open' === column.kind && (
								<p className="mt-0.5 text-xs text-subtle">
									{ sprintf(
										/* translators: %d: a percentage. */
										__(
											'%d%% of these usually close',
											'cliezoo'
										),
										column.probability
									) }
								</p>
							) }
						</header>

						<DragList
							listId={ column.uid }
							label={ column.name }
							className="flex min-h-24 flex-col gap-2 p-2"
							items={ column.deals.map( ( deal ) => ( {
								id: deal.uid,
								label: deal.name,
								children: (
									<article
										className={ `rounded border border-line bg-raised p-2 ${
											moving === deal.uid
												? 'opacity-60'
												: ''
										}` }
									>
										<p className="text-sm font-medium text-fg">
											{ deal.name }
										</p>
										{ !! deal.client?.label && (
											<p className="text-xs text-muted">
												{ deal.client.label }
											</p>
										) }
										<p className="mt-1 flex flex-wrap items-baseline gap-2 text-xs">
											{ !! deal.value && (
												<span className="tabular-nums text-fg">
													{ formatMoney(
														deal.value.amount,
														deal.value.currency
													) }
												</span>
											) }
											<span className="tabular-nums text-muted">
												{ sprintf(
													/* translators: %d: a percentage. */
													__( '%d%%', 'cliezoo' ),
													deal.probability ?? 0
												) }
											</span>
											{ !! deal.is_committed && (
												<Badge tone="accent">
													{ __(
														'Committed',
														'cliezoo'
													) }
												</Badge>
											) }
										</p>
									</article>
								),
							} ) ) }
							empty={
								<p className="p-2 text-xs text-muted">
									{ __( 'Nothing here yet.', 'cliezoo' ) }
								</p>
							}
							onDrop={ ( ids ) => {
								const deal = ids[ 0 ];
								if ( ! deal ) {
									return;
								}
								if ( 'lost' === column.kind ) {
									setLosing( deal );
									return;
								}
								move( deal, column.uid );
							} }
							onOpen={ ( id ) =>
								navigate( {
									to: '/deals/$uid',
									params: { uid: id },
								} )
							}
						/>
					</section>
				) ) }
			</div>
			<Dialog
				isOpen={ !! losing }
				onOpenChange={ ( open: boolean ) => ! open && setLosing( '' ) }
				title={ __( 'Why was it lost?', 'cliezoo' ) }
				footer={ ( shut ) => (
					<>
						<Button variant="ghost" onPress={ shut }>
							{ __( 'Cancel', 'cliezoo' ) }
						</Button>
						<Button
							variant="primary"
							isDisabled={ ! why.trim() }
							onPress={ lose }
						>
							{ __( 'Write it down', 'cliezoo' ) }
						</Button>
					</>
				) }
			>
				<div className="flex flex-col gap-3">
					<TextField
						label={ __( 'What happened', 'cliezoo' ) }
						value={ why }
						onChange={ setWhy }
						isRequired
					/>
					<TextField
						label={ __( 'Who got it', 'cliezoo' ) }
						value={ whoElse }
						onChange={ setWhoElse }
						description={ __(
							'Left empty when it was not a competitor.',
							'cliezoo'
						) }
					/>
				</div>
			</Dialog>
		</div>
	);
}
