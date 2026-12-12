<?php
/**
 * What a doc does: what it may hold, who it tells, where it sits, what it
 * shows.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Docs;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Data\Serializer;
use Cliezoo\Core\Plugin;
use Cliezoo\Infrastructure\Storage\Downloads;
use Cliezoo\Infrastructure\Storage\Uploads;
use Cliezoo\Platform\Notifications\Notifier;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;
use Cliezoo\Platform\Records\Comments;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.
// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tables and fragments come from code; every value is a placeholder.

/**
 * The docs service.
 */
final class Docs {

	/**
	 * Docs one tree holds. Past this the tree says so rather than
	 * pretending it is all of them.
	 */
	public const TREE = 2000;

	/**
	 * How long the address of a picture in a doc works.
	 */
	private const MEDIA_TTL = 900;

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Set while a doc is being copied, from another or from a template: the
	 * people it names were told when it was written.
	 *
	 * @var bool
	 */
	private bool $copying = false;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * What a client may read: a doc shared with their company the way any
	 * record is, and what an add-on adds to that.
	 *
	 * @param Actor $actor A client.
	 * @return array{0: string, 1: array<int, mixed>}
	 */
	public function client_scope( Actor $actor ): array {
		global $wpdb;
		$client   = (int) $actor->active_client_id;
		$access   = $wpdb->prefix . 'cliezoo_access';
		$projects = $this->plugin->entities()->has( 'projects' ) ? $this->plugin->entities()->get( 'projects' )->table() : '';
		$inherit  = '' !== $projects
			? " OR (t.access = 'inherit' AND EXISTS (SELECT 1 FROM {$projects} p WHERE p.id = t.project_id AND p.access IN ('clients','public') AND p.portal_access <> 'hidden'))"
			: '';
		$sql      = "(t.client_id = %d AND (t.access IN ('clients','public'){$inherit} OR EXISTS (SELECT 1 FROM {$access} a WHERE a.object_type = 'docs' AND a.object_id = t.id AND a.principal_type = 'client' AND a.principal_id = %d)))";
		$args     = array( $client, $client );
		/**
		 * More docs a client may read, each a [condition on `t`, its
		 * arguments] OR-ed with the ones shared with their company (Cliezoo
		 * Pro's knowledge base: the docs published for them).
		 *
		 * @param array $parts Conditions and their arguments.
		 * @param Actor $actor The client.
		 */
		foreach ( (array) apply_filters( 'cliezoo_docs_client_scope', array(), $actor ) as $part ) {
			if ( is_array( $part ) && is_string( $part[0] ?? null ) ) {
				$sql .= ' OR ' . $part[0];
				$args = array_merge( $args, (array) ( $part[1] ?? array() ) );
			}
		}
		return array( '(' . $sql . ')', $args );
	}

	/**
	 * Cleans what is about to be saved.
	 *
	 * The blocks are rebuilt from the allowlist and their text kept for
	 * search. A doc cannot sit inside itself, or inside one of its own
	 * pages.
	 *
	 * @param array<string, mixed>      $data  Column values.
	 * @param array<string, mixed>|null $row   The doc as it was, for an edit.
	 * @param Actor                     $actor Who is saving.
	 * @return array<string, mixed>
	 * @throws ActionError When it would sit inside itself.
	 */
	public function before_save( array $data, ?array $row, Actor $actor ): array {
		if ( array_key_exists( 'content', $data ) || null === $row ) {
			$clean             = DocContent::clean( $data['content'] ?? null );
			$data['content']   = (string) wp_json_encode( $clean['content'] );
			$data['body_text'] = $clean['text'];
		}
		// Putting a doc inside another changes that one too: its list of
		// pages. Seeing it is not enough.
		$moving = ! empty( $data['parent_id'] ) && ( null === $row || (int) ( $row['parent_id'] ?? 0 ) !== (int) $data['parent_id'] );
		if ( $moving && ! $actor->is_system() ) {
			$service = $this->plugin->service( 'docs' );
			$parent  = $service->repository()->find( (int) $data['parent_id'] );
			if ( ! $parent || ! $this->plugin->policy()->can( $actor, Policy::UPDATE, $service->entity(), $parent ) ) {
				throw ActionError::forbidden();
			}
		}
		if ( array_key_exists( 'tags', $data ) ) {
			$data['tags'] = (string) wp_json_encode( self::tags( $data['tags'] ) );
		}
		if ( ! empty( $data['parent_id'] ) && null !== $row ) {
			$this->check_parent( (int) $row['id'], (int) $data['parent_id'] );
		}
		// A doc made in a project is that project's client's, as a milestone
		// is: a client reads what carries their name, and a doc written on a
		// project's Docs tab carried only the project.
		if ( null === $row && ! empty( $data['project_id'] ) && empty( $data['client_id'] ) && $this->plugin->entities()->has( 'projects' ) ) {
			$project = $this->plugin->service( 'projects' )->repository()->find( (int) $data['project_id'] );
			if ( ! empty( $project['client_id'] ) ) {
				$data['client_id'] = (int) $project['client_id'];
			}
		}
		if ( null === $row && empty( $data['owner_id'] ) && $actor->is_staff() && $actor->member_id ) {
			$data['owner_id'] = $actor->member_id;
		}
		return $data;
	}

	/**
	 * Writes the columns a doc keeps about itself — who was told, its place —
	 * without marking it changed: they are not edits, and a
	 * writer saving meanwhile must not be told somebody else changed it.
	 *
	 * @param int                  $id   The doc.
	 * @param array<string, mixed> $data Columns.
	 * @return void
	 */
	private function quietly( int $id, array $data ): void {
		global $wpdb;
		$wpdb->update( $this->plugin->entities()->get( 'docs' )->table(), $data, array( 'id' => $id ) );
	}

