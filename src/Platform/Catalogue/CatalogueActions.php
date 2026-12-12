<?php
/**
 * What can be asked of the tax library beyond the ordinary record verbs.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Catalogue;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creating, reading and changing tax rates and discounts are the ordinary
 * record routes, which the entities bring with them. One question is not
 * ordinary, and every pricing surface asks it — so it is answered once,
 * here, rather than by each document working it out again.
 */
final class CatalogueActions {

	/**
	 * Registers them.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$catalogue = static fn(): Catalogue => $plugin->get( Catalogue::class );

		$registry->add(
			Op::make( 'catalogue.taxes_in_force', __( 'The tax rates on a day', 'cliezoo' ) )
				->describe(
					__(
						'The tax rates that applied on a given day. A rate is not edited when it changes — it ends and another begins — so a document dated in March is taxed the way March was taxed.',
						'cliezoo'
					)
				)
				->input(
					array(
						'on' => array(
							'type'    => 'string',
							'default' => '',
						),
					)
				)
				->allow( static fn( Actor $actor ): bool => ! $actor->is_guest() )
				->run(
					static fn( Actor $actor, array $in ): array => $catalogue()->taxes_on(
						$actor,
						(string) ( $in['on'] ?? '' )
					)
				)
				->rest( 'GET', '/tax_rates/in-force' )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);
	}
}
