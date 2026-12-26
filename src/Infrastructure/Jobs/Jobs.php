<?php
/**
 * Background jobs on Action Scheduler.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Infrastructure\Jobs;

use Cliezoo\Core\Logger;
use Cliezoo\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Queues work in the `cliezoo` group, runs a per-minute tick and a daily
 * maintenance job, and records heartbeats for Setup Health (Blueprint §16.1).
 * Jobs must be idempotent and handle at most 50 items per run.
 */
final class Jobs {

	public const GROUP  = 'cliezoo';
	public const TICK   = 'cliezoo_tick';
	public const DAILY  = 'cliezoo_daily';
	public const HOURLY = 'cliezoo_hourly';

	/**
	 * A gap between two minute ticks this long means cron was asleep.
	 */
	public const LATE_AFTER = 2 * HOUR_IN_SECONDS;

	/**
	 * Hooks the recurring jobs.
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_action( self::TICK, array( $this, 'tick' ) );
		add_action( self::HOURLY, array( $this, 'hourly' ) );
		add_action( self::DAILY, array( $this, 'daily' ) );
		add_action( 'cliezoo_migrated', array( $this, 'schedule_recurring' ) );
		add_action( 'cliezoo_run_job', array( $this, 'run_job' ), 10, 2 );
	}

	/**
	 * Makes sure this site has Action Scheduler's tables.
	 *
	 * A site made on a network where Cliezoo is network-active is installed
	 * before Action Scheduler has made that site's tables, and a job queued
	 * into a table that is not there fails quietly — so a new site's
	 * background work, and anything its install queued, never ran. The check
	 * is Action Scheduler's own and cheap: it compares a version kept per site.
	 *
	 * Action Scheduler records its schema as done whether or not the
	 * database made the tables, so they are checked here afterwards, and a
	 * missing one is made again with its update forced. The database's
	 * errors are kept quiet (activation must print nothing); a table still
	 * missing is returned, for the caller to report and try again later.
	 *
	 * @return string[] Tables that are still missing (empty when all are there).
	 */
	public static function ensure_tables(): array {
		global $wpdb;
		$missing = array();
		$error   = '';
		foreach ( self::SCHEMA_TABLES as $schema => $tables ) {
			if ( ! class_exists( $schema ) ) {
				continue;
			}
			$absent = self::absent( $tables );
			$from   = \Cliezoo\Core\Data\Migrator::errors_so_far();
			$shown  = $wpdb->hide_errors(); // Not shown; still in the error log.
			try {
				// Forced when a table is gone although the schema is recorded
				// as done: a failure before, or a table dropped since.
				( new $schema() )->register_tables( array() !== $absent );
			} finally {
				$wpdb->show_errors( $shown );
			}
			$said   = \Cliezoo\Core\Data\Migrator::error_since( $from );
			$error  = '' !== $said ? $said : $error;
			$absent = self::absent( $tables );
			array_push( $missing, ...$absent );
		}
		self::$last_error = $missing ? $error : '';
		if ( $missing ) {
			Logger::error(
				'Action Scheduler tables could not be created',
				array(
					'tables' => $missing,
					'error'  => $error,
				)
			);
		}
		return $missing;
	}

	/**
	 * The database's error from the last ensure_tables() that left a table
	 * missing ('' when none was).
	 *
	 * @var string
	 */
	public static string $last_error = '';

	/**
	 * Action Scheduler's tables, by the schema that makes them.
	 */
	private const SCHEMA_TABLES = array(
		'ActionScheduler_StoreSchema'  => array( 'actionscheduler_actions', 'actionscheduler_claims', 'actionscheduler_groups' ),
		'ActionScheduler_LoggerSchema' => array( 'actionscheduler_logs' ),
	);

