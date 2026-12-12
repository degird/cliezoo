<?php
/**
 * What a provider needs from the Providers page.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Optional, checked with instanceof (Blueprint §13.2): an adapter that
 * implements it can be added, edited, tested and removed on Settings → AI →
 * Providers. One that does not is still listed when it is available, with
 * nothing to edit.
 *
 * The adapter only describes itself here. Saving is done by Providers, so
 * an adapter still never writes to the database.
 */
interface ProviderSetup {

	/**
	 * Whether it works without a key (a delegating or local provider).
	 *
	 * @return bool
	 */
	public function keyless(): bool;

	/**
	 * The line shown under the provider select: what it is and what it needs.
	 *
	 * @return string
	 */
	public function note(): string;

	/**
	 * Which `ai` settings hold its key, model and address, by role. A role
	 * it does not have is left out; the key is always stored encrypted.
	 *
	 * @return array<string, string> Keys among `key`, `model`, `base`.
	 */
	public function fields(): array;

	/**
	 * A copy that uses a key that has been typed but not saved, for one
	 * Test connection or Load models. The key is never stored by it.
	 *
	 * @param string $key Plain key.
	 * @return Adapter
	 */
	public function with_key( string $key ): Adapter;

	/**
	 * Why the saved set-up cannot work, worked out without contacting
	 * anybody: `key_unreadable` when the stored key can no longer be
	 * decrypted (the site's salts changed), or '' when nothing is wrong.
	 *
	 * @return string
	 */
	public function problem(): string;
}
