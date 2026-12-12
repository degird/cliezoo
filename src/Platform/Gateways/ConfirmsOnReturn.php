<?php
/**
 * A processor that can be asked about a payment when the client comes back.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Gateways;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * For a processor where the client's approval is not yet the money moving
 * (PayPal: an order made to be captured is only approved by the client).
 * Leaving the taking of it to a webhook meant a studio whose webhook was
 * missing or failing had every client approve a payment that was never
 * taken. So when the client lands back on the pay page, the attempt is
 * looked at by asking the processor itself, by the id this site saved when
 * it started the payment, never by anything in the address the client came
 * back on.
 */
interface ConfirmsOnReturn {

	/**
	 * Asks the processor about a started attempt and, where the client has
	 * approved it, takes the money. Answers in the shape a verified webhook
	 * answers in, or an empty array when there is nothing to do yet.
	 *
	 * @param array<string, mixed> $account     The account row.
	 * @param array<string, mixed> $credentials The decrypted credentials.
	 * @param array<string, mixed> $attempt     The attempt, with the processor's id for it in `their_ref`.
	 * @return array<string, mixed>
	 */
	public function on_return( array $account, array $credentials, array $attempt ): array;
}
