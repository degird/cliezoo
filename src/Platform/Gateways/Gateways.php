<?php
/**
 * Connecting a way of being paid, and what happens when one calls back.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Gateways;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Infrastructure\Crypto\Vault;
use Cliezoo\Platform\Invoices\Payments;
use Cliezoo\Platform\Notifications\Notifier;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * The part of a gateway that knows about this plugin.
 *
 * Credentials come in and never go out. They are encrypted with the vault
 * against the account's own id, so a row copied to another account is
 * useless, and they are handed to a driver at the moment of a call and
 * nowhere else. Nothing here returns them, logs them, or puts them in an
 * error message — a key that appears in a support screenshot has left the
 * building.
 *
 * A provider's callback is treated as a claim, not a fact. It is checked
 * against the signature by the driver that knows how, and then against this
 * site's own record of what was started. Only then does it move money, and
 * only once: providers retry, and a retry that took the payment twice would
 * be worse than one that took it never.
 */
final class Gateways {

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin it reads its services from.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * The registry of drivers.
	 *
	 * @return GatewayRegistry
	 */
	private function drivers(): GatewayRegistry {
		return $this->plugin->get( GatewayRegistry::class );
	}

	/**
	 * Where the vault holds one account's keys.
	 *
	 * The account's own id is part of it, so a ciphertext moved to another
	 * row will not open.
	 *
	 * @param int $id The account's row id.
	 * @return string
	 */
	public static function context( int $id ): string {
		return 'gateway:' . $id . ':credentials';
	}

	/**
	 * An account's credentials, in the clear, for one call.
	 *
	 * @param array<string, mixed> $account The account row.
	 * @return array<string, mixed>
	 */
	public function credentials( array $account ): array {
		$blob = $this->plugin->get( Vault::class )->decrypt(
			isset( $account['credentials'] ) ? (string) $account['credentials'] : null,
			self::context( (int) $account['id'] )
		);
		$read = null !== $blob ? json_decode( $blob, true ) : null;
		// Keys that are there and cannot be opened (the site moved and its
		// salts changed) leave an account that says "connected" and fails
		// every payment. It says what is wrong instead (G-0294).
		if ( null === $blob && '' !== (string) ( $account['credentials'] ?? '' ) && 'connected' === (string) ( $account['status'] ?? '' ) && ! empty( $account['id'] ) ) {
			$this->plugin->service( 'gateway_accounts' )->repository()->update( (int) $account['id'], array( 'status' => 'needs_attention' ) );
		}
		return is_array( $read ) ? $read : array();
	}

	/**
	 * Whether an account's saved keys can no longer be read.
	 *
	 * @param array<string, mixed> $account The account row.
	 * @return bool
	 */
	public function unreadable( array $account ): bool {
		$kept = (string) ( $account['credentials'] ?? '' );
		return '' !== $kept && null === $this->plugin->get( Vault::class )->decrypt( $kept, self::context( (int) $account['id'] ) );
	}

	/**
	 * What the setup page shows: every driver, and what is connected.
	 *
	 * @param Actor $actor Who is asking.
	 * @return array<string, mixed>
	 */
	public function describe( Actor $actor ): array {
		$accounts = array();
		foreach ( $this->plugin->service( 'gateway_accounts' )->repository()->where( array(), 'provider', 100 ) as $row ) {
			// The address the provider has to be given. It is not a secret
			// — the signature is what makes a call believable — but it is
			// the one thing a studio cannot work out for itself.
			$problem = '';
			if ( $this->unreadable( (array) $row ) ) {
				if ( 'connected' === (string) ( $row['status'] ?? '' ) ) {
					$this->plugin->service( 'gateway_accounts' )->repository()->update( (int) $row['id'], array( 'status' => 'needs_attention' ) );
					$row['status'] = 'needs_attention';
				}
				$problem = __( 'The saved keys can no longer be read, usually because the site moved and its security keys changed. Enter the keys again; adding CLIEZOO_ENCRYPTION_KEY to wp-config.php stops this happening after the next move.', 'cliezoo' );
			}
			$accounts[] = $this->plugin->service( 'gateway_accounts' )->present( $actor, $row )
				+ array(
					'webhook_url' => $this->webhook_url( (array) $row ),
					'problem'     => $problem,
				);
		}
		return array(
			'processors' => $this->drivers()->describe(),
			'accounts'   => $accounts,
		);
	}

