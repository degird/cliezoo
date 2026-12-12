/**
 * A block's look: the Container (its width, place, background, padding,
 * border) and its Style (alignment, colour, size, family, weight). Only
 * what the page and the PDF both draw — Documents::clean_style keeps the
 * same list, so nothing set here is lost on the way to a client.
 */
import { __ } from '@wordpress/i18n';
import { Checkbox, Select, TextField } from '@cliezoo/ui';
import type { Look } from '../../packages/app/documents/Drawn';

/**
 * A number field that stores nothing when emptied.
 *
 * @param said What was typed.
 * @param low  The least it may be.
 * @param high The most it may be.
 */
function within( said: string, low: number, high: number ) {
	if ( '' === said.trim() ) {
		return undefined;
	}
	const value = Number( said );
	return Number.isFinite( value )
		? Math.max( low, Math.min( high, Math.round( value ) ) )
		: undefined;
}

/**
 * The look with one part changed; an emptied part is dropped.
 *
 * @param look  The look.
 * @param patch What changed.
 */
function changed( look: Look, patch: Partial< Look > ): Look {
	const next: Record< string, unknown > = { ...look, ...patch };
	for ( const key of Object.keys( next ) ) {
		if ( undefined === next[ key ] || '' === next[ key ] ) {
			delete next[ key ];
		}
	}
	return next as Look;
}

/**
 * A colour with its opacity, and a way to take it off.
 *
 * @param root0          Props.
 * @param root0.label    What it colours.
 * @param root0.value    The colour.
 * @param root0.opacity  Its opacity, 0 to 100.
 * @param root0.readOnly Whether it can change.
 * @param root0.onChange Told the colour and opacity.
 */
function Colour( {
	label,
	value,
	opacity,
	readOnly,
	onChange,
}: {
	label: string;
	value?: string;
	opacity?: number;
	readOnly: boolean;
	onChange: ( colour?: string, opacity?: number ) => void;
} ) {
	return (
		<div className="grid gap-2 sm:grid-cols-2">
			<TextField
				label={ label }
				type="color"
				value={ value ?? '#000000' }
				isDisabled={ readOnly }
				onChange={ ( said: string ) => onChange( said, opacity ) }
				description={
					value
						? undefined
						: __( 'Not set: the page’s own.', 'cliezoo' )
				}
			/>
			<TextField
				label={ __( 'Opacity, %', 'cliezoo' ) }
				type="number"
				value={ undefined === opacity ? '' : String( opacity ) }
				isDisabled={ readOnly || ! value }
				onChange={ ( said: string ) =>
					onChange( value, within( said, 0, 100 ) )
				}
			/>
		</div>
	);
}

export function ContainerLook( {
	look,
	readOnly,
	onChange,
}: {
	look: Look;
	readOnly: boolean;
	onChange: ( look: Look ) => void;
} ) {
	return (
		<div className="flex flex-col gap-3">
			<div className="grid gap-2 sm:grid-cols-2">
				<TextField
					label={ __( 'Width, % of the page', 'cliezoo' ) }
					type="number"
					value={ look.width ? String( look.width ) : '' }
					isDisabled={ readOnly }
					onChange={ ( said: string ) =>
						onChange(
							changed( look, { width: within( said, 25, 100 ) } )
						)
					}
					description={ __(
						'25 to 100. Empty: the whole width.',
						'cliezoo'
					) }
				/>
				<TextField
					label={ __( 'Space inside, px', 'cliezoo' ) }
					type="number"
					value={
						undefined === look.padding ? '' : String( look.padding )
					}
					isDisabled={ readOnly }
					onChange={ ( said: string ) =>
						onChange(
							changed( look, { padding: within( said, 0, 48 ) } )
						)
					}
				/>
			</div>
			<Colour
				label={ __( 'Background', 'cliezoo' ) }
				value={ look.background }
				opacity={ look.background_opacity }
				readOnly={ readOnly }
				onChange={ ( background, opacity ) =>
					onChange(
						changed( look, {
							background,
							background_opacity: opacity,
						} )
					)
				}
			/>
			<div className="flex flex-wrap gap-4">
				<Checkbox
					isSelected={ !! look.border }
					isDisabled={ readOnly }
					onChange={ ( yes: boolean ) =>
						onChange(
							changed( look, { border: yes || undefined } )
						)
					}
				>
					{ __( 'A border', 'cliezoo' ) }
				</Checkbox>
				{ !! look.background && ! readOnly && (
					<button
						type="button"
						className="text-xs text-accent-fg underline"
						onClick={ () =>
							onChange(
								changed( look, {
									background: undefined,
									background_opacity: undefined,
								} )
							)
						}
					>
						{ __( 'No background', 'cliezoo' ) }
					</button>
				) }
			</div>
		</div>
	);
}