	/**
	 * Tags as a doc keeps them: up to twenty short words, each once.
	 *
	 * @param mixed $given What was sent (a list, or its JSON).
	 * @return array<int, string>
	 */
	public static function tags( $given ): array {
		if ( is_string( $given ) ) {
			$given = json_decode( $given, true );
		}
		$out = array();
		foreach ( is_array( $given ) ? $given : array() as $tag ) {
			$tag = is_scalar( $tag ) ? mb_substr( trim( sanitize_text_field( (string) $tag ) ), 0, 40 ) : '';
			if ( '' !== $tag && ! in_array( $tag, $out, true ) ) {
				$out[] = $tag;
			}
		}
		return array_slice( $out, 0, 20 );
	}

	/**
	 * Refuses a parent that is the doc itself or one of its own pages.
	 *
	 * @param int $doc_id    The doc.
	 * @param int $parent_id Where it would go.
	 * @return void
	 * @throws ActionError When it would sit inside itself.
	 */
	private function check_parent( int $doc_id, int $parent_id ): void {
		$repo = $this->plugin->service( 'docs' )->repository();
		$seen = 0;
		for ( $at = $parent_id; $at && $seen < 100; ++$seen ) {
			if ( $at === $doc_id ) {
				throw ActionError::validation( __( 'A doc cannot go inside itself or one of its own pages.', 'cliezoo' ), array( 'parent' => __( 'Choose another place.', 'cliezoo' ) ) );
			}
			$up = $repo->find( $at );
			$at = $up ? (int) ( $up['parent_id'] ?? 0 ) : 0;
		}
	}

	/**
	 * When a doc is gone for good, its pages stay and move up to where it
	 * was, rather than disappearing with it.
	 *
	 * @param array<string, mixed> $row The doc.
	 * @return void
	 */
	public function lift_pages( array $row ): void {
		$this->plugin->service( 'docs' )->repository()->update_where(
			array( 'parent_id' => $row['parent_id'] ?? null ),
			array( 'parent_id' => (int) $row['id'] )
		);
	}

	/**
	 * A doc as a client is shown it: the records it points at only when
	 * they could open those too. A doc a client may read may have been
	 * written for another of them, inside a project of theirs.
	 *
	 * @param array<int, array<string, mixed>> $out   Presented docs.
	 * @param array<int, array<string, mixed>> $rows  The rows behind them.
	 * @param Actor                            $actor A client.
	 * @return array<int, array<string, mixed>>
	 */
	public function present_for_client( array $out, array $rows, Actor $actor ): array {
		$rows     = array_values( $rows );
		$policy   = $this->plugin->policy();
		$entities = $this->plugin->entities();
		$visible  = function ( string $entity, $id ) use ( $policy, $entities, $actor ): bool {
			if ( empty( $id ) || ! $entities->has( $entity ) ) {
				return false;
			}
			$row = $this->plugin->service( $entity )->repository()->find( (int) $id );
			return $row && empty( $row['deleted_at'] ) && $policy->can( $actor, Policy::VIEW, $entities->get( $entity ), $row );
		};
		foreach ( $out as $i => $doc ) {
			$row = $rows[ $i ] ?? null;
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( (int) ( $row['client_id'] ?? 0 ) !== (int) $actor->active_client_id ) {
				$out[ $i ]['client'] = null;
			}
			if ( ! $visible( 'projects', $row['project_id'] ?? 0 ) ) {
				$out[ $i ]['project'] = null;
			}
			if ( ! $visible( 'docs', $row['parent_id'] ?? 0 ) ) {
				$out[ $i ]['parent'] = null;
			}
			if ( ! empty( $doc['cover_file'] ) && is_array( $doc['cover_file'] ) ) {
				$out[ $i ]['cover_file'] = array( 'uid' => $doc['cover_file']['uid'] ?? '' );
			}
			unset( $out[ $i ]['task'], $out[ $i ]['owner'], $out[ $i ]['created_by'] );
		}
		return $out;
	}

	/**
	 * Tells the people a doc names that it names them — once each.
	 *
	 * @param array<string, mixed> $row   The doc.
	 * @param Actor                $actor Who wrote it.
	 * @return void
	 */
	public function tell_mentioned( array $row, Actor $actor ): void {
		$clean = DocContent::clean( $row['content'] ?? null );
		$uids  = array_slice( $clean['mentions']['members'] ?? array(), 0, 50 );
		if ( ! $uids ) {
			return;
		}
		if ( $this->copying ) {
			$this->quietly( (int) $row['id'], array( 'mentioned' => (string) wp_json_encode( array_map( 'intval', $this->plugin->service( 'members' )->repository()->ids_for( $uids ) ) ) ) );
			return;
		}
		$told  = json_decode( (string) ( $row['mentioned'] ?? '' ), true );
		$told  = is_array( $told ) ? array_map( 'intval', $told ) : array();
		$named = array();
		foreach ( $this->plugin->service( 'members' )->repository()->ids_for( $uids ) as $id ) {
			if ( ! in_array( (int) $id, $told, true ) && (int) $id !== $actor->member_id ) {
				$named[] = (int) $id;
			}
		}
		if ( ! $named ) {
			return;
		}
		$entity   = $this->plugin->entities()->get( 'docs' );
		$named    = $this->plugin->get( Comments::class )->who_may_see( $named, $entity, $row, false );
		$now_told = $told;
		foreach ( $named as $id ) {
			$now_told[] = (int) $id;
		}
		$this->quietly( (int) $row['id'], array( 'mentioned' => (string) wp_json_encode( $now_told ) ) );
		if ( ! $named ) {
			return;
		}
		do_action(
			'cliezoo_notify',
			'doc.mention',
			$named,
			array(
				/* translators: 1: a person, 2: the doc's title. */
				'title'  => sprintf( __( '%1$s mentioned you in "%2$s"', 'cliezoo' ), $this->plugin->get( Notifier::class )->member_name( $actor->member_id ), (string) $row['title'] ),
				'entity' => $entity,
				'row'    => $row,
				'actor'  => $actor->member_id,
			)
		);
	}