	/**
	 * Connects a processor by its keys, and checks them before saying so.
	 *
	 * An account that says "connected" without anybody having asked the
	 * provider is a setup page that lies, and the studio finds out when a
	 * client cannot pay.
	 *
	 * @param Actor                $actor Who is connecting it.
	 * @param array<string, mixed> $in    provider, mode, label, credentials.
	 * @return array<string, mixed> The account.
	 * @throws ActionError When the processor is unknown or the keys are refused.
	 */
	public function connect( Actor $actor, array $in ): array {
		$provider = (string) ( $in['provider'] ?? '' );
		$driver   = $this->drivers()->get( $provider );
		if ( ! $driver ) {
			throw ActionError::validation( __( 'There is no such payment processor.', 'cliezoo' ) );
		}
		$service = $this->plugin->service( 'gateway_accounts' );
		if ( ! $this->plugin->policy()->can( $actor, Policy::CREATE, $this->plugin->entities()->get( 'gateway_accounts' ) ) ) {
			throw ActionError::forbidden();
		}

		$mode     = 'live' === (string) ( $in['mode'] ?? 'test' ) ? 'live' : 'test';
		$existing = $this->account_for( $provider );
		$row      = $existing ? $existing : $service->repository()->insert(
			array(
				'provider' => $provider,
				'label'    => (string) ( $in['label'] ?? $driver->label() ),
				'mode'     => $mode,
				'status'   => 'not_connected',
			),
			$actor->member_id ? $actor->member_id : null
		);

		$wanted = array();
		foreach ( array_keys( $driver->credentials() ) as $name ) {
			$given = (string) ( $in['credentials'][ $name ] ?? '' );
			if ( '' === $given ) {
				continue;
			}
			$wanted[ $name ] = $given;
		}
		// Typing one key of three is changing one key of three, not
		// throwing the other two away.
		$keys = array_merge( $this->credentials( (array) $row ), $wanted );
		// A change between test and live is a new set of keys. Kept, a test
		// webhook secret went on verifying test events on a live account,
		// and a late test checkout was booked as real money (G-0268).
		if ( $existing && (string) ( $existing['mode'] ?? '' ) !== $mode ) {
			$keys = $wanted;
		}
		// Keys that say which mode they are for must be for this one: a
		// test key under Live booked test payments as real (G-0446).
		foreach ( $keys as $key ) {
			$for = preg_match( '/^(?:sk|pk|rk|rzp|whsec)_(test|live)_/', (string) $key, $found ) ? $found[1] : '';
			if ( '' !== $for && $for !== $mode ) {
				throw ActionError::validation(
					'live' === $mode
						? __( 'Those are test keys. Use the live keys, or choose Test.', 'cliezoo' )
						: __( 'Those are live keys. Use the test keys, or choose Live.', 'cliezoo' )
				);
			}
		}

		$said = $driver->check( array( 'mode' => $mode ) + (array) $row, $keys );

		// Keys refused over keys that work are a typo, not a reason to stop
		// taking payments: the working ones stay, and the refusal is said.
		if ( empty( $said['ok'] ) && 'connected' === (string) ( $row['status'] ?? '' ) ) {
			throw ActionError::validation(
				sprintf(
					/* translators: %s: what the processor said. */
					__( '%s The keys already saved are still the ones in use.', 'cliezoo' ),
					'' !== (string) ( $said['message'] ?? '' ) ? (string) $said['message'] : __( 'Those keys were not accepted.', 'cliezoo' )
				)
			);
		}

		// What the provider says this time, or what it said last time. A
		// check that cannot read the account's name or its currency — a
		// provider whose endpoint moved, or one that never told us — must not
		// blank out what an earlier check found. Said as "empty means it did
		// not say" rather than with ??, because a driver returning '' is not
		// a driver returning nothing.
		$kept = static function ( string $field ) use ( $said, $row ): string {
			$now = trim( (string) ( $said[ $field ] ?? '' ) );
			return '' !== $now ? $now : (string) ( $row[ $field ] ?? '' );
		};

		$service->repository()->update(
			(int) $row['id'],
			array(
				'mode'         => $mode,
				'label'        => (string) ( $in['label'] ?? $row['label'] ),
				'credentials'  => $this->plugin->get( Vault::class )->encrypt(
					(string) wp_json_encode( $keys ),
					self::context( (int) $row['id'] )
				),
				'status'       => ! empty( $said['ok'] ) ? 'connected' : 'needs_attention',
				// Connected again after a disconnect is what a first connect
				// is: offered to clients. One the studio switched off while
				// it was connected stays as they left it.
				'is_active'    => ! empty( $said['ok'] ) && 'not_connected' === (string) ( $row['status'] ?? '' ) ? 1 : (int) ( $row['is_active'] ?? 1 ),
				'account_name' => $kept( 'account_name' ),
				'settles_in'   => strtoupper( $kept( 'settles_in' ) ),
				'connected_at' => ! empty( $said['ok'] ) ? gmdate( 'Y-m-d H:i:s' ) : ( $row['connected_at'] ?? null ),
				'checked_at'   => gmdate( 'Y-m-d H:i:s' ),
				'last_error'   => ! empty( $said['ok'] ) ? '' : (string) ( $said['message'] ?? '' ),
			)
		);
		do_action( 'cliezoo_audit', 'gateway_connected', array( 'provider' => $provider ) );

		if ( empty( $said['ok'] ) ) {
			throw ActionError::validation(
				'' !== (string) ( $said['message'] ?? '' )
					? (string) $said['message']
					: __( 'Those keys were not accepted.', 'cliezoo' )
			);
		}
		return $service->present( $actor, (array) $service->repository()->find( (int) $row['id'] ) );
	}

	/**
	 * Forgets an account's keys, and stops offering it.
	 *
	 * The row stays so the payments taken through it still say what took
	 * them; only the keys go.
	 *
	 * @param Actor  $actor Who is disconnecting it.
	 * @param string $uid   The account.
	 * @return array<string, mixed> The account.
	 */
	public function disconnect( Actor $actor, string $uid ): array {
		$service = $this->plugin->service( 'gateway_accounts' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );
		$service->repository()->update(
			(int) $row['id'],
			array(
				'credentials'  => '',
				'status'       => 'not_connected',
				'is_active'    => 0,
				'connected_at' => null,
				'last_error'   => '',
			)
		);
		do_action( 'cliezoo_audit', 'gateway_disconnected', array( 'provider' => (string) $row['provider'] ) );
		return $service->present( $actor, (array) $service->repository()->find( (int) $row['id'] ) );
	}

	/**
	 * Asks the provider again whether the keys still work.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   The account.
	 * @return array<string, mixed> What it said.
	 */
	public function recheck( Actor $actor, string $uid ): array {
		$service = $this->plugin->service( 'gateway_accounts' );
		$row     = $service->load( $actor, $uid, Policy::UPDATE );
		$driver  = $this->drivers()->get( (string) $row['provider'] );
		if ( ! $driver ) {
			return array(
				'ok'      => false,
				'message' => __( 'That payment processor is no longer installed.', 'cliezoo' ),
			);
		}
		$said = $driver->check( $row, $this->credentials( $row ) );
		$service->repository()->update(
			(int) $row['id'],
			array(
				'status'     => ! empty( $said['ok'] ) ? 'connected' : 'needs_attention',
				'checked_at' => gmdate( 'Y-m-d H:i:s' ),
				'last_error' => ! empty( $said['ok'] ) ? '' : (string) ( $said['message'] ?? '' ),
			)
		);
		return array(
			'ok'      => ! empty( $said['ok'] ),
			'message' => (string) ( $said['message'] ?? '' ),
		);
	}

	/**
	 * Every connected, active processor a client could pay through, by
	 * provider: what an invoice may offer.
	 *
	 * @return list<array{provider: string, label: string, is_test: bool}>
	 */
	public function payment_ways(): array {
		$ways = array();
		foreach ( $this->plugin->service( 'gateway_accounts' )->repository()->where( array( 'is_active' => 1 ), 'provider', 50 ) as $account ) {
			$driver = $this->drivers()->get( (string) $account['provider'] );
			if ( ! $driver || ! $driver->charges() || 'connected' !== (string) $account['status'] ) {
				continue;
			}
			$ways[] = array(
				'provider' => (string) $account['provider'],
				'label'    => '' !== (string) $account['label'] ? (string) $account['label'] : $driver->label(),
				'is_test'  => 'live' !== (string) $account['mode'],
			);
		}
		// And the manual ones, each of which an invoice can offer or not
		// (D-0106): named "manual:" and the method's uid.
		foreach ( $this->plugin->service( 'manual_payment_methods' )->repository()->where( array( 'is_active' => 1 ), 'position', 100 ) as $method ) {
			$ways[] = array(
				'provider' => 'manual:' . (string) $method['uid'],
				'label'    => (string) $method['name'],
				'is_test'  => false,
				'manual'   => true,
			);
		}
		return $ways;
	}

