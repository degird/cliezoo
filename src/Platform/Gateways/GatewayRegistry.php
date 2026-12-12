<?php
/**
 * Every way of being paid that this site knows about.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Gateways;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The list of drivers, and the one seam an add-on uses to add one.
 *
 * Free ships the processors a studio is most likely to already have an
 * account with, and the manual methods that need no account at all. Pro and
 * add-ons register more through `cliezoo_register_gateways`; nothing else
 * in the plugin knows which came from where, which is the point.
 */
final class GatewayRegistry {

	/**
	 * Drivers by id.
	 *
	 * @var array<string, Gateway>
	 */
	private array $drivers = array();

	/**
	 * Whether the registration hook has run.
	 *
	 * @var bool
	 */
	private bool $asked = false;

	/**
	 * Adds a driver, or replaces one of the same id.
	 *
	 * @param Gateway $driver The driver.
	 * @return void
	 */
	public function add( Gateway $driver ): void {
		$this->drivers[ $driver->id() ] = $driver;
	}

	/**
	 * All drivers, asking add-ons for theirs the first time.
	 *
	 * @return array<string, Gateway>
	 */
	public function all(): array {
		if ( ! $this->asked ) {
			$this->asked = true;
			/**
			 * Ways of being paid.
			 *
			 * @param GatewayRegistry $registry The registry to add to.
			 */
			do_action( 'cliezoo_register_gateways', $this );
		}
		return $this->drivers;
	}

	/**
	 * Takes a driver away again.
	 *
	 * An add-on that is switched off should stop being offered, and a
	 * studio that has already connected it keeps its account row — the
	 * money that came through it still has to say where it came from.
	 *
	 * @param string $id Driver id.
	 * @return void
	 */
	public function forget( string $id ): void {
		unset( $this->drivers[ $id ] );
	}

	/**
	 * One driver, or null when nothing here can take money that way.
	 *
	 * @param string $id Driver id.
	 * @return Gateway|null
	 */
	public function get( string $id ): ?Gateway {
		return $this->all()[ $id ] ?? null;
	}

	/**
	 * Whether a driver exists.
	 *
	 * @param string $id Driver id.
	 * @return bool
	 */
	public function has( string $id ): bool {
		return null !== $this->get( $id );
	}

	/**
	 * What the setup page lists: one row per driver, with no secrets in it.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function describe(): array {
		$out = array();
		foreach ( $this->all() as $driver ) {
			// Optional, so an add-on's driver written before either existed
			// still describes itself: every field secret, a webhook to paste.
			$plain = method_exists( $driver, 'plain_fields' ) ? (array) $driver->plain_fields() : array();
			$out[] = array(
				'id'             => $driver->id(),
				'label'          => $driver->label(),
				'description'    => $driver->description(),
				'takes_keys'     => $driver->takes_keys(),
				'charges'        => $driver->charges(),
				'currencies'     => $driver->currencies(),
				// The names of what it needs, never the values. The values
				// only ever travel inwards.
				'credentials'    => array_map(
					static fn( string $name, string $label ): array => array(
						'name'   => $name,
						'label'  => $label,
						'secret' => ! in_array( $name, $plain, true ),
					),
					array_keys( $driver->credentials() ),
					array_values( $driver->credentials() )
				),
				'webhook'        => method_exists( $driver, 'needs_webhook_setup' ) ? (bool) $driver->needs_webhook_setup() : true,
				// What to choose in the processor's webhook settings, for the
				// studio; never shown to a client.
				'webhook_events' => method_exists( $driver, 'webhook_events' ) ? (string) $driver->webhook_events() : '',
			);
		}
		return $out;
	}
}
