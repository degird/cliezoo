<?php
/**
 * What an AI provider has to be able to do.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One provider, behind one small contract (Blueprint §12.1). Everything
 * above this line — tasks, prompts, limits, metering, the log — is the same
 * whichever provider answers, so a workspace can change provider without
 * changing how anything behaves.
 *
 * An adapter never decides policy and never writes to the database: it
 * turns a Request into a Result, or throws a ProviderError.
 */
interface Adapter {

	/**
	 * Stable id, e.g. `wordpress` or `revoye`.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Name a person would recognise.
	 *
	 * @return string
	 */
	public function label(): string;

	/**
	 * Whether this install can actually use it right now (keys present,
	 * library available). Nothing is contacted to answer this.
	 *
	 * @return bool
	 */
	public function available(): bool;

	/**
	 * Models it can serve, cheapest-first where that is known.
	 *
	 * @return array<int, array{id: string, label: string, context?: int}>
	 */
	public function models(): array;

	/**
	 * Answers a request.
	 *
	 * @param Request       $request Request.
	 * @param callable|null $stream  Called with each piece of text as it
	 *                               arrives, when the caller wants streaming
	 *                               and the provider supports it.
	 * @return Result
	 * @throws ProviderError When the provider refuses or fails.
	 */
	public function run( Request $request, ?callable $stream = null ): Result;
}
