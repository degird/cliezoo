/**
 * A doc to Markdown and back.
 *
 * Export writes what Markdown can say — headings, lists, checklists,
 * quotes, code, tables, links and the common emphasis — and turns the
 * blocks it cannot (callouts, toggles, columns, embeds) into the nearest
 * thing that still reads well. Import reads the same subset. Both run in
 * the browser: nothing about a doc needs the server to change format.
 */
import type { DocNode } from './bits';

type Mark = NonNullable< DocNode[ 'marks' ] >[ number ];

/* ------------------------------------------------------------------ */
/* Export                                                              */
/* ------------------------------------------------------------------ */

const ESCAPE = /([\\`*_[\]#|<>~])/g;

/**
 * One run of text with its marks.
 *
 * @param node A text node.
 */
function textOf( node: DocNode ): string {
	let text = ( node.text ?? '' ).replace( ESCAPE, '\\$1' );
	const marks = node.marks ?? [];
	const has = ( type: string ) => marks.some( ( one ) => one.type === type );
	if ( has( 'code' ) ) {
		const raw = node.text ?? '';
		text = raw.includes( '`' ) ? '`` ' + raw + ' ``' : '`' + raw + '`';
	}
	if ( has( 'bold' ) ) {
		text = `**${ text }**`;
	}
	if ( has( 'italic' ) ) {
		text = `*${ text }*`;
	}
	if ( has( 'strike' ) ) {
		text = `~~${ text }~~`;
	}
	const link = marks.find( ( one ) => one.type === 'link' );
	if ( link?.attrs?.href ) {
		text = `[${ text }](${ String( link.attrs.href ).replace(
			/[()\s]/g,
			encodeURIComponent
		) })`;
	}
	return text;
}

/**
 * The inline content of a block, on one line.
 *
 * @param node A block.
 */
function inlineOf( node: DocNode ): string {
	return ( node.content ?? [] )
		.map( ( child ) => {
			switch ( child.type ) {
				case 'text':
					return textOf( child );
				case 'hardBreak':
					return '  \n';
				case 'mention':
					return '@' + String( child.attrs?.label ?? '' );
				default:
					return inlineOf( child );
			}
		} )
		.join( '' );
}

/**
 * Indents every line after the first.
 *
 * @param text   Text.
 * @param spaces By how much.
 */
function hang( text: string, spaces: number ): string {
	const pad = ' '.repeat( spaces );
	return text
		.split( '\n' )
		.map( ( line, i ) => ( 0 === i || '' === line ? line : pad + line ) )
		.join( '\n' );
}

/**
 * Blocks, separated by blank lines.
 *
 * @param nodes Blocks.
 */
function blocksOf( nodes: DocNode[] | undefined ): string {
	return ( nodes ?? [] )
		.map( blockOf )
		.filter( ( one ) => '' !== one )
		.join( '\n\n' );
}

/**
 * One block.
 *
 * @param node A block.
 */
function blockOf( node: DocNode ): string {
	const attrs = node.attrs ?? {};
	switch ( node.type ) {
		case 'paragraph':
			return inlineOf( node );
		case 'heading':
			return (
				'#'.repeat( Math.min( 6, Number( attrs.level ) || 1 ) ) +
				' ' +
				inlineOf( node )
			);
		case 'blockquote':
			return blocksOf( node.content )
				.split( '\n' )
				.map( ( line ) => ( '' === line ? '>' : '> ' + line ) )
				.join( '\n' );
		case 'bulletList':
			return ( node.content ?? [] )
				.map( ( item ) => '- ' + hang( listItem( item ), 2 ) )
				.join( '\n' );
		case 'orderedList': {
			const start = Number( attrs.start ) || 1;
			return ( node.content ?? [] )
				.map( ( item, i ) => {
					const marker = `${ start + i }. `;
					return marker + hang( listItem( item ), marker.length );
				} )
				.join( '\n' );
		}
		case 'taskList':
			return ( node.content ?? [] )
				.map(
					( item ) =>
						`- [${ item.attrs?.checked ? 'x' : ' ' }] ` +
						hang( listItem( item ), 2 )
				)
				.join( '\n' );
		case 'codeBlock': {
			const code = ( node.content ?? [] )
				.map( ( one ) => one.text ?? '' )
				.join( '' );
			const fence = code.includes( '```' ) ? '~~~' : '```';
			return `${ fence }${ String( attrs.language ?? '' ) }\n${ code }\n${ fence }`;
		}
		case 'horizontalRule':
			return '---';
		case 'table':
			return tableOf( node );
		case 'callout':
			return blocksOf( node.content )
				.split( '\n' )
				.map( ( line, i ) =>
					0 === i
						? `> [!${ String( attrs.tone ?? 'note' ).toUpperCase() }]\n> ${ line }`
						: '> ' + line
				)
				.join( '\n' );
		case 'details': {
			const summary = ( node.content ?? [] ).find(
				( one ) => one.type === 'detailsSummary'
			);
			const body = ( node.content ?? [] ).find(
				( one ) => one.type === 'detailsContent'
			);
			return (
				'**' +
				( summary ? inlineOf( summary ) : '' ) +
				'**\n\n' +
				blocksOf( body?.content )
			);
		}
		case 'columns':
			return ( node.content ?? [] )
				.map( ( column ) => blocksOf( column.content ) )
				.join( '\n\n' );
		case 'media':
			return attrs.caption || attrs.name
				? `*${ String( attrs.caption || attrs.name ) }*`
				: '';
		case 'embed':
			return `<${ String( attrs.url ?? '' ) }>`;
		case 'button':
			return attrs.href
				? `[${ String( attrs.label ?? '' ) }](${ String( attrs.href ) })`
				: '';
		default:
			return node.content ? blocksOf( node.content ) : '';
	}
}