	/**
	 * The one account for a provider, or null.
	 *
	 * @param string $provider Provider id.
	 * @return array<string, mixed>|null
	 */
	public function account_for( string $provider ): ?array {
		$rows = $this->plugin->service( 'gateway_accounts' )->repository()->where(
			array( 'provider' => $provider ),
			'id',
			1
		);
		return $rows ? (array) $rows[0] : null;
	}

	/**
	 * Where a provider should call back for one account.
	 *
	 * @param array<string, mixed> $account The account row.
	 * @return string
	 */
	public function webhook_url( array $account ): string {
		return rest_url( 'cliezoo/v1/public/gateways/' . (string) $account['uid'] . '/webhook' );
	}

	/**
	 * Starts a payment against an invoice, and says where to send the client.
	 *
	 * The reference is made here and nowhere else. It is what the provider
	 * carries back on its callback, and it is the only thing that ties a
	 * payment to an invoice — so it is random rather than the invoice
	 * number, which anybody who has seen one invoice could guess.
	 *
	 * @param array<string, mixed> $invoice The invoice row.
	 * @param array<string, mixed> $account The account row.
	 * @param string               $landing Where the client lands afterwards.
	 * @param string               $cancel  Where they land if they change their mind.
	 * @param int                  $amount  How much, or 0 for everything owed.
	 * @return array<string, mixed> Where to go, and the attempt.
	 * @throws ActionError When the processor is gone, or is not connected.
	 */
	public function start( array $invoice, array $account, string $landing, string $cancel, int $amount = 0 ): array {
		$driver = $this->drivers()->get( (string) $account['provider'] );
		if ( ! $driver ) {
			throw ActionError::validation( __( 'That payment processor is no longer installed.', 'cliezoo' ) );
		}
		if ( 'connected' !== (string) $account['status'] && $driver->charges() ) {
			throw ActionError::validation( __( 'That way of paying is not set up.', 'cliezoo' ) );
		}

		$due = (int) ( $invoice['due_total'] ?? 0 );
		$put = $amount > 0 ? min( $amount, $due ) : $due;
		if ( $put <= 0 ) {
			throw ActionError::validation( __( 'Nothing is owing on this invoice.', 'cliezoo' ) );
		}

		// A processor whose reference field is short (Authorize.net's is 20)
		// says how long it may be; a shorter one is still unguessable.
		$length    = method_exists( $driver, 'reference_length' ) ? max( 16, min( 35, (int) $driver->reference_length() ) ) : 35;
		$reference = substr( 'cz_' . bin2hex( random_bytes( 16 ) ), 0, $length );
		$attempt   = $this->plugin->service( 'payment_attempts' )->repository()->insert(
			array(
				'invoice_id' => (int) $invoice['id'],
				'account_id' => (int) $account['id'],
				'provider'   => (string) $account['provider'],
				'reference'  => $reference,
				'currency'   => (string) ( $invoice['currency'] ?? '' ),
				'amount'     => $put,
				'status'     => 'started',
				'is_test'    => 'live' === (string) $account['mode'] ? 0 : 1,
			)
		);

		$said = $driver->start(
			$account,
			$this->credentials( $account ),
			array(
				'amount'               => $put,
				'currency'             => (string) ( $invoice['currency'] ?? '' ),
				'reference'            => $reference,
				'description'          => (string) ( $invoice['number'] ?? '' ),
				'return_url'           => $landing,
				'cancel_url'           => $cancel,
				// For a processor told per payment where to send its note,
				// rather than once in its own settings.
				'notify_url'           => $this->webhook_url( $account ),
				// Who is paying, for the processors that ask (Paystack wants
				// an email; SSLCommerz a name, a phone and an address).
				'customer'             => $this->customer_of( $invoice ),
				// What the card statement says after the studio's name.
				'statement_descriptor' => (string) $this->plugin->settings()->get( 'payments', 'statement_descriptor', '' ),
			)
		);

		// The processor's own id for what it started (PayPal's order), for
		// a processor that is asked about it when the client comes back.
		if ( '' !== (string) ( $said['their_ref'] ?? '' ) && 'failed' !== (string) ( $said['status'] ?? '' ) ) {
			$this->plugin->service( 'payment_attempts' )->repository()->update( (int) $attempt['id'], array( 'their_ref' => mb_substr( (string) $said['their_ref'], 0, 190 ) ) );
		}

		if ( 'failed' === (string) ( $said['status'] ?? '' ) ) {
			$this->plugin->service( 'payment_attempts' )->repository()->update(
				(int) $attempt['id'],
				array(
					'status'  => 'failed',
					'message' => mb_substr( (string) ( $said['message'] ?? '' ), 0, 255 ),
				)
			);
			throw ActionError::validation(
				'' !== (string) ( $said['message'] ?? '' )
					? (string) $said['message']
					: __( 'That payment could not be started.', 'cliezoo' )
			);
		}

		return array(
			'reference' => $reference,
			'redirect'  => (string) ( $said['redirect'] ?? '' ),
			'status'    => (string) ( $said['status'] ?? 'started' ),
			'amount'    => $put,
		);
	}

