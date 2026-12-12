<?php
/**
 * Safety limits on agent traffic.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Mcp;

use Cliezoo\Core\Actions\Action;
use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Core\RateLimiter;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * How many calls an agent makes a minute, and how many records one write
 * may touch.
 *
 * An agent reaches Cliezoo through WordPress Abilities — the MCP adapter,
 * over HTTP or STDIO, calls them — so it is counted where every ability
 * arrives, at the action gate, rather than on one REST route an agent might
 * not use. The limits are for loops and runaway agents, not a feature cap:
 * the app in a browser is never counted, and an API client with an
 * application password has its own limit on `cliezoo/v1`.
 */
final class AgentLimits {

	/** Default calls a minute, per user. */
	public const RATE = 120;

	/** Default records one write may name. */
	public const BULK = 50;

	/** Window in seconds. */
	private const WINDOW = 60;

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin it reads settings from.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_filter( 'cliezoo_action_gate', array( $this, 'gate' ), 20, 4 );
	}

	/**
	 * Calls an agent may make a minute; 0 is no limit.
	 *
	 * @return int
	 */
	public function rate(): int {
		return max( 0, (int) $this->plugin->settings()->get( 'mcp', 'rate_limit', self::RATE ) );
	}

	/**
	 * Records one agent write may name; 0 is no cap.
	 *
	 * @return int
	 */
	public function bulk(): int {
		return max( 0, (int) $this->plugin->settings()->get( 'mcp', 'bulk_cap', self::BULK ) );
	}

	/**
	 * Refuses an agent's call over either limit.
	 *
	 * @param ActionError|null     $refusal A refusal already made.
	 * @param Action               $action  The action.
	 * @param Actor                $actor   Who is calling.
	 * @param array<string, mixed> $input   What was asked for.
	 * @return ActionError|null
	 */
	public function gate( $refusal, $action, $actor, $input ) {
		if ( $refusal instanceof ActionError || ! $actor instanceof Actor || 'ability' !== $actor->channel || ! $action instanceof Action ) {
			return $refusal;
		}

		// Using a tool through the search is one call: the tool it runs is
		// counted, and checked for its records, when it runs.
		if ( 'mcp.use_action' === $action->name() ) {
			return $refusal;
		}

		$rate = $this->rate();
		if ( $rate > 0 ) {
			$key = 'agent-user:' . $actor->user_id;
			if ( RateLimiter::hit( $key, $rate, self::WINDOW ) ) {
				return ActionError::rate_limited(
					sprintf(
						/* translators: %d: calls a minute. */
						__( 'An agent may make %d calls a minute, and this one has. Wait a moment and carry on.', 'cliezoo' ),
						$rate
					),
					max( 1, RateLimiter::retry_after( $key ) )
				);
			}
		}

		$cap = $this->bulk();
		if ( $cap > 0 && empty( $action->resolved_meta()['readonly'] ) ) {
			foreach ( (array) $input as $key => $value ) {
				if ( is_array( $value ) && array_is_list( $value ) && count( $value ) > $cap && self::are_records( $value, 'rows' === $key ) ) {
					return ActionError::validation(
						sprintf(
							/* translators: 1: how many records, 2: the cap. */
							__( 'That names %1$d records, and an agent may change at most %2$d in one call. Do it in parts.', 'cliezoo' ),
							count( $value ),
							$cap
						)
					);
				}
			}
		}

		return null;
	}

	/**
	 * Whether a list is a list of records: every item a uid, or every item
	 * a row — the rows of an import each make or change a record, so a
	 * thousand of them is a thousand writes, not one.
	 *
	 * @param array<int, mixed> $value The list.
	 * @param bool              $rows  Whether it is a list of rows to import.
	 * @return bool
	 */
	private static function are_records( array $value, bool $rows = false ): bool {
		if ( $rows ) {
			return true;
		}
		foreach ( $value as $one ) {
			if ( ! is_string( $one ) || 1 !== preg_match( '/^[0-9A-HJKMNP-TV-Z]{26}$/', $one ) ) {
				return false;
			}
		}
		return true;
	}
}
