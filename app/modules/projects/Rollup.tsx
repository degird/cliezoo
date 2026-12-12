/**
 * The delivery phase at a glance: what is open, waiting or logged against a
 * project across the modules that keep it, each a way into its own tab.
 *
 * Tasks and milestones had their counts on the overview; conversations,
 * files waiting for review, requests, time, costs and meetings did not, so
 * "where does this project stand" meant opening six tabs.
 */
import { __ } from '@wordpress/i18n';
import { formatNumber } from '@cliezoo/data';
import { RouterLink } from '../../packages/app';

export interface RollupPart {
	key: string;
	label: string;
	count: number;
	tab: string;
	/** Where it opens when the project has no tab for it. */
	path?: string;
}

export function Rollup( { uid, parts }: { uid: string; parts: RollupPart[] } ) {
	if ( ! parts.length ) {
		return null;
	}
	return (
		<section
			aria-labelledby="project-rollup"
			className="rounded-lg border border-line bg-raised p-4"
		>
			<h2
				id="project-rollup"
				className="mb-2 text-sm font-semibold text-fg"
			>
				{ __( 'Across the project', 'cliezoo' ) }
			</h2>
			<ul className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
				{ parts.map( ( part ) => (
					<li key={ part.key }>
						<RouterLink
							to={
								part.path || `/projects/${ uid }/${ part.tab }`
							}
							className="flex items-baseline justify-between gap-3 rounded-md border border-line px-3 py-2 text-sm hover:bg-sunken"
						>
							<span className="text-muted">{ part.label }</span>
							<span className="font-semibold tabular-nums text-fg">
								{ formatNumber( part.count ) }
							</span>
						</RouterLink>
					</li>
				) ) }
			</ul>
		</section>
	);
}

export default Rollup;
