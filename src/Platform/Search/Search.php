<?php
/**
 * Search index and queries.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Search;

use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\CustomFields\CustomFields;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Indexes searchable entities and answers global search with operators.
 * Candidates come from the index in one query, then each record type is
 * verified with one Policy-scoped query, so results never leak.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 */
final class Search {

	private const OPERATORS = array( 'type', 'status', 'client', 'message', 'from', 'before', 'after' );

	/**
	 * Messages read into one thread's index row. The newest are kept: a
	 * thread of thousands is found by what it is about now, and one read of
	 * a bounded list keeps a busy inbox's writes quick.
	 */
	private const MESSAGES = 200;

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
	 * Index table.
	 *
	 * @return string
	 */
	private function table(): string {
		return $this->plugin->entities()->get( 'search_index' )->table();
	}

	/**
	 * Adds or refreshes a record in the index.
	 *
	 * @param Entity               $entity Entity.
	 * @param array<string, mixed> $row    Row.
	 * @return void
	 */
	public function index( Entity $entity, array $row ): void {
		global $wpdb;
		if ( ! $entity->searchable ) {
			return;
		}
		if ( $entity->soft_delete && ! empty( $row['deleted_at'] ) ) {
			$this->remove( $entity->name, (int) $row['id'] );
			return;
		}
		$body     = array();
		$keywords = array();
		foreach ( $entity->fields as $column => $field ) {
			if ( ! $field->searchable || $column === $entity->title_field || empty( $row[ $column ] ) ) {
				continue;
			}
			if ( in_array( $field->type, array( 'email', 'phone', 'url' ), true ) ) {
				$keywords[] = (string) $row[ $column ];
			} else {
				$body[] = wp_strip_all_tags( (string) $row[ $column ] );
			}
		}
		if ( '' !== $entity->series && ! empty( $row['number'] ) ) {
			$keywords[] = (string) $row['number'];
		}
		$staff   = array();
		$authors = array();
		if ( ! empty( $row['created_by'] ) ) {
			$authors[] = (int) $row['created_by'];
		}
		// A doc's words live in its blocks; `body_text` is the plain text
		// the doc keeps of them, so a doc is found by what it says.
		if ( $entity->has_column( 'body_text' ) && ! empty( $row['body_text'] ) ) {
			$body[] = (string) $row['body_text'];
		}
		$this->custom_text( $entity, $row, $body, $staff );
		if ( 'conversations' === $entity->name ) {
			$this->message_text( (int) $row['id'], $body, $staff, $authors );
		}
		/**
		 * Extra searchable text for a record (custom fields, line items…).
		 *
		 * @param string[] $body   Text chunks.
		 * @param Entity   $entity Entity.
		 * @param array    $row    Row.
		 */
		$body  = (array) apply_filters( 'cliezoo_search_text', $body, $entity, $row );
		$title = $entity->has_column( $entity->title_field ) ? wp_strip_all_tags( (string) $row[ $entity->title_field ] ) : '';
		$now   = gmdate( 'Y-m-d H:i:s' );
		$wpdb->replace(
			$this->table(),
			array(
				'object_type' => $entity->name,
				'object_id'   => (int) $row['id'],
				'client_id'   => 'clients' === $entity->name ? (int) $row['id'] : ( '' !== $entity->client_field ? ( $row[ $entity->client_field ] ?? null ) : null ),
				'project_id'  => 'projects' === $entity->name ? (int) $row['id'] : ( '' !== $entity->project_field ? ( $row[ $entity->project_field ] ?? null ) : null ),
				'title'       => mb_substr( $title, 0, 255 ),
				'body'        => mb_substr( implode( "\n", $body ), 0, 60000 ),
				'staff_body'  => $staff ? mb_substr( implode( "\n", $staff ), 0, 60000 ) : null,
				'authors'     => $authors ? mb_substr( '|' . implode( '|', array_unique( $authors ) ) . '|', 0, 255 ) : null,
				'keywords'    => mb_substr( implode( ' ', $keywords ), 0, 255 ),
				'status'      => isset( $row['status'] ) ? mb_substr( (string) $row['status'], 0, 40 ) : null,
				'archived'    => ! empty( $row['archived_at'] ) ? 1 : 0,
				'created_at'  => $now,
				// When the record changed, which before: and after: ask
				// about; the time of indexing made both meaningless after a
				// reindex (G-0375).
				'updated_at'  => ! empty( $row['updated_at'] ) ? (string) $row['updated_at'] : $now,
			)
		);
	}

