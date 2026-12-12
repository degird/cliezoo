<?php
/**
 * Cliezoo's menu in wp-admin, and its Status page.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Core\Admin;

use Cliezoo\Core\App\AppRouter;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Health\Health;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cliezoo is a front-end application: the work happens at /dash, and
 * wp-admin is for installing, for the things WordPress itself owns, and
 * for finding the plugin again after activating it (Blueprint §4.1).
 *
 * So one menu: Welcome (what Cliezoo is, and what Pro adds, in Cliezoo's
 * own look on that page alone), Status (how the site is doing, and where
 * the rest lives, in WordPress's own styles), and a way into the app. It
 * is the only top-level menu: Cliezoo Pro adds its own pages under it.
 */
final class AdminPage {

	/**
	 * The menu slug, which is also the Welcome page's.
	 */
	public const SLUG = 'cliezoo';

	/**
	 * The Cliezoo mark for the menu, as an SVG shape (the C is an outline,
	 * not a stroke). It is used as a CSS mask filled with the menu's own text
	 * colour (menu_icon_css()), the way Dashicons take their colour: given to
	 * WordPress as the icon, it showed black until WordPress's svg-painter
	 * script recoloured it after the page loaded, so it flashed.
	 */
	public const MENU_ICON = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjkuMjUgMTAgODAgODAiPjxwYXRoIGZpbGw9ImJsYWNrIiBkPSJNNjguNCAyNS42QTM0LjUgMzQuNSAwIDEgMCA2OC40IDc0LjRBNi41IDYuNSAwIDAgMCA1OS4yIDY1LjJBMjEuNSAyMS41IDAgMSAxIDU5LjIgMzQuOEE2LjUgNi41IDAgMCAwIDY4LjQgMjUuNloiLz48cGF0aCBmaWxsPSJibGFjayIgZD0iTTc2IDM3Qzc4LjYgNDUuMDYgODAuOTQgNDcuNCA4OSA1MEM4MC45NCA1Mi42IDc4LjYgNTQuOTQgNzYgNjNDNzMuNCA1NC45NCA3MS4wNiA1Mi42IDYzIDUwQzcxLjA2IDQ3LjQgNzMuNCA0NS4wNiA3NiAzN1oiLz48L3N2Zz4=';

