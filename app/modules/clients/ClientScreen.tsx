/**
 * One client: who they are, how they are doing, and everything attached.
 */
import { Suspense, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Link as RouterLink,
	useNavigate,
	useParams,
} from '@tanstack/react-router';
import {
	Combine,
	Download,
	FolderKanban,
	Mail,
	MessageSquare,
	Pencil,
	Plus,
	ShieldOff,
	Share2,
	Trash2,
	TrendingUp,
	UserPlus,
} from 'lucide-react';
import {
	api,
	can,
	formatFullDate,
	formatNumber,
	getBoot,
	safeHref,
	useQuery,
	useModule,
	useQueryClient,
	type ApiError,
	type SessionUser,
} from '@cliezoo/data';
import { GroupMembers } from './GroupMembers';
import {
	Badge,
	Button,
	Dialog,
	Menu,
	MenuItem,
	MenuTrigger,
	toast,
	ProBadgeSlot,
} from '@cliezoo/ui';
import { RecordScreen } from '../../packages/app/record/RecordScreen';
import { NotesPanel, TodosPanel } from '../../packages/app/record/NotesPanel';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { FieldInput } from '../../packages/app/form/FieldInput';
import { ShareDialog } from '../../packages/app';
import { KeyFigures } from './KeyFigures';
import { LocationsPanel } from './LocationsPanel';
import { TeamPanel } from './TeamPanel';
import { DeleteClientDialog } from './DeleteClientDialog';
import { FavouriteButton } from '../../packages/app/FavouriteButton';
import { WatchButton } from '../../packages/app/WatchButton';
import { LocalTime } from '../../packages/app/LocalTime';
import { Slot } from '../../packages/app/slot';
import { NewThreadDialog } from '../conversations/NewConversation';
import { WriteEmailLater } from '../emails/EmailThem';

type Client = Record< string, unknown > & { uid: string; name: string };

/** Everything worth editing about a client, grouped the way people think. */
export const CLIENT_SECTIONS = () => [
	{
		title: __( 'Basics', 'cliezoo' ),
		fields: [
			'name',
			'legal_name',
			'email',
			'phone',
			'website',
			'initials',
			'logo_file',
			'parent',
		],
	},
	{
		title: __( 'How you classify them', 'cliezoo' ),
		fields: [
			'type',
			'sub_type',
			'industry',
			'territory',
			'stage',
			'status',
			'tags',
		],
	},
	{
		title: __( 'The business', 'cliezoo' ),
		fields: [ 'head_count', 'annual_revenue', 'tax_number', 'owner' ],
	},
	{
		title: __( 'Money and language', 'cliezoo' ),
		description: __(
			'What new quotes and invoices for this client start with.',
			'cliezoo'
		),
		fields: [
			'currency',
			'payment_terms',
			'tax_rate',
			'hourly_rate',
			'timezone',
			'language',
		],
	},
	{
		title: __( 'Anything else', 'cliezoo' ),
		wide: true,
		fields: [ 'description' ],
	},
];

/**
 * How many clients are filed under one, counted by the server: a page of a
 * hundred said "100 clients" for a group of 150 (F-0099).
 *
 * @param uid The group's uid.
 */
export async function clientsUnder( uid: string ): Promise< number > {
	const said = await api.get< Array< { uid: string } > >( '/clients', {
		filter: JSON.stringify( {
			field: 'parent',
			op: 'eq',
			value: uid,
		} ),
		limit: 1,
		fields: 'uid',
		with_total: 1,
	} );
	return Number( said.meta?.total ?? said.data.length );
}

/**
 * What a person may start from a client's page. Only what they may do is
 * offered: the read-only role and a member without the right to add people
 * were offered New and Edit, and the server refused them (F-0105, F-0107).
 *
 * @param me      The reader.
 * @param dealsOn Whether the deals module is on.
 */
export function clientActions( me: SessionUser | null, dealsOn: boolean ) {
	const mayWrite = !! me && ! me.client && can.write( me );
	const mayContact = mayWrite && can.toggle( me, 'clients_edit' );
	const mayProject = mayWrite && can.toggle( me, 'projects_create' );
	const mayMessage = mayWrite && can.toggle( me, 'create_conversations' );
	// A deal is offered only where deals are on and this person may make one.
	const deals = dealsOn && can.see( me, 'deals' ) && mayWrite;
	return {
		mayWrite,
		mayContact,
		mayProject,
		mayMessage,
		deals,
		mayMake: mayContact || mayProject || deals || mayMessage,
	};
}

