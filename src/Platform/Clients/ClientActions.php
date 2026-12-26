<?php
/**
 * Client actions beyond create, read, update and delete.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Clients;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\Actions\Op;
use Cliezoo\Core\Data\ListQuery;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * Merging two records that are the same company, the health score and its
 * working, everything the workspace holds about one client as data, and
 * turning the portal off without losing anything (cliezoo.md §6.5).
 *
 * As everywhere else in the action layer, `allow` answers "may this kind of
 * person do this at all" and the work itself loads each record through the
 * policy — so a record somebody cannot see fails as a missing record rather
 * than as an error inside a permission check.
 */
final class ClientActions {

	/**
	 * The route path for one client.
	 */
	private const ONE = '/clients/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * Registers the actions.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	public static function register( ActionRegistry $registry, Plugin $plugin ): void {
		self::reading( $registry, $plugin );

		$tools = static fn(): ClientTools => $plugin->get( ClientTools::class );
		$edits = static fn( Actor $actor ): bool => $actor->is_staff() && ( $actor->is_admin() || $actor->allows( 'clients_edit' ) );

		$registry->add(
			Op::make( 'clients.related', __( 'What belongs to a client', 'cliezoo' ) )
				->describe( __( 'How many contacts, projects, files and so on belong to a client, before it is deleted.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() )
				->run( static fn( Actor $actor, array $in ): array => $tools()->related( $actor, (string) $in['uid'] ) )
				->rest( 'GET', self::ONE . '/related' )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);

		$registry->add(
			Op::make( 'clients.trash_with', __( 'Delete a client, and what belongs to it', 'cliezoo' ) )
				->describe( __( 'Puts a client in the trash, and with it the kinds of what belongs to it that you choose. All of it can be brought back from the trash.', 'cliezoo' ) )
				->input(
					array(
						'uid'  => Op::uid(),
						'with' => array(
							'type'     => 'array',
							'items'    => array(
								'type'      => 'string',
								'maxLength' => 40,
							),
							'maxItems' => 20,
							'default'  => array(),
						),
					)
				)
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() )
				->run( static fn( Actor $actor, array $in ): array => $tools()->trash( $actor, (string) $in['uid'], (array) ( $in['with'] ?? array() ) ) )
				->rest( 'POST', self::ONE . '/trash' )
				->with( array( 'destructive' => true ) )
		);

		$registry->add(
			Op::make( 'clients.import', __( 'Import clients', 'cliezoo' ) )
				->describe( __( 'Takes rows from a spreadsheet and makes one client per row; a client with the same name is skipped, or corrected when asked.', 'cliezoo' ) )
				->input(
					array(
						'rows'   => array(
							'type'     => 'array',
							'required' => true,
							'maxItems' => ClientTools::IMPORT_LIMIT,
							'items'    => array( 'type' => 'object' ),
						),
						'update' => array( 'type' => 'boolean' ),
					)
				)
				// A bulk import is an import, so it takes the import right as
				// well as the right to edit clients (F-0367).
				->allow( static fn( Actor $actor ): bool => $edits( $actor ) && ( $actor->is_admin() || $actor->allows( 'data_import' ) ) )
				->run( static fn( Actor $actor, array $in ): array => $tools()->import( $actor, (array) $in['rows'], ! empty( $in['update'] ) ) )
				->rest( 'POST', '/clients/import' )
		);

		$registry->add(
			Op::make( 'clients.merge', __( 'Merge two clients', 'cliezoo' ) )
				->describe( __( 'Moves everything from one client to another and trashes the one that was merged away.', 'cliezoo' ) )
				->input(
					array(
						'uid'  => Op::uid(),
						'into' => Op::uid(),
					)
				)
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() && ( $actor->is_admin() || $actor->allows( 'clients_edit' ) ) )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin ): array {
						// Both sides are checked as what they are: the record
						// that survives is being edited, the one that does not
						// is being deleted.
						$plugin->service( 'clients' )->load( $actor, (string) $in['uid'], Policy::DELETE );
						$plugin->service( 'clients' )->load( $actor, (string) $in['into'], Policy::UPDATE );
						return $plugin->get( Clients::class )->merge( $actor, (string) $in['uid'], (string) $in['into'] );
					}
				)
				->rest( 'POST', self::ONE . '/merge' )
				// Not an ability: merging is irreversible enough that it is a
				// person's decision, not an agent's.
				->with(
					array(
						'destructive' => true,
						'ability'     => false,
					)
				)
		);

		$registry->add(
			Op::make( 'clients.portal', __( 'Turn portal access on or off', 'cliezoo' ) )
				->describe( __( 'Switching it off signs this client\'s people out everywhere and stops them signing in. Nothing is deleted.', 'cliezoo' ) )
				->input(
					array(
						'uid'    => Op::uid(),
						'active' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					)
				)
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() && ( $actor->is_admin() || $actor->allows( 'clients_invite' ) ) )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin ): array {
						$row    = $plugin->service( 'clients' )->load( $actor, (string) $in['uid'], Policy::UPDATE );
						$active = (bool) $in['active'];
						$plugin->service( 'clients' )->repository()->update( (int) $row['id'], array( 'portal_active' => $active ? 1 : 0 ) );
						/**
						 * A client's portal access was turned on or off.
						 *
						 * Contacts (M1-02) end their people's sessions on this.
						 *
						 * @param int   $client_id Client id.
						 * @param bool  $active    Whether the portal is on.
						 * @param Actor $actor     Who changed it.
						 */
						do_action( 'cliezoo_client_portal_changed', (int) $row['id'], $active, $actor );
						do_action( 'cliezoo_audit', $active ? 'client_portal_enabled' : 'client_portal_disabled', array( 'client' => (string) $row['uid'] ) );
						return array( 'portal_active' => $active );
					}
				)
				->rest( 'POST', self::ONE . '/portal' )
				// Who may sign in is never an agent's decision.
				->with(
					array(
						'destructive' => true,
						'ability'     => false,
					)
				)
		);

		$registry->add(
			Op::make( 'clients.export', __( 'Export everything about a client', 'cliezoo' ) )
				->describe( __( 'The client, its addresses, billing profiles and activity, as data. Also what a GDPR request asks for.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() && ( $actor->is_admin() || $actor->allows( 'data_export' ) ) )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin ): array {
						$row = $plugin->service( 'clients' )->load( $actor, (string) $in['uid'] );
						do_action( 'cliezoo_audit', 'client_exported', array( 'client' => (string) $row['uid'] ) );
						return self::export( $plugin, $actor, $row );
					}
				)
				->rest( 'GET', self::ONE . '/export' )
				->readonly()
				// Not an ability: this is everything about one client in one
				// answer, which is a person's decision to ask for.
				->with( array( 'ability' => false ) )
		);
	}

	/**
	 * Registers the reading actions an agent is most likely to want.
	 *
	 * @param ActionRegistry $registry Registry.
	 * @param Plugin         $plugin   Plugin.
	 * @return void
	 */
	private static function reading( ActionRegistry $registry, Plugin $plugin ): void {
		$registry->add(
			Op::make( 'clients.summary', __( 'Catch me up on a client', 'cliezoo' ) )
				->describe( __( 'One client in a paragraph: who owns it, how it is doing, and what is attached to it.', 'cliezoo' ) )
				->input( array( 'uid' => Op::uid() ) )
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() )
				->run(
					static function ( Actor $actor, array $in ) use ( $plugin ): array {
						$row = $plugin->service( 'clients' )->load( $actor, (string) $in['uid'] );
						return self::summary( $plugin, $actor, $row );
					}
				)
				->rest( 'GET', self::ONE . '/summary' )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);

		$registry->add(
			Op::make( 'clients.duplicates', __( 'Clients that look like this one', 'cliezoo' ) )
				->describe( __( 'Finds clients with the same name, email or website, so the same company is not added twice.', 'cliezoo' ) )
				->input(
					array(
						'name'    => Op::str( 200 ),
						'email'   => Op::str( 190 ),
						'website' => Op::str( 190 ),
						'exclude' => Op::uid( false ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- An input field of this operation (a client's uid), not a WP_Query argument.
					)
				)
				->allow( static fn( Actor $actor ): bool => $actor->is_staff() )
				->run(
					static fn( Actor $actor, array $in ): array => self::duplicates( $plugin, $actor, $in )
				)
				->rest( 'GET', '/clients/duplicates' )
				->readonly()
				->with( array( 'mcp' => 'read' ) )
		);
	}

	/**
	 * A client in a paragraph, with the counts behind it.
	 *
	 * Modules add their own lines as they land — open projects, unpaid
	 * invoices, the last message — through `cliezoo_client_summary`.
	 *
	 * @param Plugin               $plugin Plugin.
	 * @param Actor                $actor  Who asked.
	 * @param array<string, mixed> $row    The client.
	 * @return array<string, mixed>
	 */
	private static function summary( Plugin $plugin, Actor $actor, array $row ): array {
		$out = array(
			'client' => $plugin->service( 'clients' )->present( $actor, $row ),
			'counts' => array(
				'addresses'        => count( $plugin->service( 'client_locations' )->repository()->where( array( 'client_id' => (int) $row['id'] ) ) ),
				'billing_profiles' => count( $plugin->service( 'billing_profiles' )->repository()->where( array( 'client_id' => (int) $row['id'] ) ) ),
				// How many clients are part of this one, for a group that
				// keeps the brand while its companies keep the work.
				'clients'          => count( $plugin->service( 'clients' )->repository()->where( array( 'parent_id' => (int) $row['id'] ) ) ),
			),
			'lines'  => array(),
		);
		$out['lines'][] = sprintf(
			/* translators: 1: client name, 2: lifecycle stage or status. */
			__( '%1$s is %2$s.', 'cliezoo' ),
			(string) $row['name'],
			(string) ( $row['stage'] ?? $row['status'] )
		);
		// When they were last active, and what falls due next (G-0514).
		if ( ! empty( $row['last_activity_at'] ) ) {
			$out['lines'][] = sprintf(
				/* translators: %s: a date. */
				__( 'Last active on %s.', 'cliezoo' ),
				wp_date( get_option( 'date_format' ), (int) strtotime( (string) $row['last_activity_at'] . ' UTC' ) )
			);
		}
		$out['deadlines'] = self::deadlines( $plugin, $actor, $row );
		if ( $out['deadlines'] ) {
			$next           = $out['deadlines'][0];
			$out['lines'][] = sprintf(
				/* translators: 1: what is due, 2: a date. */
				__( 'Next due: %1$s on %2$s.', 'cliezoo' ),
				$next['label'],
				$next['due']
			);
		}

		/**
		 * Adds to a client summary (open projects, unpaid invoices, the last
		 * message). Each module adds its own line and counts.
		 *
		 * @param array $out   The summary so far.
		 * @param array $row   The client row.
		 * @param Actor $actor Who asked.
		 */
		return (array) apply_filters( 'cliezoo_client_summary', $out, $row, $actor );
	}

	/**
	 * What falls due next for a client, soonest first: unpaid invoices and
	 * unfinished tasks on its projects, as far as the asker may see them.
	 *
	 * @param Plugin               $plugin Plugin.
	 * @param Actor                $actor  Who asked.
	 * @param array<string, mixed> $row    The client.
	 * @return array<int, array{type: string, uid: string, label: string, due: string}>
	 */
	private static function deadlines( Plugin $plugin, Actor $actor, array $row ): array {
		global $wpdb;
		$today = current_time( 'Y-m-d' );
		$found = array();
		$ask   = static function ( string $type, string $sql, array $args ) use ( $plugin, $actor, &$found, $wpdb ): void {
			$entity = $plugin->entities()->get( $type );
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) as $one ) { // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- What is put into the text is SQL from code with its own placeholders; every value is bound here.
				if ( $plugin->policy()->can( $actor, Policy::VIEW, $entity, $one ) ) {
					$found[] = array(
						'type'  => $type,
						'uid'   => (string) $one['uid'],
						'label' => (string) ( $one[ $entity->title_field ] ?? $one['number'] ?? '' ),
						'due'   => substr( (string) $one['due_date'], 0, 10 ),
					);
				}
			}
		};
		if ( $plugin->entities()->has( 'invoices' ) ) {
			$table = $plugin->entities()->get( 'invoices' )->table();
			$ask( 'invoices', "SELECT * FROM %i WHERE client_id = %d AND deleted_at IS NULL AND status IN ('open','sent','viewed','partly_paid','overdue') AND due_date >= %s ORDER BY due_date LIMIT 5", array( $table, (int) $row['id'], $today ) );
		}
		if ( $plugin->entities()->has( 'tasks' ) && $plugin->entities()->has( 'projects' ) ) {
			$tasks    = $plugin->entities()->get( 'tasks' )->table();
			$projects = $plugin->entities()->get( 'projects' )->table();
			$ask( 'tasks', 'SELECT t.* FROM %i t JOIN %i p ON p.id = t.project_id WHERE p.client_id = %d AND t.deleted_at IS NULL AND t.completed_at IS NULL AND t.due_date >= %s ORDER BY t.due_date LIMIT 5', array( $tasks, $projects, (int) $row['id'], $today ) );
		}
		usort( $found, static fn( array $a, array $b ): int => strcmp( $a['due'], $b['due'] ) );
		return array_slice( $found, 0, 5 );
	}

	/**
	 * Clients that look like the one being described.
	 *
	 * Name matching is deliberately loose — "Bluedot", "Bluedot Ltd" and
	 * "bluedot studio" are the same company to a person — and the answer is
	 * a suggestion, never a refusal: the workspace decides.
	 *
	 * @param Plugin               $plugin Plugin.
	 * @param Actor                $actor  Who asked.
	 * @param array<string, mixed> $in     name, email, website, exclude.
	 * @return array<string, mixed>
	 */
	private static function duplicates( Plugin $plugin, Actor $actor, array $in ): array {
		global $wpdb;
		$entity = $plugin->entities()->get( 'clients' );
		$table  = $entity->table();
		$name   = trim( (string) ( $in['name'] ?? '' ) );
		$email  = trim( (string) ( $in['email'] ?? '' ) );
		$site   = trim( (string) ( $in['website'] ?? '' ) );
		if ( '' === $name && '' === $email && '' === $site ) {
			return array( 'matches' => array() );
		}

		$where = array();
		$args  = array();
		if ( '' !== $name ) {
			// The first word is usually the company; the rest is "Ltd", "GmbH".
			// Not a little word: "The Bluedot Agency" matched every client
			// with "the" anywhere in it. Matched as the start of a word, not
			// anywhere inside one (G-0325).
			$words   = array_values(
				array_filter(
					(array) preg_split( '/\s+/u', $name ),
					static fn( $word ): bool => mb_strlen( (string) $word ) >= 3 && ! in_array( mb_strtolower( (string) $word ), array( 'the', 'and', 'les', 'der', 'die', 'das' ), true )
				)
			);
			$stem    = (string) ( $words[0] ?? $name );
			$where[] = '( t.name LIKE %s OR t.name LIKE %s )';
			$args[]  = $wpdb->esc_like( $stem ) . '%';
			$args[]  = '% ' . $wpdb->esc_like( $stem ) . '%';
		}
		if ( '' !== $email ) {
			$where[] = 't.email = %s';
			$args[]  = $email;
		}
		if ( '' !== $site ) {
			$host    = (string) ( wp_parse_url( $site, PHP_URL_HOST ) ?? $site );
			$where[] = 't.website LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( (string) preg_replace( '/^www\./i', '', $host ) ) . '%';
		}

		// Enough candidates for the permission check to leave some: twenty
		// read first could all be clients this person may not see, and the
		// real match behind them was never offered (G-0325).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cliezoo's own tables.
		$ids  = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT t.id FROM %i t WHERE t.deleted_at IS NULL AND ( ' . implode( ' OR ', $where ) . ' ) ORDER BY t.id DESC LIMIT 200', array_merge( array( $table ), $args ) ) ) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- What is put into the text is SQL from code with its own placeholders; every value is bound here.
		$out  = array();
		$skip = (string) ( $in['exclude'] ?? '' );
		foreach ( $plugin->service( 'clients' )->repository()->find_many( $ids ) as $row ) {
			if ( $skip === (string) $row['uid'] ) {
				continue;
			}
			// Through the policy, so this never reveals a client the person
			// is not allowed to see.
			if ( ! $plugin->policy()->can( $actor, Policy::VIEW, $entity, $row ) ) {
				continue;
			}
			$out[] = array(
				'uid'    => (string) $row['uid'],
				'name'   => (string) $row['name'],
				'email'  => (string) ( $row['email'] ?? '' ),
				'number' => (string) ( $row['number'] ?? '' ),
			);
			if ( count( $out ) >= 20 ) {
				break;
			}
		}
		return array( 'matches' => $out );
	}

	/**
	 * Everything the workspace holds about one client.
	 *
	 * Built from the entity definitions rather than a list kept by hand, so
	 * a module added later is included without anyone remembering to.
	 *
	 * @param Plugin               $plugin Plugin.
	 * @param Actor                $actor  Who asked.
	 * @param array<string, mixed> $client The client row.
	 * @return array<string, mixed>
	 */
	private static function export( Plugin $plugin, Actor $actor, array $client ): array {
		$out    = array(
			'exported_at' => gmdate( 'c' ),
			'client'      => $plugin->service( 'clients' )->present( $actor, $client ),
			'related'     => array(),
		);
		$policy = $plugin->get( \Cliezoo\Platform\Permissions\Policy::class );
		foreach ( $plugin->entities()->all() as $name => $entity ) {
			if ( 'clients' === $name || ! $entity->public ) {
				continue;
			}
			// A kind of record this person may not read at all is left out
			// rather than refused: asking the service for it would throw,
			// and one table they cannot see would take the whole export
			// down. Which is what happened the day invoices arrived — a
			// salesperson could export a client until there was an invoice
			// entity they had no right to list.
			if ( ! $policy->can( $actor, \Cliezoo\Platform\Permissions\Policy::VIEW, $entity ) ) {
				continue;
			}
			$columns = array();
			foreach ( $entity->fields as $column => $field ) {
				if ( ( 'clients' === $field->ref || 'client_id' === $column ) && $field->filterable ) {
					$columns[] = $entity->input_key( $column );
				}
			}
			foreach ( array_unique( $columns ) as $column ) {
				// Through the service, never the repository: an export must
				// contain exactly what this person could read one row at a
				// time — the same scope, the same hidden columns, the same
				// financial fields withheld.
				$query         = new ListQuery();
				$query->filter = array(
					'and' => array(
						array(
							'field' => $column,
							'op'    => 'eq',
							'value' => (string) $client['uid'],
						),
					),
				);
				$query->limit  = 500;
				$page          = $plugin->service( $name )->list( $actor, $query );
				$rows          = (array) ( $page['data'] ?? array() );
				if ( $rows ) {
					$out['related'][ $name ] = array_merge( $out['related'][ $name ] ?? array(), $rows );
				}
			}
		}
		/**
		 * Adds to a client export (a module that stores something elsewhere).
		 *
		 * @param array $out    The export so far.
		 * @param array $client The client row.
		 * @param Actor $actor  Who asked.
		 */
		return (array) apply_filters( 'cliezoo_client_export', $out, $client, $actor );
	}
}
