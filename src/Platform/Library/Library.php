<?php
/**
 * Everything the workspace keeps, in one list.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Library;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Data\ListQuery;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * The library is not a table of its own: it asks each kind of record for
 * what this person may see, through that kind's own list — the same scope,
 * the same policy, the same presenter — and puts the answers together,
 * newest first. Nothing is listed here that its own screen would not list.
 *
 * Its archive and its trash are the same: one place to find what was put
 * away, whatever it was, and to bring it back or let it go.
 */
final class Library {

	/**
	 * The most rows one page holds.
	 */
	public const MOST = 100;

	/**
	 * The most items one restore or delete takes.
	 */
	public const BATCH = 100;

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
	 * The kinds the library knows, each an entity and, for files, which
	 * files: an embed and a link are files to the database and something
	 * else to the person looking.
	 *
	 * @return array<string, array{label: string, entity: string, filter: array<int, array<string, mixed>>}>
	 */
	public function kinds(): array {
		$kinds = array(
			'boards'        => array(
				'label'  => __( 'Boards', 'cliezoo' ),
				'entity' => 'boards',
				'filter' => array(),
			),
			'conversations' => array(
				'label'  => __( 'Conversations', 'cliezoo' ),
				'entity' => 'conversations',
				'filter' => array(),
			),
			'docs'          => array(
				'label'  => __( 'Documents', 'cliezoo' ),
				'entity' => 'docs',
				'filter' => array(),
			),
			'embeds'        => array(
				'label'  => __( 'Embeds', 'cliezoo' ),
				'entity' => 'files',
				'filter' => array(
					array(
						'field' => 'kind',
						'op'    => 'eq',
						'value' => 'embed',
					),
				),
			),
			'files'         => array(
				'label'  => __( 'Files', 'cliezoo' ),
				'entity' => 'files',
				'filter' => array(
					array(
						'field' => 'kind',
						'op'    => 'eq',
						'value' => 'upload',
					),
					// A row that never finished uploading is not a file.
					array(
						'field' => 'status',
						'op'    => 'eq',
						'value' => 'ready',
					),
				),
			),
			'links'         => array(
				'label'  => __( 'Links', 'cliezoo' ),
				'entity' => 'files',
				'filter' => array(
					array(
						'field' => 'kind',
						'op'    => 'eq',
						'value' => 'link',
					),
				),
			),
			'milestones'    => array(
				'label'  => __( 'Milestones', 'cliezoo' ),
				'entity' => 'milestones',
				'filter' => array(),
			),
			'tasks'         => array(
				'label'  => __( 'Tasks', 'cliezoo' ),
				'entity' => 'tasks',
				'filter' => array(),
			),
		);
		/**
		 * The kinds of record the library lists (quotes, invoices and forms
		 * join as their modules arrive).
		 *
		 * @param array $kinds id => {label, entity, filter}.
		 */
		$kinds = (array) apply_filters( 'cliezoo_library_kinds', $kinds );
		$have  = $this->plugin->entities();
		return array_filter(
			$kinds,
			static fn( $kind ): bool => is_array( $kind ) && ! empty( $kind['entity'] ) && $have->has( (string) $kind['entity'] )
		);
	}

