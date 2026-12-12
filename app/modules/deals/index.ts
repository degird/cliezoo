/**
 * The Deals module's registrations.
 */
import { lazy } from 'react';
import { __ } from '@wordpress/i18n';
import { can } from '@cliezoo/data';
import { Kanban, TrendingUp } from 'lucide-react';
import {
	registerCommand,
	registerNavItems,
	registerRecordLink,
	registerRecordTabs,
	registerRoutes,
	registerSettingsSection,
} from '../../packages/app/registry';

export function registerDeals(): void {
	// On a client's page, for whoever may see deals.
	registerRecordTabs( [
		{
			id: 'clients.deals',
			type: 'clients',
			label: __( 'Deals', 'cliezoo' ),
			order: 17,
			module: 'deals',
			visible: ( boot ) => can.see( boot.user, 'deals' ),
			component: lazy(
				() => import( /* webpackChunkName: "deals" */ './ClientDeals' )
			),
		},
	] );
	registerRoutes( [
		{
			path: '/deals',
			title: __( 'Deals', 'cliezoo' ),
			module: 'deals',
			component: () =>
				import( /* webpackChunkName: "deals" */ './DealsScreen' ),
		},
		{
			// The tab is part of the address, so a deal's products can be
			// linked to and reloaded.
			path: '/deals/$uid/{-$tab}',
			title: __( 'Deal', 'cliezoo' ),
			module: 'deals',
			component: () =>
				import( /* webpackChunkName: "deals" */ './DealScreen' ),
		},
	] );

	registerRecordTabs( [
		{
			id: 'deals.products',
			type: 'deals',
			module: 'deals',
			label: __( 'Products', 'cliezoo' ),
			order: 10,
			component: lazy(
				() => import( /* webpackChunkName: "deals" */ './DealProducts' )
			),
		},
		// What the deal has to do with the rest: the documents made for it,
		// what has been billed, the meetings about it, and what happened.
		{
			id: 'deals.documents',
			type: 'deals',
			module: 'documents',
			label: __( 'Documents', 'cliezoo' ),
			order: 20,
			audience: 'staff',
			component: lazy( () =>
				import(
					/* webpackChunkName: "deals" */ './DealRecordTabs'
				).then( ( mod ) => ( { default: mod.DocumentsTab } ) )
			),
		},
		{
			id: 'deals.finances',
			type: 'deals',
			module: 'invoices',
			label: __( 'Finances', 'cliezoo' ),
			order: 30,
			audience: 'staff',
			component: lazy( () =>
				import(
					/* webpackChunkName: "deals" */ './DealRecordTabs'
				).then( ( mod ) => ( { default: mod.FinancesTab } ) )
			),
		},
		{
			id: 'deals.meetings',
			type: 'deals',
			module: 'calendar',
			label: __( 'Meetings', 'cliezoo' ),
			order: 40,
			audience: 'staff',
			component: lazy( () =>
				import(
					/* webpackChunkName: "deals" */ './DealRecordTabs'
				).then( ( mod ) => ( { default: mod.MeetingsTab } ) )
			),
		},
		{
			id: 'deals.engagement',
			type: 'deals',
			label: __( 'Engagement', 'cliezoo' ),
			order: 50,
			audience: 'staff',
			component: lazy( () =>
				import(
					/* webpackChunkName: "deals" */ './DealRecordTabs'
				).then( ( mod ) => ( { default: mod.EngagementTab } ) )
			),
		},
	] );

	registerNavItems( [
		{
			id: 'deals',
			label: __( 'Deals', 'cliezoo' ),
			to: '/deals',
			icon: TrendingUp,
			group: 'sales',
			order: 8,
			module: 'deals',
		},
	] );

	registerRecordLink( 'deals', ( uid ) => `/deals/${ uid }` );
	// A pipeline and its stages are settings rather than records somebody
	// opens, so both point at the board they shape.
	registerRecordLink( 'pipelines', () => '/deals' );
	registerRecordLink( 'pipeline_stages', () => '/deals' );

	registerSettingsSection( {
		id: 'pipelines',
		label: __( 'Pipelines', 'cliezoo' ),
		description: __(
			'The stages deals move through, and how often each closes',
			'cliezoo'
		),
		group: 'work',
		icon: Kanban,
		order: 20,
		module: 'deals',
		visible: ( boot ) => can.toggle( boot.user, 'pipelines_manage' ),
		component: () =>
			import( /* webpackChunkName: "deals" */ './PipelinesSettings' ),
	} );

	registerCommand( {
		id: 'deals.open',
		label: __( 'Deals', 'cliezoo' ),
		group: __( 'Go to', 'cliezoo' ),
		keywords: [ 'deal', 'pipeline', 'sales', 'opportunity', 'forecast' ],
		run: ( { navigate } ) => navigate( '/deals' ),
	} );
	registerCommand( {
		id: 'deals.new',
		label: __( 'New deal', 'cliezoo' ),
		group: 'create',
		keywords: [ 'deal', 'opportunity', 'pipeline' ],
		visible: ( boot ) => can.see( boot.user, 'deals' ),
		run: ( { navigate } ) => navigate( '/deals?new=1' ),
	} );
}
