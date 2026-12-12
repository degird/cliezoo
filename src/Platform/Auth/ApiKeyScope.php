<?php
/**
 * What a Cliezoo API key can reach: the Cliezoo API, and nothing else.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Auth;

use Cliezoo\Core\Rest\RestServer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A key made in Cliezoo (ApiKeys) is a WordPress application password, and
 * an application password on its own opens every REST route its person may
 * use — including core's wp/v2 users, plugins, themes and settings — and
 * XML-RPC. A key made for Zapier must not be a way to administer the site,
 * so a Cliezoo key is held to the Cliezoo API:
 *
 * - It signs in only on REST requests: WordPress is told the password is
 *   wrong anywhere else (XML-RPC, or any other way in a site adds).
 * - On REST it reaches only routes under the Cliezoo namespace; every other
 *   route, core's included, answers 403 before it runs.
 * - Inside the Cliezoo API every administrative operation (signing in,
 *   people, roles, access, settings, keys) is refused for it as well, by
 *   ApiAccess::gate() and ApiAccess::IN_APP_ONLY.
 *
 * Application passwords a person made elsewhere (their WordPress profile)
 * are core's and are left as WordPress made them.
 */
final class ApiKeyScope {

	/**
	 * Hooks it in.
	 *
	 * @return void
	 */
	public static function hooks(): void {
		add_action( 'wp_authenticate_application_password_errors', array( self::class, 'only_on_rest' ), 10, 3 );
		// Before anything else looks at the request (the sandbox opens its
		// transaction at 0).
		add_filter( 'rest_pre_dispatch', array( self::class, 'only_cliezoo_routes' ), -1000, 3 );
	}

	/**
	 * `wp_authenticate_application_password_errors`: a Cliezoo key does not
	 * sign in outside the REST API.
	 *
	 * @param \WP_Error            $error Errors so far; adding one refuses the password.
	 * @param \WP_User             $user  The account.
	 * @param array<string, mixed> $item  The application password used.
	 * @return void
	 */
	public static function only_on_rest( $error, $user, $item ): void {
		if ( ! $error instanceof \WP_Error || ! $user instanceof \WP_User || ! is_array( $item ) ) {
			return;
		}
		if ( ! ApiKeys::owns( (int) $user->ID, (string) ( $item['uuid'] ?? '' ) ) ) {
			return;
		}
		/**
		 * Whether this is a REST request, where a Cliezoo key may sign in.
		 * WordPress sets REST_REQUEST for one; tests that call the REST
		 * server directly say so here.
		 *
		 * @param bool $rest Default: REST_REQUEST.
		 */
		if ( (bool) apply_filters( 'cliezoo_key_rest_request', defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		$error->add( 'cliezoo_key_rest_only', __( 'A Cliezoo API key works only with the Cliezoo REST API.', 'cliezoo' ) );
	}

	/**
	 * `rest_pre_dispatch`: a request signed with a Cliezoo key reaches only
	 * the Cliezoo namespace.
	 *
	 * @param mixed            $result  Result so far.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed The result, or a 403 WP_Error.
	 */
	public static function only_cliezoo_routes( $result, $server, $request ) {
		unset( $server );
		if ( ! $request instanceof \WP_REST_Request || ! self::signed_with_cliezoo_key() ) {
			return $result;
		}
		$route = (string) $request->get_route();
		$ours  = '/' . RestServer::NAMESPACE;
		if ( $route === $ours || str_starts_with( $route, $ours . '/' ) ) {
			return $result;
		}
		return new \WP_Error(
			'cliezoo_key_scope',
			__( 'A Cliezoo API key works only with the Cliezoo API. It cannot be used for the rest of WordPress.', 'cliezoo' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Whether the current request was signed in with a key made in Cliezoo.
	 *
	 * @return bool
	 */
	public static function signed_with_cliezoo_key(): bool {
		$uuid = (string) ( $GLOBALS['wp_rest_application_password_uuid'] ?? '' );
		$user = get_current_user_id();
		return '' !== $uuid && $user > 0 && ApiKeys::owns( $user, $uuid );
	}
}
