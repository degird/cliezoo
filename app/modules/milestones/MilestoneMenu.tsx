/**
 * The milestone "…" menu, and the two dialogs behind it.
 *
 * What a milestone is — its name, dates, owner, colour, the project it
 * belongs to — is the record, so it is edited by the same form every
 * record uses. Which other projects it reaches across is its own question,
 * because it is the one thing about a milestone that is not a field.
 */
import { Suspense, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { useNavigate } from '@tanstack/react-router';
import {
	Archive,
	Copy,
	Link2,
	MoreHorizontal,
	Pencil,
	Receipt,
	Share2,
	Trash2,
} from 'lucide-react';
import {
	api,
	can,
	getBoot,
	useModule,
	useQuery,
	type ApiError,
} from '@cliezoo/data';
import {
	Button,
	Checkbox,
	ConfirmDialog,
	Dialog,
	ErrorState,
	Menu,
	MenuItem,
	MenuTrigger,
	Skeleton,
	toast,
} from '@cliezoo/ui';
import { copyText } from '../../packages/app/copy';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { RecordIconPicker } from '../../packages/app/RecordIcon';
import { Slot } from '../../packages/app/slot';
import { ShareDialog } from '../../packages/app';

export function MilestoneMenu( {
	uid,
	milestone,
	projects,
	onChanged,
}: {
	uid: string;
	milestone: Record< string, unknown >;
	/** The projects it reaches across, its own first. */
	projects: Array< { uid: string; label: string } >;
	onChanged: () => void;
} ) {
	const navigate = useNavigate();
	const [ open, setOpen ] = useState( '' );
	const name = String( milestone.name ?? '' );
	// Billing for it is offered where invoices are on and may be seen.
	const bills =
		useModule( 'invoices' ) &&
		can.see( getBoot().user, 'invoices' ) &&
		can.write( getBoot().user );

	const run = async ( work: Promise< unknown >, said: string ) => {
		try {
			await work;
			toast.success( said );
			onChanged();
			return true;
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
			return false;
		}
	};

	return (
		<>
			<MenuTrigger>
				<Button
					size="sm"
					variant="ghost"
					aria-label={ __(
						'More actions for this milestone',
						'cliezoo'
					) }
				>
					<MoreHorizontal size={ 16 } aria-hidden="true" />
				</Button>
				<Menu
					// Somebody who may only read it is not offered what the
					// server would refuse them.
					disabledKeys={
						can.write( getBoot().user )
							? []
							: [
									'edit',
									'projects',
									'duplicate',
									'archive',
									'trash',
								]
					}
					onAction={ ( key ) => {
						const action = String( key );
						if ( 'link' === action ) {
							copyText( window.location.href );
							return;
						}
						if ( 'duplicate' === action ) {
							// Opened, not just made: the milestone page shows
							// nothing but this milestone, so a copy made
							// somewhere off-screen looks like nothing happened.
							api.post< { uid: string } >(
								`/milestones/${ uid }/duplicate`
							)
								.then( ( made ) => {
									toast.success( __( 'Copied.', 'cliezoo' ) );
									onChanged();
									navigate( {
										to: '/milestones/$uid',
										params: { uid: made.data.uid },
									} );
								} )
								.catch( ( error: unknown ) =>
									toast.error( ( error as ApiError ).message )
								);
							return;
						}
						if ( 'invoice' === action ) {
							// A draft for the studio to price, opened at once.
							api.post< { uid: string } >(
								`/milestones/${ uid }/invoice`
							)
								.then( ( made ) => {
									toast.success(
										__(
											'A draft invoice is ready to price.',
											'cliezoo'
										)
									);
									navigate( {
										to: '/invoices/$uid',
										params: { uid: made.data.uid },
									} );
								} )
								.catch( ( error: unknown ) =>
									toast.error( ( error as ApiError ).message )
								);
							return;
						}
						if ( 'archive' === action ) {
							run(
								api.post( `/milestones/${ uid }/archive` ),
								__( 'Archived.', 'cliezoo' )
							).then( ( worked ) => {
								if ( worked ) {
									navigate( { to: '/milestones' } );
								}
							} );
							return;
						}
						setOpen( action );
					} }
				>
					<MenuItem
						id="edit"
						icon={ <Pencil size={ 16 } aria-hidden="true" /> }
					>
						{ __( 'Edit the milestone', 'cliezoo' ) }
					</MenuItem>
					<MenuItem id="projects">
						{ __( 'Projects it reaches across', 'cliezoo' ) }
					</MenuItem>
					<MenuItem
						id="duplicate"
						icon={ <Copy size={ 16 } aria-hidden="true" /> }
					>
						{ __( 'Make a copy', 'cliezoo' ) }
					</MenuItem>
					<MenuItem
						id="link"
						icon={ <Link2 size={ 16 } aria-hidden="true" /> }
					>
						{ __( 'Copy link', 'cliezoo' ) }
					</MenuItem>
					<MenuItem
						id="share"
						icon={ <Share2 size={ 16 } aria-hidden="true" /> }
					>
						{ __( 'Share', 'cliezoo' ) }
					</MenuItem>
					{ bills && (
						<MenuItem
							id="invoice"
							icon={ <Receipt size={ 16 } aria-hidden="true" /> }
						>
							{ __( 'Invoice this milestone', 'cliezoo' ) }
						</MenuItem>
					) }
					<MenuItem
						id="archive"
						icon={ <Archive size={ 16 } aria-hidden="true" /> }
					>
						{ __( 'Archive', 'cliezoo' ) }
					</MenuItem>
					<MenuItem
						id="trash"
						icon={ <Trash2 size={ 16 } aria-hidden="true" /> }
					>
						{ __( 'Move to trash', 'cliezoo' ) }
					</MenuItem>
					<Slot name="milestone.menu" />
				</Menu>
			</MenuTrigger>

			<Dialog
				key={ 'edit' === open ? 'open' : 'shut' }
				isOpen={ 'edit' === open }
				onOpenChange={ ( isOpen ) => setOpen( isOpen ? 'edit' : '' ) }
				size="md"
				title={ __( 'Edit the milestone', 'cliezoo' ) }
			>
				<RecordForm
					entity="milestones"
					record={ milestone }
					sections={ [
						{
							fields: [
								'name',
								'project',
								'client',
								'owner',
								'start_date',
								'due_date',
								'color',
							],
						},
						{ wide: true, fields: [ 'description' ] },
					] }
					onSaved={ () => {
						setOpen( '' );
						onChanged();
					} }
					onCancel={ () => setOpen( '' ) }
				>
					<RecordIconPicker
						value={ String( milestone.icon ?? '' ) }
						onChange={ ( chosen ) => {
							api.patch( `/milestones/${ uid }`, {
								icon: chosen,
							} )
								.then( () => onChanged() )
								.catch( ( error: unknown ) =>
									toast.error( ( error as ApiError ).message )
								);
						} }
					/>
				</RecordForm>
			</Dialog>

			<SpanDialog
				key={ 'projects' === open ? 'span-open' : 'span-shut' }
				uid={ uid }
				projects={ projects }
				own={
					( milestone.project as { uid?: string } | undefined )
						?.uid ?? ''
				}
				isOpen={ 'projects' === open }
				onOpenChange={ ( isOpen ) =>
					setOpen( isOpen ? 'projects' : '' )
				}
				onSaved={ onChanged }
			/>

			<ConfirmDialog
				isOpen={ 'trash' === open }
				onOpenChange={ ( isOpen ) => setOpen( isOpen ? 'trash' : '' ) }
				title={ sprintf(
					/* translators: %s: the name of the record being moved. */
					__( 'Move %s to the trash?', 'cliezoo' ),
					name
				) }
				description={ __(
					'The tasks stay where they are and stop being part of it. You can put the milestone back from the trash.',
					'cliezoo'
				) }
				confirmLabel={ __( 'Move it to the trash', 'cliezoo' ) }
				onConfirm={ () =>
					run(
						api.delete( `/milestones/${ uid }` ),
						__( 'Moved to the trash.', 'cliezoo' )
					).then( ( worked ) => {
						if ( worked ) {
							navigate( { to: '/milestones' } );
						}
					} )
				}
			/>

			{ 'share' === open && (
				<Suspense fallback={ null }>
					<ShareDialog
						type="milestones"
						uid={ uid }
						isOpen
						onOpenChange={ () => setOpen( '' ) }
					/>
				</Suspense>
			) }
		</>
	);
}

/**
 * Which other projects a milestone gathers work from.
 *
 * @param root0              Props.
 * @param root0.uid          Milestone uid.
 * @param root0.projects     The ones it reaches now.
 * @param root0.own          The project it belongs to, which is not optional.
 * @param root0.isOpen       Whether the dialog is open.
 * @param root0.onOpenChange Opens and closes it.
 * @param root0.onSaved      Called after saving.
 */
function SpanDialog( {
	uid,
	projects,
	own,
	isOpen,
	onOpenChange,
	onSaved,
}: {
	uid: string;
	projects: Array< { uid: string; label: string } >;
	own: string;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	onSaved: () => void;
} ) {
	const [ picked, setPicked ] = useState< string[] >(
		projects.map( ( one ) => one.uid ).filter( ( one ) => one !== own )
	);
	const [ busy, setBusy ] = useState( false );

	const all = useQuery( {
		queryKey: [ 'projects', 'picker' ],
		enabled: isOpen,
		staleTime: 60_000,
		queryFn: async () =>
			(
				await api.get< Array< { uid: string; name: string } > >(
					'/projects',
					{ sort: 'name', limit: 100, fields: 'uid,name' }
				)
			).data,
	} );

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="sm"
			title={ __( 'Projects it reaches across', 'cliezoo' ) }
			description={ __(
				'A milestone belongs to one project and can gather work from others. Adding a project shows its work to whoever can open this milestone.',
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
						isDisabled={ ! all.isSuccess }
						onPress={ async () => {
							setBusy( true );
							try {
								await api.post(
									`/milestones/${ uid }/projects`,
									{ projects: picked }
								);
								onOpenChange( false );
								onSaved();
								toast.success( __( 'Saved.', 'cliezoo' ) );
							} catch ( error ) {
								toast.error( ( error as ApiError ).message );
							} finally {
								setBusy( false );
							}
						} }
					>
						{ __( 'Save', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			{ all.isPending && <Skeleton className="h-40" /> }
			{ all.isError && (
				<ErrorState
					error={ all.error }
					onRetry={ () => all.refetch() }
				/>
			) }
			{ all.isSuccess && all.data.length < 2 && (
				<p className="text-sm text-muted">
					{ __(
						'There is no other project for it to reach into yet.',
						'cliezoo'
					) }
				</p>
			) }

			<ul className="max-h-72 space-y-1 overflow-y-auto">
				{ ( all.data ?? [] )
					.filter( ( one ) => one.uid !== own )
					.map( ( one ) => (
						<li key={ one.uid }>
							<Checkbox
								isSelected={ picked.includes( one.uid ) }
								onChange={ ( on: boolean ) =>
									setPicked( ( current ) =>
										on
											? [ ...current, one.uid ]
											: current.filter(
													( who ) => who !== one.uid
												)
									)
								}
							>
								{ one.name }
							</Checkbox>
						</li>
					) ) }
			</ul>
		</Dialog>
	);
}