export default function ClientScreen() {
	const { uid } = useParams( { strict: false } ) as { uid: string };
	const navigate = useNavigate();
	const queries = useQueryClient();
	const [ editing, setEditing ] = useState( false );
	const [ sharing, setSharing ] = useState( false );
	const [ writing, setWriting ] = useState( false );
	const [ merging, setMerging ] = useState( false );
	const [ closingPortal, setClosingPortal ] = useState( false );
	// Making something for this client from its page, and deleting it.
	const [ making, setMaking ] = useState<
		'' | 'contact' | 'project' | 'deal' | 'message'
	>( '' );
	const staff = ! getBoot().user?.client;
	const { mayWrite, mayContact, mayProject, mayMessage, deals, mayMake } =
		clientActions( getBoot().user, useModule( 'deals' ) );
	const [ deleting, setDeleting ] = useState( false );

	const client = useQuery( {
		queryKey: [ 'clients', uid ],
		queryFn: async () =>
			( await api.get< Client >( `/clients/${ uid }` ) ).data,
	} );
	const record = client.data;
	const parent = record?.parent as
		{ uid: string; label: string } | null | undefined;
	// The clients filed under this one. A group keeps the brand; the
	// companies under it keep the work.
	const under = useQuery( {
		queryKey: [ 'clients', 'under', uid ],
		queryFn: () => clientsUnder( uid ),
	} );
	const howMany = under.data ?? 0;

	const portal = async ( active: boolean ) => {
		try {
			await api.post( `/clients/${ uid }/portal`, { active } );
			await queries.invalidateQueries( { queryKey: [ 'clients', uid ] } );
			toast.success(
				active
					? __( 'Portal access is on.', 'cliezoo' )
					: __(
							'Portal access is off. Their people are signed out.',
							'cliezoo'
						)
			);
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	const download = async () => {
		try {
			const data = await api.get< Record< string, unknown > >(
				`/clients/${ uid }/export`
			);
			const blob = new Blob(
				[ JSON.stringify( data.data, null, '\t' ) ],
				{
					type: 'application/json',
				}
			);
			const link = document.createElement( 'a' );
			const url = URL.createObjectURL( blob );
			link.href = url;
			link.download = `${ String( record?.number ?? 'client' ) }.json`;
			document.body.append( link );
			link.click();
			link.remove();
			window.setTimeout( () => URL.revokeObjectURL( url ), 0 );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	return (
		<>
			<RecordScreen
				type="clients"
				record={ record }
				isPending={ client.isPending }
				error={ client.isError ? client.error : undefined }
				onRetry={ () => client.refetch() }
				title={ String( record?.name ?? '' ) }
				avatar={ {
					name: String( record?.name ?? '' ),
					// The initials saved in the form: offered and never shown (F-0099).
					initials:
						( record?.initials as string | null ) ?? undefined,
					src: ( record?.logo_url as string | null ) ?? undefined,
				} }
				meta={
					record ? (
						<span className="flex flex-wrap items-center gap-x-2 gap-y-1">
							{ !! record.number && (
								<span className="font-mono text-xs">
									{ String( record.number ) }
								</span>
							) }
							{ /* The group it belongs to, and — when it is the
							     group — how many belong to it. */ }
							{ !! parent && (
								<RouterLink
									to={ `/clients/${ parent.uid }` }
									className="text-accent-fg hover:underline"
								>
									{ sprintf(
										/* translators: %s: the company this one is part of. */
										__( 'Part of %s', 'cliezoo' ),
										parent.label
									) }
								</RouterLink>
							) }
							{ howMany > 0 && (
								<span>
									{ sprintf(
										/* translators: %d: how many clients are part of this one. */
										_n(
											'%d client',
											'%d clients',
											howMany,
											'cliezoo'
										),
										howMany
									) }
								</span>
							) }
							{ !! record.email && (
								<span>{ String( record.email ) }</span>
							) }
							{ !! record.website &&
								( safeHref( record.website ) ? (
									<a
										href={ safeHref( record.website ) }
										target="_blank"
										rel="noreferrer noopener"
										className="text-accent-fg hover:underline"
									>
										{ String( record.website ).replace(
											/^https?:\/\//,
											''
										) }
									</a>
								) : (
									// Kept on screen, but not clickable: an
									// address the browser should not follow.
									<span>{ String( record.website ) }</span>
								) ) }
							{ !! record.type_label && (
								<Badge tone="neutral">
									{ String( record.type_label ) }
								</Badge>
							) }
							{ !! record.industry_label && (
								<span>{ String( record.industry_label ) }</span>
							) }
							{ !! record.timezone && (
								<LocalTime zone={ String( record.timezone ) } />
							) }
							{ false === record.portal_active && (
								<Badge tone="warning">
									{ __( 'Portal off', 'cliezoo' ) }
								</Badge>
							) }
						</span>
					) : null
				}
				actions={
					<>
						{ !! record && (
							<WatchButton
								type="clients"
								uid={ uid }
								label={ String( record.name ) }
							/>
						) }
						{ !! record && (
							<FavouriteButton
								type="clients"
								uid={ uid }
								label={ String( record.name ) }
							/>
						) }
						{ mayMake && (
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
												| 'contact'
												| 'project'
												| 'deal'
												| 'message'
										)
									}
								>
									{ mayContact && (
										<MenuItem
											id="contact"
											icon={ <UserPlus size={ 16 } /> }
										>
											{ __( 'Contact', 'cliezoo' ) }
										</MenuItem>
									) }
									{ mayProject && (
										<MenuItem
											id="project"
											icon={
												<FolderKanban size={ 16 } />
											}
										>
											{ __( 'Project', 'cliezoo' ) }
										</MenuItem>
									) }
									{ deals && (
										<MenuItem
											id="deal"
											icon={ <TrendingUp size={ 16 } /> }
										>
											{ __( 'Deal', 'cliezoo' ) }
										</MenuItem>
									) }
									{ mayMessage && (
										<MenuItem
											id="message"
											icon={
												<MessageSquare size={ 16 } />
											}
										>
											{ __( 'Message', 'cliezoo' ) }
										</MenuItem>
									) }
								</Menu>
							</MenuTrigger>
						) }
						{ mayWrite && (
							<Button
								icon={
									<Pencil size={ 15 } aria-hidden="true" />
								}
								onPress={ () => setEditing( true ) }
							>
								{ __( 'Edit', 'cliezoo' ) }
							</Button>
						) }
						<Button
							icon={ <Share2 size={ 15 } aria-hidden="true" /> }
							onPress={ () => setSharing( true ) }
						>
							{ __( 'Share', 'cliezoo' ) }
						</Button>
						<MenuTrigger>
							<Button
								aria-label={ __(
									'More actions for this client',
									'cliezoo'
								) }
							>
								⋯
							</Button>
							<Menu
								onAction={ ( key ) => {
									if ( 'merge' === key ) {
										setMerging( true );
									} else if ( 'export' === key ) {
										download();
									} else if ( 'write' === key ) {
										setWriting( true );
									} else if ( 'delete' === key ) {
										setDeleting( true );
									} else if ( 'portal' === key ) {
										// Off signs everybody out, so it asks first.
										if ( false === record?.portal_active ) {
											portal( true );
										} else {
											setClosingPortal( true );
										}
									}
								} }
							>
								<MenuItem
									id="write"
									icon={ <Mail size={ 16 } /> }
									description={ __(
										'It goes out looking like the rest of your mail, and this client keeps it.',
										'cliezoo'
									) }
								>
									{ __( 'Write an email', 'cliezoo' ) }
								</MenuItem>
								<MenuItem
									id="merge"
									icon={ <Combine size={ 16 } /> }
									description={ __(
										'Move everything into another client.',
										'cliezoo'
									) }
								>
									{ __(
										'Merge into another client',
										'cliezoo'
									) }
								</MenuItem>
								<MenuItem
									id="portal"
									icon={ <ShieldOff size={ 16 } /> }
								>
									{ false === record?.portal_active
										? __(
												'Turn portal access on',
												'cliezoo'
											)
										: __(
												'Turn portal access off',
												'cliezoo'
											) }
								</MenuItem>
								<MenuItem
									id="export"
									icon={ <Download size={ 16 } /> }
								>
									{ __( 'Export everything', 'cliezoo' ) }
								</MenuItem>
								<MenuItem
									id="delete"
									danger
									icon={ <Trash2 size={ 16 } /> }
								>
									{ __( 'Delete…', 'cliezoo' ) }
								</MenuItem>
							</Menu>
						</MenuTrigger>
					</>
				}
				rail={
					record ? (
						<>
							{ /* The client's health score (Cliezoo Pro's). */ }
							<Slot
								name="client.health"
								badge={ false }
								props={ { uid } }
							/>
							{ staff && <KeyFigures uid={ uid } /> }
							<TeamPanel
								uid={ uid }
								team={
									( record.team_people as Array< {
										uid: string;
										label: string;
										title?: string;
									} > ) ?? []
								}
								canEdit={ mayWrite }
							/>
							<NotesPanel type="clients" uid={ uid } />
							<TodosPanel type="clients" uid={ uid } />
							<LocationsPanel client={ record } />
							<div className="space-y-1">
								<ProBadgeSlot id="client.sidebar" />
							</div>
						</>
					) : null
				}
				overview={ record ? <Overview record={ record } /> : null }
			/>

			<Dialog
				isOpen={ editing }
				onOpenChange={ setEditing }
				size="xl"
				title={ __( 'Edit client', 'cliezoo' ) }
			>
				<RecordForm
					entity="clients"
					record={ record }
					sections={ CLIENT_SECTIONS() }
					onCancel={ () => setEditing( false ) }
					onSaved={ async () => {
						setEditing( false );
						await queries.invalidateQueries( {
							queryKey: [ 'clients', uid ],
						} );
						toast.success( __( 'Client saved.', 'cliezoo' ) );
					} }
				/>
			</Dialog>

			{ ( 'contact' === making || 'project' === making ) && !! record && (
				<Dialog
					isOpen
					size="lg"
					onOpenChange={ ( open ) => ! open && setMaking( '' ) }
					title={
						'contact' === making
							? __( 'New contact', 'cliezoo' )
							: __( 'New project', 'cliezoo' )
					}
				>
					<RecordForm
						entity={
							'contact' === making ? 'contacts' : 'projects'
						}
						fixed={ { client: uid } }
						sections={ [
							{
								fields:
									'contact' === making
										? [ 'name', 'email', 'title', 'phone' ]
										: [ 'name', 'start_date', 'due_date' ],
							},
						] }
						custom={ false }
						onCancel={ () => setMaking( '' ) }
						onSaved={ ( saved ) => {
							setMaking( '' );
							navigate( {
								to: `/${
									'contact' === making
										? 'contacts'
										: 'projects'
								}/${ String( saved.uid ) }`,
							} );
						} }
					/>
				</Dialog>
			) }

			{ 'deal' === making && !! record && (
				<Dialog
					isOpen
					size="lg"
					onOpenChange={ ( open ) => ! open && setMaking( '' ) }
					title={ __( 'New deal', 'cliezoo' ) }
				>
					<RecordForm
						entity="deals"
						fixed={ { client: uid } }
						sections={ [
							{
								fields: [
									'name',
									'contact',
									'value',
									'currency',
									'pipeline',
									'stage',
									'expected_close',
								],
							},
						] }
						custom={ false }
						onCancel={ () => setMaking( '' ) }
						onSaved={ ( saved ) => {
							setMaking( '' );
							navigate( {
								to: `/deals/${ String( saved.uid ) }`,
							} );
						} }
					/>
				</Dialog>
			) }

			{ 'message' === making && (
				<NewThreadDialog
					isOpen
					onOpenChange={ ( open ) => ! open && setMaking( '' ) }
					fixed={ { client: uid } }
				/>
			) }

			{ writing && (
				<Suspense fallback={ null }>
					<WriteEmailLater
						about="clients"
						uid={ uid }
						client={ uid }
						to={ String( record?.email ?? '' ) }
						isOpen
						onClose={ () => setWriting( false ) }
					/>
				</Suspense>
			) }

			{ deleting && !! record && (
				<DeleteClientDialog
					uid={ uid }
					name={ String( record.name ) }
					onClose={ () => setDeleting( false ) }
					onDeleted={ () => navigate( { to: '/clients' } ) }
				/>
			) }

			{ sharing && (
				<Suspense fallback={ null }>
					<ShareDialog
						type="clients"
						uid={ uid }
						isOpen={ sharing }
						onOpenChange={ setSharing }
					/>
				</Suspense>
			) }

			<Dialog
				isOpen={ closingPortal }
				onOpenChange={ setClosingPortal }
				role="alertdialog"
				size="sm"
				title={ __( 'Turn portal access off?', 'cliezoo' ) }
				description={ __(
					'Everyone at this client is signed out everywhere, and none of them can sign in again until you turn it back on. Nothing is deleted.',
					'cliezoo'
				) }
				footer={ ( close ) => (
					<>
						<Button variant="ghost" onPress={ close }>
							{ __( 'Cancel', 'cliezoo' ) }
						</Button>
						<Button
							variant="danger"
							onPress={ () => {
								portal( false );
								close();
							} }
						>
							{ __( 'Turn it off', 'cliezoo' ) }
						</Button>
					</>
				) }
			/>

			<MergeDialog
				isOpen={ merging }
				onOpenChange={ setMerging }
				client={ record }
				onMerged={ ( into ) =>
					navigate( { to: `/clients/${ into }` } )
				}
			/>
		</>
	);
}

/**
 * The first tab: the details that do not belong in a panel.
 * @param root0
 * @param root0.record
 */
function Overview( { record }: { record: Client } ) {
	const rows: Array< [ string, string ] > = [
		[
			__( 'Industry', 'cliezoo' ),
			String( record.industry_label ?? record.industry ?? '' ),
		],
		[
			__( 'Lifecycle stage', 'cliezoo' ),
			String( record.stage_label ?? record.stage ?? '' ),
		],
		[
			__( 'Territory', 'cliezoo' ),
			String( record.territory_label ?? record.territory ?? '' ),
		],
		[
			__( 'Account owner', 'cliezoo' ),
			String( ( record.owner as { name?: string } | null )?.name ?? '' ),
		],
		[
			__( 'Head count', 'cliezoo' ),
			record.head_count
				? formatNumber( Number( record.head_count ) )
				: '',
		],
		[
			__( 'VAT or tax number', 'cliezoo' ),
			String( record.tax_number ?? '' ),
		],
		[
			__( 'Payment terms', 'cliezoo' ),
			record.payment_terms
				? sprintf(
						/* translators: %d: number of days. */
						__( '%d days', 'cliezoo' ),
						Number( record.payment_terms )
					)
				: '',
		],
		[
			__( 'Default currency', 'cliezoo' ),
			String( record.currency ?? '' ),
		],
		[ __( 'Time zone', 'cliezoo' ), String( record.timezone ?? '' ) ],
		[
			__( 'Added', 'cliezoo' ),
			record.created_at
				? [
						formatFullDate( String( record.created_at ) ),
						( record.created_by as { label?: string } | null )
							?.label,
					]
						.filter( Boolean )
						.join( ' · ' )
				: '',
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
			{ !! record.description && (
				<section className="rounded-lg border border-line bg-raised p-5">
					<h2 className="text-sm font-semibold text-fg">
						{ __( 'About', 'cliezoo' ) }
					</h2>
					<p className="mt-2 whitespace-pre-line text-sm text-muted">
						{ String( record.description ) }
					</p>
				</section>
			) }
			<GroupMembers
				client={ record as { uid: string; parent?: unknown } }
				canWrite={ can.write( getBoot().user ) }
			/>
		</div>
	);
}

/**
 * Choosing the client this one is merged into.
 * @param root0
 * @param root0.isOpen
 * @param root0.onOpenChange
 * @param root0.client
 * @param root0.onMerged
 */
function MergeDialog( {
	isOpen,
	onOpenChange,
	client,
	onMerged,
}: {
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	client?: Client;
	onMerged: ( into: string ) => void;
} ) {
	const queries = useQueryClient();
	const [ into, setInto ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const merge = async () => {
		if ( '' === into || ! client || busy ) {
			return;
		}
		setBusy( true );
		try {
			await api.post( `/clients/${ client.uid }/merge`, { into } );
			await queries.invalidateQueries( { queryKey: [ 'clients' ] } );
			toast.success( __( 'Merged.', 'cliezoo' ) );
			onOpenChange( false );
			onMerged( into );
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
			role="alertdialog"
			title={ __( 'Merge this client into another', 'cliezoo' ) }
			description={
				client
					? sprintf(
							/* translators: %s: client name. */
							__(
								'Everything attached to %s moves to the client you choose. It is then put in the trash, so this can be undone.',
								'cliezoo'
							),
							client.name
						)
					: undefined
			}
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="danger"
						isPending={ busy }
						isDisabled={ '' === into || into === client?.uid }
						onPress={ merge }
					>
						{ __( 'Merge', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			{ /*
			 * The searchable reference picker, not a plain list of the
			 * first hundred: past a hundred clients the one somebody
			 * means was simply absent, with nothing saying why.
			 */ }
			<FieldInput
				field={ {
					key: 'into',
					label: __( 'Keep this client', 'cliezoo' ),
					type: 'ref',
					ref: 'clients',
				} }
				value={ into }
				onChange={ ( value ) =>
					setInto( value ? String( value ) : '' )
				}
				error={
					into && into === client?.uid
						? __(
								'That is this client. Choose the one it should join.',
								'cliezoo'
							)
						: undefined
				}
			/>
		</Dialog>
	);
}
