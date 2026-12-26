<?php
/**
 * Schema installer and migration runner.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Core\Data;

use Cliezoo\Core\Module;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates/alters tables with dbDelta and runs numbered, forward-only,
 * idempotent data migrations. State lives in the `cliezoo_db_versions` option.
 */
final class Migrator {

	public const OPTION = 'cliezoo_db_versions';

	/**
	 * Seconds between two records of how far a long run has come.
	 */
	private const SAVE_EVERY = 3.0;

	/**
	 * Tables that could not be made as defined, kept for the admin notice
	 * until a later run makes them: array{tables: string[], error: string, at: int}.
	 */
	public const PROBLEM_OPTION = 'cliezoo_db_problem';

	/**
	 * Brings every module's tables and migrations up to date.
	 *
	 * A module's schema is recorded as installed only once every one of its
	 * tables has been checked to exist with every column. When one could not
	 * be made, nothing is recorded for that module and its data migrations
	 * wait, so the next run tries again; the tables are listed in `failed`.
	 *
	 * Given a time to be done by, it stops between two modules once that has
	 * passed and says so in `pending`; the next run carries on from there.
	 * What is done is recorded every few seconds as well, so a server that
	 * ends the request early does not send it back to the start.
	 *
	 * @param Module[]   $modules  Modules (all registered, so switching one on later works).
	 * @param float|null $deadline Unix time (microtime) to stop at, or null for no limit.
	 * @return array{created: string[], migrated: string[], failed: string[], pending: bool}
	 */
	public function run( array $modules, ?float $deadline = null ): array {
		$state  = get_option( self::OPTION, array() );
		$state  = is_array( $state ) ? $state : array();
		$state += array(
			'schema'     => array(),
			'migrations' => array(),
		);
		$report = array(
			'created'  => array(),
			'migrated' => array(),
			'failed'   => array(),
			'pending'  => false,
		);
		$error  = '';
		$saved  = microtime( true );

		foreach ( $modules as $module ) {
			if ( null !== $deadline && microtime( true ) >= $deadline ) {
				$report['pending'] = true;
				break;
			}
			$id       = $module->id();
			$entities = array_map( static fn( Entity $entity ): Entity => $entity->finalize(), $module->entities() );
			if ( $entities ) {
				$hash = $this->schema_hash( $entities );
				if ( ( $state['schema'][ $id ] ?? '' ) !== $hash ) {
					$failed = array();
					foreach ( $entities as $entity ) {
						$problem = $this->install_table( $entity );
						$missing = $this->verify( $entity );
						if ( array() === $missing ) {
							$report['created'][] = $entity->table();
							continue;
						}
						$failed[] = $entity->table();
						$error    = '' !== $problem ? $problem : $error;
						\Cliezoo\Core\Logger::error(
							'Database table could not be created',
							array(
								'module'  => $id,
								'table'   => $entity->table(),
								'missing' => $missing,
								'error'   => $problem,
							)
						);
					}
					if ( $failed ) {
						// Not recorded: the next run installs this module again,
						// and its data migrations wait for its tables.
						array_push( $report['failed'], ...$failed );
						continue;
					}
					$state['schema'][ $id ] = $hash;
				}
			}

			$applied = $state['migrations'][ $id ] ?? array();
			foreach ( $module->migrations() as $migration_id => $callback ) {
				if ( in_array( $migration_id, $applied, true ) ) {
					continue;
				}
				call_user_func( $callback );
				$applied[]            = $migration_id;
				$report['migrated'][] = $id . '/' . $migration_id;
			}
			$state['migrations'][ $id ] = $applied;
			if ( microtime( true ) - $saved >= self::SAVE_EVERY ) {
				update_option( self::OPTION, $state, false );
				$saved = microtime( true );
			}
		}

		update_option( self::OPTION, $state, false );
		self::remember( $report['failed'], $error );
		return $report;
	}

	/**
	 * Keeps the tables that could not be made for the admin notice, or
	 * forgets them when there are none.
	 *
	 * @param string[] $tables Tables still missing.
	 * @param string   $error  The database's last error about them.
	 * @return void
	 */
	public static function remember( array $tables, string $error ): void {
		if ( ! $tables ) {
			delete_option( self::PROBLEM_OPTION );
			return;
		}
		update_option(
			self::PROBLEM_OPTION,
			array(
				'tables' => array_values( $tables ),
				'error'  => $error,
				'at'     => time(),
			),
			false
		);
	}

