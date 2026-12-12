<?php
/**
 * A provider said no.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Providers fail in their own vocabularies. This is the one Cliezoo
 * understands, so the router knows whether to try somewhere else and the
 * person is told something true and useful (Blueprint §12.1).
 */
final class ProviderError extends \RuntimeException {

	public const AUTH        = 'auth';
	public const RATE_LIMIT  = 'rate_limit';
	public const QUOTA       = 'quota';
	public const CONTEXT     = 'context_too_long';
	public const CONTENT     = 'content_refused';
	public const UNAVAILABLE = 'unavailable';
	public const TIMEOUT     = 'timeout';
	public const BAD_ANSWER  = 'bad_answer';
	public const UNKNOWN     = 'unknown';
	// Nothing is set up to answer, or the one asked for was removed.
	public const NO_PROVIDER = 'no_provider';
	// The model named is unknown to the provider, or was retired.
	public const NO_MODEL = 'model_not_found';
	// The provider could not accept what was sent, and said why.
	public const BAD_REQUEST = 'bad_request';
	// The provider has used up the monthly budget the workspace set on it.
	public const BUDGET = 'budget';
	// The provider could not be reached at all (refused, or no route).
	public const NETWORK = 'network';

	// Not a failure: the provider took the request and is still working on
	// it. The run is kept, and its answer is collected later (`job`).
	public const PENDING = 'pending';

	/**
	 * Which kind of failure this is.
	 *
	 * @var string
	 */
	public string $kind;

	/**
	 * Provider that failed.
	 *
	 * @var string
	 */
	public string $provider;

	/**
	 * Seconds to wait before trying again, when the provider said.
	 *
	 * @var int
	 */
	public int $retry_after;

	/**
	 * Whether the provider is a model server of the studio's own (Ollama,
	 * LM Studio), so not reaching it most likely means it is not running.
	 *
	 * @var bool
	 */
	public bool $local = false;

	/**
	 * The provider's id for work it is still doing (PENDING), or ''.
	 *
	 * @var string
	 */
	public string $job = '';

	/**
	 * Constructor.
	 *
	 * @param string $kind        One of the class constants.
	 * @param string $message     What happened, in plain words.
	 * @param string $provider    Provider id.
	 * @param int    $retry_after Seconds.
	 */
	public function __construct( string $kind, string $message, string $provider = '', int $retry_after = 0 ) {
		parent::__construct( $message );
		$this->kind        = $kind;
		$this->provider    = $provider;
		$this->retry_after = $retry_after;
	}

	/**
	 * Whether another provider is worth trying.
	 *
	 * @return bool
	 */
	public function worth_retrying(): bool {
		return in_array( $this->kind, array( self::RATE_LIMIT, self::QUOTA, self::UNAVAILABLE, self::TIMEOUT, self::NETWORK ), true );
	}

	/**
	 * The code the screens understand, in the Blueprint's vocabulary
	 * (§13.8), so each failure can offer its own way forward.
	 *
	 * @return string
	 */
	public function code(): string {
		$codes = array(
			self::AUTH        => 'AUTH',
			self::RATE_LIMIT  => 'RATE_LIMIT',
			self::QUOTA       => 'PAYMENT',
			self::CONTEXT     => 'BAD_REQUEST',
			self::CONTENT     => 'SAFETY',
			self::UNAVAILABLE => 'SERVER',
			self::TIMEOUT     => 'SERVER',
			self::BAD_ANSWER  => 'BAD_ANSWER',
			self::NO_PROVIDER => 'NO_PROVIDER',
			self::NO_MODEL    => 'MODEL_NOT_FOUND',
			self::BAD_REQUEST => 'BAD_REQUEST',
			self::BUDGET      => 'BUDGET',
			self::NETWORK     => 'NETWORK',
			self::PENDING     => 'PENDING',
		);
		return $codes[ $this->kind ] ?? 'UNKNOWN';
	}

	/**
	 * The HTTP status a REST answer carries. Never 401 or 403: those would
	 * read as this person's own session or rights failing, when it is the
	 * provider that said no.
	 *
	 * @return int
	 */
	public function status(): int {
		switch ( $this->kind ) {
			case self::RATE_LIMIT:
				return 429;
			case self::NO_PROVIDER:
			case self::BUDGET:
				return 409;
			case self::BAD_REQUEST:
			case self::CONTEXT:
				return 400;
			case self::PENDING:
				// Accepted, and not finished: nothing failed, but there is
				// no answer to hand back yet either.
				return 504;
			default:
				return 502;
		}
	}

	/**
	 * What to tell the person. Never includes a key, a URL or a stack trace.
	 *
	 * @return string
	 */
	public function friendly(): string {
		switch ( $this->kind ) {
			case self::AUTH:
				return __( 'The AI provider did not accept this workspace\'s key. Check it in Settings → AI.', 'cliezoo' );
			case self::RATE_LIMIT:
				return __( 'The AI provider is busy. Try again in a moment.', 'cliezoo' );
			case self::QUOTA:
				return __( 'This workspace has used up its AI allowance with the provider.', 'cliezoo' );
			case self::CONTEXT:
				return __( 'There was too much text for the model to read at once. Try a smaller selection.', 'cliezoo' );
			case self::CONTENT:
				return __( 'The AI provider refused to answer this one.', 'cliezoo' );
			case self::TIMEOUT:
				return __( 'The AI provider took too long to answer.', 'cliezoo' );
			case self::BAD_ANSWER:
				return __( 'The answer did not come back in the expected shape, so nothing was changed.', 'cliezoo' );
			case self::UNAVAILABLE:
				return __( 'The AI provider is unavailable right now.', 'cliezoo' );
			case self::NETWORK:
				return $this->local
					? __( 'The local AI server could not be reached. Is it running, at the address in Settings → AI → Providers, and reachable from this site?', 'cliezoo' )
					: __( 'The AI provider could not be reached from this site. Check the site can reach the internet, then try again.', 'cliezoo' );
			case self::PENDING:
				return __( 'This is taking longer than usual. It carries on without you: you will be told when the answer is ready, and it waits in your notifications.', 'cliezoo' );
			case self::NO_PROVIDER:
				return __( 'No AI provider is set up. Add one in Settings → AI → Providers.', 'cliezoo' );
			case self::BUDGET:
				return __( 'This AI provider has spent its budget for the month. Raise the budget in Settings → AI → Providers, or use another provider.', 'cliezoo' );
			case self::NO_MODEL:
				return __( 'The AI provider does not offer the chosen model any more. Load the models again in Settings → AI → Providers and choose another.', 'cliezoo' );
			case self::BAD_REQUEST:
				// The provider's own words are the exact fix; ErrorMap has
				// already taken anything key-shaped out of them.
				if ( '' !== trim( $this->getMessage() ) ) {
					/* translators: %s: what the AI provider said was wrong with the request. */
					return sprintf( __( 'The AI provider could not accept this request: %s', 'cliezoo' ), $this->getMessage() );
				}
				return __( 'The AI provider could not accept this request. Try less text, or plain text only.', 'cliezoo' );
			default:
				return __( 'The AI request could not be completed.', 'cliezoo' );
		}
	}
}
