<?php
/**
 * Creates and delivers notifications.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Notifications;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\ListQuery;
use Cliezoo\Core\Data\Serializer;
use Cliezoo\Core\Plugin;
use Cliezoo\Infrastructure\Mail\EmailTemplates;
use Cliezoo\Infrastructure\Mail\Mailer;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Event → recipients → preference matrix → in-app row + email (instant,
 * after quiet hours, or in a digest) + extra channels (Pro).
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
 */
final class Notifier {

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
	 * Notifies members about an event.
	 *
	 * @param string               $event   Event id from the catalogue.
	 * @param int[]                $members Member ids.
	 * @param array<string, mixed> $payload title, body?, entity?, row?, object_type?, object_id?, path?, actor? (member id), channels? (only these: a reminder rule says how it is sent).
	 * @return int Notifications created.
	 */
	public function notify( string $event, array $members, array $payload ): int {
		$definition = $this->plugin->get( EventCatalog::class )->get( $event );
		if ( ! $definition ) {
			return 0;
		}
		/**
		 * An event in the catalogue was raised, whoever hears of it and
		 * however it was raised (through `cliezoo_notify` or here): what
		 * an automation's "when this happens" listens to.
		 *
		 * @param string $event   The event.
		 * @param array  $payload What came with it.
		 */
		do_action( 'cliezoo_event_raised', $event, $payload );
		$actor_id = (int) ( $payload['actor'] ?? 0 );
		$members  = array_values( array_unique( array_filter( array_map( 'intval', $members ), static fn( int $id ): bool => $id > 0 && $id !== $actor_id ) ) );
		if ( ! $members ) {
			return 0;
		}
		$object_type = (string) ( $payload['object_type'] ?? '' );
		$object_id   = (int) ( $payload['object_id'] ?? 0 );
		$path        = (string) ( $payload['path'] ?? '' );
		if ( isset( $payload['entity'], $payload['row'] ) && $payload['entity'] instanceof Entity ) {
			$entity      = $payload['entity'];
			$object_type = $entity->name;
			$object_id   = (int) $payload['row']['id'];
			if ( '' === $path && '' !== $entity->path && ! empty( $payload['row']['uid'] ) ) {
				$path = str_replace( '{uid}', (string) $payload['row']['uid'], $entity->path );
			}
		}
		$rows     = $this->plugin->service( 'members' )->repository()->find_many( $members );
		$prefs    = $this->prefs_many( $members );
		$channels = $this->plugin->get( ChannelRegistry::class );
		$repo     = $this->plugin->service( 'notifications' )->repository();
		$personal = str_ends_with( $event, '.mention' ) || 'task.assigned' === $event || 'reminder' === $event;
		// A key that says "this has been said once already": the due-date
		// notice for one task on one date, say. Checked per person, so
		// somebody added to the task later still hears it.
		$dedupe = isset( $payload['dedupe'] ) ? mb_substr( (string) $payload['dedupe'], 0, 120 ) : '';
		$count  = 0;
		foreach ( $rows as $member ) {
			if ( 'active' !== $member['status'] ) {
				continue;
			}
			if ( '' !== $dedupe && $repo->first(
				array(
					'member_id' => (int) $member['id'],
					'dedupe'    => $dedupe,
				)
			) ) {
				continue;
			}
			if ( 'client' === $member['kind'] && 'team' === $definition['audience'] ) {
				continue;
			}
			if ( '' !== $object_type && ! $personal && $this->unwatched( (int) $member['id'], $object_type, $object_id ) ) {
				continue;
			}
			$enabled = $this->enabled_channels( $event, $definition, $prefs[ (int) $member['id'] ] ?? array() );
			// Narrowed, never widened: a rule sent in-app only does not email,
			// and nobody is reached on a channel they switched off.
			if ( isset( $payload['channels'] ) && is_array( $payload['channels'] ) ) {
				$enabled = array_values( array_intersect( $enabled, $payload['channels'] ) );
			}
			if ( ! $enabled ) {
				continue;
			}
			$inapp  = in_array( 'inapp', $enabled, true );
			$email  = in_array( 'email', $enabled, true ) && ! empty( $member['email'] );
			$pref   = $prefs[ (int) $member['id'] ] ?? array();
			$digest = (string) ( $pref['digest'] ?? 'instant' );
			$quiet  = $email && 'instant' === $digest ? $this->quiet_until( $member, $pref ) : null;
			// Channels on a digest of their own wait for it (D-0325).
			$held = array_values( array_intersect( $enabled, $this->held_channels( $pref ) ) );
			$row  = $repo->insert(
				array(
					'member_id'     => (int) $member['id'],
					'event'         => $event,
					'tab'           => (string) ( $payload['tab'] ?? $definition['tab'] ),
					'title'         => mb_substr( wp_strip_all_tags( (string) $payload['title'] ), 0, 255 ),
					'body'          => isset( $payload['body'] ) ? mb_substr( wp_strip_all_tags( (string) $payload['body'] ), 0, 500 ) : null,
					'object_type'   => '' !== $object_type ? $object_type : null,
					'object_id'     => $object_id ? $object_id : null,
					'path'          => '' !== $path ? $path : null,
					'actor_id'      => $actor_id ? $actor_id : null,
					'read_at'       => $inapp ? null : gmdate( 'Y-m-d H:i:s' ),
					'archived'      => $inapp ? 0 : 1,
					'snoozed_until' => $quiet,
					'emailed'       => $email ? ( 'instant' === $digest ? 'pending' : 'digest' ) : 'no',
					'dedupe'        => '' !== $dedupe ? $dedupe : null,
					'held'          => $held ? implode( ',', $held ) : null,
				)
			);
			/**
			 * A notification was written for somebody (an add-on's live
			 * update says so at once, rather than on the next poll).
			 *
			 * @param array $row    The notification.
			 * @param array $member Who it is for.
			 */
			do_action( 'cliezoo_notification_made', $row, $member );
			foreach ( array_diff( $enabled, $held ) as $channel ) {
				$deliver = $channels->deliverer( $channel );
				if ( $deliver ) {
					call_user_func( $deliver, $row, $member );
				}
			}
			++$count;
		}
		return $count;
	}

