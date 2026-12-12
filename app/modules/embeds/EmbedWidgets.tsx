/**
 * Embeds on a client's portal home: as many as the team put there, each
 * in a card of its own.
 */
import { __ } from '@wordpress/i18n';
import { ErrorState } from '@cliezoo/ui';
import { EmbedFrame } from './EmbedFrame';
import { useEmbeds } from './EmbedsTab';

export default function EmbedWidgets() {
	const embeds = useEmbeds(
		[ { field: 'portal_widget', op: 'eq', value: true } ],
		[ 'portal' ]
	);
	// Nothing put there is no card at all; not knowing what was put there
	// is a different thing, and on a client's home it has to say so.
	if ( embeds.isError ) {
		return (
			<ErrorState
				error={ embeds.error }
				title={ __( 'These could not be loaded.', 'cliezoo' ) }
				onRetry={ () => embeds.refetch() }
			/>
		);
	}
	if ( ! embeds.data?.length ) {
		return null;
	}
	return (
		<>
			{ embeds.data.map( ( one ) => (
				<section
					key={ one.uid }
					aria-labelledby={ `portal-embed-${ one.uid }` }
					className="space-y-3 rounded-lg border border-line bg-raised p-5 md:col-span-2"
				>
					<h2
						id={ `portal-embed-${ one.uid }` }
						className="text-sm font-semibold text-fg"
					>
						{ one.name }
					</h2>
					{ !! one.description && (
						<p className="text-sm text-muted">
							{ one.description }
						</p>
					) }
					<EmbedFrame file={ one } />
				</section>
			) ) }
		</>
	);
}
