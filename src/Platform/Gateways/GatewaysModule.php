<?php
/**
 * Ways of being paid: the studio's connections to them, and what happened.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Gateways;

use Cliezoo\Core\Actions\ActionRegistry;
use Cliezoo\Core\BaseModule;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\Field;
use Cliezoo\Core\Plugin;
use Cliezoo\Core\Rest\RouteRegistry;
use Cliezoo\Platform\Gateways\Drivers\Manual;
use Cliezoo\Platform\Gateways\Drivers\PayPal;
use Cliezoo\Platform\Gateways\Drivers\PayPalEmail;
use Cliezoo\Platform\Gateways\Drivers\Razorpay;
use Cliezoo\Platform\Gateways\Drivers\Stripe;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A gateway is a driver plus an account.
 *
 * The driver is code and ships with the plugin. The account is the studio's
 * own connection to it — its keys, whether it is in test or live mode, and
 * what the provider last said about it. Keys are encrypted at rest with the
 * vault and never leave through REST, not even to the person who typed
 * them: a field that can be read back is a field that can be read by
 * anybody who gets as far as that endpoint.
 *
 * Manual methods are a gateway too, not the absence of one. A studio taking
 * bank transfers, bKash or a cheque is being paid; it just is not being
 * paid through an API. Treating that as a first-class way of being paid is
 * what makes the hosted page useful to a studio in Dhaka on its first day,
 * before any processor has approved it.
 *
 * Nothing here skims. Cliezoo takes no platform fee on any gateway in
 * either plugin, so there is no column for one and no code that could apply
 * one.
 */
final class GatewaysModule extends BaseModule {

