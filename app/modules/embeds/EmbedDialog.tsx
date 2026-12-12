/**
 * Adding an embed, or changing one.
 *
 * The address is checked as it is typed: the share link turned into the
 * one a frame can show, the provider named, and a clear warning when the
 * site refuses to be framed or does not answer — before anything is saved.
 */
import { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { CircleCheck, TriangleAlert } from 'lucide-react';
import { api, useQueryClient, type ApiError } from '@cliezoo/data';
import {
	Button,
	Dialog,
	Select,
	Spinner,
	Switch,
	TextField,
	toast,
} from '@cliezoo/ui';
import { useUnsavedGuard } from '../../packages/app/form/unsaved';
import { Slot } from '../../packages/app/slot';
import { aspects, checkable, heights, useCheck, type EmbedFile } from './bits';

export interface EmbedPlace {
	folder?: string;
	client?: string;
	project?: string;
}

export function EmbedDialog( {
	isOpen,
	onOpenChange,
	place = {},
	editing,
	onSaved,
	startAsTab = false,
}: {
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	/** Where a new one goes. */
	place?: EmbedPlace;
	/** The embed being changed, if any. */
	editing?: EmbedFile | null;
	onSaved?: ( file: EmbedFile ) => void;
	/** A new one starts as a tab (it is being added from the tab). */
	startAsTab?: boolean;
} ) {
	const queries = useQueryClient();
	const [ url, setUrl ] = useState( editing?.url ?? '' );
	const [ typed, setTyped ] = useState( url );
	const [ name, setName ] = useState( editing?.name ?? '' );
	const [ description, setDescription ] = useState(
		editing?.description ?? ''
	);
	const [ height, setHeight ] = useState(
		String( editing?.embed_height ?? 0 )
	);
	const [ aspect, setAspect ] = useState( editing?.embed_aspect || 'none' );
	const [ shaped, setShaped ] = useState( !! editing );
	const [ again, setAgain ] = useState( false );
	const [ newWindow, setNewWindow ] = useState( !! editing?.open_new_window );
	const [ tab, setTab ] = useState(
		editing ? !! editing.show_as_tab : startAsTab
	);
	const [ portal, setPortal ] = useState( !! editing?.portal_widget );
	const [ busy, setBusy ] = useState( false );

	// Checked when typing pauses.
	useEffect( () => {
		const timer = window.setTimeout( () => setUrl( typed ), 500 );
		return () => window.clearTimeout( timer );
	}, [ typed ] );
	const check = useCheck( url );
	const found = check.data;
	// A video keeps 16:9 unless somebody chose otherwise.
	useEffect( () => {
		if ( ! shaped && found?.aspect ) {
			setAspect( found.aspect );
		}
	}, [ found, shaped ] );
	const settled = typed.trim() === url.trim();
	// The check is about the address. Somebody who opened the settings to
	// fix a typo in the name must not be held hostage by a third-party
	// site that happens to be down at the time.
	const sameAddress =
		!! editing && url.trim() === ( editing.url ?? '' ).trim();
	const onRecord = editing
		? !! ( editing.client || editing.project )
		: !! ( place.client || place.project );
	const blocked = !! found?.blocked;
	const heightItems = heights();
	if ( ! heightItems.some( ( one ) => one.id === height ) ) {
		heightItems.push( {
			id: height,
			label: sprintf(
				/* translators: %s: a height in pixels. */
				__( '%s px', 'cliezoo' ),
				height
			),
		} );
	}

	// Everything on this form is typed or chosen here and kept nowhere
	// else until it is saved, so a stray Escape is the whole thing gone.
	const touched =
		typed.trim() !== ( editing?.url ?? '' ) ||
		name.trim() !== ( editing?.name ?? '' ) ||
		description.trim() !== ( editing?.description ?? '' ) ||
		height !== String( editing?.embed_height ?? 0 ) ||
		aspect !== ( editing?.embed_aspect || 'none' ) ||
		newWindow !== !! editing?.open_new_window ||
		tab !== ( editing ? !! editing.show_as_tab : startAsTab ) ||
		portal !== !! editing?.portal_widget;
	const { dismiss, guard } = useUnsavedGuard( touched, () =>
		onOpenChange( false )
	);

	const save = async () => {
		setBusy( true );
		try {
			const common = {
				name: name.trim(),
				description: description.trim(),
			};
			const saved = editing
				? (
						await api.patch< EmbedFile >(
							`/files/${ editing.uid }`,
							{
								...common,
								url: typed.trim(),
								embed_height: Number( height ) || null,
								embed_aspect: 'none' === aspect ? '' : aspect,
								open_new_window: newWindow,
								show_as_tab: tab,
								portal_widget: portal,
							}
						)
					).data
				: (
						await api.post< EmbedFile >( '/embeds', {
							...place,
							...common,
							url: typed.trim(),
							height: Number( height ) || 0,
							aspect: 'none' === aspect ? '' : aspect,
							new_window: newWindow,
							tab,
							portal,
						} )
					).data;
			await queries.invalidateQueries( { queryKey: [ 'files' ] } );
			await queries.invalidateQueries( { queryKey: [ 'embeds' ] } );
			toast.success(
				editing ? __( 'Saved.', 'cliezoo' ) : __( 'Added.', 'cliezoo' )
			);
			onSaved?.( saved );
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
			onOpenChange={ dismiss }
			title={
				editing
					? __( 'Embed settings', 'cliezoo' )
					: __( 'Add an embed', 'cliezoo' )
			}
			description={ __(
				'Paste a share link from Google Docs, Sheets, Slides, Forms or Calendar, Figma, Loom, YouTube, Vimeo, Miro, Airtable, Notion, Calendly, Canva or Looker Studio — or any page that allows it.',
				'cliezoo'
			) }
			footer={ () => (
				<>
					<Button variant="ghost" onPress={ () => dismiss( false ) }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isPending={ busy }
						isDisabled={
							sameAddress
								? false
								: ! found || check.isFetching || ! settled
						}
						onPress={ () => save() }
					>
						{ editing
							? __( 'Save', 'cliezoo' )
							: __( 'Add', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="space-y-4">
				<TextField
					label={ __( 'Address', 'cliezoo' ) }
					value={ typed }
					onChange={ setTyped }
					placeholder="https://"
					type="url"
					errorMessage={
						( check.isError &&
							( check.error as ApiError ).message ) ||
						( typed.trim() && ! checkable( typed )
							? __(
									'Use a web address that starts with https://.',
									'cliezoo'
								)
							: undefined )
					}
				/>
				<div aria-live="polite" className="min-h-5 text-sm">
					{ check.isFetching && (
						<span className="flex items-center gap-2 text-muted">
							<Spinner />
							{ __( 'Checking the address…', 'cliezoo' ) }
						</span>
					) }
					{ ! check.isFetching && found && ! found.reason && (
						<span className="flex items-center gap-1.5 text-success">
							<CircleCheck size={ 15 } aria-hidden="true" />
							{ found.label
								? sprintf(
										/* translators: %s: a provider, e.g. "Google Sheets". */
										__(
											'%s — it can be shown here.',
											'cliezoo'
										),
										found.label
									)
								: __( 'It can be shown here.', 'cliezoo' ) }
						</span>
					) }
					{ ! check.isFetching && found && !! found.reason && (
						<span className="flex items-start gap-1.5 text-warning">
							<TriangleAlert
								size={ 15 }
								className="mt-0.5 shrink-0"
								aria-hidden="true"
							/>
							{ found.reason }
						</span>
					) }
				</div>
				{ /* An add-on's suggestion, filled in here to check. */ }
				{ found && settled && (
					<Slot
						name="embeds.dialog"
						badge={ false }
						props={ {
							url: url.trim(),
							apply: ( made: {
								name?: string;
								description?: string;
								height?: number;
								aspect?: string;
								newWindow?: boolean;
							} ) => {
								if ( made.name ) {
									setName( made.name );
								}
								if ( made.description ) {
									setDescription( made.description );
								}
								if ( undefined !== made.aspect ) {
									setAspect( made.aspect || 'none' );
									setShaped( true );
								}
								if ( undefined !== made.height ) {
									setHeight( String( made.height ) );
								}
								if ( undefined !== made.newWindow ) {
									setNewWindow( made.newWindow );
								}
							},
						} }
					/>
				) }
				<TextField
					label={ __( 'Name', 'cliezoo' ) }
					value={ name }
					onChange={ setName }
					placeholder={ found?.preview.title ?? found?.label ?? '' }
				/>
				<TextField
					label={ __( 'Description', 'cliezoo' ) }
					description={ __(
						'Shown with it in the folder.',
						'cliezoo'
					) }
					value={ description }
					onChange={ setDescription }
					multiline
					rows={ 2 }
				/>
				<div className="grid gap-3 sm:grid-cols-2">
					<Select
						label={ __( 'Proportions', 'cliezoo' ) }
						items={ aspects() }
						selectedKey={ aspect }
						onSelectionChange={ ( key ) => {
							setShaped( true );
							setAspect( String( key ) );
						} }
					/>
					<Select
						label={ __( 'Height', 'cliezoo' ) }
						items={ heightItems }
						selectedKey={ height }
						onSelectionChange={ ( key ) =>
							setHeight( String( key ) )
						}
						isDisabled={ 'none' !== aspect }
					/>
				</div>
				{ !! editing && (
					<Button
						size="sm"
						variant="ghost"
						isPending={ again }
						onPress={ async () => {
							setAgain( true );
							try {
								const fresh = (
									await api.post< EmbedFile >(
										`/embeds/${ editing.uid }/check`
									)
								).data;
								await queries.invalidateQueries( {
									queryKey: [ 'files' ],
								} );
								await queries.invalidateQueries( {
									queryKey: [ 'embeds' ],
								} );
								setNewWindow( !! fresh.open_new_window );
								// A reason is only ever set when something is
								// wrong, so a green tick beside it read as a
								// success message about a failure.
								if ( fresh.url_check?.reason ) {
									toast.warning( fresh.url_check.reason );
								} else {
									toast.success(
										__(
											'Checked: it can be shown here.',
											'cliezoo'
										)
									);
								}
							} catch ( error ) {
								toast.error( ( error as ApiError ).message );
							} finally {
								setAgain( false );
							}
						} }
					>
						{ __( 'Check the site again', 'cliezoo' ) }
					</Button>
				) }
				<Switch
					isSelected={ newWindow || blocked }
					isDisabled={ blocked }
					onChange={ setNewWindow }
				>
					{ __( 'Open in a new window instead', 'cliezoo' ) }
				</Switch>
				{ onRecord && (
					<>
						<Switch isSelected={ tab } onChange={ setTab }>
							{ __(
								'Show it as a tab on the client or project',
								'cliezoo'
							) }
						</Switch>
						<Switch isSelected={ portal } onChange={ setPortal }>
							{ __(
								"Show it on the client's portal home",
								'cliezoo'
							) }
						</Switch>
					</>
				) }
				{ /* An overlay of its own, so where it sits in the tree
					     is only about which dialog it belongs to. */ }
				{ guard }
			</div>
		</Dialog>
	);
}
