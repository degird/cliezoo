<?php
/**
 * The providers this install knows about.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adapters register here; Pro and add-ons add their own the same way Free's
 * do. Nothing else in the platform knows which providers exist.
 */
final class AdapterRegistry {

	/**
	 * Adapters by id.
	 *
	 * @var array<string, Adapter>
	 */
	private array $adapters = array();

	/**
	 * Kinds of provider that can be added more than once, by id.
	 *
	 * @var array<string, ProviderKind>
	 */
	private array $kinds = array();

	/**
	 * Adds a kind of provider. Its id must not be an adapter's: "Add
	 * provider" posts to the kind's id, and editing posts to a provider's.
	 *
	 * @param ProviderKind $kind Kind.
	 * @return void
	 */
	public function add_kind( ProviderKind $kind ): void {
		if ( ! isset( $this->adapters[ $kind->id() ] ) ) {
			$this->kinds[ $kind->id() ] = $kind;
		}
	}

	/**
	 * Takes one away, once the provider behind it is gone.
	 *
	 * @param string $id Adapter id.
	 * @return void
	 */
	public function remove( string $id ): void {
		unset( $this->adapters[ $id ] );
	}

	/**
	 * One kind, or null.
	 *
	 * @param string $id Kind id.
	 * @return ProviderKind|null
	 */
	public function kind( string $id ): ?ProviderKind {
		return $this->kinds[ $id ] ?? null;
	}

	/**
	 * Every kind.
	 *
	 * @return array<string, ProviderKind>
	 */
	public function kinds(): array {
		return $this->kinds;
	}

	/**
	 * Adds one.
	 *
	 * @param Adapter $adapter Adapter.
	 * @return void
	 */
	public function add( Adapter $adapter ): void {
		if ( isset( $this->kinds[ $adapter->id() ] ) ) {
			return;
		}
		$this->adapters[ $adapter->id() ] = $adapter;
	}

	/**
	 * One by id.
	 *
	 * @param string $id Provider id.
	 * @return Adapter|null
	 */
	public function get( string $id ): ?Adapter {
		return $this->adapters[ $id ] ?? null;
	}

	/**
	 * All of them.
	 *
	 * @return array<string, Adapter>
	 */
	public function all(): array {
		return $this->adapters;
	}

	/**
	 * The ones this install can actually use.
	 *
	 * @return array<string, Adapter>
	 */
	public function available(): array {
		return array_filter( $this->adapters, static fn( Adapter $adapter ): bool => $adapter->available() );
	}

	/**
	 * What the Settings screen shows.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function describe(): array {
		$out = array();
		foreach ( $this->adapters as $adapter ) {
			$out[] = array(
				'id'        => $adapter->id(),
				'label'     => $adapter->label(),
				'available' => $adapter->available(),
				'models'    => $adapter->models(),
			);
		}
		return $out;
	}
}