	/**
	 * A doc as its page shows it: the doc, addresses for the pictures and
	 * recordings in it, where it sits, its pages, what it borrows from
	 * other docs.
	 *
	 * @param Actor  $actor Who is reading.
	 * @param string $uid   Doc uid.
	 * @return array<string, mixed>
	 */
	public function page( Actor $actor, string $uid ): array {
		$service = $this->plugin->service( 'docs' );
		$row     = $service->load( $actor, $uid );
		$clean   = DocContent::clean( $row['content'] ?? null );
		$editor  = $actor->is_staff() && $this->plugin->policy()->can( $actor, Policy::UPDATE, $service->entity(), $row );
		// Whoever writes it sees every file put on it — one uploaded a moment
		// ago is not in the saved blocks yet. A reader sees what the doc shows.
		$files = $clean['files'];
		if ( $editor ) {
			foreach ( $this->plugin->service( 'files' )->repository()->where(
				array(
					'object_type' => 'docs',
					'object_id'   => (int) $row['id'],
				),
				'id',
				500
			) as $file ) {
				$files[] = (string) $file['uid'];
			}
		}
		$out = array(
			'doc'      => $service->get( $actor, $uid ),
			'media'    => $this->media( $row, $files ),
			'path'     => $this->path( $actor, $row ),
			'pages'    => $this->pages( $actor, (int) $row['id'] ),
			'synced'   => $this->synced( $actor, $clean['content'] ),
			'can_edit' => $this->plugin->policy()->can( $actor, Policy::UPDATE, $service->entity(), $row ),
		);
		return $out;
	}

	/**
	 * Addresses for the files a doc shows, signed for whoever may read the
	 * doc. Only files put on this doc: a doc cannot borrow somebody else's
	 * picture by naming it.
	 *
	 * @param array<string, mixed> $row   The doc.
	 * @param array<int, string>   $uids  File uids in its blocks.
	 * @param bool                 $cover Whether its cover picture too.
	 * @return array<string, array<string, mixed>>
	 */
	private function media( array $row, array $uids, bool $cover = true ): array {
		if ( $cover && ! empty( $row['cover_file_id'] ) ) {
			$cover = $this->plugin->service( 'files' )->repository()->find( (int) $row['cover_file_id'] );
			if ( $cover ) {
				$uids[] = (string) $cover['uid'];
			}
		}
		$out  = array();
		$repo = $this->plugin->service( 'files' )->repository();
		foreach ( array_slice( array_values( array_unique( $uids ) ), 0, 500 ) as $uid ) {
			$file = $repo->find_by_uid( $uid );
			if (
				! $file
				|| ! empty( $file['deleted_at'] )
				|| 'ready' !== $file['status']
				|| 'upload' !== $file['kind']
				|| 'docs' !== (string) ( $file['object_type'] ?? '' )
				|| (int) ( $file['object_id'] ?? 0 ) !== (int) $row['id']
			) {
				continue;
			}
			$picture     = Downloads::is_image( (string) $file['mime'] );
			$out[ $uid ] = array(
				'url'  => Downloads::signed_url( $uid, self::MEDIA_TTL, $picture ? 'cover' : 'file' ),
				'name' => (string) $file['name'],
				'mime' => (string) $file['mime'],
				'size' => (int) $file['size'],
			);
		}
		return $out;
	}

	/**
	 * The docs above this one, that the reader may open, top first.
	 *
	 * @param Actor                $actor Who is reading.
	 * @param array<string, mixed> $row   The doc.
	 * @return array<int, array{uid: string, title: string}>
	 */
	private function path( Actor $actor, array $row ): array {
		$repo   = $this->plugin->service( 'docs' )->repository();
		$entity = $this->plugin->entities()->get( 'docs' );
		$out    = array();
		$at     = (int) ( $row['parent_id'] ?? 0 );
		for ( $i = 0; $at && $i < 20; ++$i ) {
			$up = $repo->find( $at );
			if ( ! $up || ! empty( $up['deleted_at'] ) || ! $this->plugin->policy()->can( $actor, Policy::VIEW, $entity, $up ) ) {
				break;
			}
			array_unshift(
				$out,
				array(
					'uid'   => (string) $up['uid'],
					'title' => (string) $up['title'],
				)
			);
			$at = (int) ( $up['parent_id'] ?? 0 );
		}
		return $out;
	}

	/**
	 * The pages directly inside a doc, that the reader may open.
	 *
	 * @param Actor $actor  Who is reading.
	 * @param int   $doc_id The doc.
	 * @return array<int, array<string, mixed>>
	 */
	private function pages( Actor $actor, int $doc_id ): array {
		return array_values( array_filter( $this->tree( $actor ), static fn( array $one ): bool => $one['parent_id'] === $doc_id ) );
	}

