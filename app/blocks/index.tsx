/**
 * The editor half of Cliezoo's blocks.
 *
 * Nothing from the app is imported here — no design system, no Tailwind, no
 * data layer. This runs inside wp-admin, where the editor's own components are
 * the right ones and a second stylesheet would fight the first.
 *
 * Each block saves a record's uid and nothing else. What the reader sees is
 * rendered on the server every time the page is served, so a form that has
 * since been closed, a booking page that has been deleted and a visitor who has
 * since signed in are all answered as they are now rather than as they were the
 * day somebody saved the page.
 */
import { useEffect, useState } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { registerBlockType } from '@wordpress/blocks';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	Notice,
	PanelBody,
	Placeholder,
	RangeControl,
	SelectControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
// The same block.json the server registers each block from, so the title, the
// category and the attributes are written down once.
import formBlock from '../../blocks/form/block.json';
import bookingBlock from '../../blocks/booking/block.json';
import loginBlock from '../../blocks/login/block.json';
import portalBlock from '../../blocks/portal-link/block.json';

type Kind = 'form' | 'booking';

interface Choice {
	uid: string;
	name: string;
	published: boolean;
}

/**
 * What can be embedded, asked once and shared by every block on the screen.
 *
 * The editor is one page and a post may hold several of these blocks; asking
 * once means the picker in the fourth one is not still loading while the first
 * has finished.
 */
let asked: Promise< Record< Kind, Choice[] > > | null = null;

function embeddable(): Promise< Record< Kind, Choice[] > > {
	if ( ! asked ) {
		asked = apiFetch< { data?: Record< Kind, Choice[] > } >( {
			path: '/cliezoo/v1/website/embeddable',
		} )
			.then( ( said ) => ( {
				form: said?.data?.form ?? [],
				booking: said?.data?.booking ?? [],
			} ) )
			.catch( () => ( { form: [], booking: [] } ) );
	}
	return asked;
}

/**
 * The picker, and what it has to say about the choice.
 *
 * @param root0                   Props.
 * @param root0.kind              form|booking.
 * @param root0.attributes        The block's attributes.
 * @param root0.setAttributes
 *                                Changes them.
 * @param root0.attributes.id
 * @param root0.attributes.title
 * @param root0.attributes.height
 */
function Choose( {
	kind,
	attributes,
	setAttributes,
}: {
	kind: Kind;
	attributes: { id?: string; title?: string; height?: number };
	setAttributes: ( next: Record< string, unknown > ) => void;
} ) {
	const [ list, setList ] = useState< Choice[] | null >( null );

	useEffect( () => {
		let alive = true;
		embeddable().then( ( all ) => {
			if ( alive ) {
				setList( all[ kind ] );
			}
		} );
		return () => {
			alive = false;
		};
	}, [ kind ] );

	const chosen = ( list ?? [] ).find( ( one ) => one.uid === attributes.id );
	const label =
		'booking' === kind
			? __( 'Booking page', 'cliezoo' )
			: __( 'Form', 'cliezoo' );

	return (
		<>
			<SelectControl
				__nextHasNoMarginBottom
				label={ label }
				value={ attributes.id ?? '' }
				options={ [
					{
						value: '',
						label:
							null === list
								? __( 'Loading…', 'cliezoo' )
								: __( 'Choose one…', 'cliezoo' ),
					},
					...( list ?? [] ).map( ( one ) => ( {
						value: one.uid,
						label: one.published
							? one.name
							: sprintf(
									/* translators: %s: the name of a form or booking page. */
									__( '%s — not published', 'cliezoo' ),
									one.name
								),
					} ) ),
				] }
				onChange={ ( id: string ) => setAttributes( { id } ) }
			/>
			{ null !== list && 0 === list.length && (
				<Notice status="warning" isDismissible={ false }>
					{ 'booking' === kind
						? __(
								'There are no booking pages here yet, or your role does not reach them.',
								'cliezoo'
							)
						: __(
								'There are no forms here yet, or your role does not reach them.',
								'cliezoo'
							) }
				</Notice>
			) }
			{ !! chosen && ! chosen.published && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'This one is not published, so nothing will appear on the page. Open it in Cliezoo and open it for answers — and if it has a passcode, take the passcode off: a passcode on something anybody can read protects nobody.',
						'cliezoo'
					) }
				</Notice>
			) }
			<TextControl
				__nextHasNoMarginBottom
				label={ __( 'What to call the frame', 'cliezoo' ) }
				help={ __(
					'Read out by a screen reader. Left empty it says what it is.',
					'cliezoo'
				) }
				value={ attributes.title ?? '' }
				onChange={ ( title: string ) => setAttributes( { title } ) }
			/>
			<RangeControl
				__nextHasNoMarginBottom
				label={ __( 'Height to start at', 'cliezoo' ) }
				help={ __(
					'It grows to fit once it has loaded; this is only how much room it takes while it is on its way.',
					'cliezoo'
				) }
				min={ 200 }
				max={ 1200 }
				step={ 20 }
				value={ attributes.height ?? 520 }
				onChange={ ( height?: number ) =>
					setAttributes( { height: height ?? 520 } )
				}
			/>
		</>
	);
}

