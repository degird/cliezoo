<?php
/**
 * A provider that keeps its own settings.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One record of a ProviderKind, registered as an adapter. The Providers page
 * reads and writes it through this, not through the `ai` settings, where
 * Free keeps its own providers'.
 */
interface StoredProvider {

	/**
	 * The kind it is, e.g. "openai".
	 *
	 * @return string
	 */
	public function kind(): string;

	/**
	 * What the list shows: label, model, base, key_set (never the key), and
	 * `extra` — whatever else its kind keeps (a budget, lane settings).
	 *
	 * @return array{label: string, model: string, base: string, key_set: bool, extra: array<string, mixed>}
	 */
	public function view(): array;

	/**
	 * Saves an edit. A key left empty keeps the saved one.
	 *
	 * @param array<string, mixed> $in label, model, base, key, extra.
	 * @return void
	 * @throws \Cliezoo\Core\Actions\ActionError When a value is wrong.
	 */
	public function save( array $in ): void;

	/**
	 * Removes it, key and all.
	 *
	 * @return void
	 */
	public function forget(): void;

	/**
	 * Why it cannot be used as it is ('key_unreadable'), or ''.
	 *
	 * @return string
	 */
	public function problem(): string;

	/**
	 * A copy that uses a typed key for one request.
	 *
	 * @param string $key Plain key.
	 * @return Adapter
	 */
	public function with_key( string $key ): Adapter;
}
