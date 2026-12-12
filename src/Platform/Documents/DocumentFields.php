<?php
/**
 * Fillable fields on a document: words the client — or a signer — writes.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Documents;

use Cliezoo\Core\Actions\ActionError;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * A field is a block the studio places and somebody else fills. It is
 * filled in the same act as accepting or signing, never on its own, so
 * there is never a moment when the document is half one thing: the words
 * are the frozen copy, the values are what was given with the answer, and
 * both are kept with when and by whom. Which version was agreed is then
 * one read: the frozen words, these values, and the evidence beside them.
 */
final class DocumentFields {

	/** What a field asks for. */
	public const KINDS = array( 'text', 'date', 'checkbox', 'initials' );

	/**
	 * A field block, checked, with its key: the n-th field is fN, fixed
	 * once the document is sent because the sent copy is frozen.
	 *
	 * @param array<string, mixed> $block The block.
	 * @param int                  $n     Which field it is, from one.
	 * @return array<string, mixed>
	 */
	public static function clean_block( array $block, int $n ): array {
		return array(
			'type'     => 'field',
			'key'      => 'f' . $n,
			'kind'     => in_array( (string) ( $block['kind'] ?? '' ), self::KINDS, true ) ? (string) $block['kind'] : 'text',
			'label'    => mb_substr( wp_strip_all_tags( (string) ( $block['label'] ?? '' ) ), 0, 190 ),
			'required' => ! empty( $block['required'] ),
			// Who fills it: the client, the studio, or whoever answers.
			'role'     => in_array( (string) ( $block['role'] ?? '' ), array( 'client', 'us' ), true ) ? (string) $block['role'] : '',
		) + ( isset( $block['style'] ) ? array( 'style' => $block['style'] ) : array() );
	}

	/**
	 * The values given for one side's fields, checked, merged into what was
	 * already filled.
	 *
	 * @param array<int, array<string, mixed>>    $blocks The blocks as they were read (the frozen copy).
	 * @param array<string, array<string, mixed>> $filled What was filled before.
	 * @param array<string, mixed>                $given  key => value.
	 * @param string                              $role   client or us.
	 * @param string                              $by     Who is filling them.
	 * @return array<string, array<string, mixed>> The filled values.
	 * @throws ActionError When a required field is empty or a value is not its kind.
	 */
	public static function take( array $blocks, array $filled, array $given, string $role, string $by ): array {
		$now = gmdate( 'c' );
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || 'field' !== ( $block['type'] ?? '' ) ) {
				continue;
			}
			$for = (string) ( $block['role'] ?? '' );
			$key = (string) ( $block['key'] ?? '' );
			if ( '' === $key || ( '' !== $for && $for !== $role ) || isset( $filled[ $key ] ) ) {
				continue;
			}
			$label = '' !== (string) ( $block['label'] ?? '' ) ? (string) $block['label'] : __( 'A field', 'cliezoo' );
			$value = self::value( (string) ( $block['kind'] ?? 'text' ), $given[ $key ] ?? null, $label );
			if ( null === $value ) {
				if ( ! empty( $block['required'] ) ) {
					throw ActionError::validation(
						sprintf(
							/* translators: %s: a field's label. */
							__( '"%s" needs filling in first.', 'cliezoo' ),
							$label
						)
					);
				}
				continue;
			}
			$filled[ $key ] = array(
				'value' => $value,
				'by'    => mb_substr( $by, 0, 190 ),
				'role'  => $role,
				'at'    => $now,
			);
		}
		return $filled;
	}

	/**
	 * The blocks, each field with what it was filled with.
	 *
	 * @param array<int, array<string, mixed>>    $blocks The blocks.
	 * @param array<string, array<string, mixed>> $filled What was filled.
	 * @return array<int, array<string, mixed>>
	 */
	public static function shown( array $blocks, array $filled ): array {
		foreach ( $blocks as $at => $block ) {
			if ( is_array( $block ) && 'field' === ( $block['type'] ?? '' ) && isset( $filled[ (string) ( $block['key'] ?? '' ) ] ) ) {
				$one                    = $filled[ (string) $block['key'] ];
				$blocks[ $at ]['value'] = $one['value'];
				$blocks[ $at ]['by']    = (string) ( $one['by'] ?? '' );
				$blocks[ $at ]['at']    = (string) ( $one['at'] ?? '' );
			}
		}
		return $blocks;
	}

	/**
	 * What a document has had filled in, however it is stored.
	 *
	 * @param array<string, mixed> $row The document.
	 * @return array<string, array<string, mixed>>
	 */
	public static function filled_of( array $row ): array {
		$filled = $row['filled'] ?? null;
		if ( is_string( $filled ) ) {
			$filled = json_decode( $filled, true );
		}
		return is_array( $filled ) ? $filled : array();
	}

	/**
	 * One value in the shape its field asks for, or null when there is none.
	 *
	 * @param string $kind  The field's kind.
	 * @param mixed  $given What was given.
	 * @param string $label The field's label, for the message.
	 * @return string|bool|null
	 * @throws ActionError When the value is not that kind of thing.
	 */
	private static function value( string $kind, $given, string $label ) {
		if ( 'checkbox' === $kind ) {
			return true === $given || 'true' === $given || '1' === $given || 1 === $given ? true : null;
		}
		$said = trim( wp_strip_all_tags( (string) ( is_scalar( $given ) ? $given : '' ) ) );
		if ( '' === $said ) {
			return null;
		}
		if ( 'date' === $kind ) {
			$is = \DateTimeImmutable::createFromFormat( '!Y-m-d', $said );
			if ( ! $is || $is->format( 'Y-m-d' ) !== $said ) {
				/* translators: %s: a field's label. */
				throw ActionError::validation( sprintf( __( '"%s" is a date.', 'cliezoo' ), $label ) );
			}
			return $said;
		}
		if ( 'initials' === $kind ) {
			if ( 1 !== preg_match( '/^[\p{L}][\p{L}.\- ]{0,7}$/u', $said ) ) {
				/* translators: %s: a field's label. */
				throw ActionError::validation( sprintf( __( '"%s" takes initials, such as A.L.', 'cliezoo' ), $label ) );
			}
			return mb_strtoupper( $said );
		}
		return mb_substr( $said, 0, 500 );
	}
}
