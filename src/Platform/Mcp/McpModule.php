<?php
/**
 * The Cliezoo MCP server: the same operations, for an agent.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Mcp;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An agent gets the operations the app has, and nothing else.
 *
 * Every action in Cliezoo is already published as a WordPress Ability, with its
 * own schema and its own permission check. The MCP server is therefore not a
 * second implementation of anything: it is a catalogue that says which of those
 * abilities an agent may reach, grouped by how much damage each could do.
 *
 * Three rules hold it together. The server is off until somebody turns it on.
 * Anything that spends money, contacts a client, or cannot be undone is
 * "sensitive" and off by default even then. And an agent acts as a user, so it
 * can never do more than that user could — which is why the recommended set-up
 * is a user of its own rather than an owner's account.
 */
final class McpModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'mcp';
	}

	/**
	 * {@inheritDoc}
	 */
	public function switchable(): bool {
		return true;
	}

	/**
	 * What a workspace can set about its agents.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function settings(): array {
		return array(
			// Off until somebody turns it on. A server that arrives switched on
			// is a door somebody did not know they had.
			'enabled'    => array(
				'type'    => 'boolean',
				'default' => false,
			),
			// How the tools are offered: "search" gives an agent three tools to
			// find, read and use the ones switched on, so it loads three however
			// many there are; "every" gives it each switched-on tool on its own,
			// for an agent that wants the whole list (decided 2026-11-11).
			'offer'      => array(
				'type'    => 'string',
				'default' => 'search',
				'enum'    => array( 'search', 'every' ),
			),
			// Which tools are on, as a comma-separated list of names. Empty
			// means the default: everything that reads, and the safe writes.
			'tools'      => array(
				'type'    => 'string',
				'default' => '',
			),
			// Whether the sensitive ones may be turned on at all. Two switches
			// rather than one, so "let the agent send things" is a decision
			// somebody made once, in the open.
			'sensitive'  => array(
				'type'    => 'boolean',
				'default' => false,
			),
			// The user the agent acts as. Its own user by preference, because
			// an agent on an owner's account can do everything an owner can.
			'agent_user' => array(
				'type'    => 'integer',
				'default' => 0,
			),
			// Safety limits on agent traffic, not a feature cap: calls a
			// minute per user, and records one write may name. 0 is none.
			'rate_limit' => array(
				'type'    => 'integer',
				'minimum' => 0,
				'default' => AgentLimits::RATE,
			),
			'bulk_cap'   => array(
				'type'    => 'integer',
				'minimum' => 0,
				'default' => AgentLimits::BULK,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( Catalogue::class, static fn(): Catalogue => new Catalogue( $plugin ) );
		$plugin->container()->set( Server::class, static fn(): Server => new Server( $plugin ) );
		$plugin->container()->set( AgentUser::class, static fn(): AgentUser => new AgentUser( $plugin ) );
		( new AgentLimits( $plugin ) )->hooks();

		add_action(
			'cliezoo_register_settings',
			static function ( \Cliezoo\Platform\Settings\Settings $settings ): void {
				$settings->register( 'mcp', self::settings() );
			}
		);

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				McpActions::register( $registry, $plugin );
			}
		);

		// The MCP Adapter, when it is there. Registered on its own hook, so a
		// site without the adapter has no server rather than a broken one.
		add_action(
			'mcp_adapter_init',
			static function ( $adapter ) use ( $plugin ): void {
				$plugin->get( Server::class )->declare_to( $adapter );
			}
		);
	}
}
