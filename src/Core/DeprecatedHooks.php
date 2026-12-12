<?php
/**
 * Renamed hooks keep working for a while.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The deprecation path for a changed hook (Blueprint §27.2, G-0344). When a
 * hook is renamed, its old name goes in the list below with the version it
 * changed in; anybody still hooked to the old name keeps working, and is
 * told through WordPress's own deprecation notice which name to use, for at
 * least two minor releases before the old name is removed. A change that
 * cannot be bridged like this bumps CLIEZOO_EXTENSION_API instead.
 */
final class DeprecatedHooks {

	/**
	 * Old name => the name it became, the version it changed in, and
	 * whether it is a filter or an action. Empty while nothing has been
	 * renamed.
	 *
	 * @var array<string, array{new: string, since: string, kind: string}>
	 */
	private const RENAMED = array();

	/**
	 * Bridges every renamed hook.
	 *
	 * @return void
	 */
	public static function hooks(): void {
		foreach ( self::map() as $old => $info ) {
			self::bridge( (string) $old, (array) $info );
		}
	}

	/**
	 * The renamed hooks.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function map(): array {
		/**
		 * The hooks that were renamed: old name => new, since, kind
		 * (filter or action). An add-on that renames its own hooks may add
		 * them here to get the same path.
		 *
		 * @param array $renamed Old name => details.
		 */
		return (array) apply_filters( 'cliezoo_deprecated_hooks', self::RENAMED );
	}

	/**
	 * When the new name runs, the old one runs too for whoever still uses
	 * it, through apply_filters_deprecated / do_action_deprecated so they
	 * hear about it. Nobody on the old name, nothing extra happens.
	 *
	 * @param string               $old  Old name.
	 * @param array<string, mixed> $info new, since, kind.
	 * @return void
	 */
	private static function bridge( string $old, array $info ): void {
		$new   = (string) ( $info['new'] ?? '' );
		$since = (string) ( $info['since'] ?? '' );
		if ( '' === $new || $new === $old ) {
			return;
		}
		if ( 'action' === ( $info['kind'] ?? 'filter' ) ) {
			add_action(
				$new,
				static function ( ...$args ) use ( $old, $new, $since ): void {
					if ( has_action( $old ) ) {
						do_action_deprecated( $old, $args, $since, $new );
					}
				},
				10,
				10
			);
			return;
		}
		add_filter(
			$new,
			static function ( ...$args ) use ( $old, $new, $since ) {
				if ( ! has_filter( $old ) ) {
					return $args[0] ?? null;
				}
				return apply_filters_deprecated( $old, $args, $since, $new );
			},
			// Late, so the old name sees what the new name's callbacks made.
			PHP_INT_MAX,
			10
		);
	}
}
