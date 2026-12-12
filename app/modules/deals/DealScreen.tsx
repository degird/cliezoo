/**
 * One deal: where it has got to, what it is worth, and how it ended.
 *
 * The stage bar across the top is the screen's spine. It is not decoration:
 * pressing a stage moves the deal, which is also what decides its chances,
 * what it is expected to bring in, and whether it is over — so there is one
 * way to say "this has moved on" rather than a stage field and a status field
 * that can tell a studio two different things.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { useNavigate, useParams } from '@tanstack/react-router';
import {
	CalendarPlus,
	CheckCircle2,
	FilePlus2,
	FolderPlus,
	PackagePlus,
	Pencil,
	RotateCcw,
	Trash2,
	XCircle,
} from 'lucide-react';
import {
	api,
	formatDate,
	formatMoney,
	useQuery,
	useQueryClient,
	useRecord,
	type ApiError,
} from '@cliezoo/data';
import {
	Badge,
	buttonClass,
	Button,
	Dialog,
	Menu,
	MenuItem,
	MenuTrigger,
	Switch,
	TextField,
	toast,
	ProBadgeSlot,
} from '@cliezoo/ui';
import { RecordScreen } from '../../packages/app/record/RecordScreen';
import { DeleteWithChildren } from '../../packages/app/record/DeleteWithChildren';
import { NotesPanel, TodosPanel } from '../../packages/app/record/NotesPanel';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { RouterLink } from '../../packages/app';
import type { Board } from './DealBoard';
import { EmailThem } from '../emails/EmailThem';
import { RemindersCard } from '../../packages/app/record/RemindersPanel';
import { Slot } from '../../packages/app/slot';
import { StartWorkDialog } from './StartWorkDialog';
import { useDealRowActions } from './DealRowActions';

type Deal = Record< string, unknown > & { uid: string; name: string };

const DETAILS = () => [
	{
		title: __( 'What it is', 'cliezoo' ),
		fields: [ 'name', 'type', 'source', 'priority' ],
	},
	{
		title: __( 'Who it is with', 'cliezoo' ),
		fields: [ 'client', 'contact', 'lead' ],
	},
	{
		title: __( 'What it is worth', 'cliezoo' ),
		fields: [ 'value', 'currency', 'probability' ],
		description: __(
			'The chance of it closing comes from the stage. Setting it here keeps your number instead, through every move afterwards.',
			'cliezoo'
		),
	},
	{
		title: __( 'When', 'cliezoo' ),
		fields: [ 'expected_close', 'next_step', 'next_step_on', 'owner' ],
	},
	{
		title: __( 'Notes', 'cliezoo' ),
		fields: [ 'description' ],
		wide: true,
	},
];

const TONE: Record< string, 'neutral' | 'success' | 'danger' | 'warning' > = {
	open: 'neutral',
	won: 'success',
	lost: 'danger',
	abandoned: 'warning',
};

const SAYS = (): Record< string, string > => ( {
	open: __( 'Open', 'cliezoo' ),
	won: __( 'Won', 'cliezoo' ),
	lost: __( 'Lost', 'cliezoo' ),
	abandoned: __( 'Abandoned', 'cliezoo' ),
} );

export default function DealScreen() {
	const { uid } = useParams( { strict: false } ) as { uid: string };
	const deal = useRecord< Deal >( '/deals', uid );
	const queries = useQueryClient();
	const [ editing, setEditing ] = useState( false );
	const [ trashing, setTrashing ] = useState( false );
	const [ starting, setStarting ] = useState( false );
	// A meeting or a quote from the deal's own header, where somebody
	// working the deal is looking.
	const rowActions = useDealRowActions();
	const navigate = useNavigate();
	const newQuote = async () => {
		try {
			const client = ( record?.client as { uid?: string } | null )?.uid;
			const { data } = await api.post< { uid: string } >( '/documents', {
				kind: 'quote',
				name: String( record?.name ?? '' ),
				deal: uid,
				...( client ? { client } : {} ),
				...( record?.currency ? { currency: record.currency } : {} ),
			} );
			navigate( { to: `/documents/${ data.uid }` } );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};
	const [ ending, setEnding ] = useState< '' | 'lost' | 'abandoned' >( '' );
	const [ why, setWhy ] = useState( '' );
	const [ whoElse, setWhoElse ] = useState( '' );

	const record = deal.data;
	const status = String( record?.status ?? 'open' );
	const over = 'open' !== status;
	const value = record?.value as
		{ amount: number; currency: string } | undefined;
	const expected = record?.expected_value as
		{ amount: number; currency: string } | undefined;
	const project = record?.project as { uid: string; label: string } | null;
	const pipeline = record?.pipeline as { uid: string; label: string } | null;

	// The stages of this deal's own pipeline, so the bar shows where it is in
	// the pipeline it is actually in rather than in the default one.
	const board = useQuery< Board >( {
		queryKey: [ 'deals', 'board', pipeline?.uid ?? '' ],
		enabled: !! pipeline?.uid,
		queryFn: async () =>
			(
				await api.get< Board >( '/deals/board', {
					pipeline: String( pipeline?.uid ?? '' ),
				} )
			).data,
	} );
	const stages = board.data?.stages ?? [];
	const at = String(
		( record?.stage as { uid?: string } | null )?.uid ?? ''
	);

	const again = () => {
		deal.refetch();
		queries.invalidateQueries( { queryKey: [ 'deals' ] } );
	};

	const move = async ( stage: string ) => {
		try {
			await api.post( `/deals/${ uid }/move`, { stage } );
			again();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const close = async ( how: 'won' | 'lost' | 'abandoned' ) => {
		try {
			await api.post( `/deals/${ uid }/close`, {
				status: how,
				reason: why,
				competitor: whoElse,
			} );
			toast.success(
				'won' === how
					? __( 'Won. Well done.', 'cliezoo' )
					: __( 'Written down.', 'cliezoo' )
			);
			setEnding( '' );
			setWhy( '' );
			setWhoElse( '' );
			again();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const reopen = async () => {
		try {
			await api.post( `/deals/${ uid }/reopen` );
			toast.success( __( 'Back in play.', 'cliezoo' ) );
			again();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const commit = async ( on: boolean ) => {
		try {
			await api.patch( `/deals/${ uid }`, { is_committed: on } );
			again();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	return (
		<>
			<RecordScreen
				type="deals"
				record={ record }
				isPending={ deal.isPending }
				error={ deal.error }
				onRetry={ () => deal.refetch() }
				title={ String( record?.name ?? '' ) }
				meta={
					record ? (
						<span className="flex flex-wrap items-center gap-2">
							{ !! record.number && (
								<span className="text-xs tabular-nums text-muted">
									{ String( record.number ) }
								</span>
							) }
							<Badge tone={ TONE[ status ] ?? 'neutral' }>
								{ SAYS()[ status ] ?? status }
							</Badge>
							{ !! value && (
								<span className="text-sm tabular-nums text-fg">
									{ formatMoney(
										value.amount,
										value.currency
									) }
								</span>
							) }
							{ !! expected && ! over && (
								<span className="text-xs tabular-nums text-muted">
									{ sprintf(
										/* translators: 1: an amount of money. 2: a percentage. */
										__(
											'%1$s likely at %2$d%%',
											'cliezoo'
										),
										formatMoney(
											expected.amount,
											expected.currency
										),
										Number( record.probability ?? 0 )
									) }
								</span>
							) }
							{ !! record.expected_close && ! over && (
								<span className="text-xs text-muted">
									{ sprintf(
										/* translators: %s: a date. */
										__( 'Expected %s', 'cliezoo' ),
										formatDate(
											String( record.expected_close )
										)
									) }
								</span>
							) }
							{ !! record.closed_on && (
								<span className="text-xs text-muted">
									{ sprintf(
										/* translators: %s: a date. */
										__( 'Closed %s', 'cliezoo' ),
										formatDate( String( record.closed_on ) )
									) }
								</span>
							) }
						</span>
					) : null
				}
				actions={
					<>
						<EmailThem
							about="deals"
							uid={ uid }
							client={
								( record?.client as { uid?: string } | null )
									?.uid
							}
						/>
						<ProBadgeSlot id="deal.sidebar" variant="chip" />
						<ProBadgeSlot id="deal.won-actions" variant="chip" />
						{ !! record && ! over && (
							<Button
								variant="primary"
								icon={
									<CheckCircle2
										size={ 15 }
										aria-hidden="true"
									/>
								}
								onPress={ () => close( 'won' ) }
							>
								{ __( 'Won', 'cliezoo' ) }
							</Button>
						) }
						{ !! record && ! over && (
							<MenuTrigger>
								<Button
									icon={
										<XCircle
											size={ 15 }
											aria-hidden="true"
										/>
									}
								>
									{ __( 'Not this one', 'cliezoo' ) }
								</Button>
								<Menu
									onAction={ ( key: unknown ) =>
										setEnding(
											String( key ) as
												'lost' | 'abandoned'
										)
									}
								>
									<MenuItem id="lost">
										{ __( 'Lost it', 'cliezoo' ) }
									</MenuItem>
									<MenuItem id="abandoned">
										{ __( 'It went quiet', 'cliezoo' ) }
									</MenuItem>
								</Menu>
							</MenuTrigger>
						) }
						{ !! record && over && (
							<Button
								icon={
									<RotateCcw size={ 15 } aria-hidden="true" />
								}
								onPress={ reopen }
							>
								{ __( 'Back in play', 'cliezoo' ) }
							</Button>
						) }
						{ !! record && 'won' === status && (
							<Button
								variant={ project ? 'secondary' : 'primary' }
								icon={
									<FolderPlus
										size={ 15 }
										aria-hidden="true"
									/>
								}
								onPress={ () => setStarting( true ) }
							>
								{ __( 'Start the work', 'cliezoo' ) }
							</Button>
						) }
						{ !! record && ! over && (
							<Button
								icon={
									<FilePlus2 size={ 15 } aria-hidden="true" />
								}
								onPress={ newQuote }
							>
								{ __( 'New quote', 'cliezoo' ) }
							</Button>
						) }
						{ !! record && (
							<Button
								icon={
									<CalendarPlus
										size={ 15 }
										aria-hidden="true"
									/>
								}
								onPress={ () =>
									rowActions
										.extras( record )
										.find( ( one ) => 'meeting' === one.id )
										?.run()
								}
							>
								{ __( 'Schedule a meeting', 'cliezoo' ) }
							</Button>
						) }
						{ !! record && (
							<RouterLink
								to={ `/deals/${ uid }/products` }
								className={ buttonClass( 'secondary' ) }
							>
								<PackagePlus size={ 15 } aria-hidden="true" />
								{ __( 'Add products', 'cliezoo' ) }
							</RouterLink>
						) }
						{ !! record && (
							<Button
								icon={
									<Pencil size={ 15 } aria-hidden="true" />
								}
								onPress={ () => setEditing( true ) }
							>
								{ __( 'Edit', 'cliezoo' ) }
							</Button>
						) }
						{ !! record && (
							<Button
								variant="ghost"
								icon={
									<Trash2 size={ 15 } aria-hidden="true" />
								}
								onPress={ () => setTrashing( true ) }
							>
								{ __( 'Move to trash', 'cliezoo' ) }
							</Button>
						) }
					</>
				}
				rail={
					<>
						<NotesPanel type="deals" uid={ uid } />
						<Slot
							name="record.attachments"
							props={ {
								type: 'deals',
								uid,
								hint: __(
									'The briefs, drafts and papers this deal was sold on.',
									'cliezoo'
								),
							} }
							badge={ false }
						/>
						<TodosPanel type="deals" uid={ uid } />
						<RemindersCard type="deals" uid={ uid } />
					</>
				}
				overview={
					<div className="flex flex-col gap-4">
						{ ! over && !! stages.length && (
							<section
								aria-label={ __(
									'Where it has got to',
									'cliezoo'
								) }
								className="rounded-lg border border-line bg-surface p-3"
							>
								<h3 className="mb-2 text-sm font-semibold text-fg">
									{ __( 'Where it has got to', 'cliezoo' ) }
								</h3>
								<ol className="flex flex-wrap gap-2">
									{ stages.map( ( stage ) => (
										<li key={ stage.uid }>
											<Button
												size="sm"
												variant={
													stage.uid === at
														? 'secondary'
														: 'ghost'
												}
												isDisabled={ stage.uid === at }
												onPress={ () =>
													move( stage.uid )
												}
											>
												{ stage.uid === at
													? sprintf(
															/* translators: %s: a stage name. */
															__(
																'%s (it is here)',
																'cliezoo'
															),
															stage.name
														)
													: stage.name }
											</Button>
										</li>
									) ) }
								</ol>
								<p className="mt-2 text-xs text-muted">
									{ __(
										'Moving it takes the new stage’s chance of closing, unless you have set one yourself.',
										'cliezoo'
									) }
								</p>
							</section>
						) }

						{ !! project && (
							<p className="rounded-lg border border-line bg-surface p-3 text-sm">
								{ __(
									'This one is being delivered as',
									'cliezoo'
								) }{ ' ' }
								<RouterLink
									to={ `/projects/${ project.uid }` }
									className="text-accent-fg underline"
								>
									{ project.label }
								</RouterLink>
							</p>
						) }

						{ ! over && (
							<section
								aria-label={ __( 'Committed', 'cliezoo' ) }
								className="rounded-lg border border-line bg-surface p-3"
							>
								<Switch
									isSelected={ !! record?.is_committed }
									onChange={ commit }
								>
									{ __(
										'I am standing behind this one this month',
										'cliezoo'
									) }
								</Switch>
								<p className="mt-1 text-xs text-muted">
									{ __(
										'Kept apart from the chance of closing on purpose: one is arithmetic, this is a person putting their name to it.',
										'cliezoo'
									) }
								</p>
							</section>
						) }

						<section
							aria-label={ __( 'The deal', 'cliezoo' ) }
							className="rounded-lg border border-line bg-surface p-4"
						>
							<dl className="grid gap-3 sm:grid-cols-2">
								{ [
									[
										__( 'Client', 'cliezoo' ),
										String(
											(
												record?.client as {
													label?: string;
												} | null
											 )?.label ?? ''
										),
									],
									[
										__( 'Kind of work', 'cliezoo' ),
										String( record?.type_label ?? '' ),
									],
									[
										__( 'Where from', 'cliezoo' ),
										String( record?.source_label ?? '' ),
									],
									[
										__( 'Next step', 'cliezoo' ),
										String( record?.next_step ?? '' ),
									],
									[
										__( 'Why it was lost', 'cliezoo' ),
										String( record?.lost_reason ?? '' ),
									],
									[
										__( 'Lost to', 'cliezoo' ),
										String( record?.competitor ?? '' ),
									],
								]
									.filter( ( [ , said ] ) => '' !== said )
									.map( ( [ label, said ] ) => (
										<div key={ label }>
											<dt className="text-xs text-muted">
												{ label }
											</dt>
											<dd className="text-sm text-fg">
												{ said }
											</dd>
										</div>
									) ) }
							</dl>
							{ !! record?.description && (
								<p className="mt-3 whitespace-pre-line text-sm text-fg">
									{ String( record.description ) }
								</p>
							) }
						</section>
					</div>
				}
				overviewLabel={ __( 'The deal', 'cliezoo' ) }
				tabSlot="deal.tabs"
			/>

			{ rowActions.dialogs }
			{ starting && (
				<StartWorkDialog
					uid={ uid }
					hasProject={ !! project }
					isOpen
					onOpenChange={ setStarting }
					onDone={ again }
				/>
			) }
			<Dialog
				isOpen={ '' !== ending }
				onOpenChange={ ( open: boolean ) => ! open && setEnding( '' ) }
				title={
					'abandoned' === ending
						? __( 'It went quiet', 'cliezoo' )
						: __( 'Lost it', 'cliezoo' )
				}
				description={
					'abandoned' === ending
						? __(
								'Kept apart from lost on purpose: a deal that went quiet says something about our following up, not about their decision.',
								'cliezoo'
							)
						: __(
								'What happened is worth writing down while it is fresh — it is the only way the next quote is better.',
								'cliezoo'
							)
				}
				footer={ ( shut ) => (
					<>
						<Button variant="ghost" onPress={ shut }>
							{ __( 'Cancel', 'cliezoo' ) }
						</Button>
						<Button
							variant="primary"
							isDisabled={ 'lost' === ending && ! why.trim() }
							onPress={ () =>
								close( ending as 'lost' | 'abandoned' )
							}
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
						isRequired={ 'lost' === ending }
					/>
					{ 'lost' === ending && (
						<TextField
							label={ __( 'Who got it', 'cliezoo' ) }
							value={ whoElse }
							onChange={ setWhoElse }
							description={ __(
								'Left empty when it was not a competitor.',
								'cliezoo'
							) }
						/>
					) }
				</div>
			</Dialog>

			<Dialog
				isOpen={ editing }
				onOpenChange={ ( open: boolean ) =>
					! open && setEditing( false )
				}
				size="lg"
				title={ __( 'The deal’s details', 'cliezoo' ) }
			>
				{ !! record && (
					<RecordForm
						entity="deals"
						record={ record }
						sections={ DETAILS() }
						rich={ [ 'description' ] }
						submitLabel={ __( 'Save', 'cliezoo' ) }
						onCancel={ () => setEditing( false ) }
						onSaved={ () => {
							toast.success( __( 'Saved.', 'cliezoo' ) );
							setEditing( false );
							again();
						} }
					/>
				) }
			</Dialog>
			{ /* What goes with it is asked (E-0189). */ }
			{ trashing && (
				<DeleteWithChildren
					type="deals"
					uid={ uid }
					name={ String( record?.name ?? '' ) }
					onClose={ () => setTrashing( false ) }
					onDeleted={ () => navigate( { to: '/deals' } ) }
				/>
			) }
		</>
	);
}
