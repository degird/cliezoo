<?php
/**
 * How much text is this, roughly?
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Counting tokens exactly needs each provider's own tokeniser. Cliezoo does
 * not ship one: it estimates, marks the number as an estimate, and replaces
 * it with the provider's own count whenever the provider gives one
 * (Blueprint §12.1). The estimate is only ever used to keep a request
 * inside a limit, never to bill anybody.
 */
final class TokenEstimator {

	/**
	 * Characters per token for mostly-Latin text.
	 */
	private const LATIN = 4.0;

	/**
	 * Characters per token for scripts that tokenise far denser (CJK).
	 */
	private const DENSE = 1.6;

	/**
	 * Estimated tokens in a piece of text.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	public static function count( string $text ): int {
		if ( '' === $text ) {
			return 0;
		}
		$length = mb_strlen( $text );
		// Han, Hiragana, Katakana and Hangul cost far more tokens per
		// character than Latin text does.
		$dense = (int) preg_match_all( '/[\x{3040}-\x{30FF}\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}\x{AC00}-\x{D7AF}]/u', $text );
		$latin = max( 0, $length - $dense );
		return (int) ceil( ( $latin / self::LATIN ) + ( $dense / self::DENSE ) );
	}

	/**
	 * Whether a request fits a model's context, leaving room for the answer.
	 *
	 * @param string $text    Everything being sent.
	 * @param int    $context The model's context size in tokens.
	 * @param int    $answer  Tokens to leave for the answer.
	 * @return bool
	 */
	public static function fits( string $text, int $context, int $answer ): bool {
		if ( $context <= 0 ) {
			return true;
		}
		// A tenth of headroom, because this is an estimate.
		return self::count( $text ) + $answer < (int) ( $context * 0.9 );
	}

	/**
	 * Shortens text to fit a budget, cutting in the middle and saying so,
	 * because the beginning and the end usually carry the meaning.
	 *
	 * @param string $text   Text.
	 * @param int    $tokens Budget in tokens.
	 * @return string
	 */
	public static function fit( string $text, int $tokens ): string {
		if ( $tokens <= 0 || self::count( $text ) <= $tokens ) {
			return $text;
		}
		$keep  = (int) ( $tokens * self::LATIN / 2 );
		$start = mb_substr( $text, 0, $keep );
		$end   = mb_substr( $text, -$keep );
		return $start . "\n\n" . __( '[…some text was left out to fit…]', 'cliezoo' ) . "\n\n" . $end;
	}
}
