<?php
/**
 * A client's people, from the client's side: the companies they belong to,
 * and the colleagues they bring in.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Portal;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Core\RateLimiter;
use Cliezoo\Platform\Contacts\Contacts;
use Cliezoo\Platform\Members\Members;
use Cliezoo\Platform\Notifications\Notifier;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * One person can be a contact at more than one client — a freelancer who
 * works for two of your clients — and is one WordPress user either way; the
 * portal shows one company at a time and lets them switch.
 *
 * A Client Admin brings colleagues in themselves. Anybody else at the
 * client asks, and a Client Admin or the agency says yes (cliezoo.md
 * §6.30, "Invite colleagues").
 */
final class PortalPeople {

	/**
	 * The user meta that remembers which company a person is looking at.
	 */
	public const ACTIVE_META = '_cliezoo_active_client';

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
	 * The companies this person is a contact at.
	 *
	 * @param Actor $actor A client.
	 * @return array<int, array{uid: string, name: string, active: bool}>
	 */
	public function companies( Actor $actor ): array {
		$out  = array();
		$repo = $this->plugin->service( 'clients' )->repository();
		foreach ( $actor->client_ids as $id ) {
			$client = $repo->find( (int) $id );
			if ( ! $client || ! empty( $client['deleted_at'] ) ) {
				continue;
			}
			$out[] = array(
				'uid'    => (string) $client['uid'],
				'name'   => (string) $client['name'],
				'active' => (int) $id === $actor->active_client_id,
			);
		}
		return $out;
	}

	/**
	 * Switches the company a person is looking at.
	 *
	 * @param Actor  $actor A client.
	 * @param string $uid   The company's uid.
	 * @return array<int, array{uid: string, name: string, active: bool}>
	 * @throws ActionError When they are not a contact there.
	 */
	public function switch_to( Actor $actor, string $uid ): array {
		$client = $this->plugin->service( 'clients' )->repository()->find_by_uid( $uid );
		if ( ! $client || ! in_array( (int) $client['id'], $actor->client_ids, true ) ) {
			throw ActionError::not_found();
		}
		update_user_meta( $actor->user_id, self::ACTIVE_META, (int) $client['id'] );
		$this->plugin->get( Members::class )->flush();
		do_action(
			'cliezoo_audit',
			'portal_company_switched',
			array(
				'object_type' => 'clients',
				'object_id'   => (int) $client['id'],
			)
		);
		return $this->companies( $this->plugin->get( Members::class )->actor_for( $actor->user_id ) );
	}

	/**
	 * The client's people as a Client Admin manages them, or as anybody
	 * else there sees them.
	 *
	 * @param Actor $actor A client.
	 * @return array<int, array<string, mixed>>
	 * @throws ActionError When the person is not a client.
	 */
	public function colleagues( Actor $actor ): array {
		if ( ! $actor->is_client() || ! $actor->active_client_id ) {
			throw ActionError::forbidden();
		}
		$admin = $actor->is_client_admin();
		// Anybody but an admin sees their colleagues only when the portal is
		// set to show them — the same switch as the home page.
		if ( ! $admin && empty( $this->plugin->get( Portal::class )->settings_for( $actor->active_client_id )['show_contacts'] ) ) {
			return array();
		}
		$out = array();
		foreach ( $this->plugin->service( 'contacts' )->repository()->where( array( 'client_id' => $actor->active_client_id ), 'name' ) as $contact ) {
			$status = (string) ( $contact['portal_status'] ?? 'none' );
			// The agency's address book is not the portal's: only people
			// with a way in, or on their way to one.
			$shown = $admin ? array( 'active', 'invited', 'requested' ) : array( 'active', 'invited' );
			if ( ! empty( $contact['deleted_at'] ) || ! in_array( $status, $shown, true ) ) {
				continue;
			}
			$one = array(
				'uid'         => (string) $contact['uid'],
				'name'        => (string) $contact['name'],
				'title'       => (string) ( $contact['title'] ?? '' ),
				'email'       => (string) ( $contact['email'] ?? '' ),
				'role'        => (string) ( $contact['portal_role'] ?? '' ),
				'status'      => $this->plugin->get( Contacts::class )->portal_state( $contact ),
				'invited_at'  => null,
				'accepted_at' => null,
				'me'          => (int) ( $contact['member_id'] ?? 0 ) === $actor->member_id,
			);
			// When they were asked and when they came in: the admin's to know.
			if ( $admin ) {
				$one['invited_at']  = self::iso( $contact['invited_at'] ?? null );
				$one['accepted_at'] = self::iso( $contact['accepted_at'] ?? null );
			}
			$out[] = $one;
		}
		return $out;
	}

