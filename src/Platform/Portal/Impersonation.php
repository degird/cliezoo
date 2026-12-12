<?php
/**
 * Seeing the portal as one of your client's people.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Portal;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Members\Members;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * "View as this contact", done the way it has to be done if it is to be
 * safe (cliezoo.md §6.30).
 *
 * The administrator stays signed in as themselves: nothing swaps the
 * WordPress user, no second session is created, and no password is needed.
 * What changes is the actor this one browser session resolves to, which is
 * why it ends when they say so, ends on its own after an hour, and does
 * not follow them to their other devices.
 *
 * Three rules hold it together. Only an administrator may start it. Only a
 * client's own people can be impersonated — never another member of staff,
 * so it can never be a way up. And everything done while it lasts is
 * written to the audit log with both names on it.
 */
final class Impersonation {

	/**
	 * Where it is remembered, on the administrator's own user.
	 */
	private const META = '_cliezoo_impersonating';

	/**
	 * How long one sitting lasts.
	 */
	public const TTL = HOUR_IN_SECONDS;

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * What this request resolved to, so the work is done once.
	 *
	 * @var array<string, mixed>|null|false
	 */
	private $current = false;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Starts acting as a contact.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   Contact uid.
	 * @return array<string, mixed> What the app needs to show the banner.
	 * @throws ActionError When it is not allowed.
	 */
	public function start( Actor $actor, string $uid ): array {
		if ( ! $actor->is_admin() || $actor->is_client() ) {
			throw ActionError::forbidden();
		}
		$contact = $this->plugin->service( 'contacts' )->load( $actor, $uid );
		$member  = $this->member_of( $contact );
		if ( ! $member ) {
			throw ActionError::conflict( __( 'This contact has no portal account to look at yet.', 'cliezoo' ) );
		}
		if ( 'client' !== (string) $member['kind'] ) {
			// Belt and braces: impersonation is a way into a client's view,
			// never a way into somebody else's staff account.
			throw ActionError::forbidden();
		}
		if ( 'active' !== (string) $member['status'] ) {
			throw ActionError::conflict( __( 'This person\'s access is switched off, so there is nothing to look at.', 'cliezoo' ) );
		}

		update_user_meta(
			$actor->user_id,
			self::META,
			array(
				'session' => $this->session_hash(),
				'member'  => (int) $member['id'],
				'started' => time(),
			)
		);
		$this->current = false;
		do_action(
			'cliezoo_audit',
			'impersonation_started',
			array(
				'object_type' => 'contacts',
				'object_id'   => (int) $contact['id'],
			)
		);

		return array(
			'name' => (string) $contact['name'],
			'uid'  => (string) $contact['uid'],
			'url'  => trailingslashit( (string) apply_filters( 'cliezoo_app_url', home_url( '/dash/' ) ) ),
		);
	}

	/**
	 * Stops, whoever asks — the administrator is always themselves again.
	 *
	 * @param Actor $actor The actor as the request sees them.
	 * @return array{stopped: bool}
	 */
	public function stop( Actor $actor ): array {
		unset( $actor );
		$user_id = get_current_user_id();
		if ( $user_id ) {
			delete_user_meta( $user_id, self::META );
			do_action( 'cliezoo_audit', 'impersonation_stopped', array(), 'success', $user_id );
		}
		$this->current = false;
		$this->plugin->get( Members::class )->flush();
		return array( 'stopped' => true );
	}

	/**
	 * Swaps the actor when this session is acting as somebody.
	 *
	 * @param Actor $actor The real actor.
	 * @return Actor
	 */
	public function swap( Actor $actor ): Actor {
		$as = $this->active();
		if ( ! $as ) {
			return $actor;
		}
		$member = $this->plugin->service( 'members' )->repository()->find( (int) $as['member'] );
		if ( ! $member || 'client' !== (string) $member['kind'] || 'active' !== (string) $member['status'] ) {
			return $actor;
		}
		$target = $this->plugin->get( Members::class )->actor_for( (int) $member['user_id'] );
		// The channel says how this happened, so the audit log and any
		// policy that cares can tell it apart from an ordinary sign-in.
		return $target->via( 'impersonation' );
	}

	/**
	 * Adds the real person to an audit entry written while impersonating.
	 *
	 * @param array<string, mixed> $meta Meta.
	 * @return array<string, mixed>
	 */
	public function note( array $meta ): array {
		$as = $this->active();
		if ( ! $as ) {
			return $meta;
		}
		$meta['impersonated_by'] = get_current_user_id();
		return $meta;
	}

	/**
	 * What the app needs to draw the banner, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public function banner(): ?array {
		$as = $this->active();
		if ( ! $as ) {
			return null;
		}
		$member  = $this->plugin->service( 'members' )->repository()->find( (int) $as['member'] );
		$contact = $member
			? $this->plugin->service( 'contacts' )->repository()->first( array( 'member_id' => (int) $member['id'] ) )
			: null;
		if ( ! $member ) {
			return null;
		}
		return array(
			'name'    => (string) ( $contact['name'] ?? $member['name'] ),
			'contact' => $contact ? (string) $contact['uid'] : '',
			'until'   => gmdate( 'c', (int) $as['started'] + self::TTL ),
		);
	}

	/**
	 * The impersonation this session is in, if any.
	 *
	 * @return array<string, mixed>|null
	 */
	private function active(): ?array {
		if ( false !== $this->current ) {
			return $this->current;
		}
		$this->current = null;
		$user_id       = get_current_user_id();
		if ( ! $user_id ) {
			return null;
		}
		$as = get_user_meta( $user_id, self::META, true );
		if ( ! is_array( $as ) || empty( $as['member'] ) ) {
			return null;
		}
		// It does not outlive the hour.
		if ( time() - (int) $as['started'] > self::TTL ) {
			delete_user_meta( $user_id, self::META );
			return null;
		}
		// And it belongs to the browser session that started it. Another
		// session of the same administrator — a second device, another
		// tab signed in separately — is simply not impersonating, and
		// must not end what the first one is doing.
		if ( (string) ( $as['session'] ?? '' ) !== $this->session_hash() ) {
			return null;
		}
		$this->current = $as;
		return $this->current;
	}

	/**
	 * A fingerprint of this browser session, so impersonation never follows
	 * the administrator to another device.
	 *
	 * @return string
	 */
	private function session_hash(): string {
		$cookie = wp_parse_auth_cookie( '', 'logged_in' );
		$token  = is_array( $cookie ) && ! empty( $cookie['token'] ) ? (string) $cookie['token'] : '';
		return '' !== $token ? hash( 'sha256', $token ) : '';
	}

	/**
	 * The portal account behind a contact.
	 *
	 * @param array<string, mixed> $contact Contact row.
	 * @return array<string, mixed>|null
	 */
	private function member_of( array $contact ): ?array {
		$member_id = (int) ( $contact['member_id'] ?? 0 );
		return $member_id > 0 ? $this->plugin->service( 'members' )->repository()->find( $member_id ) : null;
	}
}
