<?php
/**
 * Which operations an agent may reach, and how dangerous each one is.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Mcp;

use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The tool catalogue, read off the actions themselves.
 *
 * Nothing is listed here by hand. An action says what it is — read-only,
 * destructive, whether it touches money — and whether it is offered to an agent
 * at all, and the catalogue reads those. A tool that appeared because somebody
 * added a line to a list here would be a tool nobody had thought about; a tool
 * appears because the operation it runs was marked as safe for one.
 *
 * Three groups, in the order somebody worries about them:
 *
 * - **Read** — looks at things. The whole list is on by default.
 * - **Safe write** — adds or changes something that can be put right by hand: a
 *   task, a note, a draft. On by default.
 * - **Sensitive** — spends money, contacts a client, or cannot be undone. Off,
 *   and off behind a second switch, because "the agent emailed a client" is not
 *   a thing to discover afterwards.
 */
final class Catalogue {

	/**
	 * The three groups.
	 */
	public const READ      = 'read';
	public const SAFE      = 'safe';
	public const SENSITIVE = 'sensitive';

	/**
	 * The three tools an agent is given when the server offers a search
	 * rather than every tool (decided 2026-11-11): find the tools that fit,
	 * read one's input, use one. The same shape as the in-app assistant's,
	 * so however many operations there are, an agent loads three.
	 */
	public const FINDERS = array( 'mcp.find_actions', 'mcp.describe_action', 'mcp.use_action' );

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
	 * Every tool this site could offer, grouped.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		$out = array();

		foreach ( $this->plugin->actions()->all() as $action ) {
			$meta = $action->resolved_meta();
			$said = $meta['mcp'] ?? null;
			if ( null === $said || '' === $said ) {
				continue;
			}
			if ( empty( $meta['ability'] ) ) {
				// Not published as an ability, so there is nothing for an agent
				// to call.
				continue;
			}
			if ( \Cliezoo\Platform\Auth\ApiAccess::in_app_only( $action ) ) {
				// Done in the app only, signed in: an agent is always refused
				// it, so it is never offered (as the API description leaves it out).
				continue;
			}

			$group = self::group_for( (string) $said, $meta );
			if ( '' === $group ) {
				// Fail closed: an operation nobody can classify is not offered.
				continue;
			}

			$out[] = array(
				'tool'        => self::tool_name( $action->name() ),
				'action'      => $action->name(),
				'ability'     => 'cliezoo/' . str_replace( array( '.', '_' ), '-', $action->name() ),
				'label'       => $action->label(),
				'description' => $action->description(),
				'group'       => $group,
				'money'       => (bool) $meta['touches_money'],
				'destructive' => (bool) $meta['destructive'],
			);
		}

		usort(
			$out,
			static fn( array $a, array $b ): int => strcmp( (string) $a['tool'], (string) $b['tool'] )
		);

