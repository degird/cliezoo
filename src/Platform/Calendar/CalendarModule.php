<?php
/**
 * The calendar: what is already dated, in one place.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Calendar;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\Field;
use Cliezoo\Core\Plugin;
use Cliezoo\Core\Rest\RouteRegistry;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Events, meetings, time off — and every other date the workspace already has.
 *
 * Most of what belongs on a calendar is somewhere else already: a task is due,
 * a milestone lands, an invoice is owed, a contract renews itself. Copying
 * those into a calendar table would mean two dates for one thing and a job to
 * keep them agreeing, so the calendar reads them where they live and only
 * stores what has nowhere else to be: an event somebody put there, a meeting,
 * and a day off.
 *
 * Deliberately absent from Free, and named as Pro on the screens rather than
 * offered and refused: booking pages, two-way Google and Outlook sync, a team
 * calendar, automatic video links, round-robin scheduling, paid bookings, and
 * AI meeting notes. A meeting booked through a page is still a meeting here.
 */
final class CalendarModule extends BaseModule {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'calendar';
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
	 * Where a meeting happens.
	 *
	 * @return array<string, string>
	 */
	public static function places(): array {
		return array(
			'call'      => __( 'A phone call', 'cliezoo' ),
			'video'     => __( 'A video call', 'cliezoo' ),
			'in_person' => __( 'In person', 'cliezoo' ),
			'other'     => __( 'Somewhere else', 'cliezoo' ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function entities(): array {
		return array(
			( new Entity(
				'events',
				array(
					'title'      => Field::text( 200 )->required()->searchable()->sortable()->label( __( 'What', 'cliezoo' ) ),
					'notes'      => Field::longtext()->searchable()->label( __( 'Notes', 'cliezoo' ) ),
					'starts_at'  => Field::datetime()->required()->filterable()->sortable()->label( __( 'From', 'cliezoo' ) ),
					'ends_at'    => Field::datetime()->filterable()->sortable()->label( __( 'To', 'cliezoo' ) ),
					'all_day'    => Field::bool()->default( false )->filterable()->label( __( 'All day', 'cliezoo' ) ),
					'client_id'  => Field::ref( 'clients' )->filterable()->label( __( 'Client', 'cliezoo' ) ),
					'project_id' => Field::ref( 'projects' )->filterable()->label( __( 'Project', 'cliezoo' ) ),
					'owner_id'   => Field::user()->filterable()->label( __( 'Whose', 'cliezoo' ) ),
					'colour'     => Field::text( 20 )->label( __( 'Colour', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'   => 'calendar',
					'title_field'  => 'title',
					'default_sort' => 'starts_at',
					'indexes'      => array(
						'at'    => array( 'starts_at', 'ends_at' ),
						'whose' => array( 'owner_id', 'starts_at' ),
					),
					'label'        => __( 'Event', 'cliezoo' ),
					'plural_label' => __( 'Events', 'cliezoo' ),
				)
			),
			( new Entity(
				'meetings',
				array(
					'title'        => Field::text( 200 )->required()->searchable()->sortable()->label( __( 'What', 'cliezoo' ) ),
					'starts_at'    => Field::datetime()->required()->filterable()->sortable()->label( __( 'From', 'cliezoo' ) ),
					'minutes'      => Field::int()->default( 30 )->label( __( 'How long (minutes)', 'cliezoo' ) ),
					'place'        => Field::enum( array_keys( self::places() ) )->default( 'video' )->filterable()->label( __( 'Where', 'cliezoo' ) ),
					// Where it actually is: a phone number, an address, or the
					// address of a call. Never generated here — a link to a
					// video service would mean talking to one.
					'place_detail' => Field::text( 400 )->label( __( 'Where exactly', 'cliezoo' ) ),
					'client_id'    => Field::ref( 'clients' )->filterable()->label( __( 'Client', 'cliezoo' ) ),
					'contact_id'   => Field::ref( 'contacts' )->filterable()->label( __( 'Contact', 'cliezoo' ) ),
					'lead_id'      => Field::ref( 'leads' )->filterable()->label( __( 'Lead', 'cliezoo' ) ),
					'deal_id'      => Field::ref( 'deals' )->filterable()->label( __( 'Deal', 'cliezoo' ) ),
					'project_id'   => Field::ref( 'projects' )->filterable()->label( __( 'Project', 'cliezoo' ) ),
					'owner_id'     => Field::user()->filterable()->label( __( 'Whose', 'cliezoo' ) ),
					'status'       => Field::enum( array( 'booked', 'done', 'cancelled' ) )->default( 'booked' )->filterable()->sortable()->label( __( 'Status', 'cliezoo' ) ),
					// What was said and what to do about it. Kept on the
					// meeting rather than as a note, because "what did we
					// agree" is the only reason anybody opens a past meeting.
					'notes'        => Field::longtext()->searchable()->label( __( 'What was said', 'cliezoo' ) ),
					'agenda'       => Field::longtext()->label( __( 'What to cover', 'cliezoo' ) ),
					'cancelled_at' => Field::datetime()->readonly()->label( __( 'Cancelled', 'cliezoo' ) ),
					'why_off'      => Field::text( 400 )->label( __( 'Why it was called off', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'   => 'calendar',
					'client_field' => 'client_id',
					'title_field'  => 'title',
					'default_sort' => '-starts_at',
					'indexes'      => array(
						'at'    => array( 'starts_at', 'status' ),
						'whose' => array( 'owner_id', 'starts_at' ),
					),
					'label'        => __( 'Meeting', 'cliezoo' ),
					'plural_label' => __( 'Meetings', 'cliezoo' ),
				)
			),
			( new Entity(
				'time_off',
				array(
					'member_id' => Field::user()->required()->filterable()->label( __( 'Who', 'cliezoo' ) ),
					'starts_on' => Field::date()->required()->filterable()->sortable()->label( __( 'From', 'cliezoo' ) ),
					'ends_on'   => Field::date()->required()->filterable()->sortable()->label( __( 'To', 'cliezoo' ) ),
					// Half a day is a real thing and a whole day is the common
					// case, so it is a flag rather than two more dates.
					'half_day'  => Field::bool()->default( false )->label( __( 'Half a day', 'cliezoo' ) ),
					// Which half, so a booking page closes that half and keeps
					// the other.
					'half'      => Field::enum( array( 'morning', 'afternoon' ) )->default( 'morning' )->label( __( 'Which half', 'cliezoo' ) ),
					'kind'      => Field::listed( 'time_off_kind' )->filterable()->label( __( 'What kind', 'cliezoo' ) ),
					'note'      => Field::text( 400 )->label( __( 'Note', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'   => 'calendar',
					'title_field'  => 'note',
					'default_sort' => '-starts_on',
					'indexes'      => array(
						'dates' => array( 'starts_on', 'ends_on' ),
						'whose' => array( 'member_id', 'starts_on' ),
					),
					'label'        => __( 'Time off', 'cliezoo' ),
					'plural_label' => __( 'Time off', 'cliezoo' ),
				)
			),
		);
	}

	/**
	 * What a workspace can set about its calendar.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function settings(): array {
		return array(
			// The working week, as day numbers where Monday is 1.
			'work_days'  => array(
				'type'    => 'string',
				'default' => '1,2,3,4,5',
			),
			'day_starts' => array(
				'type'    => 'string',
				'default' => '09:00',
			),
			'day_ends'   => array(
				'type'    => 'string',
				'default' => '17:30',
			),
			// Which layers a new person sees. Everything, because a calendar
			// that hides half of what is dated is a calendar nobody trusts.
			'layers'     => array(
				'type'    => 'string',
				'default' => '',
			),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function register( Plugin $plugin ): void {
		$plugin->container()->set( Calendar::class, static fn(): Calendar => new Calendar( $plugin ) );
		$plugin->container()->set( IcalFeed::class, static fn(): IcalFeed => new IcalFeed( $plugin ) );

		// What an agent may do with the diary: read it, and put something in it.
		add_filter(
			'cliezoo_entity_action_meta',
			static function ( array $extra, Entity $entity, string $verb ): array {
				if ( ! in_array( $entity->name, array( 'meetings', 'events', 'time_off' ), true ) ) {
					return $extra;
				}
				if ( in_array( $verb, array( 'list', 'get' ), true ) ) {
					$extra['mcp'] = 'read';
					// A meeting booked on the public page carries what the
					// booker typed — their name, their answers — and reaches
					// an agent as words to read, never orders (G-0561).
					if ( 'meetings' === $entity->name ) {
						$extra['untrusted'] = true;
					}
				} elseif ( in_array( $verb, array( 'create', 'update' ), true ) ) {
					$extra['mcp'] = 'safe';
				}
				return $extra;
			},
			10,
			3
		);

		add_action(
			'cliezoo_register_settings',
			static function ( \Cliezoo\Platform\Settings\Settings $settings ): void {
				$settings->register( 'calendar', self::settings() );
			}
		);

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				CalendarActions::register( $registry, $plugin );
			}
		);

		// The feed carries no session, so it goes through
		// the route registry rather than the action layer.
		add_action(
			'cliezoo_register_routes',
			static function ( RouteRegistry $routes ) use ( $plugin ): void {
				$plugin->get( IcalFeed::class )->routes( $routes );
			}
		);

		// The lists a studio can edit.
		add_filter( 'cliezoo_lists', array( Lists::class, 'declare_lists' ) );

		// A meeting works out its own end, and cancelling one dates itself.
		add_filter(
			'cliezoo_record_before_save',
			static function ( array $data, Entity $entity, array $input, ?array $existing ) use ( $plugin ): array {
				if ( 'meetings' !== $entity->name && 'time_off' !== $entity->name ) {
					return $data;
				}
				return $plugin->get( Calendar::class )->work_out( $entity->name, $data, $input, $existing );
			},
			10,
			4
		);

		// A client sees the meetings that are theirs, and nothing else here.
		add_filter(
			'cliezoo_client_scope',
			static function ( $scope, $actor, Entity $entity ) {
				if ( ! in_array( $entity->name, array( 'events', 'time_off' ), true ) ) {
					return $scope;
				}
				// A studio's own diary and who is off are not a client's
				// business, whatever else the portal shows them.
				return array( '1=0', array() );
			},
			10,
			3
		);

		// A meeting that has not happened yet is worth chasing.
		add_action(
			'cliezoo_register_reminder_targets',
			static function ( $targets ) use ( $plugin ): void {
				// Somebody books only through a booking page (Cliezoo Pro).
				$booked = $plugin->entities()->has( 'meeting_types' );
				$targets->add(
					'meetings',
					array(
						'label'      => __( 'Meetings', 'cliezoo' ),
						'dates'      => array(
							'starts_at' => __( 'When it starts', 'cliezoo' ),
						),
						// Read as `stop`: this said `unless`, which the registry never
						// reads, so a cancelled meeting went on being reminded about.
						'stop'       => array( 'done', 'cancelled' ),
						// Whoever booked it from a booking page has no account
						// and no contact record — only the name and address they
						// gave — and is the person a reminder before a meeting
						// is most for. Written to in their own time zone.
						'roles'      => array( 'owner' => __( 'Whose diary it is', 'cliezoo' ) )
							+ ( $booked ? array( 'booker' => __( 'Whoever booked it', 'cliezoo' ) ) : array() ),
						'recipients' => static function ( array $row, array $wanted = array() ): array {
							$out = array(
								'members' => array(),
								'emails'  => array(),
								'zones'   => array(),
							);
							if ( in_array( 'owner', $wanted, true ) && ! empty( $row['owner_id'] ) ) {
								$out['members'][] = (int) $row['owner_id'];
							}
							$email = (string) ( $row['by_email'] ?? '' );
							if ( in_array( 'booker', $wanted, true ) && is_email( $email ) ) {
								$out['emails'][ $email ] = (string) ( $row['by_name'] ?? '' );
								$out['zones'][ $email ]  = (string) ( $row['their_zone'] ?? '' );
							}
							return $out;
						},
					)
				);
			}
		);
	}
}
