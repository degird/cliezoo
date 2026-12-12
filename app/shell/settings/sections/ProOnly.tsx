/**
 * A settings section that Free has nothing to set in: it says so, and the
 * page lists what Cliezoo Pro adds here (its PRO badges).
 */
import { __ } from '@wordpress/i18n';
import { registry } from '../../../packages/app/registry';

export default function ProOnly( { id }: { id?: string } ) {
	// An add-on fills it: its own screens say what is here.
	if ( id && registry.slots.get( `settings.${ id }` )?.length ) {
		return null;
	}
	return (
		<p className="text-sm text-muted">
			{ __(
				'There is nothing to set up here in Cliezoo. These come with Cliezoo Pro:',
				'cliezoo'
			) }
		</p>
	);
}
