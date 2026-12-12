<?php
/**
 * Who may use the API from outside the app.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Auth;

use Cliezoo\Core\Actions\Action;
use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Platform\Mcp\Catalogue;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Roles;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * The app and the public API are the same REST routes (Blueprint §10.4):
 * the app signs its requests with the WordPress REST nonce of a browser
 * session, and anything else — a script, Zapier, a phone app — signs in
 * with a WordPress Application Password. Using the API that way is a
 * permission of its own, "API and webhooks" (`settings_api`), and it can
 * be given to any role without giving that role anything else (cliezoo.md
 * §6.39, the fix for Kitchen, where only a role with every other
 * permission can have it).
 *
 * In Free the built-in roles are fixed, so the permission is delegated by
 * naming roles in Settings → Security (`security.api_roles`); Pro's
 * custom roles carry the toggle in their own matrix. Either way the check
 * is the toggle, on every Cliezoo route, before anything runs.
 */
final class ApiAccess {

	/**
	 * Operations that administer the site, kept to the app.
	 *
	 * The API is for a business's own data: leads, clients, contacts, files.
	 * Nothing outside the app (a script, Zapier, a phone app, an AI agent
	 * through the Abilities API) may sign anybody in, change how anybody
	 * signs in, add or remove people, change roles or who can reach what,
	 * connect or disconnect a service, or change the site's settings. Those
	 * run only for a person signed in to the app in their browser, where
	 * WordPress checks the REST nonce of their session. Changing a member's
	 * role or status is held back the same way, in
	 * PermissionsModule::guard_member_update().
	 *
	 * An entry ending in `.*` names a family: every operation in it that
	 * changes something (its reads stay open). Any other entry is one
	 * operation, refused whether it reads or writes. Add-ons add theirs
	 * through the `cliezoo_in_app_only` filter.
	 *
	 * Written out, like Careful's lists, so a new administrative operation
	 * is added beside its kin rather than remembered in its own file.
	 */
	public const IN_APP_ONLY = array(
		// How somebody signs in.
		'auth.*',
		'passkeys.*',
		'sessions.*',
		'api_keys.*',
		// Who is on the team and in the portal.
		'members.*',
		'contacts.invite',
		'contacts.invite_resend',
		'contacts.invite_cancel',
		'contacts.portal',
		'clients.portal',
		'portal.impersonate',
		'portal.stop_impersonating',
		'portal.invite_colleague',
		'portal.approve_colleague',
		'portal.decline_colleague',
		// Who can reach which records.
		'access.*',
		'projects.set_team',
		'project_members.*',
		'portal_settings.*',
		// How clients are asked to pay.
		'gateway_accounts.*',
		'manual_payment_methods.*',
		// The site's settings, setup and connected services.
		'settings.*',
		'setup.*',
		'safe_mode.*',
		'modules.*',
		'numbering.*',
		'app_urls.*',
		'portal_domain.*',
		'custom_fields.*',
		'email_templates.*',
		'gateways.*',
		'ai.providers.*',
		'mcp.*',
		'portal.save',
		'email.smtp_check',
		'leads.intake_key',
		'leads.intake_off',
		// Wiping the workspace.
		'workspace.erase',
		'workspace.erase_preview',
	);

	/**
	 * Guards against settings being read while the matrices are built.
	 *
	 * @var bool
	 */
	private static bool $busy = false;

	/**
	 * The in-app-only list, with what add-ons add.
	 *
	 * @var array<int, string>|null
	 */
	private static ?array $in_app_only = null;

	/**
	 * Whether this request came from outside the app.
	 *
	 * WordPress sets `$wp_rest_application_password_uuid` when a request
	 * was signed in with an Application Password. Sites that add another
	 * way in (OAuth, JWT) say so through the filter.
	 *
	 * @return bool
	 */
	public static function is_api_request(): bool {
		$application_password = ! empty( $GLOBALS['wp_rest_application_password_uuid'] );
		/**
		 * Whether the current request is an API request from outside the
		 * app (subject to the "API and webhooks" permission).
		 *
		 * @param bool $api Default: signed in with an Application Password.
		 */
		return (bool) apply_filters( 'cliezoo_is_api_request', $application_password );
	}

	/**
	 * Whether an actor may use the API.
	 *
	 * @param Actor $actor Actor.
	 * @return bool
	 */
	public static function allowed( Actor $actor ): bool {
		return $actor->is_system() || $actor->allows( 'settings_api' );
	}

	/**
	 * The refusal for somebody whose role may not use the API.
	 *
	 * @return ActionError
	 */
	public static function refusal(): ActionError {
		return new ActionError( 'cliezoo_api_not_allowed', __( 'Your role may not use the Cliezoo API. An owner or admin can allow it in Settings → Security.', 'cliezoo' ), 403 );
	}

	/**
	 * `cliezoo_action_gate`: refuses API requests from roles without the permission.
	 *
	 * @param ActionError|null $refusal Refusal so far.
	 * @param Action           $action  Action.
	 * @param Actor            $actor   Actor.
	 * @return ActionError|null
	 */
	public static function gate( $refusal, Action $action, Actor $actor ) {
		if ( $refusal || $actor->is_system() || ! self::is_remote( $actor ) ) {
			return $refusal;
		}
		// What makes or changes a way of signing in is done in the app,
		// signed in: a key or token that could add a passkey or mint a
		// password would outlast its own revocation.
		if ( ! empty( $action->resolved_meta()['signed_in'] ) ) {
			return new ActionError( 'cliezoo_signed_in_only', __( 'This is done in the app, signed in — not with an API key or app.', 'cliezoo' ), 403 );
		}
		// Nothing outside the app administers the site.
		if ( self::in_app_only( $action ) ) {
			return self::in_app_refusal();
		}
		if ( $actor->is_guest() || ! self::is_api_request() || self::allowed( $actor ) || self::agent_tool( $action, $actor ) ) {
			return $refusal;
		}
		return self::refusal();
	}

