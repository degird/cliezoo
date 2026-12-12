/**
 * Asking before an invoice is ended, and asking why.
 *
 * Three endings, each meaning something different about the money, so each
 * gets its own wording rather than one "are you sure". And each asks for a
 * reason, because "why is this £4,000 invoice void" is the question
 * somebody asks a year later and nobody remembers.
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { Button, Dialog, TextField } from '@cliezoo/ui';

export interface EndInvoiceWords {
	title: string;
	description: string;
	confirm: string;
}

/**
 * The dialog.
 *
 * @param root0         Props.
 * @param root0.words   What this ending is called and what it does.
 * @param root0.isOpen  Whether it is showing.
 * @param root0.onClose Called when it should close.
 * @param root0.onEnd   Called with the reason.
 */
export function EndInvoice( {
	words,
	isOpen,
	onClose,
	onEnd,
}: {
	words: EndInvoiceWords;
	isOpen: boolean;
	onClose: () => void;
	onEnd: ( why: string ) => void;
} ) {
	const [ why, setWhy ] = useState( '' );

	return (
		<Dialog
			isOpen={ isOpen }
			onOpenChange={ ( open: boolean ) => ! open && onClose() }
			title={ words.title }
			footer={ ( close ) => (
				<>
					<Button variant="ghost" onPress={ close }>
						{ __( 'Leave it alone', 'cliezoo' ) }
					</Button>
					<Button variant="primary" onPress={ () => onEnd( why ) }>
						{ words.confirm }
					</Button>
				</>
			) }
		>
			<div className="flex flex-col gap-3">
				<p className="text-sm text-muted">{ words.description }</p>
				<TextField
					label={ __( 'Why', 'cliezoo' ) }
					value={ why }
					onChange={ setWhy }
					description={ __(
						'Kept on the invoice, for whoever asks about it later.',
						'cliezoo'
					) }
				/>
			</div>
		</Dialog>
	);
}
