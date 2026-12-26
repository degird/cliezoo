<?php
/**
 * `wp cliezoo` commands.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Core;

use Cliezoo\Platform\Health\Health;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What an administrator needs from a terminal: see where this install
 * stands, run the checks, run due jobs on a schedule the host controls,
 * rebuild the search index, run any waiting migration, and bring a
 * spreadsheet of clients or contacts in (Blueprint §16.3).
 *
 * Every command runs as the system actor: no permission is skipped, the
 * work is simply not being done on anybody's behalf.
 */
final class Cli {

	/**
	 * Registers the commands.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( ! class_exists( '\WP_CLI' ) ) {
			return;
		}
		\WP_CLI::add_command( 'cliezoo info', array( self::class, 'info' ) );
		\WP_CLI::add_command( 'cliezoo health', array( self::class, 'health' ) );
		\WP_CLI::add_command( 'cliezoo migrate', array( self::class, 'migrate' ) );
		\WP_CLI::add_command( 'cliezoo run-jobs', array( self::class, 'run_jobs' ) );
		\WP_CLI::add_command( 'cliezoo reindex', array( self::class, 'reindex' ) );
		\WP_CLI::add_command( 'cliezoo export', array( self::class, 'export' ) );
		\WP_CLI::add_command( 'cliezoo import', array( self::class, 'import' ) );
		\WP_CLI::add_command( 'cliezoo rekey', array( self::class, 'rekey' ) );
		\WP_CLI::add_command( 'cliezoo seed', array( self::class, 'seed' ) );
	}

	/**
	 * Encrypts every stored secret again with the current key.
	 *
	 * Secrets (two-step verification keys, the AI key) are encrypted with
	 * CLIEZOO_ENCRYPTION_KEY, or, without it, with a key derived from the
	 * WordPress salts. When that changes — you added the constant, rotated
	 * it, or the salts were regenerated — the secrets must be opened with
	 * the old key and closed with the new one, or they stop working. Give
	 * the old key material; the current one is read from wp-config.php.
	 *
	 * ## OPTIONS
	 *
	 * [--from=<source>]
	 * : Where the old key came from: `salts` (you have just added
	 * CLIEZOO_ENCRYPTION_KEY and the secrets were encrypted with the salts).
	 *
	 * [--old-key=<value>]
	 * : The previous CLIEZOO_ENCRYPTION_KEY value.
	 *
	 * [--old-auth-key=<value>]
	 * : The previous AUTH_KEY (with --old-secure-auth-key), after the salts changed.
	 *
	 * [--old-secure-auth-key=<value>]
	 * : The previous SECURE_AUTH_KEY.
	 *
	 * [--dry-run]
	 * : Count what would change, and change nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cliezoo rekey --from=salts --dry-run
	 *     wp cliezoo rekey --old-key="base64:…"
	 *     wp cliezoo rekey --old-auth-key="…" --old-secure-auth-key="…"
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public static function rekey( array $args = array(), array $assoc_args = array() ): void {
		unset( $args );
		try {
			$result = self::run_rekey( $assoc_args );
		} catch ( \InvalidArgumentException $error ) {
			\WP_CLI::error( $error->getMessage() );
			return;
		}
		$dry = isset( $assoc_args['dry-run'] );
		\WP_CLI::line( sprintf( '%s %d secret(s); %d already use the current key; %d could not be opened with the old key.', $dry ? 'Would re-key' : 'Re-keyed', $result['rekeyed'], $result['current'], $result['failed'] ) );
		if ( $result['failed'] > 0 ) {
			\WP_CLI::warning( 'Secrets that could not be opened were left as they were. Check the old key material, or enter those secrets again.' );
		}
		\WP_CLI::success( $dry ? 'Nothing was changed (dry run).' : 'Done.' );
	}

	/**
	 * The re-key itself, apart from the terminal (tests call this).
	 *
	 * @param array<string, string> $options from, old-key, old-auth-key, old-secure-auth-key, dry-run.
	 * @return array{rekeyed: int, failed: int, current: int}
	 * @throws \InvalidArgumentException Without old key material.
	 */
	public static function run_rekey( array $options ): array {
		$vault = cliezoo()->get( \Cliezoo\Infrastructure\Crypto\Vault::class );
		if ( 'salts' === ( $options['from'] ?? '' ) ) {
			$old = \Cliezoo\Infrastructure\Crypto\Vault::salts_key();
		} elseif ( isset( $options['old-key'] ) && '' !== $options['old-key'] ) {
			$old = \Cliezoo\Infrastructure\Crypto\Vault::key_from_constant( (string) $options['old-key'] );
		} elseif ( isset( $options['old-auth-key'], $options['old-secure-auth-key'] ) ) {
			$old = \Cliezoo\Infrastructure\Crypto\Vault::key_from_salts( (string) $options['old-auth-key'], (string) $options['old-secure-auth-key'] );
		} else {
			throw new \InvalidArgumentException( 'Say where the old key came from: --from=salts, --old-key=… or --old-auth-key=… --old-secure-auth-key=….' );
		}
		if ( hash_equals( $old, $vault->key() ) ) {
			throw new \InvalidArgumentException( 'The old key is the same as the current one: there is nothing to re-key.' );
		}
		$result = $vault->rekey( $old, isset( $options['dry-run'] ) );
		if ( ! isset( $options['dry-run'] ) ) {
			do_action( 'cliezoo_audit', 'secrets_rekeyed', array( 'rekeyed' => $result['rekeyed'] ) );
		}
		return $result;
	}

