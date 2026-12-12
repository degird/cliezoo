<?php
/**
 * People named in a task's description hear about it.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Boards;

use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Notifications\Notifier;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Records\Comments;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An @mention in a task's description (C-0327) is a mention like one in a
 * comment: the person named is told, once, and only if they may see the
 * task. Named again in a later edit, they are not told twice; somebody
 * newly named is.
 */
final class TaskMentions {

	/**
	 * Hooks.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public static function hooks( Plugin $plugin ): void {
		add_action(
			'cliezoo_record_created',
			static function ( Entity $entity, array $row, Actor $actor ) use ( $plugin ): void {
				if ( 'tasks' === $entity->name ) {
					self::tell( $plugin, $entity, $row, '', $actor );
				}
			},
			20,
			3
		);
		add_action(
			'cliezoo_record_updated',
			static function ( Entity $entity, array $row, array $before, array $changes, Actor $actor ) use ( $plugin ): void {
				if ( 'tasks' === $entity->name && array_key_exists( 'description', $changes ) ) {
					self::tell( $plugin, $entity, $row, (string) ( $before['description'] ?? '' ), $actor );
				}
			},
			20,
			5
		);
	}

	/**
	 * Tells whoever the description names now and did not before.
	 *
	 * @param Plugin               $plugin The plugin.
	 * @param Entity               $entity Tasks.
	 * @param array<string, mixed> $row    The task as it is.
	 * @param string               $was    The description before.
	 * @param Actor                $actor  Who wrote it.
	 * @return void
	 */
	private static function tell( Plugin $plugin, Entity $entity, array $row, string $was, Actor $actor ): void {
		$comments = $plugin->get( Comments::class );
		$now      = $comments->mentioned( (string) ( $row['description'] ?? '' ) );
		if ( ! $now ) {
			return;
		}
		$new   = array_values( array_map( 'intval', array_diff( $now, $comments->mentioned( $was ), array( $actor->member_id ) ) ) );
		$named = $comments->who_may_see( $new, $entity, $row, false );
		if ( ! $named ) {
			return;
		}
		$who = $plugin->get( Notifier::class )->member_name( $actor->member_id );
		do_action(
			'cliezoo_notify',
			'task.mention',
			$named,
			array(
				/* translators: 1: a person, 2: a task's title. */
				'title'  => sprintf( __( '%1$s mentioned you in "%2$s"', 'cliezoo' ), $who, (string) ( $row['title'] ?? '' ) ),
				'entity' => $entity,
				'row'    => $row,
				'actor'  => $actor->member_id,
			)
		);
	}
}