	/**
	 * Who an invoice is paid by, as a processor might ask: the contact's or
	 * the client's name and email, the client's phone, and the billing
	 * profile's address when there is one.
	 *
	 * @param array<string, mixed> $invoice The invoice.
	 * @return array{name: string, email: string, phone: string, street: string, city: string, postal_code: string, country: string}
	 */
	private function customer_of( array $invoice ): array {
		$client  = (int) ( $invoice['client_id'] ?? 0 ) > 0 ? $this->plugin->service( 'clients' )->repository()->find( (int) $invoice['client_id'] ) : null;
		$contact = (int) ( $invoice['contact_id'] ?? 0 ) > 0 ? $this->plugin->service( 'contacts' )->repository()->find( (int) $invoice['contact_id'] ) : null;
		$profile = null;
		if ( (int) ( $invoice['billing_profile_id'] ?? 0 ) > 0 && $this->plugin->entities()->has( 'billing_profiles' ) ) {
			$profile = $this->plugin->service( 'billing_profiles' )->repository()->find( (int) $invoice['billing_profile_id'] );
		}
		$pick = static function ( string $key, ...$rows ): string {
			foreach ( $rows as $row ) {
				if ( is_array( $row ) && '' !== trim( (string) ( $row[ $key ] ?? '' ) ) ) {
					return trim( (string) $row[ $key ] );
				}
			}
			return '';
		};
		return array(
			'name'        => $pick( 'name', $contact, $client ),
			'email'       => $pick( 'email', $contact, $client ),
			'phone'       => $pick( 'phone', $contact, $client ),
			'street'      => $pick( 'street', $profile ),
			'city'        => $pick( 'city', $profile ),
			'postal_code' => $pick( 'postal_code', $profile ),
			'country'     => strtoupper( $pick( 'country', $profile ) ),
		);
	}

	/**
	 * Acts on a provider's callback.
	 *
	 * Three things have to be true before any money moves: the driver
	 * recognised the signature, this site started a payment with that
	 * reference, and this exact event has not been handled already.
	 *
	 * @param string                $uid     The account.
	 * @param string                $body    The raw request body.
	 * @param array<string, string> $headers The request headers, lower-cased.
	 * @return array<string, mixed> What was done.
	 * @throws \Throwable When handling the event failed; the event is un-banked first so the provider's retry can work.
	 */
	public function handle_webhook( string $uid, string $body, array $headers ): array {
		$row = $this->plugin->service( 'gateway_accounts' )->repository()->find_by_uid( $uid );
		if ( ! $row ) {
			return array( 'handled' => false );
		}
		$driver = $this->drivers()->get( (string) $row['provider'] );
		if ( ! $driver ) {
			return array( 'handled' => false );
		}

		$said = $driver->webhook( (array) $row, $this->credentials( (array) $row ), $body, $headers );
		if ( empty( $said['verified'] ) ) {
			// Not from the provider, or not provably from it, which for
			// this purpose is the same thing.
			return array( 'handled' => false );
		}
		$done = $this->act_on( $row, $said );
		// A processor that wants a receipt in its own words (2Checkout's
		// signed <sig>) gets it, whatever was done.
		if ( '' !== (string) ( $said['reply'] ?? '' ) ) {
			$done['reply']      = (string) $said['reply'];
			$done['reply_type'] = (string) ( $said['reply_type'] ?? 'text/plain' );
		}
		return $done;
	}

	/**
	 * The client is back on the pay page after paying: the payment they
	 * started last for this invoice, when its processor can be asked
	 * (PayPal), is looked at with the processor by the id this site kept,
	 * and what it says is done exactly as its webhook would be. The webhook
	 * stays the backstop; whichever comes second is a repeat.
	 *
	 * Only the last one, and only while something is owed: a client who
	 * approved twice (an earlier try that seemed to go nowhere) would
	 * otherwise be charged twice. An earlier approval left uncaptured takes
	 * no money, and PayPal lets it lapse.
	 *
	 * @param array<string, mixed> $invoice The invoice.
	 * @return bool Whether anything was settled.
	 */
	public function returned( array $invoice ): bool {
		if ( (int) ( $invoice['due_total'] ?? 0 ) <= 0 ) {
			return false;
		}
		$latest  = $this->plugin->service( 'payment_attempts' )->repository()->where(
			array( 'invoice_id' => (int) ( $invoice['id'] ?? 0 ) ),
			'-id',
			1
		);
		$attempt = $latest[0] ?? null;
		if ( ! $attempt || 'started' !== (string) $attempt['status'] || '' === (string) ( $attempt['their_ref'] ?? '' ) ) {
			return false;
		}
		// The page asks every few seconds while it waits; the processor is
		// asked at most once in each few.
		$asked = 'cliezoo_gw_back_' . (int) $attempt['id'];
		if ( get_transient( $asked ) ) {
			return false;
		}
		set_transient( $asked, 1, 5 );
		$account = $this->plugin->service( 'gateway_accounts' )->repository()->find( (int) $attempt['account_id'] );
		$driver  = $account ? $this->drivers()->get( (string) $account['provider'] ) : null;
		if ( ! $account || ! $driver instanceof ConfirmsOnReturn ) {
			return false;
		}
		try {
			$said = $driver->on_return( (array) $account, $this->credentials( (array) $account ), $attempt );
			if ( empty( $said['verified'] ) ) {
				return false;
			}
			$done = $this->act_on( (array) $account, $said );
			return ! empty( $done['payment'] ) || ! empty( $done['test'] );
		} catch ( \Throwable $error ) {
			// The processor could not be asked now: the page asks again, and
			// the webhook is still coming.
			unset( $error );
			return false;
		}
	}

