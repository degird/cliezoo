<?php
/**
 * App and public routes (/dash, /cz).
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Core\App;

use Cliezoo\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the app base (default `/dash`, team and clients) and the public
 * base (default `/cz`, token pages), serves the isolated shell templates and
 * handles plain permalinks with `?cliezoo=/dash/...` (Blueprint §11.2–§11.3,
 * §31.4). The bases live in one small autoloaded option.
 */
final class AppRouter {

	public const OPTION = 'cliezoo_routes';

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Which shell this request renders: '', 'app' or 'public'.
	 *
	 * @var string
	 */
	private string $context = '';

	/**
	 * Path inside the base (without leading slash).
	 *
	 * @var string
	 */
	private string $path = '';

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Current bases.
	 *
	 * @return array{app: string, public: string}
	 */
	public static function bases(): array {
		$routes = get_option( self::OPTION, array() );
		$routes = is_array( $routes ) ? $routes : array();
		return array(
			'app'    => (string) ( $routes['app'] ?? 'dash' ),
			'public' => (string) ( $routes['public'] ?? 'cz' ),
		);
	}

	/**
	 * Asks for the rewrite rules to be rebuilt on the next request.
	 *
	 * Kept in the routes option, which every request reads already, rather
	 * than in a transient: one that is not there is a query on every
	 * request of a site without an object cache.
	 *
	 * @return void
	 */
	public static function ask_for_flush(): void {
		$routes          = get_option( self::OPTION, array() );
		$routes          = is_array( $routes ) ? $routes : array();
		$routes['flush'] = 1;
		update_option( self::OPTION, $routes, true );
	}

	/**
	 * Whether the rewrite rules were asked to be rebuilt.
	 *
	 * @return bool
	 */
	public static function flush_asked(): bool {
		$routes = get_option( self::OPTION, array() );
		return is_array( $routes ) && ! empty( $routes['flush'] );
	}

	/**
	 * Whether pretty permalinks are on.
	 *
	 * @return bool
	 */
	public static function pretty(): bool {
		return '' !== (string) get_option( 'permalink_structure' );
	}

	/**
	 * Absolute app URL (with trailing slash), honouring plain permalinks.
	 *
	 * @param string $path Path inside the app.
	 * @return string
	 */
	public static function app_url( string $path = '', string $for = '' ): string {
		// On the studio's own domain the app is the whole site, so it
		// has no base at all. A link made for a client goes there even
		// when it is made from a request that arrived elsewhere: that
		// is what putting the portal on a domain of its own is for.
		if ( PortalDomain::on_it() || ( 'client' === $for && '' !== PortalDomain::host() ) ) {
			return PortalDomain::url( $path );
		}
		$base = self::bases()['app'];
		if ( ! self::pretty() ) {
			return add_query_arg( 'cliezoo', '/' . $base . '/' . ltrim( $path, '/' ), home_url( '/' ) );
		}
		return home_url( '/' . $base . '/' . ltrim( $path, '/' ) );
	}

	/**
	 * Absolute public URL.
	 *
	 * @param string $path Path inside the public base.
	 * @return string
	 */
	public static function public_url( string $path = '' ): string {
		$base = self::bases()['public'];
		if ( ! self::pretty() ) {
			return add_query_arg( 'cliezoo', '/' . $base . '/' . ltrim( $path, '/' ), home_url( '/' ) );
		}
		return home_url( '/' . $base . '/' . ltrim( $path, '/' ) );
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_action( 'init', array( PortalDomain::class, 'answer_check' ), 1 );
		add_action( 'init', array( $this, 'rewrites' ), 5 );
		add_filter( 'query_vars', array( $this, 'query_vars' ) );
		add_action( 'parse_request', array( $this, 'detect' ), 0 );
		add_filter( 'template_include', array( $this, 'template' ), 9999 );
		add_filter( 'cliezoo_app_url', static fn( $url, string $for = '' ): string => self::app_url( '', $for ), 10, 2 );
		add_filter( 'cliezoo_public_url', static fn(): string => self::public_url() );
		add_filter( 'redirect_canonical', array( $this, 'no_canonical_redirect' ) );
		add_action( 'init', array( $this, 'maybe_flush' ), 99 );
		// A page made later never takes the app's or the public links'
		// address: WordPress gives it a free slug, as for its own reserved ones.
		add_filter( 'wp_unique_post_slug', array( self::class, 'keep_bases_free' ), 10, 6 );
		add_action( 'admin_notices', array( self::class, 'moved_notice' ) );
	}

