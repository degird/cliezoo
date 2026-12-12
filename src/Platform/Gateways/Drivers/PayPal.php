<?php
/**
 * PayPal: PayPal balance, Venmo and cards.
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
 * An Order is created and the client approves it at PayPal.
 *
 * PayPal talks in decimal strings rather than minor units, which is exactly
 * the seam where money goes missing. The conversion happens once, here,
 * from the integer the plugin holds, and never by parsing a float.
 *
 * Test mode is a different hostname rather than a flag, so an account left
 * in test mode cannot quietly take a real payment.
 */
final class PayPal implements Gateway, RefundsPayments, ConfirmsOnReturn {

	private const LIVE = 'https://api-m.paypal.com/';
	private const TEST = 'https://api-m.sandbox.paypal.com/';

	/**
	 * Currencies PayPal counts in whole units rather than hundredths.
	 * Sending 12.34 JPY is not a smaller payment; it is a rejected one.
	 */
	private const WHOLE = array( 'JPY', 'HUF', 'TWD' );

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'paypal';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'PayPal';
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		// Shown to the client on the pay page, so it says what they can pay
		// with; the webhook's setup is the studio's (webhook_events).
		return __( 'PayPal, Venmo and cards.', 'cliezoo' );
	}

	/**
	 * Which events to give the webhook, for the studio setting it up. An
	 * approved order is also taken when the client comes back (on_return);
	 * the webhook still brings the ones they never come back from, and
	 * reversals and disputes.
	 *
	 * @return string
	 */
	public function webhook_events(): string {
		return __( 'Give the webhook the events Checkout order approved, Payment capture completed, denied and reversed, and Customer dispute created and updated.', 'cliezoo' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function credentials(): array {
		return array(
			'client_id'     => __( 'Client ID', 'cliezoo' ),
			'client_secret' => __( 'Secret', 'cliezoo' ),
			'webhook_id'    => __( 'Webhook ID', 'cliezoo' ),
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
	 * Where this account talks to.
	 *
	 * @param array<string, mixed> $account The account row.
	 * @return string
	 */
	private function host( array $account ): string {
		return 'live' === (string) ( $account['mode'] ?? 'test' ) ? self::LIVE : self::TEST;
	}

	/**
	 * An amount as PayPal wants it written.
	 *
	 * @param int    $minor    Minor units.
	 * @param string $currency Currency.
	 * @return string
	 */
	public static function decimal( int $minor, string $currency ): string {
		if ( in_array( strtoupper( $currency ), self::WHOLE, true ) ) {
			return (string) $minor;
		}
		return number_format( $minor / 100, 2, '.', '' );
	}

	/**
	 * An access token, or '' when the keys are wrong.
	 *
	 * @param array<string, mixed> $account     The account row.
	 * @param array<string, mixed> $credentials The credentials.
	 * @return string
	 */
	private function token( array $account, array $credentials ): string {
		$answer = SafeHttp::request(
			'POST',
			$this->host( $account ) . 'v1/oauth2/token',
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP basic auth, as the provider requires.
						(string) ( $credentials['client_id'] ?? '' ) . ':' . (string) ( $credentials['client_secret'] ?? '' )
					),
					'Content-Type'  => 'application/x-www-form-urlencoded',
				),
				'body'    => 'grant_type=client_credentials',
			)
		);
		if ( is_wp_error( $answer ) ) {
			return '';
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $answer ), true );
		return is_array( $data ) ? (string) ( $data['access_token'] ?? '' ) : '';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $account     The account row.
	 * @param array<string, mixed> $credentials The decrypted credentials.
	 * @return array<string, mixed> Whether it connected, and what to say.
	 */
	public function check( array $account, array $credentials ): array {
		$token = $this->token( $account, $credentials );
		if ( '' === $token ) {
			return array(
				'ok'      => false,
				'message' => __( 'PayPal did not accept those keys.', 'cliezoo' ),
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
		$token     = $this->token( $account, $credentials );
		if ( '' === $token ) {
			return array(
				'reference' => $reference,
				'status'    => 'failed',
				'message'   => __( 'PayPal did not accept those keys.', 'cliezoo' ),
			);
		}
		$currency = strtoupper( (string) ( $charge['currency'] ?? '' ) );
		$answer   = SafeHttp::request(
			'POST',
			$this->host( $account ) . 'v2/checkout/orders',
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'    => (string) wp_json_encode(
					array(
						'intent'              => 'CAPTURE',
						'purchase_units'      => array(
							array(
								// Ours, and it comes back on the webhook.
								'custom_id' => $reference,
								'amount'    => array(
									'currency_code' => $currency,
									'value'         => self::decimal( (int) ( $charge['amount'] ?? 0 ), $currency ),
								),
							),
						),
						'application_context' => array(
							'return_url' => (string) ( $charge['return_url'] ?? '' ),
							'cancel_url' => (string) ( $charge['cancel_url'] ?? '' ),
						),
					)
				),
			)
		);
		if ( is_wp_error( $answer ) ) {
			return array(
				'reference' => $reference,
				'status'    => 'failed',
				'message'   => $answer->get_error_message(),
			);
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $answer ), true );
		$data = is_array( $data ) ? $data : array();
		$go   = '';
		foreach ( (array) ( $data['links'] ?? array() ) as $link ) {
			if ( 'approve' === ( $link['rel'] ?? '' ) ) {
				$go = (string) ( $link['href'] ?? '' );
			}
		}
		if ( '' === $go ) {
			return array(
				'reference' => $reference,
				'status'    => 'failed',
				'message'   => (string) ( $data['message'] ?? __( 'PayPal would not start that payment.', 'cliezoo' ) ),
			);
		}
		return array(
			'redirect'  => $go,
			'reference' => $reference,
			'status'    => 'started',
			// The order's id, kept on the attempt: when the client comes
			// back, PayPal is asked about this order, and nothing the client
			// could edit (on_return).
			'their_ref' => (string) ( $data['id'] ?? '' ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * The client approving the order is not the money moving: until it is
	 * captured, nothing is taken. Captured here when they come back, and
	 * again by the webhook if it comes (PayPal-Request-Id makes the two one
	 * capture).
	 *
	 * @param array<string, mixed> $account     The account row.
	 * @param array<string, mixed> $credentials The decrypted credentials.
	 * @param array<string, mixed> $attempt     The attempt.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When PayPal could not be asked to capture.
	 */
	public function on_return( array $account, array $credentials, array $attempt ): array {
		$order = (string) ( $attempt['their_ref'] ?? '' );
		if ( '' === $order ) {
			return array();
		}
		$token = $this->token( $account, $credentials );
		if ( '' === $token ) {
			return array();
		}
		$answer = SafeHttp::request(
			'GET',
			$this->host( $account ) . 'v2/checkout/orders/' . rawurlencode( $order ),
			array(
				'timeout' => 15,
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
			)
		);
		if ( is_wp_error( $answer ) ) {
			return array();
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $answer ), true );
		$data = is_array( $data ) ? $data : array();
		// One name for what this return found, however many times the page
		// asks, so it is recognised as one event.
		$event  = array(
			'id'         => 'return:' . $order,
			'event_type' => 'CHECKOUT.ORDER.APPROVED',
			'resource'   => $data,
		);
		$status = (string) ( $data['status'] ?? '' );
		if ( 'APPROVED' === $status ) {
			return $this->capture( $account, $token, $event );
		}
		if ( 'COMPLETED' === $status ) {
			// Taken already (the webhook was first): said as its capture.
			$taken = (array) ( $data['purchase_units'][0]['payments']['captures'][0] ?? array() );
			if ( 'COMPLETED' !== (string) ( $taken['status'] ?? '' ) ) {
				return array();
			}
			return self::read(
				array(
					'id'         => $event['id'],
					'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
					'resource'   => $taken + array( 'custom_id' => (string) ( $data['purchase_units'][0]['custom_id'] ?? '' ) ),
				)
			);
		}
		// Not approved yet (the client left PayPal without paying): nothing.
		return array();
	}

	/**
	 * {@inheritDoc}
	 *
	 * PayPal refunds a capture rather than an order, which is why the
	 * capture's own id is kept when the callback arrives. The amount goes
	 * as a decimal string in the currency's own places — PayPal will not
	 * take minor units — and left off it refunds the whole capture, which
	 * is what a studio means by "refund it".
	 *
	 * @param array<string, mixed> $account     The account row.
	 * @param array<string, mixed> $credentials The decrypted credentials.
	 * @param array<string, mixed> $refund      What to send back.
	 * @return array{ok: bool, reference?: string, amount?: int, message?: string}
	 */
	public function refund( array $account, array $credentials, array $refund ): array {
		$their = (string) ( $refund['their_ref'] ?? '' );
		if ( '' === $their ) {
			return array(
				'ok'      => false,
				'message' => __( 'PayPal was never told about this payment, so it cannot send it back.', 'cliezoo' ),
			);
		}
		$token = $this->token( $account, $credentials );
		if ( '' === $token ) {
			return array(
				'ok'      => false,
				'message' => __( 'PayPal would not accept those keys.', 'cliezoo' ),
			);
		}

		$currency = strtoupper( (string) ( $refund['currency'] ?? '' ) );
		$amount   = (int) ( $refund['amount'] ?? 0 );
		$body     = array();
		if ( $amount > 0 ) {
			$body['amount'] = array(
				'value'         => self::decimal( $amount, $currency ),
				'currency_code' => $currency,
			);
		}
		if ( '' !== (string) ( $refund['reason'] ?? '' ) ) {
			$body['note_to_payer'] = mb_substr( (string) $refund['reason'], 0, 255 );
		}

		$answer = SafeHttp::request(
			'POST',
			$this->host( $account ) . 'v2/payments/captures/' . rawurlencode( $their ) . '/refund',
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'    => (string) wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $answer ) ) {
			return array(
				'ok'      => false,
				'message' => $answer->get_error_message(),
			);
		}
		$status = (int) wp_remote_retrieve_response_code( $answer );
		$data   = json_decode( (string) wp_remote_retrieve_body( $answer ), true );
		$data   = is_array( $data ) ? $data : array();
		if ( $status < 200 || $status >= 300 ) {
			return array(
				'ok'      => false,
				'message' => '' !== (string) ( $data['message'] ?? '' )
					? (string) $data['message']
					: __( 'PayPal would not send that payment back.', 'cliezoo' ),
			);
		}
		$sent = (array) ( $data['amount'] ?? array() );
		return array(
			'ok'        => true,
			'reference' => (string) ( $data['id'] ?? '' ),
			'amount'    => isset( $sent['value'] )
				? self::minor( (string) $sent['value'], $currency )
				: $amount,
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
		$token   = $this->token( $account, $credentials );
		if ( '' === $token ) {
			return $nothing;
		}
		$event = json_decode( $body, true );
		if ( ! is_array( $event ) ) {
			return $nothing;
		}

		// PayPal will not tell you how it signed; it checks for you. So the
		// body goes back with the headers it arrived with, and an answer of
		// anything but SUCCESS means this did not come from PayPal.
		$answer = SafeHttp::request(
			'POST',
			$this->host( $account ) . 'v1/notifications/verify-webhook-signature',
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'    => (string) wp_json_encode(
					array(
						'auth_algo'         => (string) ( $headers['paypal-auth-algo'] ?? '' ),
						'cert_url'          => (string) ( $headers['paypal-cert-url'] ?? '' ),
						'transmission_id'   => (string) ( $headers['paypal-transmission-id'] ?? '' ),
						'transmission_sig'  => (string) ( $headers['paypal-transmission-sig'] ?? '' ),
						'transmission_time' => (string) ( $headers['paypal-transmission-time'] ?? '' ),
						'webhook_id'        => (string) ( $credentials['webhook_id'] ?? '' ),
						'webhook_event'     => $event,
					)
				),
			)
		);
		if ( is_wp_error( $answer ) ) {
			return $nothing;
		}
		$said = json_decode( (string) wp_remote_retrieve_body( $answer ), true );
		if ( ! is_array( $said ) || 'SUCCESS' !== ( $said['verification_status'] ?? '' ) ) {
			return $nothing;
		}

		// The client approving an order is not the money moving: an order
		// made to be captured is taken when somebody asks for it, and until
		// then PAYMENT.CAPTURE.COMPLETED never comes.
		if ( 'CHECKOUT.ORDER.APPROVED' === ( $event['event_type'] ?? '' ) ) {
			return $this->capture( $account, $token, $event );
		}

		return self::read( $event );
	}

	/**
	 * Takes the money for an order the client approved, and says what came
	 * of it as the capture's own event would. Asked again for the same
	 * order (a retried callback), PayPal answers with the one capture.
	 *
	 * @param array<string, mixed> $account The account row.
	 * @param string               $token   An access token.
	 * @param array<string, mixed> $event   The approval event.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When PayPal could not be asked, so the callback is retried.
	 */
	private function capture( array $account, string $token, array $event ): array {
		$order  = (array) ( $event['resource'] ?? array() );
		$id     = (string) ( $order['id'] ?? '' );
		$answer = SafeHttp::request(
			'POST',
			$this->host( $account ) . 'v2/checkout/orders/' . rawurlencode( $id ) . '/capture',
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization'     => 'Bearer ' . $token,
					'Content-Type'      => 'application/json',
					'PayPal-Request-Id' => $id,
				),
				'body'    => '{}',
			)
		);
		if ( is_wp_error( $answer ) ) {
			throw new \RuntimeException( esc_html( $answer->get_error_message() ) );
		}
		$data  = json_decode( (string) wp_remote_retrieve_body( $answer ), true );
		$taken = (array) ( $data['purchase_units'][0]['payments']['captures'][0] ?? array() );
		$read  = self::read(
			array(
				'id'         => (string) ( $event['id'] ?? '' ),
				// Not completed (pending a review, say) is not paid yet; its
				// own capture event says so when it is.
				'event_type' => 'COMPLETED' === ( $taken['status'] ?? '' ) ? 'PAYMENT.CAPTURE.COMPLETED' : 'CHECKOUT.ORDER.APPROVED',
				'resource'   => $taken + array( 'custom_id' => (string) ( $order['purchase_units'][0]['custom_id'] ?? '' ) ),
			)
		);
		return $read;
	}

	/**
	 * What a verified PayPal event says, in the shape every driver answers in.
	 *
	 * @param array<string, mixed> $event The event PayPal sent.
	 * @return array<string, mixed>
	 */
	public static function read( array $event ): array {
		$resource = (array) ( $event['resource'] ?? array() );
		$kind     = (string) ( $event['event_type'] ?? '' );
		// A case is about a capture: the capture's id is under the case's
		// disputed transactions, where a refund or a capture has it as its own.
		$case     = (array) ( ( (array) ( $resource['disputed_transactions'] ?? array() ) )[0] ?? array() );
		$amount   = (array) ( $resource['amount'] ?? array() );
		$currency = strtoupper( (string) ( $amount['currency_code'] ?? '' ) );
		return array(
			'verified'  => true,
			'event'     => (string) ( $event['id'] ?? '' ),
			'kind'      => $kind,
			'paid'      => 'PAYMENT.CAPTURE.COMPLETED' === $kind,
			'failed'    => in_array( $kind, array( 'PAYMENT.CAPTURE.DENIED', 'PAYMENT.CAPTURE.REVERSED' ), true ),
			// A case opened against the payment. PayPal holds the money
			// while it decides.
			'disputed'  => in_array( $kind, array( 'CUSTOMER.DISPUTE.CREATED', 'CUSTOMER.DISPUTE.UPDATED' ), true ),
			'reference' => (string) ( $resource['custom_id'] ?? '' ),
			// Their id for the capture, which is what a refund is sent
			// against. Ours means nothing to them.
			'their_ref' => str_starts_with( $kind, 'CUSTOMER.DISPUTE.' )
				? (string) ( $case['seller_transaction_id'] ?? '' )
				: (string) ( $resource['id'] ?? '' ),
			'amount'    => self::minor( (string) ( $amount['value'] ?? '0' ), $currency ),
			'currency'  => $currency,
		);
	}

	/**
	 * A decimal string back to minor units, without ever becoming a float.
	 *
	 * @param string $value    As PayPal wrote it.
	 * @param string $currency Currency.
	 * @return int
	 */
	public static function minor( string $value, string $currency ): int {
		$value = trim( $value );
		if ( in_array( strtoupper( $currency ), self::WHOLE, true ) ) {
			return (int) $value;
		}
		$sign  = str_starts_with( $value, '-' ) ? -1 : 1;
		$parts = explode( '.', ltrim( $value, '+-' ), 2 );
		$whole = (int) ( '' === $parts[0] ? '0' : $parts[0] );
		$cents = (int) substr( ( $parts[1] ?? '' ) . '00', 0, 2 );
		return $sign * ( $whole * 100 + $cents );
	}
}