	/**
	 * Brings a colleague in — or, for somebody who is not a Client Admin,
	 * asks for them to be.
	 *
	 * @param Actor                $actor A client.
	 * @param array<string, mixed> $in    name, email, title, role, message.
	 * @return array{status: string, contact: string}
	 * @throws ActionError When they may not, or the person is already there.
	 */
	public function invite( Actor $actor, array $in ): array {
		if ( ! $actor->is_client() || ! $actor->active_client_id || 'client_viewer' === $actor->role ) {
			throw ActionError::forbidden();
		}
		$client = $this->plugin->service( 'clients' )->repository()->find( $actor->active_client_id );
		if ( ! $client || ! (int) $client['portal_active'] ) {
			throw ActionError::conflict( __( 'The portal is switched off for this company.', 'cliezoo' ) );
		}
		$email = sanitize_email( (string) ( $in['email'] ?? '' ) );
		$name  = trim( sanitize_text_field( (string) ( $in['name'] ?? '' ) ) );
		if ( ! is_email( $email ) || '' === $name ) {
			throw ActionError::validation(
				__( 'A name and an email address, please.', 'cliezoo' ),
				array_filter(
					array(
						'email' => ! is_email( $email ) ? __( 'Please enter a valid email address.', 'cliezoo' ) : null,
						'name'  => '' === $name ? __( 'Who is it?', 'cliezoo' ) : null,
					)
				)
			);
		}
		$admin = $actor->is_client_admin();
		// A Client Admin may bring in another Client Admin; anybody else
		// asks for colleagues who can take part or look.
		$role  = (string) ( $in['role'] ?? 'client_member' );
		$roles = $admin ? array( 'client_admin', 'client_member', 'client_viewer' ) : array( 'client_member', 'client_viewer' );
		if ( ! in_array( $role, $roles, true ) ) {
			throw ActionError::validation( __( 'Unknown role.', 'cliezoo' ), array( 'role' => __( 'Unknown role.', 'cliezoo' ) ) );
		}

		if ( RateLimiter::hit( 'portal-colleague:' . $actor->member_id, 20, DAY_IN_SECONDS ) ) {
			throw ActionError::rate_limited( __( 'That is a lot of colleagues for one day. Ask your team for the rest.', 'cliezoo' ), DAY_IN_SECONDS );
		}
		$repo  = $this->plugin->service( 'contacts' )->repository();
		$found = $repo->first(
			array(
				'client_id' => (int) $client['id'],
				'email'     => $email,
			)
		);
		if ( $found && empty( $found['deleted_at'] ) && in_array( (string) $found['portal_status'], array( 'active', 'invited', 'requested' ), true ) ) {
			throw ActionError::conflict( __( 'They are already here, or already asked for.', 'cliezoo' ) );
		}
		// Somebody the agency switched off is the agency's to switch on.
		if ( $found && empty( $found['deleted_at'] ) && in_array( (string) $found['portal_status'], array( 'deactivated', 'client_off' ), true ) ) {
			throw ActionError::conflict( __( 'This person cannot be invited from here. Your team will take care of it.', 'cliezoo' ) );
		}
		// An address that already has an account anywhere — the team's, a
		// pending colleague's, another company's — is asked for rather than
		// invited, so the agency decides, and nothing here says whose it is.
		$known = (bool) get_user_by( 'email', $email );
		if ( $found && empty( $found['deleted_at'] ) ) {
			$repo->update( (int) $found['id'], array( 'portal_role' => $role ) );
			$contact = (array) $repo->find( (int) $found['id'] );
		} else {
			$contact = $repo->insert(
				array(
					'client_id'     => (int) $client['id'],
					'name'          => mb_substr( $name, 0, 190 ),
					'email'         => $email,
					'title'         => mb_substr( sanitize_text_field( (string) ( $in['title'] ?? '' ) ), 0, 120 ),
					'portal_role'   => $role,
					'portal_status' => 'none',
				),
				$actor->member_id
			);
		}

		if ( $admin && ! $known ) {
			$this->plugin->get( Contacts::class )->invite(
				$actor,
				$contact,
				array(
					'role'    => $role,
					'message' => (string) ( $in['message'] ?? '' ),
				),
				true
			);
			$this->audit( 'portal_colleague_invited', $contact );
			return array(
				'status'  => 'invited',
				'contact' => (string) $contact['uid'],
			);
		}

		$repo->update( (int) $contact['id'], array( 'portal_status' => 'requested' ) );
		$this->audit( 'portal_colleague_requested', $contact );
		$this->tell_approvers( $actor, $client, $contact );
		return array(
			'status'  => 'requested',
			'contact' => (string) $contact['uid'],
		);
	}