	/**
	 * Which of these tables (unprefixed) this site does not have.
	 *
	 * Asked of each table, not looked up in SHOW TABLES, which compares names
	 * by case on some servers and leaves out temporary tables. A table that
	 * is not there is an error from the database, kept quiet: it is the
	 * answer, not a fault.
	 *
	 * @param string[] $tables Table names without the site's prefix.
	 * @return string[] Full names of the missing ones.
	 */
	private static function absent( array $tables ): array {
		global $wpdb;
		$absent     = array();
		$suppressed = $wpdb->suppress_errors( true );
		foreach ( $tables as $table ) {
			$name = $wpdb->prefix . $table;
			if ( ! $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', $name ), 0 ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
				$absent[] = $name;
			}
		}
		$wpdb->suppress_errors( $suppressed );
		return $absent;
	}

	/**
	 * Keeps Action Scheduler's database errors off the screen while it starts
	 * up late, as it does when Cliezoo is being activated.
	 *
	 * On an ordinary request Action Scheduler makes its tables at `init`, like
	 * any other request's work. When a plugin is activated `init` has already
	 * run, so it makes them the moment this plugin's file is loaded, and a
	 * database that refuses would print its error into the activation:
	 * WordPress then reports "unexpected output". Between Action Scheduler's
	 * own first and last start-up hooks, and only then, errors are not
	 * displayed. They still go to the error log, and ensure_tables() checks
	 * the tables afterwards. Called before Action Scheduler is loaded.
	 *
	 * @return void
	 */
	public static function quiet_late_start(): void {
		add_action( 'action_scheduler_pre_init', array( self::class, 'hide_late_start_errors' ), 0 );
		add_action( 'action_scheduler_init', array( self::class, 'show_late_start_errors' ), PHP_INT_MAX );
	}

	/**
	 * What wpdb showed before a late start, while it is quiet (null otherwise).
	 *
	 * @var bool|null
	 */
	private static ?bool $shown = null;

	/**
	 * `action_scheduler_pre_init`: hides database errors when `init` has run.
	 *
	 * @return void
	 */
	public static function hide_late_start_errors(): void {
		global $wpdb;
		if ( ! did_action( 'init' ) || null !== self::$shown || ! $wpdb instanceof \wpdb ) {
			return;
		}
		self::$shown = (bool) $wpdb->hide_errors();
	}

	/**
	 * `action_scheduler_init`: shows them again as they were.
	 *
	 * @return void
	 */
	public static function show_late_start_errors(): void {
		global $wpdb;
		if ( null === self::$shown ) {
			return;
		}
		$wpdb->show_errors( self::$shown );
		self::$shown = null;
	}

	/**
	 * Schedules the recurring jobs once (after install/upgrade, not per request).
	 *
	 * @return void
	 */
	public function schedule_recurring(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		if ( self::ensure_tables() ) {
			// Nothing can be queued without its tables; the next migration
			// tries again, and the admin notice names them meanwhile.
			return;
		}
		$recurring = array(
			self::TICK   => MINUTE_IN_SECONDS,
			self::HOURLY => HOUR_IN_SECONDS,
			self::DAILY  => DAY_IN_SECONDS,
		);
		foreach ( $recurring as $hook => $interval ) {
			if ( ! as_has_scheduled_action( $hook, array(), self::GROUP ) ) {
				as_schedule_recurring_action( time() + 60, $interval, $hook, array(), self::GROUP, true );
			}
		}
	}

