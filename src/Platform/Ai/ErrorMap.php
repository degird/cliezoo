<?php
/**
 * Turns a provider's failure into one of ours.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every provider names its failures differently and some only say them in
 * prose. This reads the status code first, because that is reliable, and
 * falls back to the words (Blueprint §12.1).
 */
final class ErrorMap {

	/**
	 * From an HTTP status and body.
	 *
	 * @param int    $status   HTTP status.
	 * @param string $body     Response body.
	 * @param string $provider Provider id.
	 * @return ProviderError
	 */
	public static function from_http( int $status, string $body, string $provider ): ProviderError {
		$retry = 0;
		if ( preg_match( '/"retry[_-]?after"\s*:\s*"?(\d+)/i', $body, $m ) ) {
			$retry = (int) $m[1];
		}
		$kind = self::kind_for_status( $status, $body );
		return new ProviderError( $kind, self::message( $body ), $provider, $retry );
	}

	/**
	 * From any exception a library threw.
	 *
	 * @param \Throwable $error    Error.
	 * @param string     $provider Provider id.
	 * @return ProviderError
	 */
	public static function from_exception( \Throwable $error, string $provider ): ProviderError {
		if ( $error instanceof ProviderError ) {
			return $error;
		}
		$kind = self::kind_for_text( $error->getMessage() );
		// A library that says what was wrong with the request says it in
		// the exception; that is the fix the person needs to see.
		if ( ProviderError::UNKNOWN === $kind && $error instanceof \InvalidArgumentException ) {
			$kind = ProviderError::BAD_REQUEST;
		}
		return new ProviderError( $kind, self::message( $error->getMessage() ), $provider );
	}

	/**
	 * From a WP_Error the WordPress AI client returned: its data carries
	 * the provider's HTTP status, which is read first as it is everywhere.
	 *
	 * @param \WP_Error $error    Error.
	 * @param string    $provider Provider id.
	 * @return ProviderError
	 */
	public static function from_wp_error( \WP_Error $error, string $provider ): ProviderError {
		$data    = $error->get_error_data();
		$status  = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
		$message = (string) $error->get_error_message();
		if ( 'prompt_prevented' === $error->get_error_code() ) {
			// WordPress itself (or a plugin) is not letting prompts out.
			return new ProviderError( ProviderError::NO_PROVIDER, self::message( $message ), $provider );
		}
		if ( 'prompt_network_error' === $error->get_error_code() ) {
			return new ProviderError( ProviderError::UNAVAILABLE, self::message( $message ), $provider );
		}
		if ( 'prompt_token_limit_reached' === $error->get_error_code() ) {
			return new ProviderError( ProviderError::CONTEXT, self::message( $message ), $provider );
		}
		if ( 'prompt_invalid_argument' === $error->get_error_code() ) {
			return new ProviderError( ProviderError::BAD_REQUEST, self::message( $message ), $provider );
		}
		// The request never reached anybody: refused, or no route there.
		// A timeout is its own kind.
		if ( 'http_request_failed' === $error->get_error_code() && ProviderError::TIMEOUT !== self::kind_for_text( $message ) ) {
			return new ProviderError( ProviderError::NETWORK, self::message( $message ), $provider );
		}
		if ( $status >= 400 ) {
			return self::from_http( $status, (string) wp_json_encode( array( 'error' => array( 'message' => $message ) ) ), $provider );
		}
		return new ProviderError( self::kind_for_text( $message ), self::message( $message ), $provider );
	}

	/**
	 * Status first: it is the one thing providers agree on.
	 *
	 * @param int    $status HTTP status.
	 * @param string $body   Body.
	 * @return string
	 */
	private static function kind_for_status( int $status, string $body ): string {
		if ( 401 === $status || 403 === $status ) {
			return ProviderError::AUTH;
		}
		if ( 429 === $status ) {
			return str_contains( strtolower( $body ), 'quota' ) ? ProviderError::QUOTA : ProviderError::RATE_LIMIT;
		}
		if ( 402 === $status ) {
			return ProviderError::QUOTA;
		}
		if ( 408 === $status || 504 === $status ) {
			return ProviderError::TIMEOUT;
		}
		if ( $status >= 500 ) {
			return ProviderError::UNAVAILABLE;
		}
		if ( 404 === $status ) {
			// On a completions address, "not found" is the model: the
			// address itself was right when the provider was tested.
			return ProviderError::NO_MODEL;
		}
		if ( 400 === $status || 413 === $status || 422 === $status ) {
			$kind = self::kind_for_text( $body );
			// Whatever it was, the provider refused the request itself, and
			// its words say what to change.
			return ProviderError::UNKNOWN === $kind ? ProviderError::BAD_REQUEST : $kind;
		}
		return ProviderError::UNKNOWN;
	}

	/**
	 * Then the words, for providers that only say it in prose.
	 *
	 * @param string $text Message or body.
	 * @return string
	 */
	private static function kind_for_text( string $text ): string {
		$text = strtolower( $text );
		foreach ( array(
			ProviderError::CONTEXT     => array( 'context length', 'too many tokens', 'maximum context', 'context_length_exceeded', 'too long' ),
			ProviderError::NO_MODEL    => array( 'model_not_found', 'model not found', 'unknown model', 'no such model', 'model does not exist', 'invalid model', 'has been deprecated', 'decommissioned' ),
			ProviderError::CONTENT     => array( 'content policy', 'safety', 'refused', 'content_filter', 'moderation' ),
			ProviderError::AUTH        => array( 'api key', 'unauthorized', 'invalid_api_key', 'authentication' ),
			ProviderError::QUOTA       => array( 'quota', 'insufficient_quota', 'billing', 'credit' ),
			ProviderError::RATE_LIMIT  => array( 'rate limit', 'too many requests', 'overloaded' ),
			ProviderError::TIMEOUT     => array( 'timed out', 'timeout', 'deadline' ),
			ProviderError::UNAVAILABLE => array( 'unavailable', 'service_unavailable', 'try again later' ),
		) as $kind => $needles ) {
			foreach ( $needles as $needle ) {
				if ( str_contains( $text, $needle ) ) {
					return $kind;
				}
			}
		}
		return ProviderError::UNKNOWN;
	}

	/**
	 * A short message for the log, with anything key-shaped removed.
	 *
	 * @param string $body Body.
	 * @return string
	 */
	private static function message( string $body ): string {
		$decoded = json_decode( $body, true );
		$message = is_array( $decoded ) ? (string) ( $decoded['error']['message'] ?? $decoded['message'] ?? '' ) : '';
		$message = '' !== $message ? $message : $body;
		$message = (string) preg_replace( '/\b(sk|rk|pk)[-_][A-Za-z0-9_\-]{8,}/', '[key]', $message );
		return mb_substr( trim( wp_strip_all_tags( $message ) ), 0, 300 );
	}
}
