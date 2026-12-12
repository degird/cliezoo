/**
 * What a message says, shown.
 *
 * The server already keeps only the tags a message may have. This cleans
 * it again on the way in to the page, because a body is text other people
 * wrote and the page is where it would do harm; the two lists are the same
 * list. A comment written before the composer existed is plain text and is
 * shown as the text it is.
 */
import { cx } from '@cliezoo/ui';
import { SafeHtml } from '../SafeHtml';
import { isHtml } from './markdown';

const ATTRS = [ 'href', 'target', 'rel', 'start', 'data-mention', 'data-id' ];

const TAGS = [
	'p',
	'br',
	'strong',
	'b',
	'em',
	'i',
	's',
	'del',
	'u',
	'code',
	'pre',
	'blockquote',
	'ul',
	'ol',
	'li',
	'h1',
	'h2',
	'h3',
	'h4',
	'h5',
	'h6',
	'hr',
	'a',
	'span',
	'mark',
];

/** The look of the few tags a message has. */
const PROSE = cx(
	'break-words text-sm text-fg',
	'[&_p+p]:mt-2 [&_p]:leading-relaxed',
	'[&_a]:text-accent-fg [&_a]:underline',
	'[&_ul]:my-1 [&_ul]:list-disc [&_ul]:ps-5 [&_ol]:my-1 [&_ol]:list-decimal [&_ol]:ps-5',
	'[&_blockquote]:my-1 [&_blockquote]:border-s-2 [&_blockquote]:border-line-strong [&_blockquote]:ps-3 [&_blockquote]:text-muted',
	'[&_code]:rounded [&_code]:bg-sunken [&_code]:px-1 [&_code]:text-[0.85em]',
	'[&_pre]:my-1 [&_pre]:overflow-x-auto [&_pre]:rounded [&_pre]:bg-sunken [&_pre]:p-2 [&_pre_code]:bg-transparent [&_pre_code]:p-0',
	'[&_h3]:font-semibold [&_h4]:font-semibold [&_h5]:font-semibold',
	'[&_hr]:my-2 [&_hr]:border-line',
	'[&_[data-mention]]:rounded [&_[data-mention]]:bg-accent-subtle [&_[data-mention]]:px-1 [&_[data-mention]]:font-medium [&_[data-mention]]:text-accent-fg'
);

/**
 * A body's pictures given the addresses the record signed for them, and
 * any other address taken off: a picture is never fetched from somewhere a
 * writer chose.
 *
 * @param body     HTML.
 * @param pictures File uid => signed address.
 */
export function withPictures(
	body: string,
	pictures: Record< string, string >
): string {
	return body
		.replace( /(<img\b[^>]*?)\ssrc="[^"]*"/gi, '$1' )
		.replace(
			/<img\b([^>]*?)data-file="([0-9A-HJKMNP-TV-Z]{26})"/gi,
			( match, before: string, uid: string ) =>
				pictures[ uid ]
					? `<img${ before }src="${ pictures[ uid ]
							.replace( /&/g, '&amp;' )
							.replace( /"/g, '&quot;' ) }" data-file="${ uid }"`
					: match
		);
}

export function MessageBody( {
	body,
	className,
	pictures,
}: {
	body: string;
	className?: string;
	/** Signed addresses of the record's own pictures (C-0327). */
	pictures?: Record< string, string >;
} ) {
	if ( ! isHtml( body ) ) {
		return (
			<p className={ cx( 'whitespace-pre-wrap', PROSE, className ) }>
				{ body }
			</p>
		);
	}
	if ( pictures ) {
		return (
			<SafeHtml
				html={ withPictures( body, pictures ) }
				tags={ [ ...TAGS, 'img' ] }
				attrs={ [ ...ATTRS, 'src', 'alt', 'data-file' ] }
				className={ cx(
					PROSE,
					'[&_img]:max-w-full [&_img]:rounded',
					className
				) }
			/>
		);
	}
	return (
		<SafeHtml
			html={ body }
			tags={ TAGS }
			attrs={ ATTRS }
			className={ cx( PROSE, className ) }
		/>
	);
}