	/**
	 * Custom-field values as searchable text. A value clients may see goes
	 * with the record's words; one kept from clients goes to the staff-only
	 * text, so a client can never find a record by a value hidden from them.
	 *
	 * @param Entity               $entity Entity.
	 * @param array<string, mixed> $row    Row.
	 * @param string[]             $body   Everyone's text (added to).
	 * @param string[]             $staff  Staff-only text (added to).
	 * @return void
	 */
	private function custom_text( Entity $entity, array $row, array &$body, array &$staff ): void {
		if ( ! $entity->custom_fields || ! $this->plugin->container()->has( CustomFields::class ) ) {
			return;
		}
		$fields      = $this->plugin->get( CustomFields::class );
		$definitions = $fields->definitions( $entity->name );
		if ( ! $definitions ) {
			return;
		}
		$values = $fields->values_for( $entity, array( (int) $row['id'] ) )[ (int) $row['id'] ] ?? array();
		foreach ( $values as $key => $value ) {
			$text = self::flatten( $value );
			if ( '' === $text || ! isset( $definitions[ $key ] ) ) {
				continue;
			}
			if ( ! empty( $definitions[ $key ]['visible_to_clients'] ) ) {
				$body[] = $text;
			} else {
				$staff[] = $text;
			}
		}
	}

