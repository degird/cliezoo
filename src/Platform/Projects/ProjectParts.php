<?php
/**
 * The parts of a project a copy or a template can bring along, beyond the
 * team, the budget and the folders.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Projects;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Boards\Boards;
use Cliezoo\Platform\Conversations\Conversations;
use Cliezoo\Platform\Docs\Docs;
use Cliezoo\Platform\Files\Files;
use Cliezoo\Platform\Invoices\InvoiceCopies;
use Cliezoo\Platform\Permissions\AccessService;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Each part copies what belongs to the project being copied — as far as the
 * person copying may see it — into the new one: the boards (with or without
 * their tasks), the milestones, the docs, the embeds, the requests as a
 * starting list, the conversations as empty threads, the invoices as drafts.
 *
 * Logged time and costs are not parts: they are what happened on the old
 * project, and a copy of them would be hours nobody worked and money nobody
 * paid, counted and billed on the new one.
 *
 * A part whose module is switched off is not offered.
 */
final class ProjectParts {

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
	 * The parts this workspace can copy, each [ id, label ], in addition to
	 * the ones already offered.
	 *
	 * @param array<int, array<string, string>> $parts Parts so far.
	 * @return array<int, array<string, string>>
	 */
	public function offer( array $parts ): array {
		$modules = $this->plugin->active_modules();
		$more    = array(
			'boards'        => array( 'boards', __( 'The boards and their lists, without tasks', 'cliezoo' ) ),
			'tasks'         => array( 'boards', __( 'The boards with their tasks', 'cliezoo' ) ),
			'milestones'    => array( 'milestones', __( 'The milestones', 'cliezoo' ) ),
			'docs'          => array( 'docs', __( 'The docs', 'cliezoo' ) ),
			'embeds'        => array( 'embeds', __( 'The embeds', 'cliezoo' ) ),
			'links'         => array( 'files', __( 'The links', 'cliezoo' ) ),
			'requests'      => array( 'requests', __( 'The requests, as new ones', 'cliezoo' ) ),
			'conversations' => array( 'conversations', __( 'The conversations, without their messages', 'cliezoo' ) ),
			'invoices'      => array( 'invoices', __( 'The invoices, as new drafts', 'cliezoo' ) ),
		);
		foreach ( $more as $id => $spec ) {
			if ( isset( $modules[ $spec[0] ] ) ) {
				$parts[] = array(
					'id'    => $id,
					'label' => $spec[1],
				);
			}
		}
		return $parts;
	}

