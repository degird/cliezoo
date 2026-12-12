/**
 * The editor for a document's text block: what RichText.php keeps, and
 * nothing it would throw away. Superscript, subscript, alignment and indent
 * are written here rather than added as packages — each is a few lines.
 */
import {
	Extension,
	Mark,
	mergeAttributes,
	type CommandProps,
} from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import {
	Color,
	FontFamily,
	FontSize,
	TextStyle,
} from '@tiptap/extension-text-style';

declare module '@tiptap/core' {
	interface Commands< ReturnType > {
		scripts: {
			toggleSuperscript: () => ReturnType;
			toggleSubscript: () => ReturnType;
		};
		layout: {
			setAlign: ( align: string | null ) => ReturnType;
			indent: ( by: number ) => ReturnType;
		};
	}
}

/**
 * A mark drawn as one element, which the other of the pair turns off.
 *
 * @param name  Its name.
 * @param tag   Its element.
 * @param other The mark it excludes.
 */
function script( name: string, tag: string, other: string ) {
	return Mark.create( {
		name,
		excludes: other,
		parseHTML: () => [ { tag } ],
		renderHTML: ( { HTMLAttributes } ) => [
			tag,
			mergeAttributes( HTMLAttributes ),
			0,
		],
	} );
}

const Superscript = script( 'superscript', 'sup', 'subscript' ).extend( {
	addCommands() {
		return {
			toggleSuperscript:
				() =>
				( { commands }: CommandProps ) =>
					commands.toggleMark( 'superscript' ),
		} as never;
	},
} );

const Subscript = script( 'subscript', 'sub', 'superscript' ).extend( {
	addCommands() {
		return {
			toggleSubscript:
				() =>
				( { commands }: CommandProps ) =>
					commands.toggleMark( 'subscript' ),
		} as never;
	},
} );

/** A paragraph's alignment and indent, kept as attributes. */
const Layout = Extension.create( {
	name: 'layout',
	addGlobalAttributes() {
		return [
			{
				types: [ 'paragraph' ],
				attributes: {
					textAlign: {
						default: null,
						parseHTML: ( element ) =>
							element.style.textAlign || null,
						renderHTML: ( attrs ) =>
							attrs.textAlign
								? { style: `text-align: ${ attrs.textAlign }` }
								: {},
					},
					indent: {
						default: 0,
						parseHTML: () => 0,
						renderHTML: ( attrs ) =>
							attrs.indent
								? {
										style: `margin-inline-start: ${
											Number( attrs.indent ) * 1.5
										}em`,
									}
								: {},
					},
				},
			},
		];
	},
	addCommands() {
		return {
			setAlign:
				( align: string | null ) =>
				( { commands }: CommandProps ) =>
					commands.updateAttributes( 'paragraph', {
						textAlign: align,
					} ),
			indent:
				( by: number ) =>
				( { editor, commands }: CommandProps ) => {
					// In a list, a step in or out of the list; elsewhere the
					// paragraph's own indent, up to six steps.
					if ( editor.isActive( 'listItem' ) ) {
						return by > 0
							? commands.sinkListItem( 'listItem' )
							: commands.liftListItem( 'listItem' );
					}
					const now = Number(
						editor.getAttributes( 'paragraph' ).indent ?? 0
					);
					return commands.updateAttributes( 'paragraph', {
						indent: Math.max( 0, Math.min( 6, now + by ) ),
					} );
				},
		} as never;
	},
} );

/**
 * The extensions for one text block.
 */
export function documentExtensions() {
	return [
		StarterKit.configure( {
			heading: false,
			blockquote: false,
			codeBlock: false,
			horizontalRule: false,
			dropcursor: false,
			link: {
				openOnClick: false,
				autolink: true,
				defaultProtocol: 'https',
				protocols: [ 'mailto' ],
				HTMLAttributes: { rel: 'noopener noreferrer', target: null },
			},
		} ),
		TextStyle,
		Color,
		FontSize,
		FontFamily,
		Superscript,
		Subscript,
		Layout,
	];
}
