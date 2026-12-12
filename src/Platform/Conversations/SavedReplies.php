<?php
/**
 * Saved replies: the answers a team gives often enough to keep.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Conversations;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Data\Html;
use Cliezoo\Core\Data\Repository;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * A saved reply is a template of type "reply", so it is exported, backed
 * up and listed with the other templates rather than kept somewhere of its
 * own. It is written through here rather than the template routes because
 * the rule is different: a template is workspace configuration and needs
 * "manage templates", while a saved reply is something anybody who answers
 * clients keeps — theirs to change, and the template managers' to tidy.
 */
final class SavedReplies {

	/**
	 * Saved replies listed at once. A panel with more than this is a
	 * search box, which it has.
	 */
	private const LIST = 100;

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
	 * The templates table.
	 *
	 * @return Repository
	 */
	private function repository(): Repository {
		return $this->plugin->service( 'templates' )->repository();
	}

	/**
	 * The team's saved replies, by name.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $q     Search.
	 * @return array<int, array<string, mixed>>
	 */
	public function all( Actor $actor, string $q ): array {
		global $wpdb;
		$table = $this->plugin->entities()->get( 'templates' )->table();
		$like  = '%' . $wpdb->esc_like( $q ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table from code.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE type = 'reply' AND deleted_at IS NULL AND (%s = '' OR name LIKE %s OR content LIKE %s) ORDER BY name LIMIT %d", $q, $like, $like, self::LIST ), ARRAY_A );
		return array_map( fn( array $row ): array => $this->present( $actor, $row ), $rows );
	}

	/**
	 * Keeps a reply, or changes one.
	 *
	 * @param Actor  $actor Who is saving it.
	 * @param string $uid   The reply to change ('' for a new one).
	 * @param string $name  What it is called.
	 * @param string $body  What it says.
	 * @return array<string, mixed>
	 * @throws ActionError When it is somebody else's.
	 */
	public function save( Actor $actor, string $uid, string $name, string $body ): array {
		$name = trim( wp_strip_all_tags( $name ) );
		$body = Html::clean( $body );
		if ( '' === $name || '' === trim( wp_strip_all_tags( $body ) ) ) {
			throw ActionError::validation( __( 'A saved reply needs a name and something to say.', 'cliezoo' ) );
		}
		$values = array(
			'name'    => mb_substr( $name, 0, 190 ),
			'content' => (string) wp_json_encode( array( 'body' => $body ) ),
		);
		if ( '' === $uid ) {
			$row = $this->repository()->insert( $values + array( 'type' => 'reply' ), $actor->member_id );
			return $this->present( $actor, $row );
		}
		$row = $this->mine( $actor, $uid );
		$this->repository()->update( (int) $row['id'], $values );
		return $this->present( $actor, (array) $this->repository()->find( (int) $row['id'] ) );
	}

	/**
	 * Throws a reply away.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   The reply.
	 * @return array{deleted: bool}
	 */
	public function remove( Actor $actor, string $uid ): array {
		$row = $this->mine( $actor, $uid );
		$this->repository()->update( (int) $row['id'], array( 'deleted_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		return array( 'deleted' => true );
	}

	/**
	 * A reply this person may change: their own, or any for the people who
	 * look after the workspace's templates.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   The reply.
	 * @return array<string, mixed>
	 * @throws ActionError When it is not there or not theirs.
	 */
	private function mine( Actor $actor, string $uid ): array {
		$row = $this->repository()->find_by_uid( $uid );
		if ( ! $row || 'reply' !== $row['type'] || ! empty( $row['deleted_at'] ) ) {
			throw ActionError::not_found();
		}
		if ( ! $this->may_change( $actor, $row ) ) {
			throw ActionError::forbidden();
		}
		return $row;
	}

	/**
	 * Whether this person may change a reply.
	 *
	 * @param Actor                $actor Who is asking.
	 * @param array<string, mixed> $row   The reply.
	 * @return bool
	 */
	private function may_change( Actor $actor, array $row ): bool {
		return (int) $row['created_by'] === $actor->member_id || $actor->is_admin() || $actor->allows( 'templates_manage' );
	}

	/**
	 * A reply as the composer uses it.
	 *
	 * @param Actor                $actor Who is reading.
	 * @param array<string, mixed> $row   The reply.
	 * @return array<string, mixed>
	 */
	private function present( Actor $actor, array $row ): array {
		$content = is_string( $row['content'] ) ? json_decode( $row['content'], true ) : $row['content'];
		return array(
			'uid'      => (string) $row['uid'],
			'name'     => (string) $row['name'],
			'body'     => is_array( $content ) ? (string) ( $content['body'] ?? '' ) : '',
			'editable' => $this->may_change( $actor, $row ),
		);
	}
}
