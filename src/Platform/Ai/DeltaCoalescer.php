<?php
/**
 * Turns a trickle of tokens into readable updates.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A model emits a few characters at a time. Forwarding every one of those
 * is a flood: it costs a message per token and makes text jitter. This
 * gathers pieces and releases them on a word boundary, or when enough has
 * built up, or when enough time has passed — whichever comes first
 * (Blueprint §12.1).
 */
final class DeltaCoalescer {

	/**
	 * Text waiting to go out.
	 *
	 * @var string
	 */
	private string $pending = '';

	/**
	 * Everything seen so far.
	 *
	 * @var string
	 */
	private string $all = '';

	/**
	 * When the pending text started waiting.
	 *
	 * @var float
	 */
	private float $since = 0.0;

	/**
	 * Release once this many characters are waiting.
	 *
	 * @var int
	 */
	private int $chars;

	/**
	 * Release after this many milliseconds, even mid-word.
	 *
	 * @var int
	 */
	private int $ms;

	/**
	 * Constructor.
	 *
	 * @param int $chars Characters to gather.
	 * @param int $ms    Milliseconds to wait at most.
	 */
	public function __construct( int $chars = 24, int $ms = 120 ) {
		$this->chars = max( 1, $chars );
		$this->ms    = max( 10, $ms );
	}

	/**
	 * Adds a piece; returns text to send now, or ''.
	 *
	 * @param string $piece Piece of the answer.
	 * @return string
	 */
	public function add( string $piece ): string {
		if ( '' === $piece ) {
			return '';
		}
		$this->all     .= $piece;
		$this->pending .= $piece;
		if ( 0.0 === $this->since ) {
			$this->since = microtime( true );
		}
		$waited = ( microtime( true ) - $this->since ) * 1000;
		$long   = mb_strlen( $this->pending ) >= $this->chars;
		$ends   = (bool) preg_match( '/[\s.,;:!?)\]}\n]$/u', $this->pending );
		if ( ( $long && $ends ) || $waited >= $this->ms || mb_strlen( $this->pending ) >= $this->chars * 4 ) {
			return $this->flush();
		}
		return '';
	}

	/**
	 * Sends whatever is left.
	 *
	 * @return string
	 */
	public function flush(): string {
		$out           = $this->pending;
		$this->pending = '';
		$this->since   = 0.0;
		return $out;
	}

	/**
	 * The whole answer so far.
	 *
	 * @return string
	 */
	public function text(): string {
		return $this->all;
	}
}
