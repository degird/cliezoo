<?php
/**
 * Running a timer, what an hour is worth, and turning hours into a bill.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Time;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * Everything that happens to an hour between being worked and being paid
 * for.
 *
 * Two rules run through all of it. An entry's amount is never typed: it is
 * the duration times the rate, worked out here on the way in to every
 * write. And what an hour is worth is decided once, when the entry is
 * saved, and then kept — because a studio that raises its rates in March
 * has not made February's work more expensive, and an invoice already sent
 * must not disagree with the entries behind it.
 */
final class Timesheet {

	/**
	 * Whether a timer is being switched by start(), which stops the one
	 * running itself.
	 *
	 * @var bool
	 */
	public static bool $switching = false;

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
	 * The entry somebody has running, or null.
	 *
	 * A running timer is an entry with a start and no end. There is no
	 * separate "timer state" anywhere, because two places that both think
	 * they know whether a timer is running will eventually disagree.
	 *
	 * @param int $member The member's row id.
	 * @return array<string, mixed>|null
	 */
	public function running( int $member ): ?array {
		$rows = $this->all_running( $member );
		return $rows ? (array) $rows[0] : null;
	}

	/**
	 * Every entry of theirs with no end on it.
	 *
	 * There should only ever be one. More than one is a state nothing in
	 * the product creates and everything in it should recover from — a row
	 * from before the rule, a crash between two writes — so stopping
	 * closes all of them rather than leaving a timer running that nobody
	 * can see in order to stop it.
	 *
	 * @param int $member The member's row id.
	 * @return array<int, array<string, mixed>> Newest first.
	 */
	private function all_running( int $member ): array {
		return $this->plugin->service( 'time_entries' )->repository()->where(
			array(
				'member_id' => $member,
				'ended_at'  => null,
			),
			'-id',
			20
		);
	}

	/**
	 * Starts a timer, stopping whatever was running.
	 *
	 * Somebody who starts a second timer has switched tasks; they have not
	 * begun working twice. So the first is stopped rather than refused —
	 * refusing would mean the minutes after the switch belong to the old
	 * task, which is the one thing that is certainly wrong.
	 *
	 * @param Actor                $actor Who is starting it.
	 * @param array<string, mixed> $in    client, project, task, title, service, billable, member.
	 * @return array<string, mixed> The running entry, and what it stopped.
	 * @throws ActionError When the actor is not a member, or may not log for somebody else.
	 */
	public function start( Actor $actor, array $in ): array {
		$member = $this->whose( $actor, $in );
		/**
		 * Whether a timer may start for somebody today. Asked before the one
		 * running is stopped, so a refusal leaves things as they were.
		 *
		 * @param true|string $allowed True, or why not.
		 * @param int         $member  Member row id.
		 * @param string      $day     The day it would count on (Y-m-d).
		 * @param Actor       $actor   Who is starting it.
		 */
		$allowed = apply_filters( 'cliezoo_time_can_start', true, $member, current_time( 'Y-m-d' ), $actor );
		if ( true !== $allowed ) {
			throw ActionError::conflict( is_string( $allowed ) && '' !== $allowed ? $allowed : __( 'A timer cannot start now.', 'cliezoo' ) );
		}
		$service = $this->plugin->service( 'time_entries' );
		$wanted  = array(
			'member'     => $this->uid_of( 'members', $member ),
			'client'     => (string) ( $in['client'] ?? '' ),
			'project'    => (string) ( $in['project'] ?? '' ),
			'task'       => (string) ( $in['task'] ?? '' ),
			'service'    => (string) ( $in['service'] ?? '' ),
			'title'      => (string) ( $in['title'] ?? '' ),
			'spent_on'   => current_time( 'Y-m-d' ),
			'started_at' => gmdate( 'c' ),
			'billable'   => $this->billable( $in ),
			'minutes'    => 0,
		);
		// The new one is checked as the record would check it before the
		// one running is stopped: refused afterwards (a project not theirs
		// to see, say), the old one had stopped and nothing ran.
		// Starting is switching: the one running is stopped here, so the
		// one-running-timer rule on a plain create does not apply (G-0278).
		self::$switching = true;
		try {
			$service->would_accept( $actor, $wanted );

			$stopped = null;
			foreach ( $this->all_running( $member ) as $before ) {
				$closed  = $this->close( (array) $before );
				$stopped = $stopped ? $stopped : $closed;
			}

			$entry = $service->create( $actor, $wanted );
		} finally {
			self::$switching = false;
		}

		return array(
			'entry'   => $entry,
			'stopped' => $this->shown( $actor, $stopped ),
		);
	}