	/**
	 * Whether this actor arrived from outside the app: an Application
	 * Password (or another way in an add-on adds, such as OAuth), or the
	 * WordPress Abilities API that AI tools call.
	 *
	 * @param Actor $actor Actor.
	 * @return bool
	 */
	public static function is_remote( Actor $actor ): bool {
		return 'ability' === $actor->channel || self::is_api_request();
	}

	/**
	 * Whether an operation administers the site, and so runs in the app only.
	 *
	 * @param Action $action The operation.
	 * @return bool
	 */
	public static function in_app_only( Action $action ): bool {
		if ( null === self::$in_app_only ) {
			/**
			 * Operations that administer the site and run only in the app,
			 * signed in, never through the API or the Abilities API.
			 *
			 * An entry ending in `.*` names every operation in that family
			 * that changes something; any other entry is one operation.
			 *
			 * @param array<int, string> $names Operation names and families.
			 */
			self::$in_app_only = array_values( array_map( 'strval', (array) apply_filters( 'cliezoo_in_app_only', self::IN_APP_ONLY ) ) );
		}
		$name = $action->name();
		// The tools an agent reaches the switched-on ones through are not
		// administration: what they run is that tool, gated as itself.
		if ( in_array( $name, Catalogue::FINDERS, true ) ) {
			return false;
		}
		$write = empty( $action->resolved_meta()['readonly'] );
		foreach ( self::$in_app_only as $entry ) {
			if ( str_ends_with( $entry, '.*' ) ) {
				if ( $write && str_starts_with( $name, substr( $entry, 0, -1 ) ) ) {
					return true;
				}
			} elseif ( $entry === $name ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Forgets the in-app-only list, so the next check reads the filter again.
	 *
	 * @return void
	 */
	public static function flush(): void {
		self::$in_app_only = null;
	}

	/**
	 * The refusal for an administrative operation asked for from outside the app.
	 *
	 * @return ActionError
	 */
	public static function in_app_refusal(): ActionError {
		return new ActionError( 'cliezoo_in_app_only', __( 'This can only be done in the Cliezoo app, signed in — not through the API.', 'cliezoo' ), 403 );
	}

	/**
	 * Whether this is an agent calling one of the MCP server's tools.
	 *
	 * The agent signs in with an application password, so its calls are
	 * API requests, and the AI Agent role does not have the API permission:
	 * every call the MCP page sets an agent up to make was refused. The
	 * server's own switches decide what an agent may reach — the server on,
	 * and the tool among those turned on — so a tool the server offers
	 * passes here, and nothing else does. Only for the AI Agent role: a
	 * person whose role was left without the API does not get it back by
	 * calling the same operations as abilities.
	 *
	 * @param Action $action The operation.
	 * @param Actor  $actor  Who.
	 * @return bool
	 */
	private static function agent_tool( Action $action, Actor $actor ): bool {
		$plugin = cliezoo();
		if ( 'ability' !== $actor->channel || 'ai_agent' !== $actor->role || ! $plugin->container()->has( Catalogue::class ) || ! $plugin->settings()->get( 'mcp', 'enabled', false ) ) {
			return false;
		}
		// The three tools that reach them, when the server offers a search;
		// what they reach is checked again here, call by call.
		if ( in_array( $action->name(), Catalogue::FINDERS, true ) ) {
			return 'every' !== (string) $plugin->settings()->get( 'mcp', 'offer', 'search' );
		}
		return in_array( $action->name(), array_column( $plugin->get( Catalogue::class )->enabled(), 'action' ), true );
	}

	/**
	 * `cliezoo_route_allowed`: the same for hand-written routes (downloads, uploads).
	 *
	 * @param mixed $allowed Decision so far.
	 * @return mixed True, or a WP_Error.
	 */
	public static function route_gate( $allowed ) {
		if ( true !== $allowed || ! self::is_api_request() ) {
			return $allowed;
		}
		$actor = cliezoo()->actor();
		if ( $actor->is_guest() || self::allowed( $actor ) ) {
			return $allowed;
		}
		return self::refusal()->to_wp_error();
	}

	/**
	 * `cliezoo_role_matrices`: gives the roles named in Settings → Security
	 * the API permission, and nothing else.
	 *
	 * @param array<string, array<string, mixed>> $matrices Role key => matrix.
	 * @return array<string, array<string, mixed>>
	 */
	public static function delegate( array $matrices ): array {
		if ( self::$busy ) {
			return $matrices;
		}
		self::$busy = true;
		try {
			$roles = (array) cliezoo()->settings()->get( 'security', 'api_roles', array() );
		} finally {
			self::$busy = false;
		}
		foreach ( $roles as $role ) {
			$role = (string) $role;
			// Client roles are the portal: the API is for the team.
			if ( isset( $matrices[ $role ]['toggles'] ) && ! in_array( $role, Roles::CLIENT_ROLES, true ) ) {
				$matrices[ $role ]['toggles']['settings_api'] = true;
			}
		}
		return $matrices;
	}
}
