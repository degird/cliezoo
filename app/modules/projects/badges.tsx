/**
 * The two badges a project is read by, in one place so the list, the page
 * and the client's tab never disagree about what amber means.
 */
import { __ } from '@wordpress/i18n';
import { Badge } from '@cliezoo/ui';

const HEALTH_TONES: Record< string, 'success' | 'warning' | 'danger' > = {
	on_track: 'success',
	at_risk: 'warning',
	off_track: 'danger',
};

/**
 * What the health words mean, translated where they are read.
 */
function healthLabels(): Record< string, string > {
	return {
		on_track: __( 'On track', 'cliezoo' ),
		at_risk: __( 'At risk', 'cliezoo' ),
		off_track: __( 'Off track', 'cliezoo' ),
	};
}

/**
 * On track, at risk or off track — and whether a person said so rather than
 * the numbers, because that changes how much you trust it.
 *
 * @param root0
 * @param root0.value
 * @param root0.manual
 */
export function HealthBadge( {
	value,
	manual,
}: {
	value: string;
	manual?: boolean;
} ) {
	const label = healthLabels()[ value ];
	if ( ! label ) {
		return null;
	}
	return (
		<Badge tone={ HEALTH_TONES[ value ] }>
			{ manual
				? `${ label } · ${ __( 'set by hand', 'cliezoo' ) }`
				: label }
		</Badge>
	);
}

/**
 * A project's status, with the dot in the colour the workspace chose for
 * it. The word itself is the workspace's own, so nothing is translated
 * here.
 *
 * @param root0
 * @param root0.label
 * @param root0.color
 */
export function StatusBadge( {
	label,
	color,
}: {
	label: string;
	color?: string;
} ) {
	if ( '' === label ) {
		return null;
	}
	return (
		<Badge tone="neutral">
			{ !! color && (
				<span
					aria-hidden="true"
					className="size-1.5 rounded-full"
					style={ { backgroundColor: color } }
				/>
			) }
			{ label }
		</Badge>
	);
}
