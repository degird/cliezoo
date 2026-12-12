/**
 * Starting from something rather than from nothing.
 *
 * A blank document is the reason a quote sits unwritten for three days, so the
 * library leads with what each template is *for* and shows the actual words
 * before anybody commits to them: nobody starts a document from a name.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { useNavigate } from '@tanstack/react-router';
import {
	api,
	can,
	getBoot,
	useQuery,
	useQueryClient,
	type ApiError,
} from '@cliezoo/data';
import {
	Badge,
	Button,
	Dialog,
	Select,
	Skeleton,
	TextField,
	toast,
} from '@cliezoo/ui';
import { DocumentPreview } from './DocumentPreview';
import type { Block } from '../../packages/app/documents/Drawn';

type Template = {
	id: string;
	name: string;
	kind: string;
	category: string;
	tags?: string[];
	description?: string;
	builtin?: boolean;
	/** The one its kind starts from when nobody picks another. */
	default?: boolean;
};

type Library = {
	templates?: Template[];
	categories?: Record< string, string >;
};

type One = {
	id: string;
	name: string;
	kind: string;
	blocks?: Block[];
	terms?: string;
};

const KIND = (): Record< string, string > => ( {
	quote: __( 'Quote', 'cliezoo' ),
	proposal: __( 'Proposal', 'cliezoo' ),
	contract: __( 'Contract', 'cliezoo' ),
	sow: __( 'Statement of work', 'cliezoo' ),
} );

/**
 * The picker.
 *
 * @param root0              Props.
 * @param root0.isOpen       Whether it is showing.
 * @param root0.onOpenChange Called when it closes.
 * @param root0.client       The client to make it for, where one is known.
 */