	/**
	 * Channels switched on for an event under a member's preferences.
	 *
	 * @param string               $event      Event id.
	 * @param array<string, mixed> $definition Event definition.
	 * @param array<string, mixed> $pref       Preference row (decoded).
	 * @return string[]
	 */
	public function enabled_channels( string $event, array $definition, array $pref ): array {
		$all    = $this->plugin->get( ChannelRegistry::class )->ids();
		$preset = (string) ( $pref['preset'] ?? 'default' );
		switch ( $preset ) {
			case 'everything':
				$channels = array_values( array_intersect( array( 'inapp', 'email' ), $all ) );
				break;
			case 'nothing':
				$channels = array();
				break;
			case 'messages_mentions':
				$channels = str_starts_with( $event, 'message.' ) || str_ends_with( $event, '.mention' ) ? array( 'inapp', 'email' ) : array( 'inapp' );
				break;
			case 'important':
				$channels = ! empty( $definition['important'] ) ? array( 'inapp', 'email' ) : array( 'inapp' );
				break;
			default:
				$channels = (array) $definition['defaults'];
		}
		$matrix = (array) ( $pref['matrix'] ?? array() );
		if ( 'custom' === $preset || isset( $matrix[ $event ] ) ) {
			$custom = (array) ( $matrix[ $event ] ?? array() );
			foreach ( $all as $channel ) {
				if ( array_key_exists( $channel, $custom ) ) {
					$channels = $custom[ $channel ] ? array_unique( array_merge( $channels, array( $channel ) ) ) : array_diff( $channels, array( $channel ) );
				}
			}
		}
		return array_values( array_intersect( $channels, $all ) );
	}

	/**
	 * Decoded preferences for members.
	 *
	 * @param int[] $members Member ids.
	 * @return array<int, array<string, mixed>>
	 */
	private function prefs_many( array $members ): array {
		$out = array();
		foreach ( $this->plugin->service( 'notification_prefs' )->repository()->where( array( 'member_id' => $members ) ) as $row ) {
			$row['matrix']                  = null === $row['matrix'] ? array() : (array) json_decode( (string) $row['matrix'], true );
			$out[ (int) $row['member_id'] ] = $row;
		}
		return $out;
	}

