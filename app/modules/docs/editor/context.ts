/**
 * What the blocks of a doc need from the page they are on: the addresses
 * of its pictures, the blocks it borrows from other docs, and a way to put
 * a file on it.
 */
import { createContext, useContext } from 'react';
import type { DocPage, MediaFile } from '../bits';

export interface EditorPage {
	uid: string;
	media: Record< string, MediaFile >;
	synced: DocPage[ 'synced' ];
	/** Where a mention goes. */
	path: ( kind: string, uid: string ) => string;
	/** Asks for the page again, when a file has just been added. */
	refresh: () => void;
	/** Uploads a file onto the doc; resolves with the file's uid. */
	upload: (
		file: File
	) => Promise< { uid: string; mime?: string | null; name: string } >;
}

export const PageContext = createContext< EditorPage | null >( null );

export function usePage(): EditorPage {
	const page = useContext( PageContext );
	if ( ! page ) {
		throw new Error( 'A doc block outside a doc.' );
	}
	return page;
}

/**
 * What kind of media block a file makes.
 *
 * @param mime The file's type.
 */
export function mediaKind(
	mime: string | null | undefined
): 'image' | 'video' | 'audio' | 'file' {
	if ( ! mime ) {
		return 'file';
	}
	if ( /^image\/(png|jpe?g|gif|webp|avif)$/.test( mime ) ) {
		return 'image';
	}
	if ( mime.startsWith( 'video/' ) ) {
		return 'video';
	}
	return mime.startsWith( 'audio/' ) ? 'audio' : 'file';
}

/**
 * A short id for a block: enough to link to it and comment on it.
 */
export function blockId(): string {
	const bytes = new Uint8Array( 6 );
	crypto.getRandomValues( bytes );
	return (
		'b' +
		Array.from( bytes, ( one ) => one.toString( 36 ).padStart( 2, '0' ) )
			.join( '' )
			.slice( 0, 9 )
	);
}
