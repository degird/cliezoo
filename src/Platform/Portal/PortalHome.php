<?php
/**
 * What a client sees when they sign in.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Portal;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Data\ListQuery;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Boards\Tasks;
use Cliezoo\Platform\Files\Files;
use Cliezoo\Platform\Notifications\Notifier;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * The portal's home page: what is waiting, what is new, the projects and
 * the people (cliezoo.md §6.30 Client dashboard).
 *
 * Every number is counted through the same list the client's own screens
 * use — the same policy, the same portal switches — so a counter never
 * says "3 files" over a page that shows two. A module switched off for
 * this client has no counter at all rather than a zero.
 */
final class PortalHome {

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
	 * The home page for the client signed in.
	 *
	 * @param Actor $actor A client.
	 * @return array<string, mixed>
	 * @throws ActionError When the person is not a client of anybody's.
	 */
	public function for_client( Actor $actor ): array {
		if ( ! $actor->is_client() || ! $actor->active_client_id ) {
			throw ActionError::forbidden();
		}
		$portal = $this->plugin->get( Portal::class );
		$row    = $portal->settings_for( $actor->active_client_id );
		$client = $this->plugin->service( 'clients' )->repository()->find( $actor->active_client_id );

		return array(
			'client'   => $client ? array(
				'uid'  => (string) $client['uid'],
				'name' => (string) $client['name'],
			) : null,
			'cover'    => $portal->cover( $actor, $row ),
			'counters' => $this->counters( $actor, $portal ),
			'recent'   => $this->recent( $actor, $portal ),
			'projects' => $this->projects( $actor, $portal ),
			'contacts' => ! empty( $row['show_contacts'] ) ? $this->contacts( $actor ) : array(),
			'team'     => $portal->team_of( $row ),
		);
	}

	/**
	 * What is waiting, one counter per module the client can see.
	 *
	 * @param Actor  $actor  The client.
	 * @param Portal $portal Portal.
	 * @return array<int, array<string, mixed>>
	 */
	private function counters( Actor $actor, Portal $portal ): array {
		$out = array();
		if ( $this->on( 'requests', $actor, $portal ) ) {
			$out[] = array(
				'key'   => 'requests',
				'label' => __( 'Open requests', 'cliezoo' ),
				'count' => $this->count(
					$actor,
					'requests',
					array(
						array(
							'field' => 'status',
							'op'    => 'nin',
							// Done or turned down (Cliezoo Pro's requests).
							'value' => array( 'done', 'rejected' ),
						),
					)
				),
				'path'  => '/requests',
			);
		}
		if ( $this->on( 'tasks', $actor, $portal ) ) {
			$out[] = array(
				'key'   => 'tasks',
				'label' => __( 'Tasks waiting on you', 'cliezoo' ),
				'count' => count( $this->plugin->get( Tasks::class )->mine( $actor, false, 200 ) ),
				'path'  => '/my-tasks',
			);
		}
		if ( $this->on( 'files', $actor, $portal ) ) {
			$ready = array(
				'field' => 'status',
				'op'    => 'eq',
				'value' => 'ready',
			);
			// Files wait for a review only where they are reviewed (Cliezoo
			// Pro's proofing).
			if ( Files::reviewed( $this->plugin ) ) {
				$out[] = array(
					'key'   => 'approvals',
					'label' => __( 'Files to review', 'cliezoo' ),
					'count' => $this->count(
						$actor,
						'files',
						array(
							$ready,
							array(
								'field' => 'kind',
								'op'    => 'eq',
								'value' => 'upload',
							),
							array(
								'field' => 'approved_at',
								'op'    => 'empty',
							),
							array(
								'field' => 'changes_at',
								'op'    => 'empty',
							),
						),
						PortalTodos::sent_by_the_studio( $this->plugin )
					),
					'path'  => '/files',
				);
			}
			$out[] = array(
				'key'   => 'files',
				'label' => __( 'New files this week', 'cliezoo' ),
				'count' => $this->count(
					$actor,
					'files',
					array(
						$ready,
						array(
							'field' => 'created_at',
							'op'    => 'within',
							'value' => 'this_week',
						),
					)
				),
				'path'  => '/files',
			);
		}
		// Meetings live in the calendar module; the portal names them as
		// "meetings", which is what it shows and what a studio switches off.
		if ( isset( $this->plugin->active_modules()['calendar'] ) && $portal->client_allows( $actor, 'meetings', false ) ) {
			$out[] = array(
				'key'   => 'meetings',
				'label' => __( 'Meetings coming up', 'cliezoo' ),
				'count' => $this->count(
					$actor,
					'meetings',
					array(
						array(
							'field' => 'status',
							'op'    => 'eq',
							'value' => 'booked',
						),
						array(
							'field' => 'starts_at',
							'op'    => 'gte',
							'value' => gmdate( 'Y-m-d H:i:s' ),
						),
					)
				),
				'path'  => '/meetings',
			);
		}
		$unread = isset( $this->plugin->active_modules()['notifications'] ) ? (int) ( $this->plugin->get( Notifier::class )->counts( $actor )['all'] ?? 0 ) : null;
		if ( null !== $unread ) {
			$out[] = array(
				'key'   => 'unread',
				'label' => __( 'Unread', 'cliezoo' ),
				'count' => $unread,
				'path'  => '/inbox',
			);
		}
		/**
		 * The counters on a client's portal home (invoices add "to pay",
		 * documents "to sign").
		 *
		 * @param array $out   Counters: key, label, count, path.
		 * @param Actor $actor The client.
		 */
		return array_values( (array) apply_filters( 'cliezoo_portal_counters', $out, $actor ) );
	}