	/**
	 * Adds (or removes) example records: clients with contacts, a project
	 * each, a board and tasks with due dates — for trying Cliezoo out or
	 * developing on it. Contacts get example.com addresses, which never
	 * receive mail.
	 *
	 * ## OPTIONS
	 *
	 * [--clients=<number>]
	 * : How many example clients (1–20). Default 3.
	 *
	 * [--on-live]
	 * : Add them on a site that is not a development copy.
	 *
	 * [--remove]
	 * : Remove the example records this command added, and nothing else.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cliezoo seed
	 *     wp cliezoo seed --clients=10
	 *     wp cliezoo seed --remove
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public static function seed( array $args = array(), array $assoc_args = array() ): void {
		unset( $args );
		$remove = isset( $assoc_args['remove'] );
		// Example clients in a live workspace are mail to strangers waiting
		// to happen: added on a development copy only, unless asked for by
		// name (G-0381). Taking them away is allowed anywhere.
		if ( ! $remove && ! self::may_seed( isset( $assoc_args['on-live'] ) ) ) {
			\WP_CLI::error( 'Example records are for a development copy. This site says it is "' . wp_get_environment_type() . '"; add --on-live to add them anyway.' );
			return;
		}
		$result = self::run_seed( $remove, (int) ( $assoc_args['clients'] ?? 3 ) );
		foreach ( $result as $type => $count ) {
			\WP_CLI::line( sprintf( '%s: %d', $type, $count ) );
		}
		\WP_CLI::success( $remove ? 'Example records removed.' : 'Example records added.' );
	}

	/**
	 * Whether example records may be added here.
	 *
	 * @param bool   $asked The command was told to anyway.
	 * @param string $type  The environment, or '' for this site's.
	 * @return bool
	 */
	public static function may_seed( bool $asked, string $type = '' ): bool {
		return $asked || in_array( '' !== $type ? $type : wp_get_environment_type(), array( 'local', 'development' ), true );
	}

