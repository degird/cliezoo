<?php
/**
 * The provider WordPress itself is configured with.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai\Adapters;

use Cliezoo\Platform\Ai\Adapter;
use Cliezoo\Platform\Ai\ErrorMap;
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
 * WordPress 7.0 ships an AI client, and a site that has already given
 * WordPress a provider at Settings → Connectors should not have to tell
 * Cliezoo about it again. This "delegating adapter" hands the prompt to
 * `wp_ai_client_prompt()`, so keys stay where the site put them and this
 * plugin never sees them (Blueprint §13.3).
 *
 * When the site has no AI client, or nothing configured in it that can
 * write text, the adapter says it is unavailable and the router moves on.
 */
final class CoreClient implements Adapter, ProviderSetup {

	/**
	 * What makes a prompt builder: `wp_ai_client_prompt` on a real site,
	 * something else in a test.
	 *
	 * @var callable|string
	 */
	private $factory;

	/**
	 * Whether it can write text, once asked in this request.
	 *
	 * @var bool|null
	 */
	private ?bool $ready = null;

	/**
	 * Constructor.
	 *
	 * @param callable|string $factory Makes a prompt builder from a prompt.
	 */
	public function __construct( $factory = 'wp_ai_client_prompt' ) {
		$this->factory = $factory;
	}

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'WordPress';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'WordPress AI (Connectors)', 'cliezoo' );
	}

	/**
	 * A prompt builder, or null when this WordPress has no AI client.
	 *
	 * @param string|null $prompt Prompt.
	 * @return object|null
	 */
	private function builder( ?string $prompt = null ): ?object {
		if ( ! is_callable( $this->factory ) ) {
			return null;
		}
		if ( function_exists( 'wp_supports_ai' ) && ! wp_supports_ai() ) {
			return null;
		}
		$builder = call_user_func( $this->factory, $prompt );
		return is_object( $builder ) ? $builder : null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function available(): bool {
		if ( null === $this->ready ) {
			try {
				$builder = $this->builder();
				// Shown only when the site can actually write text with it.
				$this->ready = $builder && true === $builder->is_supported_for_text_generation();
			} catch ( \Throwable $error ) {
				unset( $error );
				$this->ready = false;
			}
		}
		return $this->ready;
	}

	/**
	 * {@inheritDoc}
	 */
	public function models(): array {
		// The site's own set-up chooses the model; naming one here would
		// only be a guess.
		return array(
			array(
				'id'    => '',
				'label' => __( 'Whatever WordPress is set up to use', 'cliezoo' ),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function keyless(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function note(): string {
		return __( 'Uses the AI provider set up in WordPress at Settings → Connectors. Its key stays there; Cliezoo never sees it.', 'cliezoo' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function fields(): array {
		return array();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $key Ignored: WordPress holds the key.
	 * @return Adapter
	 */
	public function with_key( string $key ): Adapter {
		unset( $key );
		return $this;
	}

	/**
	 * {@inheritDoc}
	 */
	public function problem(): string {
		return '';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param Request       $request Request.
	 * @param callable|null $stream  Streaming callback (not supported here).
	 * @return Result
	 * @throws ProviderError When the client refuses or is missing.
	 */
	public function run( Request $request, ?callable $stream = null ): Result {
		// Only the prompt reaches the client: an assistant's tools would be
		// dropped, and it would answer as if it could not look or act.
		if ( $request->tools ) {
			throw new ProviderError( ProviderError::BAD_REQUEST, __( 'This AI cannot use tools, so it cannot look things up or act for the assistant. Choose a model that supports tool use.', 'cliezoo' ), $this->id() );
		}
		try {
			$builder = $this->builder( $request->input );
			if ( ! $builder ) {
				throw new ProviderError( ProviderError::NO_PROVIDER, __( 'This WordPress has no AI client.', 'cliezoo' ), $this->id() );
			}
			$builder = $builder->using_system_instruction( $request->instruction );
			$builder = $builder->using_max_tokens( max( 1, $request->max_tokens ) );
			$builder = $builder->using_temperature( $request->temperature );
			if ( $request->schema ) {
				$builder = $builder->as_json_response( $request->schema );
			}
			if ( '' !== $request->model ) {
				$builder = $builder->using_model_preference( $request->model );
			}
			$answer = $builder->generate_text_result();
		} catch ( ProviderError $error ) {
			throw $error;
		} catch ( \Throwable $error ) {
			$failure = ErrorMap::from_exception( $error, $this->id() );
			throw $failure;
		}
		if ( $answer instanceof \WP_Error ) {
			$failure = ErrorMap::from_wp_error( $answer, $this->id() );
			throw $failure;
		}
		$text = is_object( $answer ) && method_exists( $answer, 'toText' ) ? (string) $answer->toText() : '';
		if ( '' === trim( $text ) ) {
			throw new ProviderError( ProviderError::BAD_ANSWER, __( 'The provider answered with nothing.', 'cliezoo' ), $this->id() );
		}
		if ( is_callable( $stream ) ) {
			// This client answers in one piece; give the caller the whole
			// thing at once rather than pretending to stream.
			$stream( $text );
		}

		// What the provider reported, when it reported anything; an
		// estimate, marked as one, when it did not.
		$input  = 0;
		$output = 0;
		$usage  = method_exists( $answer, 'getTokenUsage' ) ? $answer->getTokenUsage() : null;
		if ( is_object( $usage ) && method_exists( $usage, 'getPromptTokens' ) && method_exists( $usage, 'getCompletionTokens' ) ) {
			$input  = (int) $usage->getPromptTokens();
			$output = (int) $usage->getCompletionTokens();
		}
		$reported = $input > 0 || $output > 0;
		$model    = '';
		$meta     = method_exists( $answer, 'getModelMetadata' ) ? $answer->getModelMetadata() : null;
		if ( is_object( $meta ) && method_exists( $meta, 'getId' ) ) {
			$model = mb_substr( (string) $meta->getId(), 0, 60 );
		}
		$result            = new Result(
			$text,
			$this->id(),
			$model,
			$reported ? array(
				'input'  => $input,
				'output' => $output,
			) : array(
				'input'  => TokenEstimator::count( $request->text() ),
				'output' => TokenEstimator::count( $text ),
			),
			! $reported
		);
		$result->truncated = 'length' === self::finish_reason( $answer );
		return $result;
	}

	/**
	 * Why the first answer stopped, as a plain word ('stop', 'length').
	 *
	 * @param object $answer The client's result.
	 * @return string
	 */
	private static function finish_reason( object $answer ): string {
		if ( ! method_exists( $answer, 'getCandidates' ) ) {
			return '';
		}
		$candidates = (array) $answer->getCandidates();
		$first      = $candidates[0] ?? null;
		if ( ! is_object( $first ) || ! method_exists( $first, 'getFinishReason' ) ) {
			return '';
		}
		$reason = $first->getFinishReason();
		if ( is_string( $reason ) ) {
			return $reason;
		}
		if ( is_object( $reason ) && isset( $reason->value ) && is_string( $reason->value ) ) {
			return $reason->value;
		}
		return '';
	}
}
