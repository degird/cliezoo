<?php
/**
 * Email log listing.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Infrastructure\Mail;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Data\ListQuery;
use Cliezoo\Core\Data\ObjectRef;
use Cliezoo\Core\Data\Serializer;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Email log per record or client (visible to staff who can see the record);
 * the whole log needs an admin.
 */
final class EmailLog {

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Lists log rows.
	 *
	 * @param Actor                $actor Actor.
	 * @param array<string, mixed> $in    Input.
	 * @return array<string, mixed>
	 * @throws ActionError When the whole log is requested by a non-admin.
	 */
	public function list( Actor $actor, array $in ): array {
		$query         = new ListQuery();
		$query->limit  = (int) ( $in['limit'] ?? 50 );
		$query->cursor = (string) ( $in['cursor'] ?? '' );
		$query->sort   = '-created_at';
		if ( ! empty( $in['object_type'] ) && ! empty( $in['object'] ) ) {
			list( $entity, $row ) = ObjectRef::resolve( $this->plugin, $actor, (string) $in['object_type'], (string) $in['object'] );
			$query->where( 't.object_type = %s AND t.object_id = %d', array( $entity->name, (int) $row['id'] ) );
		} elseif ( ! empty( $in['client'] ) ) {
			$row = ObjectRef::resolve( $this->plugin, $actor, 'clients', (string) $in['client'] )[1];
			$query->where( 't.client_id = %d', array( (int) $row['id'] ) );
			$this->only_what_they_may_see( $query, $actor, (int) $row['id'] );
		} elseif ( ! $actor->is_admin() ) {
			throw ActionError::forbidden();
		}
		if ( ! empty( $in['status'] ) ) {
			$query->where( 't.status = %s', array( (string) $in['status'] ) );
		}
		$result = $this->plugin->service( 'email_log' )->repository()->list( $query, null );
		$data   = array();
		foreach ( $result['rows'] as $row ) {
			$data[] = array(
				'uid'        => (string) $row['uid'],
				'to'         => (string) $row['to_email'],
				'subject'    => (string) $row['subject'],
				'template'   => $row['template'],
				'category'   => (string) $row['category'],
				'status'     => (string) $row['status'],
				'error'      => $row['error'],
				'sent_at'    => Serializer::iso( $row['sent_at'] ),
				'opened_at'  => Serializer::iso( $row['opened_at'] ),
				'created_at' => Serializer::iso( $row['created_at'] ),
			);
		}
		return array(
			'data' => $data,
			'meta' => array(
				'next_cursor' => $result['next_cursor'],
				'has_more'    => $result['has_more'],
			),
		);
	}

	/**
	 * Narrows a client's log to emails about records the reader may see.
	 * Seeing the client let anybody read the subjects of its invoice,
	 * credit-note and receipt emails, invoices scope 'none' or not (D-0357).
	 * Emails about no record (a notice to a person) stay in.
	 *
	 * @param ListQuery $query  Query.
	 * @param Actor     $actor  Reader.
	 * @param int       $client Client id.
	 * @return void
	 */
	private function only_what_they_may_see( ListQuery $query, Actor $actor, int $client ): void {
		global $wpdb;
		$log   = $this->plugin->entities()->get( 'email_log' )->table();
		$types = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT object_type FROM {$log} WHERE client_id = %d AND object_type IS NOT NULL AND object_type <> ''", $client ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name from the entity definition.
		$parts = array( "( t.object_type IS NULL OR t.object_type = '' )" );
		$args  = array();
		foreach ( $types as $type ) {
			$type = (string) $type;
			if ( ! $this->plugin->entities()->has( $type ) ) {
				continue;
			}
			$entity = $this->plugin->entities()->get( $type );
			$scope  = $this->plugin->policy()->scope( $actor, $entity );
			if ( null === $scope ) {
				$parts[] = 't.object_type = %s';
				$args[]  = $type;
				continue;
			}
			if ( '1=0' === $scope[0] ) {
				continue;
			}
			$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT t.id FROM {$entity->table()} t WHERE t.id IN (SELECT object_id FROM {$log} WHERE client_id = %d AND object_type = %s) AND ({$scope[0]})", array_merge( array( $client, $type ), $scope[1] ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names from entity definitions; the scope is the Policy's own SQL with its own placeholders.
			if ( $ids ) {
				$parts[] = '( t.object_type = %s AND t.object_id IN (' . implode( ',', $ids ) . ') )';
				$args[]  = $type;
			}
		}
		$query->where( '( ' . implode( ' OR ', $parts ) . ' )', $args );
	}
}
