<?php
/**
 * What the block editor needs to know.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Website;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Data\ListQuery;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One read, for the picker in the block editor.
 *
 * Whoever is placing the block has to choose a form, and has to be told when
 * the one they chose is not published — a block that renders nothing on the
 * live page and nothing in the editor either is a block that looks broken. So
 * this answers both questions at once: what there is, and which of it can
 * actually be embedded.
 *
 * Read through the ordinary list, so somebody only sees the forms and booking
 * pages their role reaches. "Published" means the record has a public link with
 * no passcode: a passcode on something embedded in a public page protects
 * nobody, so those are listed and marked unpublishable rather than hidden — the
 * person placing the block is the person who can go and change it.
 */
final class WebsiteActions {

	/**
	 * Registers them.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		$registry->add(
			Op::make( 'website.embeddable', __( 'What can go on a page', 'cliezoo' ) )
				->describe(
					__( 'The forms and booking pages that can be put on a WordPress page, and which of them are published.', 'cliezoo' )
				)
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin ): array {
						unset( $in );
						return array(
							'form'    => self::listed( $plugin, $actor, 'form' ),
							'booking' => self::listed( $plugin, $actor, 'booking' ),
						);
					}
				)
				->rest( 'GET', '/website/embeddable' )
				->readonly()
		);
	}

	/**
	 * One kind, as the picker shows it.
	 *
	 * @param Plugin $plugin Plugin.
	 * @param Actor  $actor  Actor.
	 * @param string $kind   form|booking.
	 * @return array<int, array<string, mixed>>
	 */
	private static function listed( Plugin $plugin, Actor $actor, string $kind ): array {
		$embed  = $plugin->get( Embedding::class );
		$entity = 'booking' === $kind ? 'meeting_types' : 'forms';
		if ( ! $embed->offered( $kind ) || 'none' === $actor->scope( $entity ) ) {
			return array();
		}
		$query        = new ListQuery();
		$query->limit = 200;
		$page         = $plugin->service( $entity )->list( $actor, $query );
		$out          = array();
		foreach ( (array) ( $page['data'] ?? array() ) as $row ) {
			$row   = (array) $row;
			$uid   = (string) ( $row['uid'] ?? '' );
			$out[] = array(
				'uid'       => $uid,
				'name'      => (string) ( $row['name'] ?? $row['title'] ?? '' ),
				'published' => $embed->published( $kind, $uid ),
			);
		}
		return $out;
	}
}
