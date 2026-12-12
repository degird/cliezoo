/**
 * The board "…" menu, and the dialogs behind it.
 *
 * Two separate questions, kept separate. What the board *is* — its name,
 * its colour, the client and project it belongs to — is the record, so it
 * is edited by the same form every record uses, and a field added on the
 * server appears here without being written twice. What the board *does*
 * to new cards — who is on them, who hears about them — is a setting, and
 * has its own small dialog.
 */
import { useId, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { copyText } from '../../packages/app/copy';
import { useNavigate } from '@tanstack/react-router';
import {
	Archive,
	Boxes,
	Copy,
	Link2,
	MoreHorizontal,
	Trash2,
	X,
} from 'lucide-react';
import { api, can, getBoot, useQuery, type ApiError } from '@cliezoo/data';
import {
	Button,
	Checkbox,
	Dialog,
	Menu,
	MenuItem,
	MenuTrigger,
	SearchField,
	RowHint,
	Select,
	toast,
} from '@cliezoo/ui';
import { RecordForm } from '../../packages/app/form/RecordForm';
import { Slot } from '../../packages/app/slot';
import { uploadTo } from '../../packages/app/record/upload';
import { DeleteWithChildren } from '../../packages/app/record/DeleteWithChildren';

/**
 * The picture in what was pasted, if there is one.
 *
 * @param data What the clipboard handed over.
 */
export function pastedPicture( data: DataTransfer | null ): File | null {
	for ( const item of Array.from( data?.items ?? [] ) ) {
		if ( 'file' === item.kind && item.type.startsWith( 'image/' ) ) {
			return item.getAsFile();
		}
	}
	return null;
}

interface Settings {
	members?: string[];
	notify?: boolean;
	/** Whether its people go on every new card as watchers. */
	members_join?: boolean;
	default_assignee?: string;
	/** The priority a new card starts with. */
	default_priority?: string;
	/** Whether a new card is shown to the client. */
	client_visible?: boolean;
	width?: string;
	list_width?: string;
}

export function BoardMenu( {
	uid,
	board,
	onChanged,
	onArchive,
}: {
	uid: string;
	board: Record< string, unknown >;
	onChanged: () => void;
	/** Shows what was archived off this board. */
	onArchive: () => void;
} ) {
	const name = String( board.name ?? '' );
	const settings = ( board.settings ?? {} ) as Settings;
	const navigate = useNavigate();
	const [ open, setOpen ] = useState( '' );
	// Templates are the workspace's, kept by whoever may look after them:
	// offered to everybody, the server refused most of them.
	const user = getBoot().user;
	const templates =
		!! user && ( user.admin || can.toggle( user, 'templates_manage' ) );

	// Says whether the work actually happened: leaving the board behind
	// after a refused archive tells somebody it is archived when it is not.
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
						'More actions for this board',
						'cliezoo'
					) }
				>
					<MoreHorizontal size={ 16 } aria-hidden="true" />
				</Button>
				<Menu
					onAction={ ( key ) => {
						const action = String( key );
						if (
							'settings' === action ||
							'rename' === action ||
							'duplicate' === action
						) {
							setOpen( action );
							return;
						}
						// Where each lives: the icon and where the board is
						// kept are in its details; calendar sync and tasks by
						// email in its settings (C-0320).
						if ( 'icon' === action || 'move' === action ) {
							setOpen( 'rename' );
							return;
						}
						if ( 'calendar' === action || 'email' === action ) {
							setOpen( 'settings' );
							return;
						}
						if ( 'link' === action ) {
							copyText( window.location.href );
							return;
						}
						if ( 'duplicate' === action ) {
							setOpen( 'duplicate' );
							return;
						}
						if ( 'template' === action ) {
							run(
								api.post( `/boards/${ uid }/list-template` ),
								__( 'Saved as a list template.', 'cliezoo' )
							);
							return;
						}
						if ( 'archive-view' === action ) {
							onArchive();
							return;
						}
						if ( 'archive' === action ) {
							run(
								api.post( `/boards/${ uid }/archive` ),
								__( 'Archived.', 'cliezoo' )
							).then( ( worked ) => {
								if ( worked ) {
									navigate( { to: '/boards' } );
								}
							} );
							return;
						}
						if ( 'trash' === action ) {
							setOpen( 'trash' );
						}
					} }
				>
					<MenuItem id="rename">
						{ __( 'Edit the board', 'cliezoo' ) }
					</MenuItem>
					<MenuItem id="settings">
						{ __( 'Board settings', 'cliezoo' ) }
					</MenuItem>
					<MenuItem id="icon">
						{ __( 'Change the icon', 'cliezoo' ) }
					</MenuItem>
					<MenuItem id="move">
						{ __( 'Move to another folder or project', 'cliezoo' ) }
					</MenuItem>
					<MenuItem id="calendar">
						{ __( 'Sync with a calendar', 'cliezoo' ) }
					</MenuItem>
					<MenuItem id="email">
						{ __( 'Create tasks by email', 'cliezoo' ) }
					</MenuItem>
					<MenuItem id="link" icon={ <Link2 size={ 16 } /> }>
						{ __( 'Copy link', 'cliezoo' ) }
					</MenuItem>
					<MenuItem id="duplicate" icon={ <Copy size={ 16 } /> }>
						{ __( 'Make a copy', 'cliezoo' ) }
					</MenuItem>
					{ templates && (
						<MenuItem id="template">
							{ __(
								'Save these lists as a template',
								'cliezoo'
							) }
						</MenuItem>
					) }
					<MenuItem id="archive-view" icon={ <Boxes size={ 16 } /> }>
						{ __( 'What has been archived', 'cliezoo' ) }
					</MenuItem>
					<MenuItem id="archive" icon={ <Archive size={ 16 } /> }>
						{ __( 'Archive', 'cliezoo' ) }
					</MenuItem>
					<MenuItem id="trash" icon={ <Trash2 size={ 16 } /> }>
						{ __( 'Move to trash', 'cliezoo' ) }
					</MenuItem>
				</Menu>
			</MenuTrigger>

			{ /* Its tasks go with it or to another board (E-0189). */ }
			{ 'trash' === open && (
				<DeleteWithChildren
					type="boards"
					uid={ uid }
					name={ name }
					onClose={ () => setOpen( '' ) }
					onDeleted={ () => {
						setOpen( '' );
						navigate( { to: '/boards' } );
					} }
				/>
			) }

			<EditDialog
				board={ board }
				isOpen={ 'rename' === open }
				onOpenChange={ ( isOpen ) => setOpen( isOpen ? 'rename' : '' ) }
				onSaved={ onChanged }
			/>

			<DuplicateDialog
				key={
					'duplicate' === open ? 'duplicate-open' : 'duplicate-shut'
				}
				uid={ uid }
				name={ name }
				isOpen={ 'duplicate' === open }
				onOpenChange={ ( isOpen ) =>
					setOpen( isOpen ? 'duplicate' : '' )
				}
				onDone={ onChanged }
			/>

			<SettingsDialog
				key={ 'settings' === open ? 'settings-open' : 'settings-shut' }
				uid={ uid }
				settings={ settings }
				isOpen={ 'settings' === open }
				onOpenChange={ ( isOpen ) =>
					setOpen( isOpen ? 'settings' : '' )
				}
				onSaved={ onChanged }
			/>
		</>
	);
}