	/**
	 * The newest things shared with the client: files, documents and
	 * conversations, newest first.
	 *
	 * @param Actor  $actor  The client.
	 * @param Portal $portal Portal.
	 * @return array<int, array<string, mixed>>
	 */
	private function recent( Actor $actor, Portal $portal ): array {
		$kinds = array(
			'files'         => array(
				array(
					'field' => 'status',
					'op'    => 'eq',
					'value' => 'ready',
				),
			),
			'docs'          => array(),
			'conversations' => array(),
			// A new folder made for them counts too (F-0314).
			'folders'       => array(),
		);
		$rows = array();
		foreach ( $kinds as $entity => $filter ) {
			// Folders sit behind the Files switch.
			$switch = 'folders' === $entity ? 'files' : $entity;
			if ( ! $this->on( $switch, $actor, $portal ) || ! $this->plugin->entities()->has( $entity ) ) {
				continue;
			}
			$title = $this->plugin->entities()->get( $entity )->title_field;
			foreach ( $this->list( $actor, $entity, $filter, 6 ) as $record ) {
				$rows[] = array(
					'type'       => $entity,
					'uid'        => (string) $record['uid'],
					'label'      => (string) ( $record[ $title ] ?? '' ),
					'created_at' => $record['created_at'] ?? null,
				);
			}
		}
		usort( $rows, static fn( array $a, array $b ): int => strcmp( (string) $b['created_at'], (string) $a['created_at'] ) );
		return array_slice( $rows, 0, 8 );
	}

	/**
	 * The client's projects, as cards with how far along each one is.
	 *
	 * @param Actor  $actor  The client.
	 * @param Portal $portal Portal.
	 * @return array<int, array<string, mixed>>
	 */
	private function projects( Actor $actor, Portal $portal ): array {
		if ( ! $this->on( 'projects', $actor, $portal ) || ! $this->plugin->entities()->has( 'projects' ) ) {
			return array();
		}
		$out = array();
		foreach ( $this->list( $actor, 'projects', array(), 6 ) as $record ) {
			$out[] = array(
				'uid'      => (string) $record['uid'],
				'name'     => (string) ( $record['name'] ?? '' ),
				'status'   => (string) ( $record['status'] ?? '' ),
				'progress' => (int) ( $record['progress'] ?? 0 ),
				'due_date' => $record['due_date'] ?? null,
			);
		}
		return $out;
	}

	/**
	 * The client's own people: who else at the company has a way in.
	 *
	 * @param Actor $actor The client.
	 * @return array<int, array<string, string>>
	 */
	private function contacts( Actor $actor ): array {
		$out = array();
		foreach ( $this->plugin->service( 'contacts' )->repository()->where( array( 'client_id' => $actor->active_client_id ), 'name' ) as $contact ) {
			if ( ! empty( $contact['deleted_at'] ) || ! in_array( (string) ( $contact['portal_status'] ?? '' ), array( 'active', 'invited' ), true ) ) {
				continue;
			}
			$out[] = array(
				'uid'   => (string) $contact['uid'],
				'name'  => (string) $contact['name'],
				'title' => (string) ( $contact['title'] ?? '' ),
				'email' => (string) ( $contact['email'] ?? '' ),
				'role'  => (string) ( $contact['portal_role'] ?? '' ),
			);
			if ( count( $out ) >= 50 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Whether this client's portal shows a module.
	 *
	 * @param string $module Module id.
	 * @param Actor  $actor  The client.
	 * @param Portal $portal Portal.
	 * @return bool
	 */
	private function on( string $module, Actor $actor, Portal $portal ): bool {
		return isset( $this->plugin->active_modules()[ Portal::module_of( $module ) ] ) && $portal->client_allows( $actor, $module, false );
	}

	/**
	 * How many of something the client can see.
	 *
	 * @param Actor                            $actor  The client.
	 * @param string                           $entity Entity.
	 * @param array<int, array<string, mixed>> $filter Conditions.
	 * @param string                           $where  A condition of its own, or ''.
	 * @return int|null Null when they may not list it.
	 */
	private function count( Actor $actor, string $entity, array $filter, string $where = '' ): ?int {
		if ( ! $this->plugin->entities()->has( $entity ) ) {
			return null;
		}
		$query             = new ListQuery();
		$query->limit      = 1;
		$query->with_total = true;
		$query->filter     = $filter ? array( 'and' => $filter ) : array();
		if ( '' !== $where ) {
			$query->where( $where );
		}
		try {
			$listed = $this->plugin->service( $entity )->list( $actor, $query );
		} catch ( ActionError $error ) {
			return null;
		}
		return (int) ( $listed['meta']['total'] ?? 0 );
	}

	/**
	 * The newest few of something the client can see.
	 *
	 * @param Actor                            $actor  The client.
	 * @param string                           $entity Entity.
	 * @param array<int, array<string, mixed>> $filter Conditions.
	 * @param int                              $limit  How many.
	 * @return array<int, array<string, mixed>>
	 */
	private function list( Actor $actor, string $entity, array $filter, int $limit ): array {
		$query         = new ListQuery();
		$query->limit  = $limit;
		$query->sort   = '-created_at';
		$query->filter = $filter ? array( 'and' => $filter ) : array();
		try {
			return (array) $this->plugin->service( $entity )->list( $actor, $query )['data'];
		} catch ( ActionError $error ) {
			return array();
		}
	}
}
