<?php
/**
 * The calendar as a feed another calendar can read.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Calendar;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Core\Rest\RouteRegistry;
use Cliezoo\Platform\Members\Members;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Records\PublicLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A read-only feed of one person's dates, at a link only they have.
 *
 * Read-only on purpose. Two-way sync with Google or Outlook is Pro and needs an
 * account connection; a feed needs nothing, works in every calendar ever made,
 * and cannot change anything here — which is the right trade for something whose
 * address, once handed to a phone, is out of anybody's hands.
 *
 * The link is the credential, so it is revocable like every other public link
 * and carries nothing but one person's own dates.
 */
final class IcalFeed {

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin it reads its services from.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * The feed route.
	 *
	 * @param RouteRegistry $routes Routes.
	 * @return void
	 */
	public function routes( RouteRegistry $routes ): void {
		$routes->add(
			'/public/calendar.ics',
			array(
				'methods'             => 'GET',
				// The token is the credential, resolved through the link layer
				// like every other public address.
				'permission_callback' => '__return_true',
				'callback'            => function ( \WP_REST_Request $request ) {
					return $this->serve( (string) $request->get_param( 'token' ) );
				},
			)
		);
	}

	/**
	 * The address of somebody's own feed, made the first time it is asked for.
	 *
	 * @param Actor $actor Whose feed.
	 * @return string
	 */
	public function link( Actor $actor ): string {
		$links  = $this->plugin->get( PublicLinks::class );
		$member = $this->plugin->service( 'members' )->repository()->first(
			array( 'user_id' => $actor->user_id )
		);
		if ( ! is_array( $member ) ) {
			return '';
		}

		// A feed's token has to come back in full to be put in an address, and
		// only create() hands one over — so an existing feed is revoked and a
		// fresh one made rather than pretending the old token can be read back.
		// for_record() is the list of links itself.
		foreach ( $links->for_record( $actor, 'members', (string) $member['uid'] ) as $one ) {
			if ( is_array( $one ) && 'calendar' === ( $one['purpose'] ?? '' ) && 'revoked' !== ( $one['status'] ?? '' ) ) {
				$links->revoke( $actor, (string) $one['uid'] );
			}
		}

		$made = $links->create(
			$actor,
			array(
				'object_type' => 'members',
				'uid'         => (string) $member['uid'],
				'purpose'     => 'calendar',
			)
		);

		return add_query_arg(
			'token',
			(string) ( $made['token'] ?? '' ),
			rest_url( 'cliezoo/v1/public/calendar.ics' )
		);
	}

	/**
	 * Serves the feed.
	 *
	 * @param string $token The link's token.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function serve( string $token ) {
		// A bad or revoked token is a 404, not an exception: this route is
		// reachable by anybody, so every way in has to end in an answer.
		try {
			$said = $this->plugin->get( PublicLinks::class )->resolve( $token, '', 'calendar' );
		} catch ( ActionError $error ) {
			return $error->to_wp_error();
		}
		if ( 'members' !== (string) ( $said['object_type'] ?? '' ) ) {
			return new \WP_Error( 'cliezoo_not_found', __( 'This feed is not available.', 'cliezoo' ), array( 'status' => 404 ) );
		}
		$member = $this->plugin->service( 'members' )->repository()->find( (int) $said['object_id'] );
		if ( ! is_array( $member ) ) {
			return new \WP_Error( 'cliezoo_not_found', __( 'This feed is not available.', 'cliezoo' ), array( 'status' => 404 ) );
		}

		// Read as the person whose feed it is, so the feed can never carry a
		// date they could not see in the app.
		$actor = $this->plugin->get( Members::class )->actor_for( (int) $member['user_id'] );

		$said = $this->plugin->get( Calendar::class )->between(
			$actor,
			array(
				'from' => gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS ),
				'to'   => gmdate( 'Y-m-d', time() + 180 * DAY_IN_SECONDS ),
				'mine' => true,
			)
		);

		$body = self::as_ical( (array) $said['entries'] );

		$response = new \WP_REST_Response( $body, 200 );
		$response->header( 'Content-Type', 'text/calendar; charset=utf-8' );
		$response->header( 'Content-Disposition', 'inline; filename="cliezoo.ics"' );
		// The calendar itself, not this API's JSON: the REST server encoded
		// the string, so a calendar app was handed "BEGIN:VCALENDAR\r\n…"
		// in quotes, with every line break written out, and read nothing.
		add_filter(
			'rest_pre_serve_request',
			static function ( $served, $result ) use ( $body ) {
				if ( $served || ! $result instanceof \WP_REST_Response || $result->get_data() !== $body ) {
					return $served;
				}
				echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- An iCalendar document built and escaped by as_ical(), sent as text/calendar.
				return true;
			},
			10,
			2
		);
		return $response;
	}

	/**
	 * The entries as an iCalendar document.
	 *
	 * @param array<int, array<string, mixed>> $entries What is on the calendar.
	 * @return string
	 */
	public static function as_ical( array $entries ): string {
		$site = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$out  = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Cliezoo//Calendar//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'X-WR-CALNAME:' . self::escape( (string) get_bloginfo( 'name' ) ),
		);

