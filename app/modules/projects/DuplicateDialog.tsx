/**
 * Copying a project, and saving one as a template.
 *
 * What a copy brings is asked for rather than assumed, and the list of
 * things it can bring comes from the server, so it grows as modules are
 * added instead of promising to copy tasks before tasks exist.
 */
import { useEffect, useRef, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import {
	api,
	idempotencyKey,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Button,
	Checkbox,
	Dialog,
	ErrorState,
	Select,
	Skeleton,
	TextField,
	toast,
} from '@cliezoo/ui';

/**
 * The project categories, for choosing a template's.
 *
 * @param enabled Whether the dialog asking is open.
 */
export function useCategories( enabled: boolean ) {
	return useQuery( {
		queryKey: [ 'lists' ],
		enabled,
		staleTime: 5 * 60_000,
		queryFn: async () =>
			(
				await api.get<
					Record<
						string,
						{ values: Array< { value: string; label: string } > }
					>
				>( '/lists' )
			).data,
		select: ( lists ) => lists.project_category?.values ?? [],
	} );
}

interface Part {
	id: string;
	label: string;
}

/**
 * The parts a copy or a template can carry over.
 *
 * @param enabled Whether the dialog asking is open.
 */
export function useParts( enabled: boolean ) {
	return useQuery( {
		queryKey: [ 'projects', 'parts' ],
		enabled,
		staleTime: 5 * 60 * 1000,
		queryFn: async () =>
			( await api.get< { parts: Part[] } >( '/projects/parts' ) ).data
				.parts,
	} );
}

/**
 * The checkboxes for what comes with a copy.
 *
 * @param root0
 * @param root0.parts
 * @param root0.chosen
 * @param root0.onChange
 */
export function PartChoices( {
	parts,
	chosen,
	onChange,
}: {
	parts: Part[];
	chosen: string[];
	onChange: ( ids: string[] ) => void;
} ) {
	return (
		<fieldset className="space-y-2">
			<legend className="text-sm font-medium text-fg">
				{ __( 'What comes with it', 'cliezoo' ) }
			</legend>
			{ parts.map( ( part ) => (
				<Checkbox
					key={ part.id }
					isSelected={ chosen.includes( part.id ) }
					onChange={ ( selected: boolean ) =>
						onChange(
							selected
								? [ ...chosen, part.id ]
								: chosen.filter( ( id ) => id !== part.id )
						)
					}
				>
					{ part.label }
				</Checkbox>
			) ) }
		</fieldset>
	);
}

export function DuplicateDialog( {
	uid,
	name,
	isOpen,
	onOpenChange,
	onCopied,
}: {
	uid: string;
	name: string;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	onCopied: ( uid: string ) => void;
} ) {
	const queries = useQueryClient();
	const parts = useParts( isOpen );
	const [ title, setTitle ] = useState( '' );
	const [ chosen, setChosen ] = useState< string[] >( [] );
	const [ starts, setStarts ] = useState( '' );
	const [ due, setDue ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	// One key per opening, so a retried request makes one copy rather than
	// a second project nobody asked for.
	const key = useRef( idempotencyKey() );

	useEffect( () => {
		if ( isOpen ) {
			setTitle(
				sprintf(
					/* translators: %s: the project being copied. */
					__( '%s (copy)', 'cliezoo' ),
					name
				)
			);
			setChosen( [] );
			setStarts( '' );
			setDue( '' );
			key.current = idempotencyKey();
		}
	}, [ isOpen, name ] );

	const copy = async () => {
		if ( busy ) {
			return;
		}
		setBusy( true );
		try {
			const response = await api.post< { uid: string } >(
				`/projects/${ uid }/duplicate`,
				{
					name: title,
					include: chosen,
					...( '' === starts ? {} : { start_date: starts } ),
					...( '' === due ? {} : { due_date: due } ),
				},
				{ idempotencyKey: key.current }
			);
			await queries.invalidateQueries( { queryKey: [ 'projects' ] } );
			toast.success( __( 'Copied.', 'cliezoo' ) );
			onOpenChange( false );
			onCopied( String( response.data.uid ) );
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
			title={ __( 'Copy this project', 'cliezoo' ) }
			description={ __(
				'The copy starts as planned, whatever this one is doing now, and it takes only the dates you give it.',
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
						isDisabled={ '' === title.trim() }
						onPress={ copy }
					>
						{ __( 'Make the copy', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="space-y-4">
				<TextField
					label={ __( 'Name', 'cliezoo' ) }
					value={ title }
					isRequired
					onChange={ setTitle }
				/>
				<div className="grid gap-3 sm:grid-cols-2">
					<TextField
						label={ __( 'Starts', 'cliezoo' ) }
						type="date"
						value={ starts }
						onChange={ setStarts }
					/>
					<TextField
						label={ __( 'Due', 'cliezoo' ) }
						type="date"
						value={ due }
						onChange={ setDue }
					/>
				</div>
				{ parts.isPending && <Skeleton className="h-16" /> }
				{ parts.isError && (
					<ErrorState
						error={ parts.error }
						onRetry={ () => parts.refetch() }
					/>
				) }
				{ parts.data && (
					<PartChoices
						parts={ parts.data }
						chosen={ chosen }
						onChange={ setChosen }
					/>
				) }
			</div>
		</Dialog>
	);
}

export function SaveTemplateDialog( {
	uid,
	name,
	isOpen,
	onOpenChange,
}: {
	uid: string;
	name: string;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
} ) {
	const queries = useQueryClient();
	const parts = useParts( isOpen );
	const [ title, setTitle ] = useState( '' );
	const [ chosen, setChosen ] = useState< string[] >( [] );
	// Null until somebody picks one: the template then takes the
	// project's own category, as it always has.
	const [ category, setCategory ] = useState< string | null >( null );
	const categories = useCategories( isOpen );
	const [ busy, setBusy ] = useState( false );
	const key = useRef( idempotencyKey() );

	useEffect( () => {
		if ( isOpen ) {
			setTitle( name );
			setChosen( [] );
			setCategory( null );
			key.current = idempotencyKey();
		}
	}, [ isOpen, name ] );

	const save = async () => {
		if ( busy ) {
			return;
		}
		setBusy( true );
		try {
			const saved = await api.post< { uid: string } >(
				`/projects/${ uid }/template`,
				{ name: title, include: chosen },
				{ idempotencyKey: key.current }
			);
			if ( null !== category ) {
				await api.patch( `/project_templates/${ saved.data.uid }`, {
					category: category || null,
				} );
			}
			await queries.invalidateQueries( {
				queryKey: [ 'project_templates' ],
			} );
			toast.success( __( 'Saved as a template.', 'cliezoo' ) );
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
			title={ __( 'Save as a template', 'cliezoo' ) }
			description={ __(
				'A template starts new projects from this one. It keeps looking at this project, so if it is deleted the template says so rather than making something half-right.',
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
						isDisabled={ '' === title.trim() }
						onPress={ save }
					>
						{ __( 'Save template', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="space-y-4">
				<TextField
					label={ __( 'Template name', 'cliezoo' ) }
					value={ title }
					isRequired
					onChange={ setTitle }
				/>
				<Select
					label={ __( 'Category', 'cliezoo' ) }
					description={ __(
						'Templates are grouped by it when a project is started from one.',
						'cliezoo'
					) }
					items={ [
						{
							id: 'same',
							label: __( 'The project’s category', 'cliezoo' ),
						},
						{ id: 'none', label: __( 'No category', 'cliezoo' ) },
						...( categories.data ?? [] ).map( ( one ) => ( {
							id: one.value,
							label: one.label,
						} ) ),
					] }
					selectedKey={
						null === category ? 'same' : category || 'none'
					}
					onSelectionChange={ ( picked ) => {
						const value = String( picked );
						if ( 'same' === value ) {
							setCategory( null );
						} else {
							setCategory( 'none' === value ? '' : value );
						}
					} }
				/>
				{ parts.isPending && <Skeleton className="h-16" /> }
				{ parts.isError && (
					<ErrorState
						error={ parts.error }
						onRetry={ () => parts.refetch() }
					/>
				) }
				{ parts.data && (
					<PartChoices
						parts={ parts.data }
						chosen={ chosen }
						onChange={ setChosen }
					/>
				) }
			</div>
		</Dialog>
	);
}
