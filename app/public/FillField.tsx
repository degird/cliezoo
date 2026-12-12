/**
 * A field on a document for the reader to fill in, sent with their answer
 * or their signature — never on its own.
 */
import { __ } from '@wordpress/i18n';
import type { Block } from '../packages/app/documents/Drawn';

export type Filled = Record< string, string | boolean >;

export function FillField( {
	block,
	value,
	onChange,
}: {
	block: Block;
	value: string | boolean | undefined;
	onChange: ( value: string | boolean ) => void;
} ) {
	const id = `cz-field-${ String( block.key ) }`;
	const label = String( block.label ?? '' ) || __( 'A field', 'cliezoo' );
	const required = !! block.required;

	if ( 'checkbox' === block.kind ) {
		return (
			<label
				htmlFor={ id }
				className="mt-4 flex items-start gap-2 text-sm text-fg"
			>
				<input
					id={ id }
					type="checkbox"
					checked={ true === value }
					required={ required }
					onChange={ ( event ) => onChange( event.target.checked ) }
					className="mt-0.5"
				/>
				<span>
					{ label }
					{ required && (
						<span className="ms-1 text-danger" aria-hidden="true">
							*
						</span>
					) }
				</span>
			</label>
		);
	}

	return (
		<div className="mt-4">
			<label htmlFor={ id } className="text-sm font-medium text-fg">
				{ label }
				{ required && (
					<span className="ms-1 text-danger" aria-hidden="true">
						*
					</span>
				) }
			</label>
			<input
				id={ id }
				type={ 'date' === block.kind ? 'date' : 'text' }
				maxLength={ 'initials' === block.kind ? 8 : 500 }
				required={ required }
				value={ 'string' === typeof value ? value : '' }
				onChange={ ( event ) => onChange( event.target.value ) }
				className={
					'mt-1 rounded border border-line-strong bg-surface px-3 py-2 text-sm text-fg ' +
					( 'initials' === block.kind ? 'w-24' : 'w-full' )
				}
			/>
			<p className="mt-1 text-xs text-muted">
				{ __( 'Sent with your answer, and kept with it.', 'cliezoo' ) }
			</p>
		</div>
	);
}
