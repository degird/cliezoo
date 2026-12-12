/**
 * One project: what was agreed, how it is going, who is on it.
 */
import { Suspense, useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { useNavigate, useParams } from '@tanstack/react-router';
import {
	Archive,
	Copy,
	Eye,
	Flag,
	LayoutTemplate,
	ListTodo,
	MessageSquare,
	Pencil,
	Plus,
	Share2,
	Trash2,
} from 'lucide-react';
import {
	api,
	can,
	formatDate,
	getBoot,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Badge,
	Button,
	Dialog,
	Menu,
	MenuItem,
	MenuTrigger,
	Select,
	toast,
	ProBadgeSlot,
} from '@cliezoo/ui';
import { DeleteWithChildren } from '../../packages/app/record/DeleteWithChildren';
import { RecordScreen } from '../../packages/app/record/RecordScreen';
import { NotesPanel, TodosPanel } from '../../packages/app/record/NotesPanel';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { RouterLink, ShareDialog, useSlotHasFills } from '../../packages/app';
import { Slot } from '../../packages/app/slot';
import { humanise } from '../../packages/app/list/cells';
import { BudgetPanel, type Finance } from './BudgetPanel';
import { HealthPanel, type Health } from './HealthPanel';
import { TeamPanel, type TeamMember } from './TeamPanel';
import { DuplicateDialog, SaveTemplateDialog } from './DuplicateDialog';
import { HealthBadge, StatusBadge } from './badges';
import { TaskOverview, type TaskCounts } from './ProjectTabs';
import { FavouriteButton } from '../../packages/app/FavouriteButton';
import { WatchButton } from '../../packages/app/WatchButton';
import { NewThreadDialog } from '../conversations/NewConversation';
import { EmailThem } from '../emails/EmailThem';
import { ProjectOrigins } from './ProjectOrigins';
import { Rollup, type RollupPart } from './Rollup';

type Project = Record< string, unknown > & { uid: string; name: string };

interface Summary {
	project: Project;
	health: Health;
	finance: Finance | null;
	team: TeamMember[];
	/** How its tasks stand, when the boards module is on. */
	tasks?: TaskCounts;
	/** The rest of the delivery phase, from the modules that keep it. */
	rollup?: RollupPart[];
}

/** Everything worth editing about a project, grouped the way people think. */
export const PROJECT_SECTIONS = () => [
	{
		title: __( 'Basics', 'cliezoo' ),
		fields: [
			'name',
			'code',
			'client',
			'contact',
			'category',
			'owner',
			'tags',
		],
	},
	{
		title: __( 'Where it stands', 'cliezoo' ),
		fields: [ 'status', 'priority', 'progress' ],
	},
	{
		title: __( 'Dates', 'cliezoo' ),
		fields: [ 'start_date', 'due_date', 'end_date' ],
	},
	{
		title: __( 'What was agreed', 'cliezoo' ),
		description: __(
			'What is spent against this is worked out from the time and expenses recorded on it, never typed in here.',
			'cliezoo'
		),
		fields: [
			'budget_type',
			'budget',
			'budget_hours',
			'bill_rate',
			'contract_value',
			'currency',
		],
	},
	{
		title: __( 'How it looks', 'cliezoo' ),
		fields: [ 'color', 'icon', 'cover_file' ],
	},
	{
		title: __( 'Anything else', 'cliezoo' ),
		wide: true,
		fields: [ 'description' ],
	},
];

/** What "hidden", "view" and "edit" mean to the people at the client. */
const PORTAL_ACCESS = () => [
	{
		id: 'hidden',
		label: __( 'Hidden — they never see this project', 'cliezoo' ),
	},
	{ id: 'view', label: __( 'They can see it', 'cliezoo' ) },
	{
		id: 'edit',
		label: __( 'They can see it and take part', 'cliezoo' ),
	},
];

export default function ProjectScreen() {
	const { uid } = useParams( { strict: false } ) as { uid: string };
	const navigate = useNavigate();
	const queries = useQueryClient();
	const [ editing, setEditing ] = useState( false );
	const [ sharing, setSharing ] = useState( false );
	const [ copying, setCopying ] = useState( false );
	const [ templating, setTemplating ] = useState( false );
	const [ portal, setPortal ] = useState( false );
	const [ trashing, setTrashing ] = useState( false );
	// Making work inside this project from its page.
	const [ making, setMaking ] = useState<
		'' | 'task' | 'milestone' | 'message'
	>( '' );
	const boards = useQuery( {
		queryKey: [ 'boards', 'of', uid ],
		enabled: 'task' === making,
		queryFn: async () =>
			(
				await api.get< Array< { uid: string } > >( '/boards', {
					filter: JSON.stringify( {
						and: [ { field: 'project', op: 'eq', value: uid } ],
					} ),
					limit: 1,
				} )
			).data,
	} );

	const user = getBoot().user;
	const canEdit = can.toggle( user, 'projects_edit' );
	const canCreate = can.toggle( user, 'projects_create' );
	const canTemplate = can.toggle( user, 'templates_manage' );
	const canTrash = can.toggle( user, 'projects_delete' );

	const summary = useQuery( {
		queryKey: [ 'projects', uid ],
		queryFn: async () =>
			( await api.get< Summary >( `/projects/${ uid }/summary` ) ).data,
	} );
	const data = summary.data;
	const record = data?.project;
	// Shown, but not offered, when the server would refuse: a menu that
	// hides half of itself teaches people the wrong shape of the product.
	const disabled = [
		! canCreate ? 'duplicate' : '',
		! canTemplate ? 'template' : '',
		! canEdit ? 'portal' : '',
		! canEdit ? 'archive' : '',
		! canTrash ? 'trash' : '',
	].filter( Boolean );
	// And each grey item says which right it is short of, because a
	// control that is grey for no stated reason reads as a fault.
	const missing = (): Record< string, string > => ( {
		duplicate: __( 'Making projects is not in your role.', 'cliezoo' ),
		template: __( 'Managing templates is not in your role.', 'cliezoo' ),
		portal: __( 'Editing projects is not in your role.', 'cliezoo' ),
		archive: __( 'Editing projects is not in your role.', 'cliezoo' ),
		trash: __( 'Deleting projects is not in your role.', 'cliezoo' ),
	} );
	const why = ( key: string, otherwise?: string ) =>
		disabled.includes( key ) ? missing()[ key ] : otherwise;

	const archive = async () => {
		try {
			await api.post( `/projects/${ uid }/archive` );
			await queries.invalidateQueries( { queryKey: [ 'projects' ] } );
			toast.success( __( 'Archived.', 'cliezoo' ) );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const trashed = async () => {
		setTrashing( false );
		await queries.invalidateQueries( { queryKey: [ 'projects' ] } );
		navigate( { to: '/projects' } );
	};

	const client = record?.client as
		{ uid: string; label: string } | null | undefined;

	return (
		<>
			<RecordScreen
				type="projects"
				// Where an add-on (Cliezoo Pro) adds tabs to a project.
				tabSlot="project.tabs"
				record={ record }
				isPending={ summary.isPending }
				error={ summary.isError ? summary.error : undefined }
				onRetry={ () => summary.refetch() }
				title={ String( record?.name ?? '' ) }
				avatar={ {
					name: String( record?.name ?? '' ),
					color: String( record?.color ?? '' ) || undefined,
				} }
				meta={
					record ? (
						<span className="flex flex-wrap items-center gap-x-2 gap-y-1">
							{ !! record.number && (
								<span className="font-mono text-xs">
									{ String( record.number ) }
								</span>
							) }
							{ /* The studio's own short name for it, beside the
							     number Cliezoo gave it. */ }
							{ !! record.code && (
								<span className="rounded bg-sunken px-1.5 font-mono text-xs text-muted">
									{ String( record.code ) }
								</span>
							) }
							{ !! client && (
								<RouterLink
									to={ `/clients/${ client.uid }` }
									className="text-accent-fg hover:underline"
								>
									{ client.label }
								</RouterLink>
							) }
							<StatusBadge
								label={ String(
									record.status_label ?? record.status ?? ''
								) }
								color={ String( record.status_color ?? '' ) }
							/>
							{ !! data?.health && (
								<HealthBadge
									value={ data.health.health }
									manual={ data.health.manual }
								/>
							) }
							{ !! record.due_date && (
								<span className="text-xs">
									{ __( 'Due', 'cliezoo' ) }{ ' ' }
									{ formatDate( String( record.due_date ) ) }
								</span>
							) }
							<PortalBadge
								access={ String( record.portal_access ?? '' ) }
								hasClient={ !! client }
							/>
						</span>
					) : null
				}
				actions={
					<>
						<EmailThem
							about="projects"
							uid={ uid }
							client={
								( record?.client as { uid?: string } | null )
									?.uid
							}
							project={ uid }
						/>
						{ ! user?.client && (
							<Slot
								name="project.header.time"
								props={ {
									project: uid,
									...( client?.uid
										? { client: client.uid }
										: {} ),
								} }
								badge={ false }
							/>
						) }
						{ !! record && (
							<WatchButton
								type="projects"
								uid={ uid }
								label={ String( record.name ) }
							/>
						) }
						{ !! record && ! user?.client && (
							<FavouriteButton
								type="projects"
								uid={ uid }
								label={ String( record.name ) }
							/>
						) }
						{ ! user?.client && (
							<MenuTrigger>
								<Button
									icon={
										<Plus size={ 15 } aria-hidden="true" />
									}
								>
									{ __( 'New', 'cliezoo' ) }
								</Button>
								<Menu
									onAction={ ( key ) =>
										setMaking(
											String( key ) as
												'task' | 'milestone' | 'message'
										)
									}
								>
									<MenuItem
										id="task"
										icon={ <ListTodo size={ 16 } /> }
									>
										{ __( 'Task', 'cliezoo' ) }
									</MenuItem>
									<MenuItem
										id="milestone"
										icon={ <Flag size={ 16 } /> }
									>
										{ __( 'Milestone', 'cliezoo' ) }
									</MenuItem>
									<MenuItem
										id="message"
										icon={ <MessageSquare size={ 16 } /> }
									>
										{ __( 'Message', 'cliezoo' ) }
									</MenuItem>
								</Menu>
							</MenuTrigger>
						) }
						{ canEdit && (
							<Button
								icon={
									<Pencil size={ 15 } aria-hidden="true" />
								}
								onPress={ () => setEditing( true ) }
							>
								{ __( 'Edit', 'cliezoo' ) }
							</Button>
						) }
						{ /*
						 * Sharing a project, and everything in the ⋯ menu,
						 * is the team's business. Everything else on this
						 * bar already knew that; these two did not.
						 */ }
						{ ! user?.client && (
							<Button
								icon={
									<Share2 size={ 15 } aria-hidden="true" />
								}
								onPress={ () => setSharing( true ) }
							>
								{ __( 'Share', 'cliezoo' ) }
							</Button>
						) }
						{ ! user?.client && (
							<MenuTrigger>
								<Button
									aria-label={ __(
										'More actions for this project',
										'cliezoo'
									) }
								>
									⋯
								</Button>
								<Menu
									disabledKeys={ disabled }
									onAction={ ( key ) => {
										if ( 'duplicate' === key ) {
											setCopying( true );
										} else if ( 'template' === key ) {
											setTemplating( true );
										} else if ( 'portal' === key ) {
											setPortal( true );
										} else if ( 'archive' === key ) {
											archive();
										} else if ( 'trash' === key ) {
											setTrashing( true );
										}
									} }
								>
									<MenuItem
										id="duplicate"
										icon={ <Copy size={ 16 } /> }
										description={ why(
											'duplicate',
											__(
												'You choose what comes with it.',
												'cliezoo'
											)
										) }
									>
										{ __( 'Copy this project', 'cliezoo' ) }
									</MenuItem>
									<MenuItem
										id="template"
										icon={ <LayoutTemplate size={ 16 } /> }
										description={ why( 'template' ) }
									>
										{ __(
											'Save as a template',
											'cliezoo'
										) }
									</MenuItem>
									<MenuItem
										id="portal"
										icon={ <Eye size={ 16 } /> }
										description={ why( 'portal' ) }
									>
										{ __(
											'What the client sees of it',
											'cliezoo'
										) }
									</MenuItem>
									<MenuItem
										id="archive"
										icon={ <Archive size={ 16 } /> }
										description={ why(
											'archive',
											__(
												'Out of the way, and still there.',
												'cliezoo'
											)
										) }
									>
										{ __( 'Archive it', 'cliezoo' ) }
									</MenuItem>
									<MenuItem
										id="trash"
										icon={ <Trash2 size={ 16 } /> }
										description={ why( 'trash' ) }
									>
										{ __( 'Move to trash', 'cliezoo' ) }
									</MenuItem>
								</Menu>
							</MenuTrigger>
						) }
					</>
				}
				rail={
					// Health, money, the team and internal notes are the team's.
					record && ! user?.client ? (
						<>
							<ProjectOrigins uid={ uid } />
							<HealthPanel
								uid={ uid }
								health={ data?.health }
								canEdit={ canEdit }
							/>
							<BudgetPanel
								uid={ uid }
								finance={ data?.finance }
								alerts={
									( record.budget_alerts as
										number[] | null ) ?? []
								}
								canEdit={ canEdit }
							/>
							<TeamPanel
								uid={ uid }
								team={ data?.team ?? [] }
								currency={ String( record.currency ?? '' ) }
								canEdit={ canEdit }
							/>
							<NotesPanel type="projects" uid={ uid } />
							<TodosPanel type="projects" uid={ uid } />
						</>
					) : null
				}
				overview={
					record ? (
						<div className="space-y-4">
							{ !! data?.tasks && ! user?.client && (
								<TaskOverview counts={ data.tasks } />
							) }
							{ !! data?.rollup && ! user?.client && (
								<Rollup uid={ uid } parts={ data.rollup } />
							) }
							<Overview record={ record } />
						</div>
					) : null
				}
			/>

			{ ( 'task' === making || 'milestone' === making ) && (
				<Dialog
					isOpen
					size="lg"
					onOpenChange={ ( open ) => ! open && setMaking( '' ) }
					title={
						'task' === making
							? __( 'New task', 'cliezoo' )
							: __( 'New milestone', 'cliezoo' )
					}
				>
					{ 'task' === making &&
					boards.data &&
					! boards.data.length ? (
						<p className="text-sm text-muted">
							{ __(
								'A task lives on a board, and this project has none yet. Add one in its Tasks tab first.',
								'cliezoo'
							) }
						</p>
					) : (
						<RecordForm
							entity={
								'task' === making ? 'tasks' : 'milestones'
							}
							fixed={
								'milestone' === making
									? { project: uid }
									: undefined
							}
							sections={ [
								{
									fields:
										'task' === making
											? [
													'title',
													'board',
													'due_date',
													'priority',
												]
											: [
													'name',
													'start_date',
													'due_date',
												],
								},
							] }
							refQueries={ {
								board: {
									filter: JSON.stringify( {
										and: [
											{
												field: 'project',
												op: 'eq',
												value: uid,
											},
										],
									} ),
								},
							} }
							custom={ false }
							onCancel={ () => setMaking( '' ) }
							onSaved={ async () => {
								setMaking( '' );
								await queries.invalidateQueries( {
									queryKey: [ 'projects', uid ],
								} );
								toast.success(
									'task' === making
										? __( 'Task added.', 'cliezoo' )
										: __( 'Milestone added.', 'cliezoo' )
								);
							} }
						/>
					) }
				</Dialog>
			) }

			{ 'message' === making && (
				<NewThreadDialog
					isOpen
					onOpenChange={ ( open ) => ! open && setMaking( '' ) }
					fixed={ { project: uid } }
				/>
			) }

			<Dialog
				isOpen={ editing }
				onOpenChange={ setEditing }
				size="xl"
				title={ __( 'Edit project', 'cliezoo' ) }
			>
				<RecordForm
					entity="projects"
					record={ record }
					sections={ PROJECT_SECTIONS() }
					onCancel={ () => setEditing( false ) }
					onSaved={ async () => {
						setEditing( false );
						await queries.invalidateQueries( {
							queryKey: [ 'projects', uid ],
						} );
						toast.success( __( 'Project saved.', 'cliezoo' ) );
					} }
				/>
			</Dialog>

			{ sharing && (
				<Suspense fallback={ null }>
					<ShareDialog
						type="projects"
						uid={ uid }
						isOpen={ sharing }
						onOpenChange={ setSharing }
					/>
				</Suspense>
			) }

			<DuplicateDialog
				uid={ uid }
				name={ String( record?.name ?? '' ) }
				isOpen={ copying }
				onOpenChange={ setCopying }
				onCopied={ ( made ) =>
					navigate( { to: `/projects/${ made }` } )
				}
			/>

			<SaveTemplateDialog
				uid={ uid }
				name={ String( record?.name ?? '' ) }
				isOpen={ templating }
				onOpenChange={ setTemplating }
			/>

			{ /* What goes with it is asked, kind by kind (E-0189). */ }
			{ trashing && (
				<DeleteWithChildren
					type="projects"
					uid={ uid }
					name={ String( record?.name ?? '' ) }
					onClose={ () => setTrashing( false ) }
					onDeleted={ trashed }
				/>
			) }

			<PortalDialog
				uid={ uid }
				access={ String( record?.portal_access ?? 'view' ) }
				isOpen={ portal }
				onOpenChange={ setPortal }
			/>
		</>
	);
}

/**
 * What the client can do with this project, said out loud either way —
 * "nothing marked" must not be the only sign that they can take part.
 *
 * @param root0
 * @param root0.access
 * @param root0.hasClient
 */
function PortalBadge( {
	access,
	hasClient,
}: {
	access: string;
	hasClient: boolean;
} ) {
	if ( ! hasClient ) {
		return null;
	}
	if ( 'hidden' === access ) {
		return (
			<Badge tone="neutral">
				{ __( 'Not in the portal', 'cliezoo' ) }
			</Badge>
		);
	}
	if ( 'edit' === access ) {
		return (
			<Badge tone="accent">
				{ __( 'The client can take part', 'cliezoo' ) }
			</Badge>
		);
	}
	return (
		<Badge tone="neutral">
			{ __( 'The client can see it', 'cliezoo' ) }
		</Badge>
	);
}

/**
 * The first tab: what was agreed, and anything written down about it.
 *
 * @param root0
 * @param root0.record
 */
function Overview( { record }: { record: Project } ) {
	const extraTabs = useSlotHasFills( 'project.tabs' );
	const owner = record.owner as { name?: string } | null;
	const contact = record.contact as { label?: string } | null;
	const rows: Array< [ string, string ] > = [
		[
			__( 'Category', 'cliezoo' ),
			String( record.category_label ?? record.category ?? '' ),
		],
		[
			__( 'Priority', 'cliezoo' ),
			record.priority ? humanise( String( record.priority ) ) : '',
		],
		[ __( 'Project manager', 'cliezoo' ), String( owner?.name ?? '' ) ],
		[ __( 'Main contact', 'cliezoo' ), String( contact?.label ?? '' ) ],
		[
			__( 'Starts', 'cliezoo' ),
			record.start_date ? formatDate( String( record.start_date ) ) : '',
		],
		[
			__( 'Due', 'cliezoo' ),
			record.due_date ? formatDate( String( record.due_date ) ) : '',
		],
		[
			__( 'Finished', 'cliezoo' ),
			record.end_date ? formatDate( String( record.end_date ) ) : '',
		],
		[
			__( 'How it is billed', 'cliezoo' ),
			record.budget_type ? humanise( String( record.budget_type ) ) : '',
		],
		[
			__( 'Progress', 'cliezoo' ),
			null === record.progress || undefined === record.progress
				? ''
				: sprintf(
						/* translators: %d: how far along it is, as a percentage. */
						__( '%d%% done', 'cliezoo' ),
						Number( record.progress )
					),
		],
	].filter( ( pair ): pair is [ string, string ] => '' !== pair[ 1 ] );

	return (
		<div className="space-y-4">
			<section className="rounded-lg border border-line bg-raised p-5">
				<h2 className="text-sm font-semibold text-fg">
					{ __( 'Details', 'cliezoo' ) }
				</h2>
				<dl className="mt-3 grid gap-x-6 gap-y-3 sm:grid-cols-2">
					{ rows.map( ( [ label, value ] ) => (
						<div key={ label }>
							<dt className="text-xs text-subtle">{ label }</dt>
							<dd className="text-sm text-fg">{ value }</dd>
						</div>
					) ) }
				</dl>
			</section>
			<div className="flex flex-wrap gap-2">
				<ProBadgeSlot id="project.overview" variant="chip" />
				{ /* Once an add-on fills "project.tabs" its tabs are on the page, so the badge saying they could be is not. */ }
				{ ! extraTabs && (
					<ProBadgeSlot id="project.tabs" variant="chip" />
				) }
			</div>
			{ !! record.description && (
				<section className="rounded-lg border border-line bg-raised p-5">
					<h2 className="text-sm font-semibold text-fg">
						{ __( 'About this project', 'cliezoo' ) }
					</h2>
					<p className="mt-2 whitespace-pre-line text-sm text-muted">
						{ String( record.description ) }
					</p>
				</section>
			) }
		</div>
	);
}

/**
 * One decision per project about what the client sees of it.
 *
 * @param root0
 * @param root0.uid
 * @param root0.access
 * @param root0.isOpen
 * @param root0.onOpenChange
 */
function PortalDialog( {
	uid,
	access,
	isOpen,
	onOpenChange,
}: {
	uid: string;
	access: string;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
} ) {
	const queries = useQueryClient();
	const [ chosen, setChosen ] = useState( access );
	const [ busy, setBusy ] = useState( false );

	// The record arrives after this dialog is mounted, so opening it starts
	// from what is actually saved rather than from the first guess.
	useEffect( () => {
		if ( isOpen ) {
			setChosen( access );
		}
	}, [ isOpen, access ] );

	const save = async () => {
		if ( busy ) {
			return;
		}
		setBusy( true );
		try {
			await api.post( `/projects/${ uid }/portal`, { access: chosen } );
			await queries.invalidateQueries( {
				queryKey: [ 'projects', uid ],
			} );
			toast.success( __( 'Saved.', 'cliezoo' ) );
			onOpenChange( false );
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
			title={ __( 'What the client sees of this project', 'cliezoo' ) }
			description={ __(
				'This only matters while their portal is on and shows projects at all.',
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
						onPress={ save }
					>
						{ __( 'Save', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<Select
				label={ __( 'In their portal', 'cliezoo' ) }
				items={ PORTAL_ACCESS() }
				selectedKey={ chosen }
				onSelectionChange={ ( key ) => setChosen( String( key ) ) }
			/>
		</Dialog>
	);
}
