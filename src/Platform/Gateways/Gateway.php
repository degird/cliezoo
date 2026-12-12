<?php
/**
 * What every way of taking money has to be able to do.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Gateways;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A driver is the code for one way of being paid; an account is a studio's
 * connection to it. The driver never reads the database and never touches
 * an invoice: it is handed the account and the amount, and it answers.
 *
 * That separation is what lets a manual bank transfer, Stripe and a QR code
 * for bKash all be the same kind of thing to the rest of the plugin, and it
 * is what lets Pro add a gateway without Free knowing the name of it.
 *
 * Nothing here takes a cut. Cliezoo charges no platform fee on any gateway
 * in either plugin, so there is nowhere in this interface for one to be
 * taken.
 */
interface Gateway {

	/**
	 * The machine name, e.g. "stripe". Stable: it is stored on accounts.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * What the studio sees in the list, e.g. "Stripe".
	 *
	 * @return string
	 */
	public function label(): string;

	/**
	 * One line about what it takes, e.g. "Cards, Apple Pay, Google Pay".
	 *
	 * @return string
	 */
	public function description(): string;

	/**
	 * Which credentials it needs, as field name => label.
	 *
	 * Every one of them is a secret: they are encrypted at rest and never
	 * come back out through REST.
	 *
	 * @return array<string, string>
	 */
	public function credentials(): array;

	/**
	 * Whether it can be connected by pasting keys rather than by OAuth.
	 *
	 * @return bool
	 */
	public function takes_keys(): bool;

	/**
	 * Whether money moves through it, or the studio is paid outside it.
	 *
	 * A manual method is told about a payment; a processor makes one. What
	 * the client is shown differs entirely, so the page has to know which
	 * it is dealing with.
	 *
	 * @return bool
	 */
	public function charges(): bool;

	/**
	 * Currencies it can take, or an empty array for "whatever it is given".
	 *
	 * @return array<int, string>
	 */
	public function currencies(): array;

	/**
	 * Checks an account's credentials against the provider.
	 *
	 * @param array<string, mixed> $account     The account row.
	 * @param array<string, mixed> $credentials The decrypted credentials.
	 * @return array<string, mixed> ok, message, account_name where the provider names the account, and settles_in where it says what it pays out in.
	 */
	public function check( array $account, array $credentials ): array;

	/**
	 * Starts a payment, and says where the client should be sent.
	 *
	 * @param array<string, mixed> $account     The account row.
	 * @param array<string, mixed> $credentials The decrypted credentials.
	 * @param array<string, mixed> $charge      amount, currency, reference, description, return_url, cancel_url.
	 * @return array<string, mixed> reference and status always; redirect where the client is sent away; message when it would not start.
	 */
	public function start( array $account, array $credentials, array $charge ): array;

	/**
	 * Reads one of the provider's webhook calls.
	 *
	 * The driver verifies the signature itself, because only it knows how
	 * the provider signs. Returning `verified => false` is what stops the
	 * call being acted on, so a driver that cannot check a signature must
	 * say so rather than assume the best.
	 *
	 * @param array<string, mixed>  $account     The account row.
	 * @param array<string, mixed>  $credentials The decrypted credentials.
	 * @param string                $body        The raw request body.
	 * @param array<string, string> $headers    The request headers, lower-cased.
	 * @return array<string, mixed> verified, event (the provider's own id for it), reference, and whatever the driver could read: paid, failed, amount, currency, fee, message.
	 */
	public function webhook( array $account, array $credentials, string $body, array $headers ): array;
}
