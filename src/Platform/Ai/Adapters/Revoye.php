<?php
/**
 * The Revoye provider.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai\Adapters;

use Cliezoo\Core\Plugin;
use Cliezoo\Infrastructure\Crypto\Vault;
use Cliezoo\Infrastructure\Http\SafeHttp;
use Cliezoo\Platform\Ai\Adapter;
use Cliezoo\Platform\Ai\ErrorMap;
use Cliezoo\Platform\Ai\ListsModels;
use Cliezoo\Platform\Ai\ProviderError;
use Cliezoo\Platform\Ai\ProviderSetup;
use Cliezoo\Platform\Ai\Request;
use Cliezoo\Platform\Ai\Result;
use Cliezoo\Platform\Ai\TokenEstimator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * Speaks Revoye's own job API (its OpenAPI document, in its docs): a
 * request is queued with `POST /v1/completions` and its answer read with
 * `GET /v1/completions/{id}`. Revoye keeps a job the moment it accepts it,
 * so an answer that takes longer than a page will wait is not lost: the run
 * is kept as pending and collected in the background (Blueprint §31.7).
 *
 * Revoye answers whole, never in pieces, and reports no token counts, so the
 * counts are estimated. The key is stored encrypted and never leaves the
 * server (Blueprint §12.1, §17.4). Requests go through SafeHttp, so a base
 * address cannot be pointed at the site's own network.
 */
final class Revoye implements Adapter, ProviderSetup, ListsModels {

	/**
	 * Revoye's own choice of model, and the one it recommends.
	 */
	public const AUTO = 'revoye/auto';

	/**
	 * How long one request waits for an answer before leaving it to the
	 * background, in seconds. Most answers take 3 to 90.
	 */
	private const HOLD = 60;

	/**
	 * Seconds between looks at a job while waiting.
	 */
	private const EVERY = 2;

