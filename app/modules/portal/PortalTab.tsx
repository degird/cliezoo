/**
 * The portal editor: what this client sees when they sign in.
 */
import { useRef, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Save } from 'lucide-react';
import { api, useQuery, useQueryClient, type ApiError } from '@cliezoo/data';
import {
	Alert,
	Button,
	ErrorState,
	Select,
	Skeleton,
	Switch,
	TextField,
	toast,
} from '@cliezoo/ui';
import { humanise } from '../../packages/app/list/cells';
import { FieldInput } from '../../packages/app/form/FieldInput';
import { portalSectionInfo } from '../../packages/app/portalSections';
import { PortalPreview } from './PortalPreview';
import { Slot } from '../../packages/app/slot';

interface Settings {
	client: { uid: string; name: string; active: boolean };
	modules: Record< string, boolean >;
	sections: Record< string, 'view' | 'edit' >;
	notice: { title: string; body: string } | null;
	/** The notice as written, with the days it shows ("YYYY-MM-DD" or ""). */
	notice_edit: { title: string; body: string; from: string; until: string };
	cover_file: { uid: string; label: string } | null;
	welcome: string;
	layout: 'cards' | 'list';
	cover: string;
	branding: { show_logo: boolean; show_contacts: boolean };
	team: Array< { uid: string; name: string; title: string } >;
	choices: { modules: string[]; sections: string[] };
}

/**
 * What each section covers, so nobody has to guess.
 * @param root0
 * @param root0.record
 */