	/**
	 * The seed itself, apart from the terminal (tests call this).
	 *
	 * @param bool $remove  Remove instead of add.
	 * @param int  $clients How many clients.
	 * @return array<string, int> What was added or removed, per type.
	 */
	public static function run_seed( bool $remove = false, int $clients = 3 ): array {
		$plugin = cliezoo();
		// Records need somebody who made them, so the seed acts as the
		// workspace owner when there is one, and as the system otherwise.
		$owner  = $plugin->service( 'members' )->repository()->first(
			array(
				'role'   => 'owner',
				'status' => 'active',
			)
		);
		$actor  = $owner && ! empty( $owner['user_id'] )
			? $plugin->get( \Cliezoo\Platform\Members\Members::class )->actor_for( (int) $owner['user_id'] )->via( 'cli' )
			: \Cliezoo\Platform\Permissions\Actor::system( 'cli' );
		$seeder = new Seeder( $plugin, $actor );
		return $remove ? $seeder->remove() : $seeder->add( $clients );
	}

	/**
	 * Shows version, database state and active modules.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cliezoo info
	 *
	 * @return void
	 */
	public static function info(): void {
		$plugin = cliezoo();
		\WP_CLI::line( 'Cliezoo ' . CLIEZOO_VERSION );
		\WP_CLI::line( 'Installed: ' . (string) get_option( 'cliezoo_installed_at', 'not yet' ) );
		\WP_CLI::line( 'App address: ' . App\AppRouter::app_url() );
		\WP_CLI::line( 'Modules: ' . implode( ', ', array_keys( $plugin->active_modules() ) ) );
		\WP_CLI::line( 'Entities: ' . count( $plugin->entities()->all() ) );
		\WP_CLI::line( 'Actions: ' . count( $plugin->actions()->all() ) );
		\WP_CLI::line( 'Safe mode: ' . ( $plugin->get( \Cliezoo\Infrastructure\Jobs\SafeMode::class )->active() ? 'on' : 'off' ) );
	}

