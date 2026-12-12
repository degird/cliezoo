<?php
/**
 * A kind of AI provider that can be added more than once.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Free's own providers are one each: Revoye has one key, WordPress AI one
 * set-up. An add-on's may be several of a kind — two OpenAI keys, two local
 * servers — each its own record, and each registered in the AdapterRegistry
 * as a StoredProvider with an id of its own. The kind is what "Add provider"
 * offers; the records are what the list shows.
 */
interface ProviderKind {

	/**
	 * The kind's id, e.g. "openai". Never the id of a provider.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Its name, e.g. "OpenAI".
	 *
	 * @return string
	 */
	public function label(): string;

	/**
	 * One or two sentences under the select on the Add provider form.
	 *
	 * @return string
	 */
	public function note(): string;

	/**
	 * Whether it works without a key (a local model).
	 *
	 * @return bool
	 */
	public function keyless(): bool;

	/**
	 * The form's fields: any of key, model, base.
	 *
	 * @return array<int, string>
	 */
	public function fields(): array;

	/**
	 * Models to start the picker with.
	 *
	 * @return array<int, array{id: string, label: string}>
	 */
	public function models(): array;

	/**
	 * Whether its providers can list their models live.
	 *
	 * @return bool
	 */
	public function lists_models(): bool;

	/**
	 * Adds a provider of this kind.
	 *
	 * @param array<string, mixed> $in label, model, base, key, extra.
	 * @return Adapter The new provider, a StoredProvider.
	 * @throws \Cliezoo\Core\Actions\ActionError When a value is wrong.
	 */
	public function create( array $in ): Adapter;

	/**
	 * An unsaved provider of this kind, for testing a typed key or listing
	 * its models before anything is kept. The key is used for that one
	 * request and never stored.
	 *
	 * @param array<string, mixed> $in key, model, base.
	 * @return Adapter
	 */
	public function draft( array $in ): Adapter;
}