		return $out;
	}

	/**
	 * The tools that are actually on, given the settings.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function enabled(): array {
		$settings  = $this->plugin->settings();
		$sensitive = (bool) $settings->get( 'mcp', 'sensitive', false );
		$chosen    = array_filter(
			array_map( 'trim', explode( ',', (string) $settings->get( 'mcp', 'tools', '' ) ) )
		);

		return array_values(
			array_filter(
				$this->all(),
				static function ( array $one ) use ( $chosen, $sensitive ): bool {
					if ( self::SENSITIVE === $one['group'] && ! $sensitive ) {
						return false;
					}
					if ( ! $chosen ) {
						// Nothing chosen means the default: everything that
						// reads, and the writes that can be put right by hand.
						return self::SENSITIVE !== $one['group'];
					}
					return in_array( (string) $one['tool'], $chosen, true );
				}
			)
		);
	}

	/**
	 * The switched-on tools that fit some words, best first, among those
	 * the one asking may use.
	 *
	 * @param string     $query Words.
	 * @param int        $limit How many.
	 * @param Actor|null $actor Who is asking: only what their role allows.
	 * @return array<int, array<string, mixed>>
	 */
	public function find( string $query, int $limit = 15, ?Actor $actor = null ): array {
		$by = array();
		foreach ( $this->enabled() as $one ) {
			if ( $this->may( $one, $actor ) ) {
				$by[ (string) $one['action'] ] = $one;
			}
		}
		$texts = array_map(
			static fn( array $one ): string => (string) $one['label'] . ' ' . (string) $one['description'],
			$by
		);
		return array_map(
			static fn( string $name ): array => $by[ $name ],
			self::rank( $texts, $query, $limit )
		);
	}

	/**
	 * One switched-on tool, by its action's name or its tool's name, when
	 * the one asking may use it.
	 *
	 * @param string     $name  Either name.
	 * @param Actor|null $actor Who is asking: only what their role allows.
	 * @return array<string, mixed>|null
	 */
	public function entry( string $name, ?Actor $actor = null ): ?array {
		foreach ( $this->enabled() as $one ) {
			if ( ( $name === $one['action'] || $name === $one['tool'] ) && $this->may( $one, $actor ) ) {
				return $one;
			}
		}
		return null;
	}

	/**
	 * Whether this person's role lets them use a tool at all: a tool their
	 * role can never use is not offered to their agent, which otherwise
	 * found it and was refused every time. Asked as the in-app assistant
	 * asks: one that needs its input to say is offered, and asked again,
	 * with the input, when it is used.
	 *
	 * @param array<string, mixed> $one   The tool.
	 * @param Actor|null           $actor Who; null is not asking.
	 * @return bool
	 */
	private function may( array $one, ?Actor $actor ): bool {
		if ( null === $actor ) {
			return true;
		}
		$action = $this->plugin->actions()->get( (string) $one['action'] );
		if ( ! $action ) {
			return false;
		}
		try {
			return $action->permission( $actor, array() );
		} catch ( \Throwable $error ) {
			unset( $error );
			return true;
		}
	}

	/**
	 * Ranks operations against some words: each word counts every time it
	 * appears in an operation's name and words, and twice more when it is in
	 * the name. Shared by the agents' search and the in-app assistant's, so
	 * both find the same operation for the same words.
	 *
	 * @param array<string, string> $texts Operation name => what it says about itself.
	 * @param string                $query Words.
	 * @param int                   $limit How many.
	 * @return array<int, string> Names, best first.
	 */
	public static function rank( array $texts, string $query, int $limit = 15 ): array {
		$split  = preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $query ) );
		$words  = array_filter( false !== $split ? $split : array(), static fn( $w ): bool => mb_strlen( (string) $w ) > 2 );
		$scored = array();
		foreach ( $texts as $name => $text ) {
			$name     = (string) $name;
			$haystack = mb_strtolower( $name . ' ' . $text );
			$score    = 0;
			foreach ( $words as $word ) {
				$score += substr_count( $haystack, (string) $word ) + ( str_contains( mb_strtolower( $name ), (string) $word ) ? 2 : 0 );
			}
			if ( $score > 0 ) {
				$scored[ $name ] = $score;
			}
		}
		arsort( $scored );
		return array_map( 'strval', array_slice( array_keys( $scored ), 0, $limit ) );
	}

	/**
	 * How the groups are described, for the screen that turns them on and off.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function groups(): array {
		return array(
			self::READ      => array(
				'label' => __( 'Looking at things', 'cliezoo' ),
				'about' => __( 'Reads records and reports. Changes nothing.', 'cliezoo' ),
			),
			self::SAFE      => array(
				'label' => __( 'Writing things you can put right', 'cliezoo' ),
				'about' => __( 'Adds and changes work inside the workspace — a task, a note, a draft. Nothing leaves the site and nothing is deleted.', 'cliezoo' ),
			),
			self::SENSITIVE => array(
				'label' => __( 'Things that reach the outside world', 'cliezoo' ),
				'about' => __( 'Sends to a client, moves money, or cannot be undone. Off unless you turn the group on as well, because “the agent emailed a client” is not something to find out afterwards.', 'cliezoo' ),
			),
		);
	}

	/**
	 * Which group an action belongs in.
	 *
	 * The action's own words decide it. "read" means read; anything that
	 * touches money or destroys something is sensitive whatever it says it is,
	 * because the flag on the money is the one nobody forgets to set.
	 *
	 * @param string               $said What the action called itself.
	 * @param array<string, mixed> $meta Its resolved metadata.
	 * @return string
	 */
	private static function group_for( string $said, array $meta ): string {
		if ( ! empty( $meta['touches_money'] ) || ! empty( $meta['destructive'] ) ) {
			return self::SENSITIVE;
		}
		if ( self::SENSITIVE === $said ) {
			return self::SENSITIVE;
		}
		if ( self::READ === $said || ! empty( $meta['readonly'] ) ) {
			return self::READ;
		}
		if ( self::SAFE === $said ) {
			return self::SAFE;
		}
		// A value nobody recognises. There used to be no branch here, so it
		// fell through to "safe" — meaning a typo like 'sensitve' would publish
		// the operation as a safe write that is on by default, in the one place
		// this file says must never happen by accident. An empty answer takes
		// the tool out of the catalogue instead, and a test says which action
		// caused it.
		return '';
	}

	/**
	 * An action's name as a tool's name.
	 *
	 * @param string $action The action name.
	 * @return string
	 */
	public static function tool_name( string $action ): string {
		return 'cliezoo-' . str_replace( array( '.', '_' ), '-', $action );
	}
}