	/**
	 * Runs dbDelta for one entity.
	 *
	 * The database's own error is returned rather than shown (it still goes
	 * to the error log): activation must print nothing, and run() reports a
	 * table that is missing after this whatever the reason.
	 *
	 * @param Entity $entity Entity.
	 * @return string The last database error while creating it ('' for none).
	 */
	public function install_table( Entity $entity ): string {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$from  = self::errors_so_far();
		$shown = $wpdb->hide_errors(); // Not shown; still in the error log.
		try {
			dbDelta( $entity->create_sql( $wpdb->get_charset_collate() ) );
		} finally {
			$wpdb->show_errors( $shown );
		}
		return self::error_since( $from );
	}

	/**
	 * How many database errors this request has had so far.
	 *
	 * @return int
	 */
	public static function errors_so_far(): int {
		return count( (array) ( $GLOBALS['EZSQL_ERROR'] ?? array() ) );
	}

	/**
	 * The database's error that best explains a missing table, among those
	 * since a count from errors_so_far(): the last CREATE or ALTER refused,
	 * else the last error. '' when there was none.
	 *
	 * Read from the list wpdb keeps of every error, quiet ones too, because
	 * `$wpdb->last_error` is emptied by the next query that succeeds.
	 *
	 * @param int $from Count before.
	 * @return string
	 */
	public static function error_since( int $from ): string {
		$errors = array_slice( (array) ( $GLOBALS['EZSQL_ERROR'] ?? array() ), $from );
		$last   = '';
		foreach ( $errors as $error ) {
			$text  = (string) ( $error['error_str'] ?? '' );
			$query = ltrim( (string) ( $error['query'] ?? '' ) );
			if ( '' === $text ) {
				continue;
			}
			if ( preg_match( '/^(CREATE|ALTER)\b/i', $query ) ) {
				$best = $text;
			}
			$last = $text;
		}
		return $best ?? $last;
	}

	/**
	 * `admin_notices`: tells an administrator, on every screen, that some of
	 * Cliezoo's tables could not be made, until they are. Cliezoo tries again
	 * on its own; this says what to look at meanwhile.
	 *
	 * @return void
	 */
	public static function problem_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$problem = get_option( self::PROBLEM_OPTION );
		if ( ! is_array( $problem ) || empty( $problem['tables'] ) ) {
			if ( get_option( 'cliezoo_version' ) !== CLIEZOO_VERSION ) {
				// A slow server: setup is done a part at a time.
				echo '<div class="notice notice-info"><p>' . esc_html__( 'Cliezoo is still setting up its database. It carries on each time a page of this site is opened: reload this page to continue.', 'cliezoo' ) . '</p></div>';
			}
			return;
		}
		$tables = implode( ', ', array_map( 'strval', (array) $problem['tables'] ) );
		echo '<div class="notice notice-error"><p>';
		echo esc_html(
			sprintf(
				/* translators: %s: names of database tables. */
				__( 'Cliezoo could not create some of its database tables: %s. Cliezoo will try again automatically. If this message stays, ask your host to check that the database user may create and alter tables.', 'cliezoo' ),
				$tables
			)
		);
		if ( ! empty( $problem['error'] ) ) {
			echo '<br>';
			echo esc_html(
				sprintf(
					/* translators: %s: the error the database gave. */
					__( 'The database said: %s', 'cliezoo' ),
					(string) $problem['error']
				)
			);
		}
		echo '</p></div>';
	}

	/**
	 * Verifies that an entity's table exists with every expected column.
	 *
	 * @param Entity $entity Entity.
	 * @return string[] Missing column names (empty when correct); ["<table>"] when the table is missing.
	 */
	public function verify( Entity $entity ): array {
		global $wpdb;
		$table = $entity->table();
		// Asked of the table itself rather than looked up by name in SHOW
		// TABLES, which compares names by case on some servers and leaves out
		// temporary tables. A table that is not there is an error from the
		// database, which is kept quiet: it is the answer, not a fault.
		$suppressed = $wpdb->suppress_errors( true );
		$columns    = $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', $table ), 0 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
		$wpdb->suppress_errors( $suppressed );
		if ( ! $columns ) {
			return array( $table );
		}
		return array_values( array_diff( $entity->columns(), $columns ) );
	}

	/**
	 * Drops the tables of the given entities (uninstall with data deletion only).
	 *
	 * @param Entity[] $entities Entities.
	 * @return void
	 */
	public function drop( array $entities ): void {
		global $wpdb;
		foreach ( $entities as $entity ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $entity->table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Cliezoo's own tables.
		}
	}

	/**
	 * Hash of a module's CREATE statements, to detect schema changes.
	 *
	 * @param Entity[] $entities Entities.
	 * @return string
	 */
	private function schema_hash( array $entities ): string {
		$sql = '';
		foreach ( $entities as $entity ) {
			$sql .= $entity->create_sql( '' );
		}
		return md5( $sql );
	}
}
