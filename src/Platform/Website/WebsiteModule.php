<?php
/**
 * Cliezoo on the website it is installed on: blocks and shortcodes.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Website;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The studio's website is WordPress, and the most ordinary thing anybody
 * expects of a WordPress plugin is to put the enquiry form on the Contact page
 * (Blueprint §8.8, cliezoo.md §6.28). Until this module there was no way to:
 * the address could be copied and linked to, which is a link to a form and not
 * a form on the page.
 *
 * Four blocks and two shortcodes, and the shortcodes matter as much as the
 * blocks — a page built in the classic editor, a widget, a theme template and a
 * page builder can all run a shortcode, and only the block editor can place a
 * block.
 *
 * What each one renders is deliberately narrow. A form and a booking page are
 * framed, for the reasons {@see Embedding} gives. Signing in and the portal
 * link are a link and nothing more: this plugin has one sign-in, with its
 * lockouts, its second factor and its passkeys, and a second one drawn into a
 * page would be a second authentication surface to keep in step with the first.
 */
final class WebsiteModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'website';
	}

	/**
	 * Nothing else depends on this and it holds no records, so it can be
	 * switched off by a studio that does not want Cliezoo's blocks in their
	 * editor at all.
	 *
	 * {@inheritDoc}
	 */
	public function switchable(): bool {
		return true;
	}

	/**
	 * Registers the picker read, the blocks and the shortcodes.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( Embedding::class, static fn(): Embedding => new Embedding( $plugin ) );
		$plugin->container()->set( Blocks::class, static fn(): Blocks => new Blocks( $plugin ) );

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				WebsiteActions::register( $registry, $plugin );
			}
		);

		// Blocks are registered on init, and so are the shortcodes, so that
		// "is this module on" is answered once the plugin has booted rather
		// than at the moment the file loads.
		add_action(
			'init',
			static function () use ( $plugin ): void {
				$plugin->get( Blocks::class )->register();
			}
		);
	}
}
