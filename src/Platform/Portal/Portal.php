<?php
/**
 * What one client's portal is set to.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Portal;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * Reading and writing a client's portal configuration, and applying it to
 * what that client actually sees (cliezoo.md §6.30).
 *
 * Two rules keep this honest. A module switched off here is switched off on
 * the server as well as in the sidebar — the app hides it and the policy
 * refuses it — because a hidden menu item is decoration, not a permission.
 * And an empty configuration means "whatever the workspace has", so a
 * module added next year appears for every client rather than none.
 */
final class Portal {

	/**
	 * The Free sections, as they were before the PortalSectionRegistry.
	 * Kept for code that reads it; what the portal uses is the registry,
	 * which also holds the sections Pro and add-ons register.
	 *
	 * @deprecated Read {@see PortalSectionRegistry::ids()}.
	 */
	public const SECTIONS = array( 'projects', 'tasks', 'milestones', 'files', 'conversations', 'documents', 'invoices', 'docs' );

	/**
	 * Sections a client adds to unless told otherwise: talking to the team
	 * and asking for work are what a portal is for.
	 */
	public const EDIT_BY_DEFAULT = array( 'conversations' );

	/**
	 * The switch for the portal's home page, which is no module.
	 */
	public const HOME = 'dashboard';

	/**
	 * The modules a client could ever see. A module belongs here when it
	 * has something for a client to look at — files, messages, invoices —
	 * and not because it exists: the workspace's own machinery (search,
	 * storage, authentication, the audit log) is not a thing anybody
	 * "switches on" for a client.
	 *
	 * Modules add themselves through `cliezoo_portal_modules` as they land.
	 */
	private const CLIENT_FACING = array( 'projects', 'tasks', 'milestones', 'files', 'conversations', 'requests', 'docs', 'documents', 'invoices', 'payments', 'forms', 'meetings', 'embeds', 'time' );

	/**
	 * Switches and sections named for what a client reads, by the module
	 * that holds them.
	 */
	private const MODULE_OF = array(
		'tasks'    => 'boards',
		'meetings' => 'calendar',
		// Files are kept by storage: read by that module's id, the Files
		// switch let a client go on reading them (D-0252).
		'files'    => 'storage',
	);

	/**
	 * The section each kind of record is in, where its name is not the
	 * section's.
	 */
	private const SECTION_OF_ENTITY = array(
		'boards'     => 'tasks',
		'task_items' => 'tasks',
		'folders'    => 'files',
	);

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * The settings read for this request, by client id.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $cache = array();

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * The sections a client's access can be set for.
	 *
	 * @return PortalSectionRegistry
	 */
	public function section_registry(): PortalSectionRegistry {
		if ( ! $this->plugin->container()->has( PortalSectionRegistry::class ) ) {
			$this->plugin->container()->set( PortalSectionRegistry::class, static fn(): PortalSectionRegistry => new PortalSectionRegistry() );
		}
		return $this->plugin->get( PortalSectionRegistry::class );
	}

	/**
	 * One client's settings, made if they do not exist yet.
	 *
	 * @param int $client_id Client id.
	 * @return array<string, mixed>
	 */
	public function settings_for( int $client_id ): array {
		if ( isset( $this->cache[ $client_id ] ) ) {
			return $this->cache[ $client_id ];
		}
		$repository = $this->plugin->service( 'portal_settings' )->repository();
		$row        = $repository->first( array( 'client_id' => $client_id ) );
		if ( ! $row ) {
			$row = $repository->insert( $this->defaults() + array( 'client_id' => $client_id ) );
		}
		$this->cache[ $client_id ] = $row;
		return $row;
	}

	/**
	 * What a brand-new portal is set to: everything the workspace has, in
	 * the state a client can look at but not change.
	 *
	 * @return array<string, mixed>
	 */
	public function defaults(): array {
		/**
		 * What a brand-new portal starts as. An add-on may start it from a
		 * preset of its own.
		 *
		 * @param array $defaults Column => value.
		 */
		return (array) apply_filters(
			'cliezoo_portal_defaults',
			array(
				'modules'       => null,
				'sections'      => wp_json_encode( $this->section_registry()->defaults() ),
				'layout'        => 'cards',
				'show_logo'     => 1,
				'show_contacts' => 1,
			)
		);
	}

