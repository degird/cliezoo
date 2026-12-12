/**
 * The three ways somebody signs: typing, drawing, or an image of their mark.
 *
 * The name is asked for whichever way it is, and that is deliberate. What a
 * signature has to prove is that *this person* agreed, and the record of that
 * is the name they signed with, the address their own link went to, and the
 * fingerprint of the words they were shown. The picture is the part everybody
 * thinks of and the least of it — a scribble proves nothing about whose hand
 * made it, which is why one is never accepted instead of a name.
 *
 * Typing is the way this page offers first, and not only because it is
 * simplest: a canvas cannot be used with a keyboard, and a page that made
 * drawing the only way to sign would be a page some people cannot sign at all.
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';

export type Way = 'typed' | 'drawn' | 'uploaded';

/** The most an image of a signature may weigh, to match the server's limit. */
const MOST = 150000;

const WAYS = (): Array< { id: Way; label: string } > => [
	{ id: 'typed', label: __( 'Type it', 'cliezoo' ) },
	{ id: 'drawn', label: __( 'Draw it', 'cliezoo' ) },
	{ id: 'uploaded', label: __( 'Upload an image of it', 'cliezoo' ) },
];

const FIELD =
	'mt-1 w-full rounded border border-line-strong bg-bg px-3 py-2 text-sm text-fg';

/**
 * A canvas somebody draws their signature on.
 *
 * @param root0        Props.
 * @param root0.onMark Called with a PNG data URL, or '' once it is cleared.
 */
function Pad( { onMark }: { onMark: ( mark: string ) => void } ) {
	const canvas = useRef< HTMLCanvasElement | null >( null );
	const drawing = useRef( false );
	const drew = useRef( false );
	const [ anything, setAnything ] = useState( false );

	// Sized to the space it is given, at the screen's own pixel density: a
	// signature drawn on a blurry canvas is a blurry signature for ever.
	useEffect( () => {
		const element = canvas.current;
		if ( ! element ) {
			return;
		}
		const ratio = Math.min( window.devicePixelRatio || 1, 3 );
		const box = element.getBoundingClientRect();
		element.width = Math.round( box.width * ratio );
		element.height = Math.round( box.height * ratio );
		const brush = element.getContext( '2d' );
		if ( brush ) {
			brush.scale( ratio, ratio );
			brush.lineWidth = 2;
			brush.lineCap = 'round';
			brush.lineJoin = 'round';
			brush.strokeStyle = '#0f172a';
		}
	}, [] );

	const at = ( event: React.PointerEvent< HTMLCanvasElement > ) => {
		const box = event.currentTarget.getBoundingClientRect();
		return { x: event.clientX - box.left, y: event.clientY - box.top };
	};

	const brushOf = () => canvas.current?.getContext( '2d' ) ?? null;

	const start = ( event: React.PointerEvent< HTMLCanvasElement > ) => {
		const brush = brushOf();
		if ( ! brush ) {
			return;
		}
		drawing.current = true;
		// Captured, so a stroke that leaves the canvas still ends properly
		// rather than leaving the pad thinking a finger is still down. A
		// browser that will not capture is a browser somebody can still sign
		// in, so it is asked for after the stroke has started and never
		// allowed to stop it.
		try {
			event.currentTarget.setPointerCapture( event.pointerId );
		} catch {
			// Nothing to do: the stroke works, it just ends at the edge.
		}
		const { x, y } = at( event );
		brush.beginPath();
		brush.moveTo( x, y );
	};

	const move = ( event: React.PointerEvent< HTMLCanvasElement > ) => {
		const brush = brushOf();
		if ( ! drawing.current || ! brush ) {
			return;
		}
		const { x, y } = at( event );
		brush.lineTo( x, y );
		brush.stroke();
		drew.current = true;
		setAnything( true );
	};

	const stop = () => {
		if ( ! drawing.current ) {
			return;
		}
		drawing.current = false;
		// A tap with no movement is not a signature, so nothing is sent for it.
		onMark(
			drew.current
				? ( canvas.current?.toDataURL( 'image/png' ) ?? '' )
				: ''
		);
	};

	const clear = useCallback( () => {
		const element = canvas.current;
		const brush = brushOf();
		if ( element && brush ) {
			brush.clearRect( 0, 0, element.width, element.height );
		}
		drew.current = false;
		setAnything( false );
		onMark( '' );
	}, [ onMark ] );

	return (
		<div className="mt-1">
			<canvas
				ref={ canvas }
				aria-label={ __( 'Draw your signature here', 'cliezoo' ) }
				className="h-32 w-full touch-none rounded border border-line-strong bg-white"
				onPointerDown={ start }
				onPointerMove={ move }
				onPointerUp={ stop }
				onPointerCancel={ stop }
			/>
			<div className="mt-1 flex items-center justify-between gap-2">
				<p className="text-xs text-muted">
					{ __(
						'Use a finger, a stylus or the mouse. If that is awkward, type your name instead — it signs just the same.',
						'cliezoo'
					) }
				</p>
				<button
					type="button"
					onClick={ clear }
					disabled={ ! anything }
					className="shrink-0 rounded border border-line-strong px-2 py-1 text-xs text-fg disabled:opacity-60"
				>
					{ __( 'Start again', 'cliezoo' ) }
				</button>
			</div>
		</div>
	);
}