	/**
	 * Runs the setup health checks and prints the result.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table (default) or json.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cliezoo health
	 *     wp cliezoo health --format=json
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Flags.
	 * @return void
	 */
	public static function health( array $args = array(), array $assoc_args = array() ): void {
		unset( $args );
		$report = cliezoo()->get( Health::class )->refresh();
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $report ) );
		} else {
			\WP_CLI\Utils\format_items( 'table', $report['checks'], array( 'status', 'label', 'detail' ) );
		}
		if ( $report['failing'] > 0 ) {
			\WP_CLI::error( sprintf( '%d check(s) failing.', (int) $report['failing'] ) );
		}
		\WP_CLI::success( 'Everything that matters is working.' );
	}

	/**
	 * Runs any waiting database migration.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cliezoo migrate
	 *
	 * @return void
	 */
	public static function migrate(): void {
		$report = cliezoo()->migrate();
		if ( ! empty( $report['failed'] ) ) {
			$problem = get_option( \Cliezoo\Core\Data\Migrator::PROBLEM_OPTION );
			$error   = is_array( $problem ) ? (string) ( $problem['error'] ?? '' ) : '';
			\WP_CLI::error( 'These tables could not be created: ' . implode( ', ', $report['failed'] ) . ( '' !== $error ? '. The database said: ' . $error : '.' ) );
		}
		update_option( 'cliezoo_version', CLIEZOO_VERSION );
		delete_transient( \Cliezoo\Core\Plugin::MIGRATION_RETRY );
		\WP_CLI::success( 'Database is up to date.' );
	}

	/**
	 * Runs the work that is due now (reminders, emails, digests), for hosts
	 * that drive WordPress cron from a real cron job.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cliezoo run-jobs
	 *
	 * @return void
	 */
	public static function run_jobs(): void {
		// What is due in the queue: the minute, hourly and daily ticks when
		// their time has come (with the catch-up for missed periods), and the
		// queued work — emails among it. Firing the two hooks by hand ran the
		// hourly listeners on every call and never the daily work or the
		// queue (G-0381).
		if ( class_exists( '\ActionScheduler_QueueRunner' ) ) {
			$ran = (int) \ActionScheduler_QueueRunner::instance()->run( 'WP CLI' );
			\WP_CLI::success( sprintf( 'Due work has been run (%d).', $ran ) );
			return;
		}
		do_action( 'cliezoo_tick' );
		\WP_CLI::success( 'Due work has been run.' );
	}

	/**
	 * Rebuilds the search index from scratch.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cliezoo reindex
	 *
	 * @return void
	 */
	public static function reindex(): void {
		$plugin  = cliezoo();
		$indexed = 0;
		foreach ( $plugin->entities()->all() as $name => $entity ) {
			if ( ! $entity->searchable || ! $entity->public ) {
				continue;
			}
			$search = $plugin->get( \Cliezoo\Platform\Search\Search::class );
			$after  = 0;
			$count  = 0;
			// In batches to the end, rather than the first few thousand: an
			// index that quietly stopped would be worse than none.
			while ( true ) {
				$rows = $plugin->service( $name )->repository()->batch( $after, 500 );
				if ( ! $rows ) {
					break;
				}
				foreach ( $rows as $row ) {
					$search->index( $entity, $row );
					$after = (int) $row['id'];
					++$count;
					++$indexed;
				}
			}
			\WP_CLI::line( sprintf( '%s: %d', $name, $count ) );
		}
		\WP_CLI::success( sprintf( 'Reindexed %d record(s).', $indexed ) );
	}

	/**
	 * Brings clients or contacts in from a CSV file (G-0381).
	 *
	 * The first row names the columns (name, email, phone, …). It is the
	 * same import as the app's: every row is tried, nobody is invited and
	 * nothing is sent, and the rows that did not go in are listed with why.
	 *
	 * ## OPTIONS
	 *
	 * <type>
	 * : What the rows are: clients or contacts.
	 *
	 * --file=<path>
	 * : The CSV file.
	 *
	 * [--update]
	 * : Correct the ones already there (same name for a client, same email
	 * for a contact) instead of skipping them.
	 *
	 * [--client=<uid>]
	 * : For contacts: the client they all belong to.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cliezoo import clients --file=clients.csv
	 *     wp cliezoo import contacts --file=people.csv --client=01J…
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public static function import( array $args = array(), array $assoc_args = array() ): void {
		$path = (string) ( $assoc_args['file'] ?? '' );
		if ( '' === $path || ! is_readable( $path ) ) {
			\WP_CLI::error( 'Give a CSV file that can be read, with --file=<path>.' );
			return;
		}
		try {
			$result = self::run_import(
				(string) ( $args[0] ?? '' ),
				(string) file_get_contents( $path ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file named on the command line.
				isset( $assoc_args['update'] ),
				(string) ( $assoc_args['client'] ?? '' )
			);
		} catch ( \Throwable $error ) {
			\WP_CLI::error( $error->getMessage() );
			return;
		}
		foreach ( (array) $result['skipped'] as $one ) {
			\WP_CLI::warning( sprintf( 'Row %d: %s', (int) $one['row'], (string) $one['reason'] ) );
		}
		\WP_CLI::success( sprintf( '%d created, %d corrected, %d skipped.', (int) $result['created'], (int) $result['updated'], count( (array) $result['skipped'] ) ) );
	}

	/**
	 * The import itself, for the command and its tests.
	 *
	 * @param string $type   clients | contacts.
	 * @param string $csv    The file's text; its first row names the columns.
	 * @param bool   $update Correct the ones already there.
	 * @param string $client For contacts: their client's uid.
	 * @return array{created: int, updated: int, skipped: array<int, array{row: int, reason: string}>}
	 * @throws \InvalidArgumentException When the type is not one it imports.
	 */
	public static function run_import( string $type, string $csv, bool $update = false, string $client = '' ): array {
		if ( ! in_array( $type, array( 'clients', 'contacts' ), true ) ) {
			throw new \InvalidArgumentException( 'Import clients or contacts.' );
		}
		$rows   = self::csv_rows( $csv );
		$actor  = \Cliezoo\Platform\Permissions\Actor::system( 'cli' );
		$plugin = cliezoo();
		if ( 'clients' === $type ) {
			return $plugin->get( \Cliezoo\Platform\Clients\ClientTools::class )->import( $actor, $rows, $update );
		}
		return \Cliezoo\Platform\Contacts\ContactActions::import(
			$plugin,
			$actor,
			array(
				'rows'   => $rows,
				'update' => $update,
				'client' => $client,
			)
		);
	}

	/**
	 * A CSV's rows as column => value, the first row naming the columns.
	 * Quoted cells with commas and line breaks are read as one cell.
	 *
	 * @param string $csv The text.
	 * @return array<int, array<string, string>>
	 */
	public static function csv_rows( string $csv ): array {
		// A spreadsheet saved with a byte-order mark keeps it on the first
		// column's name otherwise.
		$csv    = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $csv );
		$handle = fopen( 'php://memory', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- An in-memory buffer for fgetcsv.
		fwrite( $handle, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- As above.
		rewind( $handle );
		$head = fgetcsv( $handle, 0, ',', '"', '' );
		$out  = array();
		if ( is_array( $head ) ) {
			$keys = array_map( static fn( $one ): string => strtolower( trim( (string) $one ) ), $head );
			while ( false !== ( $line = fgetcsv( $handle, 0, ',', '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- The usual way to read a CSV.
				if ( array( null ) === $line ) {
					continue;
				}
				$row = array();
				foreach ( $keys as $at => $key ) {
					if ( '' !== $key ) {
						$row[ $key ] = (string) ( $line[ $at ] ?? '' );
					}
				}
				$out[] = $row;
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pairs with the fopen above.
		return $out;
	}

	/**
	 * Writes every row of a record type to CSV.
	 *
	 * The app's own export is built in the browser and stops at 5,000 rows;
	 * this one streams straight from the database, so it has no ceiling.
	 *
	 * ## OPTIONS
	 *
	 * <entity>
	 * : The record type, e.g. clients.
	 *
	 * [--file=<path>]
	 * : Where to write it. Defaults to standard output.
	 *
	 * [--trashed]
	 * : Include records in the trash.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cliezoo export clients --file=clients.csv
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 * @return void
	 */
	public static function export( array $args = array(), array $assoc_args = array() ): void {
		$plugin = cliezoo();
		$name   = (string) ( $args[0] ?? '' );
		if ( ! $plugin->entities()->has( $name ) ) {
			\WP_CLI::error( sprintf( 'Unknown record type "%s".', $name ) );
			return;
		}
		$entity = $plugin->entities()->get( $name );
		if ( ! $entity->public ) {
			\WP_CLI::error( sprintf( '"%s" is internal and cannot be exported.', $name ) );
			return;
		}
		$path    = (string) ( $assoc_args['file'] ?? '' );
		$trashed = isset( $assoc_args['trashed'] );
		$handle  = '' !== $path ? fopen( $path, 'w' ) : fopen( 'php://stdout', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming to disk or the terminal; WP_Filesystem holds the whole file in memory.
		$columns = array_merge( array( 'uid' ), array_keys( $entity->fields ), array( 'created_at', 'updated_at' ) );
		$columns = array_values( array_unique( array_filter( $columns, array( $entity, 'has_column' ) ) ) );
		// The same writer as the app's export, formula guard and all: a
		// name typed as =HYPERLINK(...) stays text here too (G-0318, G-0381).
		fwrite( $handle, Csv::line( $columns ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming, as above.

		$after = 0;
		$rows  = 0;
		while ( true ) {
			$batch = $plugin->service( $name )->repository()->batch( $after, 500, $trashed );
			if ( ! $batch ) {
				break;
			}
			foreach ( $batch as $row ) {
				$line = array();
				foreach ( $columns as $column ) {
					$value  = $row[ $column ] ?? '';
					$line[] = $value;
				}
				fwrite( $handle, Csv::line( $line ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming, as above.
				$after = (int) $row['id'];
				++$rows;
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pairs with the fopen above.
		if ( '' !== $path ) {
			\WP_CLI::success( sprintf( 'Wrote %d row(s) to %s.', $rows, $path ) );
		}
	}
}