/**
 * One of the two framed blocks.
 *
 * @param kind form|booking.
 */
function framed( kind: Kind ) {
	return function Edit( {
		attributes,
		setAttributes,
	}: {
		attributes: { id?: string; title?: string; height?: number };
		setAttributes: ( next: Record< string, unknown > ) => void;
	} ) {
		const [ list, setList ] = useState< Choice[] | null >( null );
		useEffect( () => {
			embeddable().then( ( all ) => setList( all[ kind ] ) );
		}, [] );
		const chosen = ( list ?? [] ).find(
			( one ) => one.uid === attributes.id
		);
		const name =
			'booking' === kind
				? __( 'Cliezoo booking page', 'cliezoo' )
				: __( 'Cliezoo form', 'cliezoo' );

		return (
			<div { ...useBlockProps() }>
				<InspectorControls>
					<PanelBody title={ name } initialOpen>
						<Choose
							kind={ kind }
							attributes={ attributes }
							setAttributes={ setAttributes }
						/>
					</PanelBody>
				</InspectorControls>
				{ /*
				 * The editor shows what it is and which one, not a working
				 * preview: a live form inside the editor is a form somebody
				 * can submit by accident while writing the page around it.
				 */ }
				<Placeholder
					label={ name }
					instructions={
						chosen
							? undefined
							: __(
									'Choose which one this is, in the block settings.',
									'cliezoo'
								)
					}
				>
					{ null === list && <Spinner /> }
					{ !! chosen && (
						<p>
							{ chosen.published
								? chosen.name
								: sprintf(
										/* translators: %s: the name of a form or booking page. */
										__( '%s — not published', 'cliezoo' ),
										chosen.name
									) }
						</p>
					) }
				</Placeholder>
			</div>
		);
	};
}

/**
 * The two link blocks: a label, and where it goes is not the editor's to
 * choose — the server knows whether whoever is reading is signed in.
 *
 * @param what     login|portal.
 * @param fallback What it says with no label of its own.
 */
function linking( what: 'login' | 'portal', fallback: string ) {
	return function Edit( {
		attributes,
		setAttributes,
	}: {
		attributes: { label?: string };
		setAttributes: ( next: Record< string, unknown > ) => void;
	} ) {
		return (
			<div { ...useBlockProps() }>
				<InspectorControls>
					<PanelBody title={ fallback } initialOpen>
						<TextControl
							__nextHasNoMarginBottom
							label={ __( 'Label', 'cliezoo' ) }
							help={
								'login' === what
									? __(
											'Left empty it says "Sign in", or "Open" and your studio’s name to somebody already signed in.',
											'cliezoo'
										)
									: __(
											'Left empty it says "Go to your portal", or "Client sign-in" to anybody who is not a client.',
											'cliezoo'
										)
							}
							value={ attributes.label ?? '' }
							onChange={ ( label: string ) =>
								setAttributes( { label } )
							}
						/>
					</PanelBody>
				</InspectorControls>
				<a
					className="cliezoo-link wp-element-button"
					href="#cliezoo-link"
					onClick={ ( event ) => event.preventDefault() }
				>
					{ attributes.label || fallback }
				</a>
			</div>
		);
	};
}

registerBlockType( formBlock, { edit: framed( 'form' ) } );
// Only where the server has booking pages (Cliezoo Pro).
if (
	( window as unknown as { cliezooBlocks?: { booking?: boolean } } )
		.cliezooBlocks?.booking
) {
	registerBlockType( bookingBlock, { edit: framed( 'booking' ) } );
}
registerBlockType( loginBlock, {
	edit: linking( 'login', __( 'Sign in', 'cliezoo' ) ),
} );
registerBlockType( portalBlock, {
	edit: linking( 'portal', __( 'Go to your portal', 'cliezoo' ) ),
} );