export function StyleLook( {
	look,
	readOnly,
	onChange,
}: {
	look: Look;
	readOnly: boolean;
	onChange: ( look: Look ) => void;
} ) {
	return (
		<div className="flex flex-col gap-3">
			<div className="grid gap-2 sm:grid-cols-2">
				<Select
					label={ __( 'Lined up', 'cliezoo' ) }
					selectedKey={ look.align ?? 'start' }
					isDisabled={ readOnly }
					onSelectionChange={ ( key ) =>
						onChange(
							changed( look, {
								align:
									'start' === String( key )
										? undefined
										: ( String( key ) as Look[ 'align' ] ),
							} )
						)
					}
					items={ [
						{ id: 'start', label: __( 'At the start', 'cliezoo' ) },
						{
							id: 'center',
							label: __( 'In the middle', 'cliezoo' ),
						},
						{ id: 'end', label: __( 'At the end', 'cliezoo' ) },
						{ id: 'justify', label: __( 'Both edges', 'cliezoo' ) },
					] }
				/>
				<TextField
					label={ __( 'Text size, px', 'cliezoo' ) }
					type="number"
					value={ look.size ? String( look.size ) : '' }
					isDisabled={ readOnly }
					onChange={ ( said: string ) =>
						onChange(
							changed( look, { size: within( said, 8, 72 ) } )
						)
					}
					description={ __(
						'8 to 72. Empty: the page’s own.',
						'cliezoo'
					) }
				/>
				<Select
					label={ __( 'Typeface', 'cliezoo' ) }
					selectedKey={ look.font ?? 'brand' }
					isDisabled={ readOnly }
					onSelectionChange={ ( key ) =>
						onChange(
							changed( look, {
								font:
									'mono' === String( key )
										? 'mono'
										: undefined,
							} )
						)
					}
					items={ [
						{
							id: 'brand',
							label: __( 'Your workspace’s', 'cliezoo' ),
						},
						{ id: 'mono', label: __( 'Fixed width', 'cliezoo' ) },
					] }
				/>
				<Select
					label={ __( 'Weight', 'cliezoo' ) }
					selectedKey={ look.weight ?? 'normal' }
					isDisabled={ readOnly }
					onSelectionChange={ ( key ) =>
						onChange(
							changed( look, {
								weight:
									'bold' === String( key )
										? 'bold'
										: undefined,
							} )
						)
					}
					items={ [
						{ id: 'normal', label: __( 'Regular', 'cliezoo' ) },
						{ id: 'bold', label: __( 'Bold', 'cliezoo' ) },
					] }
				/>
			</div>
			<Colour
				label={ __( 'Text colour', 'cliezoo' ) }
				value={ look.color }
				opacity={ look.color_opacity }
				readOnly={ readOnly }
				onChange={ ( color, opacity ) =>
					onChange(
						changed( look, { color, color_opacity: opacity } )
					)
				}
			/>
			{ !! look.color && ! readOnly && (
				<button
					type="button"
					className="self-start text-xs text-accent-fg underline"
					onClick={ () =>
						onChange(
							changed( look, {
								color: undefined,
								color_opacity: undefined,
							} )
						)
					}
				>
					{ __( 'The page’s own colour', 'cliezoo' ) }
				</button>
			) }
		</div>
	);
}