	/**
	 * One page of the library.
	 *
	 * @param Actor                $actor Who is looking.
	 * @param array<string, mixed> $in    kind, view (everything|archive|trash), q, author, created, client, project, visibility, cursor, limit.
	 * @return array{data: array<int, array<string, mixed>>, meta: array<string, mixed>}
	 * @throws ActionError On an unknown kind or a trash nobody may see.
	 */
	public function page( Actor $actor, array $in ): array {
		$kinds = $this->kinds();
		$kind  = (string) ( $in['kind'] ?? '' );
		if ( '' !== $kind && ! isset( $kinds[ $kind ] ) ) {
			throw ActionError::validation( __( 'The library does not keep that kind of thing.', 'cliezoo' ) );
		}
		$view  = (string) ( $in['view'] ?? 'everything' );
		$state = array(
			'everything' => 'active',
			'archive'    => 'archived',
			'trash'      => 'trash',
		)[ $view ] ?? 'active';
		if ( 'trash' === $state && ! $actor->is_staff() ) {
			throw ActionError::forbidden();
		}
		$limit  = max( 1, min( self::MOST, (int) ( $in['limit'] ?? 50 ) ) );
		$cursor = (string) ( $in['cursor'] ?? '' );
		$after  = self::cursor( $cursor );
		if ( '' !== $cursor && ! $after ) {
			throw ActionError::validation( __( 'That page of the library cannot be found. Start from the top again.', 'cliezoo' ) );
		}
		$wants = '' !== $kind ? array( $kind => $kinds[ $kind ] ) : $kinds;

		// One order for everything: newest first, then by kind, then by id —
		// the order each kind's own query already returns ties in — so the
		// place one page stopped is a place every kind can start from.
		$rows = array();
		foreach ( $wants as $id => $spec ) {
			foreach ( $this->from_kind( $actor, (string) $id, $spec, $in, $state, $after, $limit + 1 ) as $row ) {
				$rows[] = $row;
			}
		}
		usort( $rows, static fn( array $a, array $b ): int => self::position( $b ) <=> self::position( $a ) );
		$more = count( $rows ) > $limit;
		$rows = array_slice( $rows, 0, $limit );
		$last = $rows ? $rows[ count( $rows ) - 1 ] : null;
		foreach ( $rows as $i => $row ) {
			unset( $rows[ $i ]['sort_at'], $rows[ $i ]['row_id'] );
		}
		return array(
			'data' => $rows,
			'meta' => array_filter(
				array(
					'has_more'    => $more,
					'next_cursor' => $more && $last ? self::encode( self::position( $last ) ) : null,
				),
				static fn( $value ): bool => null !== $value
			),
		);
	}

	/**
	 * Where a row sits in the library's one order.
	 *
	 * @param array<string, mixed> $row A library row with sort_at and row_id.
	 * @return array{0: string, 1: string, 2: int}
	 */
	private static function position( array $row ): array {
		return array( (string) $row['sort_at'], (string) $row['type'], (int) $row['row_id'] );
	}

	/**
	 * Brings things back from the archive or the trash.
	 *
	 * @param Actor                            $actor Who is asking.
	 * @param array<int, array<string, mixed>> $items {type, uid} pairs.
	 * @return array{done: int, failed: array<int, array<string, string>>}
	 */
	public function restore( Actor $actor, array $items ): array {
		return $this->each(
			$items,
			function ( string $entity, string $uid ) use ( $actor ): void {
				$service = $this->plugin->service( $entity );
				$row     = $service->repository()->find_by_uid( $uid );
				if ( $row && empty( $row['deleted_at'] ) && ! empty( $row['archived_at'] ) ) {
					$service->archive( $actor, $uid, false );
					return;
				}
				// Out of the trash it goes back to where it was: the archive,
				// if it was archived before it was thrown away.
				if ( ! $row || empty( $row['deleted_at'] ) ) {
					throw ActionError::validation( __( 'That is neither archived nor in the trash.', 'cliezoo' ) );
				}
				$service->restore( $actor, $uid );
			}
		);
	}

	/**
	 * Deletes things in the trash for good.
	 *
	 * @param Actor                            $actor Who is asking.
	 * @param array<int, array<string, mixed>> $items {type, uid} pairs.
	 * @return array{done: int, failed: array<int, array<string, string>>}
	 */
	public function purge( Actor $actor, array $items ): array {
		return $this->each(
			$items,
			function ( string $entity, string $uid ) use ( $actor ): void {
				$this->plugin->service( $entity )->purge( $actor, $uid );
			}
		);
	}

	/**
	 * Empties the trash of every kind the library keeps.
	 *
	 * @param Actor $actor Who is asking (an admin).
	 * @return array{purged: int, left: int}
	 * @throws ActionError When they may not.
	 */
	public function empty_trash( Actor $actor ): array {
		if ( ! $actor->is_admin() ) {
			throw ActionError::forbidden();
		}
		$purged = 0;
		$left   = 0;
		$seen   = array();
		foreach ( $this->kinds() as $spec ) {
			$entity = (string) $spec['entity'];
			if ( isset( $seen[ $entity ] ) || ! $this->plugin->entities()->get( $entity )->soft_delete ) {
				continue;
			}
			$seen[ $entity ] = true;
			$done            = $this->plugin->service( $entity )->empty_trash( $actor );
			$purged         += (int) $done['purged'];
			$left           += (int) $done['left'];
		}
		return array(
			'purged' => $purged,
			'left'   => $left,
		);
	}

