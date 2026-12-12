/**
 * The Time module's registrations: the screen, the top-bar timer, and the
 * two ways of starting one without going anywhere.
 */
import { __ } from '@wordpress/i18n';
import { can } from '@cliezoo/data';
import { Timer } from 'lucide-react';
import {
	registerCommand,
	registerNavItems,
	registerRecordLink,
	registerRoutes,
	registerSlotFill,
} from '../../packages/app/registry';
import { lazy } from 'react';

export function registerTime(): void {
	registerRoutes( [
		{
			path: '/time',
			// A client sees their own hours here, where the studio has
			// turned time on for them: approved, billable ones, which is
			// what the server gives them and all they were ever charged for.
			audience: 'all',
			title: __( 'Time', 'cliezoo' ),
			module: 'time',
			component: () =>
				import( /* webpackChunkName: "time" */ './TimeScreen' ),
		},
	] );

	registerNavItems( [
		{
			id: 'time',
			label: __( 'Time', 'cliezoo' ),
			to: '/time',
			icon: Timer,
			group: 'work',
			order: 40,
			module: 'time',
			audience: 'all',
		},
	] );

	registerRecordLink( 'time_entries', () => '/time' );

	// The one place that is on every screen. Somebody who has just started
	// work is not going to navigate to a Time page first. Fetched when the
	// slot is first drawn rather than imported here: a registration file
	// runs on every page, and whatever it imports is in the bundle that
	// loads before anything is on screen.
	registerSlotFill( 'topbar.timer', {
		id: 'time.timer',
		module: 'time',
		component: lazy(
			() => import( /* webpackChunkName: "time" */ './TimerButton' )
		),
	} );

	// On the project's header, where somebody who is looking at the project
	// should not have to say which project it is.
	registerSlotFill( 'project.header.time', {
		id: 'time.project',
		module: 'time',
		component: lazy( () =>
			import( /* webpackChunkName: "time" */ './ProjectTimer' ).then(
				( m ) => ( { default: m.ProjectTimer } )
			)
		),
	} );

	// On the task itself, where somebody is already standing when they
	// start working on it.
	registerSlotFill( 'task.detail.time', {
		id: 'time.task',
		module: 'time',
		component: lazy(
			() => import( /* webpackChunkName: "time" */ './TaskTime' )
		),
	} );

	registerCommand( {
		id: 'time.open',
		label: __( 'Time', 'cliezoo' ),
		group: __( 'Go to', 'cliezoo' ),
		keywords: [ 'time', 'timer', 'hours', 'timesheet' ],
		run: ( { navigate } ) => navigate( '/time' ),
	} );
	registerCommand( {
		id: 'time.start',
		label: __( 'Start a timer', 'cliezoo' ),
		group: 'create',
		keywords: [ 'timer', 'start', 'track', 'clock in' ],
		visible: ( boot ) => can.see( boot.user, 'time' ),
		run: async ( { navigate } ) => {
			const { startTimer } = await import(
				/* webpackChunkName: "time" */ './start'
			);
			await startTimer();
			navigate( '/time' );
		},
	} );
}
