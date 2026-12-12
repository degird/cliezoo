<?php
/**
 * Cliezoo's links on the Plugins screen.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Core\Admin;

use Cliezoo\Core\App\AppRouter;
use Cliezoo\Core\ProState;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Under the plugin's name: Deactivate (WordPress's own), Settings, and Get
 * Pro while Pro is not installed. Beside the version and author WordPress
 * prints from the header: Docs. A link goes in only once the page it
 * points at exists, so there is no Tutorials link yet.
 */
final class PluginLinks {

	/**
	 * The documentation.
	 */
	public const DOCS_URL = 'https://cliezoo.com/docs/';

	/**
	 * Hooks the Plugins screen.
	 *
	 * @return void
	 */
	public static function hooks(): void {
		add_filter( 'plugin_action_links_' . plugin_basename( CLIEZOO_FILE ), array( self::class, 'actions' ) );
		add_filter( 'plugin_row_meta', array( self::class, 'row' ), 10, 2 );
	}

	/**
	 * Settings and Get Pro, after WordPress's own Deactivate.
	 *
	 * @param array<string|int, string> $links Links so far.
	 * @return array<string|int, string>
	 */
	public static function actions( $links ): array {
		$links             = (array) $links;
		$links['settings'] = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( AppRouter::app_url( 'settings' ) ),
			esc_html__( 'Settings', 'cliezoo' )
		);
		if ( ! ProState::installed() ) {
			// The column is narrow, so the line wraps; "Get Pro" wraps whole
			// rather than leaving "Get" at the end of one line and "Pro" on the next.
			$links['get_pro'] = self::external( ProState::PRICING_URL, __( 'Get Pro', 'cliezoo' ), '<b style="white-space:nowrap">%s</b>' );
		}
		return $links;
	}

	/**
	 * Docs, in Cliezoo's own row and nobody else's.
	 *
	 * @param array<int|string, string> $meta Version, author and the rest so far.
	 * @param string                    $file The row's plugin.
	 * @return array<int|string, string>
	 */
	public static function row( $meta, $file ): array {
		$meta = (array) $meta;
		if ( plugin_basename( CLIEZOO_FILE ) !== $file ) {
			return $meta;
		}
		$meta['docs'] = self::external( self::DOCS_URL, __( 'Docs', 'cliezoo' ) );
		return $meta;
	}

	/**
	 * A link that opens our site in a new tab.
	 *
	 * @param string $url   Address.
	 * @param string $label Text.
	 * @param string $wrap  Markup around the escaped text.
	 * @return string
	 */
	private static function external( string $url, string $label, string $wrap = '%s' ): string {
		return sprintf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
			esc_url( $url ),
			sprintf( $wrap, esc_html( $label ) )
		);
	}
}
