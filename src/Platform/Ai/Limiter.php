<?php
/**
 * Keeps AI use inside what the workspace agreed to.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

use Cliezoo\Core\Plugin;
use Cliezoo\Core\RateLimiter;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * Three lanes, checked in order: this person, the whole workspace, and the
 * provider's own patience. The first two are the workspace's own choice and
 * exist so one runaway screen cannot spend a month's budget in a minute; the
 * third is a short back-off after a provider says it is busy
 * (Blueprint §12.1).
 *
 * This is not a cap on what Cliezoo does — Free has none of those — it is a
 * spending limit the workspace sets on a paid outside service.
 */
final class Limiter {

	private const WINDOW = HOUR_IN_SECONDS;

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Refuses when a lane is full.
	 *
	 * @param Actor  $actor Actor.
	 * @param string $task  Task id.
	 * @return void
	 * @throws ProviderError When a limit is reached.
	 */
	public function check( Actor $actor, string $task ): void {
		$settings  = $this->plugin->settings();
		$per_user  = (int) $settings->get( 'ai', 'limit_per_user_hour', 60 );
		$per_space = (int) $settings->get( 'ai', 'limit_per_workspace_hour', 300 );

		// A provider's own wait is the router's to honour, provider by
		// provider; it is not a reason to refuse every run here.
		if ( $per_user > 0 && RateLimiter::hit( 'ai-user:' . $actor->member_id, $per_user, self::WINDOW ) ) {
			throw new ProviderError(
				ProviderError::RATE_LIMIT,
				__( 'You have reached your own hourly AI limit. It resets on the hour.', 'cliezoo' ),
				'',
				RateLimiter::retry_after( 'ai-user:' . $actor->member_id )
			);
		}
		if ( $per_space > 0 && RateLimiter::hit( 'ai-workspace', $per_space, self::WINDOW ) ) {
			// Not QUOTA: that maps to a PAYMENT code, and a screen keying on
			// it tells somebody to pay for what is an administrator's own
			// spending guard on the workspace's own provider account.
			throw new ProviderError(
				ProviderError::RATE_LIMIT,
				__( 'This workspace has reached its hourly AI limit, which an administrator set.', 'cliezoo' ),
				'',
				RateLimiter::retry_after( 'ai-workspace' )
			);
		}
		/**
		 * Lets a module refuse an AI run of its own accord.
		 *
		 * @param bool   $allowed Whether it may run.
		 * @param Actor  $actor   Actor.
		 * @param string $task    Task id.
		 */
		if ( ! (bool) apply_filters( 'cliezoo_ai_allowed', true, $actor, $task ) ) {
			throw new ProviderError( ProviderError::QUOTA, __( 'AI is switched off for this.', 'cliezoo' ) );
		}
	}

	/**
	 * Remembers that a provider asked us to wait, so the next caller does
	 * not have to find out the same way.
	 *
	 * @param int    $seconds  Seconds to wait.
	 * @param string $provider Which provider asked, or '' for all.
	 * @return void
	 */
	public function cool_down( int $seconds, string $provider = '' ): void {
		$seconds = max( 1, min( 300, $seconds ) );
		set_transient( self::cooling_key( $provider ), time() + $seconds, $seconds );
	}

	/**
	 * How long a provider asked to be left alone for, from now.
	 *
	 * @param string $provider Provider id.
	 * @return int Seconds, 0 when it is ready.
	 */
	public function cooling( string $provider ): int {
		$until = (int) get_transient( self::cooling_key( $provider ) );
		return $until > time() ? $until - time() : 0;
	}

	/**
	 * Where a provider's wait is kept: one each, because a 429 from one
	 * provider says nothing about another, and one wait for all refused
	 * runs sent on purpose to a provider that was fine (G-0320).
	 *
	 * @param string $provider Provider id.
	 * @return string
	 */
	public static function cooling_key( string $provider ): string {
		return 'cliezoo_ai_cooldown' . ( '' !== $provider ? '_' . sanitize_key( $provider ) : '' );
	}
}
