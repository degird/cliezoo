/**
 * The Projects module's registrations: its screens, where it sits in the
 * sidebar, and the tab it puts on a client's page.
 */
import { lazy } from 'react';
import { __ } from '@wordpress/i18n';
import { FolderKanban } from 'lucide-react';
import {
	registerCommand,
	registerNavItems,
	registerRecordLink,
	registerRecordTabs,
	registerRoutes,
} from '../../packages/app/registry';

export function registerProjects(): void {
	registerRoutes( [
		{
			path: '/projects',
			// Offered to clients in the navigation, so theirs to open.
			audience: 'all',
			title: __( 'Projects', 'cliezoo' ),
			module: 'projects',
			component: () =>
				import( /* webpackChunkName: "projects" */ './ProjectsScreen' ),
		},
		{
			// The tab, and a folder in Files, are part of the address
			// (/projects/{uid}/files/{folder}); one route, so moving between
			// them keeps the page as it is.
			path: '/projects/$uid/{-$tab}/{-$folder}',
			// Offered to clients in the navigation, so theirs to open.
			audience: 'all',
			title: __( 'Project', 'cliezoo' ),
			module: 'projects',
			component: () =>
				import( /* webpackChunkName: "projects" */ './ProjectScreen' ),
		},
	] );

	registerNavItems( [
		{
			id: 'projects',
			label: __( 'Projects', 'cliezoo' ),
			to: '/projects',
			icon: FolderKanban,
			group: 'work',
			order: 10,
			module: 'projects',
			// A client follows their own projects here.
			audience: 'all',
			mobile: true,
		},
	] );

	registerRecordLink( 'projects', ( uid ) => `/projects/${ uid }` );

	registerRecordTabs( [
		{
			id: 'clients.projects',
			type: 'clients',
			label: __( 'Projects', 'cliezoo' ),
			order: 15,
			module: 'projects',
			component: lazy(
				() =>
					import( /* webpackChunkName: "projects" */ './ProjectsTab' )
			),
		},
		{
			id: 'projects.timeline',
			type: 'projects',
			label: __( 'Timeline', 'cliezoo' ),
			order: 30,
			module: 'projects',
			// A client with work in a project can see when it falls due; the
			// calendar behind this asks each module through its own scope, so a
			// date nobody could have found by opening the record is not shown.
			audience: 'all',
			component: lazy(
				() =>
					import( /* webpackChunkName: "projects" */ './TimelineTab' )
			),
		},
		{
			id: 'projects.time',
			type: 'projects',
			label: __( 'Time', 'cliezoo' ),
			order: 40,
			module: 'time',
			// Hours, costs and invoices are the studio's own arithmetic. What a
			// client sees of the money is the portal's business and is decided
			// per client, not by a tab being on a page.
			audience: 'staff',
			component: lazy( () =>
				import(
					/* webpackChunkName: "projects" */ './ProjectRecordTabs'
				).then( ( mod ) => ( { default: mod.TimeTab } ) )
			),
		},
		{
			id: 'projects.invoices',
			type: 'projects',
			label: __( 'Invoices', 'cliezoo' ),
			order: 50,
			module: 'invoices',
			audience: 'staff',
			component: lazy( () =>
				import(
					/* webpackChunkName: "projects" */ './ProjectRecordTabs'
				).then( ( mod ) => ( { default: mod.InvoicesTab } ) )
			),
		},
		{
			id: 'projects.team',
			type: 'projects',
			label: __( 'Team', 'cliezoo' ),
			order: 70,
			module: 'projects',
			audience: 'staff',
			component: lazy( () =>
				import(
					/* webpackChunkName: "projects" */ './ProjectTabs'
				).then( ( mod ) => ( { default: mod.TeamTab } ) )
			),
		},
		{
			id: 'projects.activity',
			type: 'projects',
			label: __( 'Activity', 'cliezoo' ),
			order: 80,
			module: 'projects',
			audience: 'staff',
			component: lazy( () =>
				import(
					/* webpackChunkName: "projects" */ './ProjectTabs'
				).then( ( mod ) => ( { default: mod.ActivityTab } ) )
			),
		},
		{
			id: 'projects.settings',
			type: 'projects',
			label: __( 'Settings', 'cliezoo' ),
			order: 90,
			module: 'projects',
			audience: 'staff',
			component: lazy( () =>
				import(
					/* webpackChunkName: "projects" */ './ProjectTabs'
				).then( ( mod ) => ( { default: mod.SettingsTab } ) )
			),
		},
	] );

	registerCommand( {
		id: 'projects.new',
		label: __( 'New project', 'cliezoo' ),
		group: 'create',
		keywords: [ 'project', 'job', 'engagement', 'work' ],
		run: ( { navigate } ) => navigate( '/projects?new=1' ),
	} );
}
