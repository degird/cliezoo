/**
 * Every project, as a list.
 */
import { lazy, Suspense, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { useNavigate, useSearch } from '@tanstack/react-router';
import {
	CalendarDays,
	FolderKanban,
	Kanban,
	LayoutTemplate,
	List as ListIcon,
	Plus,
} from 'lucide-react';
import { can, formatNumber, getBoot } from '@cliezoo/data';
import {
	Button,
	IconButton,
	Dialog,
	EmptyState,
	Skeleton,
	toast,
	ProBadgeSlot,
} from '@cliezoo/ui';
import { PageHeader } from '../../shell/Page';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { TemplateDialog } from './TemplateDialog';
import { HealthBadge } from './badges';
import { SampleDataOffer } from '../../packages/app/list/SampleDataOffer';
import { Slot } from '../../packages/app/slot';

const ProjectBoard = lazy( () =>
	import( /* webpackChunkName: "projects" */ './ProjectViews' ).then(
		( mod ) => ( { default: mod.ProjectBoard } )
	)
);
const ProjectCalendar = lazy( () =>
	import( /* webpackChunkName: "projects" */ './ProjectViews' ).then(
		( mod ) => ( { default: mod.ProjectCalendar } )
	)
);

type View = 'table' | 'board' | 'calendar';

/**
 * The view kept from last time.
 */
function keptView(): View {
	try {
		const value = window.localStorage.getItem( 'cliezoo:projects:view' );
		return 'board' === value || 'calendar' === value ? value : 'table';
	} catch {
		return 'table';
	}
}

const EntityList = lazy(
	() =>
		import(
			/* webpackChunkName: "list" */ '../../packages/app/list/EntityList'
		)
);

type Row = Record< string, unknown > & { uid: string };

/** What a new project is asked for: enough to start, not enough to stall. */
export const NEW_PROJECT_SECTIONS = () => [
	{
		fields: [ 'name', 'client', 'category', 'owner' ],
	},
	{
		title: __( 'When', 'cliezoo' ),
		fields: [ 'start_date', 'due_date' ],
	},
	{
		title: __( 'What was agreed', 'cliezoo' ),
		description: __(
			'You can leave this until you know. Nothing here is guessed for you later.',
			'cliezoo'
		),
		fields: [ 'budget_type', 'budget', 'budget_hours' ],
	},
];

export default function ProjectsScreen() {
	const navigate = useNavigate();
	// The command palette opens this form by navigating here with ?new=1.
	const search = useSearch( { strict: false } ) as { new?: string };
	const [ adding, setAdding ] = useState( '1' === search.new );
	const [ fromTemplate, setFromTemplate ] = useState( false );
	const [ view, setView ] = useState< View >( keptView );
	const choose = ( next: View ) => {
		setView( next );
		try {
			window.localStorage.setItem( 'cliezoo:projects:view', next );
		} catch {
			// A private window: it lasts as long as the page.
		}
	};

	const open = ( uid: string ) => navigate( { to: `/projects/${ uid }` } );
	const canMake = can.toggle( getBoot().user, 'projects_create' );

	return (
		<>
			<PageHeader
				title={ __( 'Projects', 'cliezoo' ) }
				actions={
					<>
						<div
							className="flex gap-1"
							role="group"
							aria-label={ __( 'Show projects as', 'cliezoo' ) }
						>
							{ (
								[
									[
										'table',
										__( 'A table', 'cliezoo' ),
										ListIcon,
									],
									[
										'board',
										__( 'A board by status', 'cliezoo' ),
										Kanban,
									],
									[
										'calendar',
										__( 'A calendar', 'cliezoo' ),
										CalendarDays,
									],
								] as const
							 ).map( ( [ id, label, Icon ] ) => (
								<IconButton
									key={ id }
									label={ label }
									aria-pressed={ id === view }
									variant={
										id === view ? 'secondary' : 'ghost'
									}
									icon={
										<Icon size={ 16 } aria-hidden="true" />
									}
									onPress={ () => choose( id ) }
								/>
							) ) }
						</div>
						{ /* An add-on's other views of every project (a timeline). */ }
						<Slot
							name="projects.views"
							variant="chip"
							badge={ false }
						/>
						<ProBadgeSlot id="projects.views" variant="chip" />
						<ProBadgeSlot
							id="project.create-options"
							variant="chip"
						/>
						{ /* Both of these end at the same 403, so neither is
						    offered to somebody without the right. */ }
						{ canMake && (
							<>
								<Button
									icon={
										<LayoutTemplate
											size={ 16 }
											aria-hidden="true"
										/>
									}
									onPress={ () => setFromTemplate( true ) }
								>
									{ __( 'From a template', 'cliezoo' ) }
								</Button>
								<Button
									variant="primary"
									icon={
										<Plus size={ 16 } aria-hidden="true" />
									}
									onPress={ () => setAdding( true ) }
								>
									{ __( 'New project', 'cliezoo' ) }
								</Button>
							</>
						) }
					</>
				}
			/>
			<Suspense fallback={ <Skeleton className="m-4 h-64" /> }>
				{ 'board' === view && <ProjectBoard /> }
				{ 'calendar' === view && <ProjectCalendar /> }
				{ 'table' === view && (
					<EntityList
						// Money is shown to people who may see money.
						extraColumns={
							can.toggle( getBoot().user, 'finance_see_rates' )
								? [
										{
											key: 'budget_used',
											label: __(
												'Budget used',
												'cliezoo'
											),
										},
									]
								: []
						}
						entity="projects"
						label={ __( 'Projects', 'cliezoo' ) }
						columns={ [
							'name',
							'client',
							'status',
							'health',
							'progress',
							'owner',
							'due_date',
						] }
						render={ {
							budget_used: ( row: Row ) =>
								null === row.budget_used ||
								undefined === row.budget_used
									? '—'
									: `${ formatNumber( Number( row.budget_used ) ) }%`,
							health: ( row: Row ) => (
								<HealthBadge
									value={ String( row.health ?? '' ) }
									manual={ !! row.health_manual }
								/>
							),
						} }
						rowHref={ ( row: Row ) => `/projects/${ row.uid }` }
						empty={
							<EmptyState
								icon={
									<FolderKanban
										size={ 22 }
										aria-hidden="true"
									/>
								}
								title={ __( 'No projects yet', 'cliezoo' ) }
								actions={
									<>
										<Button
											variant="primary"
											onPress={ () => setAdding( true ) }
										>
											{ __(
												'Start your first project',
												'cliezoo'
											) }
										</Button>
										<SampleDataOffer />
									</>
								}
							>
								{ __(
									'A project is one piece of work for one client. The budget, the team and everything delivered hang off it.',
									'cliezoo'
								) }
							</EmptyState>
						}
					/>
				) }
			</Suspense>

			<Dialog
				isOpen={ adding }
				onOpenChange={ setAdding }
				size="lg"
				title={ __( 'New project', 'cliezoo' ) }
			>
				<RecordForm
					entity="projects"
					sections={ NEW_PROJECT_SECTIONS() }
					submitLabel={ __( 'Create project', 'cliezoo' ) }
					onCancel={ () => setAdding( false ) }
					onSaved={ ( record ) => {
						setAdding( false );
						toast.success( __( 'Project created.', 'cliezoo' ) );
						open( String( record.uid ) );
					} }
				/>
			</Dialog>

			<TemplateDialog
				isOpen={ fromTemplate }
				onOpenChange={ setFromTemplate }
				onCreated={ open }
			/>
		</>
	);
}
