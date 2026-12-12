/**
 * Starting a form from a template, and keeping one as a template.
 *
 * The built-in ones (an enquiry form, onboarding, a brief, a support request)
 * come first, then the team's own, each saying what it is for.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { useNavigate } from '@tanstack/react-router';
import { ClipboardList, LayoutTemplate } from 'lucide-react';
import {
	api,
	can,
	getBoot,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import { Button, Dialog, Skeleton, TextField, cx, toast } from '@cliezoo/ui';

interface FormTemplate {
	id: string;
	name: string;
	description: string;
	kind: string;
	category: string;
	builtin: boolean;
}

const FOR = (): Record< string, string > => ( {
	lead: __( 'Enquiries', 'cliezoo' ),
	questionnaire: __( 'Questionnaire', 'cliezoo' ),
	request: __( 'Requests', 'cliezoo' ),
} );

/** Whether this person may keep templates for the team. */
export function canKeepTemplates(): boolean {
	const user = getBoot().user;
	return (
		!! user &&
		! user.client &&
		( user.admin || can.toggle( user, 'templates_manage' ) )
	);
}

export function FromTemplateDialog( {
	isOpen,
	onOpenChange,
}: {
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
} ) {
	const navigate = useNavigate();
	const queries = useQueryClient();
	const [ busy, setBusy ] = useState( '' );
	const templates = useQuery( {
		queryKey: [ 'forms', 'templates' ],
		enabled: isOpen,
		staleTime: 60_000,
		queryFn: async () =>
			( await api.get< FormTemplate[] >( '/forms/templates' ) ).data,
	} );

	const start = async ( template: string ) => {
		setBusy( template );
		try {
			const made = (
				await api.post< { uid: string } >( '/forms/from-template', {
					template,
				} )
			).data;
			await queries.invalidateQueries( { queryKey: [ 'forms' ] } );
			onOpenChange( false );
			navigate( { to: '/forms/$uid', params: { uid: made.uid } } );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( '' );
		}
	};

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			title={ __( 'Start from a template', 'cliezoo' ) }
			description={ __(
				'It starts as a draft, with its questions ready to change.',
				'cliezoo'
			) }
			size="lg"
		>
			<ul className="grid gap-2 sm:grid-cols-2">
				{ templates.isPending &&
					[ 1, 2, 3, 4 ].map( ( n ) => (
						<li key={ n }>
							<Skeleton className="h-16" />
						</li>
					) ) }
				{ ( templates.data ?? [] ).map( ( one ) => (
					<li key={ one.id }>
						<button
							type="button"
							disabled={ !! busy }
							onClick={ () => start( one.id ) }
							className={ cx(
								'flex h-full w-full items-start gap-3 rounded-lg border border-line p-3 text-start hover:border-accent hover:bg-sunken disabled:opacity-60',
								busy === one.id && 'border-accent'
							) }
						>
							<span className="mt-0.5 text-muted">
								{ one.builtin ? (
									<ClipboardList
										size={ 18 }
										aria-hidden="true"
									/>
								) : (
									<LayoutTemplate
										size={ 18 }
										aria-hidden="true"
									/>
								) }
							</span>
							<span className="min-w-0">
								<span className="block text-sm font-medium text-fg">
									{ one.name }
								</span>
								<span className="mt-0.5 block text-xs text-muted">
									{ [
										FOR()[ one.kind ] ?? one.kind,
										one.category,
									]
										.filter( Boolean )
										.join( ' · ' ) }
								</span>
								{ !! one.description && (
									<span className="mt-0.5 block text-xs text-muted">
										{ one.description }
									</span>
								) }
							</span>
						</button>
					</li>
				) ) }
			</ul>
		</Dialog>
	);
}

export function SaveFormTemplateDialog( {
	uid,
	title,
	isOpen,
	onOpenChange,
}: {
	uid: string;
	title: string;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
} ) {
	const queries = useQueryClient();
	const [ name, setName ] = useState( title );
	const [ category, setCategory ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			title={ __( 'Save as template', 'cliezoo' ) }
			description={ __(
				'New forms can start from its questions. Whose it is — the client, the contact, the project — is not part of it.',
				'cliezoo'
			) }
			size="sm"
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						isDisabled={ ! name.trim() }
						onPress={ async () => {
							setBusy( true );
							try {
								await api.post(
									`/forms/${ uid }/save-as-template`,
									{ name, category }
								);
								await queries.invalidateQueries( {
									queryKey: [ 'forms', 'templates' ],
								} );
								toast.success(
									__( 'Template saved.', 'cliezoo' )
								);
								close();
							} catch ( error ) {
								toast.error( ( error as ApiError ).message );
							} finally {
								setBusy( false );
							}
						} }
					>
						{ __( 'Save template', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="flex flex-col gap-3">
				<TextField
					label={ __( 'Template name', 'cliezoo' ) }
					value={ name }
					onChange={ setName }
				/>
				<TextField
					label={ __( 'Category', 'cliezoo' ) }
					description={ __(
						'Optional: where it is filed among the others.',
						'cliezoo'
					) }
					value={ category }
					onChange={ setCategory }
				/>
			</div>
		</Dialog>
	);
}