	/**
	 * The blocks this doc shows from other docs (synced blocks), from docs
	 * the reader may open. A block from a doc they cannot read is left out,
	 * rather than shown to them through somebody else's page.
	 *
	 * @param Actor                $actor   Who is reading.
	 * @param array<string, mixed> $content The doc's blocks.
	 * @return array<string, array<string, mixed>>
	 */
	private function synced( Actor $actor, array $content ): array {
		$wanted = array();
		$walk   = static function ( array $node ) use ( &$walk, &$wanted ): void {
			if ( 'synced' === ( $node['type'] ?? '' ) && isset( $node['attrs']['doc'], $node['attrs']['block'] ) ) {
				$wanted[ (string) $node['attrs']['doc'] ][] = (string) $node['attrs']['block'];
			}
			foreach ( (array) ( $node['content'] ?? array() ) as $child ) {
				if ( is_array( $child ) ) {
					$walk( $child );
				}
			}
		};
		$walk( $content );
		$out     = array();
		$service = $this->plugin->service( 'docs' );
		foreach ( array_slice( $wanted, 0, 20, true ) as $doc => $blocks ) {
			$row = $service->repository()->find_by_uid( $doc );
			if ( ! $row || ! empty( $row['deleted_at'] ) || ! $this->plugin->policy()->can( $actor, Policy::VIEW, $service->entity(), $row ) ) {
				continue;
			}
			$source = DocContent::clean( $row['content'] ?? null )['content'];
			foreach ( $blocks as $block ) {
				$found = self::find_block( $source, $block );
				if ( $found ) {
					// Its pictures are the other doc's, signed for a reader
					// who may open that doc — which this one is.
					$files                      = DocContent::clean(
						array(
							'type'    => 'doc',
							'content' => array( $found ),
						)
					)['files'];
					$out[ $doc . '#' . $block ] = array(
						'node'  => $found,
						'title' => (string) $row['title'],
						'media' => $files ? $this->media( $row, $files, false ) : (object) array(),
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Blocks without their pictures and files: what a template keeps, since
	 * the files belong to the doc it was made from.
	 *
	 * @param array<string, mixed> $node Blocks.
	 * @return array<string, mixed>
	 */
	public static function without_media( array $node ): array {
		if ( isset( $node['content'] ) && is_array( $node['content'] ) ) {
			$kept = array();
			foreach ( $node['content'] as $child ) {
				if ( is_array( $child ) && 'media' !== ( $child['type'] ?? '' ) ) {
					$kept[] = self::without_media( $child );
				}
			}
			$node['content'] = $kept;
		}
		return $node;
	}

	/**
	 * A block of a doc by its id.
	 *
	 * @param array<string, mixed> $node Where to look.
	 * @param string               $id   Block id.
	 * @return array<string, mixed>|null
	 */
	public static function find_block( array $node, string $id ): ?array {
		if ( ( $node['attrs']['id'] ?? null ) === $id && 'synced' !== ( $node['type'] ?? '' ) ) {
			return $node;
		}
		foreach ( (array) ( $node['content'] ?? array() ) as $child ) {
			if ( is_array( $child ) ) {
				$found = self::find_block( $child, $id );
				if ( $found ) {
					return $found;
				}
			}
		}
		return null;
	}

	/**
	 * Every doc the reader may open, as a tree's rows.
	 *
	 * @param Actor $actor Who is reading.
	 * @return array<int, array<string, mixed>>
	 */
	public function tree( Actor $actor ): array {
		global $wpdb;
		$entity = $this->plugin->entities()->get( 'docs' );
		$scope  = $this->plugin->policy()->scope( $actor, $entity );
		$where  = 't.deleted_at IS NULL AND t.archived_at IS NULL';
		$args   = array();
		if ( null !== $scope ) {
			$where .= ' AND (' . $scope[0] . ')';
			$args   = $scope[1];
		}
		/**
		 * More of a doc's columns the tree reads (Cliezoo Pro's knowledge base
		 * reads whether each is published, and where).
		 *
		 * @param array $columns Column names on the docs table.
		 */
		$more = array_values( array_filter( array_map( 'strval', (array) apply_filters( 'cliezoo_docs_tree_columns', array() ) ), static fn( string $one ): bool => 1 === preg_match( '/^[a-z_]{1,40}$/', $one ) && isset( $entity->fields[ $one ] ) ) );
		$also = $more ? ', t.' . implode( ', t.', $more ) : '';
		$sql  = "SELECT t.id, t.uid, t.number, t.title, t.description, t.icon, t.parent_id, t.position, t.is_sop{$also}, t.tags, t.updated_at FROM {$entity->table()} t WHERE {$where} ORDER BY t.position IS NULL, t.position, t.title LIMIT " . self::TREE;
		$rows = (array) $wpdb->get_results( $args ? $wpdb->prepare( $sql, $args ) : $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared when it has values; the fragments come from the policy.
		// The pages inside an archived doc are put away with it. Shown at the
		// top instead, a drag would move them out of it for good.
		$away = $this->archived_pages( $entity->table() );
		if ( $away ) {
			$rows = array_values( array_filter( $rows, static fn( array $row ): bool => ! isset( $away[ (int) $row['id'] ] ) ) );
		}
		$uids = array();
		foreach ( $rows as $row ) {
			$uids[ (int) $row['id'] ] = (string) $row['uid'];
		}
		return array_map(
			/**
			 * One doc in the tree, with what an add-on reads with it.
			 *
			 * @param array $item The doc as the tree shows it.
			 * @param array $row  Its columns, the add-on's included.
			 */
			static fn( array $row ): array => (array) apply_filters(
				'cliezoo_docs_tree_item',
				array(
					'uid'         => (string) $row['uid'],
					'number'      => $row['number'],
					'title'       => (string) $row['title'],
					'description' => mb_substr( trim( wp_strip_all_tags( (string) ( $row['description'] ?? '' ) ) ), 0, 160 ),
					'icon'        => $row['icon'],
					'parent'      => isset( $uids[ (int) $row['parent_id'] ] ) ? $uids[ (int) $row['parent_id'] ] : null,
					'parent_id'   => (int) $row['parent_id'],
					'position'    => null === $row['position'] ? null : (int) $row['position'],
					'is_sop'      => (bool) $row['is_sop'],
					'tags'        => self::tags( $row['tags'] ?? '' ),
					'updated_at'  => Serializer::iso( (string) $row['updated_at'] ),
				),
				$row
			),
			$rows
		);
	}

	/**
	 * Every doc inside an archived one, however deep, by id.
	 *
	 * @param string $table The docs table.
	 * @return array<int, true>
	 */
	private function archived_pages( string $table ): array {
		global $wpdb;
		$parents = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$table} WHERE archived_at IS NOT NULL AND deleted_at IS NULL LIMIT " . self::TREE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name from the entity definition; no values.
		$away    = array();
		$found   = 0;
		for ( $depth = 0; $parents && $depth < 20 && $found < self::TREE; $depth++ ) {
			$in       = implode( ',', $parents );
			$children = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$table} WHERE parent_id IN ({$in}) AND deleted_at IS NULL" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Ids cast to int.
			$parents  = array();
			foreach ( $children as $id ) {
				if ( ! isset( $away[ $id ] ) ) {
					$away[ $id ] = true;
					$parents[]   = $id;
					++$found;
				}
			}
		}
		return $away;
	}

	/**
	 * Puts a doc somewhere else in the tree: inside another, or at the top,
	 * at a place among its new neighbours.
	 *
	 * @param Actor       $actor    Who is moving it.
	 * @param string      $uid      The doc.
	 * @param string|null $into     Where it goes (null: the top).
	 * @param int         $position Its place there.
	 * @return array<string, mixed>
	 * @throws ActionError When it would go inside itself.
	 */
	public function move( Actor $actor, string $uid, ?string $into, int $position ): array {
		$service   = $this->plugin->service( 'docs' );
		$row       = $service->load( $actor, $uid, Policy::UPDATE );
		$parent_id = null;
		if ( null !== $into && '' !== $into ) {
			$up        = $service->load( $actor, $into, Policy::UPDATE );
			$parent_id = (int) $up['id'];
			$this->check_parent( (int) $row['id'], $parent_id );
		}
		if ( (int) ( $row['parent_id'] ?? 0 ) !== (int) $parent_id ) {
			$row = $service->update_row( $actor, $row, array( 'parent' => null === $parent_id ? null : $into ) );
		}
		// Its place among the pages the mover can see; the order of the
		// ones they cannot is theirs to keep.
		global $wpdb;
		$entity = $service->entity();
		$scope  = $this->plugin->policy()->scope( $actor, $entity );
		$where  = null === $parent_id ? 't.parent_id IS NULL' : 't.parent_id = %d';
		$args   = null === $parent_id ? array() : array( $parent_id );
		$where .= ' AND t.deleted_at IS NULL AND t.id <> %d';
		$args[] = (int) $row['id'];
		if ( null !== $scope ) {
			$where .= ' AND (' . $scope[0] . ')';
			$args   = array_merge( $args, $scope[1] );
		}
		$siblings = array_map(
			'intval',
			(array) $wpdb->get_col( $wpdb->prepare( "SELECT t.id FROM {$entity->table()} t WHERE {$where} ORDER BY t.position IS NULL, t.position, t.title LIMIT " . self::TREE, $args ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Fragments come from code and the policy; values are placeholders.
		);
		array_splice( $siblings, max( 0, min( count( $siblings ), $position ) ), 0, array( (int) $row['id'] ) );
		foreach ( $siblings as $i => $id ) {
			$this->quietly( $id, array( 'position' => $i ) );
		}
		return $service->get( $actor, $uid );
	}

	/**
	 * A copy of a doc — its blocks, its pictures (copied, so the copy does
	 * not lose them when the original goes), its sharing — and not its
	 * place in the knowledge base, which is a decision made again.
	 *
	 * @param Actor  $actor Who is copying.
	 * @param string $uid   The doc.
	 * @param string $title What to call the copy.
	 * @return array<string, mixed>
	 * @throws ActionError When the copy would add a page to a doc the actor cannot change.
	 */
	public function duplicate( Actor $actor, string $uid, string $title ): array {
		$service = $this->plugin->service( 'docs' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );
		// The copy lands where the original sits, so a page inside another
		// doc adds a page to that doc — the thing before_save() asks about
		// on every move. The re-parenting below is a raw write that walks
		// past it, so it is asked here instead, before anything is made.
		if ( ! empty( $row['parent_id'] ) && ! $actor->is_system() ) {
			$parent = $service->repository()->find( (int) $row['parent_id'] );
			if ( ! $parent || ! $this->plugin->policy()->can( $actor, Policy::UPDATE, $service->entity(), $parent ) ) {
				throw ActionError::forbidden();
			}
		}
		$this->copying = true;
		try {
			$made = $service->create_row(
				$actor,
				array(
					'title'       => mb_substr(
						'' !== trim( $title ) ? trim( $title ) : sprintf(
							/* translators: %s: the doc's title. */
							__( '%s (copy)', 'cliezoo' ),
							(string) $row['title']
						),
						0,
						200
					),
					'description' => (string) ( $row['description'] ?? '' ),
					'icon'        => $row['icon'],
					'content'     => json_decode( (string) $row['content'], true ),
					'is_sop'      => (bool) $row['is_sop'],
					'tags'        => json_decode( (string) ( $row['tags'] ?? '' ), true ),
					'access'      => (string) ( $row['access'] ?? 'inherit' ),
					'access_role' => (string) ( $row['access_role'] ?? 'viewer' ),
				)
			);
		} finally {
			$this->copying = false;
		}
		foreach ( array( 'parent_id', 'client_id', 'project_id' ) as $column ) {
			if ( ! empty( $row[ $column ] ) ) {
				$service->repository()->update( (int) $made['id'], array( $column => (int) $row[ $column ] ) );
			}
		}
		$this->copy_media( $actor, $row, $made );
		return $service->get( $actor, (string) $made['uid'] );
	}

	/**
	 * Copies the files one doc shows onto another, and points the copy's
	 * blocks at them.
	 *
	 * @param Actor                $actor Who is copying.
	 * @param array<string, mixed> $from  The original doc.
	 * @param array<string, mixed> $to    The copy.
	 * @return void
	 */
	private function copy_media( Actor $actor, array $from, array $to ): void {
		$clean = DocContent::clean( $from['content'] ?? null );
		if ( ! $clean['files'] ) {
			return;
		}
		$repo    = $this->plugin->service( 'files' )->repository();
		$uploads = $this->plugin->get( Uploads::class );
		$map     = array();
		foreach ( $clean['files'] as $uid ) {
			$file = $repo->find_by_uid( $uid );
			if ( ! $file || 'docs' !== (string) ( $file['object_type'] ?? '' ) || (int) $file['object_id'] !== (int) $from['id'] || 'ready' !== $file['status'] ) {
				continue;
			}
			$copy = $uploads->copy( $actor, $file, array() );
			$repo->update(
				(int) $copy['id'],
				array(
					'object_type' => 'docs',
					'object_id'   => (int) $to['id'],
					'access'      => 'internal',
				)
			);
			$map[ $uid ] = (string) $copy['uid'];
		}
		if ( $map ) {
			$json = strtr( (string) wp_json_encode( $clean['content'] ), array_map( static fn( string $one ): string => $one, $map ) );
			$this->plugin->service( 'docs' )->repository()->update( (int) $to['id'], array( 'content' => $json ) );
		}
	}

	/**
	 * Built-in templates, starting with the SOP ClientManager ships with.
	 *
	 * @return array<string, array{name: string, description: string, content: array<string, mixed>, sop: bool}>
	 */
	public static function builtin(): array {
		$h    = static fn( int $level, string $text ): array => array(
			'type'    => 'heading',
			'attrs'   => array( 'level' => $level ),
			'content' => array(
				array(
					'type' => 'text',
					'text' => $text,
				),
			),
		);
		$p    = static fn( string $text ): array => array(
			'type'    => 'paragraph',
			'content' => '' === $text ? array() : array(
				array(
					'type' => 'text',
					'text' => $text,
				),
			),
		);
		$list = static fn( string $type, array $items ): array => array(
			'type'    => $type,
			'content' => array_map(
				static fn( string $item ): array => array(
					'type'    => 'taskList' === $type ? 'taskItem' : 'listItem',
					'attrs'   => 'taskList' === $type ? array( 'checked' => false ) : array(),
					'content' => array(
						array(
							'type'    => 'paragraph',
							'content' => array(
								array(
									'type' => 'text',
									'text' => $item,
								),
							),
						),
					),
				),
				$items
			),
		);
		$doc  = static fn( array $blocks ): array => array(
			'type'    => 'doc',
			'content' => $blocks,
		);
		return array(
			'sop'        => array(
				'name'        => __( 'Standard operating procedure', 'cliezoo' ),
				'description' => __( 'Objective, scope, who does what, the steps, and what is kept.', 'cliezoo' ),
				'sop'         => true,
				'content'     => $doc(
					array(
						$h( 2, __( 'Objective', 'cliezoo' ) ),
						$p( __( 'What this procedure achieves, in one or two sentences.', 'cliezoo' ) ),
						$h( 2, __( 'Scope', 'cliezoo' ) ),
						$p( __( 'When it applies, and when it does not.', 'cliezoo' ) ),
						$h( 2, __( 'Responsibilities', 'cliezoo' ) ),
						$list( 'bulletList', array( __( 'Who does it', 'cliezoo' ), __( 'Who checks it', 'cliezoo' ) ) ),
						$h( 2, __( 'Procedure', 'cliezoo' ) ),
						$list( 'orderedList', array( __( 'First step', 'cliezoo' ), __( 'Second step', 'cliezoo' ), __( 'Third step', 'cliezoo' ) ) ),
						$h( 2, __( 'Records', 'cliezoo' ) ),
						$p( __( 'What is kept afterwards, and where.', 'cliezoo' ) ),
					)
				),
			),
			'meeting'    => array(
				'name'        => __( 'Meeting notes', 'cliezoo' ),
				'description' => __( 'Who was there, what was decided, and who does what next.', 'cliezoo' ),
				'sop'         => false,
				'content'     => $doc(
					array(
						$h( 2, __( 'Attendees', 'cliezoo' ) ),
						$p( '' ),
						$h( 2, __( 'Notes', 'cliezoo' ) ),
						$p( '' ),
						$h( 2, __( 'Decisions', 'cliezoo' ) ),
						$list( 'bulletList', array( '' ) ),
						$h( 2, __( 'Next steps', 'cliezoo' ) ),
						$list( 'taskList', array( '' ) ),
					)
				),
			),
			'brief'      => array(
				'name'        => __( 'Project brief', 'cliezoo' ),
				'description' => __( 'Goals, audience, what is delivered and by when.', 'cliezoo' ),
				'sop'         => false,
				'content'     => $doc(
					array(
						$h( 2, __( 'Background', 'cliezoo' ) ),
						$p( '' ),
						$h( 2, __( 'Goals', 'cliezoo' ) ),
						$list( 'bulletList', array( '' ) ),
						$h( 2, __( 'Audience', 'cliezoo' ) ),
						$p( '' ),
						$h( 2, __( 'Deliverables', 'cliezoo' ) ),
						$list( 'taskList', array( '' ) ),
						$h( 2, __( 'Timeline', 'cliezoo' ) ),
						$p( '' ),
					)
				),
			),
			'onboarding' => array(
				'name'        => __( 'Client onboarding', 'cliezoo' ),
				'description' => __( 'The checklist for a new client\'s first weeks.', 'cliezoo' ),
				'sop'         => true,
				'content'     => $doc(
					array(
						$h( 2, __( 'Before the kick-off', 'cliezoo' ) ),
						$list( 'taskList', array( __( 'Contract signed', 'cliezoo' ), __( 'Deposit paid', 'cliezoo' ), __( 'Portal invitation sent', 'cliezoo' ) ) ),
						$h( 2, __( 'Kick-off', 'cliezoo' ) ),
						$list( 'taskList', array( __( 'Goals agreed', 'cliezoo' ), __( 'Contacts and approvers named', 'cliezoo' ) ) ),
						$h( 2, __( 'First two weeks', 'cliezoo' ) ),
						$list( 'taskList', array( __( 'First delivery date set', 'cliezoo' ), __( 'Check-in booked', 'cliezoo' ) ) ),
					)
				),
			),
			'article'    => array(
				'name'        => __( 'Help article', 'cliezoo' ),
				'description' => __( 'A how-to for the knowledge base.', 'cliezoo' ),
				'sop'         => false,
				'content'     => $doc(
					array(
						$p( __( 'What this article helps with.', 'cliezoo' ) ),
						$h( 2, __( 'Steps', 'cliezoo' ) ),
						$list( 'orderedList', array( '' ) ),
						$h( 2, __( 'If something goes wrong', 'cliezoo' ) ),
						$p( '' ),
					)
				),
			),
		);
	}

	/**
	 * Every template a new doc can start from: the built-in ones, then the
	 * team's own.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function templates(): array {
		$out = array();
		foreach ( self::builtin() as $key => $one ) {
			$out[] = array(
				'id'          => 'builtin:' . $key,
				'name'        => $one['name'],
				'description' => $one['description'],
				'builtin'     => true,
			);
		}
		foreach ( $this->plugin->service( 'templates' )->repository()->where( array( 'type' => 'doc' ), 'name', 200 ) as $row ) {
			$out[] = array(
				'id'          => (string) $row['uid'],
				'name'        => (string) $row['name'],
				'description' => (string) ( $row['description'] ?? '' ),
				'builtin'     => false,
			);
		}
		return $out;
	}

	/**
	 * A new doc from a template.
	 *
	 * @param Actor                $actor Who is making it.
	 * @param string               $id    Template ("builtin:key" or a uid).
	 * @param array<string, mixed> $in    title?, parent?, client?, project?.
	 * @return array<string, mixed>
	 * @throws ActionError When the template is not there.
	 */
	public function from_template( Actor $actor, string $id, array $in ): array {
		$sop = false;
		if ( str_starts_with( $id, 'builtin:' ) ) {
			$builtin = self::builtin()[ substr( $id, 8 ) ] ?? null;
			if ( ! $builtin ) {
				throw ActionError::not_found();
			}
			$name    = $builtin['name'];
			$content = $builtin['content'];
			$sop     = $builtin['sop'];
		} else {
			$row = $this->plugin->service( 'templates' )->repository()->find_by_uid( $id );
			if ( ! $row || 'doc' !== $row['type'] || ! empty( $row['deleted_at'] ) ) {
				throw ActionError::not_found();
			}
			$name    = (string) $row['name'];
			$saved   = json_decode( (string) $row['content'], true );
			$content = is_array( $saved ) ? ( $saved['content'] ?? null ) : null;
			$sop     = is_array( $saved ) && ! empty( $saved['sop'] );
		}
		$this->copying = true;
		try {
			return $this->plugin->service( 'docs' )->create(
				$actor,
				array_filter(
					array(
						'title'   => '' !== trim( (string) ( $in['title'] ?? '' ) ) ? trim( (string) $in['title'] ) : $name,
						'content' => $content,
						'is_sop'  => $sop,
						'parent'  => $in['parent'] ?? null,
						'client'  => $in['client'] ?? null,
						'project' => $in['project'] ?? null,
					),
					static fn( $value ): bool => null !== $value && '' !== $value
				)
			);
		} finally {
			$this->copying = false;
		}
	}

	/**
	 * Keeps a doc as a template the team can start from.
	 *
	 * @param Actor  $actor Who is keeping it.
	 * @param string $uid   The doc.
	 * @param string $name  What to call the template.
	 * @return array{id: string, name: string}
	 */
	public function save_as_template( Actor $actor, string $uid, string $name ): array {
		$row  = $this->plugin->service( 'docs' )->load( $actor, $uid );
		$name = trim( wp_strip_all_tags( $name ) );
		$made = $this->plugin->service( 'templates' )->repository()->insert(
			array(
				'type'        => 'doc',
				'name'        => mb_substr( '' !== $name ? $name : (string) $row['title'], 0, 190 ),
				'description' => (string) ( $row['description'] ?? '' ),
				'content'     => (string) wp_json_encode(
					array(
						'content' => self::without_media( DocContent::clean( $row['content'] ?? null )['content'] ),
						'sop'     => (bool) $row['is_sop'],
					)
				),
			),
			$actor->member_id
		);
		return array(
			'id'   => (string) $made['uid'],
			'name' => (string) $made['name'],
		);
	}

	/**
	 * Takes a suggested edit and makes it.
	 *
	 * A suggestion is a comment that carries the words it is about and the
	 * words it proposes instead. Accepting it is an ordinary edit to the
	 * doc — the same save, the same history, the same activity line — and
	 * the comment is resolved, so the rail shows what was settled and by
	 * whom rather than losing it.
	 *
	 * The words are looked for rather than the position trusted: a doc
	 * that moved on since the suggestion was made says so instead of
	 * quietly rewriting some other sentence.
	 *
	 * @param Actor  $actor   Who is accepting.
	 * @param string $uid     The doc.
	 * @param string $comment The suggestion's comment.
	 * @return array<string, mixed> The doc, as it now reads.
	 * @throws ActionError When the comment is not a suggestion on this doc, or its words have changed.
	 */
	public function accept_suggestion( Actor $actor, string $uid, string $comment ): array {
		$service = $this->plugin->service( 'docs' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );
		$said    = $this->plugin->service( 'comments' )->repository()->find_by_uid( $comment );
		if ( ! $said || 'docs' !== (string) $said['object_type'] || (int) $said['object_id'] !== (int) $row['id'] ) {
			throw ActionError::not_found();
		}
		$anchor = $said['anchor'] ?? null;
		if ( is_string( $anchor ) && '' !== $anchor ) {
			$anchor = json_decode( $anchor, true );
		}
		$anchor = is_array( $anchor ) ? $anchor : array();
		if ( 'suggestion' !== (string) ( $anchor['kind'] ?? '' ) ) {
			throw ActionError::validation( __( 'That comment does not suggest an edit.', 'cliezoo' ) );
		}
		if ( ! empty( $said['resolved'] ) ) {
			throw ActionError::conflict( __( 'That suggestion has been settled already.', 'cliezoo' ) );
		}
		$was = (string) ( $anchor['was'] ?? '' );
		$now = (string) ( $anchor['now'] ?? '' );
		if ( '' === $was ) {
			throw ActionError::validation( __( 'That suggestion does not say which words it is about.', 'cliezoo' ) );
		}
		$content = $row['content'] ?? null;
		if ( is_string( $content ) && '' !== $content ) {
			$content = json_decode( $content, true );
		}
		$content = is_array( $content ) ? $content : array();
		$done    = false;
		$block   = (string) ( $anchor['block'] ?? '' );
		$after   = self::swap( $content, $block, $was, $now, $done );
		if ( ! $done && '' !== $block ) {
			// The block it named is gone, but the words may not be: a
			// sentence that moved to another paragraph is still the
			// sentence somebody meant.
			$after = self::swap( $content, '', $was, $now, $done );
		}
		if ( ! $done ) {
			throw ActionError::conflict( __( 'The words this suggestion was about are no longer in the doc.', 'cliezoo' ) );
		}
		$service->update_row( $actor, $row, array( 'content' => $after ) );
		$this->plugin->service( 'comments' )->repository()->update(
			(int) $said['id'],
			array(
				'resolved'    => 1,
				'resolved_by' => $actor->member_id,
				'resolved_at' => current_time( 'mysql', true ),
			)
		);
		return $service->get( $actor, $uid );
	}

	/**
	 * Puts the suggested words in place of the ones they replace.
	 *
	 * Walks the blocks looking for the one the suggestion named, and
	 * inside it for the text that carries those words. A block that is
	 * gone is not an error on its own — the same words elsewhere in the
	 * doc are still the words somebody meant — so the search widens to
	 * the whole doc before it gives up.
	 *
	 * @param array<string, mixed> $node  The node (the doc, to begin with).
	 * @param string               $block The block the suggestion named.
	 * @param string               $was   The words it is about.
	 * @param string               $now   The words it proposes.
	 * @param bool                 $done  Set once the swap has been made.
	 * @param bool                 $here  Whether this subtree is the named block.
	 * @return array<string, mixed>
	 */
	private static function swap( array $node, string $block, string $was, string $now, bool &$done, bool $here = false ): array {
		if ( $done ) {
			return $node;
		}
		$mine = $here || ( '' !== $block && (string) ( $node['attrs']['id'] ?? '' ) === $block );
		if ( 'text' === (string) ( $node['type'] ?? '' ) ) {
			$text = (string) ( $node['text'] ?? '' );
			$at   = strpos( $text, $was );
			if ( false !== $at && ( $mine || '' === $block ) ) {
				$node['text'] = substr_replace( $text, $now, $at, strlen( $was ) );
				$done         = true;
			}
			return $node;
		}
		foreach ( (array) ( $node['content'] ?? array() ) as $i => $child ) {
			if ( ! is_array( $child ) ) {
				continue;
			}
			$node['content'][ $i ] = self::swap( $child, $block, $was, $now, $done, $mine );
			if ( $done ) {
				break;
			}
		}
		return $node;
	}
}
