/**
 * The Calendar module's registrations.
 */
import { lazy } from 'react';
import { __ } from '@wordpress/i18n';
import { can } from '@cliezoo/data';
import { CalendarDays } from 'lucide-react';
import {
	registerCommand,
	registerNavItems,
	registerRecordLink,
	registerRecordTabs,
	registerRoutes,
} from '../../packages/app/registry';

export function registerCalendar(): void {
	// On a client's page, for whoever may see the calendar.
	registerRecordTabs( [
		{
			id: 'clients.meetings',
			type: 'clients',
			label: __( 'Meetings', 'cliezoo' ),
			order: 26,
			module: 'calendar',
			visible: ( boot ) => can.see( boot.user, 'calendar' ),
			component: lazy(
				() =>
					import(
						/* webpackChunkName: "calendar" */ './ClientMeetings'
					)
			),
		},
	] );
	registerRoutes( [
		{
			path: '/calendar',
			title: __( 'Calendar', 'cliezoo' ),
			module: 'calendar',
			component: () =>
				import( /* webpackChunkName: "calendar" */ './CalendarScreen' ),
		},
		{
			// A client's own meetings, and where to book another.
			path: '/meetings',
			title: __( 'Meetings', 'cliezoo' ),
			module: 'calendar',
			audience: 'client',
			component: () =>
				import( /* webpackChunkName: "calendar" */ './MyMeetings' ),
		},
		{
			path: '/meetings/$uid',
			title: __( 'Meeting', 'cliezoo' ),
			module: 'calendar',
			// A client opens the meeting they booked. The booking notification
			// links here for both sides, so one of them met a 404.
			audience: 'all',
			component: () =>
				import( /* webpackChunkName: "calendar" */ './MeetingScreen' ),
		},
	] );

	registerNavItems( [
		{
			id: 'calendar',
			label: __( 'Calendar', 'cliezoo' ),
			to: '/calendar',
			icon: CalendarDays,
			group: 'work',
			order: 4,
			module: 'calendar',
			// A studio's own diary, and only a studio's.
			audience: 'staff',
		},
		{
			id: 'my-meetings',
			label: __( 'Meetings', 'cliezoo' ),
			to: '/meetings',
			icon: CalendarDays,
			group: 'work',
			order: 6,
			module: 'calendar',
			audience: 'client',
		},
	] );

	registerRecordLink( 'meetings', ( uid ) => `/meetings/${ uid }` );
	registerRecordLink( 'events', () => '/calendar' );
	registerRecordLink( 'time_off', () => '/calendar' );

	registerCommand( {
		id: 'calendar.open',
		label: __( 'Calendar', 'cliezoo' ),
		group: __( 'Go to', 'cliezoo' ),
		keywords: [ 'calendar', 'diary', 'month', 'meetings', 'time off' ],
		run: ( { navigate } ) => navigate( '/calendar' ),
	} );
}