		foreach ( $entries as $one ) {
			$at = strtotime( (string) $one['at'] . ' UTC' );
			if ( ! $at ) {
				continue;
			}
			$all = ! empty( $one['all_day'] );
			// No end is no end: strtotime( ' UTC' ) is now, so a task due on
			// the 5th ran in the feed until tomorrow.
			$until = (string) ( $one['until'] ?? '' );
			$to    = '' !== $until ? strtotime( $until . ' UTC' ) : false;

			$out[] = 'BEGIN:VEVENT';
			$out[] = 'UID:' . self::escape(
				(string) ( $one['type'] ?? 'entry' ) . '-' . (string) ( $one['uid'] ?? (string) $at ) . '@' . $site
			);
			$out[] = 'DTSTAMP:' . gmdate( 'Ymd\THis\Z' );
			if ( $all ) {
				// A whole day is a date, and its end is the next day: an
				// all-day event that ends on its own start day shows as
				// nothing in most calendars.
				$out[] = 'DTSTART;VALUE=DATE:' . gmdate( 'Ymd', $at );
				$out[] = 'DTEND;VALUE=DATE:' . gmdate( 'Ymd', ( $to ? $to : $at ) + DAY_IN_SECONDS );
			} else {
				$out[] = 'DTSTART:' . gmdate( 'Ymd\THis\Z', $at );
				$out[] = 'DTEND:' . gmdate( 'Ymd\THis\Z', $to ? $to : $at + HOUR_IN_SECONDS );
			}
			$out[] = 'SUMMARY:' . self::escape( (string) ( $one['title'] ?? '' ) );
			if ( 'cancelled' === (string) ( $one['status'] ?? '' ) ) {
				$out[] = 'STATUS:CANCELLED';
			}
			$out[] = 'END:VEVENT';
		}

		$out[] = 'END:VCALENDAR';

		// Folded at 75 octets, as the format asks, because a calendar that
		// reads long lines is not every calendar.
		return implode( "\r\n", array_map( array( self::class, 'fold' ), $out ) ) . "\r\n";
	}

	/**
	 * Escapes a value for iCalendar.
	 *
	 * @param string $said The value.
	 * @return string
	 */
	private static function escape( string $said ): string {
		$said = str_replace( array( '\\', ';', ',' ), array( '\\\\', '\\;', '\\,' ), $said );
		return str_replace( array( "\r\n", "\n", "\r" ), '\\n', $said );
	}

	/**
	 * Folds one line to 75 octets.
	 *
	 * @param string $line The line.
	 * @return string
	 */
	private static function fold( string $line ): string {
		if ( strlen( $line ) <= 75 ) {
			return $line;
		}
		$out  = substr( $line, 0, 75 );
		$rest = substr( $line, 75 );
		while ( '' !== $rest ) {
			$out .= "\r\n " . substr( $rest, 0, 74 );
			$rest = substr( $rest, 74 );
		}
		return $out;
	}
}
