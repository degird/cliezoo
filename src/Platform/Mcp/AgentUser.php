<?php
/**
 * The user an agent acts as.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Mcp;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Auth\ApiKeys;
use Cliezoo\Platform\Members\Members;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * A user of its own, with a password of its own.
 *
 * An agent connected as the owner can do everything the owner can, for as long
 * as nobody notices — so the helper makes a user whose role is the AI agent
 * preset, and hands back an application password once. Once, because a password
 * that can be read again is a password stored somewhere it need not be.
 *
 * The alternative — an owner's own account — is allowed and warned about rather
 * than blocked: somebody testing on their own laptop has a good reason, and a
 * tool that refuses reasonable things gets worked around.
 */
final class AgentUser {

	/**
	 * The login the helper makes.
	 */
	private const LOGIN = 'cliezoo-agent';

	/**
	 * User meta marking the account this made, so an account somebody else
	 * made with the same login is never adopted.
	 */
	private const MADE_META = '_cliezoo_agent_user';

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin it reads its services from.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Who the agent is now, if anybody.
	 *
	 * @return array<string, mixed>
	 */
	public function who(): array {
		$id   = (int) $this->plugin->settings()->get( 'mcp', 'agent_user', 0 );
		$user = $id > 0 ? get_userdata( $id ) : false;
		if ( ! $user ) {
			$user = get_user_by( 'login', self::LOGIN );
		}
		if ( ! $user ) {
			return array(
				'user'  => 0,
				'login' => '',
				'role'  => '',
			);
		}

		$member = $this->plugin->get( Members::class )->member_for( (int) $user->ID );

		return array(
			'user'  => (int) $user->ID,
			'login' => (string) $user->user_login,
			'name'  => (string) $user->display_name,
			'role'  => is_array( $member ) ? (string) $member['role'] : '',
			// Whether it can still connect: an application password that has
			// been revoked leaves a user who looks set up and is not.
			'keys'  => count( (array) \WP_Application_Passwords::get_user_application_passwords( (int) $user->ID ) ),
		);
	}

	/**
	 * This site's host, or a name that can never be delivered to.
	 *
	 * @return string
	 */
	private function host(): string {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return '' !== $host ? $host : 'example.invalid';
	}