	/**
	 * Whether a client's own logo can be shown in their portal. Cliezoo
	 * keeps the switch but draws no client logo; an add-on that does says so.
	 *
	 * @return bool
	 */
	public static function co_branding(): bool {
		/**
		 * Whether a client's own logo can be shown beside the studio's.
		 *
		 * @param bool $on Default false.
		 */
		return (bool) apply_filters( 'cliezoo_portal_co_branding', false );
	}

	/**
	 * The configuration half of a row (everything but who it belongs to).
	 *
	 * @param array<string, mixed> $row Settings or preset row.
	 * @return array<string, mixed>
	 */
	public function configuration( array $row ): array {
		$out = array();
		foreach ( array( 'modules', 'sections', 'notice_title', 'notice_body', 'notice_from', 'notice_until', 'welcome', 'layout', 'cover_file_id', 'show_logo', 'show_contacts', 'team' ) as $column ) {
			if ( array_key_exists( $column, $row ) ) {
				$out[ $column ] = $row[ $column ];
			}
		}
		return $out;
	}

	/**
	 * Saves a client's portal configuration.
	 *
	 * @param Actor                $actor  Who is saving.
	 * @param string               $uid    Client uid.
	 * @param array<string, mixed> $values What to change.
	 * @return array<string, mixed>
	 * @throws ActionError When a section or module is not one of ours.
	 */
	public function save( Actor $actor, string $uid, array $values ): array {
		$client = $this->plugin->service( 'clients' )->load( $actor, $uid, \Cliezoo\Platform\Permissions\Policy::UPDATE );
		$row    = $this->settings_for( (int) $client['id'] );

		$data = array();
		if ( array_key_exists( 'modules', $values ) ) {
			$data['modules'] = wp_json_encode( $this->clean_modules( (array) $values['modules'] ) );
		}
		if ( array_key_exists( 'sections', $values ) ) {
			$data['sections'] = wp_json_encode( $this->clean_sections( (array) $values['sections'] ) );
		}
		if ( array_key_exists( 'team', $values ) ) {
			$data['team'] = wp_json_encode( array_values( array_filter( array_map( 'strval', (array) $values['team'] ) ) ) );
		}
		foreach ( array( 'notice_title', 'notice_body', 'welcome', 'layout' ) as $column ) {
			if ( array_key_exists( $column, $values ) ) {
				$data[ $column ] = null === $values[ $column ] ? null : (string) $values[ $column ];
			}
		}
		// When the notice shows: a day, or a moment; nothing means always.
		foreach ( array( 'notice_from', 'notice_until' ) as $column ) {
			if ( ! array_key_exists( $column, $values ) ) {
				continue;
			}
			$when = trim( (string) $values[ $column ] );
			// A day on its own runs from the start of it to the end of it.
			if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $when ) ) {
				$when .= 'notice_until' === $column ? ' 23:59:59' : ' 00:00:00';
			} elseif ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $when ) ) {
				$when .= ':00';
			}
			$parsed = '' === $when ? false : \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $when );
			if ( '' !== $when && ( ! $parsed || $parsed->format( 'Y-m-d H:i:s' ) !== $when ) ) {
				throw ActionError::validation( __( 'That is not a date.', 'cliezoo' ), array( $column => __( 'That is not a date.', 'cliezoo' ) ) );
			}
			$data[ $column ] = '' === $when ? null : $when;
		}
		foreach ( array( 'show_logo', 'show_contacts' ) as $column ) {
			// The client-logo switch is only kept where a client logo is
			// drawn at all.
			if ( 'show_logo' === $column && ! self::co_branding() ) {
				continue;
			}
			if ( array_key_exists( $column, $values ) ) {
				$data[ $column ] = empty( $values[ $column ] ) ? 0 : 1;
			}
		}
		if ( array_key_exists( 'cover', $values ) ) {
			$file                  = '' !== (string) $values['cover']
				? $this->plugin->service( 'files' )->load( $actor, (string) $values['cover'] )
				: null;
			$data['cover_file_id'] = $file ? (int) $file['id'] : null;
		}

		$this->write( (int) $client['id'], $data );
		do_action(
			'cliezoo_audit',
			'portal_configured',
			array(
				'object_type' => 'clients',
				'object_id'   => (int) $client['id'],
			)
		);
		return $this->describe( $actor, $client );
	}

	/**
	 * Writes a configuration to one client's settings.
	 *
	 * @param int                  $client_id Client id.
	 * @param array<string, mixed> $data      Columns to write.
	 * @return void
	 */
	public function write( int $client_id, array $data ): void {
		$row = $this->settings_for( $client_id );
		$this->plugin->service( 'portal_settings' )->repository()->update( (int) $row['id'], $data );
		unset( $this->cache[ $client_id ] );
	}

	/**
	 * A client's portal as the editor and the portal itself read it.
	 *
	 * @param Actor                $actor  Who is asking.
	 * @param array<string, mixed> $client Client row.
	 * @return array<string, mixed>
	 */
	public function describe( Actor $actor, array $client ): array {
		$row      = $this->settings_for( (int) $client['id'] );
		$modules  = $this->modules( $row );
		$sections = $this->sections( $row );
		return array(
			'client'      => array(
				'uid'    => (string) $client['uid'],
				'name'   => (string) $client['name'],
				'active' => (bool) $client['portal_active'],
			),
			'modules'     => $modules,
			'sections'    => $sections,
			'notice'      => $this->notice( $row ),
			// The notice as it is written, dates and all: the editor shows a
			// notice that is not showing yet, or any more, so it can be changed.
			'notice_edit' => array(
				'title' => (string) ( $row['notice_title'] ?? '' ),
				'body'  => (string) ( $row['notice_body'] ?? '' ),
				'from'  => ! empty( $row['notice_from'] ) ? substr( (string) $row['notice_from'], 0, 10 ) : '',
				'until' => ! empty( $row['notice_until'] ) ? substr( (string) $row['notice_until'], 0, 10 ) : '',
			),
			'cover_file'  => $this->cover_ref( $row ),
			'welcome'     => (string) ( $row['welcome'] ?? '' ),
			'layout'      => (string) ( $row['layout'] ?? 'cards' ),
			'cover'       => $this->cover( $actor, $row ),
			'branding'    => array(
				'show_logo'     => self::co_branding() && (bool) ( $row['show_logo'] ?? true ),
				'show_contacts' => (bool) ( $row['show_contacts'] ?? true ),
			),
			'team'        => $this->team_of( $row ),
			'choices'     => array(
				'modules'  => $this->switchable_modules(),
				'sections' => $this->section_registry()->ids(),
			),
		);
	}

	/**
	 * The modules this client sees.
	 *
	 * @param array<string, mixed> $row Settings row.
	 * @return array<string, bool>
	 */
	public function modules( array $row ): array {
		$chosen = json_decode( (string) ( $row['modules'] ?? '' ), true );
		$out    = array();
		foreach ( $this->switchable_modules() as $module ) {
			$out[ $module ] = is_array( $chosen ) && array_key_exists( $module, $chosen )
				? (bool) $chosen[ $module ]
				: true;
		}
		return $out;
	}

	/**
	 * Section access: `view` or `edit`.
	 *
	 * @param array<string, mixed> $row Settings row.
	 * @return array<string, string>
	 */
	public function sections( array $row ): array {
		$chosen   = json_decode( (string) ( $row['sections'] ?? '' ), true );
		$out      = array();
		$defaults = $this->section_registry()->defaults();
		foreach ( $defaults as $section => $fallback ) {
			$value           = is_array( $chosen ) ? (string) ( $chosen[ $section ] ?? $fallback ) : $fallback;
			$out[ $section ] = 'edit' === $value ? 'edit' : 'view';
		}
		return $out;
	}

	/**
	 * Whether a client's portal lets them into a module, and — for writing
	 * — whether its section is theirs to add to.
	 *
	 * The switches were only ever read by the app, which hides what is
	 * off. A switch that the server does not hold is a suggestion: a client
	 * with a request module turned off could still send requests, and the
	 * team would be told about them.
	 *
	 * @param Actor  $actor  Who is asking.
	 * @param string $module Module id.
	 * @param bool   $write  Adding or changing, rather than looking.
	 * @return bool
	 */
	public function client_allows( Actor $actor, string $module, bool $write ): bool {
		$module = self::key_for( $module );
		if ( ! $actor->is_client() || ! $actor->active_client_id || ! in_array( $module, $this->switchable_modules(), true ) ) {
			return true;
		}
		$row = $this->settings_for( $actor->active_client_id );
		if ( ! ( $this->modules( $row )[ $module ] ?? true ) ) {
			return false;
		}
		if ( ! $write ) {
			return true;
		}
		$sections = $this->sections( $row );
		return ! isset( $sections[ $module ] ) || 'edit' === $sections[ $module ];
	}

	/**
	 * The notice, when there is one and it is in date.
	 *
	 * @param array<string, mixed> $row Settings row.
	 * @return array<string, string>|null
	 */
	public function notice( array $row ): ?array {
		$title = (string) ( $row['notice_title'] ?? '' );
		$body  = (string) ( $row['notice_body'] ?? '' );
		if ( '' === trim( $title . $body ) ) {
			return null;
		}
		// The days are the workspace's days: a notice until the 30th is
		// there until midnight where the agency is, not in Greenwich.
		$now  = time();
		$from = self::moment( (string) ( $row['notice_from'] ?? '' ) );
		$till = self::moment( (string) ( $row['notice_until'] ?? '' ) );
		if ( ( $from && $now < $from ) || ( $till && $now > $till ) ) {
			return null;
		}
		return array(
			'title' => $title,
			'body'  => $body,
		);
	}

	/**
	 * A stored moment, read in the workspace's time zone, as a timestamp.
	 *
	 * @param string $value Y-m-d H:i:s, or empty.
	 * @return int 0 when there is none.
	 */
	private static function moment( string $value ): int {
		if ( '' === trim( $value ) ) {
			return 0;
		}
		$at = date_create_immutable( $value, wp_timezone() );
		return $at ? $at->getTimestamp() : 0;
	}

	/**
	 * Restricts a client's modules to the ones their portal shows.
	 *
	 * @param array<int, string> $modules Active module ids.
	 * @param Actor              $actor   Actor.
	 * @return array<int, string>
	 */
	public function modules_for( array $modules, Actor $actor ): array {
		if ( ! $actor->is_client() || ! $actor->active_client_id ) {
			return $modules;
		}
		$allowed = $this->modules( $this->settings_for( $actor->active_client_id ) );
		return array_values(
			array_filter(
				$modules,
				static fn( string $module ): bool => ! array_key_exists( self::key_for( $module ), $allowed ) || $allowed[ self::key_for( $module ) ]
			)
		);
	}

	/**
	 * Adds what the portal needs to the boot payload.
	 *
	 * @param array<string, mixed> $boot Boot data.
	 * @return array<string, mixed>
	 */
	public function boot( array $boot ): array {
		$impersonating = $this->plugin->get( Impersonation::class )->banner();
		if ( $impersonating ) {
			$boot['impersonating'] = $impersonating;
		}
		$actor = $this->plugin->actor();
		if ( ! $actor->is_client() || ! $actor->active_client_id ) {
			return $boot;
		}
		$row            = $this->settings_for( $actor->active_client_id );
		$boot['portal'] = array(
			'sections' => $this->sections( $row ),
			'notice'   => $this->notice( $row ),
			'welcome'  => (string) ( $row['welcome'] ?? '' ),
			'layout'   => (string) ( $row['layout'] ?? 'cards' ),
			'contacts' => (bool) ( $row['show_contacts'] ?? true ),
			'home'     => (bool) ( $this->modules( $row )[ self::HOME ] ?? true ),
		);
		// Somebody who is a contact at more than one company can switch.
		$companies = $this->plugin->get( PortalPeople::class )->companies( $actor );
		if ( count( $companies ) > 1 ) {
			$boot['portal']['companies'] = $companies;
		}
		return $boot;
	}

	/**
	 * Modules a client could see.
	 *
	 * @return array<int, string>
	 */
	public function switchable_modules(): array {
		/**
		 * Modules a client's portal can switch on and off.
		 *
		 * @param array  $modules Module ids that have something for a client.
		 * @param Plugin $plugin  Plugin.
		 */
		$facing = (array) apply_filters( 'cliezoo_portal_modules', self::CLIENT_FACING, $this->plugin );
		$active = $this->plugin->active_modules();
		// The portal's own home is a switch too: a studio that only shares
		// files can send the client straight to them (D-0252). It is no
		// module, so nothing else is narrowed by it.
		$out = isset( $active['portal'] ) ? array( self::HOME ) : array();
		foreach ( array_map( 'strval', $facing ) as $key ) {
			if ( isset( $active[ self::module_of( $key ) ] ) && ! in_array( $key, $out, true ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * The module behind a portal switch or section. "Tasks" and "Meetings"
	 * are what a client reads; their modules are boards and calendar. Read
	 * as module ids, the two switches were never offered and the Tasks
	 * section's "view only" was never held (D-0252, D-0253, D-0265).
	 *
	 * @param string $key Switch or section key.
	 * @return string Module id.
	 */
	public static function module_of( string $key ): string {
		return self::MODULE_OF[ $key ] ?? $key;
	}

	/**
	 * The portal section a kind of record belongs to, as the app's
	 * sectionOf() reads it (boot.ts), or the kind itself.
	 *
	 * @param string $entity Entity name.
	 * @return string Section key.
	 */
	public static function section_of_entity( string $entity ): string {
		return self::SECTION_OF_ENTITY[ $entity ] ?? $entity;
	}

	/**
	 * The portal switch or section for a module id.
	 *
	 * @param string $module Module id.
	 * @return string Switch or section key.
	 */
	public static function key_for( string $module ): string {
		$key = array_search( $module, self::MODULE_OF, true );
		return false === $key ? $module : (string) $key;
	}

	/**
	 * Only modules that exist, and never the workspace's own machinery.
	 *
	 * @param array<string, mixed> $modules What was sent.
	 * @return array<string, bool>
	 */
	private function clean_modules( array $modules ): array {
		$out = array();
		foreach ( $this->switchable_modules() as $module ) {
			if ( array_key_exists( $module, $modules ) ) {
				$out[ $module ] = ! empty( $modules[ $module ] );
			}
		}
		return $out;
	}

	/**
	 * Only sections that exist, and only view or edit.
	 *
	 * @param array<string, mixed> $sections What was sent.
	 * @return array<string, string>
	 */
	private function clean_sections( array $sections ): array {
		$out = array();
		foreach ( $this->section_registry()->ids() as $section ) {
			if ( array_key_exists( $section, $sections ) ) {
				$out[ $section ] = 'edit' === (string) $sections[ $section ] ? 'edit' : 'view';
			}
		}
		return $out;
	}

	/**
	 * The people from your team this client sees.
	 *
	 * @param array<string, mixed> $row Settings row.
	 * @return array<int, array<string, string>>
	 */
	public function team_of( array $row ): array {
		$uids = json_decode( (string) ( $row['team'] ?? '' ), true );
		if ( ! is_array( $uids ) || ! $uids ) {
			return array();
		}
		$out = array();
		foreach ( array_slice( $uids, 0, 20 ) as $uid ) {
			$member = $this->plugin->service( 'members' )->repository()->find_by_uid( (string) $uid );
			// Somebody who has left is not on anybody's team: deactivated, they
			// stayed on the portal's "Your team" (D-0258).
			if ( $member && 'staff' === (string) $member['kind'] && 'active' === (string) ( $member['status'] ?? '' ) && empty( $member['deleted_at'] ) ) {
				$out[] = array(
					'uid'   => (string) $member['uid'],
					'name'  => (string) $member['name'],
					'title' => (string) ( $member['title'] ?? '' ),
				);
			}
		}
		return $out;
	}

	/**
	 * The cover image as the editor shows it: which file it is.
	 *
	 * @param array<string, mixed> $row Settings row.
	 * @return array{uid: string, label: string}|null
	 */
	private function cover_ref( array $row ): ?array {
		$file = empty( $row['cover_file_id'] ) ? null : $this->plugin->service( 'files' )->repository()->find( (int) $row['cover_file_id'] );
		return $file ? array(
			'uid'   => (string) $file['uid'],
			'label' => (string) $file['name'],
		) : null;
	}

	/**
	 * The cover image, as a link the client may open.
	 *
	 * @param Actor                $actor Who is asking.
	 * @param array<string, mixed> $row   Settings row.
	 * @return string
	 */
	public function cover( Actor $actor, array $row ): string {
		$file_id = (int) ( $row['cover_file_id'] ?? 0 );
		if ( ! $file_id ) {
			return '';
		}
		$files = $this->plugin->service( 'files' );
		$file  = $files->repository()->find( $file_id );
		// A cover is a picture like any other: signed only for somebody who
		// may see it, which is the client once the file is shared with them.
		if ( ! $file || ! empty( $file['deleted_at'] ) || ! $this->plugin->policy()->can( $actor, \Cliezoo\Platform\Permissions\Policy::VIEW, $files->entity(), $file ) ) {
			return '';
		}
		return \Cliezoo\Infrastructure\Storage\Downloads::signed_url( (string) $file['uid'], DAY_IN_SECONDS, 'cover' );
	}
}
