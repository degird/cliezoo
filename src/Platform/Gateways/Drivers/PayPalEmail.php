<?php
/**
 * PayPal with nothing but an email address.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Gateways\Drivers;

use Cliezoo\Infrastructure\Http\SafeHttp;
use Cliezoo\Platform\Gateways\Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The oldest way PayPal has of being paid, and still the easiest: a link
 * to PayPal's own checkout that names the studio's PayPal address, and a
 * note PayPal sends back when the money has moved.
 *
 * No keys, no app, nothing to paste into PayPal. The note is believed only
 * after PayPal itself has said it sent it: the whole note goes back to
 * PayPal and the answer has to be VERIFIED. And then it has to be about
 * this studio's address, in this studio's mode, and carry a reference this
 * site made — the same three things any other processor's callback must
 * be.
 *
 * What it cannot do is send money back: that needs the API, and a studio
 * that wants refunds from here connects PayPal with its keys instead.
 */
final class PayPalEmail implements Gateway {

	private const CHECKOUT_LIVE = 'https://www.paypal.com/cgi-bin/webscr';
	private const CHECKOUT_TEST = 'https://www.sandbox.paypal.com/cgi-bin/webscr';
	private const VERIFY_LIVE   = 'https://ipnpb.paypal.com/cgi-bin/webscr';
	private const VERIFY_TEST   = 'https://ipnpb.sandbox.paypal.com/cgi-bin/webscr';

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'paypal_email';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'PayPal (email only)', 'cliezoo' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Clients pay through PayPal with only your PayPal email address — no keys. Payments are recorded when PayPal confirms them. Refunds are made in PayPal.', 'cliezoo' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function credentials(): array {
		return array(
			'email' => __( 'Your PayPal email address', 'cliezoo' ),
		);
	}

	/**
	 * Which of the credentials are not secret, and can be shown as typed.
	 *
	 * @return string[]
	 */
	public function plain_fields(): array {
		return array( 'email' );
	}

	/**
	 * Whether the studio has to give PayPal an address. It does not: each
	 * payment tells PayPal where to send its note.
	 *
	 * @return bool
	 */
	public function needs_webhook_setup(): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function takes_keys(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function charges(): bool {
		return true;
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
	 * There is nothing to ask PayPal: an address is either written properly
	 * or it is not, and whether it is a PayPal account is something only
	 * the first payment finds out.
	 *
	 * @param array<string, mixed> $account     The account row.
	 * @param array<string, mixed> $credentials The credentials.
	 * @return array<string, mixed>
	 */
	public function check( array $account, array $credentials ): array {
		unset( $account );
		$email = trim( (string) ( $credentials['email'] ?? '' ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'That is not an email address.', 'cliezoo' ),
			);
		}
		return array(
			'ok'           => true,
			'message'      => __( 'Ready. Check the address is the one your PayPal account uses: money sent to another goes to whoever has it.', 'cliezoo' ),
			'account_name' => $email,
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $account     The account row.
	 * @param array<string, mixed> $credentials The credentials.
	 * @param array<string, mixed> $charge      What is being paid.
	 * @return array<string, mixed>
	 */
	public function start( array $account, array $credentials, array $charge ): array {
		$reference = (string) ( $charge['reference'] ?? '' );
		$email     = trim( (string) ( $credentials['email'] ?? '' ) );
		$currency  = strtoupper( (string) ( $charge['currency'] ?? '' ) );
		if ( '' === $email ) {
			return array(
				'reference' => $reference,
				'status'    => 'failed',
				'message'   => __( 'No PayPal address is set up.', 'cliezoo' ),
			);
		}
		$query = array(
			'cmd'           => '_xclick',
			'business'      => $email,
			'item_name'     => (string) ( $charge['description'] ?? '' ),
			'amount'        => PayPal::decimal( (int) ( $charge['amount'] ?? 0 ), $currency ),
			'currency_code' => $currency,
			// Ours, and it comes back on PayPal's note.
			'custom'        => $reference,
			'notify_url'    => (string) ( $charge['notify_url'] ?? '' ),
			'return'        => (string) ( $charge['return_url'] ?? '' ),
			'cancel_return' => (string) ( $charge['cancel_url'] ?? '' ),
			'no_shipping'   => '1',
			'no_note'       => '1',
			'charset'       => 'utf-8',
		);
		return array(
			'redirect'  => ( $this->live( $account ) ? self::CHECKOUT_LIVE : self::CHECKOUT_TEST )
				. '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ),
			'reference' => $reference,
			'status'    => 'started',
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed>  $account     The account row.
	 * @param array<string, mixed>  $credentials The credentials.
	 * @param string                $body        The raw body, as PayPal sent it.
	 * @param array<string, string> $headers     The headers, lower-cased.
	 * @return array<string, mixed>
	 */
	public function webhook( array $account, array $credentials, string $body, array $headers ): array {
		unset( $headers );
		$nothing = array(
			'verified'  => false,
			'event'     => '',
			'reference' => '',
		);
		if ( '' === $body ) {
			return $nothing;
		}
		$note = array();
		parse_str( $body, $note );

		// A sandbox note is not money, and a live note is not a test: a
		// note from the other side is not believed whatever PayPal says
		// about it.
		$live = $this->live( $account );
		$test = ! empty( $note['test_ipn'] );
		if ( $live === $test ) {
			return $nothing;
		}

		// About this studio's PayPal, not somebody else's.
		$ours = strtolower( trim( (string) ( $credentials['email'] ?? '' ) ) );
		$to   = array(
			strtolower( trim( (string) ( $note['receiver_email'] ?? '' ) ) ),
			strtolower( trim( (string) ( $note['business'] ?? '' ) ) ),
		);
		if ( '' === $ours || ! in_array( $ours, $to, true ) ) {
			return $nothing;
		}

		// And PayPal says it sent it: the note goes back exactly as it came,
		// and the answer has to be the one word.
		$answer = SafeHttp::request(
			'POST',
			$live ? self::VERIFY_LIVE : self::VERIFY_TEST,
			array(
				'timeout' => 20,
				'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
				'body'    => 'cmd=_notify-validate&' . $body,
			)
		);
		if ( is_wp_error( $answer )
			|| 200 !== (int) wp_remote_retrieve_response_code( $answer )
			|| 'VERIFIED' !== trim( (string) wp_remote_retrieve_body( $answer ) ) ) {
			return $nothing;
		}

		$status   = (string) ( $note['payment_status'] ?? '' );
		$currency = strtoupper( (string) ( $note['mc_currency'] ?? '' ) );
		$txn      = (string) ( $note['txn_id'] ?? '' );
		return array(
			'verified'  => true,
			// One transaction sends a note for each thing that happens to it
			// (pending, then completed), so each is its own event.
			'event'     => '' !== $txn ? $txn . ':' . $status : '',
			'kind'      => $status,
			'paid'      => 'Completed' === $status,
			'failed'    => in_array( $status, array( 'Denied', 'Failed', 'Expired', 'Voided' ), true ),
			'disputed'  => 'Reversed' === $status,
			'reference' => (string) ( $note['custom'] ?? '' ),
			'their_ref' => $txn,
			'amount'    => PayPal::minor( (string) ( $note['mc_gross'] ?? '0' ), $currency ),
			'currency'  => $currency,
			'fee'       => PayPal::minor( (string) ( $note['mc_fee'] ?? '0' ), $currency ),
			'message'   => (string) ( $note['reason_code'] ?? ( $note['pending_reason'] ?? '' ) ),
		);
	}

	/**
	 * Whether this account takes real money.
	 *
	 * @param array<string, mixed> $account The account row.
	 * @return bool
	 */
	private function live( array $account ): bool {
		return 'live' === (string) ( $account['mode'] ?? 'test' );
	}
}
