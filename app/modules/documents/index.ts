/**
 * The Documents module's registrations.
 */
import { lazy } from 'react';
import { __ } from '@wordpress/i18n';
import { can } from '@cliezoo/data';
import { FileText } from 'lucide-react';
import {
	registerCommand,
	registerNavItems,
	registerRecordLink,
	registerRecordTabs,
	registerRoutes,
} from '../../packages/app/registry';

export function registerDocuments(): void {
	// On a client's page, for whoever may see documents.
	registerRecordTabs( [
		{
			id: 'clients.documents',
			type: 'clients',
			label: __( 'Documents', 'cliezoo' ),
			order: 22,
			module: 'documents',
			visible: ( boot ) => can.see( boot.user, 'documents' ),
			component: lazy(
				() =>
					import(
						/* webpackChunkName: "documents" */ './ClientDocuments'
					)
			),
		},
	] );
	registerRoutes( [
		{
			path: '/documents',
			title: __( 'Documents', 'cliezoo' ),
			module: 'documents',
			// A client reads the documents sent to them here. Without this the
			// route defaults to staff and 404s, while the sidebar — which
			// filters by the nav item's own audience — still offers it.
			audience: 'all',
			component: () =>
				import(
					/* webpackChunkName: "documents" */ './DocumentsScreen'
				),
		},
		// The addresses the spec gives for each kind: the one list, narrowed
		// to that kind, so a link to /quotes works and the studio still has
		// a single place to look for "the thing we sent Bluedot".
		...(
			[
				[ '/quotes', 'quote' ],
				[ '/proposals', 'proposal' ],
				[ '/contracts', 'contract' ],
			] as const
		 ).map( ( [ path, kind ] ) => ( {
			path,
			module: 'documents',
			redirectTo: () => ( {
				to: '/documents',
				search: {
					filter: JSON.stringify( {
						and: [ { field: 'kind', op: 'eq', value: kind } ],
					} ),
					kind,
				},
			} ),
		} ) ),
		{
			// Where a document is written is where it is read; /edit is
			// another name for it, kept so a link to it works.
			path: '/documents/$uid/edit',
			module: 'documents',
			audience: 'all',
			redirectTo: ( params: Record< string, string > ) => ( {
				to: `/documents/${ params.uid }`,
			} ),
		},
		{
			path: '/documents/$uid',
			title: __( 'Document', 'cliezoo' ),
			module: 'documents',
			// And opens one. The signed-document notification links straight
			// here, so a client following it met the not-found page.
			audience: 'all',
			component: () =>
				import(
					/* webpackChunkName: "documents" */ './DocumentScreen'
				),
		},
	] );

	registerNavItems( [
		{
			id: 'documents',
			label: __( 'Documents', 'cliezoo' ),
			to: '/documents',
			icon: FileText,
			group: 'sales',
			order: 12,
			module: 'documents',
			// A client reads the ones that were sent to them; the server says
			// which those are.
			audience: 'all',
		},
	] );

	registerRecordLink( 'documents', ( uid ) => `/documents/${ uid }` );

	registerCommand( {
		id: 'documents.open',
		label: __( 'Documents', 'cliezoo' ),
		group: __( 'Go to', 'cliezoo' ),
		keywords: [
			'document',
			'quote',
			'estimate',
			'proposal',
			'contract',
			'sow',
		],
		run: ( { navigate } ) => navigate( '/documents' ),
	} );
	registerCommand( {
		id: 'documents.new',
		label: __( 'New quote', 'cliezoo' ),
		group: 'create',
		keywords: [ 'quote', 'estimate', 'proposal', 'document' ],
		visible: ( boot ) => can.see( boot.user, 'documents' ),
		run: ( { navigate } ) => navigate( '/documents?new=1' ),
	} );
	registerCommand( {
		id: 'documents.new-proposal',
		label: __( 'New proposal', 'cliezoo' ),
		group: 'create',
		keywords: [ 'proposal', 'pitch', 'document' ],
		visible: ( boot ) => can.see( boot.user, 'documents' ),
		run: ( { navigate } ) => navigate( '/documents?new=1&kind=proposal' ),
	} );
	registerCommand( {
		id: 'documents.new-contract',
		label: __( 'New contract', 'cliezoo' ),
		group: 'create',
		keywords: [ 'contract', 'agreement', 'sign', 'document' ],
		visible: ( boot ) => can.see( boot.user, 'documents' ),
		run: ( { navigate } ) => navigate( '/documents?new=1&kind=contract' ),
	} );
}