	/**
	 * What a verified callback does.
	 *
	 * @param array<string, mixed> $row  The account.
	 * @param array<string, mixed> $said What the driver read.
	 * @return array<string, mixed>
	 * @throws \Throwable When handling the event failed; the event is un-banked first so the provider's retry can work.
	 */
	private function act_on( array $row, array $said ): array {
		$event = (string) ( $said['event'] ?? '' );
		// Looking and banking happen one delivery at a time per event: the
		// index under them is not unique, so two copies arriving together
		// both passed the look and both ran, and a chargeback was told
		// twice (G-0264).
		global $wpdb;
		$lock = 'cliezoo_gw_' . md5( (int) $row['id'] . '|' . $event );
		if ( '' !== $event ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A named lock, not data.
		}
		try {
			if ( '' !== $event && $this->seen( (int) $row['id'], $event ) ) {
				return array(
					'handled' => true,
					'repeat'  => true,
				);
			}
			$banked = $this->plugin->service( 'gateway_events' )->repository()->insert(
				array(
					'account_id' => (int) $row['id'],
					'event_id'   => $event,
					'kind'       => (string) ( $said['kind'] ?? '' ),
					'reference'  => (string) ( $said['reference'] ?? '' ),
				)
			);
		} finally {
			if ( '' !== $event ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A named lock, not data.
			}
		}

		// The event is banked first, so two deliveries arriving together
		// cannot both move money. But if handling it then fails, the
		// provider's retry would find the event already seen and do nothing
		// for ever — a payment taken and never recorded, with no second
		// chance. So a failure un-banks it and the retry is allowed to work.
		try {
			$attempt = $this->attempt_for( (string) ( $said['reference'] ?? '' ), (int) $row['id'] );
			// A chargeback names the charge in the processor's words, not ours:
			// a Stripe dispute carries no client_reference_id, a PayPal case no
			// custom_id. Found by the id they gave the payment instead.
			if ( ! $attempt && ! empty( $said['disputed'] ) ) {
				$attempt = $this->attempt_by_their_ref( (string) ( $said['their_ref'] ?? '' ), (int) $row['id'] );
			}
			if ( ! $attempt ) {
				// A payment this site never started. Recorded as an event so
				// it is not invisible, but nothing is done with it.
				return array(
					'handled' => true,
					'known'   => false,
				);
			}

			if ( ! empty( $said['disputed'] ) ) {
				return $this->disputed( $attempt, $said );
			}
			if ( ! empty( $said['paid'] ) ) {
				return $this->paid( (array) $row, $attempt, $said );
			}
			if ( ! empty( $said['failed'] ) ) {
				return $this->failed( $attempt, $said );
			}
			return array( 'handled' => true );
		} catch ( \Throwable $failure ) {
			$this->plugin->service( 'gateway_events' )->repository()->delete( (int) $banked['id'] );
			throw $failure;
		}
	}

	/**
	 * A client has charged a payment back.
	 *
	 * The money is gone from the studio's account whatever anybody thinks
	 * about it, and arguing with the processor happens on the processor's
	 * own screens rather than here. What this side has to do is stop
	 * pretending the invoice is paid, stop chasing it — a reminder sent
	 * during a chargeback is the most expensive email in this product — and
	 * tell somebody, because a dispute nobody noticed becomes a dispute
	 * nobody answered, which the processor decides in the client's favour.
	 *
	 * @param array<string, mixed> $attempt The attempt row.
	 * @param array<string, mixed> $said    What the driver read.
	 * @return array<string, mixed>
	 */
	private function disputed( array $attempt, array $said ): array {
		$invoice = $this->plugin->service( 'invoices' )->repository()->find( (int) $attempt['invoice_id'] );
		if ( ! $invoice ) {
			return array( 'handled' => true );
		}

		$this->plugin->service( 'payment_attempts' )->repository()->update(
			(int) $attempt['id'],
			array(
				'status'  => 'failed',
				'message' => mb_substr(
					(string) ( $said['message'] ?? __( 'The client charged this back.', 'cliezoo' ) ),
					0,
					255
				),
			)
		);

		// Disputed rather than void or written off: nothing has been
		// decided yet, and the money may well come back.
		$this->plugin->service( 'invoices' )->repository()->update(
			(int) $invoice['id'],
			array(
				'status'        => 'disputed',
				'voided_at'     => gmdate( 'Y-m-d H:i:s' ),
				'cancel_reason' => mb_substr(
					(string) ( $said['message'] ?? __( 'Charged back by the client.', 'cliezoo' ) ),
					0,
					190
				),
			)
		);

		$this->tell(
			'payment.disputed',
			$invoice,
			__( 'A payment was charged back.', 'cliezoo' )
		);

		return array(
			'handled'  => true,
			'disputed' => true,
		);
	}

	/**
	 * Agrees with a client who said they had paid.
	 *
	 * A client can only ever report a payment; the studio is the one that
	 * can look at its own bank. This is that second half — the one click
	 * that turns a claim into money, with the amount still the studio's to
	 * change, because what arrived is not always what was asked for.
	 *
	 * @param Actor                $actor Who is confirming it.
	 * @param string               $uid   The attempt.
	 * @param array<string, mixed> $in    amount, method, reference, paid_on.
	 * @return array<string, mixed> The payment.
	 * @throws ActionError When there is nothing to confirm.
	 */
	public function confirm( Actor $actor, string $uid, array $in = array() ): array {
		$attempts = $this->plugin->service( 'payment_attempts' );
		$attempt  = $attempts->load( $actor, $uid, Policy::UPDATE );
		if ( 'reported' !== (string) $attempt['status'] ) {
			throw ActionError::validation(
				__( 'There is nothing waiting to be confirmed here.', 'cliezoo' )
			);
		}
		$invoice = $this->plugin->service( 'invoices' )->repository()->find( (int) $attempt['invoice_id'] );
		if ( ! $invoice ) {
			throw ActionError::not_found();
		}

		$amount  = (int) ( $in['amount'] ?? 0 );
		$amount  = $amount > 0 ? $amount : (int) $attempt['amount'];
		$payment = $this->plugin->get( Payments::class )->record(
			$actor,
			array(
				'amount'          => $amount,
				'currency'        => (string) $attempt['currency'],
				'method'          => (string) ( $in['method'] ?? 'bank_transfer' ),
				'reference'       => (string) ( $in['reference'] ?? $attempt['reference'] ),
				'paid_on'         => (string) ( $in['paid_on'] ?? '' ),
				// What the client said they used, and their proof, stay with
				// the money they prove.
				'notes'           => '' !== (string) ( $attempt['message'] ?? '' )
					/* translators: %s: the way of paying the client named, e.g. Bank transfer or bKash. */
					? sprintf( __( 'The client reported paying by %s.', 'cliezoo' ), (string) $attempt['message'] )
					: '',
				'receipt_file_id' => (int) ( $attempt['receipt_file_id'] ?? 0 ),
				'allocations'     => array(
					array(
						'invoice' => (string) $invoice['uid'],
						'amount'  => min( $amount, (int) ( $invoice['due_total'] ?? 0 ) ),
					),
				),
			)
		);
		$attempts->repository()->update( (int) $attempt['id'], array( 'status' => 'paid' ) );
		return $payment;
	}

