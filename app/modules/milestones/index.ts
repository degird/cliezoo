/**
 * The Milestones module's registrations: the list, one milestone, and the
 * Milestones tab a project gets.
 */
import { lazy } from 'react';
import { __ } from '@wordpress/i18n';
import { can } from '@cliezoo/data';
import { Flag } from 'lucide-react';
import {
	registerCommand,
	registerNavItems,
	registerRecordLink,
	registerRecordTabs,
	registerRoutes,
} from '../../packages/app/registry';

export function registerMilestones(): void {
	registerRoutes( [
		{
			path: '/milestones',
			// Offered to clients in the navigation, so theirs to open.
			audience: 'all',
			title: __( 'Milestones', 'cliezoo' ),
			module: 'milestones',
			component: () =>
				import(
					/* webpackChunkName: "milestones" */ './MilestonesScreen'
				),
		},
		{
			path: '/milestones/$uid',
			// Offered to clients in the navigation, so theirs to open.
			audience: 'all',
			title: __( 'Milestone', 'cliezoo' ),
			module: 'milestones',
			component: () =>
				import(
					/* webpackChunkName: "milestones" */ './MilestoneScreen'
				),
		},
	] );

	registerNavItems( [
		{
			id: 'milestones',
			label: __( 'Milestones', 'cliezoo' ),
			to: '/milestones',
			icon: Flag,
			group: 'work',
			order: 25,
			module: 'milestones',
			audience: 'all',
		},
	] );

	registerRecordLink( 'milestones', ( uid ) => `/milestones/${ uid }` );

	registerRecordTabs( [
		{
			id: 'projects.milestones',
			type: 'projects',
			label: __( 'Milestones', 'cliezoo' ),
			order: 25,
			module: 'milestones',
			// A client with work in a phase should see the phase.
			audience: 'all',
			component: lazy(
				() =>
					import(
						/* webpackChunkName: "milestones" */ './MilestonesTab'
					)
			),
		},
	] );

	registerCommand( {
		id: 'milestones.open',
		label: __( 'Milestones', 'cliezoo' ),
		group: __( 'Go to', 'cliezoo' ),
		keywords: [ 'milestone', 'phase', 'launch', 'deadline', 'due' ],
		run: ( { navigate } ) => navigate( '/milestones' ),
	} );
	registerCommand( {
		id: 'milestones.new',
		label: __( 'New milestone', 'cliezoo' ),
		group: 'create',
		keywords: [ 'milestone', 'phase', 'deadline' ],
		visible: ( boot ) => can.toggle( boot.user, 'create_milestones' ),
		run: ( { navigate } ) => navigate( '/milestones?new=1' ),
	} );
}
