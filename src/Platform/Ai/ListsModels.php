<?php
/**
 * A provider that can say which models this account may use.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Optional, checked with instanceof (Blueprint §13.2). Providers retire and
 * rename models often, so the live list is the authority and the starter
 * list in models() is only where a new set-up begins. It is asked for only
 * when an administrator presses ↻ Load models.
 */
interface ListsModels {

	/**
	 * The models this account can use, as the provider lists them.
	 *
	 * @return array<int, array{id: string, label: string}>
	 * @throws ProviderError When the provider refuses or fails.
	 */
	public function list_models(): array;
}
