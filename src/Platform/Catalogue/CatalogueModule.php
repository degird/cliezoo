<?php
/**
 * The tax library and the discount library: what tax a price carries,
 * and what may be taken off it.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Catalogue;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\Field;
use Cliezoo\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One tax library that every document reads, and one list of discounts.
 *
 * ClientManager's quote tax is a percentage while its invoice tax is a
 * fixed amount, so the same job is taxed two ways depending on which
 * document it ends up on. Here every quote, proposal and invoice reads the
 * same rates.
 *
 * **A tax rate has dates.** When VAT goes from 20% to 21% the old invoices
 * were not wrong, so a rate is not edited in place: it ends, and another
 * begins. Documents already finalised keep their own snapshot besides.
 *
 * The module keeps the id `catalogue` it has always had, because invoices
 * and deals depend on it and the permission area is the same one. What a
 * studio sells — products and services, priced per currency — is Cliezoo
 * Pro's catalogue, which builds on this one.
 */
final class CatalogueModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'catalogue';
	}

	/**
	 * {@inheritDoc}
	 */
	public function switchable(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function entities(): array {
		return array(
			( new Entity(
				'tax_rates',
				array(
					'name'       => Field::text( 120 )->required()->searchable()->sortable()->label( __( 'Name', 'cliezoo' ) ),
					// Percent, to four places: some jurisdictions really do
					// use 8.875%.
					'rate'       => Field::decimal( 4 )->required()->sortable()->label( __( 'Rate', 'cliezoo' ) ),
					// Compound means it is worked out on the running total
					// including the taxes before it, which Quebec and a few
					// others need and most do not.
					'compound'   => Field::bool()->default( false )->filterable()->label( __( 'Compound', 'cliezoo' ) ),
					// Inclusive means the price already has the tax in it.
					'inclusive'  => Field::bool()->default( false )->filterable()->label( __( 'Included in the price', 'cliezoo' ) ),
					'region'     => Field::text( 100 )->filterable()->label( __( 'Region', 'cliezoo' ) ),
					'is_default' => Field::bool()->default( false )->filterable()->label( __( 'Default', 'cliezoo' ) ),
					// When VAT changes the old invoices were not wrong. A
					// rate ends and another begins, rather than being
					// edited under the documents that used it.
					'starts_on'  => Field::date()->filterable()->sortable()->label( __( 'From', 'cliezoo' ) ),
					'ends_on'    => Field::date()->filterable()->sortable()->label( __( 'Until', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'    => 'catalogue',
					'title_field'   => 'name',
					'default_sort'  => 'name',
					'icon'          => 'percent',
					'indexes'       => array(
						'is_default' => array( 'is_default', 'deleted_at' ),
						'dates'      => array( 'starts_on', 'ends_on' ),
					),
					'label'         => __( 'Tax rate', 'cliezoo' ),
					'plural_label'  => __( 'Tax rates', 'cliezoo' ),
					'create_toggle' => 'catalogue_manage',
				)
			),

			( new Entity(
				'discounts',
				array(
					'name'      => Field::text( 120 )->required()->searchable()->sortable()->label( __( 'Name', 'cliezoo' ) ),
					'type'      => Field::enum( array( 'percent', 'fixed' ) )->default( 'percent' )->filterable()->label( __( 'Type', 'cliezoo' ) ),
					// A percentage, or an amount in minor units. Which one
					// it is, `type` says.
					'value'     => Field::decimal( 4 )->required()->label( __( 'Value', 'cliezoo' ) ),
					'currency'  => Field::currency()->label( __( 'Currency', 'cliezoo' ) ),
					// Whether it comes off one line or the whole document.
					'scope'     => Field::enum( array( 'document', 'line' ) )->default( 'document' )->filterable()->label( __( 'Applies to', 'cliezoo' ) ),
					'starts_on' => Field::date()->filterable()->sortable()->label( __( 'From', 'cliezoo' ) ),
					'ends_on'   => Field::date()->filterable()->sortable()->label( __( 'Until', 'cliezoo' ) ),
					'status'    => Field::enum( array( 'active', 'archived' ) )->default( 'active' )->filterable()->label( __( 'Status', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'    => 'catalogue',
					'title_field'   => 'name',
					'default_sort'  => 'name',
					'icon'          => 'badge-percent',
					'indexes'       => array(
						'status' => array( 'status', 'deleted_at' ),
						'dates'  => array( 'starts_on', 'ends_on' ),
					),
					'label'         => __( 'Discount', 'cliezoo' ),
					'plural_label'  => __( 'Discounts', 'cliezoo' ),
					'create_toggle' => 'catalogue_manage',
				)
			),
		);
	}

	/**
	 * Registers the service and its actions.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( Catalogue::class, static fn(): Catalogue => new Catalogue( $plugin ) );

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				CatalogueActions::register( $registry, $plugin );
			}
		);
	}
}
