/**
 * Settings → Your data: taking all of it out, and emptying the place.
 *
 * Both exist for the same reason: a studio that cannot get its work out of a
 * tool is held by it. Neither needs us — the export is a file, and emptying is
 * a delete — so neither asks for an account, a service or an upload.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Download, Mail, Trash2 } from 'lucide-react';
import { useSearch } from '@tanstack/react-router';
import { api, useUser, type ApiError } from '@cliezoo/data';
import { Alert, Button, Dialog, Skeleton, TextField, toast } from '@cliezoo/ui';
import { Slot } from '../../../packages/app/slot';

type Erase = {
	records?: Record< string, number >;
	total?: number;
	phrase?: string;
	about?: string;
};

export default function DataTools() {
	const user = useUser();
	const owner = 'owner' === String( user?.role ?? '' );

	const [ busy, setBusy ] = useState( false );
	const [ asking, setAsking ] = useState( false );
	const [ said, setSaid ] = useState< Erase | null >( null );
	const [ typed, setTyped ] = useState( '' );

	// Opened from the notice that a background export is ready.
	const { export: ready } = useSearch( { strict: false } ) as {
		export?: string;
	};

	/**
	 * Saves JSON to the downloads folder.
	 *
	 * @param json The file.
	 * @param name What to call it.
	 */
	const save = ( json: string, name: string ) => {
		const blob = new Blob( [ json ], { type: 'application/json' } );
		const url = URL.createObjectURL( blob );
		const link = document.createElement( 'a' );
		link.href = url;
		link.download = name;
		link.click();
		URL.revokeObjectURL( url );
	};

	const later = async () => {
		setBusy( true );
		try {
			await api.post( '/export/workspace/later' );
			toast.success(
				__(
					'Started. You will be told here and by email when it is ready to take.',
					'cliezoo'
				)
			);
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const takeReady = async () => {
		if ( ! ready ) {
			return;
		}
		setBusy( true );
		try {
			const { data } = await api.get< { name: string; json: string } >(
				'/export/workspace/file',
				{ token: ready }
			);
			save( data.json, data.name );
			toast.success( __( 'Saved to your downloads.', 'cliezoo' ) );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const takeItAll = async () => {
		setBusy( true );
		try {
			const { data } =
				await api.post< Record< string, unknown > >(
					'/export/workspace'
				);
			// Written out here rather than emailed: the file never leaves the
			// browser it was asked for in, which is one fewer copy of a
			// workspace in somebody's inbox.
			const blob = new Blob( [ JSON.stringify( data, null, '\t' ) ], {
				type: 'application/json',
			} );
			const url = URL.createObjectURL( blob );
			const link = document.createElement( 'a' );
			link.href = url;
			link.download = `cliezoo-${ new Date()
				.toISOString()
				.slice( 0, 10 ) }.json`;
			link.click();
			URL.revokeObjectURL( url );
			toast.success( __( 'Saved to your downloads.', 'cliezoo' ) );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const askFirst = async () => {
		setBusy( true );
		try {
			const { data } = await api.get< Erase >(
				'/settings/erase-all-data'
			);
			setSaid( data );
			setTyped( '' );
			setAsking( true );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	const emptyIt = async () => {
		setBusy( true );
		try {
			await api.post( '/settings/erase-all-data', { phrase: typed } );
			setAsking( false );
			toast.success(
				__( 'The workspace is empty. Reloading…', 'cliezoo' )
			);
			window.setTimeout( () => window.location.reload(), 1200 );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<div className="space-y-6">
			<Slot name="settings.data" variant="row" />
			<section
				aria-label={ __( 'Take everything with you', 'cliezoo' ) }
				className="rounded-lg border border-line bg-surface p-4"
			>
				<h2 className="text-sm font-semibold text-fg">
					{ __( 'Take everything with you', 'cliezoo' ) }
				</h2>
				<p className="mt-1 text-sm text-muted">
					{ __(
						'Every record this plugin holds, as one JSON file, with your settings beside them. Secrets are left out on purpose — a copy of a workspace carrying live keys is a breach waiting for a lost laptop — and your files are already files: take the uploads folder with you.',
						'cliezoo'
					) }
				</p>
				{ !! ready && (
					<div className="mt-3">
						<Alert
							tone="success"
							actions={
								<Button
									size="sm"
									variant="primary"
									icon={
										<Download
											size={ 14 }
											aria-hidden="true"
										/>
									}
									isDisabled={ busy }
									onPress={ takeReady }
								>
									{ __( 'Take it', 'cliezoo' ) }
								</Button>
							}
						>
							{ __(
								'The export you asked for is ready.',
								'cliezoo'
							) }
						</Alert>
					</div>
				) }
				<div className="mt-3 flex flex-wrap gap-2">
					<Button
						icon={ <Download size={ 15 } aria-hidden="true" /> }
						isDisabled={ busy }
						onPress={ takeItAll }
					>
						{ __( 'Export the whole workspace', 'cliezoo' ) }
					</Button>
					<Button
						variant="ghost"
						icon={ <Mail size={ 15 } aria-hidden="true" /> }
						isDisabled={ busy }
						onPress={ later }
					>
						{ __(
							'Make it in the background and send me a link',
							'cliezoo'
						) }
					</Button>
				</div>
			</section>

			{ owner && (
				<section
					aria-label={ __( 'Empty the workspace', 'cliezoo' ) }
					className="rounded-lg border border-danger bg-surface p-4"
				>
					<h2 className="text-sm font-semibold text-fg">
						{ __( 'Empty the workspace', 'cliezoo' ) }
					</h2>
					<p className="mt-1 text-sm text-muted">
						{ __(
							'Deletes every Cliezoo record on this site and leaves the plugin where it is — for starting again after a trial, or handing a site over. It is not the bin: nothing is kept. Your WordPress users, pages and other plugins are untouched.',
							'cliezoo'
						) }
					</p>
					<Button
						className="mt-3"
						variant="danger"
						icon={ <Trash2 size={ 15 } aria-hidden="true" /> }
						isDisabled={ busy }
						onPress={ askFirst }
					>
						{ __( 'Empty it…', 'cliezoo' ) }
					</Button>
				</section>
			) }

			{ asking && (
				<Dialog
					isOpen
					onOpenChange={ ( open: boolean ) =>
						! open && setAsking( false )
					}
					role="alertdialog"
					title={ __( 'Empty this workspace?', 'cliezoo' ) }
					footer={ ( close ) => (
						<>
							<Button variant="ghost" onPress={ close }>
								{ __( 'Keep everything', 'cliezoo' ) }
							</Button>
							<Button
								variant="danger"
								isDisabled={
									busy ||
									typed.trim() !==
										String( said?.phrase ?? '' )
								}
								onPress={ emptyIt }
							>
								{ __( 'Empty it', 'cliezoo' ) }
							</Button>
						</>
					) }
				>
					{ ! said && <Skeleton className="h-24" /> }
					{ !! said && (
						<div className="flex flex-col gap-3">
							<Alert tone="error">
								{ sprintf(
									/* translators: %d: how many records there are. */
									__(
										'This deletes %d records and cannot be undone.',
										'cliezoo'
									),
									Number( said.total ?? 0 )
								) }
							</Alert>

							<ul className="max-h-40 overflow-y-auto text-sm">
								{ Object.entries( said.records ?? {} ).map(
									( [ name, many ] ) => (
										<li
											key={ name }
											className="flex justify-between gap-3 border-b border-line py-1 last:border-b-0"
										>
											<span className="text-muted">
												{ name }
											</span>
											<span className="tabular-nums text-fg">
												{ many }
											</span>
										</li>
									)
								) }
							</ul>

							<TextField
								label={ sprintf(
									/* translators: %s: the workspace's name, which has to be typed exactly. */
									__( 'Type "%s" to confirm', 'cliezoo' ),
									String( said.phrase ?? '' )
								) }
								value={ typed }
								onChange={ setTyped }
								description={ __(
									'Its own name rather than the word “delete”: somebody who cannot name what they are emptying is not looking at what they think they are.',
									'cliezoo'
								) }
							/>
						</div>
					) }
				</Dialog>
			) }
		</div>
	);
}
