<?php
/**
 * Shaping for Arabic (and the scripts that join the same way).
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Shaping;

use Cliezoo\Pdf\OpenType\Glyph;
use Cliezoo\Pdf\Text\Unicode;

/**
 * Each letter takes the form its neighbours ask for — isolated, initial,
 * medial or final — by its Joining_Type, skipping transparent marks
 * (Unicode §9.2). The forms are features applied one stage at a time,
 * then required ligatures (lam-alef), contextual alternates, standard
 * ligatures, then cursive attachment, kerning and marks.
 */
final class ArabicShaper extends Shaper {

	/**
	 * {@inheritDoc}
	 */
	protected function scripts(): array {
		return array( 'arab' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function gsub(): array {
		return array(
			array( 'ccmp', 'locl' ),
			array( 'isol' ),
			array( 'fina' ),
			array( 'medi' ),
			array( 'init' ),
			array( 'rlig', 'calt' ),
			array( 'liga', 'clig', 'mset' ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function gpos(): array {
		return array( array( 'curs', 'kern', 'mark', 'mkmk' ) );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function global_features(): array {
		return array( 'ccmp', 'locl', 'rlig', 'calt', 'liga', 'clig', 'mset', 'curs', 'kern', 'mark', 'mkmk' );
	}

	/**
	 * Gives each letter its form's feature bit.
	 *
	 * @param Face              $face   The font.
	 * @param Plan              $plan   Plan.
	 * @param array<int, Glyph> $buffer Glyphs.
	 * @return array<int, Glyph>
	 */
	protected function setup( Face $face, Plan $plan, array $buffer ): array {
		$forms = self::forms( array_map( static fn( Glyph $g ): int => $g->code, $buffer ) );
		foreach ( $buffer as $n => $glyph ) {
			if ( '' !== $forms[ $n ] ) {
				$glyph->mask |= $plan->bit( $forms[ $n ] );
			}
		}
		return $buffer;
	}

	/**
	 * The form each character takes: isol, init, medi, fina, or '' for a
	 * character that does not join (or is transparent).
	 *
	 * @param array<int, int> $codes Code points, logical order.
	 * @return array<int, string>
	 */
	public static function forms( array $codes ): array {
		$forms = array_fill( 0, count( $codes ), '' );
		$prev  = -1;
		$type  = 'U';
		foreach ( $codes as $n => $code ) {
			$join = Unicode::joining( $code );
			if ( 'T' === $join ) {
				continue;
			}
			// A join-causing character (tatweel) joins and takes forms like a
			// dual-joining letter; ZWJ joins too but has no glyph to change.
			$shaped     = 0x200D !== $code;
			$joins_back = in_array( $join, array( 'R', 'D', 'C' ), true ) && in_array( $type, array( 'L', 'D', 'C' ), true );
			if ( $joins_back ) {
				if ( $prev >= 0 ) {
					$forms[ $prev ] = 'fina' === $forms[ $prev ] ? 'medi' : ( 'isol' === $forms[ $prev ] ? 'init' : $forms[ $prev ] );
				}
				$forms[ $n ] = $shaped && in_array( $join, array( 'R', 'D', 'C' ), true ) ? 'fina' : '';
			} else {
				$forms[ $n ] = $shaped && in_array( $join, array( 'R', 'D', 'L', 'C' ), true ) ? 'isol' : '';
			}
			$prev = $n;
			$type = $join;
		}
		return $forms;
	}
}
