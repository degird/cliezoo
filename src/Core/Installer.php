<?php
/**
 * Activation and deactivation.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin lifecycle: tables, defaults, capabilities, scheduled jobs.
 * Deactivation keeps all data; uninstall.php handles deletion (Blueprint §6.5).
 */
final class Installer {

	/**
	 * Activation hook (single site or network-wide).
	 *
	 * @param bool $network_wide Network activation.
	 * @return void
	 */
	public static function activate( $network_wide = false ): void {
		$deadline = Plugin::setup_deadline();
		if ( is_multisite() && $network_wide ) {
			$sites = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $sites as $site_id ) {
				if ( null !== $deadline && microtime( true ) >= $deadline ) {
					// A large network: each site left sets itself up the
					// first time it is opened (Plugin::maybe_upgrade()).
					break;
				}
				switch_to_blog( (int) $site_id );
				self::install_site( $deadline );
				restore_current_blog();
			}
			return;
		}
		self::install_site( $deadline );
	}

	/**
	 * Installs Cliezoo on the current site.
	 *
	 * @param float|null $deadline When to stop and leave the rest to later requests (null: finish).
	 * @return array{created: string[], migrated: string[], failed: string[], pending: bool} What was done.
	 */
	public static function install_site( ?float $deadline = null ): array {
		$plugin = Plugin::instance();
		$plugin->boot();
		// Action Scheduler's tables are made first, inside migrate().
		$report = $plugin->migrate( $deadline );
		add_option( 'cliezoo_installed_at', gmdate( 'Y-m-d H:i:s' ), '', false );
		add_option( 'cliezoo_site_url', home_url(), '', false );
		self::add_capabilities();
		update_option( self::PENDING_OPTION, '1', false );
		if ( empty( $report['failed'] ) && ! $report['pending'] ) {
			update_option( 'cliezoo_version', CLIEZOO_VERSION );
			self::installed( $plugin );
		} else {
			// Activation still finishes, quietly: the version is left unset so
			// Plugin::maybe_upgrade() makes the tables still missing on a later
			// request, and an admin notice says so until it has. Seeding
			// defaults into tables that are not there would only fail.
			delete_option( 'cliezoo_version' );
		}
		// Before the app's addresses are added to the rewrite rules: one that
		// a page, post or another plugin already uses moves to a free one.
		\Cliezoo\Core\App\AppRouter::claim_bases();
		\Cliezoo\Core\App\AppRouter::ask_for_flush();
		return $report;
	}

	/**
	 * Set from activation until every table is there and `cliezoo_installed`
	 * has fired, which may be some requests later on a slow server.
	 */
	public const PENDING_OPTION = 'cliezoo_install_pending';

	/**
	 * Says once that an install is complete, whichever request completed it.
	 *
	 * @param Plugin $plugin Plugin.
	 * @return void
	 */
	public static function installed( Plugin $plugin ): void {
		if ( ! get_option( self::PENDING_OPTION ) ) {
			return;
		}
		delete_option( self::PENDING_OPTION );
		/**
		 * Cliezoo was installed/activated on a site (modules seed defaults here).
		 *
		 * @param Plugin $plugin Plugin.
		 */
		do_action( 'cliezoo_installed', $plugin );
	}

	/**
	 * Small options read on every request, kept with the ones WordPress
	 * loads in one query.
	 *
	 * An option that is missing costs its own query on every page of the
	 * site when there is no persistent object cache, before WordPress
	 * remembers for the rest of that request that it is not there. These
	 * three are read on every request and are tiny, so they are kept,
	 * empty, from the start. Runs at every migration; does nothing once
	 * they exist. (The few options Cliezoo autoloads are a budget,
	 * Blueprint §18.1 r9: this stays inside it.)
	 *
	 * @return void
	 */
	public static function autoload_hot_options(): void {
		// Read at boot, at `init` and when a request is parsed; an empty
		// array is what each of them reads a missing option as.
		foreach ( array( 'cliezoo_modules_off', \Cliezoo\Core\App\AppRouter::OPTION, \Cliezoo\Core\App\PortalDomain::OPTION ) as $name ) {
			add_option( $name, array(), '', true );
		}
	}

	/**
	 * Gives site administrators the Cliezoo capabilities.
	 *
	 * @return void
	 */
	public static function add_capabilities(): void {
		$role = get_role( 'administrator' );
		if ( $role ) {
			$role->add_cap( 'cliezoo_access_app' );
			$role->add_cap( 'cliezoo_manage_settings' );
		}
		// People Cliezoo creates get a role with no wp-admin powers; their app
		// permissions come from the Cliezoo role matrix, never from WordPress.
		$caps = array(
			'read'               => true,
			'cliezoo_access_app' => true,
		);
		if ( ! get_role( 'cliezoo_member' ) ) {
			add_role( 'cliezoo_member', __( 'Cliezoo team member', 'cliezoo' ), $caps );
		}
		if ( ! get_role( 'cliezoo_client' ) ) {
			add_role( 'cliezoo_client', __( 'Cliezoo client', 'cliezoo' ), $caps );
		}
	}

	/**
	 * Deactivation: stop scheduled work, keep data.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'cliezoo' );
		}
		wp_clear_scheduled_hook( 'cliezoo_daily' );
		/**
		 * Cliezoo is being deactivated.
		 */
		do_action( 'cliezoo_deactivated' );
		flush_rewrite_rules( false );
	}
}
