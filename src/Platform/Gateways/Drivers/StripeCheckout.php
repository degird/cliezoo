<?php
/**
 * Payments through Stripe Checkout: cards, Apple Pay, Google Pay and Link.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Gateways\Drivers;

use Cliezoo\Infrastructure\Http\SafeHttp;
use Cliezoo\Platform\Gateways\ConfirmsOnReturn;
use Cliezoo\Platform\Gateways\Gateway;
use Cliezoo\Platform\Gateways\RefundsPayments;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A Checkout Session is made on Stripe and the client is sent to it.
 *
 * Cliezoo's own driver: it calls Stripe's REST API with the WordPress HTTP
 * API. Stripe's PHP library is not used or included.
 *
 * Nothing about the card is ever typed into this plugin, and no card detail
 * passes through the site. That is not caution for its own sake: the moment
 * a card number touches this server, the studio running it inherits a
 * compliance problem it did not ask for and cannot see.
 *
 * What is taken is the amount in minor units, which is what Stripe wants
 * and what the plugin already holds, so nothing is converted on the way and
 * nothing can be lost to a float.
 */
final class StripeCheckout implements Gateway, RefundsPayments, ConfirmsOnReturn {

	private const API = 'https://api.stripe.com/v1/';

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'stripe';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'Stripe';
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Cards, Apple Pay, Google Pay and Link.', 'cliezoo' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function credentials(): array {
		return array(
			'secret_key'     => __( 'Secret key', 'cliezoo' ),
			'webhook_secret' => __( 'Webhook signing secret', 'cliezoo' ),
		);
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
	 * A call to Stripe, with the key in the header and never in the URL.
	 *
	 * @param string               $key    The secret key.
	 * @param string               $path   API path.
	 * @param array<string, mixed> $body   Form fields, or empty for a GET.
	 * @return array{ok: bool, status: int, data: array<string, mixed>, message: string}
	 */
	private function call( string $key, string $path, array $body = array() ) {
		$args = array(
			'timeout' => 15,
			'headers' => array(
				'Authorization' => 'Bearer ' . $key,
				'Content-Type'  => 'application/x-www-form-urlencoded',
			),
		);
		if ( $body ) {
			$args['body'] = http_build_query( $body );
		}
		$answer = SafeHttp::request( $body ? 'POST' : 'GET', self::API . $path, $args );
		if ( is_wp_error( $answer ) ) {
			return array(
				'ok'      => false,
				'status'  => 0,
				'data'    => array(),
				'message' => $answer->get_error_message(),
			);
		}
		$status = (int) wp_remote_retrieve_response_code( $answer );
		$data   = json_decode( (string) wp_remote_retrieve_body( $answer ), true );
		$data   = is_array( $data ) ? $data : array();
		return array(
			'ok'      => $status >= 200 && $status < 300,
			'status'  => $status,
			'data'    => $data,
			'message' => (string) ( $data['error']['message'] ?? '' ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $account     The account row.
	 * @param array<string, mixed> $credentials The decrypted credentials.
	 * @return array<string, mixed> Whether it connected, and what to say.
	 */
	public function check( array $account, array $credentials ): array {
		$answer = $this->call( (string) ( $credentials['secret_key'] ?? '' ), 'account' );
		if ( ! $answer['ok'] ) {
			return array(
				'ok'      => false,
				'message' => '' !== $answer['message']
					? $answer['message']
					: __( 'Stripe did not accept that key.', 'cliezoo' ),
			);
		}
		return array(
			'ok'           => true,
			'message'      => __( 'Connected.', 'cliezoo' ),
			'account_name' => (string) ( $answer['data']['business_profile']['name'] ?? $answer['data']['id'] ?? '' ),
			'settles_in'   => strtoupper( (string) ( $answer['data']['default_currency'] ?? '' ) ),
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
		$amount   = (int) ( $charge['amount'] ?? 0 );
		$currency = strtolower( (string) ( $charge['currency'] ?? '' ) );
		$fields   = array(
			'mode'                                   => 'payment',
			'success_url'                            => (string) ( $charge['return_url'] ?? '' ),
			'cancel_url'                             => (string) ( $charge['cancel_url'] ?? '' ),
			// Our own reference travels there and comes back on the
			// webhook, so a payment can be matched to an invoice
			// without trusting anything the client could edit.
			'client_reference_id'                    => (string) ( $charge['reference'] ?? '' ),
			'line_items[0][quantity]'                => 1,
			'line_items[0][price_data][currency]'    => $currency,
			'line_items[0][price_data][unit_amount]' => $amount,
			'line_items[0][price_data][product_data][name]' => (string) ( $charge['description'] ?? '' ),
		);
		// What the client's statement says after the studio's name (D-0095).
		$suffix = trim( (string) ( $charge['statement_descriptor'] ?? '' ) );
		if ( '' !== $suffix ) {
			$fields['payment_intent_data[statement_descriptor_suffix]'] = $suffix;
		}
		/**
		 * The Checkout Session's fields, for an add-on that offers more
		 * ways to pay through it (bank debit: ACH, SEPA, BACS).
		 *
		 * @param array<string, mixed> $fields  Form fields for Stripe.
		 * @param array<string, mixed> $account The account.
		 * @param array<string, mixed> $charge  What is being paid.
		 */
		$fields = (array) apply_filters( 'cliezoo_stripe_checkout_fields', $fields, $account, $charge );
		$answer = $this->call( (string) ( $credentials['secret_key'] ?? '' ), 'checkout/sessions', $fields );
		if ( ! $answer['ok'] ) {
			return array(
				'reference' => (string) ( $charge['reference'] ?? '' ),
				'status'    => 'failed',
				// The other drivers all have a sentence for a failure that
				// came back without one — a proxy 502, an HTML error page —
				// and a client on the pay page should not be shown a blank.
				'message'   => '' !== (string) $answer['message']
					? $answer['message']
					: __( 'Stripe would not start that payment.', 'cliezoo' ),
			);
		}
		return array(
			'redirect'  => (string) ( $answer['data']['url'] ?? '' ),
			'reference' => (string) ( $charge['reference'] ?? '' ),
			'status'    => 'started',
			// The Checkout Session's id, kept on the attempt: when the client
			// comes back, Stripe is asked about this session (on_return).
			'their_ref' => (string) ( $answer['data']['id'] ?? '' ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * A site Stripe's webhook cannot reach (a local one, or one whose
	 * webhook was never set up) never heard that its client had paid. Asked
	 * when the client comes back, Stripe's own word on the session settles
	 * it; the webhook, when it comes, is a repeat.
	 *
	 * @param array<string, mixed> $account     The account row.
	 * @param array<string, mixed> $credentials The decrypted credentials.
	 * @param array<string, mixed> $attempt     The attempt.
	 * @return array<string, mixed>
	 */
	public function on_return( array $account, array $credentials, array $attempt ): array {
		unset( $account );
		$session = (string) ( $attempt['their_ref'] ?? '' );
		if ( ! str_starts_with( $session, 'cs_' ) ) {
			return array();
		}
		$answer = $this->call( (string) ( $credentials['secret_key'] ?? '' ), 'checkout/sessions/' . rawurlencode( $session ) );
		if ( ! $answer['ok'] ) {
			return array();
		}
		$object = (array) $answer['data'];
		// A bank debit's session completes before its money arrives: only
		// "paid" is paid, as on the webhook.
		if ( 'paid' !== (string) ( $object['payment_status'] ?? '' ) ) {
			return array();
		}
		return array(
			'verified'  => true,
			'event'     => 'return:' . $session,
			'kind'      => 'checkout.session.completed',
			'paid'      => true,
			'failed'    => false,
			'disputed'  => false,
			'reference' => (string) ( $object['client_reference_id'] ?? '' ),
			'their_ref' => (string) ( $object['payment_intent'] ?? $session ),
			'amount'    => (int) ( $object['amount_total'] ?? 0 ),
			'currency'  => strtoupper( (string) ( $object['currency'] ?? '' ) ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed>  $account     The account row.
	 * @param array<string, mixed>  $credentials The decrypted credentials.
	 * @param string                $body        The raw body.
	 * @param array<string, string> $headers     The headers, lower-cased.
	 * @return array<string, mixed> What the call turned out to be.
	 */
	public function webhook( array $account, array $credentials, string $body, array $headers ): array {
		$nothing = array(
			'verified'  => false,
			'event'     => '',
			'reference' => '',
		);
		$secret  = (string) ( $credentials['webhook_secret'] ?? '' );
		$header  = (string) ( $headers['stripe-signature'] ?? '' );
		if ( '' === $secret || '' === $header || ! $this->signed( $body, $header, $secret ) ) {
			return $nothing;
		}
		$event = json_decode( $body, true );
		if ( ! is_array( $event ) ) {
			return $nothing;
		}
		$object = (array) ( $event['data']['object'] ?? array() );
		$kind   = (string) ( $event['type'] ?? '' );
		return array(
			'verified'  => true,
			'event'     => (string) ( $event['id'] ?? '' ),
			'kind'      => $kind,
			// A bank debit's session completes before its money arrives:
			// paid only once Stripe says so, now or by the later event.
			'paid'      => ( 'checkout.session.completed' === $kind && 'unpaid' !== (string) ( $object['payment_status'] ?? 'paid' ) )
				|| 'checkout.session.async_payment_succeeded' === $kind,
			// A session that expired is somebody who left the pay page, not
			// a payment that failed: read as one, the client was emailed
			// that their payment failed (F-0255).
			'failed'    => 'checkout.session.async_payment_failed' === $kind,
			// A chargeback. The money has already left the studio's
			// account, whatever anybody thinks about it.
			'disputed'  => in_array( $kind, array( 'charge.dispute.created', 'charge.dispute.funds_withdrawn' ), true ),
			'reference' => (string) ( $object['client_reference_id'] ?? '' ),
			// Their id for the charge, not ours. A refund goes back down
			// the same wire it came up, and the wire is named by them.
			'their_ref' => (string) ( $object['payment_intent'] ?? $object['id'] ?? '' ),
			'amount'    => (int) ( $object['amount_total'] ?? 0 ),
			'currency'  => strtoupper( (string) ( $object['currency'] ?? '' ) ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * Stripe refunds against the payment intent rather than against our own
	 * reference, which is why the intent's id is kept when the callback
	 * arrives. Leaving the amount off refunds the whole charge, which is
	 * what Stripe does with a missing amount and what a studio means by
	 * "refund it".
	 *
	 * @param array<string, mixed> $account     The account row.
	 * @param array<string, mixed> $credentials The decrypted credentials.
	 * @param array<string, mixed> $refund      What to send back.
	 * @return array{ok: bool, reference?: string, amount?: int, message?: string}
	 */
	public function refund( array $account, array $credentials, array $refund ): array {
		unset( $account );
		$their = (string) ( $refund['their_ref'] ?? '' );
		if ( '' === $their ) {
			return array(
				'ok'      => false,
				'message' => __( 'Stripe was never told about this payment, so it cannot send it back.', 'cliezoo' ),
			);
		}
		$body = array( 'payment_intent' => $their );
		if ( (int) ( $refund['amount'] ?? 0 ) > 0 ) {
			$body['amount'] = (int) $refund['amount'];
		}
		if ( '' !== (string) ( $refund['reason'] ?? '' ) ) {
			// Stripe's own reasons are a closed list; anything else goes in
			// the metadata, where it is kept rather than refused.
			$body['metadata[reason]'] = mb_substr( (string) $refund['reason'], 0, 480 );
		}
		$answer = $this->call( (string) ( $credentials['secret_key'] ?? '' ), 'refunds', $body );
		if ( ! $answer['ok'] ) {
			return array(
				'ok'      => false,
				'message' => '' !== (string) $answer['message']
					? (string) $answer['message']
					: __( 'Stripe would not send that payment back.', 'cliezoo' ),
			);
		}
		return array(
			'ok'        => true,
			'reference' => (string) ( $answer['data']['id'] ?? '' ),
			'amount'    => (int) ( $answer['data']['amount'] ?? 0 ),
		);
	}

	/**
	 * Whether the body really came from Stripe.
	 *
	 * The timestamp is part of what is signed, so an old call that was
	 * captured cannot be replayed later: the signature still matches but
	 * the age gives it away.
	 *
	 * @param string $body   The raw body.
	 * @param string $header The Stripe-Signature header.
	 * @param string $secret The signing secret.
	 * @return bool
	 */
	private function signed( string $body, string $header, string $secret ): bool {
		$stamp = '';
		$given = array();
		foreach ( explode( ',', $header ) as $part ) {
			$pair = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $pair ) ) {
				continue;
			}
			if ( 't' === $pair[0] ) {
				$stamp = $pair[1];
			} elseif ( 'v1' === $pair[0] ) {
				$given[] = $pair[1];
			}
		}
		if ( '' === $stamp || ! $given || abs( time() - (int) $stamp ) > 5 * MINUTE_IN_SECONDS ) {
			return false;
		}
		$ours = hash_hmac( 'sha256', $stamp . '.' . $body, $secret );
		foreach ( $given as $one ) {
			if ( hash_equals( $ours, $one ) ) {
				return true;
			}
		}
		return false;
	}
}
