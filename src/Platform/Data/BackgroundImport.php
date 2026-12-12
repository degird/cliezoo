<?php
/**
 * A spreadsheet too big for one request, imported in the background.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Data;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Csv;
use Cliezoo\Core\Plugin;
use Cliezoo\Infrastructure\Jobs\Jobs;
use Cliezoo\Platform\Members\Members;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fifty thousand rows, a thousand at a time, carrying on where it stopped.
 *
 * The browser reads the file and hands it over in parts, each kept in the
 * private uploads folder; when the last part is in, a job imports one part
 * at a time as the person who started it, through the same code as an
 * import in one go. The import's record is the progress bar, the report of
 * the rows left out and the undo: what every part made and changed is added
 * to it, so putting it back puts back the whole file.
 *
 * Handing over can stop — a laptop closes — and carry on from the part the
 * server says it has. Importing can stop too: a part is only counted once it
 * is written and its file removed, so a job that dies half way starts that
 * part again, where a row already made is found by its match and left.
 */
final class BackgroundImport {

	/** The most rows one file may have. */
	public const MAX = 100000;

	/** How long a file handed over but never started is kept, in seconds. */
	private const STALE = 2 * DAY_IN_SECONDS;

	/** How many unfinished uploads one person may have open at once. */
	private const OPEN = 3;

