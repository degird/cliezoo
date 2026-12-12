/**
 * The Forms module's registrations.
 */
import { __ } from '@wordpress/i18n';
import { can } from '@cliezoo/data';
import { ClipboardList } from 'lucide-react';
import {
	registerCommand,
	registerNavItems,
	registerRecordLink,
	registerRoutes,
} from '../../packages/app/registry';

export function registerForms(): void {
	registerRoutes( [
		{
			path: '/forms',
			title: __( 'Forms', 'cliezoo' ),
			module: 'forms',
			// A client sees the questionnaires sent to them, and only theirs —
			// which the server's own scope decides, not this.
			audience: 'all',
			component: () =>
				import( /* webpackChunkName: "forms" */ './FormsScreen' ),
		},
		{
			path: '/forms/$uid',
			title: __( 'Form', 'cliezoo' ),
			module: 'forms',
			// And answers one.
			audience: 'all',
			component: () =>
				import( /* webpackChunkName: "forms" */ './FormScreen' ),
		},
	] );

	registerNavItems( [
		{
			id: 'forms',
			label: __( 'Forms', 'cliezoo' ),
			to: '/forms',
			icon: ClipboardList,
			group: 'sales',
			order: 14,
			module: 'forms',
			// A client sees the questionnaires that were sent to them, and the
			// server decides which those are.
			audience: 'all',
		},
	] );

	registerRecordLink( 'forms', ( uid ) => `/forms/${ uid }` );

	registerCommand( {
		id: 'forms.open',
		label: __( 'Forms', 'cliezoo' ),
		group: __( 'Go to', 'cliezoo' ),
		keywords: [
			'form',
			'enquiry',
			'questionnaire',
			'onboarding',
			'survey',
			'request',
		],
		run: ( { navigate } ) => navigate( '/forms' ),
	} );
	registerCommand( {
		id: 'forms.new',
		label: __( 'New form', 'cliezoo' ),
		group: 'create',
		keywords: [ 'form', 'enquiry', 'questionnaire' ],
		visible: ( boot ) => can.see( boot.user, 'forms' ),
		run: ( { navigate } ) => navigate( '/forms?new=1' ),
	} );
}