export function PortalTab( { record }: { record: Record< string, unknown > } ) {
	const uid = String( record.uid );
	const queries = useQueryClient();
	const [ draft, setDraft ] = useState< Partial< Settings > | null >( null );
	const [ saving, setSaving ] = useState( false );
	// Editing, or seeing it the way the client will.
	const [ looking, setLooking ] = useState( false );

	const settings = useQuery( {
		queryKey: [ 'portal', uid ],
		queryFn: async () =>
			( await api.get< Settings >( `/clients/${ uid }/portal-settings` ) )
				.data,
	} );

	// What the server held when this draft was begun. The settings refetch
	// on window focus, and a draft is only ever cleared by saving it or by
	// discarding it on purpose — never by a refetch behind somebody's back.
	const basis = useRef< string | null >( null );

	if ( settings.isError ) {
		return (
			<ErrorState
				error={ settings.error }
				onRetry={ () => settings.refetch() }
			/>
		);
	}
	if ( ! settings.data ) {
		return <Skeleton className="h-64" />;
	}

	const current = { ...settings.data, ...( draft ?? {} ) } as Settings;
	const dirty = null !== draft && Object.keys( draft ).length > 0;
	const server = JSON.stringify( settings.data );
	// Somebody else saved this portal while it was being edited here. Saving
	// would put the draft over the top of theirs, so say so first.
	const moved = dirty && null !== basis.current && basis.current !== server;

	const change = ( values: Partial< Settings > ) => {
		if ( ! dirty ) {
			basis.current = server;
		}
		setDraft( ( existing ) => ( { ...( existing ?? {} ), ...values } ) );
	};

	const forget = () => {
		setDraft( null );
		basis.current = null;
	};

	const save = async () => {
		if ( saving || ! dirty ) {
			return;
		}
		setSaving( true );
		try {
			await api.patch( `/clients/${ uid }/portal-settings`, {
				modules: current.modules,
				sections: current.sections,
				welcome: current.welcome,
				layout: current.layout,
				notice_title: current.notice_edit.title,
				notice_body: current.notice_edit.body,
				// A notice shows from the start of its first day to the end
				// of its last.
				notice_from: current.notice_edit.from
					? `${ current.notice_edit.from } 00:00:00`
					: null,
				notice_until: current.notice_edit.until
					? `${ current.notice_edit.until } 23:59:59`
					: null,
				team: current.team.map( ( one ) => one.uid ),
				cover: current.cover_file?.uid ?? null,
				show_contacts: current.branding.show_contacts,
			} );
			await queries.invalidateQueries( { queryKey: [ 'portal', uid ] } );
			forget();
			toast.success( __( 'Portal saved.', 'cliezoo' ) );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setSaving( false );
		}
	};

	return (
		<div className="space-y-5">
			<div
				className="flex gap-1"
				role="group"
				aria-label={ __( 'How to see the portal', 'cliezoo' ) }
			>
				<Button
					size="sm"
					variant={ looking ? 'ghost' : 'secondary' }
					aria-pressed={ ! looking }
					onPress={ () => setLooking( false ) }
				>
					{ __( 'Edit view', 'cliezoo' ) }
				</Button>
				<Button
					size="sm"
					variant={ looking ? 'secondary' : 'ghost' }
					aria-pressed={ looking }
					onPress={ () => setLooking( true ) }
				>
					{ __( 'Client view', 'cliezoo' ) }
				</Button>
			</div>

			{ /* Sending this client a questionnaire (Cliezoo Pro). */ }
			{ ! looking && (
				<Slot
					name="portal.push"
					props={ {
						client: current.client.uid,
						name: current.client.name,
					} }
				/>
			) }

			{ looking && <PortalPreview settings={ current } /> }

			{ ! looking && ! current.client.active && (
				<Alert
					tone="warning"
					title={ __( 'The portal is off', 'cliezoo' ) }
				>
					{ __(
						'Nobody at this client can sign in at the moment. These settings are kept and take effect when you turn it back on.',
						'cliezoo'
					) }
				</Alert>
			) }

			{ ! looking && (
				<>
					<section className="rounded-lg border border-line bg-raised p-5">
						<h3 className="text-sm font-semibold text-fg">
							{ __( 'What they see', 'cliezoo' ) }
						</h3>
						<p className="mt-1 text-sm text-muted">
							{ __(
								'Switched off means gone: the section does not load for them at all, not merely hidden.',
								'cliezoo'
							) }
						</p>
						{ 0 === current.choices.modules.length && (
							<p className="mt-3 text-sm text-muted">
								{ __(
									'The parts a client can see — files, messages, invoices — appear here as they are added to your workspace.',
									'cliezoo'
								) }
							</p>
						) }
						<ul className="mt-3 grid gap-2 sm:grid-cols-2">
							{ current.choices.modules.map( ( module ) => (
								<li key={ module }>
									<Switch
										isSelected={
											current.modules[ module ] ?? true
										}
										onChange={ ( on: boolean ) =>
											change( {
												modules: {
													...current.modules,
													[ module ]: on,
												},
											} )
										}
									>
										{ humanise( module ) }
									</Switch>
								</li>
							) ) }
						</ul>
					</section>

					<section className="rounded-lg border border-line bg-raised p-5">
						<h3 className="text-sm font-semibold text-fg">
							{ __( 'What they can change', 'cliezoo' ) }
						</h3>
						<ul className="mt-3 space-y-3">
							{ current.choices.sections.map( ( section ) => (
								<li
									key={ section }
									className="flex flex-wrap items-center gap-3"
								>
									<div className="min-w-0 flex-1">
										<p className="text-sm font-medium text-fg">
											{
												portalSectionInfo( section )
													.label
											}
										</p>
										<p className="text-xs text-muted">
											{ portalSectionInfo( section )
												.help ?? '' }
										</p>
									</div>
									<Select
										aria-label={ sprintf(
											/* translators: %s: the section's name. */
											__(
												'What they can do with %s',
												'cliezoo'
											),
											portalSectionInfo( section ).label
										) }
										className="w-40"
										items={ [
											{
												id: 'view',
												label: __(
													'Can look',
													'cliezoo'
												),
											},
											{
												id: 'edit',
												label: __(
													'Can take part',
													'cliezoo'
												),
											},
										] }
										selectedKey={
											current.sections[ section ] ??
											'view'
										}
										onSelectionChange={ ( key ) =>
											change( {
												sections: {
													...current.sections,
													[ section ]: String(
														key
													) as 'view' | 'edit',
												},
											} )
										}
									/>
								</li>
							) ) }
						</ul>
					</section>

					<section className="rounded-lg border border-line bg-raised p-5">
						<h3 className="text-sm font-semibold text-fg">
							{ __( 'What they read first', 'cliezoo' ) }
						</h3>
						<div className="mt-3 space-y-4">
							<TextField
								label={ __( 'Notice', 'cliezoo' ) }
								description={ __(
									'Sits at the top of their home page, between the days you choose, or until you remove it.',
									'cliezoo'
								) }
								value={ current.notice_edit.title }
								onChange={ ( title: string ) =>
									change( {
										notice_edit: {
											...current.notice_edit,
											title,
										},
									} )
								}
							/>
							<TextField
								label={ __( 'Notice text', 'cliezoo' ) }
								multiline
								rows={ 3 }
								value={ current.notice_edit.body }
								onChange={ ( body: string ) =>
									change( {
										notice_edit: {
											...current.notice_edit,
											body,
										},
									} )
								}
							/>
							<div className="flex flex-wrap gap-3">
								<TextField
									label={ __( 'Show it from', 'cliezoo' ) }
									type="date"
									className="w-44"
									value={ current.notice_edit.from }
									onChange={ ( from: string ) =>
										change( {
											notice_edit: {
												...current.notice_edit,
												from,
											},
										} )
									}
								/>
								<TextField
									label={ __( 'Until', 'cliezoo' ) }
									type="date"
									className="w-44"
									value={ current.notice_edit.until }
									onChange={ ( until: string ) =>
										change( {
											notice_edit: {
												...current.notice_edit,
												until,
											},
										} )
									}
								/>
							</div>
							<TextField
								label={ __( 'Welcome message', 'cliezoo' ) }
								multiline
								rows={ 3 }
								description={ __(
									'Shown once they are signed in, under their name.',
									'cliezoo'
								) }
								value={ current.welcome }
								onChange={ ( welcome: string ) =>
									change( { welcome } )
								}
							/>
							<Select
								label={ __( 'Layout', 'cliezoo' ) }
								className="w-48"
								items={ [
									{
										id: 'cards',
										label: __( 'Cards', 'cliezoo' ),
									},
									{
										id: 'list',
										label: __( 'A list', 'cliezoo' ),
									},
								] }
								selectedKey={ current.layout }
								onSelectionChange={ ( key ) =>
									change( {
										layout: String( key ) as
											'cards' | 'list',
									} )
								}
							/>
							<Switch
								isSelected={ current.branding.show_contacts }
								onChange={ ( on: boolean ) =>
									change( {
										branding: {
											...current.branding,
											show_contacts: on,
										},
									} )
								}
							>
								{ __(
									'Show them their own colleagues',
									'cliezoo'
								) }
							</Switch>
							<FieldInput
								field={ {
									key: 'cover',
									label: __( 'Cover picture', 'cliezoo' ),
									type: 'ref',
									ref: 'files',
									help: __(
										'Across the top of their home page. It shows only once the file itself is shared with them.',
										'cliezoo'
									),
								} }
								value={ current.cover_file }
								refQuery={ {
									filter: JSON.stringify( {
										and: [
											{
												field: 'mime',
												op: 'starts',
												value: 'image/',
											},
											{
												field: 'status',
												op: 'eq',
												value: 'ready',
											},
										],
									} ),
								} }
								refChip
								onChange={ ( picked: unknown ) =>
									change( {
										cover_file: pickedRef( picked ),
									} )
								}
							/>
						</div>
					</section>

					<section className="rounded-lg border border-line bg-raised p-5">
						<h3 className="text-sm font-semibold text-fg">
							{ __( 'Your team, as they see it', 'cliezoo' ) }
						</h3>
						<p className="mt-1 text-sm text-muted">
							{ __(
								'The people from your side shown on their home page, with their job titles.',
								'cliezoo'
							) }
						</p>
						<ul className="mt-3 space-y-2">
							{ current.team.map( ( person ) => (
								<li
									key={ person.uid }
									className="flex items-center gap-3 rounded-md border border-line px-3 py-2"
								>
									<span className="min-w-0 flex-1">
										<span className="block truncate text-sm font-medium text-fg">
											{ person.name }
										</span>
										{ !! person.title && (
											<span className="block truncate text-xs text-muted">
												{ person.title }
											</span>
										) }
									</span>
									<Button
										size="sm"
										variant="ghost"
										onPress={ () =>
											change( {
												team: current.team.filter(
													( one ) =>
														one.uid !== person.uid
												),
											} )
										}
									>
										{ __( 'Remove', 'cliezoo' ) }
									</Button>
								</li>
							) ) }
						</ul>
						{ current.team.length < 20 && (
							<div className="mt-3 max-w-sm">
								<FieldInput
									key={ current.team.length }
									field={ {
										key: 'team_add',
										label: __( 'Add somebody', 'cliezoo' ),
										type: 'ref',
										ref: 'members',
									} }
									value={ null }
									refQuery={ {
										filter: JSON.stringify( {
											and: [
												{
													field: 'kind',
													op: 'eq',
													value: 'staff',
												},
											],
										} ),
									} }
									refChip
									onChange={ ( picked: unknown ) => {
										const one = pickedRef( picked );
										if (
											one &&
											! current.team.some(
												( p ) => p.uid === one.uid
											)
										) {
											change( {
												team: [
													...current.team,
													{
														uid: one.uid,
														name: one.label,
														title: '',
													},
												],
											} );
										}
									} }
								/>
							</div>
						) }
					</section>
				</>
			) }

			{ moved && (
				<Alert
					tone="warning"
					title={ __(
						'Somebody else has changed this portal',
						'cliezoo'
					) }
				>
					<p>
						{ __(
							'It was saved somewhere else after you started editing. Your changes are still here: save to put them over the top of theirs, or load their version instead (yours are dropped).',
							'cliezoo'
						) }
					</p>
					<div className="mt-2">
						<Button size="sm" onPress={ forget }>
							{ __( 'Load their version', 'cliezoo' ) }
						</Button>
					</div>
				</Alert>
			) }

			<div
				data-action-bar=""
				className="sticky bottom-16 z-10 flex flex-wrap items-center gap-2 rounded-lg border border-line bg-raised/95 p-3 shadow-md backdrop-blur lg:bottom-4"
			>
				{ /* Presets for many clients and the client's own logo are
				     Cliezoo Pro's, in the slot below (its badges until then). */ }
				{ dirty && (
					<span className="me-auto text-sm text-muted">
						{ __( 'You have unsaved changes.', 'cliezoo' ) }
					</span>
				) }
				<Button
					variant="ghost"
					isDisabled={ ! dirty }
					onPress={ forget }
				>
					{ __( 'Discard', 'cliezoo' ) }
				</Button>
				<Button
					variant="primary"
					icon={ <Save size={ 15 } aria-hidden="true" /> }
					isPending={ saving }
					isDisabled={ ! dirty }
					onPress={ save }
				>
					{ __( 'Save portal', 'cliezoo' ) }
				</Button>
			</div>

			<div className="space-y-1">
				{ /* An add-on's portal settings for this client (its badge until
				     then). */ }
				<Slot name="portal.settings" props={ { client: uid } } />
			</div>
		</div>
	);
}

export default PortalTab;

/**
 * What a reference picker handed back, as { uid, label }.
 *
 * @param picked A chip, a uid, or nothing.
 */
function pickedRef( picked: unknown ): { uid: string; label: string } | null {
	if ( picked && 'object' === typeof picked && 'uid' in picked ) {
		const chip = picked as { uid: string; label?: string };
		return {
			uid: String( chip.uid ),
			label: String( chip.label ?? chip.uid ),
		};
	}
	if ( 'string' === typeof picked && picked ) {
		return { uid: picked, label: picked };
	}
	return null;
}
