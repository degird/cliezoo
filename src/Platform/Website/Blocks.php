<?php
/**
 * The blocks and shortcodes themselves.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Website;

use Cliezoo\Core\App\AppRouter;
use Cliezoo\Core\App\Assets;
use Cliezoo\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Four blocks and two shortcodes, all rendered on the server.
 *
 * Server-rendered on purpose. What a block saves is the record's uid, and what
 * a reader should get is whatever that record says *now* — whether the form is
 * still published, whether the booking page still exists, whether the visitor
 * is signed in. A block that saved its own HTML would be a snapshot of all
 * three, kept in the post's content and wrong from the first time any of them
 * changed.
 */
final class Blocks {

	/**
	 * Blocks, and the directory each one's block.json is in.
	 */
	private const BLOCKS = array( 'form', 'booking', 'login', 'portal-link' );

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Registers the blocks and the shortcodes.
	 *
	 * @return void
	 */
	public function register(): void {
		// A booking page is Cliezoo Pro's; without it there is nothing to book.
		$booking = $this->plugin->get( Embedding::class )->offered( 'booking' );
		foreach ( self::BLOCKS as $block ) {
			$dir = CLIEZOO_PATH . 'blocks/' . $block;
			if ( ! is_readable( $dir . '/block.json' ) || ( 'booking' === $block && ! $booking ) ) {
				continue;
			}
			register_block_type(
				$dir,
				array( 'render_callback' => array( $this, 'render_' . str_replace( '-', '_', $block ) ) )
			);
		}

		// A shortcode reaches where a block cannot: the classic editor, a
		// widget, a theme template, and every page builder.
		add_shortcode( 'cliezoo_form', array( $this, 'form_shortcode' ) );
		if ( $booking ) {
			add_shortcode( 'cliezoo_booking', array( $this, 'booking_shortcode' ) );
		}

		// The scripts are registered where they are used — the editor here,
		// an embed when one renders (embedded()) — rather than on every
		// request, which has no use for six bundles' files read and
		// registered. Before the editor enqueues the blocks' script (10).
		add_action(
			'enqueue_block_editor_assets',
			static function () use ( $booking ): void {
				Assets::register();
				// The editor registers the same blocks the server does, and no other.
				wp_add_inline_script( 'cliezoo-blocks', 'window.cliezooBlocks = ' . wp_json_encode( array( 'booking' => $booking ) ) . ';', 'before' );
			},
			1
		);
	}

	/**
	 * `[cliezoo_form id="…"]`.
	 *
	 * @param array<string, string>|string $atts Attributes.
	 * @return string
	 */
	public function form_shortcode( $atts ): string {
		return $this->embedded( 'form', is_array( $atts ) ? $atts : array() );
	}

	/**
	 * `[cliezoo_booking id="…"]`.
	 *
	 * @param array<string, string>|string $atts Attributes.
	 * @return string
	 */
	public function booking_shortcode( $atts ): string {
		return $this->embedded( 'booking', is_array( $atts ) ? $atts : array() );
	}

	/**
	 * The `cliezoo/form` block.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string
	 */
	public function render_form( array $attributes ): string {
		return $this->embedded( 'form', $attributes );
	}

	/**
	 * The `cliezoo/booking` block.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string
	 */
	public function render_booking( array $attributes ): string {
		return $this->embedded( 'booking', $attributes );
	}

	/**
	 * The `cliezoo/login` block: a way in, and never a second sign-in form.
	 *
	 * This plugin has one sign-in, and it carries the lockouts, the second
	 * factor, the passkeys, the magic links and the log of who got in. A form
	 * drawn into somebody's page would be a second one of those to keep in step
	 * with the first, on a page whose markup the theme can change — so this is
	 * a link to the real one. Somebody already signed in is not asked to sign
	 * in again; they are shown the way to their work.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string
	 */
	public function render_login( array $attributes ): string {
		$actor = $this->plugin->actor();
		$in    = ! $actor->is_guest();
		$label = trim( (string) ( $attributes['label'] ?? '' ) );
		if ( '' === $label ) {
			// The studio's own name, not the vendor's: "Open Cliezoo" was what
			// a signed-in client read on the studio's website (F-0043).
			$label = $in
				? sprintf(
					/* translators: %s: the studio's name. */
					__( 'Open %s', 'cliezoo' ),
					(string) $this->plugin->settings()->get( 'workspace', 'name', get_bloginfo( 'name' ) )
				)
				: __( 'Sign in', 'cliezoo' );
		}
		return $this->link(
			$in ? AppRouter::app_url() : AppRouter::app_url( 'login' ),
			$label,
			'login'
		);
	}

	/**
	 * The `cliezoo/portal-link` block: the client's own way in.
	 *
	 * A client signed in goes to their portal — which is on the studio's own
	 * domain when they have set one up, because that is what setting one up is
	 * for. Anybody else is offered the sign-in, since "your portal" is not an
	 * address that means anything until we know whose.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string
	 */
	public function render_portal_link( array $attributes ): string {
		$actor = $this->plugin->actor();
		$label = trim( (string) ( $attributes['label'] ?? '' ) );
		if ( '' === $label ) {
			$label = $actor->is_client()
				? __( 'Go to your portal', 'cliezoo' )
				: __( 'Client sign-in', 'cliezoo' );
		}
		return $this->link(
			$actor->is_client()
				? AppRouter::app_url( '', 'client' )
				: AppRouter::app_url( 'login' ),
			$label,
			'portal'
		);
	}

	/**
	 * One frame, from either a block's attributes or a shortcode's.
	 *
	 * @param string               $kind form|booking.
	 * @param array<string, mixed> $atts Attributes.
	 * @return string
	 */
	private function embedded( string $kind, array $atts ): string {
		$uid = trim( (string) ( $atts['id'] ?? $atts[ $kind ] ?? '' ) );
		if ( '' === $uid ) {
			return '';
		}
		$frame = $this->plugin->get( Embedding::class )->frame(
			$kind,
			strtoupper( $uid ),
			trim( (string) ( $atts['title'] ?? '' ) ),
			(int) ( $atts['height'] ?? 520 )
		);
		if ( '' === $frame ) {
			return '';
		}
		// Only when there is something to size: a page with no embed on it
		// should not fetch the script that sizes one.
		Assets::register();
		if ( wp_script_is( 'cliezoo-embed', 'registered' ) ) {
			wp_enqueue_script( 'cliezoo-embed' );
		}
		return $frame;
	}

	/**
	 * A plain link, with a class a theme can style and nothing inline.
	 *
	 * @param string $url   Where it goes.
	 * @param string $label What it says.
	 * @param string $what  login|portal, for the class name.
	 * @return string
	 */
	private function link( string $url, string $label, string $what ): string {
		return sprintf(
			'<a class="cliezoo-link cliezoo-link--%1$s wp-element-button" href="%2$s">%3$s</a>',
			esc_attr( $what ),
			esc_url( $url ),
			esc_html( $label )
		);
	}
}