/**
 * Choosing an image of a signature from the device.
 *
 * @param root0        Props.
 * @param root0.mark   The image so far.
 * @param root0.onMark Called with a data URL, or '' when it is taken off.
 */
function Choose( {
	mark,
	onMark,
}: {
	mark: string;
	onMark: ( mark: string ) => void;
} ) {
	const [ wrong, setWrong ] = useState( '' );

	const take = ( file: File | null ) => {
		setWrong( '' );
		if ( ! file ) {
			onMark( '' );
			return;
		}
		if ( ! [ 'image/png', 'image/jpeg' ].includes( file.type ) ) {
			setWrong(
				__( 'That has to be a PNG or a JPEG image.', 'cliezoo' )
			);
			onMark( '' );
			return;
		}
		// Checked here as well as on the server, so somebody with a photograph
		// straight off a phone is told before they wait for an upload.
		if ( file.size > MOST ) {
			setWrong(
				__(
					'That image is too large. Under 150 KB is plenty for a signature.',
					'cliezoo'
				)
			);
			onMark( '' );
			return;
		}
		const reader = new FileReader();
		reader.onload = () => onMark( String( reader.result ?? '' ) );
		reader.onerror = () => {
			setWrong( __( 'That file could not be read.', 'cliezoo' ) );
			onMark( '' );
		};
		reader.readAsDataURL( file );
	};

	return (
		<div className="mt-1">
			<input
				type="file"
				accept="image/png,image/jpeg"
				aria-label={ __( 'An image of your signature', 'cliezoo' ) }
				onChange={ ( event ) =>
					take( event.target.files?.[ 0 ] ?? null )
				}
				className="block w-full text-sm text-fg"
			/>
			{ '' !== wrong && (
				<p role="alert" className="mt-1 text-xs text-danger">
					{ wrong }
				</p>
			) }
			{ '' !== mark && '' === wrong && (
				<img
					src={ mark }
					alt={ __( 'The signature image you chose', 'cliezoo' ) }
					className="mt-2 max-h-24 rounded border border-line bg-white p-1"
				/>
			) }
		</div>
	);
}

/**
 * How this person is signing, and with what.
 *
 * @param root0        Props.
 * @param root0.name   The name being signed with.
 * @param root0.onName Changes it.
 * @param root0.way    typed, drawn or uploaded.
 * @param root0.onWay  Changes it.
 * @param root0.mark   The drawing or image, for the two ways that have one.
 * @param root0.onMark Changes it.
 */
export function SignHere( {
	name,
	onName,
	way,
	onWay,
	mark,
	onMark,
}: {
	name: string;
	onName: ( name: string ) => void;
	way: Way;
	onWay: ( way: Way ) => void;
	mark: string;
	onMark: ( mark: string ) => void;
} ) {
	return (
		<>
			<label
				className="mt-3 block text-sm text-muted"
				htmlFor="cliezoo-name"
			>
				{ __( 'The name you are signing with', 'cliezoo' ) }
			</label>
			<input
				id="cliezoo-name"
				value={ name }
				onChange={ ( event ) => onName( event.target.value ) }
				className={ FIELD }
			/>

			<fieldset className="mt-3">
				<legend className="text-sm text-muted">
					{ __( 'How you would like to sign', 'cliezoo' ) }
				</legend>
				<div className="mt-1 flex flex-wrap gap-4">
					{ WAYS().map( ( one ) => (
						<span
							key={ one.id }
							className="flex items-center gap-2 text-sm text-fg"
						>
							<input
								type="radio"
								id={ `cliezoo-way-${ one.id }` }
								name="cliezoo-way"
								value={ one.id }
								checked={ way === one.id }
								onChange={ () => {
									onWay( one.id );
									// Each way keeps its own mark, so
									// switching never signs with the last one.
									onMark( '' );
								} }
							/>
							<label htmlFor={ `cliezoo-way-${ one.id }` }>
								{ one.label }
							</label>
						</span>
					) ) }
				</div>
			</fieldset>

			{ 'typed' === way && (
				<p className="mt-2 text-xs text-muted">
					{ __(
						'Your name, typed by you, is your signature. It is recorded with the moment, the link it was signed from and a fingerprint of the words you were shown.',
						'cliezoo'
					) }
				</p>
			) }
			{ 'drawn' === way && <Pad onMark={ onMark } /> }
			{ 'uploaded' === way && <Choose mark={ mark } onMark={ onMark } /> }
		</>
	);
}

/**
 * Whether this is enough to sign with.
 *
 * @param name The name.
 * @param way  How.
 * @param mark The drawing or image.
 */
export function readyToSign( name: string, way: Way, mark: string ): boolean {
	return '' !== name.trim() && ( 'typed' === way || '' !== mark );
}