/**
 * A list item's blocks.
 *
 * @param item A list item.
 */
function listItem( item: DocNode ): string {
	return ( item.content ?? [] )
		.map( ( child ) => blockOf( child ) )
		.join( '\n' );
}

/**
 * A table, as a pipe table with the first row as its header.
 *
 * @param node A table.
 */
function tableOf( node: DocNode ): string {
	const rows = ( node.content ?? [] ).map( ( row ) =>
		( row.content ?? [] ).map( ( cell ) =>
			( cell.content ?? [] )
				.map( inlineOf )
				.join( ' ' )
				.replace( /\n/g, ' ' )
		)
	);
	if ( ! rows.length ) {
		return '';
	}
	const width = Math.max( ...rows.map( ( row ) => row.length ) );
	const line = ( row: string[] ) =>
		'| ' +
		Array.from( { length: width }, ( _, i ) => row[ i ] ?? '' ).join(
			' | '
		) +
		' |';
	return [
		line( rows[ 0 ] ),
		line( Array( width ).fill( '---' ) ),
		...rows.slice( 1 ).map( line ),
	].join( '\n' );
}

/**
 * A doc as Markdown, with its title as the first heading.
 *
 * @param title The doc's title.
 * @param doc   Its blocks.
 */
export function toMarkdown( title: string, doc: DocNode | null | undefined ) {
	const body = doc ? blocksOf( doc.content ) : '';
	return ( title ? `# ${ title }\n\n` : '' ) + body + '\n';
}

/* ------------------------------------------------------------------ */
/* Import                                                              */
/* ------------------------------------------------------------------ */

const text = ( value: string, marks: Mark[] = [] ): DocNode =>
	marks.length
		? { type: 'text', text: value, marks }
		: { type: 'text', text: value };

/**
 * Inline Markdown as text nodes with marks.
 *
 * @param source The line.
 * @param marks  Marks already in force.
 */
