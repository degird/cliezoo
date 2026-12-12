/**
 * The work you are doing for one client, on the client's own page.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { LayoutTemplate, Plus } from 'lucide-react';
import { useNavigate } from '@tanstack/react-router';
import {
	api,
	can,
	formatDate,
	getBoot,
	useQuery,
	useQueryClient,
} from '@cliezoo/data';
import {
	Button,
	Dialog,
	EmptyState,
	ErrorState,
	Skeleton,
	toast,
} from '@cliezoo/ui';
import { RouterLink } from '../../packages/app';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { TemplateDialog } from './TemplateDialog';
import { HealthBadge, StatusBadge } from './badges';

type Project = Record< string, unknown > & { uid: string; name: string };

export function ProjectsTab( {
	record,
}: {
	record: Record< string, unknown >;
} ) {
	const client = String( record.uid );
	const navigate = useNavigate();
	const queries = useQueryClient();
	const [ adding, setAdding ] = useState( false );
	const canMake = can.toggle( getBoot().user, 'projects_create' );
	const [ fromTemplate, setFromTemplate ] = useState( false );

	const projects = useQuery( {
		queryKey: [ 'projects', 'of', client ],
		queryFn: async () =>
			(
				await api.get< Project[] >( '/projects', {
					filter: JSON.stringify( {
						and: [ { field: 'client', op: 'eq', value: client } ],
					} ),
					sort: '-created_at',
					limit: 100,
				} )
			).data,
	} );

	const rows = projects.data ?? [];
	const open = ( uid: string ) => navigate( { to: `/projects/${ uid }` } );

	return (
		<div className="space-y-4">
			<div className="flex flex-wrap items-center justify-between gap-3">
				<p className="text-sm text-muted">
					{ __(
						'Every piece of work you have done for them, and what it is doing now.',
						'cliezoo'
					) }
				</p>
				{ /* Both of these end at the same 403, so neither is
				    offered to somebody without the right. */ }
				{ canMake && (
					<div className="flex gap-2">
						<Button
							icon={
								<LayoutTemplate
									size={ 15 }
									aria-hidden="true"
								/>
							}
							onPress={ () => setFromTemplate( true ) }
						>
							{ __( 'From a template', 'cliezoo' ) }
						</Button>
						<Button
							icon={ <Plus size={ 15 } aria-hidden="true" /> }
							onPress={ () => setAdding( true ) }
						>
							{ __( 'New project', 'cliezoo' ) }
						</Button>
					</div>
				) }
			</div>

			{ projects.isPending && <Skeleton className="h-32" /> }
			{ projects.isError && (
				<ErrorState
					error={ projects.error }
					onRetry={ () => projects.refetch() }
				/>
			) }
			{ ! projects.isPending && ! projects.isError && ! rows.length && (
				<EmptyState title={ __( 'No projects yet', 'cliezoo' ) }>
					{ __(
						'Start one when you know what the work is. It does not need a budget to exist.',
						'cliezoo'
					) }
				</EmptyState>
			) }

			{ rows.length > 0 && (
				<ul className="divide-y divide-line overflow-hidden rounded-lg border border-line bg-raised">
					{ rows.map( ( project ) => (
						<li
							key={ project.uid }
							className="flex flex-wrap items-center gap-3 px-4 py-3"
						>
							<div className="min-w-0 flex-1">
								<p className="flex flex-wrap items-center gap-2">
									<RouterLink
										to={ `/projects/${ project.uid }` }
										className="font-medium text-fg hover:underline"
									>
										{ project.name }
									</RouterLink>
									<StatusBadge
										label={ String(
											project.status_label ??
												project.status ??
												''
										) }
										color={ String(
											project.status_color ?? ''
										) }
									/>
									<HealthBadge
										value={ String( project.health ?? '' ) }
										manual={ !! project.health_manual }
									/>
								</p>
								<p className="text-sm text-muted">
									{ [
										project.number
											? String( project.number )
											: '',
										project.due_date
											? `${ __(
													'Due',
													'cliezoo'
												) } ${ formatDate(
													String( project.due_date )
												) }`
											: '',
										null === project.progress ||
										undefined === project.progress
											? ''
											: sprintf(
													/* translators: %d: how far along it is, as a percentage. */
													__(
														'%d%% done',
														'cliezoo'
													),
													Number( project.progress )
												),
									]
										.filter( Boolean )
										.join( ' · ' ) }
								</p>
							</div>
						</li>
					) ) }
				</ul>
			) }

			<Dialog
				isOpen={ adding }
				onOpenChange={ setAdding }
				size="lg"
				title={ __( 'New project for this client', 'cliezoo' ) }
			>
				<RecordForm
					entity="projects"
					fixed={ { client } }
					sections={ [
						{ fields: [ 'name', 'category', 'owner' ] },
						{
							title: __( 'When', 'cliezoo' ),
							fields: [ 'start_date', 'due_date' ],
						},
						{
							title: __( 'What was agreed', 'cliezoo' ),
							fields: [ 'budget_type', 'budget', 'budget_hours' ],
						},
					] }
					submitLabel={ __( 'Create project', 'cliezoo' ) }
					onCancel={ () => setAdding( false ) }
					onSaved={ async ( made ) => {
						setAdding( false );
						await queries.invalidateQueries( {
							queryKey: [ 'projects' ],
						} );
						toast.success( __( 'Project created.', 'cliezoo' ) );
						open( String( made.uid ) );
					} }
				/>
			</Dialog>

			<TemplateDialog
				isOpen={ fromTemplate }
				onOpenChange={ setFromTemplate }
				client={ client }
				onCreated={ open }
			/>
		</div>
	);
}

export default ProjectsTab;
