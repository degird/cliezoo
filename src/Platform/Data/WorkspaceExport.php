<?php
/**
 * Everything the workspace holds, as one file.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Data;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * A studio's own data, in a format anybody can read, on request.
 *
 * The point of this is leaving. A studio that cannot get its work out of a tool
 * is a studio held by it, so the export is every table this plugin owns, as
 * plain JSON, with the settings beside the records — and nothing about it needs
 * us: no account, no service, no upload.
 *
 * Two things are deliberately left out. Secrets, because an export is a file
 * that gets emailed, put in a Dropbox and forgotten, and a copy of a workspace
 * containing live payment keys is a breach waiting for a laptop to go missing.
 * And file contents, because the files are already files — the export names them
 * and where they are, and a studio takes the uploads folder with them.
 */
final class WorkspaceExport {

	/**
	 * How many rows of one table go into one export.
	 *
	 * A cap rather than everything, because an export that runs out of memory
	 * leaves a studio with nothing at all. When a table is capped the export
	 * says so against that table by name.
	 */
	private const PER_TABLE = 20000;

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
	 * The whole workspace.
	 *
	 * @param Actor $actor  Who is asking.
	 * @param bool  $notify Whether to tell them it is done; a background
	 *                      export tells them itself, with where to find it.
	 * @return array<string, mixed>
	 * @throws ActionError When this is not theirs to ask for.
	 */
	public function everything( Actor $actor, bool $notify = true ): array {
		if ( ! $actor->is_admin() && ! $actor->allows( 'data_export' ) ) {
			throw ActionError::forbidden();
		}

		$records = array();
		$counts  = array();
		$capped  = array();

		/**
		 * Tables that never leave in an export: a person's own and private
		 * (an add-on's assistant conversations), or rebuilt from the rest.
		 *
		 * @param string[] $skip Entity names.
		 */
		$skip = array_map( 'strval', (array) apply_filters( 'cliezoo_export_skips', array() ) );
		foreach ( $this->plugin->entities()->all() as $name => $entity ) {
			if ( in_array( (string) $name, $skip, true ) ) {
				continue;
			}
			$rows = $this->rows_of( $entity->table() );
			if ( count( $rows ) >= self::PER_TABLE ) {
				$capped[] = (string) $name;
			}
			$records[ (string) $name ] = array_map(
				array( $this, 'without_secrets' ),
				$rows
			);
			$counts[ (string) $name ]  = count( $rows );
		}

		do_action(
			'cliezoo_audit',
			'workspace_exported',
			array( 'tables' => count( $records ) )
		);
		// A record in the person's own inbox of when everything left the
		// building, beside the audit entry.
		if ( $notify && $actor->member_id ) {
			do_action(
				'cliezoo_notify',
				'export.ready',
				array( (int) $actor->member_id ),
				array(
					'title' => sprintf(
						/* translators: %d: how many kinds of record. */
						__( 'Your workspace export is done: %d kinds of record, as JSON.', 'cliezoo' ),
						count( $records )
					),
					'path'  => '/settings/data',
				)
			);
		}

		return array(
			'exported_at' => gmdate( 'c' ),
			'site'        => home_url(),
			'version'     => defined( 'CLIEZOO_VERSION' ) ? CLIEZOO_VERSION : '',
			// The configuration, beside the records it applies to: a workspace
			// restored without its settings is a workspace that behaves
			// differently.
			'settings'    => $this->settings(),
			'counts'      => $counts,
			'capped'      => $capped,
			'records'     => $records,
			'about'       => __(
				'Every record this plugin holds, as JSON. Secrets are left out on purpose — a copy of a workspace carrying live keys is a breach waiting for a lost laptop. Files are named rather than included: take your uploads folder with you.',
				'cliezoo'
			),
		);
	}

	/**
	 * Every module's settings, module by module.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function settings(): array {
		$out = array();
		foreach ( $this->plugin->settings()->modules() as $module ) {
			// A secret is named as set, never carried: a copy of a workspace
			// holding its keys, even encrypted, is one more place they are.
			$out[ (string) $module ] = \Cliezoo\Platform\Settings\SettingsActions::mask_secrets(
				$this->plugin->settings()->all( (string) $module ),
				$this->plugin->settings()->schema( (string) $module )
			);
		}
		return $out;
	}

	/**
	 * What one table holds.
	 *
	 * @param string $table The table.
	 * @return array<int, array<string, mixed>>
	 */
	private function rows_of( string $table ): array {
		global $wpdb;

		$sql = "SELECT * FROM {$table} ORDER BY id ASC LIMIT " . (int) self::PER_TABLE; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name comes from the entity registry.

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- An export reads every row by design.
		return (array) $wpdb->get_results( $sql, ARRAY_A );
	}