	/**
	 * Says a client's "I have paid" has not arrived.
	 *
	 * The claim stops waiting on the invoice and the client's page offers
	 * the ways to pay again. Nothing about the money moves: there was none.
	 *
	 * @param Actor  $actor Who looked at the bank.
	 * @param string $uid   The attempt.
	 * @return array<string, mixed>
	 * @throws ActionError When there is nothing waiting.
	 */
	public function decline( Actor $actor, string $uid ): array {
		$attempts = $this->plugin->service( 'payment_attempts' );
		$attempt  = $attempts->load( $actor, $uid, Policy::UPDATE );
		if ( 'reported' !== (string) $attempt['status'] ) {
			throw ActionError::validation(
				__( 'There is nothing waiting to be confirmed here.', 'cliezoo' )
			);
		}
		$attempts->repository()->update(
			(int) $attempt['id'],
			array(
				'status'  => 'failed',
				'message' => __( 'Not received: the studio has not seen this payment arrive.', 'cliezoo' ),
			)
		);
		return array( 'declined' => true );
	}

	/**
	 * Whether this provider has already told us about this event.
	 *
	 * @param int    $account The account's row id.
	 * @param string $event   The provider's id for the event.
	 * @return bool
	 */
	private function seen( int $account, string $event ): bool {
		return (bool) $this->plugin->service( 'gateway_events' )->repository()->where(
			array(
				'account_id' => $account,
				'event_id'   => $event,
			),
			'id',
			1
		);
	}

	/**
	 * Sends a payment back, through the processor where it can be.
	 *
	 * Two different things wear the word "refund", and conflating them is
	 * how books stop matching banks:
	 *
	 * A **card payment** can be reversed down the wire it arrived on. The
	 * processor holds the card, knows the charge and will send it back, so
	 * this asks it to and records what it said.
	 *
	 * A **bank transfer** cannot. Refunding one means making another
	 * transfer by hand, and the only honest thing this plugin can do is
	 * write down that a studio did — so it does that, and says so, rather
	 * than pretending an API call happened.
	 *
	 * Either way the allocations come off, so the invoices the payment
	 * settled are owed again. That is the part a studio would otherwise
	 * have to remember, and forgetting it is how a refunded invoice reads
	 * as paid for ever.
	 *
	 * @param Actor  $actor  Who is refunding it.
	 * @param string $uid    The payment.
	 * @param int    $amount How much, or 0 for all of it.
	 * @param string $why    What to write down.
	 * @return array<string, mixed> What went back, and how.
	 * @throws ActionError When there is nothing left to send back, or the processor refused.
	 */
	public function refund( Actor $actor, string $uid, int $amount = 0, string $why = '' ): array {
		if ( ! $actor->allows( 'finance_credit_notes' ) && ! $actor->is_admin() ) {
			throw ActionError::forbidden();
		}
		// Nor does it send real money back (G-0293).
		if ( $this->plugin->get( \Cliezoo\Infrastructure\Jobs\SafeMode::class )->active() ) {
			throw ActionError::conflict( __( 'Refunds are paused on this copy of the site.', 'cliezoo' ) );
		}

		$payments = $this->plugin->service( 'payments' );
		$payment  = $payments->load( $actor, $uid, Policy::UPDATE );

		$paid = (int) ( $payment['amount'] ?? 0 );
		$back = (int) ( $payment['refunded'] ?? 0 );
		$left = max( 0, $paid - $back );
		if ( $left <= 0 ) {
			throw ActionError::conflict( __( 'This payment has already been sent back.', 'cliezoo' ) );
		}
		$amount = $amount > 0 ? min( $amount, $left ) : $left;

		$through = 'by_hand';
		$their   = '';
		if ( 'gateway' === (string) ( $payment['method'] ?? '' ) ) {
			$attempt = $this->attempt_by_reference( (string) ( $payment['reference'] ?? '' ) );
			$account = $attempt ? $this->plugin->service( 'gateway_accounts' )->repository()->find( (int) $attempt['account_id'] ) : null;
			$driver  = $account ? $this->drivers()->get( (string) $account['provider'] ) : null;

			if ( $driver instanceof RefundsPayments && $account ) {
				$said = $driver->refund(
					(array) $account,
					$this->credentials( (array) $account ),
					array(
						'their_ref' => (string) ( $attempt['their_ref'] ?? '' ),
						'amount'    => $amount,
						'currency'  => (string) ( $payment['currency'] ?? '' ),
						'reason'    => $why,
					)
				);
				if ( empty( $said['ok'] ) ) {
					throw ActionError::validation(
						'' !== (string) ( $said['message'] ?? '' )
							? (string) $said['message']
							: __( 'The processor would not send that payment back.', 'cliezoo' )
					);
				}
				$through = (string) $account['provider'];
				$their   = (string) ( $said['reference'] ?? '' );
				// What it says went back, never more than was asked for.
				$amount = (int) ( $said['amount'] ?? 0 ) > 0
					? min( (int) $said['amount'], $left )
					: $amount;
			}
		}

		$payments->repository()->update(
			(int) $payment['id'],
			array(
				'refunded'    => $back + $amount,
				'refunded_at' => gmdate( 'Y-m-d H:i:s' ),
				'notes'       => trim(
					(string) ( $payment['notes'] ?? '' ) . "\n" . sprintf(
						/* translators: 1: how it went back, 2: the processor's own reference or ''. */
						__( 'Refunded through %1$s. %2$s', 'cliezoo' ),
						$through,
						'' !== $their ? $their : ''
					) . ( '' !== $why ? ' ' . $why : '' )
				),
			)
		);

		// The invoices this payment settled are owed again, for exactly
		// what went back. Taken off the newest allocation first, because
		// the newest is the one a refund is usually undoing.
		// What was paid too much went back first: it was never on an
		// invoice, so refunding it leaves the invoices as paid as they were.
		$owed = $this->unallocate( (int) $payment['id'], $this->from_credit( (int) $payment['id'], $amount ) );

		return array(
			'refunded'  => $amount,
			'currency'  => (string) ( $payment['currency'] ?? '' ),
			'through'   => $through,
			'their_ref' => $their,
			'owing'     => $owed,
		);
	}