	/**
	 * The tags a manual method's instructions keep. The pay page cleans to
	 * the same list.
	 */
	public const INSTRUCTION_TAGS = array(
		'p'      => array(),
		'br'     => array(),
		'strong' => array(),
		'b'      => array(),
		'em'     => array(),
		'i'      => array(),
		'ul'     => array(),
		'ol'     => array(),
		'li'     => array(),
		'a'      => array(
			'href'   => true,
			'target' => true,
			'rel'    => true,
		),
	);

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'gateways';
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies(): array {
		return array( 'payments' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function switchable(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function migrations(): array {
		return array(
			// Payments taken before the processor's own id was kept on the
			// payment: it was on the attempt they came from, found by our
			// reference, which is unique to each attempt.
			'2026_11_payment_their_ref' => static function (): void {
				if ( ! function_exists( 'cliezoo' ) ) {
					return;
				}
				global $wpdb;
				$payments = cliezoo()->service( 'payments' )->entity()->table();
				$attempts = cliezoo()->service( 'payment_attempts' )->entity()->table();
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names from the entity registry; no input.
				$wpdb->query( "UPDATE {$payments} p INNER JOIN {$attempts} a ON a.reference = p.reference SET p.their_ref = a.their_ref WHERE p.method = 'gateway' AND p.reference <> '' AND ( p.their_ref IS NULL OR p.their_ref = '' ) AND a.their_ref <> ''" );
			},
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function entities(): array {
		return array(
			// One row per connection a studio has made. The credentials
			// column holds one encrypted blob rather than a column per
			// key, because every provider wants a different set and a
			// schema that grows a column per provider is a schema that
			// cannot take the next one.
			( new Entity(
				'gateway_accounts',
				array(
					'provider'     => Field::text( 40 )->required()->filterable()->label( __( 'Processor', 'cliezoo' ) ),
					'label'        => Field::text( 120 )->searchable()->label( __( 'Name', 'cliezoo' ) ),
					// Test mode is not a setting that can be forgotten: a
					// payment taken in it is marked, so it can never be
					// counted as money that arrived.
					'mode'         => Field::enum( array( 'test', 'live' ) )->default( 'test' )->readonly()->filterable()->label( __( 'Mode', 'cliezoo' ) ),
					'status'       => Field::enum( array( 'not_connected', 'connected', 'needs_attention' ) )->default( 'not_connected' )->readonly()->filterable()->label( __( 'Status', 'cliezoo' ) ),
					// Encrypted, and hidden so it cannot be presented by
					// accident: the only way out is the vault, and only
					// the driver asks.
					'credentials'  => Field::longtext()->hidden(),
					'account_name' => Field::text( 190 )->readonly()->label( __( 'Account', 'cliezoo' ) ),
					// What the processor pays out in, as the processor says
					// it. Not the same question as which currencies it will
					// take: a studio can charge a client in euros through an
					// account that settles in sterling, and the difference
					// is where the conversion fee lives.
					'settles_in'   => Field::currency()->readonly()->label( __( 'Settles in', 'cliezoo' ) ),
					'currencies'   => Field::json()->label( __( 'Currencies', 'cliezoo' ) ),
					'is_default'   => Field::bool()->filterable()->label( __( 'Offered first', 'cliezoo' ) ),
					'is_active'    => Field::bool()->default( true )->filterable()->label( __( 'In use', 'cliezoo' ) ),
					'connected_at' => Field::datetime()->readonly()->label( __( 'Connected', 'cliezoo' ) ),
					'checked_at'   => Field::datetime()->readonly()->label( __( 'Last checked', 'cliezoo' ) ),
					'last_error'   => Field::text( 255 )->readonly()->label( __( 'Last problem', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'    => 'payments',
					'title_field'   => 'label',
					'default_sort'  => 'provider',
					'icon'          => 'credit-card',
					'indexes'       => array(
						'provider' => array( 'provider', 'deleted_at' ),
					),
					'label'         => __( 'Payment processor', 'cliezoo' ),
					'plural_label'  => __( 'Payment processors', 'cliezoo' ),
					'create_toggle' => 'settings_payments',
				)
			),

			// Being paid without an API: a bank transfer, a mobile wallet,
			// a cheque, cash. Instructions the client can follow and an
			// optional QR, because in much of the world that is how the
			// money actually moves.
			( new Entity(
				'manual_payment_methods',
				array(
					'name'         => Field::text( 120 )->required()->searchable()->label( __( 'Name', 'cliezoo' ) ),
					// Formatted (D-0104): a bank's details read better as a
					// list, and a link to the bKash page is a link.
					'instructions' => Field::html()->label( __( 'How to pay', 'cliezoo' ) ),
					'qr_file_id'   => Field::ref( 'files' )->label( __( 'QR code', 'cliezoo' ) ),
					'is_active'    => Field::bool()->default( true )->filterable()->label( __( 'In use', 'cliezoo' ) ),
					// Which currencies it can take. Empty means any, which
					// is what a studio with one bank account means. A
					// sterling account offered against a taka invoice is a
					// client sending money that cannot arrive.
					'currencies'   => Field::json()->label( __( 'Currencies', 'cliezoo' ) ),
					'position'     => Field::int()->default( 0 ),
				)
			) )->with(
				array(
					'permission'    => 'payments',
					'title_field'   => 'name',
					'default_sort'  => 'position',
					'icon'          => 'landmark',
					'label'         => __( 'Manual method', 'cliezoo' ),
					'plural_label'  => __( 'Manual methods', 'cliezoo' ),
					'create_toggle' => 'settings_payments',
				)
			),

			// What a client started, and what became of it. Kept whether or
			// not it worked: a studio chasing a payment that failed needs
			// to know it was tried, and a client who says they paid is
			// usually right about having tried.
			( new Entity(
				'payment_attempts',
				array(
					'invoice_id'      => Field::ref( 'invoices' )->required()->filterable(),
					'account_id'      => Field::ref( 'gateway_accounts' )->filterable(),
					'provider'        => Field::text( 40 )->filterable()->label( __( 'Through', 'cliezoo' ) ),
					'reference'       => Field::text( 190 )->searchable()->label( __( 'Reference', 'cliezoo' ) ),
					// Their id for the charge, kept when the callback
					// arrives. Without it there is nothing a refund can be
					// sent against: our own reference means nothing to them.
					'their_ref'       => Field::text( 190 )->readonly()->searchable()->label( __( 'Their reference', 'cliezoo' ) ),
					'currency'        => Field::currency(),
					'amount'          => Field::money()->in( 'currency' )->label( __( 'Amount', 'cliezoo' ) ),
					'status'          => Field::enum( array( 'started', 'paid', 'failed', 'cancelled', 'reported' ) )->default( 'started' )->filterable()->label( __( 'Status', 'cliezoo' ) ),
					'is_test'         => Field::bool()->filterable()->label( __( 'Test', 'cliezoo' ) ),
					'message'         => Field::text( 255 )->label( __( 'What happened', 'cliezoo' ) ),
					// A picture or PDF of the payment, sent with "I've paid".
					'receipt_file_id' => Field::ref( 'files' )->label( __( 'Their receipt', 'cliezoo' ) ),
				)
			) )->with(
				array(
					'permission'   => 'payments',
					'soft_delete'  => false,
					'default_sort' => '-created_at',
					'indexes'      => array(
						'invoice'   => array( 'invoice_id' ),
						'reference' => array( 'reference' ),
					),
					'label'        => __( 'Payment attempt', 'cliezoo' ),
					'plural_label' => __( 'Payment attempts', 'cliezoo' ),
				)
			),

			// Every webhook call that was acted on, by the provider's own
			// id for it. A provider that sends the same event twice — and
			// they all do — finds it already here and nothing happens
			// twice.
			( new Entity(
				'gateway_events',
				array(
					'account_id' => Field::ref( 'gateway_accounts' )->required()->filterable(),
					'event_id'   => Field::text( 190 )->required()->filterable(),
					'kind'       => Field::text( 60 )->label( __( 'Event', 'cliezoo' ) ),
					'reference'  => Field::text( 190 )->filterable(),
				)
			) )->with(
				array(
					'permission'   => 'payments',
					'public'       => false,
					'soft_delete'  => false,
					'default_sort' => '-created_at',
					'indexes'      => array(
						// The index the check reads. Not unique: two calls
						// carrying one event id are kept apart by a named
						// lock around the check (Gateways::act_on).
						'once' => array( 'account_id', 'event_id' ),
					),
					'label'        => __( 'Gateway event', 'cliezoo' ),
					'plural_label' => __( 'Gateway events', 'cliezoo' ),
				)
			),
		);
	}

	/**
	 * Registers the drivers, the service and the actions.
	 *
	 * @param Plugin $plugin The plugin.
	 * @return void
	 */
	public function register( Plugin $plugin ): void {
		// What a new invoice offers by default (D-0095): which processors,
		// whether it can be paid in part and the least a part may be, and
		// what the client's card statement says.
		add_action(
			'cliezoo_register_settings',
			static function ( \Cliezoo\Platform\Settings\Settings $settings ): void {
				$settings->register(
					'payments',
					array(
						'default_gateways'     => array(
							'type'     => 'array',
							'items'    => array(
								'type'    => 'string',
								'pattern' => '^[a-z0-9_-]{1,40}$',
							),
							'maxItems' => 20,
							'default'  => array(),
						),
						'allow_partial'        => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'minimum_payment'      => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
						// Stripe's limit for the part a business adds, and
						// none of the characters it refuses.
						'statement_descriptor' => array(
							'type'      => 'string',
							'maxLength' => 22,
							'pattern'   => '^[^<>\\\\\'"*]*$',
							'default'   => '',
						),
					)
				);
			}
		);

		// What instructions on a pay page may hold: words, a list, a link.
		// Never a picture — a page a stranger opens is not where a studio's
		// own tracking pixel belongs — and never anything that runs (G-0451).
		add_filter(
			'cliezoo_record_before_save',
			static function ( array $data, Entity $entity ): array {
				if ( 'manual_payment_methods' !== $entity->name || ! array_key_exists( 'instructions', $data ) ) {
					return $data;
				}
				$data['instructions'] = wp_kses( (string) $data['instructions'], self::INSTRUCTION_TAGS, array( 'http', 'https', 'mailto', 'tel' ) );
				return $data;
			},
			10,
			2
		);

		// A new invoice starts from those, unless it was told otherwise.
		add_filter(
			'cliezoo_invoices_before_create',
			static function ( array $data, $actor, array $input ) use ( $plugin ): array {
				unset( $actor );
				$says  = (array) $plugin->settings()->all( 'payments' );
				$asked = static fn( string $key ): bool => array_key_exists( $key, $input );
				$ways  = array_values( array_filter( array_map( 'strval', (array) ( $says['default_gateways'] ?? array() ) ) ) );
				if ( ! $asked( 'gateways' ) && $ways ) {
					$data['gateways'] = wp_json_encode( $ways );
				}
				if ( ! $asked( 'allow_partial' ) && ! empty( $says['allow_partial'] ) ) {
					$data['allow_partial'] = 1;
					if ( ! $asked( 'minimum_payment' ) && (int) ( $says['minimum_payment'] ?? 0 ) > 0 ) {
						$data['minimum_payment'] = (int) $says['minimum_payment'];
					}
				}
				return $data;
			},
			10,
			3
		);

		// A client's word that they paid is settled once the invoice is
		// paid, however the money was recorded: put down with "Record a
		// payment" rather than by confirming the claim, the invoice was paid
		// and still said the client had told the studio so, for good.
		add_action(
			'cliezoo_invoice_paid',
			static function ( array $invoice ) use ( $plugin ): void {
				$attempts = $plugin->service( 'payment_attempts' )->repository();
				foreach ( $attempts->where(
					array(
						'invoice_id' => (int) ( $invoice['id'] ?? 0 ),
						'status'     => 'reported',
					),
					'id',
					50
				) as $claim ) {
					$attempts->update( (int) $claim['id'], array( 'status' => 'paid' ) );
				}
			}
		);

		// The processors' keys are re-encrypted with the rest when the
		// site's key changes (`wp cliezoo rekey`).
		add_filter(
			'cliezoo_secret_locations',
			static function ( array $locations ) use ( $plugin ): array {
				$locations[] = array(
					$plugin->entities()->get( 'gateway_accounts' )->table(),
					'credentials',
					static fn( array $row ): string => Gateways::context( (int) $row['id'] ),
				);
				return $locations;
			}
		);
		$plugin->container()->set(
			GatewayRegistry::class,
			static function (): GatewayRegistry {
				$registry = new GatewayRegistry();
				$registry->add( new Manual() );
				$registry->add( new Stripe() );
				$registry->add( new PayPal() );
				$registry->add( new PayPalEmail() );
				$registry->add( new Razorpay() );
				return $registry;
			}
		);
		$plugin->container()->set( Gateways::class, static fn(): Gateways => new Gateways( $plugin ) );
		$plugin->container()->set( PayPage::class, static fn(): PayPage => new PayPage( $plugin ) );

		add_action(
			'cliezoo_register_actions',
			static function ( ActionRegistry $registry ) use ( $plugin ): void {
				GatewayActions::register( $registry, $plugin );
			}
		);

		// A provider's callback carries its own credential — the signature
		// — so it cannot be behind a login, and the driver is what decides
		// whether to believe it. The answer is always 200: a provider told
		// that its call failed will send it again, and again, for a call
		// that was never ours to begin with.
		add_action(
			'cliezoo_register_routes',
			static function ( RouteRegistry $routes ) use ( $plugin ): void {
				$plugin->get( PayPage::class )->routes( $routes );
				$routes->add(
					'/public/gateways/(?P<uid>[0-9A-HJKMNP-TV-Z]{26})/webhook',
					array(
						'methods'             => 'POST',
						// A provider's callback carries no session. The
						// credential is the signature, which the driver checks
						// before anything is written.
						'permission_callback' => '__return_true',
						'callback'            => static function ( \WP_REST_Request $request ) use ( $plugin ) {
							// Checking a notice can mean calling the processor
							// back, so an address cannot make the site do that
							// without end. A refused notice is sent again later.
							if ( \Cliezoo\Core\RateLimiter::hit( 'gw-hook:' . (string) $request['uid'] . ':' . \Cliezoo\Core\Request::ip(), 120, MINUTE_IN_SECONDS ) ) {
								return new \WP_Error( 'cliezoo_rate_limited', __( 'Too many requests. Try again shortly.', 'cliezoo' ), array( 'status' => 429 ) );
							}
							$headers = array();
							foreach ( (array) $request->get_headers() as $name => $values ) {
								$headers[ str_replace( '_', '-', strtolower( (string) $name ) ) ] = (string) ( is_array( $values ) ? reset( $values ) : $values );
							}
							$done = $plugin->get( Gateways::class )->handle_webhook(
								(string) $request['uid'],
								(string) $request->get_body(),
								$headers
							);
							// The processor's own receipt, as it asked for it,
							// rather than this API's JSON.
							if ( '' !== (string) ( $done['reply'] ?? '' ) ) {
								$reply = (string) $done['reply'];
								$type  = (string) ( $done['reply_type'] ?? 'text/plain' );
								add_filter(
									'rest_pre_serve_request',
									static function () use ( $reply, $type ): bool {
										header( 'Content-Type: ' . ( preg_match( '#^[a-z]+/[a-z0-9.+-]+$#', $type ) ? $type : 'text/plain' ) . '; charset=utf-8' );
										echo $reply; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A processor's machine receipt, built by its driver from fixed parts and an HMAC.
										return true;
									}
								);
							}
							return new \WP_REST_Response( array( 'data' => $done ), 200 );
						},
					)
				);
			}
		);
	}
}