	/** The job that imports the next part. */
	public const JOB = 'import_part';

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
	 * Hooks: the job, and the minute tick for a site with no job runner.
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_action( 'cliezoo_job_' . self::JOB, fn( array $args ) => $this->step( (string) ( $args['uid'] ?? '' ) ) );
		add_action( 'cliezoo_every_minute', array( $this, 'catch_up' ) );
		add_action( 'cliezoo_every_day', array( $this, 'sweep' ) );
	}

	/**
	 * Clears away files handed over but never started: after two days an
	 * unfinished upload is not coming back, and its rows are somebody's data
	 * sitting on a disk for nothing.
	 *
	 * @return void
	 */
	public function sweep(): void {
		$repo = $this->plugin->service( 'imports' )->repository();
		foreach ( $repo->where( array( 'status' => 'staging' ), 'id', 200 ) as $row ) {
			if ( strtotime( (string) ( $row['created_at'] ?? '' ) . ' UTC' ) < time() - self::STALE ) {
				$this->remove( (string) $row['uid'] );
				$repo->update( (int) $row['id'], array( 'status' => 'undone' ) );
			}
		}
	}

	/**
	 * Starts one: says what is coming and how it is to be read.
	 *
	 * @param Actor                $actor Who is importing.
	 * @param string               $kind  Entity name.
	 * @param array<string, mixed> $in    total, mapping, match, update, source.
	 * @return array<string, mixed> Where it stands.
	 * @throws ActionError When there is nothing to import, or too much.
	 */
	public function open( Actor $actor, string $kind, array $in ): array {
		$total = (int) ( $in['total'] ?? 0 );
		if ( $total < 1 ) {
			throw ActionError::validation( __( 'There are no rows to import.', 'cliezoo' ) );
		}
		if ( $total > self::MAX ) {
			throw ActionError::validation(
				sprintf(
					/* translators: %s: the most rows one file may have. */
					__( 'One file takes at most %s rows. Split it and import each part.', 'cliezoo' ),
					number_format_i18n( self::MAX )
				)
			);
		}
		// A few at a time for each person, so an upload left half done is
		// not a way to fill the disk.
		$open = $this->plugin->service( 'imports' )->repository()->where(
			array(
				'status'     => 'staging',
				'created_by' => $actor->member_id,
			),
			'id',
			self::OPEN + 1
		);
		if ( count( $open ) >= self::OPEN ) {
			throw ActionError::conflict( __( 'You have files half sent already. Finish or leave one of those before starting another.', 'cliezoo' ) );
		}
		// The mapping is checked now, on nothing, rather than found wrong a
		// thousand rows in.
		$this->plugin->get( Importer::class )->preview( $actor, $kind, array(), $in );

		$row = $this->plugin->service( 'imports' )->repository()->insert(
			array(
				'entity'  => $kind,
				'source'  => mb_substr( (string) ( $in['source'] ?? '' ), 0, 60 ),
				'mapping' => (string) wp_json_encode( (array) ( $in['mapping'] ?? array() ) ),
				'options' => (string) wp_json_encode(
					array(
						'match'  => (string) ( $in['match'] ?? '' ),
						'update' => ! empty( $in['update'] ),
					)
				),
				'total'   => $total,
				'changes' => '[]',
				'refused' => '[]',
				'status'  => 'staging',
			),
			$actor->member_id ? $actor->member_id : null
		);
		return $this->status_of( (array) $row );
	}

	/**
	 * Takes one part of the file.
	 *
	 * @param Actor                            $actor  Who is importing.
	 * @param string                           $uid    The import.
	 * @param int                              $offset Where the part starts in the file.
	 * @param array<int, array<string, mixed>> $rows   The part.
	 * @return array<string, mixed> Where it stands.
	 * @throws ActionError When the part is not the one expected next.
	 */
	public function add( Actor $actor, string $uid, int $offset, array $rows ): array {
		$row = $this->mine( $actor, $uid );
		if ( 'staging' !== (string) $row['status'] ) {
			throw ActionError::conflict( __( 'This import has all its rows already.', 'cliezoo' ) );
		}
		$received = (int) $row['received'];
		// Parts arrive in order, so carrying on after a break is asking the
		// server what it has and sending the next one — never a part twice.
		if ( $offset !== $received ) {
			throw ActionError::conflict(
				sprintf(
					/* translators: %d: how many rows the server has. */
					__( 'The server has the first %d rows. Carry on from there.', 'cliezoo' ),
					$received
				),
				'cliezoo_import_offset'
			);
		}
		$rows = array_values( $rows );
		if ( ! $rows || count( $rows ) > Importer::LIMIT || $received + count( $rows ) > (int) $row['total'] ) {
			throw ActionError::validation(
				sprintf(
					/* translators: %d: rows in one part. */
					__( 'A part is between 1 and %d rows, and no more than the file said it had.', 'cliezoo' ),
					Importer::LIMIT
				)
			);
		}

		$dir = $this->folder( $uid, true );
		file_put_contents( $dir . '/' . sprintf( '%07d', $offset ) . '.json', (string) wp_json_encode( $rows, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A private folder the plugin owns.

		$this->plugin->service( 'imports' )->repository()->update( (int) $row['id'], array( 'received' => $received + count( $rows ) ) );
		return $this->status_of( (array) $this->plugin->service( 'imports' )->repository()->find( (int) $row['id'] ) );
	}

	/**
	 * Every part is in: import them.
	 *
	 * @param Actor  $actor Who is importing.
	 * @param string $uid   The import.
	 * @return array<string, mixed> Where it stands.
	 * @throws ActionError When parts are still missing.
	 */
	public function start( Actor $actor, string $uid ): array {
		$row = $this->mine( $actor, $uid );
		if ( 'staging' !== (string) $row['status'] ) {
			return $this->status_of( $row );
		}
		if ( (int) $row['received'] < (int) $row['total'] ) {
			throw ActionError::validation(
				sprintf(
					/* translators: 1: rows received, 2: rows in the file. */
					__( 'Only %1$d of %2$d rows have arrived. Send the rest first.', 'cliezoo' ),
					(int) $row['received'],
					(int) $row['total']
				)
			);
		}
		$this->plugin->service( 'imports' )->repository()->update( (int) $row['id'], array( 'status' => 'running' ) );
		$this->plugin->get( Jobs::class )->queue( self::JOB, array( 'uid' => $uid ), 0, true );
		return $this->status_of( (array) $this->plugin->service( 'imports' )->repository()->find( (int) $row['id'] ) );
	}

	/**
	 * Where one stands.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   The import.
	 * @return array<string, mixed>
	 */
	public function status( Actor $actor, string $uid ): array {
		return $this->status_of( $this->mine( $actor, $uid, Policy::VIEW ) );
	}

	/**
	 * The rows left out and why, as a spreadsheet.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   The import.
	 * @return array{name: string, csv: string, rows: int}
	 */
	public function refused_csv( Actor $actor, string $uid ): array {
		$row   = $this->mine( $actor, $uid, Policy::VIEW );
		$left  = $this->json( $row['refused'] ?? '[]' );
		$lines = array( Csv::line( array( __( 'Row', 'cliezoo' ), __( 'Why it was left out', 'cliezoo' ) ) ) );
		foreach ( $left as $one ) {
			$lines[] = Csv::line( array( (string) ( $one['row'] ?? '' ), (string) ( $one['reason'] ?? '' ) ) );
		}
		return array(
			'name' => sanitize_file_name( (string) $row['entity'] ) . '-left-out-' . gmdate( 'Y-m-d' ) . '.csv',
			'csv'  => implode( "\r\n", $lines ) . "\r\n",
			'rows' => count( $left ),
		);
	}

	/**
	 * Imports the next part, and queues the one after.
	 *
	 * @param string $uid The import.
	 * @return void
	 */
	public function step( string $uid ): void {
		// One part at a time per import: the job and the minute tick could
		// both take the same part, and each queued another, so chains of
		// jobs multiplied and a part could go in twice (G-0324). Whoever
		// does not get the lock leaves it to whoever has it.
		global $wpdb;
		$lock = 'cliezoo_import_' . md5( $uid );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A named lock, not data.
			return;
		}
		try {
			$this->step_alone( $uid );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A named lock, not data.
		}
	}

	/**
	 * Imports the next part, holding the import's lock.
	 *
	 * @param string $uid The import.
	 * @return void
	 */
	private function step_alone( string $uid ): void {
		$repo = $this->plugin->service( 'imports' )->repository();
		$row  = $repo->find_by_uid( $uid );
		if ( ! is_array( $row ) || 'running' !== (string) $row['status'] ) {
			return;
		}
		$dir   = $this->folder( $uid, false );
		$parts = '' !== $dir ? (array) glob( $dir . '/*.json' ) : array();
		sort( $parts );
		$next = (string) ( $parts[0] ?? '' );

		if ( '' === $next ) {
			$this->finish( $row );
			return;
		}

		$actor = $this->actor_for( $row );
		if ( ! $actor ) {
			// Whoever started it has gone: nothing more is imported as them.
			$repo->update( (int) $row['id'], array( 'status' => 'done' ) );
			$this->remove( $uid );
			return;
		}

		$offset  = (int) basename( $next, '.json' );
		$rows    = $this->json( (string) file_get_contents( $next ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A private file the plugin wrote.
		$options = $this->json( $row['options'] ?? '{}' );
		try {
			$said = $this->plugin->get( Importer::class )->chunk(
				$actor,
				(string) $row['entity'],
				$rows,
				array(
					'mapping' => $this->json( $row['mapping'] ?? '{}' ),
					'match'   => (string) ( $options['match'] ?? '' ),
					'update'  => ! empty( $options['update'] ),
				),
				$offset
			);
		} catch ( ActionError $error ) {
			// A part that cannot be imported at all — the person lost the
			// right to, say — is reported as left out, row by row, rather
			// than tried again every minute for ever.
			$said = array(
				'made'    => 0,
				'changed' => 0,
				'changes' => array(),
				'rows'    => array_map(
					static fn( int $at ): array => array(
						'row'    => $offset + $at + 1,
						'what'   => 'left',
						'reason' => $error->getMessage(),
					),
					array_keys( $rows )
				),
			);
		}

		$left = array_values(
			array_map(
				static fn( array $one ): array => array(
					'row'    => (int) $one['row'],
					'reason' => (string) ( $one['reason'] ?? '' ),
				),
				array_filter( $said['rows'], static fn( array $one ): bool => 'left' === ( $one['what'] ?? '' ) )
			)
		);
		$repo->update(
			(int) $row['id'],
			array(
				'made'      => (int) $row['made'] + $said['made'],
				'changed'   => (int) $row['changed'] + $said['changed'],
				'untouched' => (int) $row['untouched'] + count( $left ),
				'done_rows' => (int) $row['done_rows'] + count( $rows ),
				'changes'   => (string) wp_json_encode( array_merge( $this->json( $row['changes'] ?? '[]' ), $said['changes'] ) ),
				'refused'   => (string) wp_json_encode( array_merge( $this->json( $row['refused'] ?? '[]' ), $left ) ),
			)
		);
		// Counted, then removed: a part is never imported twice once its
		// work is on the record.
		wp_delete_file( $next );

		// One job waiting for the next part, never two.
		$this->plugin->get( Jobs::class )->queue( self::JOB, array( 'uid' => $uid ), 0, true );
	}

	/**
	 * For a site with no job runner: one part of each running import a minute.
	 *
	 * @return void
	 */
	public function catch_up(): void {
		foreach ( $this->plugin->service( 'imports' )->repository()->where( array( 'status' => 'running' ), 'id', 5 ) as $row ) {
			// Only an import with no job waiting for it: where one is, the
			// job runner is doing the work, and stepping here as well ran
			// two chains side by side (G-0324).
			$payload = array( self::JOB, array( 'uid' => (string) $row['uid'] ) );
			if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( 'cliezoo_run_job', $payload, Jobs::GROUP ) ) {
				continue;
			}
			$this->step( (string) $row['uid'] );
		}
	}

	/**
	 * The last part is in: say so, and tidy up.
	 *
	 * @param array<string, mixed> $row The import.
	 * @return void
	 */
	private function finish( array $row ): void {
		$repo = $this->plugin->service( 'imports' )->repository();
		$repo->update( (int) $row['id'], array( 'status' => 'done' ) );
		$this->remove( (string) $row['uid'] );
		$row = (array) $repo->find( (int) $row['id'] );

		$member = (int) ( $row['created_by'] ?? 0 );
		if ( $member > 0 ) {
			do_action(
				'cliezoo_notify',
				'import.finished',
				array( $member ),
				array(
					'title'  => sprintf(
						/* translators: 1: how many were added, 2: how many were changed, 3: how many were left out. */
						__( 'Import finished: %1$d added, %2$d changed, %3$d left out', 'cliezoo' ),
						(int) $row['made'],
						(int) $row['changed'],
						(int) $row['untouched']
					),
					'entity' => $this->plugin->entities()->get( 'imports' ),
					'row'    => $row,
				)
			);
		}
		do_action(
			'cliezoo_audit',
			'import_run',
			array(
				'object_type' => 'imports',
				'object_id'   => (int) $row['id'],
				'entity'      => (string) $row['entity'],
				'made'        => (int) $row['made'],
				'changed'     => (int) $row['changed'],
			)
		);
	}

	/**
	 * The person the import runs as: whoever started it, while they still
	 * may import.
	 *
	 * @param array<string, mixed> $row The import.
	 * @return Actor|null
	 */
	private function actor_for( array $row ): ?Actor {
		$member = (int) ( $row['created_by'] ?? 0 );
		$found  = $member > 0 ? $this->plugin->service( 'members' )->repository()->find( $member ) : null;
		if ( ! is_array( $found ) || 'active' !== (string) ( $found['status'] ?? '' ) || (int) ( $found['user_id'] ?? 0 ) <= 0 ) {
			return null;
		}
		return $this->plugin->get( Members::class )->actor_for( (int) $found['user_id'] )->via( 'job' );
	}

	/**
	 * An import this person started, or one they may see.
	 *
	 * @param Actor  $actor  Who is asking.
	 * @param string $uid    The import.
	 * @param string $action What they are doing.
	 * @return array<string, mixed>
	 * @throws ActionError When it is not theirs.
	 */
	private function mine( Actor $actor, string $uid, string $action = Policy::UPDATE ): array {
		$row = (array) $this->plugin->service( 'imports' )->load( $actor, $uid, $action );
		if ( Policy::UPDATE === $action && (int) ( $row['created_by'] ?? 0 ) !== $actor->member_id && ! $actor->is_admin() ) {
			throw ActionError::forbidden();
		}
		return $row;
	}

	/**
	 * What somebody is told about where it stands.
	 *
	 * @param array<string, mixed> $row The import.
	 * @return array<string, mixed>
	 */
	private function status_of( array $row ): array {
		return array(
			'uid'       => (string) $row['uid'],
			'status'    => (string) $row['status'],
			'total'     => (int) ( $row['total'] ?? 0 ),
			'received'  => (int) ( $row['received'] ?? 0 ),
			'done_rows' => (int) ( $row['done_rows'] ?? 0 ),
			'made'      => (int) ( $row['made'] ?? 0 ),
			'changed'   => (int) ( $row['changed'] ?? 0 ),
			'left_out'  => (int) ( $row['untouched'] ?? 0 ),
		);
	}

	/**
	 * The folder an import's parts wait in.
	 *
	 * @param string $uid  The import.
	 * @param bool   $make Whether to make it.
	 * @return string '' when it is not there.
	 */
	private function folder( string $uid, bool $make ): string {
		// The same private place files are kept: Cliezoo's folder in uploads,
		// denied to Apache and IIS. Only JSON data is written here.
		// Named with a keyed hash of the import, so the folder cannot be found
		// from its public id; one an older version made by that id is used
		// until it is done.
		$base   = \Cliezoo\Infrastructure\Storage\LocalDriver::base() . '/imports/';
		$legacy = $base . sanitize_file_name( $uid );
		$dir    = is_dir( $legacy ) ? $legacy : $base . substr( hash_hmac( 'sha256', $uid, wp_salt( 'auth' ) ), 0, 40 );
		if ( $make && ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( is_dir( $dir ) ) {
			\Cliezoo\Infrastructure\Storage\LocalDriver::protect( $dir );
			return $dir;
		}
		return '';
	}

	/**
	 * Removes an import's parts and their folder.
	 *
	 * @param string $uid The import.
	 * @return void
	 */
	private function remove( string $uid ): void {
		$dir = $this->folder( $uid, false );
		if ( '' === $dir ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $name ) {
			if ( is_file( $dir . '/' . $name ) ) {
				wp_delete_file( $dir . '/' . $name );
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Emptied just above.
	}

	/**
	 * A JSON column or file, as an array.
	 *
	 * @param mixed $value The value.
	 * @return array<mixed>
	 */
	private function json( $value ): array {
		if ( is_array( $value ) ) {
			return $value;
		}
		$decoded = json_decode( (string) $value, true );
		return is_array( $decoded ) ? $decoded : array();
	}
}