export function TemplatePicker( {
	isOpen,
	onOpenChange,
	client,
}: {
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	client?: string;
} ) {
	const navigate = useNavigate();
	const [ looking, setLooking ] = useState( '' );
	const [ category, setCategory ] = useState( '' );
	const [ reading, setReading ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const queries = useQueryClient();
	const user = getBoot().user;
	const choosing =
		!! user && ( user.admin || can.toggle( user, 'templates_manage' ) );

	const library = useQuery< Library >( {
		queryKey: [ 'documents', 'templates', looking, category ],
		enabled: isOpen,
		queryFn: async () =>
			(
				await api.get< Library >( '/documents/templates', {
					q: looking,
					category,
				} )
			).data,
	} );

	const one = useQuery< One >( {
		queryKey: [ 'documents', 'template', reading ],
		enabled: '' !== reading,
		queryFn: async () =>
			// A ULID or "builtin:key": both are safe in a path segment,
			// and encoding the colon is what turns this into a 404.
			( await api.get< One >( `/documents/templates/${ reading }` ) )
				.data,
	} );

	const rows = library.data?.templates ?? [];
	const groups = library.data?.categories ?? {};

	const use = async ( id: string ) => {
		setBusy( true );
		try {
			const { data } = await api.post< { uid: string } >(
				'/documents/from-template',
				{ template: id, client }
			);
			onOpenChange( false );
			navigate( { to: '/documents/$uid', params: { uid: data.uid } } );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	// A new template from one that is nearly right (C-0230).
	const copy = async ( row: Template ) => {
		try {
			await api.post( `/documents/templates/${ row.id }/copy` );
			await queries.invalidateQueries( {
				queryKey: [ 'documents', 'templates' ],
			} );
			toast.success(
				__( 'Copied. The copy is yours to change.', 'cliezoo' )
			);
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const makeDefault = async ( row: Template, on: boolean ) => {
		try {
			await api.post( '/documents/templates/default', {
				kind: row.kind,
				template: on ? row.id : '',
			} );
			await queries.invalidateQueries( {
				queryKey: [ 'documents', 'templates' ],
			} );
			toast.success(
				on
					? __( 'New ones of this kind start from it.', 'cliezoo' )
					: __( 'New ones of this kind start blank.', 'cliezoo' )
			);
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="lg"
			title={ __( 'Start from a template', 'cliezoo' ) }
			description={ __(
				'The words are yours to change once it is a draft. Nothing here is legal advice.',
				'cliezoo'
			) }
		>
			<div className="flex flex-col gap-3">
				<div className="flex flex-wrap items-start gap-3">
					<div className="min-w-48 flex-1">
						<TextField
							label={ __( 'Look for one', 'cliezoo' ) }
							value={ looking }
							onChange={ setLooking }
							description={ __(
								'By name, or by what it is for — “retainer”, “rewire”.',
								'cliezoo'
							) }
						/>
					</div>
					<Select
						label={ __( 'Who it is for', 'cliezoo' ) }
						selectedKey={ category }
						onSelectionChange={ ( key ) =>
							setCategory( String( key ) )
						}
						items={ [
							{ id: '', label: __( 'Anyone', 'cliezoo' ) },
							...Object.entries( groups ).map(
								( [ id, label ] ) => ( { id, label } )
							),
						] }
					/>
				</div>

				{ library.isPending && <Skeleton className="h-40" /> }

				{ ! library.isPending && ! rows.length && (
					<p className="text-sm text-muted">
						{ __(
							'Nothing matches that. Clear the search to see the whole library.',
							'cliezoo'
						) }
					</p>
				) }

				<div className="grid gap-3 lg:grid-cols-2">
					<ul className="flex max-h-96 min-w-0 flex-col gap-2 overflow-y-auto">
						{ rows.map( ( row ) => (
							<li
								key={ row.id }
								className="rounded border border-line p-3"
							>
								<div className="flex flex-wrap items-baseline gap-2">
									<span className="flex-1 text-sm font-medium text-fg">
										{ row.name }
									</span>
									<Badge tone="neutral">
										{ KIND()[ row.kind ] ?? row.kind }
									</Badge>
									{ ! row.builtin && (
										<Badge tone="accent">
											{ __( 'Yours', 'cliezoo' ) }
										</Badge>
									) }
									{ !! row.default && (
										<Badge tone="success">
											{ __( 'Default', 'cliezoo' ) }
										</Badge>
									) }
								</div>
								{ !! row.description && (
									<p className="mt-1 text-xs text-muted">
										{ row.description }
									</p>
								) }
								<div className="mt-2 flex flex-wrap gap-2">
									<Button
										size="sm"
										variant="ghost"
										onPress={ () => setReading( row.id ) }
									>
										{ __( 'Read it', 'cliezoo' ) }
									</Button>
									<Button
										size="sm"
										variant="primary"
										isDisabled={ busy }
										onPress={ () => use( row.id ) }
									>
										{ __( 'Use this one', 'cliezoo' ) }
									</Button>
									{ choosing && (
										<Button
											size="sm"
											variant="ghost"
											onPress={ () => copy( row ) }
										>
											{ __( 'Make a copy', 'cliezoo' ) }
										</Button>
									) }
									{ choosing && (
										<Button
											size="sm"
											variant="ghost"
											onPress={ () =>
												makeDefault(
													row,
													! row.default
												)
											}
										>
											{ row.default
												? __(
														'Stop starting from it',
														'cliezoo'
													)
												: __(
														'Make it the default',
														'cliezoo'
													) }
										</Button>
									) }
								</div>
							</li>
						) ) }
					</ul>

					<div className="max-h-96 overflow-y-auto">
						{ '' === reading && (
							<p className="text-sm text-muted">
								{ __(
									'Read one and it is shown here as a client would see it.',
									'cliezoo'
								) }
							</p>
						) }
						{ '' !== reading && one.isPending && (
							<Skeleton className="h-40" />
						) }
						{ !! one.error && (
							<p className="text-sm text-danger">
								{ ( one.error as ApiError ).message }
							</p>
						) }
						{ !! one.data && (
							<DocumentPreview
								blocks={ one.data.blocks ?? [] }
								currency=""
								total={ 0 }
								terms={ one.data.terms }
								draft={ false }
							/>
						) }
					</div>
				</div>
			</div>
		</Dialog>
	);
}