	/**
	 * Makes the agent's user and hands back its password, once.
	 *
	 * @param Actor $actor Who is doing it.
	 * @return array<string, mixed>
	 * @throws ActionError When they may not, or the user cannot be made.
	 */
	public function set_up( Actor $actor ): array {
		if ( ! $actor->is_admin() && 'owner' !== $actor->role ) {
			throw ActionError::forbidden();
		}

		$user = get_user_by( 'login', self::LOGIN );
		if ( $user ) {
			// Only the account this made (now, or as the agent before): never
			// one somebody registered with that login, and never one that can
			// administer the site.
			$ours = (bool) get_user_meta( (int) $user->ID, self::MADE_META, true )
				|| (int) $this->plugin->settings()->get( 'mcp', 'agent_user', 0 ) === (int) $user->ID;
			if ( ! $ours || user_can( $user, 'manage_options' ) ) {
				throw ActionError::conflict( __( 'This site already has a user called cliezoo-agent that Cliezoo did not make, so the agent cannot use it. Rename or remove that user, then try again.', 'cliezoo' ) );
			}
			// No wp-admin powers, like every account Cliezoo makes.
			if ( ! in_array( 'cliezoo_member', (array) $user->roles, true ) ) {
				$user->set_role( 'cliezoo_member' );
			}
		}
		if ( ! $user ) {
			$made = wp_insert_user(
				array(
					'user_login'   => self::LOGIN,
					'user_pass'    => wp_generate_password( 32, true, true ),
					'user_email'   => 'agent+' . wp_generate_password( 8, false ) . '@' . $this->host(),
					'display_name' => __( 'Cliezoo agent', 'cliezoo' ),
					// No wp-admin powers, like every account Cliezoo makes.
					'role'         => 'cliezoo_member',
				)
			);
			if ( is_wp_error( $made ) ) {
				throw ActionError::validation( (string) $made->get_error_message() );
			}
			update_user_meta( (int) $made, self::MADE_META, 1 );
			$user = get_userdata( (int) $made );
		}
		if ( ! $user ) {
			throw ActionError::validation( __( 'That user could not be made.', 'cliezoo' ) );
		}

		// A member of the workspace in the agent role, so every permission
		// check it meets is the ordinary one.
		$members = $this->plugin->get( Members::class );
		$member  = $members->member_for( (int) $user->ID );
		if ( ! is_array( $member ) ) {
			$members->create_for_user( (int) $user->ID, 'ai_agent', 'staff' );
		} else {
			$this->plugin->service( 'members' )->repository()->update(
				(int) $member['id'],
				array(
					'role'   => 'ai_agent',
					'status' => 'active',
				)
			);
		}
		$members->flush();

		// One password, shown once. Anything already there is revoked, because
		// two live passwords for one agent is one nobody can account for.
		foreach ( (array) \WP_Application_Passwords::get_user_application_passwords( (int) $user->ID ) as $old ) {
			if ( isset( $old['uuid'] ) ) {
				\WP_Application_Passwords::delete_application_password( (int) $user->ID, (string) $old['uuid'] );
			}
		}
		$password = \WP_Application_Passwords::create_new_application_password(
			(int) $user->ID,
			array( 'name' => 'Cliezoo MCP' )
		);
		if ( is_wp_error( $password ) ) {
			throw ActionError::validation( (string) $password->get_error_message() );
		}
		// Recorded as a Cliezoo key, so ApiKeyScope holds it to the Cliezoo
		// API: no wp/v2 users, plugins or settings, and no XML-RPC.
		update_user_meta(
			(int) $user->ID,
			ApiKeys::META,
			array(
				(string) $password[1]['uuid'] => array(
					'sandbox' => false,
					'made'    => gmdate( 'c' ),
					'agent'   => true,
				),
			)
		);

		$this->plugin->settings()->update( 'mcp', array( 'agent_user' => (int) $user->ID ) );

		do_action(
			'cliezoo_audit',
			'mcp_agent_set_up',
			array( 'user' => (int) $user->ID )
		);
		do_action(
			'cliezoo_notify',
			'mcp.agent_set_up',
			array_map(
				'intval',
				array_column(
					$this->plugin->service( 'members' )->repository()->where(
						array(
							'role'   => array( 'owner', 'admin' ),
							'status' => 'active',
							'kind'   => 'staff',
						),
						'id',
						50
					),
					'id'
				)
			),
			array(
				'title' => __( 'An AI agent was given a new password. If that was not you or somebody you know of, disconnect every agent from the MCP page.', 'cliezoo' ),
				'path'  => 'settings/mcp',
				'actor' => $actor->member_id,
			)
		);

		return array(
			'user'     => (int) $user->ID,
			'login'    => (string) $user->user_login,
			// Shown once and never again: a password that can be read back is
			// a password kept somewhere it need not be.
			'password' => (string) ( is_array( $password ) ? $password[0] : '' ),
			'about'    => __( 'Copy this now — it is not shown again. Asking for it a second time makes a new one and stops the old one working.', 'cliezoo' ),
		);
	}

	/**
	 * Turns the server off and stops every agent password working.
	 *
	 * @param Actor $actor Who is doing it.
	 * @return array<string, mixed>
	 * @throws ActionError When they may not.
	 */
	public function disconnect_everything( Actor $actor ): array {
		if ( ! $actor->is_admin() && 'owner' !== $actor->role ) {
			throw ActionError::forbidden();
		}

		$this->plugin->settings()->update( 'mcp', array( 'enabled' => false ) );

		$who     = $this->who();
		$revoked = 0;
		if ( (int) $who['user'] > 0 ) {
			foreach ( (array) \WP_Application_Passwords::get_user_application_passwords( (int) $who['user'] ) as $one ) {
				if ( isset( $one['uuid'] ) ) {
					\WP_Application_Passwords::delete_application_password( (int) $who['user'], (string) $one['uuid'] );
					++$revoked;
				}
			}
		}

		do_action(
			'cliezoo_audit',
			'mcp_disconnected',
			array(
				'user'    => (int) $who['user'],
				'revoked' => $revoked,
			)
		);

		return array(
			'off'     => true,
			'revoked' => $revoked,
			'said'    => __( 'The server is off and the agent’s passwords no longer work. Set it up again when you want it back.', 'cliezoo' ),
		);
	}
}