	/**
	 * Copies the parts asked for from one project into another.
	 *
	 * @param array<string, mixed> $row    The new project.
	 * @param array<string, mixed> $source The project being copied.
	 * @param string[]             $wanted Parts asked for.
	 * @param Actor                $actor  Who is copying.
	 * @return void
	 */
	public function copy( array $row, array $source, array $wanted, Actor $actor ): void {
		$modules = $this->plugin->active_modules();
		$place   = $row;
		$boards  = in_array( 'boards', $wanted, true ) || in_array( 'tasks', $wanted, true );
		// Dates keep their place against the start: a task due a week in
		// is due a week into the copy (D-0368).
		$shift = self::shift( $source, $row );
		if ( $boards && isset( $modules['boards'] ) ) {
			foreach ( $this->rows( $actor, 'boards', (int) $source['id'] ) as $board ) {
				$this->quietly(
					function () use ( $actor, $board, $wanted, $place, $shift ): void {
						$copy = $this->plugin->get( Boards::class )->duplicate(
							$actor,
							(string) $board['uid'],
							array(
								'name'  => (string) $board['name'],
								'tasks' => in_array( 'tasks', $wanted, true ),
							)
						);
						$this->move( $actor, 'boards', (string) $copy['uid'], $place );
						// A task knows its project from its board: the copies go
						// where their board went.
						$made = $this->plugin->service( 'boards' )->repository()->find_by_uid( (string) $copy['uid'] );
						if ( $made ) {
							foreach ( $this->plugin->service( 'tasks' )->repository()->where( array( 'board_id' => (int) $made['id'] ) ) as $task ) {
								$this->move( $actor, 'tasks', (string) $task['uid'], $place );
								$this->later( $actor, (string) $task['uid'], $shift );
							}
						}
					}
				);
			}
		}
		if ( in_array( 'docs', $wanted, true ) && isset( $modules['docs'] ) ) {
			// Parents before the docs inside them, so each copy can be put
			// inside its parent's copy.
			$docs  = $this->rows( $actor, 'docs', (int) $source['id'] );
			$made  = array();
			$tries = 0;
			while ( $docs && $tries++ < 12 ) {
				foreach ( $docs as $index => $doc ) {
					$parent = (int) ( $doc['parent_id'] ?? 0 );
					if ( $parent && ! isset( $made[ $parent ] ) && in_array( $parent, array_map( 'intval', array_column( $docs, 'id' ) ), true ) ) {
						continue;
					}
					unset( $docs[ $index ] );
					$this->quietly(
						function () use ( $actor, $doc, $place, $parent, &$made ): void {
							$copy = $this->plugin->get( Docs::class )->duplicate( $actor, (string) $doc['uid'], (string) $doc['title'] );
							$this->move( $actor, 'docs', (string) $copy['uid'], $place, isset( $made[ $parent ] ) ? array( 'parent' => $made[ $parent ] ) : array( 'parent' => null ) );
							$made[ (int) $doc['id'] ] = (string) $copy['uid'];
						}
					);
				}
			}
		}
		if ( in_array( 'conversations', $wanted, true ) && isset( $modules['conversations'] ) ) {
			foreach ( $this->rows( $actor, 'conversations', (int) $source['id'] ) as $thread ) {
				if ( 'direct' === (string) ( $thread['kind'] ?? '' ) ) {
					continue;
				}
				$this->quietly(
					function () use ( $actor, $thread, $place ): void {
						$copy = $this->plugin->get( Conversations::class )->duplicate( $actor, (string) $thread['uid'], (string) $thread['title'] );
						$this->move( $actor, 'conversations', (string) $copy['uid'], $place );
						$this->team_only( (string) $copy['uid'] );
					}
				);
			}
		}
		// Embeds and saved links come the same way: one in a folder comes
		// with the folder when the files do (D-0361).
		$kinds = array();
		if ( in_array( 'embeds', $wanted, true ) && isset( $modules['embeds'] ) ) {
			$kinds[] = 'embed';
		}
		if ( in_array( 'links', $wanted, true ) && isset( $modules['files'] ) ) {
			$kinds[] = 'link';
		}
		foreach ( $kinds as $kind ) {
			$with_files = in_array( 'files', $wanted, true );
			foreach ( $this->rows( $actor, 'files', (int) $source['id'], array( 'kind' => $kind ) ) as $file ) {
				// One in a folder comes with the folder when the files do.
				if ( $with_files && ! empty( $file['folder_id'] ) ) {
					continue;
				}
				$this->quietly(
					function () use ( $actor, $file, $place ): void {
						$copy = $this->plugin->get( Files::class )->duplicate( $actor, (string) $file['uid'], array( 'name' => (string) $file['name'] ) );
						$this->move( $actor, 'files', (string) $copy['uid'], $place, array( 'folder' => null ) );
					}
				);
			}
		}
		$new_uid = (string) $row['uid'];
		if ( in_array( 'milestones', $wanted, true ) && isset( $modules['milestones'] ) ) {
			foreach ( $this->rows( $actor, 'milestones', (int) $source['id'] ) as $milestone ) {
				$this->quietly(
					function () use ( $actor, $milestone, $new_uid, $shift ): void {
						$this->plugin->service( 'milestones' )->create(
							$actor,
							array_filter(
								array(
									'name'        => (string) $milestone['name'],
									'description' => (string) ( $milestone['description'] ?? '' ),
									'project'     => $new_uid,
									'due_date'    => self::moved( $milestone['due_date'] ?? null, $shift ),
								),
								static fn( $value ): bool => null !== $value
							)
						);
					}
				);
			}
		}
		if ( in_array( 'requests', $wanted, true ) && isset( $modules['requests'] ) ) {
			foreach ( $this->rows( $actor, 'requests', (int) $source['id'] ) as $request ) {
				$this->quietly(
					function () use ( $actor, $request, $new_uid ): void {
						$this->plugin->service( 'requests' )->create(
							$actor,
							array(
								'title'       => (string) $request['title'],
								'description' => (string) ( $request['description'] ?? '' ),
								'type'        => $request['type'] ?? null,
								'priority'    => $request['priority'] ?? null,
								'project'     => $new_uid,
							)
						);
					}
				);
			}
		}
		if ( in_array( 'invoices', $wanted, true ) && isset( $modules['invoices'] ) ) {
			$this->invoices( $actor, $source, $row );
		}
	}