	/**
	 * Writes down time already spent, as a draft.
	 *
	 * A draft whoever did the work still submits: what an agent or a
	 * manager writes about somebody's day is a suggestion until that person
	 * puts it forward as theirs.
	 *
	 * @param Actor                $actor Who is writing it.
	 * @param array<string, mixed> $in    minutes, spent_on, client, project, task, service, title, notes, billable, member.
	 * @return array<string, mixed> The entry.
	 * @throws ActionError When the minutes or the day make no sense, or the actor may not log for that person.
	 */
	public function log( Actor $actor, array $in ): array {
		$minutes = (int) ( $in['minutes'] ?? 0 );
		if ( $minutes < 1 || $minutes > 1440 ) {
			throw ActionError::validation( __( 'Give the time as minutes, between one and a whole day.', 'cliezoo' ) );
		}
		$day = (string) ( $in['spent_on'] ?? '' );
		$day = '' === $day ? current_time( 'Y-m-d' ) : $day;
		// A day that is not on the calendar (the 30th of February) was saved
		// as 0000-00-00: only its shape was checked.
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $day, $parts ) || ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) || $day > current_time( 'Y-m-d' ) ) {
			throw ActionError::validation( __( 'Time is written for a day that has already come.', 'cliezoo' ) );
		}
		$member = $this->whose( $actor, $in );

		return $this->plugin->service( 'time_entries' )->create(
			$actor,
			array(
				'member'      => $this->uid_of( 'members', $member ),
				'client'      => (string) ( $in['client'] ?? '' ),
				'project'     => (string) ( $in['project'] ?? '' ),
				'task'        => (string) ( $in['task'] ?? '' ),
				'service'     => (string) ( $in['service'] ?? '' ),
				'title'       => (string) ( $in['title'] ?? '' ),
				'description' => (string) ( $in['notes'] ?? '' ),
				'spent_on'    => $day,
				'minutes'     => $minutes,
				'billable'    => $this->billable( $in ),
				'status'      => 'draft',
			)
		);
	}

	/**
	 * An entry as the API sends it: what the timer routes answered with was
	 * the stored row, internal ids and every rate and cost on it, to people
	 * the same entry read through its own route hides them from.
	 *
	 * @param Actor                     $actor Who asked.
	 * @param array<string, mixed>|null $row   The stored row.
	 * @return array<string, mixed>|null
	 */
	private function shown( Actor $actor, ?array $row ): ?array {
		return $row ? $this->plugin->service( 'time_entries' )->present( $actor, $row ) : null;
	}

	/**
	 * Stops whatever is running.
	 *
	 * @param Actor                $actor Who is stopping it.
	 * @param array<string, mixed> $in    member, where a manager is stopping somebody else's.
	 * @return array<string, mixed> The entry, or nothing running.
	 * @throws ActionError When the actor is not a member.
	 */
	public function stop( Actor $actor, array $in = array() ): array {
		$member = $this->whose( $actor, $in );
		$entry  = null;
		foreach ( $this->all_running( $member ) as $one ) {
			$closed = $this->close( (array) $one );
			$entry  = $entry ? $entry : $closed;
		}
		return array(
			'running' => null,
			'entry'   => $this->shown( $actor, $entry ),
		);
	}

	/**
	 * Pauses what is running: the clock stands still until it is picked up
	 * again (D-0001).
	 *
	 * @param Actor                $actor Who is pausing it.
	 * @param array<string, mixed> $in    member, where a manager pauses somebody else's.
	 * @return array<string, mixed> The entry, or nothing running.
	 * @throws ActionError When the actor is not a member.
	 */
	public function pause( Actor $actor, array $in = array() ): array {
		$entry = $this->running( $this->whose( $actor, $in ) );
		if ( ! $entry ) {
			return array( 'entry' => null );
		}
		if ( empty( $entry['paused_at'] ) ) {
			$this->plugin->service( 'time_entries' )->repository()->update( (int) $entry['id'], array( 'paused_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		}
		return array( 'entry' => $this->shown( $actor, $this->plugin->service( 'time_entries' )->repository()->find( (int) $entry['id'] ) ) );
	}

	/**
	 * Picks a paused timer up again, counting from now.
	 *
	 * @param Actor                $actor Who is resuming it.
	 * @param array<string, mixed> $in    member, where a manager resumes somebody else's.
	 * @return array<string, mixed> The entry, or nothing running.
	 * @throws ActionError When the actor is not a member.
	 */
	public function resume( Actor $actor, array $in = array() ): array {
		$entry = $this->running( $this->whose( $actor, $in ) );
		if ( ! $entry ) {
			return array( 'entry' => null );
		}
		if ( ! empty( $entry['paused_at'] ) ) {
			$this->plugin->service( 'time_entries' )->repository()->update(
				(int) $entry['id'],
				array(
					'paused_seconds' => self::paused_for( $entry ),
					'paused_at'      => null,
				)
			);
		}
		return array( 'entry' => $this->shown( $actor, $this->plugin->service( 'time_entries' )->repository()->find( (int) $entry['id'] ) ) );
	}

	/**
	 * How long an entry has stood still, a pause still going included.
	 *
	 * @param array<string, mixed> $entry The entry.
	 * @return int Seconds.
	 */
	private static function paused_for( array $entry ): int {
		$paused = (int) ( $entry['paused_seconds'] ?? 0 );
		if ( ! empty( $entry['paused_at'] ) ) {
			$since   = strtotime( (string) $entry['paused_at'] . ' UTC' );
			$paused += $since ? max( 0, time() - $since ) : 0;
		}
		return $paused;
	}

	/**
	 * Writes the end on a running entry and works out its minutes.
	 *
	 * @param array<string, mixed> $entry The running entry.
	 * @return array<string, mixed> What it became.
	 */
	private function close( array $entry ): array {
		$service = $this->plugin->service( 'time_entries' );
		$started = strtotime( (string) $entry['started_at'] . ' UTC' );
		$started = $started ? $started : time();
		// The time it stood still was not work (D-0001).
		$paused = self::paused_for( $entry );
		$ran    = max( 0, time() - $started - $paused );

		// A timer left running overnight did not record a night's work.
		// Capping it is a guess, but it is a guess in the honest
		// direction, and the entry says so.
		$cap     = TimeModule::cap_hours() * HOUR_IN_SECONDS;
		$capped  = $ran > $cap;
		$seconds = $capped ? $cap : $ran;

		$fields = array(
			'ended_at'       => gmdate( 'Y-m-d H:i:s', $started + $paused + $seconds ),
			'paused_at'      => null,
			'paused_seconds' => $paused,
			// Rounded to the nearest minute, and never to nothing: a
			// timer somebody started and stopped did happen.
			'minutes'        => max( 1, (int) round( $seconds / 60 ) ),
		);
		if ( $capped ) {
			$fields['description'] = trim(
				(string) ( $entry['description'] ?? '' ) . "\n" . sprintf(
					/* translators: %d: a number of hours. */
					__( 'The timer ran past %d hours and was stopped there.', 'cliezoo' ),
					TimeModule::cap_hours()
				)
			);
			// And its person decides what it really was.
			$fields['capped'] = 1;
		}
		$service->repository()->update( (int) $entry['id'], $this->settle( $fields, $entry ) );
		return (array) $service->repository()->find( (int) $entry['id'] );
	}

	/**
	 * Stops any timer that has been running longer than the cap.
	 *
	 * Run by the scheduler, because a laptop shut on Friday will not stop
	 * its own timer, and an entry that says somebody worked the weekend is
	 * worse than a short one.
	 *
	 * @return int How many were stopped.
	 */
	public function stop_the_forgotten(): int {
		$stale   = time() - TimeModule::cap_hours() * HOUR_IN_SECONDS;
		$stopped = 0;
		$running = $this->plugin->service( 'time_entries' )->repository()->where(
			array( 'ended_at' => null ),
			'id',
			200
		);
		foreach ( $running as $row ) {
			$began = strtotime( (string) ( $row['started_at'] ?? '' ) . ' UTC' );
			if ( $began && $began < $stale ) {
				$this->close( (array) $row );
				++$stopped;
			}
		}
		return $stopped;
	}

	/**
	 * This person's timers that were stopped at the cap and not yet looked
	 * at (G-0277).
	 *
	 * @param Actor $actor Who is asking.
	 * @return array<int, array<string, mixed>>
	 */
	public function capped( Actor $actor ): array {
		if ( ! $actor->member_id ) {
			return array();
		}
		$service = $this->plugin->service( 'time_entries' );
		return array_map(
			static fn( array $row ): array => $service->present( $actor, $row ),
			$service->repository()->where(
				array(
					'member_id' => $actor->member_id,
					'capped'    => 1,
				),
				'-id',
				20
			)
		);
	}

	/**
	 * What a capped timer really was: kept as it is, trimmed to what was
	 * worked, or thrown away.
	 *
	 * @param Actor  $actor    Its person.
	 * @param string $uid      The entry.
	 * @param string $decision keep, trim or discard.
	 * @param int    $minutes  For a trim, what was worked.
	 * @return array<string, mixed>
	 * @throws ActionError When it is not theirs to decide, or the minutes make no sense.
	 */
	public function settle_capped( Actor $actor, string $uid, string $decision, int $minutes = 0 ): array {
		$service = $this->plugin->service( 'time_entries' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );
		if ( (int) $row['member_id'] !== (int) $actor->member_id || empty( $row['capped'] ) ) {
			throw ActionError::forbidden();
		}
		if ( 'discard' === $decision ) {
			$service->trash( $actor, $uid );
			return array( 'discarded' => true );
		}
		$fields = array( 'capped' => 0 );
		if ( 'trim' === $decision ) {
			if ( $minutes < 1 || $minutes >= (int) $row['minutes'] ) {
				throw ActionError::validation( __( 'Trim it to less than it ran, and to at least a minute.', 'cliezoo' ) );
			}
			$start             = strtotime( (string) $row['started_at'] . ' UTC' );
			$fields['minutes'] = $minutes;
			if ( $start ) {
				$fields['ended_at'] = gmdate( 'Y-m-d H:i:s', $start + (int) ( $row['paused_seconds'] ?? 0 ) + $minutes * MINUTE_IN_SECONDS );
			}
		}
		$service->repository()->update( (int) $row['id'], $this->settle( $fields, $row ) );
		return $service->present( $actor, (array) $service->repository()->find( (int) $row['id'] ) );
	}

	/**
	 * Works out an entry's minutes, rate and amount on the way in.
	 *
	 * The one place any of them is decided. A duration typed, a start and
	 * end typed, a rate left empty — all of them end up here, so an entry
	 * cannot be saved with an amount that disagrees with itself.
	 *
	 * @param array<string, mixed>      $data     The columns about to be written.
	 * @param array<string, mixed>|null $existing The row as it is, on an update.
	 * @return array<string, mixed>
	 * @throws ActionError When the entry belongs to nobody.
	 */
	public function settle( array $data, ?array $existing = null ): array {
		$was = $existing ? $existing : array();
		$now = array_merge( $was, $data );

		// Nobody's hours are nobody's. The field is not required on the
		// way in — it is filled in for you — but an entry that got this
		// far without one would be time no report could ever attribute.
		if ( empty( $now['member_id'] ) ) {
			throw ActionError::validation(
				__( 'Time has to belong to somebody.', 'cliezoo' )
			);
		}

		// A start and an end say the duration; nothing else has to.
		if ( ! empty( $now['started_at'] ) && ! empty( $now['ended_at'] )
			&& ( array_key_exists( 'started_at', $data ) || array_key_exists( 'ended_at', $data ) ) ) {
			$from = strtotime( (string) $now['started_at'] . ' UTC' );
			$to   = strtotime( (string) $now['ended_at'] . ' UTC' );
			if ( $from && $to && $to > $from ) {
				// Less the time it stood still (D-0001).
				$still           = (int) ( $now['paused_seconds'] ?? 0 );
				$data['minutes'] = max( 1, (int) round( max( 0, $to - $from - $still ) / 60 ) );
			}
		}

		$minutes         = (int) ( $data['minutes'] ?? $now['minutes'] ?? 0 );
		$data['minutes'] = max( 0, $minutes );

		$currency = (string) ( $now['currency'] ?? '' );
		if ( '' === $currency ) {
			$currency         = $this->currency_for( $now );
			$data['currency'] = $currency;
		}

		// A rate nobody typed is looked up once, here, and then it is the
		// entry's own. Looking it up again later would let a rate change
		// rewrite what a client was already told.
		$rate = $now['rate'] ?? null;
		if ( null === $rate || '' === $rate || ( 0 === (int) $rate && ! array_key_exists( 'rate', $data ) ) ) {
			$rate         = $this->rate_for( $now, $currency );
			$data['rate'] = $rate;
		}

		$billable = array_key_exists( 'billable', $now ) ? (bool) $now['billable'] : true;
		// Minutes times a rate per hour, rounded once, at the end.
		$data['amount'] = $billable
			? (int) round( (int) $rate * $data['minutes'] / 60 )
			: 0;

		/**
		 * An entry's columns once its minutes, rate and amount are decided,
		 * for anything worked out from them (what the hour cost, in Pro).
		 * Every write goes through here, a stopped timer included.
		 *
		 * @param array<string, mixed> $data The columns about to be written.
		 * @param array<string, mixed> $now  The entry as it will be.
		 */
		return (array) apply_filters( 'cliezoo_time_entry_settled', $data, array_merge( $now, $data ) );
	}

	/**
	 * Whether new time is billable: what the person said, else what its task
	 * says (a task nobody pays for was billed when its timer ran), else what
	 * the studio set new time to be.
	 *
	 * @param array<string, mixed> $in What was sent; `task` is a uid.
	 * @return bool
	 */
	private function billable( array $in ): bool {
		if ( array_key_exists( 'billable', $in ) ) {
			return (bool) $in['billable'];
		}
		$first = (bool) $this->plugin->settings()->get( 'time', 'billable_first', true );
		$uid   = (string) ( $in['task'] ?? '' );
		if ( '' === $uid || ! $this->plugin->entities()->has( 'tasks' ) ) {
			return $first;
		}
		$task = $this->plugin->service( 'tasks' )->repository()->find_by_uid( $uid );
		return ! is_array( $task ) || ! array_key_exists( 'billable', $task ) || (bool) $task['billable'];
	}

	/**
	 * What an hour of this work is worth, the first time it is asked.
	 *
	 * Free looks in four places, nearest first: the service on the entry,
	 * the person’s rate on this project, the project’s own rate, and what
	 * the workspace charges by default. The rest of the hierarchy — a rate
	 * per task, per client and a person’s own default — is Pro; this is the
	 * seam it hangs on.
	 *
	 * @param array<string, mixed> $entry    The entry as it will be.
	 * @param string               $currency The currency it is in.
	 * @return int In minor units, per hour.
	 */
	public function rate_for( array $entry, string $currency ): int {
		/**
		 * What an hour is worth, before Free looks for itself.
		 *
		 * @param int|null             $rate     The rate, or null to carry on looking.
		 * @param array<string, mixed> $entry    The entry.
		 * @param string               $currency The currency.
		 */
		$given = apply_filters( 'cliezoo_time_rate', null, $entry, $currency );
		if ( null !== $given ) {
			return (int) $given;
		}

		$service = (int) ( $entry['service_id'] ?? 0 );
		// The service's own price, in its own currency, is the one most
		// services have and the one this used to skip: only a price set for
		// another currency was read, so an hourly service priced in the
		// studio's currency billed at the project's rate instead.
		if ( $service > 0 && $this->plugin->entities()->has( 'products' ) ) {
			$product = $this->plugin->service( 'products' )->repository()->find( $service );
			$own     = (string) ( $product['currency'] ?? '' );
			if ( '' === $own ) {
				$own = (string) $this->plugin->settings()->get( 'workspace', 'currency', 'USD' );
			}
			if ( $product && $own === $currency && (int) ( $product['price'] ?? 0 ) > 0 ) {
				return (int) $product['price'];
			}
		}
		if ( $service > 0 && $this->plugin->entities()->has( 'product_prices' ) ) {
			$price = $this->plugin->service( 'product_prices' )->repository()->first(
				array(
					'product_id' => $service,
					'currency'   => $currency,
				)
			);
			if ( $price && (int) $price['price'] > 0 ) {
				return (int) $price['price'];
			}
		}

		$project = (int) ( $entry['project_id'] ?? 0 );
		$member  = (int) ( $entry['member_id'] ?? 0 );
		if ( $project > 0 && $member > 0 ) {
			// The person's rate on this project, which the team panel has
			// always asked for and nothing read: their hours went out at the
			// project's rate whatever it said.
			$seat = $this->plugin->service( 'project_members' )->repository()->first(
				array(
					'project_id' => $project,
					'member_id'  => $member,
				)
			);
			if ( $seat && (int) ( $seat['bill_rate'] ?? 0 ) > 0 && in_array( (string) ( $seat['currency'] ?? '' ), array( '', $currency ), true ) ) {
				return (int) $seat['bill_rate'];
			}
		}
		if ( $project > 0 ) {
			$row = $this->plugin->service( 'projects' )->repository()->find( $project );
			if ( $row && (int) ( $row['bill_rate'] ?? 0 ) > 0 ) {
				return (int) $row['bill_rate'];
			}
		}

		return (int) $this->plugin->settings()->get( 'time', 'default_rate', 0 );
	}

	/**
	 * Which currency an entry is in.
	 *
	 * @param array<string, mixed> $entry The entry.
	 * @return string
	 */
	private function currency_for( array $entry ): string {
		$project = (int) ( $entry['project_id'] ?? 0 );
		if ( $project > 0 ) {
			$row = $this->plugin->service( 'projects' )->repository()->find( $project );
			if ( $row && ! empty( $row['currency'] ) ) {
				return (string) $row['currency'];
			}
		}
		$client = (int) ( $entry['client_id'] ?? 0 );
		if ( $client > 0 ) {
			$row = $this->plugin->service( 'clients' )->repository()->find( $client );
			if ( $row && ! empty( $row['currency'] ) ) {
				return (string) $row['currency'];
			}
		}
		return (string) $this->plugin->settings()->get( 'workspace', 'currency', 'USD' );
	}

	/**
	 * An entry that has been billed is closed to changes.
	 *
	 * The client has been told what it says, so changing the hours now
	 * would make the invoice disagree with the work behind it. Somebody
	 * with `time_edit_locked` can still do it, because occasionally the
	 * invoice is the thing that was wrong.
	 *
	 * @param array<string, mixed> $existing The row as it is.
	 * @param array<string, mixed> $data     What is being written.
	 * @return void
	 * @throws ActionError When it has been invoiced.
	 */
	public static function must_be_open( array $existing, array $data ): void {
		if ( 'invoiced' !== (string) ( $existing['status'] ?? '' ) ) {
			return;
		}
		// Taking it off an invoice is done on the invoice, which frees it:
		// the line is not written from here (it is read-only), so a write
		// cannot unlock it by saying the line is gone.
		$actor = cliezoo()->actor();
		if ( $actor->allows( 'time_edit_locked' ) ) {
			// Allowed, and written down: time a client was billed for,
			// changed afterwards, is the first thing an argument about the
			// invoice turns to (Blueprint §31.2).
			do_action(
				'cliezoo_audit',
				'invoiced_time_changed',
				array(
					'object_type' => 'time_entries',
					'object_id'   => (int) ( $existing['id'] ?? 0 ),
					'changed'     => array_values( array_diff( array_keys( $data ), array( 'updated_at' ) ) ),
				)
			);
			return;
		}
		throw ActionError::conflict(
			__( 'This time has been invoiced, so the client has already been told what it says. Take it off the invoice first.', 'cliezoo' )
		);
	}

	/**
	 * Whose entry this is.
	 *
	 * @param Actor                $actor Who is asking.
	 * @param array<string, mixed> $in    May name a member.
	 * @return int The member's row id.
	 * @throws ActionError When the actor is not a member, or may not log for somebody else.
	 */
	private function whose( Actor $actor, array $in ): int {
		$named = (string) ( $in['member'] ?? '' );
		if ( '' === $named ) {
			if ( $actor->member_id <= 0 ) {
				throw ActionError::forbidden();
			}
			return $actor->member_id;
		}
		$member = $this->plugin->service( 'members' )->repository()->find_by_uid( $named );
		if ( ! $member ) {
			throw ActionError::not_found();
		}
		if ( (int) $member['id'] !== $actor->member_id && ! $actor->allows( 'time_log_others' ) ) {
			throw ActionError::forbidden();
		}
		return (int) $member['id'];
	}

	/**
	 * A record's uid from its row id.
	 *
	 * @param string $entity Entity name.
	 * @param int    $id     Row id.
	 * @return string
	 */
	private function uid_of( string $entity, int $id ): string {
		$row = $this->plugin->service( $entity )->repository()->find( $id );
		return $row ? (string) $row['uid'] : '';
	}

	/**
	 * Marks entries as ready to be approved.
	 *
	 * @param Actor         $actor Who is submitting them.
	 * @param array<string> $uids  The entries.
	 * @return array<string, mixed> How many moved.
	 */
	public function submit( Actor $actor, array $uids ): array {
		return $this->move( $actor, $uids, 'submitted', array( 'draft', 'rejected' ) );
	}

	/**
	 * Approves or rejects entries.
	 *
	 * @param Actor         $actor Who is deciding.
	 * @param array<string> $uids  The entries.
	 * @param bool          $yes   Approve or reject.
	 * @return array<string, mixed> How many moved.
	 * @throws ActionError When the actor may not approve time.
	 */
	public function decide( Actor $actor, array $uids, bool $yes ): array {
		if ( ! $actor->allows( 'time_approve' ) ) {
			throw ActionError::forbidden();
		}
		return $this->move(
			$actor,
			$uids,
			$yes ? 'approved' : 'rejected',
			array( 'draft', 'submitted', 'approved', 'rejected' ),
			$yes
		);
	}

	/**
	 * Moves entries to a status, where they are in one it can come from.
	 *
	 * @param Actor         $actor Who is moving them.
	 * @param array<string> $uids  The entries.
	 * @param string        $to    The status.
	 * @param array<string> $from  Statuses it can come from.
	 * @param bool          $stamp Whether to record who decided.
	 * @return array<string, mixed>
	 * @throws ActionError When an entry may not move.
	 */
	private function move( Actor $actor, array $uids, string $to, array $from, bool $stamp = false ): array {
		$service = $this->plugin->service( 'time_entries' );
		$moved   = 0;
		foreach ( $uids as $uid ) {
			$row = $service->load( $actor, (string) $uid, Policy::UPDATE );
			if ( ! in_array( (string) $row['status'], $from, true ) ) {
				continue;
			}
			// An agent may write somebody's time down; putting it forward as
			// theirs is that person's to do (D-0296).
			if ( 'submitted' === $to && 'ai_agent' === $actor->role && (int) $row['member_id'] !== $actor->member_id ) {
				throw new ActionError( 'cliezoo_forbidden', __( 'Only the person whose time this is can submit it.', 'cliezoo' ), 403 );
			}
			/**
			 * Whether an entry may move to a status, for this person.
			 *
			 * @param true|string          $allowed True, or why not.
			 * @param array<string, mixed> $row     The entry.
			 * @param string               $to      The status.
			 * @param Actor                $actor   Who is moving it.
			 */
			$allowed = apply_filters( 'cliezoo_time_entry_can_move', true, $row, $to, $actor );
			if ( true !== $allowed ) {
				throw ActionError::conflict( is_string( $allowed ) && '' !== $allowed ? $allowed : __( 'This time cannot be moved.', 'cliezoo' ) );
			}
			$fields = array( 'status' => $to );
			if ( $stamp ) {
				$fields['approved_at'] = gmdate( 'Y-m-d H:i:s' );
				$fields['approved_by'] = $actor->member_id ? $actor->member_id : null;
			}
			$service->repository()->update( (int) $row['id'], $fields );
			++$moved;
		}
		return array( 'moved' => $moved );
	}
}
