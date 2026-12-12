<?php
/**
 * A processor that can send money back the way it came.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Gateways;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Refunding is a capability rather than part of being a gateway.
 *
 * A card payment can be sent back down the same wire it arrived on: the
 * processor holds the card, knows the charge, and will reverse it. A bank
 * transfer cannot. Refunding one means making another transfer by hand,
 * and the only thing this plugin can do about it is write down that a
 * studio did.
 *
 * So this is a second interface a driver may implement rather than a
 * method every driver has to answer. Asking `instanceof` is also how the
 * screen decides whether to offer the button, which it has to do anyway —
 * a "Refund" that only ever says "not supported by this method" is worse
 * than no button.
 */
interface RefundsPayments {

	/**
	 * Sends money back.
	 *
	 * @param array<string, mixed> $account     The gateway account row.
	 * @param array<string, mixed> $credentials Its decrypted keys.
	 * @param array<string, mixed> $refund      reference, amount, currency, reason.
	 * @return array{ok: bool, reference?: string, amount?: int, message?: string}
	 */
	public function refund( array $account, array $credentials, array $refund ): array;
}