	/**
	 * One kind's share of a page, presented as library rows.
	 *
	 * @param Actor                                         $actor Who is looking.
	 * @param string                                        $id    The kind.
	 * @param array<string, mixed>                          $spec  Its entity and filter.
	 * @param array<string, mixed>                          $in    The request.
	 * @param string                                        $state active|archived|trash.
	 * @param array{at: string, type: string, id: int}|null $after Where the last page stopped.
	 * @param int                                           $limit How many to take.
	 * @return array<int, array<string, mixed>>
	 */
	private function from_kind( Actor $actor, string $id, array $spec, array $in, string $state, ?array $after, int $limit ): array {
		$entity  = $this->plugin->entities()->get( (string) $spec['entity'] );
		$service = $this->plugin->service( $entity->name );
		$and     = (array) $spec['filter'];
		if ( ! empty( $in['author'] ) ) {
			$and[] = array(
				'field' => 'created_by',
				'op'    => 'eq',
				'value' => (string) $in['author'],
			);
		}
		if ( ! empty( $in['created'] ) ) {
			$and[] = array(
				'field' => 'created_at',
				'op'    => 'within',
				'value' => (string) $in['created'],
			);
		}
		foreach ( array(
			'client'  => $entity->client_field,
			'project' => $entity->project_field,
		) as $key => $column ) {
			if ( empty( $in[ $key ] ) ) {
				continue;
			}
			// Asked for one client's things, a kind that belongs to no
			// client has none.
			if ( '' === $column ) {
				return array();
			}
			$and[] = array(
				'field' => $entity->input_key( $column ),
				'op'    => 'eq',
				'value' => (string) $in[ $key ],
			);
		}
		if ( ! empty( $in['visibility'] ) ) {
			if ( ! $entity->shareable ) {
				return array();
			}
			$and[] = array(
				'field' => 'access',
				'op'    => 'eq',
				'value' => (string) $in['visibility'],
			);
		}
		$query             = new ListQuery();
		$query->state      = $state;
		$query->sort       = '-created_at';
		$query->limit      = $limit;
		$query->search     = (string) ( $in['q'] ?? '' );
		$query->filter     = $and ? array( 'and' => $and ) : array();
		$query->with_total = false;
		if ( $after ) {
			// Everything after where the last page stopped, in the one order:
			// older; or as old, of a kind that sorts after it; or as old and
			// of the same kind, with a lower id.
			$compare = strcmp( $id, $after['type'] );
			if ( $compare > 0 ) {
				$query->where( 't.created_at < %s', array( $after['at'] ) );
			} elseif ( 0 === $compare ) {
				$query->where( '( t.created_at < %s OR ( t.created_at = %s AND t.id < %d ) )', array( $after['at'], $after['at'], $after['id'] ) );
			} else {
				$query->where( 't.created_at <= %s', array( $after['at'] ) );
			}
		}
		try {
			$listed = $service->list( $actor, $query );
		} catch ( ActionError $error ) {
			// A kind this person may not list has nothing to show them — it
			// does not stop the rest.
			return array();
		}
		$ids = $this->ids( $entity->table(), array_column( (array) $listed['data'], 'uid' ) );

		$title = $entity->title_field;
		$out   = array();
		foreach ( (array) $listed['data'] as $record ) {
			// A draft invoice has no number yet, and a link with no words is
			// a link nobody using a screen reader can tell from the next.
			$label = '';
			foreach ( array( $title, 'name', 'title' ) as $field ) {
				if ( '' === $label && is_scalar( $record[ $field ] ?? null ) ) {
					$label = trim( (string) $record[ $field ] );
				}
			}
			if ( '' === $label ) {
				/* translators: %s: what kind of record it is, e.g. "Invoice". */
				$label = sprintf( __( '%s with no name yet', 'cliezoo' ), $entity->label );
			}
			$at      = self::mysql( (string) ( $record['created_at'] ?? '' ) );
			$client  = $entity->client_field ? ( $record[ $entity->input_key( $entity->client_field ) ] ?? null ) : null;
			$project = $entity->project_field ? ( $record[ $entity->input_key( $entity->project_field ) ] ?? null ) : null;
			$out[]   = array(
				'type'        => $id,
				'entity'      => $entity->name,
				'uid'         => (string) $record['uid'],
				'label'       => $label,
				'kind'        => (string) $spec['label'],
				'visibility'  => $entity->shareable ? ( $record['access'] ?? null ) : null,
				'client'      => is_array( $client ) ? $client : null,
				'project'     => is_array( $project ) ? $project : null,
				'author'      => is_array( $record['created_by'] ?? null ) ? $record['created_by'] : null,
				'created_at'  => $record['created_at'] ?? null,
				'archived_at' => $record['archived_at'] ?? null,
				'deleted_at'  => $record['deleted_at'] ?? null,
				'board'       => 'tasks' === $entity->name && is_array( $record['board'] ?? null ) ? $record['board'] : null,
				'sort_at'     => $at,
				'row_id'      => (int) ( $ids[ (string) $record['uid'] ] ?? 0 ),
			);
		}
		return $out;
	}

