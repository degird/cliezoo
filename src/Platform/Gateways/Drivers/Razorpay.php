<?php
/**
 * Razorpay: cards, netbanking, UPI and wallets.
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
 * A Payment Link is made at Razorpay and the client is sent to it.
 *
 * A link rather than an embedded form: the same reason as everywhere else
 * here, that nothing about a card should pass through a studio's own
 * WordPress. It also means UPI works, which is how most of Razorpay's
 * clients actually pay, and which an embedded card form would quietly
 * exclude.
 */
final class Razorpay implements Gateway, RefundsPayments, ConfirmsOnReturn {

	private const API = 'https://api.razorpay.com/v1/';

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'razorpay';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'Razorpay';
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Cards, netbanking, UPI and wallets.', 'cliezoo' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function credentials(): array {
		return array(
			'key_id'         => __( 'Key ID', 'cliezoo' ),
			'key_secret'     => __( 'Key secret', 'cliezoo' ),
			'webhook_secret' => __( 'Webhook secret', 'cliezoo' ),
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
	 * A call to Razorpay.
	 *
	 * @param array<string, mixed> $credentials The credentials.
	 * @param string               $method      HTTP method.
	 * @param string               $path        API path.
	 * @param array<string, mixed> $body        JSON body.
	 * @return array{ok: bool, data: array<string, mixed>, message: string}
	 */
	private function call( array $credentials, string $method, string $path, array $body = array() ): array {
		$args = array(
			'timeout' => 20,
			'headers' => array(
				'Authorization' => 'Basic ' . base64_encode( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP basic auth, as the provider requires.
					(string) ( $credentials['key_id'] ?? '' ) . ':' . (string) ( $credentials['key_secret'] ?? '' )
				),
				'Content-Type'  => 'application/json',
			),
		);
		if ( $body ) {
			$args['body'] = (string) wp_json_encode( $body );
		}
		$answer = SafeHttp::request( $method, self::API . $path, $args );
		if ( is_wp_error( $answer ) ) {
			return array(
				'ok'      => false,
				'data'    => array(),
				'message' => $answer->get_error_message(),
			);
		}
		$status = (int) wp_remote_retrieve_response_code( $answer );
		$data   = json_decode( (string) wp_remote_retrieve_body( $answer ), true );
		$data   = is_array( $data ) ? $data : array();
		return array(
			'ok'      => $status >= 200 && $status < 300,
			'data'    => $data,
			'message' => (string) ( $data['error']['description'] ?? '' ),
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
		// Asking for one payment is the cheapest thing that proves the keys
		// work; an empty list is a perfectly good answer.
		$answer = $this->call( $credentials, 'GET', 'payments?count=1' );
		if ( ! $answer['ok'] ) {
			return array(
				'ok'      => false,
				'message' => '' !== $answer['message']
					? $answer['message']
					: __( 'Razorpay did not accept those keys.', 'cliezoo' ),
			);
		}
		return array(
			'ok'      => true,
			'message' => __( 'Connected.', 'cliezoo' ),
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
		$reference = (string) ( $charge['reference'] ?? '' );
		$answer    = $this->call(
			$credentials,
			'POST',
			'payment_links',
			array(
				'amount'          => (int) ( $charge['amount'] ?? 0 ),
				'currency'        => strtoupper( (string) ( $charge['currency'] ?? '' ) ),
				'description'     => (string) ( $charge['description'] ?? '' ),
				'callback_url'    => (string) ( $charge['return_url'] ?? '' ),
				'callback_method' => 'get',
				// Ours, and it comes back on the webhook.
				'notes'           => array( 'cliezoo_reference' => $reference ),
			)
		);
		if ( ! $answer['ok'] || '' === (string) ( $answer['data']['short_url'] ?? '' ) ) {
			return array(
				'reference' => $reference,
				'status'    => 'failed',
				'message'   => '' !== $answer['message']
					? $answer['message']
					: __( 'Razorpay would not start that payment.', 'cliezoo' ),
			);
		}
		return array(
			'redirect'  => (string) $answer['data']['short_url'],
			'reference' => $reference,
			'status'    => 'started',
			// The Payment Link's id, kept on the attempt: when the client
			// comes back, Razorpay is asked about this link (on_return).
			'their_ref' => (string) ( $answer['data']['id'] ?? '' ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * A site Razorpay's webhook cannot reach never heard that its client
	 * had paid. Asked when the client comes back, Razorpay's own word on
	 * the link and its captured payment settles it; the webhook, when it
	 * comes, is a repeat.
	 *
	 * @param array<string, mixed> $account     The account row.
	 * @param array<string, mixed> $credentials The decrypted credentials.
	 * @param array<string, mixed> $attempt     The attempt.
	 * @return array<string, mixed>
	 */
	public function on_return( array $account, array $credentials, array $attempt ): array {
		unset( $account );
		$link = (string) ( $attempt['their_ref'] ?? '' );
		if ( ! str_starts_with( $link, 'plink_' ) ) {
			return array();
		}
		$answer = $this->call( $credentials, 'GET', 'payment_links/' . rawurlencode( $link ) );
		if ( ! $answer['ok'] || 'paid' !== (string) ( $answer['data']['status'] ?? '' ) ) {
			return array();
		}
		$found = '';
		foreach ( (array) ( $answer['data']['payments'] ?? array() ) as $one ) {
			if ( 'captured' === (string) ( $one['status'] ?? '' ) ) {
				$found = (string) ( $one['payment_id'] ?? '' );
			}
		}
		if ( '' === $found ) {
			return array();
		}
		$paid = $this->call( $credentials, 'GET', 'payments/' . rawurlencode( $found ) );
		if ( ! $paid['ok'] || 'captured' !== (string) ( $paid['data']['status'] ?? '' ) ) {
			return array();
		}
		$payment = (array) $paid['data'];
		return array(
			'verified'  => true,
			'event'     => 'return:' . $link,
			'kind'      => 'payment_link.paid',
			'paid'      => true,
			'failed'    => false,
			'disputed'  => false,
			// Razorpay copies the link's notes onto its payment (checked in
			// its sandbox); the link's own are the fallback.
			'reference' => (string) ( $payment['notes']['cliezoo_reference'] ?? $answer['data']['notes']['cliezoo_reference'] ?? '' ),
			'their_ref' => (string) ( $payment['id'] ?? '' ),
			'amount'    => (int) ( $payment['amount'] ?? 0 ),
			'currency'  => strtoupper( (string) ( $payment['currency'] ?? '' ) ),
			'fee'       => (int) ( $payment['fee'] ?? 0 ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * Razorpay refunds against its own payment id, which is why that is
	 * kept when the callback arrives. A refund with no amount is the whole
	 * payment, which is what their API does with the field left off.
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
				'message' => __( 'Razorpay was never told about this payment, so it cannot send it back.', 'cliezoo' ),
			);
		}
		$body = array();
		if ( (int) ( $refund['amount'] ?? 0 ) > 0 ) {
			$body['amount'] = (int) $refund['amount'];
		}
		if ( '' !== (string) ( $refund['reason'] ?? '' ) ) {
			$body['notes'] = array( 'reason' => mb_substr( (string) $refund['reason'], 0, 240 ) );
		}
		$answer = $this->call( $credentials, 'POST', 'payments/' . rawurlencode( $their ) . '/refund', $body );
		if ( ! $answer['ok'] ) {
			return array(
				'ok'      => false,
				'message' => '' !== (string) $answer['message']
					? (string) $answer['message']
					: __( 'Razorpay would not send that payment back.', 'cliezoo' ),
			);
		}
		return array(
			'ok'        => true,
			'reference' => (string) ( $answer['data']['id'] ?? '' ),
			'amount'    => (int) ( $answer['data']['amount'] ?? 0 ),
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
		$given   = (string) ( $headers['x-razorpay-signature'] ?? '' );
		if ( '' === $secret || '' === $given
			|| ! hash_equals( hash_hmac( 'sha256', $body, $secret ), $given ) ) {
			return $nothing;
		}
		$event = json_decode( $body, true );
		if ( ! is_array( $event ) ) {
			return $nothing;
		}
		$kind    = (string) ( $event['event'] ?? '' );
		$payment = (array) ( $event['payload']['payment']['entity'] ?? array() );
		return array(
			'verified'  => true,
			// Razorpay's own id for the delivery, which is what makes a
			// repeat of it recognisable.
			'event'     => (string) ( $headers['x-razorpay-event-id'] ?? ( $payment['id'] ?? '' ) ),
			'kind'      => $kind,
			'paid'      => in_array( $kind, array( 'payment.captured', 'payment_link.paid' ), true ),
			'failed'    => 'payment.failed' === $kind,
			// A chargeback raised with the client's bank.
			'disputed'  => in_array( $kind, array( 'payment.dispute.created', 'payment.dispute.lost' ), true ),
			'reference' => (string) ( $payment['notes']['cliezoo_reference'] ?? '' ),
			// Their id for the payment, which is what a refund is sent
			// against. Ours means nothing to them.
			'their_ref' => (string) ( $payment['id'] ?? '' ),
			'amount'    => (int) ( $payment['amount'] ?? 0 ),
			'currency'  => strtoupper( (string) ( $payment['currency'] ?? '' ) ),
			'fee'       => (int) ( $payment['fee'] ?? 0 ),
		);
	}
}
