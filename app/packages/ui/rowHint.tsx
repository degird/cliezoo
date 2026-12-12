/**
 * The hint of a field that shares a row with other fields or buttons.
 *
 * Such rows line their children up by the bottom, so a hint inside the field
 * would pull every box and button beside it down to the hint's line. It goes
 * under the whole row instead; the field names it with
 * `aria-describedby={ hint ? id : undefined }`, so it is still read with it.
 */
import type { ReactNode } from 'react';

export function RowHint( {
	id,
	children,
}: {
	id: string;
	children?: ReactNode;
} ) {
	return children ? (
		<p id={ id } className="text-xs text-muted">
			{ children }
		</p>
	) : null;
}
