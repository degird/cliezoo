/**
 * The Invoices module's registrations: the list and one invoice.
 */
import { __ } from '@wordpress/i18n';
import { can } from '@cliezoo/data';
import { Banknote, Receipt, ReceiptText } from 'lucide-react';
import { lazy } from 'react';
import {
	registerCommand,
	registerNavItems,
	registerRecordLink,
	registerRecordTabs,
	registerRoutes,
	registerSlotFill,
} from '../../packages/app/registry';

export function registerInvoices(): void {
	// On a client's page, for whoever may see invoices.
	registerRecordTabs( [
		{
			id: 'clients.finances',
			type: 'clients',
			label: __( 'Finances', 'cliezoo' ),
			order: 24,
			module: 'invoices',
			visible: ( boot ) => can.see( boot.user, 'invoices' ),
			component: lazy(
				() =>
					import(
						/* webpackChunkName: "invoices" */ './ClientFinances'
					)
			),
		},
	] );
	registerRoutes( [
		{
			path: '/invoices',
			// A client is shown their own invoices in the portal, so the
			// list is theirs to open as well as the team's.
			audience: 'all',
			title: __( 'Invoices', 'cliezoo' ),
			module: 'invoices',
			component: () =>
				import( /* webpackChunkName: "invoices" */ './InvoicesScreen' ),
		},
		{
			path: '/invoices/$uid',
			audience: 'all',
			title: __( 'Invoice', 'cliezoo' ),
			module: 'invoices',
			component: () =>
				import( /* webpackChunkName: "invoices" */ './InvoiceScreen' ),
		},
		// Money received, and money owed back. Both belong to the
		// payments module rather than to invoices, so a studio that only
		// wants to send bills is not shown either.
		//
		// A client sees their own of both, because "what have I paid you"
		// and "what do you owe me back" are questions about their money,
		// and a portal that answers neither sends them to email to ask.
		{
			path: '/payments',
			audience: 'all',
			title: __( 'Payments', 'cliezoo' ),
			module: 'payments',
			component: () =>
				import( /* webpackChunkName: "payments" */ './PaymentsScreen' ),
		},
		{
			path: '/credit-notes',
			audience: 'all',
			title: __( 'Credit notes', 'cliezoo' ),
			module: 'payments',
			component: () =>
				import(
					/* webpackChunkName: "payments" */ './CreditNotesScreen'
				),
		},
	] );

	registerNavItems( [
		{
			id: 'invoices',
			label: __( 'Invoices', 'cliezoo' ),
			to: '/invoices',
			icon: Receipt,
			group: 'finance',
			order: 10,
			module: 'invoices',
			audience: 'all',
		},
		{
			id: 'payments',
			label: __( 'Payments', 'cliezoo' ),
			to: '/payments',
			icon: Banknote,
			group: 'finance',
			order: 20,
			module: 'payments',
			audience: 'all',
		},
		{
			id: 'credit-notes',
			label: __( 'Credit notes', 'cliezoo' ),
			to: '/credit-notes',
			icon: ReceiptText,
			group: 'finance',
			order: 30,
			module: 'payments',
			audience: 'all',
		},
	] );

	// Invoicing at a glance on the home screen. Fetched when the card is
	// first drawn rather than imported here: a registration file runs on
	// every page, and whatever it imports is in the bundle that loads
	// before anything is on screen.
	registerSlotFill( 'home.cards', {
		id: 'invoices.overview',
		module: 'invoices',
		component: lazy(
			() => import( /* webpackChunkName: "invoices" */ './InvoicesCard' )
		),
	} );

	registerRecordLink( 'invoices', ( uid ) => `/invoices/${ uid }` );
	registerRecordLink( 'payments', () => '/payments' );
	registerRecordLink( 'credit_notes', () => '/credit-notes' );

	registerCommand( {
		id: 'invoices.open',
		label: __( 'Invoices', 'cliezoo' ),
		group: __( 'Go to', 'cliezoo' ),
		keywords: [ 'invoice', 'bill', 'owed', 'payment' ],
		run: ( { navigate } ) => navigate( '/invoices' ),
	} );
	registerCommand( {
		id: 'invoices.new',
		label: __( 'New invoice', 'cliezoo' ),
		group: 'create',
		keywords: [ 'invoice', 'bill', 'charge' ],
		visible: ( boot ) => can.toggle( boot.user, 'create_invoices' ),
		run: ( { navigate } ) => navigate( '/invoices?new=1' ),
	} );
	registerCommand( {
		id: 'payments.open',
		label: __( 'Payments', 'cliezoo' ),
		group: __( 'Go to', 'cliezoo' ),
		keywords: [ 'payment', 'paid', 'received', 'money' ],
		run: ( { navigate } ) => navigate( '/payments' ),
	} );
	registerCommand( {
		id: 'credit-notes.open',
		label: __( 'Credit notes', 'cliezoo' ),
		group: __( 'Go to', 'cliezoo' ),
		keywords: [ 'credit', 'refund', 'owed back', 'overpaid' ],
		run: ( { navigate } ) => navigate( '/credit-notes' ),
	} );
}