	/**
	 * The Status page.
	 */
	public const STATUS_SLUG = 'cliezoo-status';

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin the page speaks for.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Registers the menu.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_menu_icon' ) );
		WelcomePage::hooks();
	}

	/**
	 * The menu icon, drawn by CSS in the menu's text colour from the first
	 * paint — normal, hover, current and every admin colour scheme, as the
	 * Dashicons beside it — with no script recolouring it afterwards.
	 *
	 * Both values are this class's own constants (a slug and base64), so
	 * they go in as they are: HTML escaping would break the CSS.
	 *
	 * @return string
	 */
	public static function menu_icon_css(): string {
		$mask = "url('" . self::MENU_ICON . "') center / 20px 20px no-repeat";
		return '#adminmenu .toplevel_page_' . self::SLUG
			. ' div.wp-menu-image::before{content:"";display:block;width:20px;height:20px;margin:7px auto 0;padding:0;background-color:currentColor;-webkit-mask:' . $mask . ';mask:' . $mask . '}';
	}

	/**
	 * Gives the menu icon's CSS a handle of its own on every admin page,
	 * since the menu is on every admin page. A style with no file prints
	 * only its inline CSS, in the head, before the menu paints.
	 *
	 * @return void
	 */
	public static function enqueue_menu_icon(): void {
		wp_register_style( 'cliezoo-menu-icon', false, array(), CLIEZOO_VERSION );
		wp_enqueue_style( 'cliezoo-menu-icon' );
		wp_add_inline_style( 'cliezoo-menu-icon', self::menu_icon_css() );
	}

	/**
	 * Adds the menu, for whoever may run the workspace.
	 *
	 * @return void
	 */
	public function menu(): void {
		$welcome = array( new WelcomePage(), 'render' );
		add_menu_page(
			__( 'Cliezoo', 'cliezoo' ),
			__( 'Cliezoo', 'cliezoo' ),
			'cliezoo_manage_settings',
			self::SLUG,
			$welcome,
			// No icon for WordPress to paint: menu_icon_css() draws it.
			'none',
			30
		);
		add_submenu_page( self::SLUG, __( 'Welcome', 'cliezoo' ), __( 'Welcome', 'cliezoo' ), 'cliezoo_manage_settings', self::SLUG, $welcome );
		add_submenu_page( self::SLUG, __( 'Status', 'cliezoo' ), __( 'Status', 'cliezoo' ), 'cliezoo_manage_settings', self::STATUS_SLUG, array( $this, 'render' ) );
		// An address as the slug makes WordPress link straight to it.
		add_submenu_page( self::SLUG, __( 'Open Cliezoo', 'cliezoo' ), __( 'Open Cliezoo', 'cliezoo' ), 'cliezoo_manage_settings', AppRouter::app_url() );
	}

	/**
	 * The Status page. WordPress's own classes, no stylesheet of our own:
	 * a plugin has no business restyling somebody's admin.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'cliezoo_manage_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'cliezoo' ) );
		}
		$app    = AppRouter::app_url();
		$health = $this->plugin->get( Health::class )->last();
		$checks = (array) ( $health['checks'] ?? array() );
		$bad    = array_values(
			array_filter(
				$checks,
				static fn( array $check ): bool => in_array( (string) ( $check['status'] ?? '' ), array( 'warn', 'fail' ), true )
			)
		);

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Cliezoo', 'cliezoo' ) . '</h1>';
		echo '<p>' . esc_html__( 'Your workspace lives on the front end of this site. Everything — clients, projects, files, conversations and settings — is there.', 'cliezoo' ) . '</p>';

		echo '<p>';
		printf(
			'<a class="button button-primary" href="%1$s">%2$s</a> <a class="button" href="%3$s">%4$s</a>',
			esc_url( $app ),
			esc_html__( 'Open Cliezoo', 'cliezoo' ),
			esc_url( AppRouter::app_url( 'settings' ) ),
			esc_html__( 'Settings', 'cliezoo' )
		);
		echo '</p>';

		echo '<h2>' . esc_html__( 'How this site is doing', 'cliezoo' ) . '</h2>';
		if ( ! $checks ) {
			echo '<p>' . esc_html__( 'Nothing has been checked yet. Setup Health runs on its own, or you can open it now.', 'cliezoo' ) . '</p>';
		} elseif ( ! $bad ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %d: how many checks passed. */
					_n( '%d check passed, with nothing to do.', 'All %d checks passed, with nothing to do.', count( $checks ), 'cliezoo' ),
					count( $checks )
				)
			) . '</p>';
		} else {
			echo '<ul class="ul-disc">';
			foreach ( $bad as $check ) {
				echo '<li><strong>' . esc_html( (string) ( $check['label'] ?? '' ) ) . '</strong> — ' . esc_html( (string) ( $check['detail'] ?? '' ) );
				if ( ! empty( $check['fix'] ) ) {
					echo ' ' . esc_html( (string) $check['fix'] );
				}
				echo '</li>';
			}
			echo '</ul>';
		}
		printf(
			'<p><a class="button" href="%1$s">%2$s</a></p>',
			esc_url( AppRouter::app_url( 'settings/health' ) ),
			esc_html__( 'Open Setup Health', 'cliezoo' )
		);

		echo '<h2>' . esc_html__( 'Where things are', 'cliezoo' ) . '</h2>';
		echo '<ul class="ul-disc">';
		printf(
			'<li>%1$s <code>%2$s</code></li>',
			esc_html__( 'The workspace:', 'cliezoo' ),
			esc_html( $app )
		);
		printf(
			'<li>%1$s <code>%2$s</code></li>',
			esc_html__( 'Your clients sign in at:', 'cliezoo' ),
			esc_html( AppRouter::app_url() )
		);
		echo '<li>' . esc_html__( 'People, roles and permissions are in Cliezoo, not in WordPress users: a client of yours never sees wp-admin.', 'cliezoo' ) . '</li>';
		echo '</ul>';
		echo '</div>';
	}
}
