<?php
/**
 * The client portal: the same app, configured per client.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Portal;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\Field;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cliezoo's portal is not a second application: it is the same app with the
 * parts a client should not see switched off, which is why a client's
 * messages, files and invoices behave exactly as the team's do (cliezoo.md
 * §6.30, Blueprint §10).
 *
 * What differs per client is written down here: which modules they see,
 * whether each section is theirs to read or to edit, the notice at the top,
 * the welcome, the cover and whose faces they see. Presets given to many
 * clients at once, and a client's own logo beside yours, are Cliezoo Pro's
 * (the switch for the logo is kept here, with the rest of the settings).
 */
final class PortalModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'portal';
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies(): array {
		return array( 'clients', 'contacts' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function switchable(): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function entities(): array {
		$config = array(
			// Which modules this client sees. Empty means "whatever the
			// workspace has on", so a new module appears for everybody
			// rather than nobody.
			'modules'       => Field::json()->label( __( 'Modules they see', 'cliezoo' ) ),
			// Per section: view or edit.
			'sections'      => Field::json()->label( __( 'What they can change', 'cliezoo' ) ),
			'notice_title'  => Field::text( 190 )->label( __( 'Notice', 'cliezoo' ) ),
			'notice_body'   => Field::html()->label( __( 'Notice text', 'cliezoo' ) ),
			'notice_from'   => Field::datetime()->label( __( 'Show the notice from', 'cliezoo' ) ),
			'notice_until'  => Field::datetime()->label( __( 'Stop showing it', 'cliezoo' ) ),
			'welcome'       => Field::html()->label( __( 'Welcome message', 'cliezoo' ) ),
			'layout'        => Field::enum( array( 'cards', 'list' ) )->default( 'cards' ),
			'cover_file_id' => Field::ref( 'files' )->label( __( 'Cover image', 'cliezoo' ) ),
			'show_logo'     => Field::bool()->default( true )->label( __( 'Show their logo beside yours', 'cliezoo' ) ),
			'show_contacts' => Field::bool()->default( true )->label( __( 'Show their own people', 'cliezoo' ) ),
			'team'          => Field::json()->label( __( 'Who they see from your team', 'cliezoo' ) ),
		);

		return array(
			( new Entity(
				'portal_settings',
				array_merge(
					array( 'client_id' => Field::ref( 'clients' )->required()->filterable() ),
					$config
				)
			) )->with(
				array(
					'permission'   => 'clients',
					'client_field' => 'client_id',
					'parent'       => array( 'clients', 'client_id' ),
					'soft_delete'  => false,
					'activity'     => false,
					'unique'       => array( 'client' => array( 'client_id' ) ),
					'title_field'  => 'client_id',
					'label'        => __( 'Portal settings', 'cliezoo' ),
					'plural_label' => __( 'Portal settings', 'cliezoo' ),
				)
			),
		);
	}

	/**
	 * Registers the portal's rules, its actions and impersonation.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( Portal::class, static fn(): Portal => new Portal( $plugin ) );
		$plugin->container()->set( Impersonation::class, static fn(): Impersonation => new Impersonation( $plugin ) );
		$plugin->container()->set( PortalHome::class, static fn(): PortalHome => new PortalHome( $plugin ) );
		$plugin->container()->set( PortalPeople::class, static fn(): PortalPeople => new PortalPeople( $plugin ) );
		$plugin->container()->set( PortalTodos::class, static fn(): PortalTodos => new PortalTodos( $plugin ) );

		// The home's counters for what the to-do list holds that nothing
		// counted: invoices to pay and documents to sign or answer. Counted
		// from the list itself, so a counter never says three while the list
		// shows two.
		add_filter(
			'cliezoo_portal_counters',
			static function ( array $out, Actor $actor ) use ( $plugin ): array {
				$kinds = array_count_values( array_column( $plugin->get( PortalTodos::class )->for_client( $actor ), 'kind' ) );
				$more  = array(
					'pay'    => array( __( 'Invoices to pay', 'cliezoo' ), '/invoices' ),
					'sign'   => array( __( 'Documents to sign', 'cliezoo' ), '/documents' ),
					'answer' => array( __( 'Documents to answer', 'cliezoo' ), '/documents' ),
				);
				foreach ( $more as $kind => $said ) {
					if ( isset( $kinds[ $kind ] ) ) {
						$out[] = array(
							'key'   => 'to_' . $kind,
							'label' => $said[0],
							'count' => $kinds[ $kind ],
							'path'  => $said[1],
						);
					}
				}
				return $out;
			},
			10,
			2
		);

		// Acting as somebody else, for this browser session only.
		add_filter(
			'cliezoo_current_actor',
			static fn( Actor $actor ): Actor => $plugin->get( Impersonation::class )->swap( $actor )
		);
		add_filter(
			'cliezoo_audit_meta',
			static fn( array $meta ): array => $plugin->get( Impersonation::class )->note( $meta )
		);
		add_filter(
			'cliezoo_boot_data',
			static function ( array $boot ) use ( $plugin ): array {
				return $plugin->get( Portal::class )->boot( $boot );
			}
		);

		// A client only sees the modules their own portal is set to show.
		add_filter(
			'cliezoo_boot_modules',
			static fn( array $modules, Actor $actor ): array => $plugin->get( Portal::class )->modules_for( $modules, $actor ),
			10,
			2
		);

		// And the server holds the same line: a module switched off for a
		// client is nothing they can read or add to, and a section set to
		// "view" is nothing they can add to.
		add_filter(
			'cliezoo_client_may',
			static fn( bool $allowed, string $action, Entity $entity, Actor $actor ): bool =>
				$allowed && $plugin->get( Portal::class )->client_allows( $actor, $entity->module, true ),
			20,
			4
		);
		// And a comment is something added: a client comments only where
		// their section says "Can take part", the line the app's comment box
		// already holds. Resolving the record was the only check, so a
		// section on "View only" still took comments (D-0253).
		add_filter(
			'cliezoo_comments_allowed',
			static function ( bool $allowed, Entity $entity, array $row, Actor $actor ) use ( $plugin ): bool {
				if ( ! $allowed || ! $actor->is_client() ) {
					return $allowed;
				}
				$portal  = $plugin->get( Portal::class );
				$section = Portal::section_of_entity( $entity->name );
				// Feedback pinned on a file sent for review is part of
				// looking at it: the Files section starts at "view" and a
				// client still answers the review they were asked for.
				if ( 'files' === $section || ! in_array( $section, $portal->section_registry()->ids(), true ) ) {
					return true;
				}
				return $portal->client_allows( $actor, $section, true );
			},
			20,
			4
		);
		// And a client adds a file only where their portal lets them: the
		// Files section starts at "view", and a switch the screen honours
		// and the server does not is decoration.
		add_filter(
			'cliezoo_client_may_add_files',
			static function ( bool $may, array $data, Actor $actor ) use ( $plugin ): bool {
				if ( ! $may ) {
					return false;
				}
				$portal = $plugin->get( Portal::class );
				// A file attached to something else follows that module's
				// own switch: a file on a request is the requests section,
				// not the files one. Asked first, because the Files section
				// starts at "view" — asked the other way round, a client
				// could never attach a file to the request they had just
				// been told to add files to.
				// Only a module that is itself a portal section can stand in
				// for Files — anything else (their own client record, say)
				// has no switch of its own, and a file put in a folder is in
				// the Files section whatever it is also attached to.
				$type   = (string) ( $data['object_type'] ?? '' );
				$module = '' !== $type && $plugin->entities()->has( $type ) ? $plugin->entities()->get( $type )->module : '';
				if ( '' !== $module && empty( $data['folder_id'] ) && in_array( Portal::key_for( $module ), $portal->section_registry()->ids(), true ) ) {
					return $portal->client_allows( $actor, $module, true );
				}
				if ( '' !== $module && ! $portal->client_allows( $actor, $module, true ) ) {
					return false;
				}
				return $portal->client_allows( $actor, 'files', true );
			},
			10,
			3
		);

		add_filter(
			'cliezoo_policy_scope_extra',
			static function ( $extra, Actor $actor, Entity $entity ) use ( $plugin ) {
				if ( ! $actor->is_client() || $plugin->get( Portal::class )->client_allows( $actor, $entity->module, false ) ) {
					return $extra;
				}
				// Embeds are files with a switch of their own (EmbedsModule
				// holds it); Files off leaves them, and closes the rest.
				if ( 'files' === $entity->name ) {
					$embeds = "t.kind = 'embed'";
					return is_array( $extra ) && '' !== (string) ( $extra[0] ?? '' )
						? array( '(' . $extra[0] . ') AND ' . $embeds, (array) $extra[1] )
						: array( $embeds, array() );
				}
				return array( '1=0', array() );
			},
			5,
			3
		);

		// Every client gets its settings row the moment it exists, so the
		// portal editor never has to explain that there is nothing to edit.
		add_action(
			'cliezoo_clients_created',
			static function ( array $row ) use ( $plugin ): void {
				$plugin->get( Portal::class )->settings_for( (int) $row['id'] );
			}
		);

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				PortalActions::register( $registry, $plugin );
				PortalClientActions::register( $registry, $plugin );
			}
		);
	}
}
