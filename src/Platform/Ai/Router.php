<?php
/**
 * Decides who answers.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

use Cliezoo\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * A task says what kind of thinking it needs; the workspace says which
 * providers it has. The router puts those together, and when a provider
 * fails in a way that another one might survive, it tries the next
 * (Blueprint §12.1). It never silently changes provider after a refusal
 * that would be refused everywhere, such as a content refusal.
 */
final class Router {

	/**
	 * Where a person's own choice of provider is kept (user meta).
	 */
	public const MINE = 'cliezoo_ai_provider';

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Registry.
	 *
	 * @var AdapterRegistry
	 */
	private AdapterRegistry $registry;

	/**
	 * Constructor.
	 *
	 * @param Plugin          $plugin   Plugin.
	 * @param AdapterRegistry $registry Registry.
	 */
	public function __construct( Plugin $plugin, AdapterRegistry $registry ) {
		$this->plugin   = $plugin;
		$this->registry = $registry;
	}

	/**
	 * The provider the signed-in person chose to answer them, or ''.
	 *
	 * @return string
	 */
	public static function mine(): string {
		$user = get_current_user_id();
		return $user > 0 ? (string) get_user_meta( $user, self::MINE, true ) : '';
	}

	/**
	 * The providers to try, in order.
	 *
	 * @param Request $request Request.
	 * @return array<int, Adapter>
	 */
	public function plan( Request $request ): array {
		// What can answer now, less anything taken off the Providers page.
		$available = $this->plugin->get( Providers::class )->without_removed( $this->registry->available() );
		if ( '' !== $request->provider ) {
			$one = $available[ $request->provider ] ?? null;
			return $one ? array( $one ) : array();
		}
		$preferred = (string) $this->plugin->settings()->get( 'ai', 'provider', '' );
		$order     = array();
		// The person's own choice of what answers them, then the default.
		$mine = self::mine();
		if ( '' !== $mine && isset( $available[ $mine ] ) ) {
			$order[] = $available[ $mine ];
		}
		if ( '' !== $preferred && isset( $available[ $preferred ] ) && ! in_array( $available[ $preferred ], $order, true ) ) {
			$order[] = $available[ $preferred ];
		}
		foreach ( $available as $adapter ) {
			if ( ! in_array( $adapter, $order, true ) ) {
				$order[] = $adapter;
			}
		}
		/**
		 * Filters the provider order for one request.
		 *
		 * @param array   $order   Adapters, in order.
		 * @param Request $request Request.
		 */
		return (array) apply_filters( 'cliezoo_ai_provider_order', $order, $request );
	}

	/**
	 * Runs the request against the first provider that can answer it.
	 *
	 * @param Request       $request Request.
	 * @param callable|null $stream  Streaming callback.
	 * @return Result
	 * @throws ProviderError When nobody could answer.
	 */
	public function run( Request $request, ?callable $stream = null ): Result {
		$plan = $this->plan( $request );
		/**
		 * Whether a provider that is busy, rate-limited or down is followed
		 * by the next one in the plan.
		 *
		 * The matrix puts the fallback chain in Cliezoo Pro, so Free asks
		 * the provider it was given and reports what it said. The router
		 * itself is Free, and so is the plan; this filter is the chain.
		 *
		 * @param bool $on Whether to go on to the next provider.
		 */
		$chain = (bool) apply_filters( 'cliezoo_ai_fallback_enabled', false );
		if ( ! $chain ) {
			$plan = array_slice( $plan, 0, 1 );
		}
		if ( ! $plan ) {
			// Nothing configured, or the one asked for was removed: the
			// screen offers a way to Settings → AI → Providers.
			throw new ProviderError(
				ProviderError::NO_PROVIDER,
				__( 'No AI provider is set up for this workspace.', 'cliezoo' ),
				$request->provider
			);
		}
		// Once a word has reached the person the answer is that provider's:
		// two providers' text is never spliced into one (§13.4).
		$shown = false;
		$relay = null === $stream ? null : static function ( string $piece ) use ( $stream, &$shown ): void {
			$shown = true;
			$stream( $piece );
		};
		// Replaced by the real failure as soon as a provider gives one.
		$last    = new ProviderError( ProviderError::UNAVAILABLE, __( 'No AI provider could answer.', 'cliezoo' ) );
		$failed  = '';
		$limiter = $this->plugin->get( Limiter::class );
		foreach ( $plan as $adapter ) {
			// One that asked to be left alone is passed over, and said only
			// if every one did.
			$wait = $limiter->cooling( $adapter->id() );
			if ( $wait > 0 ) {
				$last = new ProviderError( ProviderError::RATE_LIMIT, __( 'Waiting for the provider to be ready again.', 'cliezoo' ), $adapter->id(), $wait );
				continue;
			}
			try {
				$started                = microtime( true );
				$result                 = $adapter->run( $request, $relay );
				$result->ms             = (int) round( ( microtime( true ) - $started ) * 1000 );
				$result->fell_back_from = $failed;
				return $result;
			} catch ( \Throwable $error ) {
				$failure = ErrorMap::from_exception( $error, $adapter->id() );
				$last    = $failure;
				if ( $failure->retry_after > 0 ) {
					$limiter->cool_down( $failure->retry_after, $adapter->id() );
				}
				/**
				 * Whether the next provider in the plan may take this
				 * failure over. An add-on with a fallback chain widens it
				 * to the failures another AI can fix.
				 *
				 * @param bool          $rolls   Cliezoo's own answer.
				 * @param ProviderError $failure The failure.
				 */
				$rolls = (bool) apply_filters( 'cliezoo_ai_rolls_over', $failure->worth_retrying(), $failure );
				if ( $shown || ! $rolls ) {
					throw $failure;
				}
				$failed = '' !== $failed ? $failed : $adapter->id();
			}
		}
		throw $last;
	}
}
