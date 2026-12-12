<?php
/**
 * What Cliezoo knows about Cliezoo Pro: only what Pro tells it.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cliezoo never calls Pro's code and never decides anything about a
 * licence. Pro, when it is there, answers two filters; everything in
 * Cliezoo that shows or hides an upgrade — the badges, the Welcome page,
 * the "Get Pro" link on the Plugins screen — reads them here, so they all
 * agree.
 */
final class ProState {

	/**
	 * Where every upgrade button and link in Cliezoo goes. Prices live
	 * there, so a change of price never needs a release of Cliezoo.
	 */
	public const PRICING_URL = 'https://cliezoo.com/pricing/';

	/**
	 * The state as Pro reports it, or that of a site without Pro.
	 *
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		/**
		 * Whether Cliezoo Pro is active and licensed. Only Cliezoo Pro sets this;
		 * Free never contacts a server to decide it.
		 *
		 * @param bool $active Active.
		 */
		$active = (bool) apply_filters( 'cliezoo_pro_is_active', false );
		/**
		 * Pro state shown by the badges ("Activate licence" when installed but not licensed).
		 *
		 * @param array $state { active: bool, installed: bool, licensed: bool, upgradeUrl: string, licenceUrl: string }.
		 */
		return (array) apply_filters(
			'cliezoo_pro_state',
			array(
				'active'     => $active,
				'installed'  => $active,
				'licensed'   => $active,
				'upgradeUrl' => self::PRICING_URL,
				'licenceUrl' => '',
			)
		);
	}

	/**
	 * Whether Cliezoo Pro is installed and running beside Cliezoo, licensed
	 * or not. While it is, Cliezoo offers no upgrade.
	 *
	 * @return bool
	 */
	public static function installed(): bool {
		return ! empty( self::state()['installed'] );
	}

	/**
	 * Pro's licence page, as Pro reports it; '' when it reports none.
	 *
	 * @return string
	 */
	public static function licence_url(): string {
		return (string) ( self::state()['licenceUrl'] ?? '' );
	}
}
