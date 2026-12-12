<?php
/**
 * Conversations: talking to clients and to each other, in one place.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Conversations;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\Field;
use Cliezoo\Core\Data\ListQuery;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A message in a conversation is a comment on the conversation.
 *
 * That is the whole design. The platform already has comments with
 * internal notes, replies, editing and an edited-at stamp, attached to any
 * record — so a thread is a record people comment on, and the composer
 * that writes a task comment writes a message without knowing the
 * difference. The alternative, a second messages table, would mean two of
 * everything: two composers, two mention pipelines, two sets of rules
 * about what a client may read, and one of them quietly behind the other.
 *
 * What a thread adds on top is what a thread is for: knowing whether it is
 * open, who is in it, what has been read, and being able to pin a message
 * or move one to where it belonged in the first place.
 */
final class ConversationsModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'conversations';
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
				'conversations',
				array(
					'title'         => Field::text( 200 )->required()->searchable()->sortable()->label( __( 'Subject', 'cliezoo' ) ),
					'description'   => Field::longtext()->searchable(),
					'client_id'     => Field::ref( 'clients' )->filterable()->label( __( 'Client', 'cliezoo' ) ),
					'project_id'    => Field::ref( 'projects' )->filterable()->label( __( 'Project', 'cliezoo' ) ),
					'owner_id'      => Field::user()->filterable()->label( __( 'Looking after it', 'cliezoo' ) ),
					'status'        => Field::enum( array( 'open', 'closed' ) )->default( 'open' )->filterable()->sortable()->label( __( 'Status', 'cliezoo' ) ),
					'priority'      => Field::enum( array( 'urgent', 'high', 'normal', 'low' ) )->default( 'normal' )->filterable()->sortable()->label( __( 'Priority', 'cliezoo' ) ),
					'tags'          => Field::json(),
					'icon'          => Field::text( 40 ),
					'color'         => Field::color(),
					// A direct message between two people, or a group chat,
					// is a conversation with no client and a kind that keeps
					// it between the people in it.
					'kind'          => Field::enum( array( 'thread', 'direct' ) )->default( 'thread' )->readonly()->filterable(),
					'closed_at'     => Field::datetime()->readonly()->filterable(),
					'closed_by'     => Field::user()->readonly(),
					// Kept on the row rather than counted on every list: the
					// inbox sorts hundreds of threads by when they last
					// moved, and counting messages to do that is the query
					// that makes an inbox slow. These count what a client
					// may read; internal notes move `last_activity` only,
					// which a client is never shown.
					'messages'      => Field::int()->default( 0 )->readonly()->sortable()->label( __( 'Messages', 'cliezoo' ) ),
					'last_message'  => Field::datetime()->readonly()->sortable()->label( __( 'Last message', 'cliezoo' ) ),
					'last_by'       => Field::user()->readonly()->label( __( 'Last from', 'cliezoo' ) ),
					'last_activity' => Field::datetime()->readonly()->sortable(),
				)
			) )->with(
				array(
					'series'        => 'CNV',
					'permission'    => 'conversations',
					'owner_field'   => 'owner_id',
					'client_field'  => 'client_id',
					'project_field' => 'project_id',
					'shareable'     => true,
					'searchable'    => true,
					'custom_fields' => true,
					'title_field'   => 'title',
					'default_sort'  => '-last_activity',
					'path'          => 'conversations/{uid}',
					'icon'          => 'message-square',
					'indexes'       => array(
						'client'  => array( 'client_id', 'deleted_at' ),
						'project' => array( 'project_id', 'deleted_at' ),
						'recent'  => array( 'kind', 'last_activity' ),
					),
					'fulltext'      => array( 'search' => array( 'title', 'description' ) ),
					'label'         => __( 'Conversation', 'cliezoo' ),
					'plural_label'  => __( 'Conversations', 'cliezoo' ),
					'create_toggle' => 'create_conversations',
				)
			),
			// A person's place in a thread. Not a permission — who may read
			// a thread is its sharing — but what the thread is to them:
			// where they had read up to, whether they are in it, and
			// whether they have put it away.
			( new Entity(
				'conversation_people',
				array(
					'conversation_id' => Field::ref( 'conversations' )->required()->filterable(),
					'member_id'       => Field::user()->required()->filterable()->label( __( 'Person', 'cliezoo' ) ),
					'read_at'         => Field::datetime(),
					// Taking part: having written in it, or having been put
					// in it. Only people who take part are told about it.
					'joined'          => Field::bool(),
					'muted'           => Field::bool(),
					'archived'        => Field::bool(),
					'snoozed_until'   => Field::datetime(),
				)
			) )->with(
				array(
					'permission'   => 'conversations',
					'parent'       => array( 'conversations', 'conversation_id' ),
					'soft_delete'  => false,
					'public'       => false,
					'activity'     => false,
					'default_sort' => 'id',
					'unique'       => array( 'person' => array( 'conversation_id', 'member_id' ) ),
					'indexes'      => array(
						'member' => array( 'member_id', 'joined' ),
					),
					'label'        => __( 'Person in a conversation', 'cliezoo' ),
					'plural_label' => __( 'People in conversations', 'cliezoo' ),
				)
			),
			// A reaction is a person, a comment and a character. The table
			// names what it is about, rather than assuming a message,
			// because the composer that writes messages writes task
			// comments too and people react to both.
			( new Entity(
				'reactions',
				array(
					'object_type' => Field::text( 40 )->required()->filterable(),
					'object_id'   => Field::int()->required()->filterable(),
					'member_id'   => Field::user()->required()->filterable(),
					'emoji'       => Field::text( 32 )->required(),
				)
			) )->with(
				array(
					'permission'      => 'conversations',
					'object_attached' => true,
					'soft_delete'     => false,
					'public'          => false,
					'activity'        => false,
					'default_sort'    => 'id',
					'unique'          => array( 'one' => array( 'object_type', 'object_id', 'member_id', 'emoji' ) ),
					'indexes'         => array(
						'object' => array( 'object_type', 'object_id' ),
					),
					'label'           => __( 'Reaction', 'cliezoo' ),
					'plural_label'    => __( 'Reactions', 'cliezoo' ),
				)
			),
		);
	}

	/**
	 * Registers the services, the rules and the actions.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( Conversations::class, static fn(): Conversations => new Conversations( $plugin ) );
		$plugin->container()->set( Messages::class, static fn(): Messages => new Messages( $plugin ) );
		$plugin->container()->set( SavedReplies::class, static fn(): SavedReplies => new SavedReplies( $plugin ) );

		// What a message needs that a comment did not: somewhere to wait
		// until it is meant to be sent, and a way to be held at the top.
		// Declared from here so that turning conversations off takes them
		// with it. Both are written by their own routes only — a generic
		// edit that could set `send_at` could hide anybody's comment.
		add_filter(
			'cliezoo_entity_fields',
			static function ( array $fields, Entity $entity ): array {
				if ( 'comments' !== $entity->name ) {
					return $fields;
				}
				if ( ! isset( $fields['send_at'] ) ) {
					$fields['send_at'] = Field::datetime()->readonly()->filterable();
				}
				if ( ! isset( $fields['pinned'] ) ) {
					$fields['pinned'] = Field::bool()->readonly()->filterable();
				}
				return $fields;
			},
			10,
			2
		);

		// Being in a thread, and reacting, are changed by their own routes
		// only; the generic record routes would walk round both.
		add_filter(
			'cliezoo_entity_verbs',
			static fn( array $verbs, Entity $entity ): array =>
				in_array( $entity->name, array( 'conversation_people', 'reactions' ), true ) ? array() : $verbs,
			10,
			2
		);

		// A direct message is between its people. Sharing already keeps a
		// private thread from the rest of the team, except from the people
		// whose role reaches everything — and a private conversation an
		// administrator can read is not a private conversation. This is
		// narrower than any role, including the owner's.
		add_filter(
			'cliezoo_policy_scope_extra',
			static function ( $extra, Actor $actor, Entity $entity ) use ( $plugin ) {
				if ( 'conversations' !== $entity->name ) {
					return $extra;
				}
				$mine = $plugin->get( Conversations::class )->direct_scope( $actor );
				if ( ! is_array( $extra ) || empty( $extra[0] ) ) {
					return $mine;
				}
				return array( '(' . $extra[0] . ') AND (' . $mine[0] . ')', array_merge( (array) $extra[1], $mine[1] ) );
			},
			10,
			3
		);

		// A thread's files are the thread's. Put on a private thread, a
		// group chat or a thread the client is not in, a file would
		// otherwise follow its project's sharing into the Files area and
		// be read by people who cannot read the message it came with.
		add_filter(
			'cliezoo_policy_scope_extra',
			static function ( $extra, Actor $actor, Entity $entity ) use ( $plugin ) {
				if ( 'files' !== $entity->name ) {
					return $extra;
				}
				$mine = $plugin->get( Conversations::class )->files_scope( $actor );
				if ( null === $mine ) {
					return $extra;
				}
				if ( ! is_array( $extra ) || empty( $extra[0] ) ) {
					return $mine;
				}
				return array( '(' . $extra[0] . ') AND (' . $mine[0] . ')', array_merge( (array) $extra[1], $mine[1] ) );
			},
			10,
			3
		);
		// And it starts out for the team only: a file attached and then
		// discarded, or sent in an internal note, stays with the team.
		// Sending it in a message is what shares it (Comments::share).
		add_action(
			'cliezoo_file_uploaded',
			static function ( array $file ) use ( $plugin ): void {
				if ( 'conversations' === (string) ( $file['object_type'] ?? '' ) ) {
					$plugin->service( 'files' )->repository()->update( (int) $file['id'], array( 'access' => 'internal' ) );
				}
			}
		);

		// Where a thread's file sits and who it is shared with follow the
		// thread, never an edit of the file: set to "clients" by hand, a file
		// from an internal note would be in front of the client, and moved
		// onto another record it would leave the thread's protection.
		add_filter(
			'cliezoo_files_before_update',
			static function ( array $data, array $row ): array {
				unset( $data['object_type'], $data['object_id'] );
				if ( 'conversations' === (string) ( $row['object_type'] ?? '' ) ) {
					unset( $data['access'], $data['access_role'], $data['client_id'], $data['project_id'] );
				}
				return $data;
			},
			10,
			2
		);

		// A message waiting to be sent is its author's alone — to read, to
		// change and to delete — until it goes.
		add_filter(
			'cliezoo_policy_can',
			static function ( bool $decision, Actor $actor, string $action, Entity $entity, ?array $row ): bool {
				if ( ! $decision || 'comments' !== $entity->name || null === $row || empty( $row['send_at'] ) ) {
					return $decision;
				}
				return (int) $row['created_by'] === $actor->member_id;
			},
			10,
			5
		);

		// A direct message stays out of the activity feed, which people
		// outside it read — administrators included.
		add_filter(
			'cliezoo_activity_skip',
			static fn( bool $skip, Entity $entity, array $row ): bool =>
				$skip || $plugin->get( Conversations::class )->is_private_history( $entity, $row ),
			10,
			3
		);

		// A client never learns in what order the team has been writing
		// notes: sorting by last activity is sorting by the notes.
		add_action(
			'cliezoo_conversations_list_query',
			static function ( ListQuery $query, Actor $actor ): void {
				// Any level of a multi-level sort ("status,-last_activity").
				if ( $actor->is_client() ) {
					$query->sort = (string) preg_replace( '/(^|,)\s*(-?)last_activity\s*(?=,|$)/', '$1$2last_message', $query->sort );
				}
			},
			10,
			2
		);

		// A file sent in a message goes to whoever can read the thread; the
		// thread's own rule (files_scope) keeps it from anybody else.
		add_filter(
			'cliezoo_comment_file_access',
			static fn( string $access, Entity $entity ): string => 'conversations' === $entity->name ? 'clients' : $access,
			10,
			2
		);

		// A client may start a thread with the people working for them.
		add_filter(
			'cliezoo_client_may',
			static fn( bool $allowed, string $action, Entity $entity ): bool =>
				$allowed || ( 'conversations' === $entity->name && Policy::CREATE === $action ),
			10,
			3
		);

		add_filter(
			'cliezoo_conversations_before_create',
			static fn( array $data, Actor $actor ): array =>
				$plugin->get( Conversations::class )->fill( $data, $actor ),
			10,
			2
		);
		add_action(
			'cliezoo_conversations_created',
			static function ( array $row, Actor $actor ) use ( $plugin ): void {
				$plugin->get( Conversations::class )->after_create( $row, $actor );
			},
			10,
			2
		);
		add_filter(
			'cliezoo_conversations_before_update',
			static fn( array $data, array $row, Actor $actor ): array =>
				$plugin->get( Conversations::class )->before_update( $data, $row, $actor ),
			10,
			3
		);
		add_filter(
			'cliezoo_present_conversations',
			static fn( array $out, Entity $entity, array $rows, Actor $actor ): array =>
				$plugin->get( Conversations::class )->present( $out, $rows, $actor ),
			10,
			4
		);

		// What a thread is to the comments written in it.
		add_filter(
			'cliezoo_comments_allowed',
			static fn( bool $allowed, Entity $entity, array $row, Actor $actor ): bool =>
				$allowed && ( 'conversations' !== $entity->name || $plugin->get( Conversations::class )->may_write( $row, $actor ) ),
			10,
			4
		);
		add_action(
			'cliezoo_comment_added',
			static function ( array $comment, Entity $entity, array $row, Actor $actor ) use ( $plugin ): void {
				if ( 'conversations' === $entity->name ) {
					$plugin->get( Messages::class )->after_message( $comment, $row, $actor );
				}
			},
			5,
			4
		);
		add_filter(
			'cliezoo_comment_audience',
			static fn( array $members, Entity $entity, array $row ): array =>
				'conversations' === $entity->name ? $plugin->get( Conversations::class )->audience( $members, $row ) : $members,
			10,
			3
		);
		add_filter(
			'cliezoo_comment_path',
			static fn( string $path, Entity $entity, array $row, array $comment ): string =>
				'conversations' === $entity->name ? 'conversations/' . (string) $row['uid'] . '?message=' . (string) $comment['uid'] : $path,
			10,
			4
		);
		add_filter(
			'cliezoo_present_comments',
			static fn( array $out, Entity $entity, array $rows, Actor $actor ): array =>
				$plugin->get( Messages::class )->present( $out, $rows, $actor ),
			20,
			4
		);
		foreach ( array( 'trashed', 'restored' ) as $event ) {
			add_action(
				'cliezoo_comments_' . $event,
				static function ( array $comment ) use ( $plugin ): void {
					if ( 'conversations' === (string) $comment['object_type'] ) {
						$plugin->get( Messages::class )->recount( (int) $comment['object_id'] );
					}
				}
			);
		}
		// A message's reactions go with it.
		add_action(
			'cliezoo_comments_purging',
			static function ( array $comment ) use ( $plugin ): void {
				$plugin->service( 'reactions' )->repository()->delete_where(
					array(
						'object_type' => 'comments',
						'object_id'   => (int) $comment['id'],
					)
				);
			}
		);
		add_action(
			'cliezoo_conversations_purging',
			static function ( array $row ) use ( $plugin ): void {
				$plugin->service( 'conversation_people' )->repository()->delete_where( array( 'conversation_id' => (int) $row['id'] ) );
			}
		);

		// A message held for later is nobody's message until its time
		// comes, so the pass that sends it runs on the minute.
		add_action(
			'cliezoo_every_minute',
			static function () use ( $plugin ): void {
				$plugin->get( Messages::class )->release_scheduled();
			}
		);

		// What an agent may do: read threads. Writing in one is a message
		// to a client, which is never an agent's to send; the one thing it
		// may write is an internal note (`conversations.note`).
		add_filter(
			'cliezoo_entity_action_meta',
			static function ( array $extra, Entity $entity, string $verb ): array {
				if ( 'conversations' === $entity->name && in_array( $verb, array( 'list', 'get' ), true ) ) {
					$extra['mcp'] = 'read';
					// A thread is people talking, clients among them. The
					// recent-messages read said so already; these did not.
					$extra['untrusted'] = true;
				}
				return $extra;
			},
			10,
			3
		);

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				ConversationActions::register( $registry, $plugin );
			}
		);
	}
}
