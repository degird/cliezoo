/**
 * Filing an agreement that was signed somewhere else.
 *
 * Most of what a studio has agreed was agreed before it had this, on paper or
 * in another tool. A system that can only hold the contracts it produced itself
 * is a system with half the contracts in it — and a renewal nobody is reminded
 * of, because nothing here knows the agreement exists.
 *
 * So the file becomes the record: it takes a number from the same series, the
 * same client, the same renewal dates and the same reminders as one written
 * here, and it says on its face that the signature happened elsewhere.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { Upload } from 'lucide-react';
import { api, type ApiError } from '@cliezoo/data';
import { Alert, Button, Dialog, toast } from '@cliezoo/ui';
import { FieldInput } from '../../packages/app/form/FieldInput';
import type { FieldMeta } from '../../packages/app/list/meta';
import { useUpload } from '../files/useUpload';

/** What an agreement may arrive as, matching what the server accepts. */
const ACCEPTS = '.pdf,.doc,.docx,.rtf';

const FIELDS = (): Record< string, FieldMeta > => ( {
	kind: {
		key: 'kind',
		label: __( 'What it is', 'cliezoo' ),
		type: 'enum',
		options: [ 'contract', 'sow', 'proposal', 'quote' ],
		required: true,
	},
	name: {
		key: 'name',
		label: __( 'What to call it', 'cliezoo' ),
		type: 'text',
		help: __( 'Left empty, the file’s own name is used.', 'cliezoo' ),
	},
	client: {
		key: 'client',
		label: __( 'Client', 'cliezoo' ),
		type: 'ref',
		ref: 'clients',
	},
	signed_on: {
		key: 'signed_on',
		label: __( 'The day it was signed', 'cliezoo' ),
		type: 'date',
		help: __(
			'The day the signature actually happened, not today.',
			'cliezoo'
		),
	},
	starts_on: {
		key: 'starts_on',
		label: __( 'Starts', 'cliezoo' ),
		type: 'date',
	},
	ends_on: {
		key: 'ends_on',
		label: __( 'Ends', 'cliezoo' ),
		type: 'date',
		help: __(
			'An end date is what the renewal reminder chases.',
			'cliezoo'
		),
	},
} );

/**
 * The dialog.
 *
 * @param root0              Props.
 * @param root0.isOpen       Whether it is open.
 * @param root0.onOpenChange Opening and closing.
 * @param root0.onFiled      Called with the new document's uid.
 */
export function FileSigned( {
	isOpen,
	onOpenChange,
	onFiled,
}: {
	isOpen: boolean;
	onOpenChange: ( open: boolean ) => void;
	onFiled?: ( uid: string ) => void;
} ) {
	const [ values, setValues ] = useState< Record< string, unknown > >( {
		kind: 'contract',
	} );
	const [ file, setFile ] = useState< string >( '' );
	const [ filing, setFiling ] = useState( false );

	const fields = FIELDS();
	// The file is uploaded first and filed second, which is also what makes
	// resuming a dropped upload possible: the bytes are the slow part and
	// they are not thrown away by a mistake in the form below them.
	const upload = useUpload( {}, ( uid ) => {
		if ( uid ) {
			setFile( uid );
		}
	} );
	const busy = upload.uploads.some(
		( one ) => ! one.done && ! one.error && ! one.stopped
	);

	const set = ( key: string ) => ( value: unknown ) =>
		setValues( ( current ) => ( { ...current, [ key ]: value } ) );

	const fileIt = async () => {
		setFiling( true );
		try {
			const made = (
				await api.post< { uid: string } >( '/documents/upload', {
					...values,
					file,
				} )
			).data;
			toast.success( __( 'Filed.', 'cliezoo' ) );
			onOpenChange( false );
			setValues( { kind: 'contract' } );
			setFile( '' );
			onFiled?.( made.uid );
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		} finally {
			setFiling( false );
		}
	};

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ onOpenChange }
			size="lg"
			title={ __( 'File a signed agreement', 'cliezoo' ) }
			footer={ () => (
				<>
					<Button onPress={ () => onOpenChange( false ) }>
						{ __( 'Cancel', 'cliezoo' ) }
					</Button>
					<Button
						variant="primary"
						isDisabled={ '' === file || busy || filing }
						onPress={ fileIt }
					>
						{ __( 'File it', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="flex flex-col gap-4">
				<Alert tone="info">
					{ __(
						'It is filed as already signed, so nobody is asked to sign it again. Keep the day it was signed accurate — that is the date an audit reads.',
						'cliezoo'
					) }
				</Alert>

				<div className="flex flex-col gap-1.5">
					<label
						className="text-sm font-medium text-fg"
						htmlFor="cliezoo-signed-file"
					>
						{ __( 'The signed file', 'cliezoo' ) }
					</label>
					<input
						id="cliezoo-signed-file"
						type="file"
						accept={ ACCEPTS }
						className="rounded border border-line-strong bg-surface p-2 text-sm text-fg"
						onChange={ ( event ) => {
							const chosen = event.target.files;
							if ( chosen?.length ) {
								setFile( '' );
								upload.add( chosen );
							}
						} }
					/>
					<p className="text-xs text-muted">
						{ __(
							'A PDF or a Word document. Anything else is almost certainly the wrong file.',
							'cliezoo'
						) }
					</p>
					<div aria-live="polite" className="text-sm text-muted">
						{ upload.uploads.map( ( one ) => (
							<p key={ one.id }>
								{ one.error
									? one.error
									: `${ one.name } — ${
											one.done
												? __( 'uploaded', 'cliezoo' )
												: `${ one.percent ?? 0 }%`
										}` }
							</p>
						) ) }
					</div>
				</div>

				{ Object.values( fields ).map( ( one ) => (
					<FieldInput
						key={ one.key }
						field={ one }
						value={ values[ one.key ] ?? null }
						onChange={ set( one.key ) }
					/>
				) ) }
			</div>
		</Dialog>
	);
}

/**
 * The button that opens it, for a toolbar.
 *
 * @param root0         Props.
 * @param root0.onFiled Called with the new document's uid.
 */
export function FileSignedButton( {
	onFiled,
}: {
	onFiled?: ( uid: string ) => void;
} ) {
	const [ open, setOpen ] = useState( false );
	return (
		<>
			<Button
				icon={ <Upload size={ 16 } aria-hidden="true" /> }
				onPress={ () => setOpen( true ) }
			>
				{ __( 'File a signed agreement', 'cliezoo' ) }
			</Button>
			<FileSigned
				isOpen={ open }
				onOpenChange={ setOpen }
				onFiled={ onFiled }
			/>
		</>
	);
}