	/**
	 * Rewrite rules for both bases.
	 *
	 * @return void
	 */
	public function rewrites(): void {
		$bases = self::bases();
		add_rewrite_rule( '^' . preg_quote( $bases['app'], '/' ) . '(?:/(.*))?/?$', 'index.php?cliezoo_app=1&cliezoo_path=$matches[1]', 'top' );
		add_rewrite_rule( '^' . preg_quote( $bases['public'], '/' ) . '/(.+?)/?$', 'index.php?cliezoo_public=1&cliezoo_path=$matches[1]', 'top' );
	}

	/**
	 * Flushes rules once after activation or a base change, or when another
	 * plugin's flush dropped ours (a cheap check of the autoloaded rules; never
	 * a flush per request).
	 *
	 * @return void
	 */
	public function maybe_flush(): void {
		$asked = self::flush_asked();
		$flush = $asked;
		if ( ! $flush && self::pretty() ) {
			$rules = get_option( 'rewrite_rules' );
			$flush = is_array( $rules ) && ! isset( $rules[ '^' . preg_quote( self::bases()['app'], '/' ) . '(?:/(.*))?/?$' ] );
		}
		if ( $flush ) {
			if ( $asked ) {
				$routes = (array) get_option( self::OPTION, array() );
				unset( $routes['flush'] );
				update_option( self::OPTION, $routes, true );
			}
			flush_rewrite_rules( false );
		}
	}

	/**
	 * Query vars.
	 *
	 * @param string[] $vars Vars.
	 * @return string[]
	 */
	public function query_vars( array $vars ): array {
		return array_merge( $vars, array( 'cliezoo_app', 'cliezoo_public', 'cliezoo_path', 'cliezoo' ) );
	}