	private const DEFAULT_BASE = 'https://api.revoye.com/v1';

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * A key typed on the Providers page and not saved, for one test. Null
	 * means "use the stored one".
	 *
	 * @var string|null
	 */
	private ?string $typed = null;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'revoye';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'Revoye';
	}

	/**
	 * The stored key, decrypted.
	 *
	 * @return string
	 */
	private function key(): string {
		if ( null !== $this->typed ) {
			return $this->typed;
		}
		$stored = (string) $this->plugin->settings()->get( 'ai', 'revoye_key', '' );
		if ( '' === $stored ) {
			return '';
		}
		return (string) $this->plugin->get( Vault::class )->decrypt( $stored, 'ai_key' );
	}

	/**
	 * Where to send requests.
	 *
	 * @return string
	 */
	private function base(): string {
		$base = (string) $this->plugin->settings()->get( 'ai', 'revoye_base', '' );
		// Checked again here, not only when it was saved: the key travels
		// with the request, so a value that arrived any other way (a filter,
		// an import, a row edited by hand) must not redirect it.
		$parts = '' !== $base ? wp_parse_url( $base ) : null;
		$ok    = is_array( $parts ) && 'https' === ( $parts['scheme'] ?? '' ) && '' !== ( $parts['host'] ?? '' ) && ! isset( $parts['user'] ) && ! isset( $parts['pass'] );
		return untrailingslashit( $ok ? $base : self::DEFAULT_BASE );
	}

	/**
	 * {@inheritDoc}
	 */
	public function available(): bool {
		return '' !== $this->key();
	}

	/**
	 * {@inheritDoc}
	 */
	public function keyless(): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function note(): string {
		return __( 'Degird\'s own AI service. Needs a Revoye API key; your key is encrypted on this site and sent only to Revoye.', 'cliezoo' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function fields(): array {
		return array(
			'key'   => 'revoye_key',
			'model' => 'revoye_model',
			'base'  => 'revoye_base',
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $key Plain key.
	 * @return Adapter
	 */
	public function with_key( string $key ): Adapter {
		$copy        = clone $this;
		$copy->typed = $key;
		return $copy;
	}

	/**
	 * {@inheritDoc}
	 */
	public function problem(): string {
		$stored = (string) $this->plugin->settings()->get( 'ai', 'revoye_key', '' );
		// Saved, but this site can no longer open it: usually the salts in
		// wp-config.php changed when the site moved.
		return '' !== $stored && null === $this->plugin->get( Vault::class )->decrypt( $stored, 'ai_key' ) ? 'key_unreadable' : '';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array<int, array{id: string, label: string}>
	 * @throws ProviderError When the provider refuses or fails.
	 */
	public function list_models(): array {
		$key = $this->key();
		if ( '' === $key ) {
			throw new ProviderError( ProviderError::AUTH, __( 'No key is set for this provider.', 'cliezoo' ), $this->id() );
		}
		$response = SafeHttp::request(
			'GET',
			$this->base() . '/models',
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $key,
					'Accept'        => 'application/json',
				),
				'timeout' => 20,
			)
		);
		if ( is_wp_error( $response ) ) {
			throw new ProviderError( ProviderError::UNAVAILABLE, $response->get_error_message(), $this->id() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = (string) wp_remote_retrieve_body( $response );
		if ( 404 === $status ) {
			// This address has no model list; the starter list stands.
			return array();
		}
		if ( $status < 200 || $status >= 300 ) {
			$failure = ErrorMap::from_http( $status, $raw, $this->id() );
			throw $failure;
		}
		$decoded = json_decode( $raw, true );
		$rows    = is_array( $decoded ) ? ( $decoded['data'] ?? $decoded['models'] ?? array() ) : array();
		$out     = array();
		foreach ( (array) $rows as $row ) {
			$id = is_array( $row ) ? (string) ( $row['id'] ?? '' ) : (string) $row;
			// Only ids that could be a model's name; anything else is noise.
			if ( '' === $id || ! preg_match( '/^[A-Za-z0-9._:\/-]{1,60}$/', $id ) ) {
				continue;
			}
			$out[ $id ] = array(
				'id'    => $id,
				'label' => is_array( $row ) && ! empty( $row['name'] ) ? mb_substr( wp_strip_all_tags( (string) $row['name'] ), 0, 80 ) : $id,
			);
		}
		return array_values( $out );
	}

	/**
	 * {@inheritDoc}
	 */
	public function models(): array {
		$configured = (string) $this->plugin->settings()->get( 'ai', 'revoye_model', '' );
		// The live list (Load models) adds the models the plan can use.
		$models = array(
			array(
				'id'    => self::AUTO,
				'label' => __( 'Automatic — Revoye chooses (recommended)', 'cliezoo' ),
			),
		);
		$legacy = in_array( $configured, array( 'revoye-small', 'revoye-large' ), true );
		if ( '' !== $configured && ! $legacy && ! in_array( $configured, array_column( $models, 'id' ), true ) ) {
			array_unshift(
				$models,
				array(
					'id'    => $configured,
					'label' => $configured,
				)
			);
		}
		return $models;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Request       $request Request.
	 * @param callable|null $stream  Given the whole answer at once: Revoye
	 *                               does not answer in pieces.
	 * @return Result
	 * @throws ProviderError When the provider refuses or fails, or PENDING
	 *                       with the job when it is still working.
	 */
	public function run( Request $request, ?callable $stream = null ): Result {
		// Revoye takes one prompt: an assistant's tools would be dropped,
		// and it would answer as if it could not look or act.
		if ( $request->tools ) {
			throw new ProviderError( ProviderError::BAD_REQUEST, __( 'This AI cannot use tools, so it cannot look things up or act for the assistant. Choose a model that supports tool use.', 'cliezoo' ), $this->id() );
		}
		$key = $this->key();
		if ( '' === $key ) {
			throw new ProviderError( ProviderError::AUTH, __( 'No key is set for this provider.', 'cliezoo' ), $this->id() );
		}
		$model  = $this->model( $request );
		$prompt = $this->prompt( $request );
		$body   = array(
			'prompt'   => $prompt,
			// Queued at once and looked at below, so the job's id is in hand
			// before anything can go wrong with a long wait.
			'wait'     => false,
			'provider' => self::AUTO === $model ? null : (string) preg_replace( '#^revoye/#', '', $model ),
			'metadata' => array( 'task' => mb_substr( $request->task, 0, 60 ) ),
		);
		$job    = $this->call(
			'POST',
			'/completions',
			array(
				'headers' => array(
					'Content-Type'    => 'application/json',
					// Sending the same request twice returns the first job.
					'Idempotency-Key' => wp_generate_uuid4(),
				),
				'body'    => (string) wp_json_encode( $body ),
				'timeout' => 30,
			)
		);
		$id     = (string) ( $job['id'] ?? '' );
		/**
		 * How long one request waits for Revoye's answer before leaving it to
		 * the background, in seconds.
		 *
		 * @param int $hold Seconds.
		 */
		$hold  = max( 0, (int) apply_filters( 'cliezoo_revoye_hold', self::HOLD ) );
		$until = microtime( true ) + $hold;
		while ( ! self::settled( $job ) && '' !== $id && microtime( true ) < $until ) {
			/**
			 * Seconds between looks at a job while waiting for it.
			 *
			 * @param int $every Seconds.
			 */
			$every = max( 0, (int) apply_filters( 'cliezoo_revoye_every', self::EVERY ) );
			if ( $every > 0 ) {
				sleep( $every );
			}
			$job = $this->call( 'GET', '/completions/' . rawurlencode( $id ), array( 'timeout' => 20 ) );
		}
		if ( ! self::settled( $job ) ) {
			if ( '' === $id ) {
				throw new ProviderError( ProviderError::BAD_ANSWER, __( 'The provider did not say which job it made.', 'cliezoo' ), $this->id() );
			}
			$pending      = new ProviderError( ProviderError::PENDING, 'Revoye is still working on job ' . $id, $this->id() );
			$pending->job = $id;
			throw $pending;
		}
		$result = $this->answer( $job, $prompt, $model );
		if ( is_callable( $stream ) ) {
			$stream( $result->text );
		}
		return $result;
	}

	/**
	 * Looks once at a job left to the background: its answer when it is
	 * done, null while it is still being worked on.
	 *
	 * @param string $job    The job's id.
	 * @param string $prompt What was sent, for the token estimate.
	 * @param string $model  The model that was asked.
	 * @return Result|null
	 * @throws ProviderError When it failed, was cancelled or expired.
	 */
	public function collect( string $job, string $prompt = '', string $model = '' ): ?Result {
		$answer = $this->call( 'GET', '/completions/' . rawurlencode( $job ), array( 'timeout' => 20 ) );
		if ( ! self::settled( $answer ) ) {
			return null;
		}
		return $this->answer( $answer, $prompt, '' !== $model ? $model : self::AUTO );
	}

	/**
	 * The model for a request: the one asked for, else the one chosen in
	 * the settings, else Revoye's own choice.
	 *
	 * @param Request $request Request.
	 * @return string
	 */
	private function model( Request $request ): string {
		$model = '' !== $request->model ? $request->model : (string) $this->plugin->settings()->get( 'ai', 'revoye_model', '' );
		// Names this adapter once made up, before Revoye's own list was read.
		if ( in_array( $model, array( '', 'revoye-small', 'revoye-large' ), true ) ) {
			return self::AUTO;
		}
		return $model;
	}

	/**
	 * One request text, as Revoye takes it: the instruction, then the
	 * conversation so far, then what is asked. A task that wants JSON is told
	 * the shape here, since Revoye has no separate setting for it; the
	 * answer is checked against the shape all the same.
	 *
	 * @param Request $request Request.
	 * @return string
	 */
	private function prompt( Request $request ): string {
		$parts = array( $request->instruction );
		foreach ( $request->messages as $message ) {
			if ( ! is_array( $message ) || ! is_string( $message['content'] ?? null ) ) {
				continue;
			}
			$parts[] = ( 'assistant' === ( $message['role'] ?? '' ) ? 'Assistant: ' : 'User: ' ) . $message['content'];
		}
		if ( '' !== $request->input ) {
			$parts[] = $request->input;
		}
		if ( $request->schema ) {
			$parts[] = 'Answer with JSON only, no other words, matching this JSON Schema exactly: ' . wp_json_encode( $request->schema );
		}
		if ( $request->max_tokens > 0 ) {
			$parts[] = sprintf( 'Keep the answer under about %d words.', max( 20, (int) floor( $request->max_tokens * 0.75 ) ) );
		}
		$parts = array_filter( $parts, static fn( $one ): bool => '' !== trim( (string) $one ) );
		return mb_substr( implode( "\n\n", $parts ), 0, 100000 );
	}

	/**
	 * Whether a job is finished one way or another.
	 *
	 * @param array<string, mixed> $job The job.
	 * @return bool
	 */
	private static function settled( array $job ): bool {
		return in_array( (string) ( $job['status'] ?? '' ), array( 'succeeded', 'failed', 'cancelled', 'expired' ), true );
	}

	/**
	 * A finished job as a Result, or its failure.
	 *
	 * @param array<string, mixed> $job    The job.
	 * @param string               $prompt What was sent.
	 * @param string               $model  The model asked.
	 * @return Result
	 * @throws ProviderError When it did not succeed, or said nothing.
	 */
	private function answer( array $job, string $prompt, string $model ): Result {
		$status = (string) ( $job['status'] ?? '' );
		if ( 'expired' === $status ) {
			throw new ProviderError( ProviderError::TIMEOUT, __( 'The provider gave up on this request before it was answered.', 'cliezoo' ), $this->id() );
		}
		if ( 'cancelled' === $status ) {
			throw new ProviderError( ProviderError::UNAVAILABLE, __( 'The request was cancelled at the provider.', 'cliezoo' ), $this->id() );
		}
		if ( 'succeeded' !== $status ) {
			throw new ProviderError( ProviderError::UNAVAILABLE, __( 'The provider could not finish this request.', 'cliezoo' ), $this->id() );
		}
		$text = (string) ( $job['response'] ?? '' );
		if ( '' === trim( $text ) ) {
			throw new ProviderError( ProviderError::BAD_ANSWER, __( 'The provider answered with nothing.', 'cliezoo' ), $this->id() );
		}
		// Revoye reports no token counts, so they are estimated.
		$usage  = array(
			'input'  => TokenEstimator::count( $prompt ),
			'output' => TokenEstimator::count( $text ),
		);
		$used   = (string) ( $job['provider'] ?? '' );
		$result = new Result( $text, $this->id(), '' !== $used ? mb_substr( $used, 0, 60 ) : $model, $usage, true );
		$ms     = (int) ( $job['run_ms'] ?? 0 );
		if ( $ms > 0 ) {
			$result->ms = $ms;
		}
		return $result;
	}

	/**
	 * One call to Revoye, its JSON body back.
	 *
	 * @param string               $method GET or POST.
	 * @param string               $path   Below the base, starting "/".
	 * @param array<string, mixed> $args   Request arguments.
	 * @return array<string, mixed>
	 * @throws ProviderError When it fails.
	 */
	private function call( string $method, string $path, array $args ): array {
		$args['headers'] = array_merge(
			array(
				'Authorization' => 'Bearer ' . $this->key(),
				'Accept'        => 'application/json',
			),
			(array) ( $args['headers'] ?? array() )
		);
		$response        = SafeHttp::request( $method, $this->base() . $path, $args );
		if ( is_wp_error( $response ) ) {
			throw new ProviderError( ProviderError::UNAVAILABLE, $response->get_error_message(), $this->id() );
		}
		$status  = (int) wp_remote_retrieve_response_code( $response );
		$raw     = (string) wp_remote_retrieve_body( $response );
		$decoded = json_decode( $raw, true );
		$decoded = is_array( $decoded ) ? $decoded : array();
		if ( $status >= 200 && $status < 300 ) {
			return $decoded;
		}
		$failure = ErrorMap::from_http( $status, $raw, $this->id() );
		// Revoye's own code is the contract (never its message): two of its
		// 429s mean different things, and its 503s are a wait, not a fault.
		$code = (string) ( $decoded['error']['code'] ?? '' );
		$kind = array(
			'QUOTA_EXCEEDED'        => ProviderError::QUOTA,
			'SUBSCRIPTION_INACTIVE' => ProviderError::QUOTA,
			'CHANNEL_NOT_ENTITLED'  => ProviderError::QUOTA,
			'RATE_LIMITED'          => ProviderError::RATE_LIMIT,
			'PROVIDER_RATE_LIMITED' => ProviderError::RATE_LIMIT,
			'NO_DEVICE_ONLINE'      => ProviderError::UNAVAILABLE,
			'NO_AGENT_AVAILABLE'    => ProviderError::UNAVAILABLE,
			'UNAUTHORIZED'          => ProviderError::AUTH,
			'FORBIDDEN'             => ProviderError::AUTH,
			'PAYLOAD_TOO_LARGE'     => ProviderError::CONTEXT,
		)[ $code ] ?? null;
		if ( null !== $kind && $kind !== $failure->kind ) {
			throw new ProviderError( $kind, $failure->getMessage(), $this->id(), $failure->retry_after );
		}
		throw $failure;
	}
}
