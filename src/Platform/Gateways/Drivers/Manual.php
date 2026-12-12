<?php
/**
 * Being paid without an API.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Gateways\Drivers;

use Cliezoo\Platform\Gateways\Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bank transfer, mobile banking, cheque, cash.
 *
 * Most of the world is paid this way, and a plugin that treats it as the
 * fallback for people who could not get Stripe has misread who it is for.
 * A studio in Dhaka taking bKash is not waiting for a processor; it is
 * being paid, and the invoice should say so.
 *
 * So this driver takes no keys, needs no account with anybody, and is
 * connected the moment a method is written down. What it cannot do is
 * confirm a payment by itself: the client says they have paid, and the
 * studio agrees or does not. That is honest about who knows what, and it
 * is why "I've paid" records an attempt rather than a payment.
 */
final class Manual implements Gateway {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'manual';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Manual methods', 'cliezoo' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Bank transfer, mobile banking, cheque or cash, with your own instructions and an optional QR code.', 'cliezoo' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function credentials(): array {
		return array();
	}

	/**
	 * {@inheritDoc}
	 */
	public function takes_keys(): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function charges(): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function currencies(): array {
		return array();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $account     The account row.
	 * @param array<string, mixed> $credentials The decrypted credentials.
	 * @return array<string, mixed> Whether it connected, and what to say.
	 */
	public function check( array $account, array $credentials ): array {
		return array(
			'ok'      => true,
			'message' => __( 'Manual methods need nothing to be connected.', 'cliezoo' ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $account     The account row.
	 * @param array<string, mixed> $credentials The decrypted credentials.
	 * @param array<string, mixed> $charge      What is being paid.
	 * @return array<string, mixed> Where to send the client, and what to record.
	 */
	public function start( array $account, array $credentials, array $charge ): array {
		// Nowhere to send anybody: the instructions are on the page, and
		// the client tells the studio when they have followed them.
		return array(
			'reference' => (string) ( $charge['reference'] ?? '' ),
			'status'    => 'reported',
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed>  $account     The account row.
	 * @param array<string, mixed>  $credentials The decrypted credentials.
	 * @param string                $body        The raw body.
	 * @param array<string, string> $headers     The headers.
	 * @return array<string, mixed> What the call turned out to be.
	 */
	public function webhook( array $account, array $credentials, string $body, array $headers ): array {
		// Nobody calls back about a bank transfer.
		return array(
			'verified'  => false,
			'event'     => '',
			'reference' => '',
		);
	}
}
