/**
 * Where an open form lives: its address, on a page, and on paper.
 *
 * An address that has to be copied out of a toast and pasted somewhere is an
 * address most people put in one place and never think about again. The three
 * ways a studio actually uses one are all here: the link, to paste into an
 * email or a bio; the shortcode, to put the form on a page of their own; and a
 * QR code, for a card, a poster or the back of a van.
 */
import { useId, useMemo } from 'react';
import { __ } from '@wordpress/i18n';
import { Link2, Printer } from 'lucide-react';
import qrcode from 'qrcode-generator';
import { api, useQuery } from '@cliezoo/data';
import { Button, RowHint, Skeleton, TextField } from '@cliezoo/ui';
import { copyText } from '../../packages/app/copy';

/**
 * The address, its shortcode and its QR code.
 *
 * @param root0      Props.
 * @param root0.uid  The form.
 * @param root0.kind Which kind of form it is.
 */
export function PutItSomewhere( { uid, kind }: { uid: string; kind: string } ) {
	const pageHintId = useId();
	const link = useQuery< { url?: string } >( {
		queryKey: [ 'forms', uid, 'link' ],
		queryFn: async () =>
			( await api.get< { url?: string } >( `/forms/${ uid }/link` ) )
				.data,
	} );
	const url = String( link.data?.url ?? '' );

	// Drawn here rather than fetched: a QR code is arithmetic on a string, and
	// asking a server — or worse, somebody else's server — to draw a picture of
	// a link would be sending that link somewhere it does not need to go.
	const qr = useMemo( () => {
		if ( ! url ) {
			return '';
		}
		const drawing = qrcode( 0, 'M' );
		drawing.addData( url );
		drawing.make();
		// Eight modules a cell: big enough to print on a card and still scan.
		return drawing.createDataURL( 8, 8 );
	}, [ url ] );

	// A questionnaire is asked of one named client, so it is never put on a
	// page anybody can read. Its address is the whole of how it is sent.
	const onAPage = 'questionnaire' !== kind;
	const shortcode = `[cliezoo_form id="${ uid }"]`;

	return (
		<section
			aria-label={ __( 'Where this form lives', 'cliezoo' ) }
			className="rounded-lg border border-line bg-surface p-4"
		>
			<h2 className="mb-2 text-sm font-semibold text-fg">
				{ __( 'Where this form lives', 'cliezoo' ) }
			</h2>
			{ link.isPending && <Skeleton className="h-24" /> }
			{ ! link.isPending && ! url && (
				<p className="text-sm text-muted">
					{ __(
						'It has no address yet. Open it for answers and one is made.',
						'cliezoo'
					) }
				</p>
			) }
			{ !! url && (
				<div className="flex flex-col gap-3">
					<div className="flex items-end gap-2">
						<TextField
							label={ __( 'Its address', 'cliezoo' ) }
							value={ url }
							isReadOnly
							className="flex-1"
						/>
						<Button
							icon={ <Link2 size={ 15 } aria-hidden="true" /> }
							onPress={ () =>
								copyText(
									url,
									__( 'Address copied.', 'cliezoo' )
								)
							}
						>
							{ __( 'Copy', 'cliezoo' ) }
						</Button>
					</div>

					{ onAPage && (
						<div className="flex items-end gap-2">
							<TextField
								label={ __(
									'On a page of your own',
									'cliezoo'
								) }
								value={ shortcode }
								isReadOnly
								className="flex-1"
								aria-describedby={ pageHintId }
							/>
							<Button
								onPress={ () =>
									copyText(
										shortcode,
										__( 'Shortcode copied.', 'cliezoo' )
									)
								}
							>
								{ __( 'Copy', 'cliezoo' ) }
							</Button>
						</div>
					) }
					{ onAPage && (
						<RowHint id={ pageHintId }>
							{ __(
								'Paste this into any page, or add the “Cliezoo form” block in the editor and pick this form.',
								'cliezoo'
							) }
						</RowHint>
					) }

					<div className="cz-print flex items-center gap-3">
						{ /*
						 * Drawn from the address, so it always points where the
						 * address points. The alt text says what it is rather
						 * than reading the address out: a screen reader has the
						 * address itself in the field above.
						 */ }
						<img
							src={ qr }
							alt={ __(
								'A QR code for this form’s address',
								'cliezoo'
							) }
							width={ 116 }
							height={ 116 }
							className="rounded border border-line bg-white p-1"
						/>
						<div className="flex flex-col items-start gap-2">
							<p className="text-xs text-muted">
								{ __(
									'For a card, a poster, or a window. A phone camera opens the form.',
									'cliezoo'
								) }
							</p>
							<Button
								size="sm"
								variant="ghost"
								icon={
									<Printer size={ 14 } aria-hidden="true" />
								}
								onPress={ () => window.print() }
								className="cz-no-print"
							>
								{ __( 'Print it', 'cliezoo' ) }
							</Button>
						</div>
					</div>
				</div>
			) }
		</section>
	);
}
