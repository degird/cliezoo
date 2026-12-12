/**
 * The Docs module's registrations: the docs, one doc, and the docs of a
 * client, a project and a task. (The knowledge base is Cliezoo Pro's.)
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
	registerSlotFill,
} from '../../packages/app/registry';

export function registerDocs(): void {
	registerRoutes( [
		{
			path: '/docs',
			title: __( 'Docs', 'cliezoo' ),
			module: 'docs',
			component: () =>
				import( /* webpackChunkName: "docs" */ './DocsScreen' ),
		},
		{
			path: '/docs/$uid',
			title: __( 'Doc', 'cliezoo' ),
			module: 'docs',
			// A client reads a doc shared with them, or published for them.
			audience: 'all',
			component: () =>
				import( /* webpackChunkName: "docs" */ './DocScreen' ),
		},
	] );

	registerNavItems( [
		{
			id: 'docs',
			label: __( 'Docs', 'cliezoo' ),
			to: '/docs',
			icon: FileText,
			group: 'documents',
			order: 20,
			module: 'docs',
		},
	] );

	registerRecordLink( 'docs', ( uid ) => `/docs/${ uid }` );

	const tab = lazy(
		() => import( /* webpackChunkName: "docs" */ './DocsTab' )
	);
	registerRecordTabs( [
		{
			id: 'clients.docs',
			type: 'clients',
			label: __( 'Docs', 'cliezoo' ),
			order: 45,
			module: 'docs',
			component: tab,
		},
		{
			id: 'projects.docs',
			type: 'projects',
			label: __( 'Docs', 'cliezoo' ),
			order: 45,
			module: 'docs',
			// A client sees what is theirs here; the server says what that is.
			audience: 'all',
			component: tab,
		},
	] );

	registerSlotFill( 'task.detail.docs', {
		id: 'docs.task',
		module: 'docs',
		component: tab,
	} );

	registerCommand( [
		{
			id: 'docs.open',
			label: __( 'Docs', 'cliezoo' ),
			group: __( 'Go to', 'cliezoo' ),
			keywords: [ 'doc', 'wiki', 'notes', 'sop', 'procedure', 'page' ],
			audience: 'staff',
			run: ( { navigate } ) => navigate( '/docs' ),
		},
	] );
	registerCommand( {
		id: 'docs.new',
		label: __( 'New doc', 'cliezoo' ),
		group: 'create',
		keywords: [ 'doc', 'page', 'sop', 'article' ],
		visible: ( boot ) => can.toggle( boot.user, 'create_docs' ),
		run: ( { navigate } ) => navigate( '/docs?new=1' ),
	} );
}
