<?php
/**
 * Docs: notes, SOPs, briefs and the client-facing knowledge base.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Docs;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\Field;
use Cliezoo\Core\Data\ListQuery;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One tool for internal notes, SOPs and the knowledge base (cliezoo.md
 * §6.26). Kitchen's docs and ClientManager's SOPs were two halves of the
 * same thing; here a doc is a doc, and "an SOP" or "an article in the
 * knowledge base" is something a doc is marked as rather than a second
 * kind of record with a second editor.
 *
 * Who can open a doc is its sharing, like any record. Publishing it to the
 * knowledge base is a separate decision — for every client, some, or one —
 * because "the team can read this" and "our clients can read this" are
 * different questions, and a doc shared with a client's project should not
 * turn up in every other client's help pages.
 */
final class DocsModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'docs';
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies(): array {
		return array( 'clients' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function switchable(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function entities(): array {
		return array(
			( new Entity(
				'docs',
				array(
					'title'         => Field::text( 200 )->required()->searchable()->sortable()->label( __( 'Title', 'cliezoo' ) ),
					'description'   => Field::longtext()->searchable()->label( __( 'Description', 'cliezoo' ) ),
					'icon'          => Field::text( 40 ),
					'cover_file_id' => Field::ref( 'files' )->label( __( 'Cover', 'cliezoo' ) ),
					// The blocks, as the editor writes them — rebuilt from an
					// allowlist on every save (DocContent).
					'content'       => Field::json()->label( __( 'Content', 'cliezoo' ) ),
					// What the blocks say, for search and previews.
					'body_text'     => Field::longtext()->hidden(),
					'parent_id'     => Field::ref( 'docs' )->filterable()->label( __( 'Inside', 'cliezoo' ) ),
					'position'      => Field::int()->sortable(),
					'client_id'     => Field::ref( 'clients' )->filterable()->label( __( 'Client', 'cliezoo' ) ),
					'project_id'    => Field::ref( 'projects' )->filterable()->label( __( 'Project', 'cliezoo' ) ),
					'owner_id'      => Field::user()->filterable()->label( __( 'Owner', 'cliezoo' ) ),
					'is_sop'        => Field::bool()->filterable()->label( __( 'Standard procedure', 'cliezoo' ) ),
					'tags'          => Field::json(),
					// Who has been told the doc mentions them.
					'mentioned'     => Field::json()->hidden(),
				)
			) )->with(
				array(
					'series'        => 'DOC',
					'permission'    => 'docs',
					'owner_field'   => 'owner_id',
					'client_field'  => 'client_id',
					'project_field' => 'project_id',
					'shareable'     => true,
					'searchable'    => true,
					'custom_fields' => true,
					'title_field'   => 'title',
					'default_sort'  => 'title',
					'path'          => 'docs/{uid}',
					'icon'          => 'file-text',
					'indexes'       => array(
						'tree'   => array( 'parent_id', 'position' ),
						'client' => array( 'client_id', 'deleted_at' ),
					),
					'fulltext'      => array( 'search' => array( 'title', 'description', 'body_text' ) ),
					'label'         => __( 'Doc', 'cliezoo' ),
					'plural_label'  => __( 'Docs', 'cliezoo' ),
					'create_toggle' => 'create_docs',
				)
			),
		);
	}

	/**
	 * Registers the service, the rules and the actions.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( Docs::class, static fn(): Docs => new Docs( $plugin ) );
		$docs = static fn(): Docs => $plugin->get( Docs::class );

		// A doc's AI context is what it says, not only its title.
		add_filter(
			'cliezoo_ai_record_context',
			static function ( string $extra, Entity $entity, array $row ): string {
				if ( 'docs' !== $entity->name || empty( $row['body_text'] ) ) {
					return $extra;
				}
				return trim( $extra . "\n\n" . __( 'Text of the doc:', 'cliezoo' ) . "\n" . (string) $row['body_text'] );
			},
			10,
			3
		);

		// What a doc keeps about itself — who was told, its place — is not
		// an edit, and must not make a writer's next save look like somebody
		// else's.
		add_filter(
			'cliezoo_etag_ignore',
			static fn( array $ignore, string $entity ): array =>
				'docs' === $entity ? array_merge( $ignore, array( 'mentioned', 'position' ) ) : $ignore,
			10,
			2
		);

		// A doc can belong to a task — the brief for it, the notes from it —
		// while tasks exist to belong to.
		add_filter(
			'cliezoo_entity_fields',
			static function ( array $fields, Entity $entity ) use ( $plugin ): array {
				if ( 'docs' === $entity->name && ! isset( $fields['task_id'] ) && $plugin->module_active( 'boards' ) ) {
					$fields['task_id'] = Field::ref( 'tasks' )->filterable()->label( __( 'Task', 'cliezoo' ) );
				}
				return $fields;
			},
			10,
			2
		);

		// What a client may read: a doc shared with their company (and what
		// an add-on adds to that, such as Cliezoo Pro's knowledge base).
		add_filter(
			'cliezoo_client_scope',
			static fn( $scope, Actor $actor, Entity $entity ) =>
				'docs' === $entity->name ? $docs()->client_scope( $actor ) : $scope,
			10,
			3
		);

		add_filter(
			'cliezoo_docs_before_create',
			static fn( array $data, Actor $actor ): array => $docs()->before_save( $data, null, $actor ),
			10,
			2
		);
		add_filter(
			'cliezoo_docs_before_update',
			static fn( array $data, array $row, Actor $actor ): array => $docs()->before_save( $data, $row, $actor ),
			10,
			3
		);
		add_action(
			'cliezoo_docs_created',
			static function ( array $row, Actor $actor ) use ( $docs ): void {
				$docs()->tell_mentioned( $row, $actor );
			},
			10,
			2
		);
		add_action(
			'cliezoo_docs_updated',
			static function ( array $row, array $before, array $changes, Actor $actor ) use ( $docs ): void {
				if ( isset( $changes['content'] ) ) {
					$docs()->tell_mentioned( $row, $actor );
				}
			},
			10,
			4
		);
		// A doc in the trash keeps its pages where they are, so restoring it
		// brings its structure back; they show at the top of the tree
		// meanwhile. Only when it is gone for good do they move up a level.
		add_action(
			'cliezoo_docs_purging',
			static function ( array $row ) use ( $docs ): void {
				$docs()->lift_pages( $row );
			}
		);

		// A picture put in a doc is part of the doc: it is shown to whoever
		// can read the doc, through an address signed for them, and it is
		// not something to turn up in anybody's Files area.
		add_action(
			'cliezoo_file_uploaded',
			static function ( array $file ) use ( $plugin ): void {
				if ( 'docs' === (string) ( $file['object_type'] ?? '' ) ) {
					$plugin->service( 'files' )->repository()->update( (int) $file['id'], array( 'access' => 'internal' ) );
				}
			}
		);

		// Comments on a doc are the team talking about it. A client may read
		// the doc — a knowledge base article, a brief shared with them — but
		// not the conversation about how to write it.
		add_filter(
			'cliezoo_comments_allowed',
			static fn( bool $allowed, Entity $entity, array $row, Actor $actor ): bool =>
				$allowed && ( 'docs' !== $entity->name || $actor->is_staff() ),
			10,
			4
		);
		add_action(
			'cliezoo_comments_list_query',
			static function ( ListQuery $query, Actor $actor ): void {
				if ( $actor->is_client() ) {
					$query->where( "t.object_type <> 'docs'" );
				}
			},
			10,
			2
		);
		add_filter(
			'cliezoo_comments_team_only',
			static fn( bool $only, Entity $entity ): bool => $only || 'docs' === $entity->name,
			10,
			2
		);
		add_filter(
			'cliezoo_comment_file_access',
			static fn( string $access, Entity $entity ): string => 'docs' === $entity->name ? 'internal' : $access,
			10,
			2
		);

		// A client reads a published article, not the team's bookkeeping
		// around it: which other client it was written for, the project,
		// the task, the doc it sits in — unless they could open those too.
		add_filter(
			'cliezoo_present_docs',
			static fn( array $out, Entity $entity, array $rows, Actor $actor ): array =>
				$actor->is_client() ? $docs()->present_for_client( $out, $rows, $actor ) : $out,
			10,
			4
		);

		add_filter(
			'cliezoo_policy_can',
			static fn( bool $can, Actor $actor, string $action, Entity $entity, $row ): bool =>
				$can && ! ( 'comments' === $entity->name && $actor->is_client() && is_array( $row ) && 'docs' === ( $row['object_type'] ?? '' ) ),
			10,
			5
		);

		// Comments on a doc, and the people they name.
		add_filter(
			'cliezoo_comment_events',
			static fn( array $events, Entity $entity ): array =>
				'docs' === $entity->name
					? array(
						'comment' => 'doc.comment',
						'reply'   => '',
						'mention' => 'doc.mention',
					)
					: $events,
			10,
			2
		);

		// What an agent may do: read docs.
		add_filter(
			'cliezoo_entity_action_meta',
			static function ( array $extra, Entity $entity, string $verb ): array {
				if ( 'docs' === $entity->name && in_array( $verb, array( 'list', 'get' ), true ) ) {
					$extra['mcp'] = 'read';
				}
				return $extra;
			},
			10,
			3
		);

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				DocActions::register( $registry, $plugin );
			}
		);
	}
}
