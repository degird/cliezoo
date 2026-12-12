<?php
/**
 * The named things AI is allowed to do.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cliezoo never sends a prompt a screen made up. Every AI call names a task
 * that was registered in code, with its own instruction, its own answer
 * shape and its own permission (Blueprint §12.2). That is what makes it
 * possible to say in Settings which AI features are on, to log what was
 * asked, and to undo what a task changed.
 */
final class TaskRegistry {

	/**
	 * Tasks by id.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $tasks = array();

	/**
	 * Registers a task.
	 *
	 * @param string               $id   Task id, e.g. `summarise_record`.
	 * @param array<string, mixed> $task label, description, instruction,
	 *                                   schema, module, allow (callable),
	 *                                   writes (bool), max_tokens.
	 * @return void
	 */
	public function add( string $id, array $task ): void {
		$this->tasks[ $id ] = $task + array(
			'label'       => $id,
			'description' => '',
			'instruction' => '',
			'schema'      => null,
			'module'      => '',
			'allow'       => null,
			'writes'      => false,
			'max_tokens'  => 800,
			'temperature' => 0.2,
			// What the person may add: prompt (what to write), tone,
			// language. Anything else they send is ignored.
			'options'     => array(),
			// Which of those it cannot do without.
			'requires'    => array(),
			// How much of a record's text it may take.
			'context'     => 4000,
			// Whether what it writes may reach a client (no internal notes).
			'public'      => false,
			// More it sends, gathered on the server, in plain words ("Your
			// week's tasks and meetings"), for the list in Settings.
			'sends'       => array(),
		);
	}

	/**
	 * Every task, by id.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function all(): array {
		return $this->tasks;
	}

	/**
	 * One task, or null.
	 *
	 * @param string $id Task id.
	 * @return array<string, mixed>|null
	 */
	public function get( string $id ): ?array {
		return $this->tasks[ $id ] ?? null;
	}

	/**
	 * Tasks this person may run, given what is switched on.
	 *
	 * @param Actor         $actor       Actor.
	 * @param array<string> $modules     Active module ids.
	 * @param array<string> $off         Task ids switched off in Settings.
	 * @param bool          $require_use Whether the `ai_use` permission is needed;
	 *                                   false only for the Settings catalogue,
	 *                                   which lists tasks rather than runs them.
	 * @return array<string, array<string, mixed>>
	 */
	public function for_actor( Actor $actor, array $modules, array $off, bool $require_use = true ): array {
		// Being staff is not permission to use AI: the role has to say so.
		if ( $require_use && ! $actor->allows( 'ai_use' ) ) {
			return array();
		}
		$out = array();
		foreach ( $this->tasks as $id => $task ) {
			if ( in_array( $id, $off, true ) ) {
				continue;
			}
			if ( '' !== (string) $task['module'] && ! in_array( (string) $task['module'], $modules, true ) ) {
				continue;
			}
			$allow = $task['allow'];
			if ( is_callable( $allow ) && ! $allow( $actor ) ) {
				continue;
			}
			if ( ! is_callable( $allow ) && ! $actor->is_staff() ) {
				continue;
			}
			/**
			 * Whether this person may use this AI task (an add-on's rule, such
			 * as which roles may use it). Not asked for the settings list,
			 * which shows every task.
			 *
			 * @param bool   $allowed Allowed so far.
			 * @param string $id      Task id.
			 * @param array  $task    Task.
			 * @param Actor  $actor   Who.
			 */
			if ( $require_use && ! apply_filters( 'cliezoo_ai_task_allowed', true, (string) $id, $task, $actor ) ) {
				continue;
			}
			$out[ $id ] = $task;
		}
		return $out;
	}

	/**
	 * What the Settings screen and the app need to know.
	 *
	 * @param array<string, array<string, mixed>> $tasks Tasks.
	 * @return array<int, array<string, mixed>>
	 */
	public static function describe( array $tasks ): array {
		$out = array();
		foreach ( $tasks as $id => $task ) {
			$out[] = array(
				'id'          => $id,
				'label'       => (string) $task['label'],
				'description' => (string) $task['description'],
				'module'      => (string) $task['module'],
				'writes'      => (bool) $task['writes'],
				'options'     => array_values( array_map( 'strval', (array) $task['options'] ) ),
				'requires'    => array_values( array_map( 'strval', (array) $task['requires'] ) ),
				'sends'       => self::sends( $task, (string) $id ),
			);
		}
		return $out;
	}

	/**
	 * The kinds of data a task sends to the provider, in plain words, as
	 * requests are built (AiService::build): the text given, what the
	 * person asks, the record it is used on (its internal notes too, unless
	 * what it writes may reach a client), and whatever the task gathers
	 * (E-0235). The exact payload and redaction rules are Pro's preview.
	 *
	 * @param array<string, mixed> $task The task.
	 * @param string               $id   Its id.
	 * @return string[]
	 */
	public static function sends( array $task, string $id = '' ): array {
		$out = array( __( 'The text you select or type', 'cliezoo' ) );
		if ( in_array( 'prompt', (array) ( $task['options'] ?? array() ), true ) ) {
			$out[] = __( 'What you ask it to do', 'cliezoo' );
		}
		$out[] = ! empty( $task['public'] )
			? __( 'The record it is used on, if any: its details, without internal notes', 'cliezoo' )
			: __( 'The record it is used on, if any: its details and internal notes', 'cliezoo' );
		/**
		 * More a task sends that its add-on gathers on the server, in plain
		 * words, for the list in Settings → AI.
		 *
		 * @param array  $more Plain-word kinds (the task's own "sends").
		 * @param string $id   The task.
		 * @param array  $task The task.
		 */
		$more = (array) apply_filters( 'cliezoo_ai_task_sends', (array) ( $task['sends'] ?? array() ), $id, $task );
		foreach ( $more as $kind ) {
			if ( is_string( $kind ) && '' !== trim( $kind ) ) {
				$out[] = $kind;
			}
		}
		return array_values( array_unique( $out ) );
	}
}
