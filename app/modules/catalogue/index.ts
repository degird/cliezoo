/**
 * The Catalogue module's registrations: the tax a price carries, and what
 * may be taken off it. What the studio sells, at /catalogue, is Cliezoo
 * Pro's, which takes this area's place in the sidebar when it is there.
 */
import { __ } from '@wordpress/i18n';
import { Package } from 'lucide-react';
import {
	registerCommand,
	registerNavItems,
	registerRoutes,
} from '../../packages/app/registry';

export function registerCatalogue(): void {
	registerRoutes( [
		// Two corners of the same area rather than two records in it.
		{
			path: '/catalogue/tax-rates',
			audience: 'staff',
			title: __( 'Tax rates', 'cliezoo' ),
			module: 'catalogue',
			component: () =>
				import(
					/* webpackChunkName: "catalogue" */ './TaxRatesScreen'
				),
		},
		{
			path: '/catalogue/discounts',
			audience: 'staff',
			title: __( 'Discounts', 'cliezoo' ),
			module: 'catalogue',
			component: () =>
				import(
					/* webpackChunkName: "catalogue" */ './DiscountsScreen'
				),
		},
	] );

	registerNavItems( [
		{
			id: 'catalogue',
			label: __( 'Catalogue', 'cliezoo' ),
			to: '/catalogue/tax-rates',
			section: '/catalogue',
			icon: Package,
			group: 'sales',
			order: 40,
			module: 'catalogue',
			audience: 'staff',
		},
	] );

	registerCommand( {
		id: 'catalogue.tax',
		label: __( 'Tax rates', 'cliezoo' ),
		group: __( 'Go to', 'cliezoo' ),
		keywords: [ 'tax', 'vat', 'gst', 'sales tax', 'rate' ],
		run: ( { navigate } ) => navigate( '/catalogue/tax-rates' ),
	} );
	registerCommand( {
		id: 'catalogue.discounts',
		label: __( 'Discounts', 'cliezoo' ),
		group: __( 'Go to', 'cliezoo' ),
		keywords: [ 'discount', 'offer', 'off' ],
		run: ( { navigate } ) => navigate( '/catalogue/discounts' ),
	} );
}
