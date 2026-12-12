<?php
/**
 * Reads a server-sent-events stream.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Providers stream answers as `data:` lines. Bytes arrive in whatever sizes
 * the network chose, so this keeps the tail of an unfinished line and only
 * yields whole events (Blueprint §12.1). It understands the `[DONE]`
 * sentinel and ignores comments and heartbeats.
 */
final class SseParser {

	/**
	 * How much unfinished line to hold before giving up on it. A provider
	 * that never sends an event separator would otherwise grow this buffer
	 * for as long as it kept talking.
	 */
	private const MAX_BUFFER = 1048576;

	/**
	 * Bytes that arrived without a line ending yet.
	 *
	 * @var string
	 */
	private string $buffer = '';

	/**
	 * Whether the stream said it was finished.
	 *
	 * @var bool
	 */
	private bool $done = false;

	/**
	 * Feeds bytes in and gets whole events out.
	 *
	 * @param string $chunk Bytes.
	 * @return array<int, array<string, mixed>|string> Decoded JSON events, or raw strings when not JSON.
	 */
	public function push( string $chunk ): array {
		$this->buffer .= $chunk;
		if ( strlen( $this->buffer ) > self::MAX_BUFFER ) {
			// One malformed event is lost; the stream carries on.
			$this->buffer = '';
			return array();
		}
		$events = array();
		// Events end with a blank line; lines may end \n or \r\n.
		while ( true ) {
			$end = self::break_at( $this->buffer );
			if ( null === $end ) {
				break;
			}
			$raw          = substr( $this->buffer, 0, $end[0] );
			$this->buffer = substr( $this->buffer, $end[0] + $end[1] );
			$event        = $this->event( $raw );
			if ( null !== $event ) {
				$events[] = $event;
			}
		}
		return $events;
	}

	/**
	 * Whether the provider signalled the end.
	 *
	 * @return bool
	 */
	public function done(): bool {
		return $this->done;
	}

	/**
	 * Where the next event ends, and how long that separator is.
	 *
	 * @param string $buffer Buffer.
	 * @return array{0:int,1:int}|null
	 */
	private static function break_at( string $buffer ): ?array {
		$lf   = strpos( $buffer, "\n\n" );
		$crlf = strpos( $buffer, "\r\n\r\n" );
		if ( false === $lf && false === $crlf ) {
			return null;
		}
		if ( false === $crlf || ( false !== $lf && $lf < $crlf ) ) {
			return array( (int) $lf, 2 );
		}
		return array( (int) $crlf, 4 );
	}

	/**
	 * One event's data lines, decoded.
	 *
	 * @param string $raw Raw event.
	 * @return array<string, mixed>|string|null
	 */
	private function event( string $raw ) {
		$data  = array();
		$lines = preg_split( '/\r?\n/', $raw );
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			if ( '' === $line || str_starts_with( $line, ':' ) ) {
				continue; // Comment or heartbeat.
			}
			if ( str_starts_with( $line, 'data:' ) ) {
				$data[] = ltrim( substr( $line, 5 ) );
			}
		}
		if ( ! $data ) {
			return null;
		}
		$payload = implode( "\n", $data );
		if ( '[DONE]' === trim( $payload ) ) {
			$this->done = true;
			return null;
		}
		$decoded = json_decode( $payload, true );
		return is_array( $decoded ) ? $decoded : $payload;
	}
}
