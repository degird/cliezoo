/**
 * The document as the client will see it, and on paper.
 *
 * Drawn by the very component the client's page uses, so a preview cannot
 * quietly flatter the document: if it looks right here it looks right there.
 * A draft carries the word DRAFT across it, because the most expensive
 * mistake in this part of the app is printing a draft and posting it.
 */
import { __ } from '@wordpress/i18n';
import { formatMoney } from '@cliezoo/data';
import {
	Drawn,
	type Block,
	type Facts,
} from '../../packages/app/documents/Drawn';

/** The page a document is laid out for; a size of its own is in millimetres. */
export type Page = {
	size?: string;
	landscape?: boolean;
	width?: number;
	height?: number;
};

/** How wide each page is, in millimetres, the long way and the short way. */
const SIZES: Record< string, [ number, number ] > = {
	a4: [ 210, 297 ],
	letter: [ 216, 279 ],
	legal: [ 216, 356 ],
};

/**
 * The preview.
 *
 * @param root0          Props.
 * @param root0.blocks   The blocks as they stand.
 * @param root0.currency What money its prices are in.
 * @param root0.total    What it comes to, in minor units.
 * @param root0.page     The page it is laid out for.
 * @param root0.footer   What runs along the bottom.
 * @param root0.terms    The terms, where it has any of its own.
 * @param root0.notes    The notes to the client, where it has any.
 * @param root0.draft    Whether it has still not gone out.
 * @param root0.facts    What a band names: the delivery date or turnaround.
 */
export function DocumentPreview( {
	blocks,
	currency,
	total,
	page,
	footer,
	terms,
	notes,
	draft,
	facts,
}: {
	facts?: Facts;
	blocks: Block[];
	currency: string;
	total: number;
	page?: Page;
	footer?: string;
	terms?: string;
	notes?: string;
	draft: boolean;
} ) {
	const [ short, long ] =
		'custom' === page?.size && page.width && page.height
			? [ page.width, page.height ]
			: ( SIZES[ String( page?.size ?? 'a4' ) ] ?? SIZES.a4 );
	const across = page?.landscape ? long : short;

	return (
		<div className="relative overflow-x-auto rounded-lg border border-line bg-surface p-4">
			<article
				className="cz-print mx-auto max-w-full"
				style={ { width: `${ across }mm` } }
				aria-label={ __( 'What the client will see', 'cliezoo' ) }
			>
				{ draft && (
					<p
						aria-hidden="true"
						className="pointer-events-none absolute inset-0 grid -rotate-12 place-items-center text-6xl font-black uppercase tracking-widest text-fg opacity-10"
					>
						{ __( 'Draft', 'cliezoo' ) }
					</p>
				) }

				{ blocks.map( ( block, at ) => (
					<Drawn
						key={ at }
						block={ block }
						money={ currency }
						facts={ { total, currency, ...facts } }
					/>
				) ) }

				{ total > 0 && (
					<p className="mt-6 border-t border-line pt-3 text-end text-sm font-semibold text-fg">
						{ formatMoney( total, currency ) }
					</p>
				) }

				{ !! notes && (
					<section className="mt-6 border-t border-line pt-3">
						<h3 className="text-xs font-semibold uppercase text-muted">
							{ __( 'Notes', 'cliezoo' ) }
						</h3>
						<p className="mt-1 whitespace-pre-line text-sm text-fg">
							{ notes }
						</p>
					</section>
				) }

				{ !! terms && (
					<section className="mt-6 border-t border-line pt-3">
						<h3 className="text-xs font-semibold uppercase text-muted">
							{ __( 'Terms', 'cliezoo' ) }
						</h3>
						<p className="mt-1 whitespace-pre-line text-xs text-muted">
							{ terms }
						</p>
					</section>
				) }

				{ !! footer && (
					<p className="mt-6 border-t border-line pt-2 text-center text-xs text-muted">
						{ footer }
					</p>
				) }

				{ ! blocks.length && (
					<p className="py-12 text-center text-sm text-muted">
						{ __(
							'Nothing written yet, so there is nothing to show a client.',
							'cliezoo'
						) }
					</p>
				) }
			</article>
		</div>
	);
}