	/**
	 * Columns ending in _key that are names, not keys: a custom field's
	 * key is what it is called, and an export that blanked it carried
	 * field definitions nobody could put back.
	 */
	private const NAMES = array( 'field_key', 'object_key', 'builtin_key', 'role_key', 'template_key', 'default_key', 'run_key' );

	/**
	 * One row, with anything secret taken out.
	 *
	 * Named columns rather than guessing, and named generously: a token's
	 * cipher, a passcode's hash, an encrypted key. Being wrong in this
	 * direction costs an exporter one column; being wrong the other way puts a
	 * payment key in a file somebody emails.
	 *
	 * @param array<string, mixed> $row The row.
	 * @return array<string, mixed>
	 */
	private function without_secrets( array $row ): array {
		foreach ( array_keys( $row ) as $column ) {
			$column = (string) $column;
			if ( in_array( $column, self::NAMES, true ) ) {
				continue;
			}
			if (
				str_contains( $column, 'secret' )
				|| str_contains( $column, 'cipher' )
				|| str_contains( $column, 'token' )
				|| str_contains( $column, 'password' )
				|| str_contains( $column, 'passcode' )
				|| str_contains( $column, 'signature_data' )
				|| str_ends_with( $column, '_key' )
				|| str_ends_with( $column, '_hash' )
			) {
				$row[ $column ] = null;
			}
		}
		return $row;
	}

	/**
	 * How long a finished export is kept for its link, in seconds.
	 */
	public const KEEP = 7 * DAY_IN_SECONDS;

	/** The job that builds one. */
	public const JOB = 'workspace_export';

	/** Where the finished exports are listed: token => member, when. */
	private const LIST = 'cliezoo_workspace_exports';

	/** When the workspace last asked for one in the background. */
	private const LAST = 'cliezoo_workspace_export_last';

	/**
	 * Hooks: the job, and clearing out old files once a day.
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_action(
			'cliezoo_job_' . self::JOB,
			function ( array $args ): void {
				$this->build( (int) ( $args['member'] ?? 0 ) );
			}
		);
		add_action( 'cliezoo_every_day', array( $this, 'sweep' ) );
	}

	/**
	 * Asks for the whole workspace to be made in the background, and the
	 * person told — in the app and by email — when it is ready.
	 *
	 * The email carries a link to sign in and take it, never the file: a
	 * copy of a workspace in an inbox is one more copy to lose. Once a day,
	 * because it reads every table there is.
	 *
	 * @param Actor $actor Who is asking.
	 * @return array{queued: bool, next: string}
	 * @throws ActionError When it is not theirs to ask for, or was asked for today.
	 */
	public function later( Actor $actor ): array {
		if ( ! $actor->is_admin() && ! $actor->allows( 'data_export' ) ) {
			throw ActionError::forbidden();
		}
		// Once a day for each person, so one person's export never stops
		// another's.
		$asked = (array) get_option( self::LAST, array() );
		$last  = (int) ( $asked[ $actor->member_id ] ?? 0 );
		if ( $last > 0 && time() - $last < DAY_IN_SECONDS ) {
			throw ActionError::rate_limited(
				__( 'The workspace was exported in the background less than a day ago. Take that one, or take it now from this page.', 'cliezoo' ),
				DAY_IN_SECONDS - ( time() - $last )
			);
		}
		$asked[ $actor->member_id ] = time();
		update_option( self::LAST, $asked, false );
		$this->plugin->get( \Cliezoo\Infrastructure\Jobs\Jobs::class )->queue( self::JOB, array( 'member' => $actor->member_id ) );
		return array(
			'queued' => true,
			'next'   => gmdate( 'c', time() + DAY_IN_SECONDS ),
		);
	}

