/**
 * What the studio's signer writes when countersigning in the app: the
 * fields on the studio's side, and a title and company where a signature
 * block on that side asks for them. Sent with the signature, never alone.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { Button, Checkbox, Dialog, TextField } from '@cliezoo/ui';
import type { Block } from '../../packages/app/documents/Drawn';

export type Extras = {
	title?: string;
	company?: string;
	fields?: Record< string, string | boolean >;
};

/**
 * What a document asks of the studio's signer.
 *
 * @param blocks The document's blocks.
 */
export function askedOfUs( blocks: Block[] ): {
	fields: Block[];
	ask: string[];
} {
	const ours = ( block: Block ) => ! block.role || 'us' === block.role;
	return {
		fields: blocks.filter(
			( block ) =>
				'field' === block.type &&
				ours( block ) &&
				undefined === block.value
		),
		ask: [
			...new Set(
				blocks
					.filter(
						( block ) => 'signature' === block.type && ours( block )
					)
					.flatMap( ( block ) => ( block.ask ?? [] ) as string[] )
			),
		],
	};
}

export function CountersignExtras( {
	blocks,
	onSign,
	onCancel,
}: {
	blocks: Block[];
	onSign: ( extras: Extras ) => void;
	onCancel: () => void;
} ) {
	const { fields, ask } = askedOfUs( blocks );
	const [ title, setTitle ] = useState( '' );
	const [ company, setCompany ] = useState( '' );
	const [ values, setValues ] = useState<
		Record< string, string | boolean >
	>( {} );

	return (
		<Dialog
			isOpen
			onOpenChange={ ( open: boolean ) => ! open && onCancel() }
			title={ __( 'Before you sign', 'cliezoo' ) }
			description={ __(
				'What this document asks of the studio’s side, kept with your signature.',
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
						onPress={ () =>
							onSign( { title, company, fields: values } )
						}
					>
						{ __( 'Sign it', 'cliezoo' ) }
					</Button>
				</>
			) }
		>
			<div className="flex flex-col gap-3">
				{ ask.includes( 'title' ) && (
					<TextField
						label={ __( 'Your title', 'cliezoo' ) }
						value={ title }
						onChange={ setTitle }
					/>
				) }
				{ ask.includes( 'company' ) && (
					<TextField
						label={ __( 'The company you sign for', 'cliezoo' ) }
						value={ company }
						onChange={ setCompany }
					/>
				) }
				{ fields.map( ( field ) => {
					const key = String( field.key );
					const label = String( field.label ?? '' );
					if ( 'checkbox' === field.kind ) {
						return (
							<Checkbox
								key={ key }
								isSelected={ true === values[ key ] }
								onChange={ ( yes: boolean ) =>
									setValues( ( was ) => ( {
										...was,
										[ key ]: yes,
									} ) )
								}
							>
								{ label }
							</Checkbox>
						);
					}
					return (
						<TextField
							key={ key }
							label={ label }
							type={ 'date' === field.kind ? 'date' : 'text' }
							isRequired={ !! field.required }
							value={ String( values[ key ] ?? '' ) }
							onChange={ ( said: string ) =>
								setValues( ( was ) => ( {
									...was,
									[ key ]: said,
								} ) )
							}
						/>
					);
				} ) }
			</div>
		</Dialog>
	);
}
