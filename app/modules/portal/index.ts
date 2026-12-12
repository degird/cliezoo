/**
 * The portal's registrations: the editor tab on a client's page, and the
 * home screen a client sees instead of the workspace's own.
 */
import { lazy } from 'react';
import { __ } from '@wordpress/i18n';
import {
	registerRecordTabs,
	registerSlotFill,
} from '../../packages/app/registry';

export function registerPortal(): void {
	registerRecordTabs( [
		{
			id: 'clients.portal',
			type: 'clients',
			label: __( 'Portal', 'cliezoo' ),
			order: 60,
			module: 'portal',
			component: lazy(
				() => import( /* webpackChunkName: "portal" */ './PortalTab' )
			),
		},
	] );

	registerSlotFill( 'home.client', {
		id: 'portal.home',
		component: lazy(
			() => import( /* webpackChunkName: "portal" */ './PortalHome' )
		),
	} );
}