	/**
	 * Queues a job now (or after a delay). Unique jobs are skipped when one is already pending.
	 *
	 * @param string               $job    Job name (a `cliezoo_job_{name}` action runs it).
	 * @param array<string, mixed> $args   Arguments (JSON-serialisable, no secrets).
	 * @param int                  $delay  Seconds to wait.
	 * @param bool                 $unique Skip when the same job+args is pending.
	 * @return int Action id (0 when skipped or unavailable).
	 */
	public function queue( string $job, array $args = array(), int $delay = 0, bool $unique = false ): int {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return 0;
		}
		$payload = array(
			'job'  => $job,
			'args' => $args,
		);
		if ( $unique && as_has_scheduled_action( 'cliezoo_run_job', array( $payload['job'], $payload['args'] ), self::GROUP ) ) {
			return 0;
		}
		if ( $delay > 0 ) {
			return (int) as_schedule_single_action( time() + $delay, 'cliezoo_run_job', array( $payload['job'], $payload['args'] ), self::GROUP );
		}
		return (int) as_enqueue_async_action( 'cliezoo_run_job', array( $payload['job'], $payload['args'] ), self::GROUP );
	}

	/**
	 * Runs a queued job by name.
	 *
	 * @param string               $job  Job name.
	 * @param array<string, mixed> $args Arguments.
	 * @return void
	 * @throws \Throwable Re-thrown so Action Scheduler records the failure and retries.
	 */
	public function run_job( string $job, array $args = array() ): void {
		if ( $this->paused( $job ) ) {
			// Safe mode: re-queue later instead of sending anything from a cloned site.
			$this->queue( $job, $args, HOUR_IN_SECONDS );
			return;
		}
		try {
			/**
			 * Runs a Cliezoo background job.
			 *
			 * @param array $args Arguments.
			 */
			do_action( 'cliezoo_job_' . sanitize_key( $job ), $args );
		} catch ( \Throwable $error ) {
			Logger::error(
				'Job failed',
				array(
					'job'   => $job,
					'error' => $error->getMessage(),
				)
			);
			throw $error;
		}
	}

	/**
	 * Per-minute tick: due reminders, scheduled sends, digests.
	 *
	 * @param int|null $now Unix time (tests).
	 * @return void
	 */
	public function tick( ?int $now = null ): void {
		$now  = $now ?? time();
		$last = (int) get_option( 'cliezoo_heartbeat_tick', 0 );
		update_option( 'cliezoo_heartbeat_tick', $now, false );
		if ( $this->safe_mode() ) {
			return;
		}
		// The minute job is the first to notice that the site's cron was
		// asleep: what was due in the meantime is sent now, late, and the
		// people who run the workspace are told it was.
		if ( $last > 0 && $now - $last >= self::LATE_AFTER ) {
			/**
			 * Scheduled work ran late (cron did not run for a while).
			 *
			 * @param int    $seconds How long nothing ran.
			 * @param string $kind    Which job noticed.
			 */
			do_action( 'cliezoo_jobs_late', $now - $last, 'tick' );
		}
		/**
		 * Runs every minute (keep each listener small and idempotent).
		 */
		do_action( 'cliezoo_every_minute' );
	}

	/**
	 * Hourly tick, then one `cliezoo_hour_period` per hour that was missed.
	 *
	 * @param int|null $now Unix time (tests).
	 * @return void
	 */
	public function hourly( ?int $now = null ): void {
		$now = $now ?? time();
		/**
		 * Runs every hour.
		 */
		do_action( 'cliezoo_every_hour' );
		$this->catch_up( 'hour', gmdate( 'Y-m-d H', $now ), 'Y-m-d H', '+1 hour', 48 );
	}

	/**
	 * Daily maintenance: trash purge, token cleanup, health re-checks; then
	 * one `cliezoo_day_period` per day that was missed.
	 *
	 * @param int|null $now Unix time (tests).
	 * @return void
	 */
	public function daily( ?int $now = null ): void {
		$now = $now ?? time();
		update_option( 'cliezoo_heartbeat_daily', $now, false );
		/**
		 * Runs once a day.
		 */
		do_action( 'cliezoo_every_day' );
		$this->catch_up( 'day', wp_date( 'Y-m-d', $now ), 'Y-m-d', '+1 day', 31 );
	}

	/**
	 * Runs each period since the last one that ran, once, oldest first.
	 *
	 * The sweeping jobs (`cliezoo_every_day`: empty the trash, re-check
	 * health) catch up by themselves, because they look at everything that
	 * is due. Work that belongs to a period — the invoice of a month, the
	 * summary of a day — does not: if cron did not run for three days, one
	 * run must produce three periods, each exactly once, never three
	 * duplicates of today (Blueprint §31, "cron didn't run for 3 days").
	 * The period is the idempotency key: it is written before its listeners
	 * run, so a second runner never repeats it.
	 *
	 * @param string $kind   hour|day.
	 * @param string $today  Current period ("2026-09-22").
	 * @param string $format Period format.
	 * @param string $step   Step between periods.
	 * @param int    $most   Periods caught up at most in one run.
	 * @return string[] Periods run.
	 */
	public function catch_up( string $kind, string $today, string $format, string $step, int $most ): array {
		$option = 'cliezoo_period_' . $kind;
		$last   = (string) get_option( $option, '' );
		if ( '' === $last ) {
			// First run: nothing to catch up on, only a place to start.
			update_option( $option, $today, false );
			return array();
		}
		if ( $last >= $today || ! $this->lock( $kind ) ) {
			return array();
		}
		$periods = array();
		$cursor  = \DateTimeImmutable::createFromFormat( '!' . $format, $last, new \DateTimeZone( 'UTC' ) );
		$found   = 0;
		while ( $cursor && $found < $most ) {
			$cursor = $cursor->modify( $step );
			$period = $cursor->format( $format );
			if ( $period > $today ) {
				break;
			}
			$periods[] = $period;
			++$found;
		}
		foreach ( $periods as $period ) {
			update_option( $option, $period, false );
			/**
			 * One missed (or the current) period, run exactly once.
			 *
			 * `cliezoo_hour_period` receives "Y-m-d H" (UTC);
			 * `cliezoo_day_period` receives "Y-m-d" (site time).
			 *
			 * @param string $period The period.
			 * @param bool   $late   Whether this period's time has passed.
			 */
			do_action( 'cliezoo_' . $kind . '_period', $period, $period !== $today );
		}
		// Anything more than the period just ended means runs were missed.
		if ( count( $periods ) > 1 ) {
			/** This action is documented in src/Infrastructure/Jobs/Jobs.php */
			do_action( 'cliezoo_jobs_late', ( count( $periods ) - 1 ) * ( 'day' === $kind ? DAY_IN_SECONDS : HOUR_IN_SECONDS ), $kind );
		}
		delete_option( 'cliezoo_period_lock_' . $kind );
		return $periods;
	}

	/**
	 * Takes the catch-up lock for a kind of period (an option insert is
	 * atomic: only one runner gets it). A lock older than ten minutes is a
	 * runner that died, and is taken over.
	 *
	 * @param string $kind hour|day.
	 * @return bool
	 */
	private function lock( string $kind ): bool {
		$name = 'cliezoo_period_lock_' . $kind;
		if ( add_option( $name, time(), '', false ) ) {
			return true;
		}
		if ( time() - (int) get_option( $name, 0 ) > 10 * MINUTE_IN_SECONDS ) {
			update_option( $name, time(), false );
			return true;
		}
		return false;
	}

	/**
	 * Whether Safe mode pauses outbound work (Blueprint §31.4).
	 *
	 * @return bool
	 */
	public function safe_mode(): bool {
		return (bool) get_option( 'cliezoo_safe_mode', false );
	}

	/**
	 * Whether a job kind is paused by Safe mode.
	 *
	 * @param string $job Job name.
	 * @return bool
	 */
	private function paused( string $job ): bool {
		if ( ! $this->safe_mode() ) {
			return false;
		}
		/**
		 * Job names that contact the outside world and pause in Safe mode.
		 *
		 * @param string[] $jobs Job names.
		 */
		$outbound = (array) apply_filters( 'cliezoo_outbound_jobs', array( 'send_email', 'send_digest', 'webhook', 'automation', 'ai_run', 'gateway', 'recurring_invoice', 'email_personal', 'document_send', 'storage_delete' ) );
		return in_array( $job, $outbound, true );
	}

	/**
	 * Last heartbeats for Setup Health.
	 *
	 * @return array{tick: int, daily: int, cron_disabled: bool}
	 */
	public function heartbeat(): array {
		return array(
			'tick'          => (int) get_option( 'cliezoo_heartbeat_tick', 0 ),
			'daily'         => (int) get_option( 'cliezoo_heartbeat_daily', 0 ),
			'cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
		);
	}
}