	/**
	 * When an email to a member may go (UTC), or null when it may go now.
	 *
	 * Two things hold an email back: quiet hours (a window at night, and
	 * weekends if the person asked) and working hours (the days and hours
	 * somebody works — cliezoo.md §6.32, "working-hours awareness"). They
	 * are applied in turn until neither moves the time any more, so "quiet
	 * on weekends" and "I work Tuesday to Friday" together release on
	 * Tuesday morning rather than on Monday.
	 *
	 * @param array<string, mixed> $member Member row.
	 * @param array<string, mixed> $pref   Preferences.
	 * @param int|null             $now    Unix time (tests).
	 * @return string|null
	 */
	public function quiet_until( array $member, array $pref, ?int $now = null ): ?string {
		$local = ( new \DateTimeImmutable( '@' . ( $now ?? time() ) ) )->setTimezone( $this->member_timezone( $member ) );
		$moved = false;
		// More rounds than any real week needs; the bound only guards
		// against settings that could never both be met.
		for ( $round = 0; $round < 8; $round++ ) {
			$next = self::quiet_release( $local, $pref ) ?? self::work_release( $local, $pref );
			if ( null === $next ) {
				break;
			}
			$local = $next;
			$moved = true;
		}
		return $moved ? $local->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) : null;
	}

	/**
	 * The end of the quiet hours a local moment falls in, or null.
	 *
	 * @param \DateTimeImmutable   $local Local time.
	 * @param array<string, mixed> $pref  Preferences.
	 * @return \DateTimeImmutable|null
	 */
	private static function quiet_release( \DateTimeImmutable $local, array $pref ): ?\DateTimeImmutable {
		$start = (string) ( $pref['quiet_start'] ?? '' );
		$end   = (string) ( $pref['quiet_end'] ?? '' );
		if ( ! empty( $pref['quiet_weekends'] ) && in_array( (int) $local->format( 'N' ), array( 6, 7 ), true ) ) {
			return $local->modify( 'next monday' )->setTime( '' !== $end ? (int) substr( $end, 0, 2 ) : 8, '' !== $end ? (int) substr( $end, 3, 2 ) : 0 );
		}
		if ( '' === $start || '' === $end ) {
			return null;
		}
		$minutes = (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
		$from    = self::minutes( $start );
		$to      = self::minutes( $end );
		$inside  = $from <= $to ? ( $minutes >= $from && $minutes < $to ) : ( $minutes >= $from || $minutes < $to );
		if ( ! $inside ) {
			return null;
		}
		$release = $local->setTime( intdiv( $to, 60 ), $to % 60 );
		if ( $release <= $local ) {
			$release = $release->modify( '+1 day' );
		}
		return $release;
	}

	/**
	 * The next start of working hours when a local moment is outside them, or null.
	 *
	 * Public and static so reminders can hold an email to somebody outside
	 * the team (who has no preferences of their own) by the workspace's
	 * working hours in that person's time zone.
	 *
	 * @param \DateTimeImmutable   $local Local time.
	 * @param array<string, mixed> $pref  work_start, work_end (HH:MM), work_days (ISO 1–7).
	 * @return \DateTimeImmutable|null
	 */
	public static function work_release( \DateTimeImmutable $local, array $pref ): ?\DateTimeImmutable {
		$start = (string) ( $pref['work_start'] ?? '' );
		$end   = (string) ( $pref['work_end'] ?? '' );
		$days  = self::work_days( $pref );
		if ( '' === $start || '' === $end || ! $days ) {
			return null;
		}
		$from = self::minutes( $start );
		$to   = self::minutes( $end );
		if ( $from >= $to ) {
			// A working day that ends before it starts is a typing slip,
			// and holding every email for it would hold them for ever.
			return null;
		}
		$minutes = (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
		$workday = in_array( (int) $local->format( 'N' ), $days, true );
		if ( $workday && $minutes >= $from && $minutes < $to ) {
			return null;
		}
		// Later today when today's work has not started yet; otherwise the
		// first working day after today.
		$candidate = $local->setTime( intdiv( $from, 60 ), $from % 60 );
		if ( $workday && $minutes < $from ) {
			return $candidate;
		}
		for ( $day = 1; $day <= 7; $day++ ) {
			$next = $candidate->modify( '+' . $day . ' days' );
			if ( in_array( (int) $next->format( 'N' ), $days, true ) ) {
				return $next;
			}
		}
		return null;
	}

	/**
	 * Working days (ISO 1 = Monday … 7 = Sunday) from preferences.
	 *
	 * @param array<string, mixed> $pref Preferences.
	 * @return int[]
	 */
	public static function work_days( array $pref ): array {
		$days = $pref['work_days'] ?? null;
		if ( is_string( $days ) ) {
			$days = json_decode( $days, true );
		}
		if ( ! is_array( $days ) ) {
			return array();
		}
		$days = array_filter( array_map( 'intval', $days ), static fn( int $day ): bool => $day >= 1 && $day <= 7 );
		sort( $days );
		return array_values( array_unique( $days ) );
	}

	/**
	 * "09:30" as minutes after midnight.
	 *
	 * @param string $time HH:MM.
	 * @return int
	 */
	private static function minutes( string $time ): int {
		return (int) substr( $time, 0, 2 ) * 60 + (int) substr( $time, 3, 2 );
	}

	/**
	 * A member's time zone (member setting → workspace → site).
	 *
	 * @param array<string, mixed> $member Member row.
	 * @return \DateTimeZone
	 */
	public function member_timezone( array $member ): \DateTimeZone {
		$zone = (string) ( $member['timezone'] ?? '' );
		if ( '' === $zone ) {
			$zone = (string) $this->plugin->settings()->get( 'workspace', 'timezone', '' );
		}
		try {
			return '' !== $zone ? new \DateTimeZone( $zone ) : wp_timezone();
		} catch ( \Exception $e ) {
			return wp_timezone();
		}
	}

	/**
	 * Sends pending instant emails whose quiet hours are over (runs every minute, 50 at a time).
	 *
	 * @return int Sent.
	 */
	public function release_quiet(): int {
		global $wpdb;
		$table = $this->plugin->entities()->get( 'notifications' )->table();
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table and column names come from Cliezoo's entity registry (code, never input); every value is a placeholder passed to $wpdb->prepare().
		$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE emailed = 'pending' AND (snoozed_until IS NULL OR snoozed_until <= %s) ORDER BY id LIMIT 50", gmdate( 'Y-m-d H:i:s' ) ) );
		$sent = 0;
		foreach ( (array) $ids as $id ) {
			$sent += $this->deliver_email( (int) $id ) ? 1 : 0;
		}
		return $sent;
	}

	/**
	 * Emails one notification.
	 *
	 * @param int $id Notification id.
	 * @return bool
	 */
	public function deliver_email( int $id ): bool {
		$repo = $this->plugin->service( 'notifications' )->repository();
		$row  = $repo->find( $id );
		if ( ! $row || 'pending' !== $row['emailed'] ) {
			return false;
		}
		// Claim first so a parallel run cannot send twice.
		if ( 1 !== $repo->update_where(
			array( 'emailed' => 'sent' ),
			array(
				'id'      => $id,
				'emailed' => 'pending',
			)
		) ) {
			return false;
		}
		$member = $this->plugin->service( 'members' )->repository()->find( (int) $row['member_id'] );
		if ( ! $member || empty( $member['email'] ) ) {
			$repo->update( $id, array( 'emailed' => 'skipped' ) );
			return false;
		}
		// The wording this event has of its own, or the generic one. A
		// studio that wants "a task is waiting for you" to read differently
		// from "a file was approved" can now say so without rewriting the
		// sentence every other event shares.
		$event    = $this->plugin->get( EventCatalog::class )->get( (string) ( $row['event'] ?? '' ) );
		$template = (string) ( $event['template'] ?? '' );
		if ( '' === $template || ! isset( $this->plugin->get( EmailTemplates::class )->defaults()[ $template ] ) ) {
			$template = 'notification';
		}

		return $this->plugin->get( Mailer::class )->send_template(
			$template,
			(string) $member['email'],
			array(
				'recipient_name' => (string) $member['name'],
				'title'          => (string) $row['title'],
				'body'           => (string) $row['body'],
				'url'            => $this->url( (string) $row['path'], 'client' === $member['kind'] ? 'client' : '' ),
				'is_client'      => 'client' === $member['kind'],
			),
			array(
				'member_id'   => (int) $member['id'],
				// Filed under the client, so "every email about one client"
				// has the notices its people were sent (D-0357).
				'client_id'   => $this->client_of( $member, $row ),
				'object_type' => $row['object_type'],
				'object_id'   => $row['object_id'],
				'category'    => 'notification',
				// So a reply can find its way back into the thread.
				'message_id'  => $this->plugin->get( \Cliezoo\Infrastructure\Mail\ReplyByEmail::class )->message_id( (string) $row['uid'] ),
			)
		);
	}

	/**
	 * The client a notice to one of a client's people is about: the record's
	 * own client when it is one of theirs, else the first they belong to.
	 * Nobody's for a member of the team.
	 *
	 * @param array<string, mixed> $member Recipient.
	 * @param array<string, mixed> $row    Notification.
	 * @return int|null
	 */
	private function client_of( array $member, array $row ): ?int {
		if ( 'client' !== $member['kind'] ) {
			return null;
		}
		$clients = array_map( 'intval', $this->plugin->get( \Cliezoo\Platform\Members\Members::class )->client_ids( (int) $member['id'] ) );
		$type    = (string) ( $row['object_type'] ?? '' );
		if ( '' !== $type && ! empty( $row['object_id'] ) && $this->plugin->entities()->has( $type ) ) {
			$record = $this->plugin->service( $type )->repository()->find( (int) $row['object_id'] );
			$own    = (int) ( $record['client_id'] ?? 0 );
			if ( in_array( $own, $clients, true ) ) {
				return $own;
			}
		}
		return $clients ? $clients[0] : null;
	}

	/**
	 * Sends due digests (hourly job).
	 *
	 * @param int|null $now Unix time (tests).
	 * @return int Digests sent.
	 */
	public function send_digests( ?int $now = null ): int {
		global $wpdb;
		$now   = $now ?? time();
		$prefs = $this->plugin->service( 'notification_prefs' )->repository();
		$table = $this->plugin->entities()->get( 'notifications' )->table();
		$sent  = 0;
		foreach ( $prefs->where( array( 'digest' => array( 'hourly', 'daily', 'weekly' ) ) ) as $pref ) {
			$member = $this->plugin->service( 'members' )->repository()->find( (int) $pref['member_id'] );
			if ( ! $member || 'active' !== $member['status'] || empty( $member['email'] ) || ! $this->digest_due( $pref, $member, $now ) ) {
				continue;
			}
			// A digest keeps the person's quiet and working hours, as one
			// email does: an hourly digest went out at three in the morning
			// (D-0326). Left for the first hour they are back.
			$own = $this->prefs_many( array( (int) $member['id'] ) )[ (int) $member['id'] ] ?? array();
			if ( null !== $this->quiet_until( $member, $own, $now ) ) {
				continue;
			}
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table and column names come from Cliezoo's entity registry (code, never input); every value is a placeholder passed to $wpdb->prepare().
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, title, body, path, event FROM {$table} WHERE member_id = %d AND emailed = 'digest' ORDER BY id LIMIT 100", (int) $member['id'] ), ARRAY_A );
			$prefs->update( (int) $pref['id'], array( 'last_digest_at' => gmdate( 'Y-m-d H:i:s', $now ) ) );
			if ( ! $rows ) {
				continue;
			}
			$items = array();
			foreach ( $rows as $row ) {
				$items[] = array(
					'title' => (string) $row['title'],
					'body'  => (string) $row['body'],
					'url'   => $this->url( (string) $row['path'], 'client' === $member['kind'] ? 'client' : '' ),
				);
			}
			$ids = array_map( 'intval', array_column( $rows, 'id' ) );
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET emailed = 'sent' WHERE id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
			/**
			 * What a digest says, before it is sent (an add-on may add a
			 * "summary" line above the list).
			 *
			 * @param array $values The digest's values.
			 * @param array $member Who it is for.
			 */
			$values = (array) apply_filters(
				'cliezoo_digest_values',
				array(
					'recipient_name' => (string) $member['name'],
					'items'          => $items,
					'count'          => count( $items ),
					'is_client'      => 'client' === $member['kind'],
				),
				$member
			);
			$this->plugin->get( Mailer::class )->send_template(
				'notification_digest',
				(string) $member['email'],
				$values,
				array(
					'member_id' => (int) $member['id'],
					'category'  => 'digest',
				)
			);
			++$sent;
		}
		return $sent + $this->send_channel_digests( $now );
	}

	/**
	 * The channels a person put on a digest, that can send one.
	 *
	 * @param array<string, mixed> $pref Preference row.
	 * @return string[]
	 */
	private function held_channels( array $pref ): array {
		$chosen = is_array( $pref['channel_digests'] ?? null ) ? $pref['channel_digests'] : (array) json_decode( (string) ( $pref['channel_digests'] ?? '' ), true );
		$out    = array();
		foreach ( array_keys( $this->plugin->get( ChannelRegistry::class )->digestible() ) as $channel ) {
			if ( in_array( (string) ( $chosen[ $channel ] ?? 'instant' ), array( 'hourly', 'daily', 'weekly' ), true ) ) {
				$out[] = (string) $channel;
			}
		}
		return $out;
	}

	/**
	 * Sends the digests of channels besides email: each channel on its own
	 * schedule, at the person's digest hour, keeping their quiet hours.
	 *
	 * @param int $now Unix time.
	 * @return int Digests sent.
	 */
	private function send_channel_digests( int $now ): int {
		global $wpdb;
		$registry = $this->plugin->get( ChannelRegistry::class );
		if ( ! $registry->digestible() ) {
			return 0;
		}
		$prefs = $this->plugin->service( 'notification_prefs' )->repository();
		$table = $this->plugin->entities()->get( 'notifications' )->table();
		$sent  = 0;
		foreach ( $prefs->where( array() ) as $pref ) {
			$held = $this->held_channels( $pref );
			if ( ! $held ) {
				continue;
			}
			$member = $this->plugin->service( 'members' )->repository()->find( (int) $pref['member_id'] );
			if ( ! $member || 'active' !== $member['status'] ) {
				continue;
			}
			$own = $this->prefs_many( array( (int) $member['id'] ) )[ (int) $member['id'] ] ?? array();
			if ( null !== $this->quiet_until( $member, $own, $now ) ) {
				continue;
			}
			$chosen = (array) json_decode( (string) $pref['channel_digests'], true );
			$last   = (array) json_decode( (string) ( $pref['channel_digest_times'] ?? '' ), true );
			foreach ( $held as $channel ) {
				$schedule = array(
					'digest'         => (string) $chosen[ $channel ],
					'digest_hour'    => $pref['digest_hour'],
					'last_digest_at' => $last[ $channel ] ?? null,
				);
				if ( ! $this->digest_due( $schedule, $member, $now ) ) {
					continue;
				}
				$last[ $channel ] = gmdate( 'Y-m-d H:i:s', $now );
				$like             = '%' . $wpdb->esc_like( $channel ) . '%';
				// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table and column names come from Cliezoo's entity registry (code, never input); every value is a placeholder passed to $wpdb->prepare().
				$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE member_id = %d AND held LIKE %s ORDER BY id LIMIT 100", (int) $member['id'], $like ), ARRAY_A );
				$rows = array_values( array_filter( $rows, static fn( array $row ): bool => in_array( $channel, explode( ',', (string) $row['held'] ), true ) ) );
				if ( ! $rows ) {
					continue;
				}
				foreach ( $rows as $row ) {
					$left = array_diff( explode( ',', (string) $row['held'] ), array( $channel ) );
					$wpdb->update( $table, array( 'held' => $left ? implode( ',', $left ) : null ), array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Marking what the digest took.
				}
				$digester = $registry->digester( $channel );
				if ( $digester ) {
					call_user_func( $digester, $rows, $member );
					++$sent;
				}
			}
			$prefs->update( (int) $pref['id'], array( 'channel_digest_times' => wp_json_encode( $last ) ) );
		}
		return $sent;
	}

	/**
	 * Whether a member's digest is due now.
	 *
	 * @param array<string, mixed> $pref   Preferences.
	 * @param array<string, mixed> $member Member.
	 * @param int                  $now    Unix time.
	 * @return bool
	 */
	private function digest_due( array $pref, array $member, int $now ): bool {
		$last = empty( $pref['last_digest_at'] ) ? 0 : (int) strtotime( $pref['last_digest_at'] . ' UTC' );
		if ( 'hourly' === $pref['digest'] ) {
			return $now - $last >= HOUR_IN_SECONDS - 60;
		}
		// Due once the latest digest time has passed since the last one
		// went. Asked only "is it that hour now?", a digest whose hour fell
		// in quiet or out-of-work hours was skipped every day and never
		// sent (G-0466); now it waits for the first hour they are back.
		$local = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $this->member_timezone( $member ) );
		$hour  = (int) $pref['digest_hour'];
		$slot  = 'weekly' === $pref['digest'] ? $local->modify( 'monday this week' )->setTime( $hour, 0 ) : $local->setTime( $hour, 0 );
		// Never sent before: from its own day's hour on, that day, so a
		// digest chosen in the afternoon does not go at once for a time
		// already past.
		if ( 0 === $last ) {
			return $slot <= $local && $slot->format( 'Y-m-d' ) === $local->format( 'Y-m-d' );
		}
		if ( $slot > $local ) {
			$slot = $slot->modify( 'weekly' === $pref['digest'] ? '-7 days' : '-1 day' );
		}
		return $last < $slot->getTimestamp();
	}

	/**
	 * Absolute app URL for a path.
	 *
	 * @param string $path Path below the app base.
	 * @param string $audience 'client' for a client's link (the portal's domain).
	 * @return string
	 */
	public function url( string $path, string $audience = '' ): string {
		/**
		 * The app base URL (e.g. https://site.com/dash/); for a client, on the
		 * portal's own domain when it has one.
		 *
		 * @param string $url URL.
		 * @param string $audience 'client' for a client's link.
		 */
		$base = (string) apply_filters( 'cliezoo_app_url', home_url( '/dash/' ), $audience );
		return '' === $path ? $base : trailingslashit( $base ) . ltrim( $path, '/' );
	}

	/**
	 * Lists the actor's notifications.
	 *
	 * @param Actor                $actor Actor.
	 * @param array<string, mixed> $in    Input.
	 * @return array<string, mixed>
	 */
	public function list( Actor $actor, array $in ): array {
		$repo          = $this->plugin->service( 'notifications' )->repository();
		$query         = new ListQuery();
		$query->limit  = (int) ( $in['limit'] ?? 30 );
		$query->cursor = (string) ( $in['cursor'] ?? '' );
		$query->sort   = '-created_at';
		$query->where( 't.member_id = %d AND t.archived = %d', array( $actor->member_id, empty( $in['archived'] ) ? 0 : 1 ) );
		$query->where( '(t.snoozed_until IS NULL OR t.snoozed_until <= %s OR t.emailed <> %s)', array( gmdate( 'Y-m-d H:i:s' ), 'no' ) );
		$query->where( '(t.hidden_until IS NULL OR t.hidden_until <= %s)', array( gmdate( 'Y-m-d H:i:s' ) ) );
		$tab = (string) ( $in['tab'] ?? 'all' );
		if ( 'messages' === $tab ) {
			$tab = 'chats';
		}
		// A client's inbox has two tabs, Messages and Updates, over notices
		// filed under seven: a request moving on (tab "requests") showed
		// under All and under neither (F-0314). Messages are what was said
		// to them; everything else is an update.
		if ( $actor->is_client() && in_array( $tab, array( 'chats', 'updates' ), true ) ) {
			$query->where( 'chats' === $tab ? "t.tab IN ('chats','mentions')" : "t.tab NOT IN ('chats','mentions')" );
		} elseif ( 'all' !== $tab ) {
			$query->where( 't.tab = %s', array( $tab ) );
		}
		if ( ! empty( $in['unread'] ) ) {
			$query->where( 't.read_at IS NULL' );
		}
		$result = $repo->list( $query, null );
		$actors = $this->plugin->service( 'members' )->repository()->refs( array_column( $result['rows'], 'actor_id' ) );
		$data   = array();
		foreach ( $result['rows'] as $row ) {
			$data[] = array(
				'uid'        => (string) $row['uid'],
				'event'      => (string) $row['event'],
				'tab'        => (string) $row['tab'],
				'title'      => (string) $row['title'],
				'body'       => $row['body'],
				'path'       => $row['path'],
				'actor'      => $row['actor_id'] ? ( $actors[ (int) $row['actor_id'] ] ?? null ) : null,
				'read'       => null !== $row['read_at'],
				'created_at' => Serializer::iso( $row['created_at'] ),
			);
		}
		return array(
			'data' => $data,
			'meta' => array(
				'next_cursor' => $result['next_cursor'],
				'has_more'    => $result['has_more'],
			),
		);
	}

	/**
	 * Unread counts per tab.
	 *
	 * @param Actor $actor Actor.
	 * @return array<string, int>
	 */
	public function counts( Actor $actor ): array {
		global $wpdb;
		$table = $this->plugin->entities()->get( 'notifications' )->table();
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table and column names come from Cliezoo's entity registry (code, never input); every value is a placeholder passed to $wpdb->prepare().
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT tab, COUNT(*) AS c FROM {$table} WHERE member_id = %d AND archived = 0 AND read_at IS NULL AND (snoozed_until IS NULL OR snoozed_until <= %s OR emailed <> 'no') AND (hidden_until IS NULL OR hidden_until <= %s) GROUP BY tab", $actor->member_id, gmdate( 'Y-m-d H:i:s' ), gmdate( 'Y-m-d H:i:s' ) ), ARRAY_A );
		$out  = array( 'all' => 0 );
		foreach ( $rows as $row ) {
			$tab = (string) $row['tab'];
			// Counted into the two tabs a client has (F-0314).
			if ( $actor->is_client() ) {
				$tab = in_array( $tab, array( 'chats', 'mentions' ), true ) ? 'chats' : 'updates';
			}
			$out[ $tab ] = ( $out[ $tab ] ?? 0 ) + (int) $row['c'];
			$out['all'] += (int) $row['c'];
		}
		return $out;
	}

	/**
	 * Marks read/unread, archives or snoozes notifications of the actor.
	 *
	 * @param Actor                $actor Actor.
	 * @param array<string, mixed> $in    Input.
	 * @return array<string, int>
	 */
	public function mark( Actor $actor, array $in ): array {
		global $wpdb;
		$table = $this->plugin->entities()->get( 'notifications' )->table();
		$set   = array();
		$args  = array();
		if ( isset( $in['read'] ) && $in['read'] ) {
			$set[]  = 'read_at = COALESCE(read_at, %s)';
			$args[] = gmdate( 'Y-m-d H:i:s' );
		} elseif ( isset( $in['read'] ) ) {
			$set[] = 'read_at = NULL';
		}
		if ( isset( $in['archive'] ) ) {
			$set[]  = 'archived = %d';
			$args[] = $in['archive'] ? 1 : 0;
		}
		if ( array_key_exists( 'snooze_until', $in ) ) {
			if ( null === $in['snooze_until'] ) {
				$set[] = 'hidden_until = NULL';
			} else {
				$set[]  = 'hidden_until = %s';
				$args[] = Serializer::to_mysql( $in['snooze_until'] );
			}
		}
		if ( ! $set ) {
			return $this->counts( $actor );
		}
		$where  = 'member_id = %d';
		$args[] = $actor->member_id;
		if ( empty( $in['all'] ) ) {
			$uids = array_values( (array) ( $in['uids'] ?? array() ) );
			if ( ! $uids ) {
				return $this->counts( $actor );
			}
			$where .= ' AND uid IN (' . implode( ',', array_fill( 0, count( $uids ), '%s' ) ) . ')';
			$args   = array_merge( $args, $uids );
		}
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET " . implode( ', ', $set ) . " WHERE {$where}", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return $this->counts( $actor );
	}

	/**
	 * Which member's preferences the actor edits (self, or a client contact / member they manage).
	 *
	 * @param Actor  $actor      Actor.
	 * @param string $member_uid Member uid ('' = self).
	 * @return array<string, mixed> Member row.
	 * @throws ActionError When not allowed.
	 */
	public function prefs_target( Actor $actor, string $member_uid ): array {
		$repo = $this->plugin->service( 'members' )->repository();
		if ( '' === $member_uid ) {
			return (array) $repo->find( $actor->member_id );
		}
		$member = $repo->find_by_uid( $member_uid );
		if ( ! $member ) {
			throw ActionError::not_found();
		}
		if ( (int) $member['id'] === $actor->member_id ) {
			return $member;
		}
		$clients = 'client' === $member['kind'] ? $this->plugin->get( \Cliezoo\Platform\Members\Members::class )->client_ids( (int) $member['id'] ) : array();
		$allowed = $actor->is_admin()
			|| ( $clients && $actor->is_staff() && $actor->allows( 'clients_edit' ) && $this->may_edit_a_client( $actor, $clients ) )
			// Their role is the one at the company they are looking at, so
			// that company is the only one it reaches: Client Admin at A
			// and viewer at B is not an admin of B's people (G-0284).
			|| ( $clients && $actor->is_client_admin() && in_array( $actor->active_client_id, array_map( 'intval', $clients ), true ) );
		if ( ! $allowed ) {
			throw ActionError::forbidden();
		}
		return $member;
	}

	/**
	 * Whether a staff member may change one of these clients. The
	 * clients_edit toggle alone reached every client contact in the
	 * workspace, whatever the clients the person may see (D-0321).
	 *
	 * @param Actor $actor   Actor.
	 * @param int[] $clients Client ids the contact belongs to.
	 * @return bool
	 */
	private function may_edit_a_client( Actor $actor, array $clients ): bool {
		$entity = $this->plugin->entities()->get( 'clients' );
		$rows   = $this->plugin->service( 'clients' )->repository()->find_many( array_map( 'intval', $clients ) );
		foreach ( $rows as $row ) {
			if ( empty( $row['deleted_at'] ) && $this->plugin->policy()->can( $actor, 'update', $entity, $row ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Saves preferences.
	 *
	 * @param array<string, mixed> $member Member row.
	 * @param array<string, mixed> $in     Values.
	 * @return void
	 */
	public function save_prefs( array $member, array $in ): void {
		$repo   = $this->plugin->service( 'notification_prefs' )->repository();
		$row    = $repo->first( array( 'member_id' => (int) $member['id'] ) );
		$events = $this->plugin->get( EventCatalog::class )->all();
		$data   = array();
		foreach ( array( 'preset', 'digest', 'digest_hour', 'quiet_start', 'quiet_end', 'quiet_weekends', 'work_start', 'work_end' ) as $key ) {
			if ( array_key_exists( $key, $in ) ) {
				$data[ $key ] = is_bool( $in[ $key ] ) ? (int) $in[ $key ] : $in[ $key ];
			}
		}
		if ( isset( $in['channel_digests'] ) ) {
			$this->save_channel_digests( $member, (array) $in['channel_digests'], $row, $data );
		}
		if ( array_key_exists( 'work_days', $in ) ) {
			$days              = self::work_days( array( 'work_days' => (array) $in['work_days'] ) );
			$data['work_days'] = $days ? wp_json_encode( $days ) : null;
		}
		if ( isset( $in['matrix'] ) ) {
			$clean    = array();
			$channels = $this->plugin->get( ChannelRegistry::class )->ids();
			foreach ( (array) $in['matrix'] as $event => $values ) {
				if ( ! isset( $events[ $event ] ) ) {
					continue;
				}
				foreach ( (array) $values as $channel => $on ) {
					if ( in_array( $channel, $channels, true ) ) {
						$clean[ $event ][ $channel ] = (bool) $on;
					}
				}
			}
			$data['matrix'] = wp_json_encode( $clean );
		}
		// Switched back to one email each, what was waiting for a digest
		// goes the instant way: the digest it waited for no longer comes,
		// so it was never sent (D-0325).
		if ( array_key_exists( 'digest', $in ) && 'instant' === (string) $in['digest'] ) {
			$this->plugin->service( 'notifications' )->repository()->update_where(
				array( 'emailed' => 'pending' ),
				array(
					'member_id' => (int) $member['id'],
					'emailed'   => 'digest',
				)
			);
		}
		if ( ! isset( $in['matrix'] ) && isset( $in['preset'] ) && 'custom' !== (string) $in['preset'] ) {
			// A preset chosen decides every event. The changes kept from
			// a custom save sat over it, so the screen named the new
			// preset and nothing changed (D-0322).
			$data['matrix'] = null;
		}
		if ( $row ) {
			$repo->update( (int) $row['id'], $data );
		} else {
			$repo->insert( $data + array( 'member_id' => (int) $member['id'] ) );
		}
		// A client choosing their own emails is said on their contact too:
		// the studio's Notifications tab kept showing what the studio last
		// picked (F-0110). Written straight to the row, so it does not come
		// back here as a change.
		if ( 'client' === (string) ( $member['kind'] ?? '' ) && isset( $in['preset'] ) && $this->plugin->entities()->has( 'contacts' )
			&& in_array( (string) $in['preset'], array( 'default', 'everything', 'important', 'messages_mentions', 'nothing' ), true ) ) {
			$this->plugin->service( 'contacts' )->repository()->update_where(
				array( 'notification_preset' => (string) $in['preset'] ),
				array( 'member_id' => (int) $member['id'] )
			);
		}
	}

	/**
	 * Keeps the digest chosen for each channel that can send one. A channel
	 * put back to "right away" sends what was waiting for it at once, so
	 * nothing is stranded (as with email, D-0325).
	 *
	 * @param array<string, mixed>      $member Member row.
	 * @param array<string, mixed>      $in     Channel => schedule.
	 * @param array<string, mixed>|null $row    The saved preferences.
	 * @param array<string, mixed>      $data   What is being saved.
	 * @return void
	 */
	private function save_channel_digests( array $member, array $in, ?array $row, array &$data ): void {
		$registry = $this->plugin->get( ChannelRegistry::class );
		$chosen   = $row ? (array) json_decode( (string) ( $row['channel_digests'] ?? '' ), true ) : array();
		$released = array();
		foreach ( $in as $channel => $schedule ) {
			if ( ! isset( $registry->digestible()[ $channel ] ) || ! in_array( $schedule, array( 'instant', 'hourly', 'daily', 'weekly' ), true ) ) {
				continue;
			}
			if ( 'instant' === $schedule && 'instant' !== ( $chosen[ $channel ] ?? 'instant' ) ) {
				$released[] = (string) $channel;
			}
			$chosen[ $channel ] = $schedule;
		}
		$data['channel_digests'] = wp_json_encode( $chosen );
		if ( ! $released ) {
			return;
		}
		global $wpdb;
		$table = $this->plugin->entities()->get( 'notifications' )->table();
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table and column names come from Cliezoo's entity registry (code, never input); every value is a placeholder passed to $wpdb->prepare().
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE member_id = %d AND held IS NOT NULL AND held <> ''", (int) $member['id'] ), ARRAY_A );
		foreach ( $rows as $one ) {
			$held = explode( ',', (string) $one['held'] );
			$go   = array_intersect( $held, $released );
			if ( ! $go ) {
				continue;
			}
			$left = array_diff( $held, $go );
			$wpdb->update( $table, array( 'held' => $left ? implode( ',', $left ) : null ), array( 'id' => (int) $one['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Releasing what waited.
			foreach ( $go as $channel ) {
				$deliver = $registry->deliverer( $channel );
				if ( $deliver ) {
					call_user_func( $deliver, $one, $member );
				}
			}
		}
	}

	/**
	 * Preferences in UI form: resolved matrix per event/channel.
	 *
	 * @param array<string, mixed> $member Member row.
	 * @return array<string, mixed>
	 */
	public function prefs_for_ui( array $member ): array {
		$pref   = $this->prefs_many( array( (int) $member['id'] ) )[ (int) $member['id'] ] ?? array();
		$matrix = array();
		foreach ( $this->plugin->get( EventCatalog::class )->all() as $event => $definition ) {
			if ( 'client' === $member['kind'] && 'team' === $definition['audience'] ) {
				continue;
			}
			$enabled = $this->enabled_channels( $event, $definition, $pref );
			foreach ( $this->plugin->get( ChannelRegistry::class )->ids() as $channel ) {
				$matrix[ $event ][ $channel ] = in_array( $channel, $enabled, true );
			}
		}
		return array(
			'member'          => array(
				'uid'   => (string) $member['uid'],
				'label' => (string) $member['name'],
			),
			'preset'          => (string) ( $pref['preset'] ?? 'default' ),
			'matrix'          => $matrix,
			'digest'          => (string) ( $pref['digest'] ?? 'instant' ),
			'digest_hour'     => (int) ( $pref['digest_hour'] ?? 8 ),
			// Each channel that can send a digest, and the one chosen.
			'channel_digests' => $this->channel_digests_for_ui( $pref ),
			'quiet_start'     => $pref['quiet_start'] ?? null,
			'quiet_end'       => $pref['quiet_end'] ?? null,
			'quiet_weekends'  => ! empty( $pref['quiet_weekends'] ),
			'work_start'      => $pref['work_start'] ?? null,
			'work_end'        => $pref['work_end'] ?? null,
			'work_days'       => self::work_days( $pref ),
		);
	}

	/**
	 * The channels that can send a digest, with the schedule chosen.
	 *
	 * @param array<string, mixed> $pref Preference row.
	 * @return array<int, array<string, string>>
	 */
	private function channel_digests_for_ui( array $pref ): array {
		$chosen = (array) json_decode( (string) ( $pref['channel_digests'] ?? '' ), true );
		$out    = array();
		foreach ( $this->plugin->get( ChannelRegistry::class )->digestible() as $id => $label ) {
			$out[] = array(
				'channel' => (string) $id,
				'label'   => (string) $label,
				'digest'  => (string) ( $chosen[ $id ] ?? 'instant' ),
			);
		}
		return $out;
	}

	/**
	 * Whether a member explicitly unwatched an object.
	 *
	 * @param int    $member Member id.
	 * @param string $type   Entity.
	 * @param int    $id     Row id.
	 * @return bool
	 */
	private function unwatched( int $member, string $type, int $id ): bool {
		$row = $this->plugin->service( 'watches' )->repository()->first(
			array(
				'member_id'   => $member,
				'object_type' => $type,
				'object_id'   => $id,
			)
		);
		return $row && ! (int) $row['watching'];
	}

	/**
	 * Whether a member watches an object.
	 *
	 * @param int    $member Member id.
	 * @param string $type   Entity.
	 * @param int    $id     Row id.
	 * @return bool
	 */
	public function is_watching( int $member, string $type, int $id ): bool {
		$row = $this->plugin->service( 'watches' )->repository()->first(
			array(
				'member_id'   => $member,
				'object_type' => $type,
				'object_id'   => $id,
			)
		);
		return $row && (int) $row['watching'];
	}

	/**
	 * Sets watch state.
	 *
	 * @param int    $member   Member id.
	 * @param string $type     Entity.
	 * @param int    $id       Row id.
	 * @param bool   $watching Watching.
	 * @return void
	 */
	public function watch( int $member, string $type, int $id, bool $watching ): void {
		global $wpdb;
		$wpdb->replace(
			$this->plugin->entities()->get( 'watches' )->table(),
			array(
				'member_id'   => $member,
				'object_type' => $type,
				'object_id'   => $id,
				'watching'    => $watching ? 1 : 0,
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
				'updated_at'  => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	/**
	 * Watchers of an object (explicit watchers only).
	 *
	 * @param string $type Entity.
	 * @param int    $id   Row id.
	 * @return int[]
	 */
	public function watchers( string $type, int $id ): array {
		return array_map(
			'intval',
			array_column(
				$this->plugin->service( 'watches' )->repository()->where(
					array(
						'object_type' => $type,
						'object_id'   => $id,
						'watching'    => 1,
					)
				),
				'member_id'
			)
		);
	}

	/**
	 * The people who look after the workspace: active owners and admins.
	 *
	 * @return int[] Member ids.
	 */
	public function admins(): array {
		$out = array();
		foreach ( $this->plugin->service( 'members' )->repository()->where(
			array(
				'kind'   => 'staff',
				'status' => 'active',
				'role'   => array( 'owner', 'admin' ),
			)
		) as $row ) {
			$out[] = (int) $row['id'];
		}
		return $out;
	}

	/**
	 * Tells the owners and admins that scheduled work ran late.
	 *
	 * The site's cron did not run for a while (a quiet site, a server that
	 * was down): what was due has now been caught up, and the people who
	 * run the workspace should know that reminders and emails went out
	 * late, and that a real cron job would stop it (Blueprint §31, "cron
	 * didn't run for 3 days"). Said once a day at most.
	 *
	 * @param int    $seconds How late the work ran.
	 * @param string $kind    tick|hourly|daily.
	 * @return int Notifications created.
	 */
	public function jobs_late( int $seconds, string $kind = 'tick' ): int {
		$hours = max( 1, (int) floor( $seconds / HOUR_IN_SECONDS ) );
		return $this->notify(
			'system.jobs_late',
			$this->admins(),
			array(
				'title'  => $hours >= 48
					/* translators: %d: number of days. */
					? sprintf( _n( 'Scheduled work had not run for %d day and has now caught up', 'Scheduled work had not run for %d days and has now caught up', intdiv( $hours, 24 ), 'cliezoo' ), intdiv( $hours, 24 ) )
					/* translators: %d: number of hours. */
					: sprintf( _n( 'Scheduled work had not run for %d hour and has now caught up', 'Scheduled work had not run for %d hours and has now caught up', $hours, 'cliezoo' ), $hours ),
				'body'   => __( 'Reminders and emails that were due in that time went out late. WordPress runs scheduled work only when somebody visits the site; a real cron job on the server keeps it on time.', 'cliezoo' ),
				'path'   => 'settings/health',
				'dedupe' => 'system.jobs_late:' . $kind . ':' . gmdate( 'Y-m-d' ),
			)
		);
	}

	/**
	 * A member's display name.
	 *
	 * @param int $member_id Member id.
	 * @return string
	 */
	public function member_name( int $member_id ): string {
		$row = $this->plugin->service( 'members' )->repository()->find( $member_id );
		return $row ? (string) $row['name'] : __( 'Someone', 'cliezoo' );
	}
}
