/**
 * The other ways an invoice starts: from one kept as a template, or as a
 * record of one raised somewhere else. Both had their actions on the server
 * and no way in from the app.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { useNavigate } from '@tanstack/react-router';
import { api, getBoot, useList, type ApiError } from '@cliezoo/data';
import { Button, Dialog, Select, TextField, toast } from '@cliezoo/ui';
import { toMinor } from '../../packages/app/form/customField';
import { FieldInput } from '../../packages/app/form/FieldInput';

type Named = { uid: string; name: string };

/**
 * Who it is for: the same searchable picker every client field uses, so a
 * workspace with hundreds of clients can still find the one.
 *
 * @param root0          Props.
 * @param root0.value    The client chosen.
 * @param root0.onChange Told which one.
 */
function ForClient( {
	value,
	onChange,
}: {
	value: string;
	onChange: ( uid: string ) => void;
} ) {
	return (
		<FieldInput
			field={ {
				key: 'client',
				label: __( 'For', 'cliezoo' ),
				type: 'ref',
				ref: 'clients',
				required: true,
			} }
			value={ value }
			onChange={ ( picked ) =>
				onChange( picked ? String( picked ) : '' )
			}
		/>
	);
}

export function FromInvoiceTemplate( {
	isOpen,
	onClose,
}: {
	isOpen: boolean;
	onClose: () => void;
} ) {
	const navigate = useNavigate();
	const templates = useList< Named >(
		'/templates',
		{
			sort: 'name',
			filter: JSON.stringify( {
				and: [ { field: 'type', op: 'eq', value: 'invoice' } ],
			} ),
		},
		{ enabled: isOpen, limit: 100 }
	);
	const kept = ( templates.data?.pages ?? [] ).flatMap(
		( page ) => page.data
	);
	const [ template, setTemplate ] = useState( '' );
	const [ client, setClient ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const start = async () => {
		setBusy( true );
		try {
			const { data } = await api.post< { uid: string } >(
				'/invoices/from-template',
				{ template, client }
			);
			onClose();
			navigate( { to: '/invoices/$uid', params: { uid: data.uid } } );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ ( open: boolean ) => ! open && onClose() }
			title={ __( 'From a template', 'cliezoo' ) }
			description={ __(
				'Its lines, taxes and wording, for the client you choose. It starts as a draft.',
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
						isDisabled={ ! template || ! client }
						onPress={ start }
					>
						{ __( 'Start it', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="flex flex-col gap-3">
				<Select
					label={ __( 'Template', 'cliezoo' ) }
					items={ kept.map( ( one ) => ( {
						id: one.uid,
						label: one.name,
					} ) ) }
					selectedKey={ template || null }
					onSelectionChange={ ( key: unknown ) =>
						setTemplate( key ? String( key ) : '' )
					}
					placeholder={
						templates.data && ! kept.length
							? __(
									'None yet: keep an invoice as one from its menu.',
									'cliezoo'
								)
							: undefined
					}
				/>
				<ForClient value={ client } onChange={ setClient } />
			</div>
		</Dialog>
	);
}

export function RecordExternalInvoice( {
	isOpen,
	onClose,
}: {
	isOpen: boolean;
	onClose: () => void;
} ) {
	const navigate = useNavigate();
	const [ client, setClient ] = useState( '' );
	const [ number, setNumber ] = useState( '' );
	const [ currency, setCurrency ] = useState(
		getBoot().workspace.currency ?? ''
	);
	const [ total, setTotal ] = useState( '' );
	const [ issued, setIssued ] = useState( '' );
	const [ due, setDue ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const record = async () => {
		setBusy( true );
		try {
			const { data } = await api.post< { uid: string } >(
				'/invoices/external',
				{
					client,
					number: number.trim(),
					currency,
					// Typed in the currency's units, kept in its smallest.
					total: toMinor( total, currency ) ?? 0,
					issue_date: issued,
					due_date: due,
				}
			);
			onClose();
			navigate( { to: '/invoices/$uid', params: { uid: data.uid } } );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ ( open: boolean ) => ! open && onClose() }
			title={ __( 'An invoice made elsewhere', 'cliezoo' ) }
			description={ __(
				'Kept with its own number, and finalised as it arrives: it already went to the client, so nothing here changes what they were told.',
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
						isDisabled={
							! client || ! number.trim() || ! Number( total )
						}
						onPress={ record }
					>
						{ __( 'Record it', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="grid gap-3 sm:grid-cols-2">
				<div className="sm:col-span-2">
					<ForClient value={ client } onChange={ setClient } />
				</div>
				<TextField
					label={ __( 'Its number', 'cliezoo' ) }
					value={ number }
					onChange={ setNumber }
				/>
				<TextField
					label={ __( 'Currency', 'cliezoo' ) }
					value={ currency }
					onChange={ ( said: string ) =>
						setCurrency( said.toUpperCase().slice( 0, 3 ) )
					}
				/>
				<TextField
					label={ __( 'Total', 'cliezoo' ) }
					type="number"
					value={ total }
					onChange={ setTotal }
				/>
				<TextField
					label={ __( 'Issued', 'cliezoo' ) }
					type="date"
					value={ issued }
					onChange={ setIssued }
				/>
				<TextField
					label={ __( 'Due', 'cliezoo' ) }
					type="date"
					value={ due }
					onChange={ setDue }
				/>
			</div>
		</Dialog>
	);
}

export function KeepInvoiceAsTemplate( {
	uid,
	title,
	onClose,
}: {
	uid: string;
	title: string;
	onClose: () => void;
} ) {
	const [ name, setName ] = useState( title );
	const [ busy, setBusy ] = useState( false );
	return (
		<Dialog
			isOpen
			onOpenChange={ ( open: boolean ) => ! open && onClose() }
			title={ __( 'Keep as a template', 'cliezoo' ) }
			description={ __(
				'Its lines, taxes and wording, to start the next one from. Whose it was is not part of it.',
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
									`/invoices/${ uid }/save-as-template`,
									{ name: name.trim() }
								);
								toast.success(
									__( 'Kept as a template.', 'cliezoo' )
								);
								onClose();
							} catch ( error ) {
								toast.error( ( error as ApiError ).message );
							} finally {
								setBusy( false );
							}
						} }
					>
						{ __( 'Keep it', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<TextField
				label={ __( 'Template name', 'cliezoo' ) }
				value={ name }
				onChange={ setName }
			/>
		</Dialog>
	);
}
