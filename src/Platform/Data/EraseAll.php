<?php
/**
 * Emptying the workspace, on purpose and with both hands.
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
 * Deleting everything, which is a thing a studio sometimes genuinely wants.
 *
 * Starting again after a trial, handing a site over, or leaving: all reasons to
 * want an empty workspace without uninstalling the plugin. So it exists, and it
 * is made deliberately hard to do by accident rather than hidden.
 *
 * Three gates. Only an owner. A phrase typed exactly, which is the workspace's
 * own name rather than the word "DELETE" — somebody who cannot name what they
 * are emptying is not looking at what they think they are. And a count handed
 * back first, so the confirmation is a decision rather than a guess.
 *
 * Nothing is kept for later. This is not the bin; that is what the bin is for.
 */
final class EraseAll {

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
	 * What emptying the workspace would remove, and what to type to do it.
	 *
	 * @param Actor $actor Who is asking.
	 * @return array<string, mixed>
	 * @throws ActionError When they are not an owner.
	 */
	public function what_it_would_take( Actor $actor ): array {
		$this->must_be_an_owner( $actor );

		global $wpdb;
		$counts = array();
		$total  = 0;
		foreach ( $this->plugin->entities()->all() as $name => $entity ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The table name comes from the entity registry.
			$many = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$entity->table()}" );
			if ( $many > 0 ) {
				$counts[ (string) $name ] = $many;
				$total                   += $many;
			}
		}

		return array(
			'records' => $counts,
			'total'   => $total,
			// The workspace's own name, because somebody who cannot name what
			// they are emptying is not looking at what they think they are.
			'phrase'  => $this->phrase(),
			'about'   => __(
				'This empties every Cliezoo record on this site: clients, projects, invoices, documents, everything. It is not the bin and nothing is kept. Your WordPress users, pages and other plugins are untouched.',
				'cliezoo'
			),
		);
	}

	/**
	 * Empties the workspace.
	 *
	 * @param Actor  $actor  Who is doing it.
	 * @param string $typed  The phrase they typed.
	 * @return array<string, mixed>
	 * @throws ActionError When they are not an owner, or the phrase is wrong.
	 */
	public function erase( Actor $actor, string $typed ): array {
		$this->must_be_an_owner( $actor );

		if ( trim( $typed ) !== $this->phrase() ) {
			throw ActionError::validation(
				sprintf(
					/* translators: %s: the workspace's name, which has to be typed exactly. */
					__( 'Type "%s" exactly to empty this workspace.', 'cliezoo' ),
					$this->phrase()
				)
			);
		}

		global $wpdb;
		$emptied = array();
		foreach ( $this->plugin->entities()->all() as $name => $entity ) {
			$table = $entity->table();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The table name comes from the entity registry; this is the tool whose whole job is emptying them.
			$wpdb->query( "DELETE FROM {$table}" );
			$emptied[] = (string) $name;
		}

		/**
		 * After the workspace has been emptied.
		 *
		 * Anything keeping its own state outside the entity tables — a cache, a
		 * queue, a counter — empties itself here, or the new workspace starts
		 * with the old one's leftovers.
		 *
		 * @param Actor $actor Who did it.
		 */
		do_action( 'cliezoo_erased_everything', $actor );

		do_action(
			'cliezoo_audit',
			'workspace_erased',
			array( 'tables' => count( $emptied ) )
		);

		return array(
			'emptied' => $emptied,
			'said'    => __(
				'The workspace is empty. Setup will run again the next time somebody opens Cliezoo.',
				'cliezoo'
			),
		);
	}

	/**
	 * The phrase that has to be typed.
	 *
	 * @return string
	 */
	private function phrase(): string {
		$named = trim( (string) $this->plugin->settings()->get( 'workspace', 'name', '' ) );
		return '' !== $named ? $named : (string) get_bloginfo( 'name' );
	}

	/**
	 * Refuses anybody but an owner.
	 *
	 * @param Actor $actor Who is asking.
	 * @return void
	 * @throws ActionError When they are not an owner.
	 */
	private function must_be_an_owner( Actor $actor ): void {
		if ( 'owner' !== $actor->role && ! $actor->is_system() ) {
			throw ActionError::forbidden();
		}
	}
}
