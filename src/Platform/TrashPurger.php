<?php
/**
 * Empties old trash (archive → trash → purge).
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Logger;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Daily job: permanently deletes records that have been in the trash longer
 * than the retention period (default 30 days), in small batches. Records a
 * module refuses to delete (for example finalized invoices) are skipped.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
 */
final class TrashPurger {

	private const BATCH = 50;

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
	 * Runs one batch per entity.
	 *
	 * @return int Rows purged.
	 */
	public function run(): int {
		global $wpdb;
		$days   = max( 1, (int) $this->plugin->settings()->get( 'workspace', 'trash_days', 30 ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$actor  = Actor::system( 'system' );
		$total  = 0;
		// Where each kind's last run stopped. Rows a module refuses to purge
		// (a finalised invoice's lines) were picked again every day, so fifty
		// of them blocked that kind's trash for good (E-0189, F-0018). Each
		// run goes on past them, and starts again at the top once through.
		$cursor = (array) get_option( 'cliezoo_trash_cursor', array() );
		foreach ( $this->plugin->entities()->all() as $entity ) {
			if ( ! $entity->soft_delete ) {
				continue;
			}
			$after = (int) ( $cursor[ $entity->name ] ?? 0 );
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table and column names come from Cliezoo's entity registry (code, never input); every value is a placeholder passed to $wpdb->prepare().
			$ids                     = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$entity->table()} WHERE deleted_at IS NOT NULL AND deleted_at < %s AND id > %d ORDER BY id LIMIT %d", $cutoff, $after, self::BATCH ) );
			$cursor[ $entity->name ] = count( $ids ) < self::BATCH ? 0 : (int) max( array_map( 'intval', $ids ) );
			if ( ! $ids ) {
				continue;
			}
			$service = $this->plugin->service( $entity->name );
			foreach ( $service->repository()->find_many( array_map( 'intval', $ids ) ) as $row ) {
				try {
					$service->purge_row( $actor, $row );
					++$total;
				} catch ( ActionError $error ) {
					Logger::debug(
						'Trash purge skipped a row',
						array(
							'entity' => $entity->name,
							'reason' => $error->getMessage(),
						)
					);
				}
			}
		}
		update_option( 'cliezoo_trash_cursor', $cursor, false );
		return $total;
	}
}
