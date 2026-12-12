/**
 * The Reports module's registrations.
 */
import { __ } from '@wordpress/i18n';
import { ChartNoAxesColumn } from 'lucide-react';
import {
	registerCommand,
	registerNavItems,
	registerRoutes,
} from '../../packages/app/registry';

export function registerReports(): void {
	registerRoutes( [
		{
			path: '/reports',
			title: __( 'Reports', 'cliezoo' ),
			module: 'reports',
			component: () =>
				import( /* webpackChunkName: "reports" */ './ReportsScreen' ),
		},
		{
			// One report, by its own address.
			path: '/reports/$report',
			title: __( 'Reports', 'cliezoo' ),
			module: 'reports',
			component: () =>
				import( /* webpackChunkName: "reports" */ './ReportsScreen' ),
		},
	] );

	registerNavItems( [
		{
			id: 'reports',
			label: __( 'Reports', 'cliezoo' ),
			to: '/reports',
			icon: ChartNoAxesColumn,
			group: 'finance',
			order: 50,
			module: 'reports',
		},
	] );

	registerCommand( {
		id: 'reports.open',
		label: __( 'Reports', 'cliezoo' ),
		group: __( 'Go to', 'cliezoo' ),
		keywords: [ 'report', 'revenue', 'aging', 'hours', 'tax' ],
		run: ( { navigate } ) => navigate( '/reports' ),
	} );
}