	/**
	 * Detects app/public requests (pretty permalinks or the ?cliezoo= fallback).
	 *
	 * @param \WP $wp WordPress request.
	 * @return void
	 */
	public function detect( \WP $wp ): void {
		$bases = self::bases();
		// The portal domain has no base: the app starts at its root.
		// REST is left alone — the API answers on every host the site
		// does, and the app running on this one needs it.
		if ( PortalDomain::on_it() && empty( $wp->query_vars['rest_route'] ) ) {
			$asked  = trim( (string) $wp->request, '/' );
			// Token pages keep their own base there as well: a signing
			// link is not part of the app and must not be handed to it.
			$public = $asked === $bases['public'] || str_starts_with( $asked . '/', $bases['public'] . '/' );
			$this->context = $public ? 'public' : 'app';
			$this->path    = $public
				? ltrim( substr( $asked, strlen( $bases['public'] ) ), '/' )
				// A link to /dash on the portal domain is the same app,
				// so the base it does not need there is dropped.
				: ltrim( preg_replace( '#^' . preg_quote( $bases['app'], '#' ) . '(?:/|$)#', '', $asked ) ?? $asked, '/' );
		} elseif ( ! empty( $wp->query_vars['cliezoo_app'] ) ) {
			$this->context = 'app';
			$this->path    = (string) ( $wp->query_vars['cliezoo_path'] ?? '' );
		} elseif ( ! empty( $wp->query_vars['cliezoo_public'] ) ) {
			$this->context = 'public';
			$this->path    = (string) ( $wp->query_vars['cliezoo_path'] ?? '' );
		} elseif ( isset( $_GET['cliezoo'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing parameter.
			$route = '/' . trim( sanitize_text_field( wp_unslash( $_GET['cliezoo'] ) ), '/' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing parameter.
			if ( str_starts_with( $route . '/', '/' . $bases['app'] . '/' ) ) {
				$this->context = 'app';
				$this->path    = ltrim( substr( $route, strlen( $bases['app'] ) + 1 ), '/' );
			} elseif ( str_starts_with( $route . '/', '/' . $bases['public'] . '/' ) ) {
				$this->context = 'public';
				$this->path    = ltrim( substr( $route, strlen( $bases['public'] ) + 1 ), '/' );
			}
		}
		if ( '' === $this->context ) {
			return;
		}
		$this->path = trim( (string) preg_replace( '#[^A-Za-z0-9/_\-.@]#', '', $this->path ), '/' );
		// Nothing below is a WordPress query: avoid a 404 from the main query.
		$wp->query_vars = array_merge(
			$wp->query_vars,
			array(
				'cliezoo_app'    => 'app' === $this->context ? 1 : 0,
				'cliezoo_public' => 'public' === $this->context ? 1 : 0,
			)
		);
		( new Shell( $this->plugin ) )->prepare( $this->context, $this->path );
	}

	/**
	 * Current context ('', 'app', 'public').
	 *
	 * @return string
	 */
	public function context(): string {
		return $this->context;
	}

	/**
	 * Uses the isolated shell template on app/public routes.
	 *
	 * @param string $template Theme template.
	 * @return string
	 */
	public function template( string $template ): string {
		if ( '' === $this->context ) {
			return $template;
		}
		global $wp_query;
		$wp_query->is_404 = false;
		status_header( 200 );
		return CLIEZOO_PATH . 'templates/' . ( 'app' === $this->context ? 'app-shell.php' : 'public-shell.php' );
	}

	/**
	 * Stops WordPress from "correcting" app URLs.
	 *
	 * @param string|false $redirect Redirect.
	 * @return string|false
	 */
	public function no_canonical_redirect( $redirect ) {
		return '' !== $this->context ? false : $redirect;
	}

	/**
	 * Why a base cannot be used (empty when free).
	 *
	 * @param string $base Candidate base ("dash").
	 * @param string $kind app|public.
	 * @return string[] Problems.
	 */
	public static function conflicts( string $base, string $kind = 'app' ): array {
		$problems = array();
		$base     = trim( strtolower( $base ), '/' );
		if ( ! preg_match( '/^[a-z0-9][a-z0-9\-]{1,39}$/', $base ) ) {
			$problems[] = __( 'Use 2–40 lower-case letters, numbers or dashes.', 'cliezoo' );
			return $problems;
		}
		$reserved = array( 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'feed', 'comments', 'search', 'page', 'author', 'tag', 'category', 'embed', 'trackback', 'attachment', 'login', 'admin', 'dashboard', 'sitemap', 'robots' );
		if ( in_array( $base, $reserved, true ) ) {
			$problems[] = __( 'This address is reserved by WordPress.', 'cliezoo' );
		}
		$other = self::bases()[ 'app' === $kind ? 'public' : 'app' ];
		if ( $base === $other ) {
			$problems[] = __( 'The app and public addresses must be different.', 'cliezoo' );
		}
		$page = get_page_by_path( $base, OBJECT, array( 'page', 'post' ) );
		if ( $page ) {
			/* translators: %s: page title. */
			$problems[] = sprintf( __( 'A page or post already uses this address ("%s").', 'cliezoo' ), get_the_title( $page ) );
		}
		if ( term_exists( $base ) ) {
			$problems[] = __( 'A category or tag already uses this address.', 'cliezoo' );
		}
		global $wp_rewrite;
		$bases = self::bases();
		// Early in a request (activation from a script, a new site on a
		// network) WordPress may not have made its rewrite object yet: the
		// saved rules say the same.
		$rules = $wp_rewrite instanceof \WP_Rewrite ? $wp_rewrite->wp_rewrite_rules() : get_option( 'rewrite_rules' );
		foreach ( is_array( $rules ) ? $rules : array() as $pattern => $query ) {
			if ( str_contains( (string) $query, 'cliezoo_' ) || str_starts_with( (string) $pattern, '^' . preg_quote( $bases[ $kind ], '/' ) ) ) {
				continue;
			}
			if ( @preg_match( '#' . $pattern . '#', $base ) || @preg_match( '#' . $pattern . '#', $base . '/x' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Third-party patterns may be invalid PCRE.
				if ( ! str_contains( (string) $query, 'pagename=' ) && ! str_contains( (string) $query, 'name=' ) && ! str_contains( (string) $query, 'attachment=' ) ) {
					/* translators: %s: rewrite query. */
					$problems[] = sprintf( __( 'Another plugin handles this address (%s).', 'cliezoo' ), mb_substr( (string) $query, 0, 60 ) );
					break;
				}
			}
		}
		return $problems;
	}

	/**
	 * Addresses tried, in order, when the one in use is taken.
	 */
	private const FALLBACKS = array(
		'app'    => array( 'dash', 'cliezoo', 'cliezoo-app', 'cliezoo-portal', 'cliezoo-workspace' ),
		'public' => array( 'cz', 'cliezoo-link', 'cliezoo-share', 'cliezoo-public', 'cz-link' ),
	);

	/**
	 * Option holding the addresses activation had to move, until an
	 * administrator has been told.
	 */
	public const MOVED_OPTION = 'cliezoo_routes_moved';

	/**
	 * Makes sure the app and public addresses take nothing that already
	 * exists, before any rewrite rule for them is added (activation).
	 *
	 * The rules are added ahead of WordPress's own ('top'), so an address
	 * a page, a post, a term or another plugin already answers would hide
	 * it. Each address in use is checked with conflicts(); one that is
	 * taken moves to the first free fallback, and an administrator is told
	 * which. An address that is free stays as it is.
	 *
	 * @return array<string, array{from: string, to: string}> What moved.
	 */
	public static function claim_bases(): array {
		$moved = array();
		foreach ( self::FALLBACKS as $kind => $candidates ) {
			$current = self::bases()[ $kind ];
			if ( array() === self::conflicts( $current, $kind ) ) {
				continue;
			}
			$free = '';
			foreach ( $candidates as $candidate ) {
				if ( $candidate !== $current && array() === self::conflicts( $candidate, $kind ) ) {
					$free = $candidate;
					break;
				}
			}
			for ( $i = 2; '' === $free && $i < 50; $i++ ) {
				$candidate = $candidates[1] . '-' . $i;
				if ( array() === self::conflicts( $candidate, $kind ) ) {
					$free = $candidate;
				}
			}
			if ( '' === $free ) {
				continue;
			}
			$routes          = get_option( self::OPTION, array() );
			$routes          = is_array( $routes ) ? $routes : array();
			$routes[ $kind ] = $free;
			update_option( self::OPTION, $routes, true );
			$moved[ $kind ] = array(
				'from' => $current,
				'to'   => $free,
			);
		}
		if ( $moved ) {
			update_option( self::MOVED_OPTION, $moved, false );
			self::ask_for_flush();
		}
		return $moved;
	}

	/**
	 * `wp_unique_post_slug`: a top-level page or post never gets the app's
	 * or the public links' address as its slug, which would make it
	 * unreachable.
	 *
	 * @param string $slug          The slug WordPress chose.
	 * @param int    $post_id       Post.
	 * @param string $status        Status.
	 * @param string $post_type     Post type.
	 * @param int    $post_parent   Parent.
	 * @param string $original_slug The slug asked for.
	 * @return string
	 */
	public static function keep_bases_free( $slug, $post_id, $status, $post_type, $post_parent, $original_slug ): string {
		unset( $post_id, $status, $original_slug );
		$slug = (string) $slug;
		if ( (int) $post_parent > 0 || ! in_array( (string) $post_type, array( 'page', 'post' ), true ) || ! in_array( $slug, self::bases(), true ) ) {
			return $slug;
		}
		$taken = self::bases();
		for ( $i = 2; $i < 100; $i++ ) {
			$try = $slug . '-' . $i;
			if ( ! in_array( $try, $taken, true ) && ! get_page_by_path( $try, OBJECT, array( 'page', 'post' ) ) ) {
				return $try;
			}
		}
		return $slug . '-' . wp_rand( 100, 999 );
	}

	/**
	 * `admin_notices`: tells an administrator, once, that activation moved
	 * an address because something on the site already used it.
	 *
	 * @return void
	 */
	public static function moved_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$moved = get_option( self::MOVED_OPTION );
		if ( ! is_array( $moved ) || array() === $moved ) {
			return;
		}
		delete_option( self::MOVED_OPTION );
		foreach ( $moved as $kind => $change ) {
			$message = 'app' === $kind
				/* translators: 1: the address that was taken, 2: the address used instead. */
				? __( 'Cliezoo: the address /%1$s/ is already used on this site, so the Cliezoo app is at /%2$s/ instead. You can change it in Cliezoo → Settings → Advanced.', 'cliezoo' )
				/* translators: 1: the address that was taken, 2: the address used instead. */
				: __( 'Cliezoo: the address /%1$s/ is already used on this site, so Cliezoo\'s public links use /%2$s/ instead. You can change it in Cliezoo → Settings → Advanced.', 'cliezoo' );
			printf(
				'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
				esc_html( sprintf( $message, (string) ( $change['from'] ?? '' ), (string) ( $change['to'] ?? '' ) ) )
			);
		}
	}

	/**
	 * Changes a base after a conflict check and flushes rewrites once.
	 *
	 * @param string $kind app|public.
	 * @param string $base New base.
	 * @return string[] Problems (empty on success).
	 */
	public static function change_base( string $kind, string $base ): array {
		$base     = trim( strtolower( $base ), '/' );
		$problems = self::conflicts( $base, $kind );
		if ( $problems ) {
			return $problems;
		}
		$routes          = self::bases();
		$routes[ $kind ] = $base;
		update_option( self::OPTION, $routes, true );
		self::ask_for_flush();
		return array();
	}
}