/**
 * Copying a board, which is two different things one menu apart unless
 * somebody is asked: the columns, or the columns and everything in them.
 *
 * @param root0              Props.
 * @param root0.uid          Board uid.
 * @param root0.name         Its name.
 * @param root0.isOpen       Whether the dialog is open.
 * @param root0.onOpenChange Opens and closes it.
 * @param root0.onDone       Called after copying.
 */
function DuplicateDialog( {
	uid,
	name,
	isOpen,
	onOpenChange,
	onDone,
}: {
	uid: string;
	name: string;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	onDone: () => void;
} ) {
	const [ withTasks, setWithTasks ] = useState( true );
	const [ busy, setBusy ] = useState( false );

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="sm"
			title={ __( 'Copy this board', 'cliezoo' ) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						onPress={ async () => {
							setBusy( true );
							try {
								const made = (
									await api.post< {
										tasks: number;
										partial?: boolean;
									} >( `/boards/${ uid }/duplicate`, {
										name: sprintf(
											/* translators: %s: the board's name. */
											__( '%s (copy)', 'cliezoo' ),
											name
										),
										tasks: withTasks,
									} )
								).data;
								onOpenChange( false );
								onDone();
								toast.success(
									made.partial
										? sprintf(
												/* translators: %d: how many cards were copied. */
												__(
													'Copied, with the first %d cards. The rest were left behind.',
													'cliezoo'
												),
												made.tasks
											)
										: __( 'Board copied.', 'cliezoo' )
								);
							} catch ( error ) {
								toast.error( ( error as ApiError ).message );
							} finally {
								setBusy( false );
							}
						} }
					>
						{ __( 'Copy it', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<Checkbox
				isSelected={ withTasks }
				onChange={ ( on: boolean ) => setWithTasks( on ) }
			>
				{ __( 'Bring the cards too', 'cliezoo' ) }
			</Checkbox>
		</Dialog>
	);
}

/**
 * What a board is: its name, how it looks, and what it belongs to.
 *
 * @param root0              Props.
 * @param root0.board        The board as it is now.
 * @param root0.isOpen       Whether the dialog is open.
 * @param root0.onOpenChange Opens and closes it.
 * @param root0.onSaved      Called after saving.
 */
function EditDialog( {
	board,
	isOpen,
	onOpenChange,
	onSaved,
}: {
	board: Record< string, unknown >;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	onSaved: () => void;
} ) {
	// A background picked somewhere else (Pro's photo search), put into
	// the form for the person to save.
	const [ fill, setFill ] = useState< Record< string, unknown > | null >(
		null
	);
	// A picture pasted from the clipboard becomes the background
	// (C-0313, A-0202): uploaded onto the board, then put in the form.
	const [ pasting, setPasting ] = useState( false );
	const paste = async ( event: React.ClipboardEvent ) => {
		const picture = pastedPicture( event.clipboardData );
		if ( ! picture ) {
			return;
		}
		event.preventDefault();
		setPasting( true );
		try {
			const named =
				picture.name && 'image.png' !== picture.name
					? picture
					: new File( [ picture ], `pasted-${ Date.now() }.png`, {
							type: picture.type,
						} );
			const made = await uploadTo( 'boards', String( board.uid ), named );
			setFill( { cover_file: made.uid } );
			toast.success( __( 'Pasted. Save to keep it.', 'cliezoo' ) );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setPasting( false );
		}
	};
	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="md"
			title={ __( 'Edit the board', 'cliezoo' ) }
		>
			<RecordForm
				entity="boards"
				record={ board }
				fill={ fill }
				watch={ () => (
					<div className="flex flex-wrap gap-2">
						<div
							role="button"
							tabIndex={ 0 }
							aria-busy={ pasting }
							aria-label={ __(
								'Paste a picture here for the background',
								'cliezoo'
							) }
							onPaste={ paste }
							className="rounded-md border border-dashed border-line px-3 py-1.5 text-xs text-muted focus:outline-2 focus:outline-focus"
						>
							{ pasting
								? __( 'Adding the picture…', 'cliezoo' )
								: __(
										'Click here and paste a picture for the background',
										'cliezoo'
									) }
						</div>
						<Slot
							name="board.background-menu"
							variant="chip"
							props={ {
								board: board.uid,
								pick: ( background: string ) =>
									setFill( { background } ),
							} }
						/>
					</div>
				) }
				sections={ [
					{ fields: [ 'name', 'client', 'project', 'folder' ] },
					{
						title: __( 'How it looks', 'cliezoo' ),
						description: __(
							'The colour and icon follow the board into the sidebar and the search results.',
							'cliezoo'
						),
						fields: [ 'color', 'icon', 'background', 'cover_file' ],
					},
					{ wide: true, fields: [ 'description' ] },
				] }
				onSaved={ () => {
					onOpenChange( false );
					onSaved();
				} }
				onCancel={ () => onOpenChange( false ) }
			/>
		</Dialog>
	);
}

/**
 * Who is on this board, and whether they hear about new cards.
 *
 * @param root0              Props.
 * @param root0.uid          Board uid.
 * @param root0.settings     What it is set to now.
 * @param root0.isOpen       Whether the dialog is open.
 * @param root0.onOpenChange Opens and closes it.
 * @param root0.onSaved      Called after saving.
 */
export function SettingsDialog( {
	uid,
	settings,
	isOpen,
	onOpenChange,
	onSaved,
}: {
	uid: string;
	settings: Settings;
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	onSaved: () => void;
} ) {
	const [ people, setPeople ] = useState< string[] >(
		settings.members ?? []
	);
	const [ adding, setAdding ] = useState( '' );
	const [ notify, setNotify ] = useState( !! settings.notify );
	const [ join, setJoin ] = useState( !! settings.members_join );
	const [ assignee, setAssignee ] = useState(
		settings.default_assignee ?? ''
	);
	const [ priority, setPriority ] = useState(
		'normal' === settings.default_priority
			? ''
			: ( settings.default_priority ?? '' )
	);
	const [ visible, setVisible ] = useState(
		undefined === settings.client_visible
			? ''
			: String( !! settings.client_visible )
	);
	const [ width, setWidth ] = useState( settings.width ?? 'full' );
	const [ listWidth, setListWidth ] = useState( settings.list_width ?? 'md' );
	const [ busy, setBusy ] = useState( false );

	const members = useQuery( {
		queryKey: [ 'members', 'list', { picker: true } ],
		enabled: isOpen,
		staleTime: 60_000,
		queryFn: async () =>
			(
				await api.get< Array< { uid: string; name: string } > >(
					'/members',
					{ limit: 200, fields: 'uid,name' }
				)
			).data,
	} );
	// Past the first two hundred, somebody is found by name rather than
	// missing from the list (TaskPeople does the same); whoever is added
	// from a search keeps their name here.
	const [ find, setFind ] = useState( '' );
	const term = find.trim();
	const found = useQuery( {
		queryKey: [ 'members', 'list', { picker: true, q: term } ],
		enabled: isOpen && '' !== term,
		staleTime: 60_000,
		queryFn: async () =>
			(
				await api.get< Array< { uid: string; name: string } > >(
					'/members',
					{ limit: 200, fields: 'uid,name', q: term }
				)
			).data,
	} );
	const [ named, setNamed ] = useState< Record< string, string > >( {} );
	const choices = ( '' === term ? members.data : found.data ) ?? [];
	const addHintId = useId();
	const addHint =
		'' === find && ( members.data ?? [] ).length >= 200
			? __( 'The first 200 people, by name.', 'cliezoo' )
			: undefined;

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="sm"
			title={ __( 'Board settings', 'cliezoo' ) }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						onPress={ async () => {
							setBusy( true );
							try {
								await api.patch( `/boards/${ uid }`, {
									settings: {
										...settings,
										members: people,
										notify,
										members_join: join,
										default_assignee: assignee,
										default_priority: priority,
										width,
										list_width: listWidth,
										...( '' === visible
											? { client_visible: undefined }
											: {
													client_visible:
														'true' === visible,
												} ),
									},
								} );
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
			<div className="space-y-3">
				<div className="space-y-2">
					<p className="text-sm font-medium text-fg">
						{ __( 'The people on this board', 'cliezoo' ) }
					</p>
					<p className="text-sm text-muted">
						{ __(
							'Who to tell about new cards. It does not decide who can see the board — that is what sharing does.',
							'cliezoo'
						) }
					</p>
					<ul className="flex flex-wrap gap-2">
						{ people.map( ( one ) => {
							const name =
								( members.data ?? [] ).find(
									( who ) => who.uid === one
								)?.name ??
								named[ one ] ??
								one;
							return (
								<li
									key={ one }
									className="flex items-center gap-1.5 rounded-full border border-line py-1 pe-1 ps-2 text-sm text-fg"
								>
									{ name }
									<Button
										size="sm"
										variant="ghost"
										// Eight of these said the same thing;
										// the name is the only part that told
										// them apart, and it was not in here.
										aria-label={ sprintf(
											/* translators: %s: a person's name. */
											__(
												'Take %s off the board',
												'cliezoo'
											),
											name
										) }
										onPress={ () =>
											setPeople(
												people.filter(
													( who ) => who !== one
												)
											)
										}
									>
										<X size={ 13 } aria-hidden="true" />
									</Button>
								</li>
							);
						} ) }
					</ul>
					<div className="flex flex-wrap items-end gap-2">
						{ ( ( members.data ?? [] ).length >= 200 ||
							'' !== find ) && (
							<SearchField
								label={ __( 'Find somebody', 'cliezoo' ) }
								className="min-w-48"
								value={ find }
								onChange={ setFind }
							/>
						) }
						<Select
							label={ __( 'Add somebody', 'cliezoo' ) }
							className="min-w-48"
							aria-describedby={ addHint ? addHintId : undefined }
							items={ choices
								.filter(
									( one ) => ! people.includes( one.uid )
								)
								.map( ( one ) => ( {
									id: one.uid,
									label: one.name,
								} ) ) }
							selectedKey={ adding }
							onSelectionChange={ ( key ) =>
								setAdding( String( key ) )
							}
						/>
						<Button
							size="sm"
							isDisabled={ ! adding }
							onPress={ () => {
								const one = choices.find(
									( who ) => who.uid === adding
								);
								if ( one ) {
									setNamed( {
										...named,
										[ one.uid ]: one.name,
									} );
								}
								setPeople( [ ...people, adding ] );
								setAdding( '' );
							} }
						>
							{ __( 'Add', 'cliezoo' ) }
						</Button>
					</div>
					<RowHint id={ addHintId }>{ addHint }</RowHint>
				</div>

				<Checkbox
					isSelected={ notify }
					onChange={ ( on: boolean ) => setNotify( on ) }
				>
					{ __(
						'Tell them when a card is added to this board',
						'cliezoo'
					) }
				</Checkbox>
				{ /* C-0316: on every new card, not only told about it. */ }
				<Checkbox
					isSelected={ join }
					onChange={ ( on: boolean ) => setJoin( on ) }
				>
					{ __(
						'Put them on every new card, to follow it',
						'cliezoo'
					) }
				</Checkbox>
				<Select
					label={ __( 'New cards go to', 'cliezoo' ) }
					description={ __(
						'Optional. A card made here starts with this person on it.',
						'cliezoo'
					) }
					items={ [
						{ id: '', label: __( 'Nobody', 'cliezoo' ) },
						...( members.data ?? [] ).map( ( one ) => ( {
							id: one.uid,
							label: one.name,
						} ) ),
					] }
					selectedKey={ assignee }
					onSelectionChange={ ( key ) =>
						setAssignee( String( key ) )
					}
				/>
				<Select
					label={ __( 'New cards start as', 'cliezoo' ) }
					items={ [
						{ id: '', label: __( 'Normal priority', 'cliezoo' ) },
						{ id: 'urgent', label: __( 'Urgent', 'cliezoo' ) },
						{ id: 'high', label: __( 'High', 'cliezoo' ) },
						{ id: 'low', label: __( 'Low', 'cliezoo' ) },
					] }
					selectedKey={ priority }
					onSelectionChange={ ( key ) =>
						setPriority( String( key ) )
					}
				/>
				<Select
					label={ __( 'Does the client see new cards?', 'cliezoo' ) }
					description={ __(
						'Only on a board the client can see. Each card can still be changed.',
						'cliezoo'
					) }
					items={ [
						{
							id: '',
							label: __( 'As the workspace decides', 'cliezoo' ),
						},
						{ id: 'true', label: __( 'Yes', 'cliezoo' ) },
						{ id: 'false', label: __( 'No', 'cliezoo' ) },
					] }
					selectedKey={ visible }
					onSelectionChange={ ( key ) => setVisible( String( key ) ) }
				/>
				<Select
					label={ __( 'Board width', 'cliezoo' ) }
					items={ [
						{
							id: 'full',
							label: __( 'The whole page', 'cliezoo' ),
						},
						{ id: 'wide', label: __( 'Wide', 'cliezoo' ) },
						{ id: 'narrow', label: __( 'Narrow', 'cliezoo' ) },
					] }
					selectedKey={ width }
					onSelectionChange={ ( key ) => setWidth( String( key ) ) }
				/>
				<Select
					label={ __( 'List width', 'cliezoo' ) }
					items={ [
						{ id: 'sm', label: __( 'Narrow', 'cliezoo' ) },
						{ id: 'md', label: __( 'Normal', 'cliezoo' ) },
						{ id: 'lg', label: __( 'Wide', 'cliezoo' ) },
					] }
					selectedKey={ listWidth }
					onSelectionChange={ ( key ) =>
						setListWidth( String( key ) )
					}
				/>
				<Slot name="board.settings" props={ { board: uid } } />
			</div>
		</Dialog>
	);
}
