/**
 * The Embeds module's registrations: a tab of embeds on clients and
 * projects, and embeds on the client's portal home. Adding one in a
 * folder, and seeing one, is the Files area's (an embed is a file).
 */
import { lazy } from 'react';
import { __ } from '@wordpress/i18n';
import { can } from '@cliezoo/data';
import {
	registerCommand,
	registerRecordTabs,
	registerSlotFill,
} from '../../packages/app/registry';

export function registerEmbeds(): void {
	const tab = lazy(
		() => import( /* webpackChunkName: "embeds" */ './EmbedsTab' )
	);
	registerRecordTabs( [
		{
			id: 'clients.embeds',
			type: 'clients',
			label: __( 'Embeds', 'cliezoo' ),
			order: 70,
			module: 'embeds',
			component: tab,
		},
		{
			id: 'projects.embeds',
			type: 'projects',
			label: __( 'Embeds', 'cliezoo' ),
			order: 70,
			module: 'embeds',
			audience: 'all',
			component: tab,
		},
	] );

	registerSlotFill( 'portal.cards', {
		id: 'embeds.portal-widgets',
		module: 'embeds',
		order: 60,
		component: lazy(
			() => import( /* webpackChunkName: "embeds" */ './EmbedWidgets' )
		),
	} );

	// "+ New" → Embed: an embed is a file, so it is added in the Files area
	// (its dialog opens at once) and can be put on a client or project
	// from there or from their Embeds tab. What shows in a frame is a
	// choice about somebody else's site, so it is the team's.
	registerCommand( {
		id: 'embeds.new',
		label: __( 'New embed', 'cliezoo' ),
		group: 'create',
		keywords: [ 'embed', 'iframe', 'figma', 'sheet', 'calendar', 'video' ],
		visible: ( boot ) =>
			boot.modules.includes( 'embeds' ) &&
			boot.modules.includes( 'files' ) &&
			'staff' === boot.user?.kind &&
			can.write( boot.user ),
		run: ( { navigate } ) => navigate( '/files?new=embed' ),
	} );
}
