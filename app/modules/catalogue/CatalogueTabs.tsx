/**
 * The way between the corners of the catalogue.
 *
 * Tax rates and discounts are one area with two screens, and the
 * products and services an add-on keeps (Cliezoo Pro's catalogue) are a
 * third, first in the strip when it is there. Only one of them can have a
 * place in the sidebar, so the strip is how a studio finds the others,
 * short of typing the address.
 */
import { Link } from '@tanstack/react-router';
import { __ } from '@wordpress/i18n';
import { useSession } from '@cliezoo/data';
import { ProBadgeSlot, cx } from '@cliezoo/ui';
import { registry } from '../../packages/app/registry';
import { useRegistry } from '../../packages/app/slot';

const HERE =
	'flex min-h-9 items-center rounded-md px-2.5 text-sm text-fg bg-sunken font-medium';
const AWAY =
	'flex min-h-9 items-center rounded-md px-2.5 text-sm text-muted hover:bg-sunken hover:text-fg';

/**
 * Whether something keeps the items themselves at /catalogue.
 */
export function useCatalogueItems(): boolean {
	useRegistry();
	const modules = useSession( ( s ) => s.boot.modules );
	return registry.routes.some(
		( route ) =>
			'/catalogue' === route.path &&
			( ! route.module || modules.includes( route.module ) )
	);
}

/**
 * The strip.
 *
 * @param root0      Props.
 * @param root0.here Which of them is showing.
 */
export function CatalogueTabs( {
	here,
}: {
	here: 'items' | 'tax-rates' | 'discounts';
} ) {
	const items = useCatalogueItems();
	const pages = [
		...( items
			? [
					{
						id: 'items',
						label: __( 'Items', 'cliezoo' ),
						to: '/catalogue',
					},
				]
			: [] ),
		{
			id: 'tax-rates',
			label: __( 'Tax rates', 'cliezoo' ),
			to: '/catalogue/tax-rates',
		},
		{
			id: 'discounts',
			label: __( 'Discounts', 'cliezoo' ),
			to: '/catalogue/discounts',
		},
	];
	return (
		<nav
			aria-label={ __( 'Catalogue', 'cliezoo' ) }
			className="flex flex-wrap items-center gap-1"
		>
			{ pages.map( ( page ) => (
				<Link
					key={ page.id }
					to={ page.to }
					className={ cx( page.id === here ? HERE : AWAY ) }
					aria-current={ page.id === here ? 'page' : undefined }
				>
					{ page.label }
				</Link>
			) ) }
			{ /* What the studio sells, while nothing keeps it here. */ }
			{ ! items && <ProBadgeSlot id="catalogue.items" variant="chip" /> }
		</nav>
	);
}
