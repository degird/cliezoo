/**
 * The names an email can use, for what it is about, as chips that copy
 * themselves.
 *
 * The list is what Outbox::variables fills in: everybody's (the client, the
 * contact, the sender, the workspace), and the record's own — an invoice's
 * amount and how late it is, a deal's value. A name the server does not fill
 * is not offered, so nothing typed from here goes out as braces.
 */
import { __ } from '@wordpress/i18n';
import { Copy } from 'lucide-react';
import { copyText } from '../../packages/app/copy';

const EVERYBODY = [
	'contact.first_name',
	'contact.name',
	'client.name',
	'sender.name',
	'sender.email',
	'workspace.name',
];

const BY_KIND: Record< string, string[] > = {
	invoices: [
		'invoice.number',
		'invoice.amount',
		'invoice.due',
		'invoice.due_date',
		'invoice.days_overdue',
	],
	documents: [
		'document.name',
		'document.number',
		'document.value',
		'document.expires',
	],
	deals: [ 'deal.name', 'deal.value' ],
	projects: [ 'project.name', 'project.due_date' ],
};

/**
 * The chips.
 *
 * @param root0       Props.
 * @param root0.about What the email is about (an entity name), if anything.
 */
export function EmailVariables( { about = '' }: { about?: string } ) {
	const names = [ ...( BY_KIND[ about ] ?? [] ), ...EVERYBODY ];
	return (
		<div className="flex flex-col gap-2">
			<p className="text-xs text-muted">
				{ __(
					'Filled in when it goes. Press one to copy it, then paste it where it belongs.',
					'cliezoo'
				) }
			</p>
			<ul
				className="flex flex-wrap gap-1.5"
				aria-label={ __( 'What an email can fill in', 'cliezoo' ) }
			>
				{ names.map( ( name ) => (
					<li key={ name }>
						<button
							type="button"
							onClick={ () =>
								copyText(
									`{{${ name }}}`,
									__(
										'Copied. Paste it into the email.',
										'cliezoo'
									)
								)
							}
							className="inline-flex items-center gap-1 rounded border border-line bg-sunken px-2 py-0.5 font-mono text-xs text-fg hover:border-accent"
						>
							<Copy size={ 12 } aria-hidden="true" />
							{ `{{${ name }}}` }
						</button>
					</li>
				) ) }
			</ul>
		</div>
	);
}