	/**
	 * The ids behind some uids, in one query.
	 *
	 * @param string   $table The entity's table.
	 * @param string[] $uids  Uids.
	 * @return array<string, int> uid => id.
	 */
	private function ids( string $table, array $uids ): array {
		global $wpdb;
		$uids = array_values( array_filter( array_map( 'strval', $uids ) ) );
		if ( ! $uids ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $uids ), '%s' ) );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, uid FROM {$table} WHERE uid IN ({$in})", $uids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table from the entity definition; every value is a placeholder.
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['uid'] ] = (int) $row['id'];
		}
		return $out;
	}

	/**
	 * Runs one thing per item, each on its own: one that fails is named,
	 * the rest still happen.
	 *
	 * @param array<int, array<string, mixed>> $items {type, uid} pairs.
	 * @param callable                         $work  fn( entity, uid ).
	 * @return array{done: int, failed: array<int, array<string, string>>}
	 */
	private function each( array $items, callable $work ): array {
		$kinds  = $this->kinds();
		$done   = 0;
		$failed = array();
		foreach ( array_slice( $items, 0, self::BATCH ) as $item ) {
			$type = (string) ( $item['type'] ?? '' );
			$uid  = (string) ( $item['uid'] ?? '' );
			if ( ! isset( $kinds[ $type ] ) ) {
				$failed[] = array(
					'type'    => $type,
					'uid'     => $uid,
					'message' => __( 'The library does not keep that kind of thing.', 'cliezoo' ),
				);
				continue;
			}
			try {
				$work( (string) $kinds[ $type ]['entity'], $uid );
				++$done;
			} catch ( ActionError $error ) {
				$failed[] = array(
					'type'    => $type,
					'uid'     => $uid,
					'message' => $error->getMessage(),
				);
			}
		}
		return array(
			'done'   => $done,
			'failed' => $failed,
		);
	}

	/**
	 * A presented date as the database keeps it.
	 *
	 * @param string $iso ISO 8601.
	 * @return string
	 */
	private static function mysql( string $iso ): string {
		$time = strtotime( $iso );
		return false === $time ? '' : gmdate( 'Y-m-d H:i:s', $time );
	}

	/**
	 * Where a page stopped, as the next page's cursor.
	 *
	 * @param array{0: string, 1: string, 2: int} $position The last row's place.
	 * @return string
	 */
	private static function encode( array $position ): string {
		return rtrim( strtr( base64_encode( (string) wp_json_encode( $position ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- An opaque cursor, not obfuscation.
	}

	/**
	 * A cursor read back, or null when there is none or it is not one.
	 *
	 * @param string $cursor The cursor.
	 * @return array{at: string, type: string, id: int}|null
	 */
	private static function cursor( string $cursor ): ?array {
		if ( '' === $cursor ) {
			return null;
		}
		$raw   = base64_decode( strtr( $cursor, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- An opaque cursor, not obfuscation.
		$place = false === $raw ? null : json_decode( $raw, true );
		if ( ! is_array( $place ) || 3 !== count( $place ) || ! is_string( $place[0] ) || ! is_string( $place[1] ) || ! is_int( $place[2] )
			|| 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $place[0] )
			|| 1 !== preg_match( '/^[a-z_]{1,40}$/', $place[1] ) ) {
			return null;
		}
		return array(
			'at'   => $place[0],
			'type' => $place[1],
			'id'   => $place[2],
		);
	}
}
