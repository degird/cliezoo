/**
 * A form page's own look: how its heading is drawn, an accent and a logo,
 * where it should not wear the workspace's. Empty takes the workspace's.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { getBoot } from '@cliezoo/data';
import { Button, TextField } from '@cliezoo/ui';
import { ImagePicker } from '../../packages/app/form/ImagePicker';
import { contrastRatio, isHex } from '../../packages/app/appearance';

export type FormHeader = 'banner' | 'plain';

type Look = { header: FormHeader; accent: string; logo: string };

export function FormLook( {
	header,
	accent,
	logo,
	onSave,
}: {
	header: FormHeader;
	accent: string;
	logo: string;
	onSave: ( patch: Look ) => Promise< void >;
} ) {
	const [ style, setStyle ] = useState< FormHeader >( header );
	const [ colour, setColour ] = useState( accent );
	const [ picture, setPicture ] = useState( logo );
	const [ busy, setBusy ] = useState( false );
	const ratio = isHex( colour ) ? contrastRatio( colour, '#ffffff' ) : 21;
	const changed = style !== header || colour !== accent || picture !== logo;
	const styles: Array< { id: FormHeader; label: string } > = [
		{ id: 'banner', label: __( 'Banner', 'cliezoo' ) },
		{ id: 'plain', label: __( 'Plain', 'cliezoo' ) },
	];

	const save = async ( patch: Look ) => {
		setBusy( true );
		try {
			await onSave( patch );
		} finally {
			setBusy( false );
		}
	};

	return (
		<section
			aria-label={ __( 'How the page looks', 'cliezoo' ) }
			className="rounded-lg border border-line bg-surface p-4"
		>
			<h2 className="mb-1 text-sm font-semibold text-fg">
				{ __( 'How the page looks', 'cliezoo' ) }
			</h2>
			<p className="mb-3 text-xs text-muted">
				{ __(
					'Left empty, the page wears your workspace’s colour and logo.',
					'cliezoo'
				) }
			</p>
			<div className="flex flex-col gap-3">
				<div className="flex flex-col gap-1">
					<span
						id="cz-form-heading-style"
						className="text-sm font-medium text-fg"
					>
						{ __( 'Heading', 'cliezoo' ) }
					</span>
					<div
						role="group"
						aria-labelledby="cz-form-heading-style"
						className="grid grid-cols-2 gap-1 rounded-md border border-line bg-raised p-1"
					>
						{ styles.map( ( one ) => (
							<button
								key={ one.id }
								type="button"
								aria-pressed={ style === one.id }
								onClick={ () => setStyle( one.id ) }
								className={ `rounded px-3 py-1.5 text-sm font-medium ${
									style === one.id
										? 'bg-surface text-fg shadow-sm ring-1 ring-line'
										: 'text-muted hover:text-fg'
								}` }
							>
								{ one.label }
							</button>
						) ) }
					</div>
					<p className="text-xs text-muted">
						{ 'banner' === style
							? __(
									'The name and the words before the questions sit on a band of the accent.',
									'cliezoo'
								)
							: __(
									'The name and the words before the questions sit on the page.',
									'cliezoo'
								) }
					</p>
				</div>
				<TextField
					label={ __( 'Accent', 'cliezoo' ) }
					type="color"
					value={ colour || getBoot().branding.accent || '#0458fb' }
					onChange={ ( said: string ) => setColour( said ) }
					errorMessage={
						ratio < 4.5
							? sprintf(
									/* translators: %s: a contrast ratio such as 3.2. */
									__(
										'White writing on this is hard to read (%s:1; at least 4.5:1 is needed).',
										'cliezoo'
									),
									ratio.toFixed( 1 )
								)
							: undefined
					}
				/>
				<ImagePicker
					label={ __( 'Logo', 'cliezoo' ) }
					value={ picture }
					onChange={ ( said: string ) => setPicture( said ) }
				/>
				<div className="flex flex-wrap gap-2">
					<Button
						size="sm"
						variant="primary"
						isPending={ busy }
						isDisabled={ ! changed || ratio < 4.5 }
						onPress={ () =>
							save( {
								header: style,
								accent: colour,
								logo: picture,
							} )
						}
					>
						{ __( 'Save the look', 'cliezoo' ) }
					</Button>
					{ ( !! accent || !! logo ) && (
						<Button
							size="sm"
							isDisabled={ busy }
							onPress={ () => {
								setColour( '' );
								setPicture( '' );
								save( { header: style, accent: '', logo: '' } );
							} }
						>
							{ __( 'Use the workspace’s', 'cliezoo' ) }
						</Button>
					) }
				</div>
			</div>
		</section>
	);
}