	/**
	 * Uses up the credit a payment left by paying too much, as far as an
	 * amount going back reaches.
	 *
	 * @param int $payment The payment's row id.
	 * @param int $amount  How much is going back.
	 * @return int What is left to take off its invoices.
	 */
	private function from_credit( int $payment, int $amount ): int {
		$notes = $this->plugin->service( 'credit_notes' )->repository();
		foreach ( $notes->where( array( 'payment_id' => $payment ), '-id', 20 ) as $note ) {
			// Open, or partly put against a later invoice: what is left of
			// either is still this payment's money.
			if ( ! in_array( (string) ( $note['status'] ?? '' ), array( 'open', 'part_used' ), true ) ) {
				continue;
			}
			$has  = (int) ( $note['remaining'] ?? 0 );
			$take = min( $has, $amount );
			if ( $take <= 0 ) {
				continue;
			}
			$notes->update(
				(int) $note['id'],
				$take >= $has
					? array(
						'remaining'   => 0,
						'status'      => 'refunded',
						'refunded_at' => gmdate( 'Y-m-d H:i:s' ),
					)
					: array( 'remaining' => $has - $take )
			);
			$amount -= $take;
		}
		return $amount;
	}

	/**
	 * Takes an amount back off a payment's allocations.
	 *
	 * @param int $payment The payment's row id.
	 * @param int $amount  How much to take off.
	 * @return array<int, string> The invoice numbers that are owed again.
	 */
	private function unallocate( int $payment, int $amount ): array {
		$service = $this->plugin->service( 'payment_allocations' );
		$rows    = $service->repository()->where( array( 'payment_id' => $payment ), '-id', 100 );
		$owed    = array();
		$left    = $amount;
		foreach ( $rows as $row ) {
			if ( $left <= 0 ) {
				break;
			}
			$mine = (int) $row['amount'];
			$take = min( $mine, $left );
			if ( $take >= $mine ) {
				$service->repository()->delete( (int) $row['id'] );
			} else {
				$service->repository()->update( (int) $row['id'], array( 'amount' => $mine - $take ) );
			}
			$left   -= $take;
			$invoice = $this->plugin->service( 'invoices' )->repository()->find( (int) $row['invoice_id'] );
			if ( $invoice ) {
				$this->plugin->get( Payments::class )->settle( (int) $invoice['id'] );
				$owed[] = (string) ( $invoice['number'] ?? '' );
			}
		}
		return array_values( array_unique( array_filter( $owed ) ) );
	}

	/**
	 * The attempt a payment's reference belongs to.
	 *
	 * @param string $reference Our own reference.
	 * @return array<string, mixed>|null
	 */
	private function attempt_by_reference( string $reference ): ?array {
		if ( '' === $reference ) {
			return null;
		}
		$rows = $this->plugin->service( 'payment_attempts' )->repository()->where(
			array( 'reference' => $reference ),
			'id',
			1
		);
		return $rows ? (array) $rows[0] : null;
	}

	/**
	 * The attempt a reference belongs to, on this account.
	 *
	 * The account matters. A studio can connect a second processor, and
	 * whoever set that one up holds its webhook secret — so a callback
	 * signed for their own account, carrying somebody else's reference,
	 * would otherwise settle an invoice they were never charged for.
	 *
	 * @param string $reference The reference that went out with the charge.
	 * @param int    $account   The account whose webhook this arrived on.
	 * @return array<string, mixed>|null
	 */
	private function attempt_for( string $reference, int $account ): ?array {
		if ( '' === $reference ) {
			return null;
		}
		$rows = $this->plugin->service( 'payment_attempts' )->repository()->where(
			array(
				'reference'  => $reference,
				'account_id' => $account,
			),
			'id',
			1
		);
		return $rows ? (array) $rows[0] : null;
	}

	/**
	 * The attempt the processor knows by an id of its own, on this account.
	 *
	 * @param string $their   The processor's id for the payment.
	 * @param int    $account The account whose webhook this arrived on.
	 * @return array<string, mixed>|null
	 */
	private function attempt_by_their_ref( string $their, int $account ): ?array {
		if ( '' === $their ) {
			return null;
		}
		$rows = $this->plugin->service( 'payment_attempts' )->repository()->where(
			array(
				'their_ref'  => $their,
				'account_id' => $account,
			),
			'id',
			1
		);
		return $rows ? (array) $rows[0] : null;
	}

	/**
	 * A payment that went through.
	 *
	 * @param array<string, mixed> $account The account row.
	 * @param array<string, mixed> $attempt The attempt row.
	 * @param array<string, mixed> $said    What the driver read.
	 * @return array<string, mixed>
	 * @throws ActionError When the callback came back in a different currency from the one charged.
	 * @throws \Throwable When recording it failed; the attempt is let go first, so a retry can work.
	 */
	private function paid( array $account, array $attempt, array $said ): array {
		$attempts = $this->plugin->service( 'payment_attempts' );
		$invoice  = $this->plugin->service( 'invoices' )->repository()->find( (int) $attempt['invoice_id'] );
		if ( ! $invoice ) {
			return array( 'handled' => true );
		}
		// The processor's own id for the charge, kept: a refund goes back
		// down the wire it came up, and the wire is named by them.
		if ( '' !== (string) ( $said['their_ref'] ?? '' ) ) {
			$attempts->repository()->update( (int) $attempt['id'], array( 'their_ref' => mb_substr( (string) $said['their_ref'], 0, 190 ) ) );
			$attempt['their_ref'] = (string) $said['their_ref'];
		}

		// One payment, however many events tell of it: a processor sends
		// "created", then "updated", then "settled", each a new event. The
		// attempt is claimed as paid once; every later word is a repeat.
		global $wpdb;
		$table   = $attempts->entity()->table();
		$claimed = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the entity registry.
			$wpdb->prepare( "UPDATE {$table} SET status = 'paid', updated_at = %s WHERE id = %d AND status <> 'paid'", gmdate( 'Y-m-d H:i:s' ), (int) $attempt['id'] )
		);
		if ( 1 !== $claimed ) {
			return array(
				'handled' => true,
				'repeat'  => true,
			);
		}

		// A test connection's payment is recorded like any other, so a
		// studio trying its setup sees what its client will see: the invoice
		// paid, the receipt, the notice. It says it was a test on the
		// payment, its note and its notice, and can be deleted like any
		// payment (which opens the invoice again).
		$test = 'live' !== (string) ( $account['mode'] ?? 'test' );
		if ( $test ) {
			$attempts->repository()->update(
				(int) $attempt['id'],
				array(
					'message' => __( 'Test mode: the processor took a test payment; it is recorded as a test payment.', 'cliezoo' ),
				)
			);
		}
		$note = $test
			? __( 'Test payment through a test connection: no real money moved.', 'cliezoo' )
			: '';