	/**
	 * Brings a project's invoices along as new drafts, for the new project's
	 * client. Only the ones worth starting from: a deposit belongs to the
	 * quote it was taken on, a time-and-costs invoice bills the old
	 * project's work, and an external one was raised somewhere else.
	 *
	 * @param Actor                $actor  Who is copying.
	 * @param array<string, mixed> $source The project being copied.
	 * @param array<string, mixed> $row    The new project.
	 * @return void
	 */
	private function invoices( Actor $actor, array $source, array $row ): void {
		$copies = $this->plugin->get( InvoiceCopies::class );
		$repo   = $this->plugin->service( 'invoices' )->repository();
		foreach ( $this->rows( $actor, 'invoices', (int) $source['id'] ) as $invoice ) {
			if ( ! in_array( (string) ( $invoice['type'] ?? 'standard' ), array( 'standard', 'milestone' ), true ) ) {
				continue;
			}
			$this->quietly(
				function () use ( $actor, $copies, $repo, $invoice, $row ): void {
					$copy = $copies->duplicate( $actor, (string) $invoice['uid'] );
					$made = $repo->find_by_uid( (string) $copy['uid'] );
					if ( ! $made ) {
						return;
					}
					$client  = empty( $row['client_id'] ) ? (int) $invoice['client_id'] : (int) $row['client_id'];
					$changes = array( 'project' => (string) $row['uid'] );
					if ( (int) $invoice['client_id'] !== $client ) {
						$changes['client'] = (string) $this->plugin->service( 'clients' )->repository()->find( $client )['uid'];
						// Somebody at the old client is nobody at the new one.
						$changes['contact'] = null;
					}
					// Through the service, as the person copying: the same
					// rules, search and history as any other change.
					try {
						$this->plugin->service( 'invoices' )->update_row( $actor, $made, $changes );
					} catch ( ActionError $refused ) {
						// A draft for the wrong client is worse than none.
						// Deleted for good, lines and all.
						$this->plugin->service( 'invoices' )->purge_row( $actor, $made );
						throw $refused;
					}
				}
			);
		}
	}

	/**
	 * How many days the copy starts after the project it came from, or null
	 * when either has no start (then dates are not moved).
	 *
	 * @param array<string, mixed> $source The project being copied.
	 * @param array<string, mixed> $row    The new project.
	 * @return int|null
	 */
	public static function shift( array $source, array $row ): ?int {
		$from = empty( $source['start_date'] ) ? false : strtotime( (string) $source['start_date'] . ' 00:00:00 UTC' );
		$to   = empty( $row['start_date'] ) ? false : strtotime( (string) $row['start_date'] . ' 00:00:00 UTC' );
		if ( false === $from || false === $to ) {
			return null;
		}
		return (int) round( ( $to - $from ) / DAY_IN_SECONDS );
	}

	/**
	 * A date moved by the shift; none when there is no date or no shift.
	 *
	 * @param mixed    $date  The date (Y-m-d).
	 * @param int|null $shift Days.
	 * @return string|null
	 */
	public static function moved( $date, ?int $shift ): ?string {
		$when = empty( $date ) ? false : strtotime( (string) $date . ' 00:00:00 UTC' );
		if ( null === $shift || false === $when ) {
			return null;
		}
		return gmdate( 'Y-m-d', $when + $shift * DAY_IN_SECONDS );
	}

	/**
	 * Moves a copied task's dates by the shift.
	 *
	 * @param Actor    $actor Who is copying.
	 * @param string   $uid   The copy.
	 * @param int|null $shift Days.
	 * @return void
	 */
	private function later( Actor $actor, string $uid, ?int $shift ): void {
		$service = $this->plugin->service( 'tasks' );
		$task    = null === $shift ? null : $service->repository()->find_by_uid( $uid );
		if ( ! $task ) {
			return;
		}
		$dates = array_filter(
			array(
				'start_date' => self::moved( $task['start_date'] ?? null, $shift ),
				'due_date'   => self::moved( $task['due_date'] ?? null, $shift ),
			)
		);
		if ( ! $dates ) {
			return;
		}
		try {
			$service->update_row( $actor, $task, $dates );
		} catch ( ActionError $error ) {
			// Kept on its old dates rather than stopping the rest.
			unset( $error );
		}
	}