	/**
	 * A Client Admin says yes to a colleague somebody asked for.
	 *
	 * @param Actor  $actor A Client Admin.
	 * @param string $uid   The contact asked for.
	 * @return array{status: string, contact: string}
	 * @throws ActionError When they may not, or nothing was asked for.
	 */
	public function approve( Actor $actor, string $uid ): array {
		if ( ! $actor->is_client_admin() || ! $actor->active_client_id ) {
			throw ActionError::forbidden();
		}
		$contact = $this->plugin->service( 'contacts' )->repository()->find_by_uid( $uid );
		if ( ! $contact || (int) $contact['client_id'] !== $actor->active_client_id || ! empty( $contact['deleted_at'] ) ) {
			throw ActionError::not_found();
		}
		if ( 'requested' !== (string) $contact['portal_status'] ) {
			throw ActionError::conflict( __( 'Nobody asked for this person to be invited.', 'cliezoo' ) );
		}
		$this->plugin->get( Contacts::class )->invite( $actor, $contact, array( 'role' => (string) $contact['portal_role'] ), true );
		$this->audit( 'portal_colleague_invited', $contact );
		return array(
			'status'  => 'invited',
			'contact' => (string) $contact['uid'],
		);
	}

	/**
	 * A Client Admin says no.
	 *
	 * @param Actor  $actor A Client Admin.
	 * @param string $uid   The contact asked for.
	 * @return array{status: string, contact: string}
	 * @throws ActionError When they may not, or nothing was asked for.
	 */
	public function decline( Actor $actor, string $uid ): array {
		if ( ! $actor->is_client_admin() || ! $actor->active_client_id ) {
			throw ActionError::forbidden();
		}
		$repo    = $this->plugin->service( 'contacts' )->repository();
		$contact = $repo->find_by_uid( $uid );
		if ( ! $contact || (int) $contact['client_id'] !== $actor->active_client_id || 'requested' !== (string) $contact['portal_status'] ) {
			throw ActionError::not_found();
		}
		$repo->update( (int) $contact['id'], array( 'portal_status' => 'none' ) );
		$this->audit( 'portal_colleague_declined', $contact );
		return array(
			'status'  => 'none',
			'contact' => (string) $contact['uid'],
		);
	}

	/**
	 * Tells whoever can say yes: the client's admins and its account owner.
	 *
	 * @param Actor                $actor   Who asked.
	 * @param array<string, mixed> $client  The client.
	 * @param array<string, mixed> $contact The colleague asked for.
	 * @return void
	 */
	private function tell_approvers( Actor $actor, array $client, array $contact ): void {
		if ( ! isset( $this->plugin->active_modules()['notifications'] ) ) {
			return;
		}
		$admins = array();
		foreach ( $this->plugin->service( 'contacts' )->repository()->where( array( 'client_id' => (int) $client['id'] ) ) as $row ) {
			if ( 'client_admin' === (string) $row['portal_role'] && 'active' === (string) $row['portal_status'] && ! empty( $row['member_id'] ) ) {
				$admins[] = (int) $row['member_id'];
			}
		}
		$payload  = array(
			/* translators: 1: the person asked for, 2: the client. */
			'title'       => sprintf( __( 'Invite %1$s to %2$s\'s portal?', 'cliezoo' ), (string) $contact['name'], (string) $client['name'] ),
			'body'        => (string) $contact['email'],
			'object_type' => 'contacts',
			'object_id'   => (int) $contact['id'],
			'actor'       => $actor->member_id,
		);
		$notifier = $this->plugin->get( Notifier::class );
		// The team opens the contact; the client's admins answer from their
		// portal's home page, where the people asked for are listed.
		if ( ! empty( $client['owner_id'] ) ) {
			$notifier->notify( 'portal.invite_requested', array( (int) $client['owner_id'] ), $payload + array( 'path' => 'contacts/' . (string) $contact['uid'] ) );
		}
		if ( $admins ) {
			$notifier->notify( 'portal.invite_requested', $admins, $payload + array( 'path' => '' ) );
		}
	}

	/**
	 * Writes one line to the audit log.
	 *
	 * @param string               $event   Event.
	 * @param array<string, mixed> $contact The contact.
	 * @return void
	 */
	private function audit( string $event, array $contact ): void {
		do_action(
			'cliezoo_audit',
			$event,
			array(
				'object_type' => 'contacts',
				'object_id'   => (int) $contact['id'],
			)
		);
	}

	/**
	 * A stored date as ISO 8601, or null.
	 *
	 * @param mixed $value Y-m-d H:i:s or empty.
	 * @return string|null
	 */
	private static function iso( $value ): ?string {
		return empty( $value ) ? null : gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( (string) $value . ' UTC' ) );
	}
}
