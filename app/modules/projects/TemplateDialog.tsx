/**
 * Starting a project from a template.
 */
import { useEffect, useRef, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import {
	api,
	getBoot,
	idempotencyKey,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Button,
	Dialog,
	EmptyState,
	ErrorState,
	Select,
	Skeleton,
	SearchField,
	TextField,
	cx,
	toast,
} from '@cliezoo/ui';
import { PartChoices, useCategories, useParts } from './DuplicateDialog';
import { Slot } from '../../packages/app/slot';

/** The choice of no client, in a list of clients. */
const INTERNAL = 'internal';

interface Template {
	uid: string;
	name: string;
	category?: string | null;
	category_label?: string;
	description?: string | null;
	uses?: number;
	/** The parts it was saved with: where the checklist starts. */
	includes?: string[] | string | null;
}

/**
 * The parts a template was saved with, however the list arrives.
 *
 * @param row The template.
 */
function savedParts( row: Template | undefined ): string[] {
	const raw = row?.includes;
	if ( Array.isArray( raw ) ) {
		return raw.map( String );
	}
	if ( 'string' === typeof raw && '' !== raw ) {
		try {
			const parsed = JSON.parse( raw );
			return Array.isArray( parsed ) ? parsed.map( String ) : [];
		} catch {
			return [];
		}
	}
	return [];
}

/**
 * The templates that match what was typed and the category chosen.
 *
 * @param rows     Every template.
 * @param typed    What was typed.
 * @param category The category chosen, or '' for any.
 */
export function pickable(
	rows: Template[],
	typed: string,
	category: string
): Template[] {
	const words = typed.trim().toLowerCase();
	return rows.filter(
		( row ) =>
			( '' === category || ( row.category_label ?? '' ) === category ) &&
			( '' === words ||
				row.name.toLowerCase().includes( words ) ||
				( row.description ?? '' ).toLowerCase().includes( words ) )
	);
}

interface Client {
	uid: string;
	name: string;
}

/** How many rows one picker loads before it says it is showing a subset. */
const PICKER_LIMIT = 100;

export function TemplateDialog( {
	isOpen,
	onOpenChange,
	client,
	onCreated,
}: {
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	/** Fixed client, when this is opened from a client's page. */
	client?: string;
	onCreated: ( uid: string ) => void;
} ) {
	const queries = useQueryClient();
	const [ template, setTemplate ] = useState( '' );
	const [ name, setName ] = useState( '' );
	const [ into, setInto ] = useState( client ?? '' );
	// Dates in the template keep their place against the start.
	const [ start, setStart ] = useState( '' );
	// What an add-on asks for when a template is used (Pro's role
	// placeholders, working days), sent along as "extras".
	const [ extras, setExtras ] = useState< Record< string, unknown > >( {} );
	const [ busy, setBusy ] = useState( false );
	// What to copy: the template's own parts to start with, then whatever
	// is ticked (D-0361). Null until a template is picked.
	const [ copying, setCopying ] = useState< string[] | null >( null );
	const parts = useParts( isOpen );
	const [ typed, setTyped ] = useState( '' );
	const [ category, setCategory ] = useState( '' );
	const key = useRef( idempotencyKey() );
	const user = getBoot().user;
	// Changing a template is for the people who manage templates.
	const canManage =
		!! user &&
		( user.admin || !! user.permissions.toggles.templates_manage );
	const categoryList = useCategories( isOpen && canManage );

	useEffect( () => {
		if ( isOpen ) {
			setTemplate( '' );
			setName( '' );
			setInto( client ?? '' );
			setStart( '' );
			setExtras( {} );
			setCopying( null );
			key.current = idempotencyKey();
		}
	}, [ isOpen, client ] );

	// What was typed is searched for on the server: past the first 100 by
	// name, a template was never found however exactly it was typed
	// (D-0360).
	const asked = typed.trim();
	const templates = useQuery( {
		queryKey: [ 'project_templates', asked ],
		enabled: isOpen,
		queryFn: async () =>
			(
				await api.get< Template[] >( '/project_templates', {
					limit: PICKER_LIMIT,
					sort: 'name',
					...( asked ? { q: asked } : {} ),
				} )
			).data,
	} );

	const clients = useQuery( {
		queryKey: [ 'clients', 'picker' ],
		enabled: isOpen && ! client,
		queryFn: async () =>
			(
				await api.get< Client[] >( '/clients', {
					limit: PICKER_LIMIT,
					fields: 'uid,name',
				} )
			).data,
	} );

	const create = async () => {
		if ( busy || '' === template ) {
			return;
		}
		setBusy( true );
		try {
			const response = await api.post< { uid: string } >(
				`/project_templates/${ template }/use`,
				{
					name,
					client: into || undefined,
					start_date: start || undefined,
					...( null !== copying ? { include: copying } : {} ),
					...( Object.keys( extras ).length ? { extras } : {} ),
				},
				{ idempotencyKey: key.current }
			);
			await queries.invalidateQueries( { queryKey: [ 'projects' ] } );
			toast.success( __( 'Project created.', 'cliezoo' ) );
			onOpenChange( false );
			onCreated( String( response.data.uid ) );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const recategorise = async ( uid: string, value: string ) => {
		try {
			await api.patch( `/project_templates/${ uid }`, {
				category: value || null,
			} );
			await queries.invalidateQueries( {
				queryKey: [ 'project_templates' ],
			} );
			toast.success( __( 'Category changed.', 'cliezoo' ) );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const rows = templates.data ?? [];
	const categories = Array.from(
		new Set(
			rows.map( ( row ) => row.category_label ?? '' ).filter( Boolean )
		)
	);
	const shown = pickable( rows, typed, category );
	const pick = ( uid: string ) => {
		const previous = rows.find( ( row ) => row.uid === template );
		setTemplate( uid );
		// Another template starts from its own parts.
		setCopying( null );
		const chosen = rows.find( ( row ) => row.uid === uid );
		// Only a name we put there ourselves is replaced; anything typed
		// is left alone.
		if ( chosen && ( '' === name || name === previous?.name ) ) {
			setName( chosen.name );
		}
	};

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			title={ __( 'Start from a template', 'cliezoo' ) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						isDisabled={ '' === template || '' === name.trim() }
						onPress={ create }
					>
						{ __( 'Create project', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="space-y-4">
				{ templates.isError && (
					<ErrorState
						error={ templates.error }
						onRetry={ () => templates.refetch() }
					/>
				) }
				{ templates.isPending && <Skeleton className="h-10" /> }
				{ ! templates.isPending &&
					! templates.isError &&
					0 === rows.length && (
						<EmptyState
							title={ __( 'No templates yet', 'cliezoo' ) }
						>
							{ __(
								'Open a project you run often and save it as a template. New projects can then start from it.',
								'cliezoo'
							) }
						</EmptyState>
					) }

				{ rows.length > 0 && (
					<>
						<SearchField
							label={ __( 'Find a template', 'cliezoo' ) }
							value={ typed }
							onChange={ setTyped }
						/>
						{ categories.length > 0 && (
							<div
								className="flex flex-wrap gap-1"
								role="group"
								aria-label={ __( 'Categories', 'cliezoo' ) }
							>
								{ [ '', ...categories ].map( ( one ) => (
									<Button
										key={ one || 'all' }
										size="sm"
										variant={
											one === category
												? 'secondary'
												: 'ghost'
										}
										aria-pressed={ one === category }
										onPress={ () => setCategory( one ) }
									>
										{ one || __( 'All', 'cliezoo' ) }
									</Button>
								) ) }
							</div>
						) }
						{ /* A radiogroup holds radios, not list items: the
						     buttons are its children. */ }
						<div
							className="max-h-64 space-y-1 overflow-y-auto"
							role="radiogroup"
							aria-label={ __( 'Template', 'cliezoo' ) }
						>
							{ shown.map( ( row ) => (
								<button
									key={ row.uid }
									type="button"
									role="radio"
									aria-checked={ row.uid === template }
									onClick={ () => pick( row.uid ) }
									className={ cx(
										'block w-full rounded-md border px-3 py-2 text-start text-sm',
										row.uid === template
											? 'border-accent bg-accent/10'
											: 'border-line hover:border-line-strong'
									) }
								>
									<span className="block font-medium text-fg">
										{ row.name }
									</span>
									<span className="block text-xs text-muted">
										{ [
											row.category_label,
											row.uses
												? sprintf(
														/* translators: %d: how many projects were made from it. */
														__(
															'used %d times',
															'cliezoo'
														),
														row.uses
													)
												: '',
										]
											.filter( Boolean )
											.join( ' · ' ) }
									</span>
								</button>
							) ) }
							{ PICKER_LIMIT === rows.length && (
								<p className="text-sm text-muted">
									{ sprintf(
										/* translators: %d: how many are listed. */
										__(
											'Showing the first %d. Type part of a name to find the rest.',
											'cliezoo'
										),
										PICKER_LIMIT
									) }
								</p>
							) }
							{ ! shown.length && (
								<p className="text-sm text-muted">
									{ __( 'No template matches.', 'cliezoo' ) }
								</p>
							) }
						</div>
						{ canManage && '' !== template && (
							<Select
								label={ __( 'Template category', 'cliezoo' ) }
								description={ __(
									'Changes the template itself, for everyone.',
									'cliezoo'
								) }
								items={ [
									{
										id: 'none',
										label: __( 'No category', 'cliezoo' ),
									},
									...( categoryList.data ?? [] ).map(
										( one ) => ( {
											id: one.value,
											label: one.label,
										} )
									),
								] }
								selectedKey={
									rows.find( ( row ) => row.uid === template )
										?.category || 'none'
								}
								onSelectionChange={ ( picked ) =>
									recategorise(
										template,
										'none' === picked
											? ''
											: String( picked )
									)
								}
							/>
						) }
						<TextField
							label={ __( 'Project name', 'cliezoo' ) }
							value={ name }
							isRequired
							onChange={ setName }
						/>
						{ ! client && clients.isError && (
							<ErrorState
								error={ clients.error }
								title={ __(
									'The clients could not be loaded.',
									'cliezoo'
								) }
								onRetry={ () => clients.refetch() }
							/>
						) }
						{ ! client && clients.isPending && (
							<Skeleton className="h-10" />
						) }
						{ ! client &&
							! clients.isPending &&
							! clients.isError && (
								<Select
									label={ __( 'Client', 'cliezoo' ) }
									// Left empty, the project is the studio's own (D-0361).
									placeholder={ __(
										'No client: an internal project',
										'cliezoo'
									) }
									description={
										PICKER_LIMIT ===
										( clients.data ?? [] ).length
											? sprintf(
													/* translators: %d: how many are listed. */
													__(
														'Showing the first %d, by name.',
														'cliezoo'
													),
													PICKER_LIMIT
												)
											: undefined
									}
									// Once one is picked it can be put back to
									// none (D-0361).
									items={ [
										{
											id: INTERNAL,
											label: __(
												'No client: an internal project',
												'cliezoo'
											),
										},
										...( clients.data ?? [] ).map(
											( row ) => ( {
												id: row.uid,
												label: row.name,
											} )
										),
									] }
									selectedKey={ into || null }
									onSelectionChange={ ( chosenKey ) =>
										setInto(
											INTERNAL === chosenKey
												? ''
												: String( chosenKey ?? '' )
										)
									}
								/>
							) }
						<TextField
							label={ __( 'Starts on', 'cliezoo' ) }
							description={ __(
								'Dates in the template move with it.',
								'cliezoo'
							) }
							type="date"
							className="w-44"
							value={ start }
							onChange={ setStart }
						/>
						{ '' !== template && !! parts.data?.length && (
							<PartChoices
								parts={ parts.data }
								chosen={
									copying ??
									savedParts(
										( templates.data ?? [] ).find(
											( row ) => row.uid === template
										)
									)
								}
								onChange={ setCopying }
							/>
						) }
						{ '' !== template && (
							<Slot
								name="project.template-use"
								badge={ false }
								props={ { template, extras, setExtras } }
							/>
						) }
					</>
				) }
			</div>
		</Dialog>
	);
}