	/**
	 * The rows of a kind that belong to a project and this person may see,
	 * at most a hundred.
	 *
	 * @param Actor                $actor      Who is copying.
	 * @param string               $entity     Entity.
	 * @param int                  $project_id Project id.
	 * @param array<string, mixed> $more       Further conditions.
	 * @return array<int, array<string, mixed>>
	 */
	private function rows( Actor $actor, string $entity, int $project_id, array $more = array() ): array {
		if ( ! $this->plugin->entities()->has( $entity ) ) {
			return array();
		}
		$definition = $this->plugin->entities()->get( $entity );
		$policy     = $this->plugin->get( Policy::class );
		$out        = array();
		foreach ( $this->plugin->service( $entity )->repository()->where( array( 'project_id' => $project_id ) + $more, 'id', 300 ) as $row ) {
			if ( empty( $row['deleted_at'] ) && empty( $row['archived_at'] ) && $policy->can( $actor, Policy::VIEW, $definition, $row ) ) {
				$out[] = $row;
			}
			if ( count( $out ) >= 100 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Puts a copy where the new project is, the way any change is made — so
	 * search, the activity and everything else that listens hear of it.
	 *
	 * @param Actor                $actor  Who is copying.
	 * @param string               $entity Entity.
	 * @param string               $uid    The copy.
	 * @param array<string, mixed> $target The new project.
	 * @param array<string, mixed> $more   Further values (folder, parent).
	 * @return void
	 */
	private function move( Actor $actor, string $entity, string $uid, array $target, array $more = array() ): void {
		$service = $this->plugin->service( $entity );
		$row     = $service->repository()->find_by_uid( $uid );
		if ( ! $row ) {
			return;
		}
		$client     = empty( $target['client_id'] ) ? null : $this->plugin->service( 'clients' )->repository()->find( (int) $target['client_id'] );
		$input      = array(
			'project' => (string) $target['uid'],
			'client'  => $client ? (string) $client['uid'] : null,
		) + $more;
		$definition = $service->entity();
		$input      = array_filter(
			$input,
			static fn( string $key ): bool => $definition->has_column( $key . '_id' ),
			ARRAY_FILTER_USE_KEY
		);
		try {
			$service->update_row( $actor, $row, $input );
		} catch ( ActionError $error ) {
			// Moved as it is, rather than left in the project it came from.
			$service->repository()->update(
				(int) $row['id'],
				array(
					'project_id' => (int) $target['id'],
					'client_id'  => $client ? (int) $client['id'] : null,
				)
			);
		}
	}

	/**
	 * A copied conversation starts with the team only: the old client's
	 * people, and any client grant, are not the new project's to have.
	 *
	 * @param string $uid The copy.
	 * @return void
	 */
	private function team_only( string $uid ): void {
		$thread = $this->plugin->service( 'conversations' )->repository()->find_by_uid( $uid );
		if ( ! $thread ) {
			return;
		}
		global $wpdb;
		$members = $this->plugin->service( 'members' )->repository();
		$access  = $this->plugin->get( AccessService::class );
		$table   = $wpdb->prefix . 'cliezoo_access';
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT principal_type, principal_id FROM {$table} WHERE object_type = 'conversations' AND object_id = %d", (int) $thread['id'] ), ARRAY_A ) as $grant ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table from the prefix; values are placeholders.
			$member = 'user' === $grant['principal_type'] ? $members->find( (int) $grant['principal_id'] ) : null;
			if ( 'client' === $grant['principal_type'] || ( $member && 'client' === (string) $member['kind'] ) ) {
				$access->remove( 'conversations', (int) $thread['id'], (string) $grant['principal_type'], (int) $grant['principal_id'] );
			}
		}
		$people = $this->plugin->service( 'conversation_people' )->repository();
		foreach ( $people->where( array( 'conversation_id' => (int) $thread['id'] ) ) as $place ) {
			$member = $members->find( (int) $place['member_id'] );
			if ( ! $member || 'client' === (string) $member['kind'] ) {
				$people->delete( (int) $place['id'] );
			}
		}
	}

	/**
	 * Copies one thing; one that cannot be copied is left behind rather
	 * than stopping the rest.
	 *
	 * @param callable $work The copying.
	 * @return void
	 */
	private function quietly( callable $work ): void {
		try {
			$work();
		} catch ( ActionError $error ) {
			unset( $error );
		}
	}
}