	/**
	 * Builds one for a member, keeps it privately and tells them.
	 *
	 * @param int $member Who asked.
	 * @return string The token it is kept under, or '' when nothing was made.
	 */
	public function build( int $member ): string {
		$found = $member > 0 ? $this->plugin->service( 'members' )->repository()->find( $member ) : null;
		if ( ! is_array( $found ) || 'active' !== (string) ( $found['status'] ?? '' ) || (int) ( $found['user_id'] ?? 0 ) <= 0 ) {
			return '';
		}
		$actor = $this->plugin->get( \Cliezoo\Platform\Members\Members::class )->actor_for( (int) $found['user_id'] )->via( 'job' );
		try {
			$data = $this->everything( $actor, false );
		} catch ( ActionError $error ) {
			// No longer allowed to: nothing is made as them.
			unset( $error );
			return '';
		}

		// The token in the link and the file's name are two different
		// random strings, and only a hash of the token is kept: a link that
		// escapes is not a path to the file, and the file's name is not a
		// way to ask for it.
		$token = wp_generate_password( 32, false );
		$file  = wp_generate_password( 40, false ) . '.json';
		$dir   = $this->folder( true );
		file_put_contents( $dir . '/' . $file, (string) wp_json_encode( $data ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A private folder the plugin owns.
		$list                             = (array) get_option( self::LIST, array() );
		$list[ hash( 'sha256', $token ) ] = array(
			'member' => $member,
			'at'     => time(),
			'file'   => $file,
		);
		update_option( self::LIST, $list, false );

		do_action(
			'cliezoo_notify',
			'export.ready',
			array( $member ),
			array(
				'title' => sprintf(
					/* translators: %d: how many days it is kept. */
					__( 'Your workspace export is ready to take. It is kept for %d days.', 'cliezoo' ),
					(int) ( self::KEEP / DAY_IN_SECONDS )
				),
				'path'  => '/settings/data?export=' . $token,
			)
		);
		return $token;
	}

	/**
	 * A finished export, for the person it was made for.
	 *
	 * @param Actor  $actor Who is taking it.
	 * @param string $token Which one.
	 * @return array{name: string, json: string}
	 * @throws ActionError When it is not theirs, or has gone.
	 */
	public function file( Actor $actor, string $token ): array {
		if ( ! $actor->is_admin() && ! $actor->allows( 'data_export' ) ) {
			throw ActionError::forbidden();
		}
		$list = (array) get_option( self::LIST, array() );
		$one  = preg_match( '/^[A-Za-z0-9]{32}$/', $token ) ? ( $list[ hash( 'sha256', $token ) ] ?? null ) : null;
		if ( ! is_array( $one ) || ! preg_match( '/^[A-Za-z0-9]{40}\.json$/', (string) ( $one['file'] ?? '' ) ) ) {
			throw ActionError::not_found();
		}
		// The person who asked, or somebody who runs the place.
		if ( (int) $one['member'] !== $actor->member_id && ! $actor->is_admin() ) {
			throw ActionError::forbidden();
		}
		$path = $this->folder( false ) . '/' . (string) $one['file'];
		if ( ! is_file( $path ) ) {
			throw ActionError::not_found();
		}
		return array(
			'name' => 'cliezoo-' . gmdate( 'Y-m-d', (int) $one['at'] ) . '.json',
			'json' => (string) file_get_contents( $path ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A private file the plugin wrote.
		);
	}

	/**
	 * Removes exports older than they are kept for.
	 *
	 * @return void
	 */
	public function sweep(): void {
		$list = (array) get_option( self::LIST, array() );
		$dir  = $this->folder( false );
		foreach ( $list as $key => $one ) {
			if ( time() - (int) ( $one['at'] ?? 0 ) > self::KEEP ) {
				$file = (string) ( $one['file'] ?? '' );
				if ( '' !== $dir && preg_match( '/^[A-Za-z0-9]{40}\.json$/', $file ) && is_file( $dir . '/' . $file ) ) {
					wp_delete_file( $dir . '/' . $file );
				}
				unset( $list[ $key ] );
			}
		}
		update_option( self::LIST, $list, false );
	}

	/**
	 * The private folder exports are kept in.
	 *
	 * @param bool $make Whether to make it.
	 * @return string '' when it is not there.
	 */
	private function folder( bool $make ): string {
		// The same private place files are kept: Cliezoo's folder in uploads,
		// denied to Apache and IIS. Only JSON data is written here.
		$dir = \Cliezoo\Infrastructure\Storage\LocalDriver::base() . '/exports';
		if ( $make && ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( is_dir( $dir ) ) {
			\Cliezoo\Infrastructure\Storage\LocalDriver::protect( $dir );
			return $dir;
		}
		return '';
	}
}
