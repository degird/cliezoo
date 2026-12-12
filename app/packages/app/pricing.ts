/**
 * What a line priced from a catalogue looks like, wherever it is priced.
 *
 * An invoice, a deal and a document's pricing table each draw the slot
 * `lines.catalogue` with the currency they are in and what to do with the
 * item chosen; an add-on that keeps a catalogue (Cliezoo Pro's) fills it
 * with its picker. The screens decide what the chosen item becomes on
 * them, so the picker never has to know what a line is.
 */
import { createContext } from 'react';

/** What a picked item hands back to whatever is pricing something. */
export type Picked = {
	uid: string;
	name: string;
	unit: string;
	/** Minor units, or null where none is agreed in this currency. */
	price: number | null;
	currency: string;
	tax_rate_id: string | null;
	agreed: boolean;
	/** Where the price came from, when an add-on chose it ("Agreed with this client"). */
	note?: string;
	/** What a package includes, for its line's description. */
	includes?: Array< { name: string; quantity: number } >;
};

/** What the slot `lines.catalogue` is given. */
export type CatalogueSlotProps = {
	/** The currency the line is priced in. */
	currency: string;
	/** Told what was chosen. */
	onPick: ( picked: Picked ) => void;
	/** How the button sits among the others there. */
	size?: 'sm';
	variant?: 'ghost';
	/** Whether the button carries a plus. */
	plus?: boolean;
};

/**
 * What a package includes, as words for its line ("2 × Logo, Brand guide"),
 * or undefined for anything else.
 *
 * @param picked What was picked.
 */
export function included( picked: Picked ): string | undefined {
	if ( ! picked.includes?.length ) {
		return undefined;
	}
	return picked.includes
		.map( ( part ) =>
			1 === part.quantity
				? part.name
				: `${ part.quantity } × ${ part.name }`
		)
		.join( ', ' );
}

/**
 * The record being priced — an invoice, a document or a deal — so the
 * server can price for its client (Cliezoo Pro's price books). Set by the
 * screen around whatever draws the slot.
 */
export const CatalogueFor = createContext< {
	type: string;
	uid: string;
} | null >( null );