	/**
	 * A presented custom value as plain words (lists joined, people by name).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function flatten( $value ): string {
		if ( is_array( $value ) ) {
			if ( isset( $value['label'] ) && is_scalar( $value['label'] ) ) {
				return (string) $value['label'];
			}
			return trim( implode( ' ', array_filter( array_map( static fn( $one ): string => self::flatten( $one ), $value ) ) ) );
		}
		if ( is_bool( $value ) || null === $value ) {
			return '';
		}
		return is_scalar( $value ) ? wp_strip_all_tags( (string) $value ) : '';
	}

	/**
	 * A thread's messages as searchable text. What clients may read goes
	 * with the thread's words; an internal note goes to the staff-only
	 * text. A held message is not sent yet, so it is not found yet. The
	 * authors of what clients may read are listed for `from:`.
	 *
	 * @param int      $conversation_id Thread id.
	 * @param string[] $body            Everyone's text (added to).
	 * @param string[] $staff           Staff-only text (added to).
	 * @param int[]    $authors         Authors (added to).
	 * @return void
	 */
	private function message_text( int $conversation_id, array &$body, array &$staff, array &$authors ): void {
		global $wpdb;
		if ( ! $this->plugin->entities()->has( 'comments' ) ) {
			return;
		}
		$table = $this->plugin->entities()->get( 'comments' )->table();
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT body, internal, created_by FROM %i WHERE object_type = 'conversations' AND object_id = %d AND deleted_at IS NULL AND send_at IS NULL ORDER BY created_at DESC, id DESC LIMIT %d", $table, $conversation_id, self::MESSAGES ), ARRAY_A );
		foreach ( $rows as $message ) {
			$text = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( str_replace( '<', ' <', (string) $message['body'] ) ) ) );
			if ( ! empty( $message['internal'] ) ) {
				$staff[] = $text;
				continue;
			}
			$body[] = $text;
			if ( ! empty( $message['created_by'] ) ) {
				$authors[] = (int) $message['created_by'];
			}
		}
	}

	/**
	 * Refreshes the thread a message belongs to, so its words are found.
	 *
	 * @param array<string, mixed> $comment Comment row.
	 * @return void
	 */
	public function index_message( array $comment ): void {
		if ( 'conversations' !== (string) ( $comment['object_type'] ?? '' ) || empty( $comment['object_id'] ) || ! $this->plugin->entities()->has( 'conversations' ) ) {
			return;
		}
		$thread = $this->plugin->service( 'conversations' )->repository()->find( (int) $comment['object_id'] );
		if ( $thread ) {
			$this->index( $this->plugin->entities()->get( 'conversations' ), $thread );
		}
	}

	/**
	 * Removes a record from the index.
	 *
	 * @param string $type Entity name.
	 * @param int    $id   Row id.
	 * @return void
	 */
	public function remove( string $type, int $id ): void {
		global $wpdb;
		$wpdb->delete(
			$this->table(),
			array(
				'object_type' => $type,
				'object_id'   => $id,
			)
		);
	}

	/**
	 * Re-indexes one entity in batches of 200 (queues the next batch).
	 *
	 * @param string $name  Entity name ('' = start with every searchable entity).
	 * @param int    $after Last id done.
	 * @return void
	 */
	public function reindex_batch( string $name, int $after ): void {
		global $wpdb;
		$jobs = $this->plugin->get( \Cliezoo\Infrastructure\Jobs\Jobs::class );
		if ( '' === $name ) {
			foreach ( $this->plugin->entities()->all() as $entity ) {
				if ( $entity->searchable ) {
					$jobs->queue( 'search_reindex', array( 'entity' => $entity->name ) );
				}
			}
			return;
		}
		$entity = $this->plugin->entities()->get( $name );
		$ids    = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE id > %d ORDER BY id LIMIT 200', $entity->table(), $after ) ) );
		foreach ( $this->plugin->service( $name )->repository()->find_many( $ids ) as $row ) {
			$this->index( $entity, $row );
		}
		if ( 200 === count( $ids ) ) {
			$jobs->queue(
				'search_reindex',
				array(
					'entity' => $name,
					'after'  => (int) end( $ids ),
				)
			);
		}
	}

	/**
	 * Parses operators out of a query.
	 *
	 * @param string $q Query.
	 * @return array{text: string, ops: array<string, string>}
	 */
	public static function parse( string $q ): array {
		$ops = array();
		$q   = (string) preg_replace_callback(
			'/\b(' . implode( '|', self::OPERATORS ) . '):("([^"]*)"|(\S+))/i',
			static function ( array $m ) use ( &$ops ): string {
				$ops[ strtolower( $m[1] ) ] = '' !== ( $m[3] ?? '' ) ? $m[3] : ( $m[4] ?? '' );
				return ' ';
			},
			$q
		);
		return array(
			'text' => trim( (string) preg_replace( '/\s+/', ' ', $q ) ),
			'ops'  => $ops,
		);
	}

	/**
	 * Runs a search for the actor.
	 *
	 * @param Actor  $actor Actor.
	 * @param string $q     Query.
	 * @param string $type  Restrict to an entity.
	 * @param int    $limit Max results.
	 * @return array{data: array<int, array<string, mixed>>, meta: array<string, mixed>}
	 */
	public function search( Actor $actor, string $q, string $type = '', int $limit = 20 ): array {
		global $wpdb;
		$parsed = self::parse( $q );
		$text   = $parsed['text'];
		$ops    = $parsed['ops'];
		// Messages live in conversations: `message:` finds the threads that
		// say it (their index rows carry the text of their messages).
		if ( isset( $ops['message'] ) ) {
			$type = 'conversations';
			$text = trim( $text . ' ' . $ops['message'] );
		}
		if ( isset( $ops['type'] ) ) {
			$type = $this->type_from_alias( $ops['type'] );
		}
		// The studio's days, not UTC's: before:2026-03-01 is before that
		// day's midnight where the studio is (G-0375).
		// The date is read as a day where the studio is; turning it into a
		// UTC moment first made it the day before west of Greenwich.
		$before = isset( $ops['before'] ) ? $this->studio_day( (string) $ops['before'] ) : '';
		$after  = isset( $ops['after'] ) ? $this->studio_day( (string) $ops['after'] ) : '';
		// Whose records: the company a client belongs to, the ones "client:"
		// names, or — null — anybody's.
		$clients = null;
		if ( isset( $ops['client'] ) && $this->plugin->entities()->has( 'clients' ) ) {
			$clients = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE name LIKE %s', $this->plugin->entities()->get( 'clients' )->table(), '%' . $wpdb->esc_like( $ops['client'] ) . '%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
		}
		if ( $actor->is_client() ) {
			$own     = (int) $actor->active_client_id;
			$clients = null === $clients || in_array( $own, $clients, true ) ? array( $own ) : array();
		}
		$authors = isset( $ops['from'] ) ? $this->authors( $actor, $ops['from'] ) : null;
		$only    = array(
			'type'    => $type,
			'status'  => $ops['status'] ?? null,
			'before'  => '' !== $before ? get_gmt_from_date( $before . ' 00:00:00' ) : '',
			'after'   => '' !== $after ? get_gmt_from_date( $after . ' 23:59:59' ) : '',
			'clients' => $clients,
			'authors' => $authors,
		);
		// Staff also match the text kept from clients: internal notes and
		// custom fields clients are not shown. A client never does.
		$staff   = ! $actor->is_client();
		$results = array();
		// Nobody by that name, or no such client: nothing is theirs.
		$nobody = array() === $clients || array() === $authors;
		// SQLite has no FULLTEXT: asking it is a database error on the page.
		$fulltext = ! ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE );
		if ( $fulltext && ! $nobody && mb_strlen( $text ) >= 3 ) {
			$boolean = implode( ' ', array_map( static fn( string $w ): string => '+' . preg_replace( '/[+\-><()~*"@]/', '', $w ) . '*', array_filter( explode( ' ', $text ) ) ) );
			$results = $this->seen_by( $actor, fn( int $page, int $skip ): array => $this->matching( $boolean, $staff, $only, $page, $skip ), $limit );
		}
		// LIKE fallback: short queries, stopwords, rows FULLTEXT has not
		// seen yet, hosts without FULLTEXT, and matches none of which this
		// person may open.
		if ( ! $nobody && ! $results ) {
			$results = $this->seen_by( $actor, fn( int $page, int $skip ): array => $this->holding( $text, $staff, $only, $page, $skip ), $limit );
		}
		if ( '' !== trim( $q ) && ! $actor->is_guest() ) {
			$this->remember( $actor, $q );
		}
		return array(
			'data' => $results,
			'meta' => array(
				'query'     => $text,
				'operators' => $ops,
			),
		);
	}

	/**
	 * A page of the index's rows that match the words, the best first.
	 *
	 * @param string               $words Words, as BOOLEAN MODE reads them.
	 * @param bool                 $staff Whether the text kept from clients counts.
	 * @param array<string, mixed> $only  What the search is narrowed to.
	 * @param int                  $page  How many rows.
	 * @param int                  $skip  How many before them.
	 * @return array<int, array<string, mixed>>
	 */
	private function matching( string $words, bool $staff, array $only, int $page, int $skip ): array {
		global $wpdb;
		$clients = $only['clients'] ?? array( 0 );
		$authors = array_map( static fn( int $id ): string => '%|' . $id . '|%', $only['authors'] ?? array( 0 ) );
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				'SELECT s.object_type, s.object_id FROM %i s'
				. ' WHERE ( MATCH (s.title, s.body, s.keywords) AGAINST (%s IN BOOLEAN MODE) + %d * MATCH (s.staff_body) AGAINST (%s IN BOOLEAN MODE) ) > 0'
				. " AND ( %s = '' OR s.object_type = %s ) AND ( %d = 0 OR s.status = %s ) AND ( %d = 0 OR s.updated_at < %s ) AND ( %d = 0 OR s.updated_at > %s )"
				. ' AND ( %d = 0 OR s.client_id IN (' . implode( ',', array_fill( 0, count( $clients ), '%d' ) ) . ') )'
				. ' AND ( %d = 0 OR ' . implode( ' OR ', array_fill( 0, count( $authors ), 's.authors LIKE %s' ) ) . ' )'
				. ' ORDER BY ( MATCH (s.title, s.body, s.keywords) AGAINST (%s IN BOOLEAN MODE) + %d * MATCH (s.staff_body) AGAINST (%s IN BOOLEAN MODE) ) DESC, s.updated_at DESC LIMIT %d OFFSET %d',
				array_merge(
					array( $this->table(), $words, $staff ? 1 : 0, $words ),
					$this->narrowed( $only ),
					array( null === $only['clients'] ? 0 : 1 ),
					$clients,
					array( null === $only['authors'] ? 0 : 1 ),
					$authors,
					array( $words, $staff ? 1 : 0, $words, $page, $skip )
				)
			),
			ARRAY_A
		);
	}

	/**
	 * A page of the index's rows that hold the text as it was typed, the
	 * newest first; every row when nothing was.
	 *
	 * @param string               $text  The text.
	 * @param bool                 $staff Whether the text kept from clients counts.
	 * @param array<string, mixed> $only  What the search is narrowed to.
	 * @param int                  $page  How many rows.
	 * @param int                  $skip  How many before them.
	 * @return array<int, array<string, mixed>>
	 */
	private function holding( string $text, bool $staff, array $only, int $page, int $skip ): array {
		global $wpdb;
		$clients = $only['clients'] ?? array( 0 );
		$authors = array_map( static fn( int $id ): string => '%|' . $id . '|%', $only['authors'] ?? array( 0 ) );
		$like    = '%' . $wpdb->esc_like( $text ) . '%';
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				'SELECT s.object_type, s.object_id FROM %i s'
				. ' WHERE ( %d = 0 OR s.title LIKE %s OR s.keywords LIKE %s OR s.body LIKE %s OR ( %d = 1 AND s.staff_body LIKE %s ) )'
				. " AND ( %s = '' OR s.object_type = %s ) AND ( %d = 0 OR s.status = %s ) AND ( %d = 0 OR s.updated_at < %s ) AND ( %d = 0 OR s.updated_at > %s )"
				. ' AND ( %d = 0 OR s.client_id IN (' . implode( ',', array_fill( 0, count( $clients ), '%d' ) ) . ') )'
				. ' AND ( %d = 0 OR ' . implode( ' OR ', array_fill( 0, count( $authors ), 's.authors LIKE %s' ) ) . ' )'
				. ' ORDER BY s.updated_at DESC LIMIT %d OFFSET %d',
				array_merge(
					array( $this->table(), '' !== $text ? 1 : 0, $like, $like, $like, $staff ? 1 : 0, $like ),
					$this->narrowed( $only ),
					array( null === $only['clients'] ? 0 : 1 ),
					$clients,
					array( null === $only['authors'] ? 0 : 1 ),
					$authors,
					array( $page, $skip )
				)
			),
			ARRAY_A
		);
	}

	/**
	 * What a search is narrowed to, as its queries take it: each condition's
	 * switch (0 when nobody asked), then its value.
	 *
	 * @param array<string, mixed> $only type, status, before, after.
	 * @return array<int, int|string>
	 */
	private function narrowed( array $only ): array {
		return array(
			(string) $only['type'],
			(string) $only['type'],
			null === $only['status'] ? 0 : 1,
			(string) $only['status'],
			'' === $only['before'] ? 0 : 1,
			'' === $only['before'] ? '9999-12-31 23:59:59' : $only['before'],
			'' === $only['after'] ? 0 : 1,
			'' === $only['after'] ? '1000-01-01 00:00:00' : $only['after'],
		);
	}

	/**
	 * The first results of a query this person may open, read a page of
	 * candidates at a time. Cut at sixty candidates before the check, a
	 * narrow scope got nothing while matches it may open sat further down
	 * (G-0375). Ten pages at most, so a search stays a search.
	 *
	 * @param Actor    $actor Actor.
	 * @param callable $read  Reads a page: how many rows, how many before them.
	 * @param int      $limit How many results.
	 * @return array<int, array<string, mixed>>
	 */
	private function seen_by( Actor $actor, callable $read, int $limit ): array {
		$page    = max( 1, $limit * 3 );
		$results = array();
		for ( $round = 0; $round < 10; $round++ ) {
			$candidates = $read( $page, $round * $page );
			$by_type    = array();
			foreach ( $candidates as $candidate ) {
				$by_type[ (string) $candidate['object_type'] ][] = (int) $candidate['object_id'];
			}
			$visible = array();
			foreach ( $by_type as $name => $ids ) {
				$visible[ $name ] = $this->visible( $actor, $name, $ids );
			}
			foreach ( $candidates as $candidate ) {
				$item = $visible[ (string) $candidate['object_type'] ][ (int) $candidate['object_id'] ] ?? null;
				if ( $item ) {
					$results[] = $item;
				}
				if ( count( $results ) >= $limit ) {
					break;
				}
			}
			if ( count( $results ) >= $limit || count( $candidates ) < $page ) {
				break;
			}
		}
		return $results;
	}

	/**
	 * Visible records of one type among candidate ids, with display data.
	 * Public so that another index over the same records (an add-on's
	 * search by meaning) shows only what this person may see, by the same
	 * rule this one does.
	 *
	 * @param Actor  $actor Actor.
	 * @param string $name  Entity.
	 * @param int[]  $ids   Ids.
	 * @return array<int, array<string, mixed>>
	 */
	public function visible( Actor $actor, string $name, array $ids ): array {
		global $wpdb;
		if ( ! $this->plugin->entities()->has( $name ) ) {
			return array();
		}
		$entity = $this->plugin->entities()->get( $name );
		$ids    = $this->plugin->policy()->visible( $actor, $entity, $ids );
		if ( ! $ids ) {
			return array();
		}
		// What an entity does not have is asked for as its id, and not used.
		$titled   = $entity->has_column( $entity->title_field );
		$numbered = '' !== $entity->series;
		$soft     = $entity->soft_delete;
		$rows     = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
			$wpdb->prepare(
				'SELECT t.id, t.uid, t.%i AS label, t.%i AS number, t.%i AS archived_at FROM %i t WHERE t.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND ( %d = 0 OR t.%i IS NULL )',
				array_merge(
					array( $titled ? $entity->title_field : 'id', $numbered ? 'number' : 'id', $soft ? 'archived_at' : 'id', $entity->table() ),
					$ids,
					array( $soft ? 1 : 0, $soft ? 'deleted_at' : 'id' )
				)
			),
			ARRAY_A
		);
		$out      = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['id'] ] = array(
				'type'       => $name,
				'type_label' => '' !== $entity->label ? $entity->label : $name,
				'icon'       => $entity->icon,
				'uid'        => (string) $row['uid'],
				'label'      => wp_strip_all_tags( (string) $row['label'] ),
				'number'     => $row['number'],
				'archived'   => ! empty( $row['archived_at'] ),
				'path'       => '' !== $entity->path ? str_replace( '{uid}', (string) $row['uid'], $entity->path ) : null,
			);
		}
		return $out;
	}

	/**
	 * Who `from:` names: "me", or people whose name, handle or email holds
	 * the words. Bounded, so a one-letter name cannot build a huge query.
	 *
	 * @param Actor  $actor Actor.
	 * @param string $who   What was typed.
	 * @return int[] Member ids.
	 */
	private function authors( Actor $actor, string $who ): array {
		global $wpdb;
		$who = trim( ltrim( $who, '@' ) );
		if ( '' === $who ) {
			return array();
		}
		if ( 'me' === strtolower( $who ) ) {
			return $actor->member_id ? array( (int) $actor->member_id ) : array();
		}
		// Naming somebody is a question about the people here, and the
		// client portal has no list of them. Answered, it would say whether
		// an address or a name belongs to anybody at this workspace — one
		// guess at a time, from outside. A client can still say "from:me".
		if ( $actor->is_client() ) {
			return array();
		}
		$members = $this->plugin->entities()->get( 'members' )->table();
		$like    = '%' . $wpdb->esc_like( $who ) . '%';
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE name LIKE %s OR handle LIKE %s OR email LIKE %s ORDER BY id LIMIT 20', $members, $like, $like, $like ) ) );
	}

	/**
	 * Maps "type:" aliases (singular, plural, labels) to entity names.
	 *
	 * @param string $alias Alias.
	 * @return string
	 */
	private function type_from_alias( string $alias ): string {
		$alias = strtolower( $alias );
		foreach ( $this->plugin->entities()->all() as $entity ) {
			if ( ! $entity->searchable ) {
				continue;
			}
			$names = array( $entity->name, rtrim( $entity->name, 's' ), strtolower( $entity->label ), strtolower( $entity->plural_label ) );
			if ( in_array( $alias, $names, true ) ) {
				return $entity->name;
			}
		}
		return $alias;
	}

	/**
	 * Stores a recent search (last 10 per user).
	 *
	 * @param Actor  $actor Actor.
	 * @param string $q     Query.
	 * @return void
	 */
	private function remember( Actor $actor, string $q ): void {
		$recent = $this->recent( $actor );
		$recent = array_values( array_diff( $recent, array( $q ) ) );
		array_unshift( $recent, mb_substr( $q, 0, 200 ) );
		update_user_meta( $actor->user_id, '_cliezoo_recent_searches', array_slice( $recent, 0, 10 ) );
	}

	/**
	 * Recent searches.
	 *
	 * @param Actor $actor Actor.
	 * @return string[]
	 */
	public function recent( Actor $actor ): array {
		$recent = get_user_meta( $actor->user_id, '_cliezoo_recent_searches', true );
		return is_array( $recent ) ? array_values( array_map( 'strval', $recent ) ) : array();
	}

	/**
	 * A typed date as the studio's day (Y-m-d), or '' when it is not a date.
	 *
	 * @param string $typed What was typed after before: or after:.
	 * @return string
	 */
	private function studio_day( string $typed ): string {
		try {
			return ( new \DateTimeImmutable( $typed, wp_timezone() ) )->format( 'Y-m-d' );
		} catch ( \Exception $e ) {
			unset( $e );
			return '';
		}
	}
}
