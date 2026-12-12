/**
 * What page the document is laid out for.
 *
 * Only while it is a draft: the page a client read it on is part of what was
 * sent, and re-laying out a signed contract is how a clause moves onto a page
 * nobody looked at.
 */
import { __ } from '@wordpress/i18n';
import { api, type ApiError } from '@cliezoo/data';
import { Button, Checkbox, Select, TextField, toast } from '@cliezoo/ui';
import { useState } from 'react';
import type { Page } from './DocumentPreview';

const SIZES = () => [
	{ id: 'a4', label: __( 'A4', 'cliezoo' ) },
	{ id: 'letter', label: __( 'Letter', 'cliezoo' ) },
	{ id: 'legal', label: __( 'Legal', 'cliezoo' ) },
	{ id: 'custom', label: __( 'A size of your own', 'cliezoo' ) },
];

/**
 * The panel.
 *
 * @param root0           Props.
 * @param root0.uid       The document.
 * @param root0.page      What it is laid out for now.
 * @param root0.onChanged Called once the change is stored.
 */
export function PageSetup( {
	uid,
	page,
	onChanged,
}: {
	uid: string;
	page?: Page;
	onChanged: () => void;
} ) {
	const put = async ( patch: Page ) => {
		try {
			await api.patch( `/documents/${ uid }`, {
				page: { ...( page ?? {} ), ...patch },
			} );
			onChanged();
		} catch ( error ) {
			toast.error( ( error as ApiError ).message );
		}
	};

	return (
		<section
			aria-label={ __( 'The page', 'cliezoo' ) }
			className="cz-no-print rounded-lg border border-line bg-surface p-4"
		>
			<h2 className="mb-2 text-sm font-semibold text-fg">
				{ __( 'The page', 'cliezoo' ) }
			</h2>
			<div className="flex flex-col gap-3">
				<Select
					label={ __( 'Size', 'cliezoo' ) }
					selectedKey={ String( page?.size ?? 'a4' ) }
					onSelectionChange={ ( key ) =>
						put(
							'custom' === String( key )
								? {
										size: 'custom',
										width: page?.width ?? 210,
										height: page?.height ?? 297,
									}
								: { size: String( key ) }
						)
					}
					items={ SIZES() }
				/>
				{ 'custom' === page?.size && (
					<OwnSize page={ page } onSave={ put } />
				) }
				<Checkbox
					isSelected={ !! page?.landscape }
					onChange={ ( yes: boolean ) => put( { landscape: yes } ) }
				>
					{ __( 'The long way round', 'cliezoo' ) }
				</Checkbox>
			</div>
		</section>
	);
}

/**
 * A page of the studio's own size, in millimetres.
 *
 * @param root0        Props.
 * @param root0.page   The page.
 * @param root0.onSave Stores it.
 */
function OwnSize( {
	page,
	onSave,
}: {
	page: Page;
	onSave: ( patch: Page ) => Promise< void >;
} ) {
	const [ width, setWidth ] = useState( String( page.width ?? 210 ) );
	const [ height, setHeight ] = useState( String( page.height ?? 297 ) );
	return (
		<div className="flex flex-wrap items-end gap-2">
			<TextField
				label={ __( 'Width, mm', 'cliezoo' ) }
				type="number"
				value={ width }
				onChange={ setWidth }
			/>
			<TextField
				label={ __( 'Height, mm', 'cliezoo' ) }
				type="number"
				value={ height }
				onChange={ setHeight }
			/>
			<Button
				size="sm"
				onPress={ () =>
					onSave( {
						size: 'custom',
						width: Number( width ),
						height: Number( height ),
					} )
				}
			>
				{ __( 'Use this size', 'cliezoo' ) }
			</Button>
		</div>
	);
}