		// What the callback says arrived, but never more than was asked
		// for. The attempt is this site's own record of what it charged;
		// the callback is somebody else's account of it.
		$asked  = (int) ( $attempt['amount'] ?? 0 );
		$amount = (int) ( $said['amount'] ?? 0 );
		$amount = $amount > 0 ? min( $amount, $asked ) : $asked;

		// And in the money it was charged in. A sum that is right about the
		// number and wrong about what it is settles nothing.
		$currency = strtoupper( (string) ( $said['currency'] ?? '' ) );
		$started  = strtoupper( (string) ( $attempt['currency'] ?? '' ) );
		// Not recorded after all: the claim is let go, so a retry can.
		$release = static function () use ( $attempts, $attempt ): void {
			$attempts->repository()->update( (int) $attempt['id'], array( 'status' => (string) ( $attempt['status'] ?? 'started' ) ) );
		};
		if ( '' !== $currency && $currency !== $started ) {
			$release();
			throw ActionError::validation(
				__( 'That payment came back in a different currency from the one it was started in.', 'cliezoo' )
			);
		}

		// The invoice was cancelled while the client was at the processor:
		// the money still came, so it is kept as the client's credit rather
		// than refused on every retry and never booked (G-0266).
		$owes   = ! in_array( (string) ( $invoice['status'] ?? '' ), array( 'draft', 'void', 'uncollectible', 'refunded' ), true );
		$client = $owes ? null : $this->plugin->service( 'clients' )->repository()->find( (int) ( $invoice['client_id'] ?? 0 ) );
		if ( ! $owes && $client ) {
			try {
				$payment = $this->plugin->get( Payments::class )->record(
					Actor::system(),
					array(
						'amount'      => $amount,
						'currency'    => $started,
						'client'      => (string) $client['uid'],
						'method'      => 'gateway',
						'provider'    => (string) ( $attempt['provider'] ?? '' ),
						'is_test'     => $test,
						'reference'   => (string) ( $said['reference'] ?? '' ),
						'their_ref'   => (string) ( $attempt['their_ref'] ?? '' ),
						'gateway_fee' => (int) ( $said['fee'] ?? 0 ),
						'notes'       => trim(
							sprintf(
								/* translators: %s: the invoice's number. */
								__( 'Paid at the processor after invoice %s was cancelled, so kept as credit.', 'cliezoo' ),
								(string) ( $invoice['number'] ?? '' )
							) . ' ' . $note
						),
					)
				);
			} catch ( \Throwable $failure ) {
				$release();
				throw $failure;
			}
			$this->tell( 'payment.received', $invoice, __( 'A payment arrived for a cancelled invoice and was kept as credit.', 'cliezoo' ) );
			return array(
				'handled' => true,
				'payment' => $payment['payment'] ?? null,
				'credit'  => true,
			);
		}

		try {
			$payment = $this->plugin->get( Payments::class )->record(
				Actor::system(),
				array(
					'amount'      => $amount,
					'currency'    => $started,
					'method'      => 'gateway',
					// Which one, so the payments list can be narrowed to it.
					'provider'    => (string) ( $attempt['provider'] ?? '' ),
					'is_test'     => $test,
					'reference'   => (string) ( $said['reference'] ?? '' ),
					'their_ref'   => (string) ( $attempt['their_ref'] ?? '' ),
					'gateway_fee' => (int) ( $said['fee'] ?? 0 ),
					'notes'       => $note,
					// With the amount said out loud. Left off, an allocation
					// takes the whole of what is owed — which for a part
					// payment is more than arrived, so the whole record is
					// refused and the money is taken but never booked.
					'allocations' => array(
						array(
							'invoice' => (string) $invoice['uid'],
							'amount'  => min( $amount, (int) ( $invoice['due_total'] ?? 0 ) ),
						),
					),
				)
			);
		} catch ( \Throwable $failure ) {
			$release();
			throw $failure;
		}
		// The receipt went out with the payment itself (Payments::record).
		$this->tell( 'payment.received', $invoice, $test ? __( 'A test payment arrived.', 'cliezoo' ) : __( 'A payment arrived.', 'cliezoo' ) );

		return array(
			'handled' => true,
			'payment' => $payment['payment'] ?? null,
			'test'    => $test,
		);
	}

	/**
	 * A payment that did not.
	 *
	 * @param array<string, mixed> $attempt The attempt row.
	 * @param array<string, mixed> $said    What the driver read.
	 * @return array<string, mixed>
	 */
	private function failed( array $attempt, array $said ): array {
		$this->plugin->service( 'payment_attempts' )->repository()->update(
			(int) $attempt['id'],
			array(
				'status'  => 'failed',
				'message' => mb_substr( (string) ( $said['message'] ?? '' ), 0, 255 ),
			)
		);
		$invoice = $this->plugin->service( 'invoices' )->repository()->find( (int) $attempt['invoice_id'] );
		if ( $invoice ) {
			$this->tell(
				'payment.failed',
				(array) $invoice,
				__( 'A payment was attempted and did not go through.', 'cliezoo' )
			);
			// And the person who tried, because nobody else can try again.
			// Said without blame: a declined card is nearly always a bank
			// being careful rather than anybody doing anything wrong.
			$this->plugin->get( Payments::class )->write_to_client(
				(array) $invoice,
				'payment_failed',
				array( 'reason' => mb_substr( (string) ( $said['message'] ?? '' ), 0, 200 ) )
			);
		}
		return array(
			'handled' => true,
			'failed'  => true,
		);
	}

	/**
	 * Tells whoever is watching an invoice (and what listens for the
	 * event: a payment taken another way, such as Pro's auto-charge, says
	 * so the same way).
	 *
	 * @param string               $event   The catalogue event.
	 * @param array<string, mixed> $invoice The invoice row.
	 * @param string               $title   What to say.
	 * @return void
	 */
	public function tell( string $event, array $invoice, string $title ): void {
		$who = array_filter(
			array(
				(int) ( $invoice['owner_id'] ?? 0 ),
				(int) ( $invoice['created_by'] ?? 0 ),
			)
		);
		if ( ! $who ) {
			return;
		}
		$this->plugin->get( Notifier::class )->notify(
			$event,
			$who,
			array(
				'title'       => $title,
				'body'        => (string) ( $invoice['number'] ?? '' ),
				'object_type' => 'invoices',
				'object_id'   => (int) $invoice['id'],
				'path'        => 'invoices/' . (string) $invoice['uid'],
			)
		);
	}
}
