/**
 * Starting a doc: blank, or from a template — the built-in ones (an SOP,
 * meeting notes, a brief…) and the team's own.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { useNavigate } from '@tanstack/react-router';
import { FileText, LayoutTemplate } from 'lucide-react';
import { api, useQuery, useQueryClient, type ApiError } from '@cliezoo/data';
import { Dialog, Skeleton, cx, toast } from '@cliezoo/ui';
import { Slot } from '../../packages/app/slot';
import { untitled, type Template } from './bits';

export function NewDocDialog( {
	isOpen,
	onOpenChange,
	fixed = {},
}: {
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	/** Values every new doc gets here: parent, client, project, task. */
	fixed?: Record< string, string >;
} ) {
	const navigate = useNavigate();
	const queries = useQueryClient();
	const [ busy, setBusy ] = useState( '' );
	const templates = useQuery( {
		queryKey: [ 'docs', 'templates' ],
		enabled: isOpen,
		staleTime: 60_000,
		queryFn: async () =>
			( await api.get< Template[] >( '/docs/templates' ) ).data,
	} );

	const start = async ( template: string ) => {
		setBusy( template );
		try {
			// A task is linked afterwards: the template route knows where a
			// doc sits and whose it is, not which task it belongs to.
			const { task, ...where } = fixed;
			const made = (
				'blank' === template
					? await api.post< { uid: string } >( '/docs', {
							title: untitled(),
							...fixed,
						} )
					: await api.post< { uid: string } >(
							'/docs/from-template',
							{
								template,
								...where,
							}
						)
			).data;
			if ( task && 'blank' !== template ) {
				await api.patch( `/docs/${ made.uid }`, { task } );
			}
			await queries.invalidateQueries( { queryKey: [ 'docs' ] } );
			onOpenChange( false );
			navigate( { to: '/docs/$uid', params: { uid: made.uid } } );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( '' );
		}
	};

	const card = (
		id: string,
		name: string,
		description: string,
		builtin: boolean
	) => (
		<li key={ id }>
			<button
				type="button"
				disabled={ !! busy }
				onClick={ () => start( id ) }
				className={ cx(
					'flex h-full w-full items-start gap-3 rounded-lg border border-line p-3 text-start hover:border-accent hover:bg-sunken disabled:opacity-60',
					busy === id && 'border-accent'
				) }
			>
				<span className="mt-0.5 text-muted">
					{ 'blank' === id || builtin ? (
						<FileText size={ 18 } aria-hidden="true" />
					) : (
						<LayoutTemplate size={ 18 } aria-hidden="true" />
					) }
				</span>
				<span className="min-w-0">
					<span className="block text-sm font-medium text-fg">
						{ name }
					</span>
					{ !! description && (
						<span className="mt-0.5 block text-xs text-muted">
							{ description }
						</span>
					) }
				</span>
			</button>
		</li>
	);

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			title={ __( 'New doc', 'cliezoo' ) }
			size="lg"
		>
			<ul className="grid gap-2 sm:grid-cols-2">
				{ card(
					'blank',
					__( 'Blank doc', 'cliezoo' ),
					__( 'Start from nothing; type "/" for blocks.', 'cliezoo' ),
					true
				) }
				{ templates.isPending &&
					[ 1, 2, 3 ].map( ( n ) => (
						<li key={ n }>
							<Skeleton className="h-16" />
						</li>
					) ) }
				{ ( templates.data ?? [] ).map( ( one ) =>
					card( one.id, one.name, one.description, one.builtin )
				) }
			</ul>
			<div className="mt-3">
				<Slot
					name="doc.create-options"
					variant="row"
					props={ {
						// Where a new doc goes, and how an add-on's new doc
						// (Pro's Word or PDF import) is opened.
						fixed,
						onMade: async ( uid: string ) => {
							await queries.invalidateQueries( {
								queryKey: [ 'docs' ],
							} );
							onOpenChange( false );
							navigate( { to: '/docs/$uid', params: { uid } } );
						},
					} }
				/>
			</div>
		</Dialog>
	);
}