export function parseInline( source: string, marks: Mark[] = [] ): DocNode[] {
	const out: DocNode[] = [];
	let rest = source;
	let plain = '';
	const flush = () => {
		if ( plain ) {
			out.push( text( plain, marks ) );
			plain = '';
		}
	};
	const rules: Array< [ RegExp, ( m: RegExpExecArray ) => DocNode[] ] > = [
		[ /^\\([\\`*_[\]#|<>~])/, ( m ) => [ text( m[ 1 ], marks ) ] ],
		[
			/^``\s?([\s\S]+?)\s?``|^`([^`]+)`/,
			( m ) => [
				text( m[ 1 ] ?? m[ 2 ], [ ...marks, { type: 'code' } ] ),
			],
		],
		[
			/^\*\*(?=\S)([\s\S]+?)\*\*/,
			( m ) => parseInline( m[ 1 ], [ ...marks, { type: 'bold' } ] ),
		],
		[
			/^__(?=\S)([\s\S]+?)__/,
			( m ) => parseInline( m[ 1 ], [ ...marks, { type: 'bold' } ] ),
		],
		[
			/^~~(?=\S)([\s\S]+?)~~/,
			( m ) => parseInline( m[ 1 ], [ ...marks, { type: 'strike' } ] ),
		],
		[
			/^\*(?=\S)([^*]+?)\*/,
			( m ) => parseInline( m[ 1 ], [ ...marks, { type: 'italic' } ] ),
		],
		[
			/^_(?=\S)([^_]+?)_(?![A-Za-z0-9])/,
			( m ) => parseInline( m[ 1 ], [ ...marks, { type: 'italic' } ] ),
		],
		[
			/^\[([^\]]+)\]\(([^)\s]+)\)/,
			( m ) =>
				parseInline( m[ 1 ], [
					...marks,
					{ type: 'link', attrs: { href: m[ 2 ] } },
				] ),
		],
		[
			/^<(https?:\/\/[^>\s]+)>/,
			( m ) => [
				text( m[ 1 ], [
					...marks,
					{ type: 'link', attrs: { href: m[ 1 ] } },
				] ),
			],
		],
	];
	while ( rest ) {
		let matched = false;
		// Emphasis opens only at the start of a word, so "snake_case" and
		// "2*3*4" stay what they are.
		const atWordStart = ! /[A-Za-z0-9]$/.test( plain );
		for ( const [ pattern, make ] of rules ) {
			if (
				! atWordStart &&
				( pattern.source.startsWith( '^_' ) ||
					pattern.source.startsWith( '^\\*(' ) )
			) {
				continue;
			}
			const found = pattern.exec( rest );
			if ( found ) {
				flush();
				out.push( ...make( found ) );
				rest = rest.slice( found[ 0 ].length );
				matched = true;
				break;
			}
		}
		if ( ! matched ) {
			plain += rest[ 0 ];
			rest = rest.slice( 1 );
		}
	}
	flush();
	return merge( out );
}

/**
 * Joins neighbouring runs of text that carry the same marks.
 *
 * @param nodes Inline nodes.
 */
function merge( nodes: DocNode[] ): DocNode[] {
	const out: DocNode[] = [];
	for ( const node of nodes ) {
		const last = out[ out.length - 1 ];
		if (
			last?.type === 'text' &&
			node.type === 'text' &&
			JSON.stringify( last.marks ?? [] ) ===
				JSON.stringify( node.marks ?? [] )
		) {
			out[ out.length - 1 ] = {
				...last,
				text: ( last.text ?? '' ) + ( node.text ?? '' ),
			};
		} else {
			out.push( node );
		}
	}
	return out;
}

const paragraph = ( source: string ): DocNode => {
	const content = parseInline( source.trim() );
	return content.length
		? { type: 'paragraph', content }
		: { type: 'paragraph' };
};

const LIST = /^(\s*)([-*+]|\d+[.)])\s+(\[[ xX]\]\s+)?(.*)$/;

/**
 * Consecutive list lines, nested by indentation.
 *
 * @param lines The list's lines.
 */
function parseList( lines: string[] ): DocNode {
	const first = LIST.exec( lines[ 0 ] ) as RegExpExecArray;
	const indent = first[ 1 ].length;
	const tasks = !! first[ 3 ];
	const items: DocNode[] = [];
	let i = 0;
	while ( i < lines.length ) {
		const found = LIST.exec( lines[ i ] );
		if ( ! found || found[ 1 ].length !== indent ) {
			i++;
			continue;
		}
		const nested: string[] = [];
		let j = i + 1;
		while ( j < lines.length ) {
			const deeper = /^(\s*)/.exec( lines[ j ] )?.[ 1 ].length ?? 0;
			if ( deeper <= indent && LIST.test( lines[ j ] ) ) {
				break;
			}
			nested.push( lines[ j ] );
			j++;
		}
		// Lines under an item, before any list inside it, carry on its text.
		const more: string[] = [];
		for ( const one of nested ) {
			if ( LIST.test( one ) ) {
				break;
			}
			if ( one.trim() ) {
				more.push( one.trim() );
			}
		}
		const content: DocNode[] = [
			paragraph( [ found[ 4 ], ...more ].join( ' ' ) ),
		];
		const sub = nested.filter( ( one ) => LIST.test( one ) );
		if ( sub.length ) {
			content.push( parseList( sub ) );
		}
		items.push(
			tasks
				? {
						type: 'taskItem',
						attrs: { checked: /x/i.test( found[ 3 ] ?? '' ) },
						content,
					}
				: { type: 'listItem', content }
		);
		i = j;
	}
	if ( tasks ) {
		return { type: 'taskList', content: items };
	}
	if ( /\d/.test( first[ 2 ] ) ) {
		const start = parseInt( first[ 2 ], 10 ) || 1;
		return {
			type: 'orderedList',
			...( 1 !== start ? { attrs: { start } } : {} ),
			content: items,
		};
	}
	return { type: 'bulletList', content: items };
}

/**
 * The cells of one pipe-table row.
 *
 * @param line The row.
 */
function cells( line: string ): string[] {
	return line
		.trim()
		.replace( /^\|/, '' )
		.replace( /\|$/, '' )
		.split( /(?<!\\)\|/ )
		.map( ( one ) => one.trim().replace( /\\\|/g, '|' ) );
}

/**
 * Markdown as a doc's blocks.
 *
 * @param source Markdown.
 * @return The doc, and the title when it starts with a top-level heading.
 */
export function fromMarkdown( source: string ): {
	title: string;
	doc: DocNode;
} {
	const lines = source.replace( /\r\n?/g, '\n' ).split( '\n' );
	const blocks: DocNode[] = [];
	let title = '';
	let i = 0;
	while ( i < lines.length ) {
		const line = lines[ i ];
		if ( '' === line.trim() ) {
			i++;
			continue;
		}
		// Any line opening with three or more backticks or tildes starts code,
		// whatever follows the language (a title, attributes).
		const fence = /^\s*(`{3,}|~{3,})\s*([\w+#-]*)/.exec( line );
		if ( fence ) {
			const code: string[] = [];
			i++;
			while (
				i < lines.length &&
				! lines[ i ].trim().startsWith( fence[ 1 ] )
			) {
				code.push( lines[ i ] );
				i++;
			}
			i++;
			blocks.push( {
				type: 'codeBlock',
				...( fence[ 2 ]
					? { attrs: { language: fence[ 2 ].toLowerCase() } }
					: {} ),
				...( code.length
					? { content: [ text( code.join( '\n' ) ) ] }
					: {} ),
			} );
			continue;
		}
		const heading = /^(#{1,6})\s+(.*?)\s*#*\s*$/.exec( line );
		if ( heading ) {
			if ( 1 === heading[ 1 ].length && ! title && ! blocks.length ) {
				title = heading[ 2 ];
			} else {
				blocks.push( {
					type: 'heading',
					attrs: { level: Math.min( 6, heading[ 1 ].length ) },
					content: parseInline( heading[ 2 ] ),
				} );
			}
			i++;
			continue;
		}
		if ( /^\s*([-*_])(\s*\1){2,}\s*$/.test( line ) ) {
			blocks.push( { type: 'horizontalRule' } );
			i++;
			continue;
		}
		if ( line.startsWith( '>' ) ) {
			const quoted: string[] = [];
			while ( i < lines.length && lines[ i ].startsWith( '>' ) ) {
				quoted.push( lines[ i ].replace( /^>\s?/, '' ) );
				i++;
			}
			const callout = /^\[!(\w+)\]\s*$/.exec( quoted[ 0 ] ?? '' );
			const inner = fromMarkdown(
				( callout ? quoted.slice( 1 ) : quoted ).join( '\n' )
			);
			const content = [
				...( inner.title
					? [
							{
								type: 'heading',
								attrs: { level: 1 },
								content: parseInline( inner.title ),
							},
						]
					: [] ),
				...( inner.doc.content ?? [] ),
			];
			const tone = callout?.[ 1 ].toLowerCase() ?? '';
			blocks.push(
				callout
					? {
							type: 'callout',
							attrs: {
								tone: [
									'info',
									'warning',
									'success',
									'danger',
									'note',
								].includes( tone )
									? tone
									: 'note',
							},
							content,
						}
					: { type: 'blockquote', content }
			);
			continue;
		}
		if (
			line.includes( '|' ) &&
			/^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)*\|?\s*$/.test(
				lines[ i + 1 ] ?? ''
			)
		) {
			const rows = [ cells( line ) ];
			i += 2;
			while ( i < lines.length && lines[ i ].includes( '|' ) ) {
				rows.push( cells( lines[ i ] ) );
				i++;
			}
			blocks.push( {
				type: 'table',
				content: rows.map( ( row, r ) => ( {
					type: 'tableRow',
					content: row.map( ( cell ) => ( {
						type: 0 === r ? 'tableHeader' : 'tableCell',
						content: [ paragraph( cell ) ],
					} ) ),
				} ) ),
			} );
			continue;
		}
		if ( LIST.test( line ) ) {
			const list: string[] = [];
			while (
				i < lines.length &&
				( LIST.test( lines[ i ] ) ||
					( /^\s+\S/.test( lines[ i ] ) && list.length ) )
			) {
				list.push( lines[ i ] );
				i++;
			}
			blocks.push( parseList( list ) );
			continue;
		}
		const para: string[] = [];
		while (
			i < lines.length &&
			'' !== lines[ i ].trim() &&
			! /^(#{1,6}\s|>|\s*`{3,}|\s*~{3,})/.test( lines[ i ] ) &&
			! LIST.test( lines[ i ] )
		) {
			para.push( lines[ i ] );
			i++;
		}
		if ( ! para.length ) {
			// Never stand still on a line nothing else reads.
			para.push( line );
			i++;
		}
		const content: DocNode[] = [];
		para.forEach( ( one, n ) => {
			const hard = / {2,}$/.test( one ) || one.endsWith( '\\' );
			content.push(
				...parseInline( one.replace( / {2,}$|\\$/, '' ).trim() )
			);
			if ( n < para.length - 1 ) {
				content.push( hard ? { type: 'hardBreak' } : text( ' ' ) );
			}
		} );
		blocks.push(
			content.length ? { type: 'paragraph', content } : paragraph( '' )
		);
	}
	return {
		title,
		doc: {
			type: 'doc',
			content: blocks.length ? blocks : [ { type: 'paragraph' } ],
		},
	};
}
