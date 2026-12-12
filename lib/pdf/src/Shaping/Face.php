<?php
/**
 * A font ready to shape with: its tables, its lookup engine, and the
 * feature plans already worked out.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Shaping;

use Cliezoo\Pdf\Font\TrueType;
use Cliezoo\Pdf\OpenType\Engine;
use Cliezoo\Pdf\OpenType\Glyph;
use Cliezoo\Pdf\OpenType\Layout;

/**
 * A plan is a list of stages; each stage is GSUB or GPOS lookups with the
 * feature bits that may run them. Features are given bits in the order a
 * plan names them; a glyph runs a lookup when its mask shares a bit.
 */
final class Face {

	/**
	 * The font.
	 *
	 * @var TrueType
	 */
	public TrueType $font;

	/**
	 * Its layout tables.
	 *
	 * @var Layout
	 */
	public Layout $layout;

	/**
	 * Its lookup engine.
	 *
	 * @var Engine
	 */
	public Engine $engine;

	/**
	 * Plans made: key => plan.
	 *
	 * @var array<string, Plan>
	 */
	private array $plans = array();

	/**
	 * Constructor.
	 *
	 * @param TrueType $font The font.
	 */
	public function __construct( TrueType $font ) {
		$this->font   = $font;
		$this->layout = new Layout( $font );
		$this->engine = new Engine( $this->layout );
	}

	/**
	 * A plan: stages of feature tags for GSUB and for GPOS, resolved to
	 * lookups for the first script tag the font has.
	 *
	 * @param array<int, string>             $scripts Script tags, most wanted first.
	 * @param array<int, array<int, string>> $gsub    Stages of GSUB features.
	 * @param array<int, array<int, string>> $gpos    Stages of GPOS features.
	 * @param string                         $language Language tag, or ''.
	 * @return Plan
	 */
	public function plan( array $scripts, array $gsub, array $gpos, string $language = '' ): Plan {
		$key = implode( ',', $scripts ) . '|' . json_encode( $gsub ) . '|' . json_encode( $gpos ) . '|' . $language;
		if ( isset( $this->plans[ $key ] ) ) {
			return $this->plans[ $key ];
		}
		$plan = new Plan();
		$bit  = 1;
		foreach ( array_merge( $gsub, $gpos ) as $stage ) {
			foreach ( $stage as $tag ) {
				if ( ! isset( $plan->bits[ $tag ] ) && $bit < ( 1 << 30 ) ) {
					$plan->bits[ $tag ] = $bit;
					$bit              <<= 1;
				}
			}
		}
		foreach ( array(
			'GSUB' => $gsub,
			'GPOS' => $gpos,
		) as $table => $stages ) {
			$features = $this->layout->features( $table, $scripts, $language );
			foreach ( $stages as $stage ) {
				$lookups = array();
				foreach ( $stage as $tag ) {
					foreach ( $features[ $tag ] ?? array() as $index ) {
						$lookups[ $index ] = ( $lookups[ $index ] ?? 0 ) | $plan->bits[ $tag ];
					}
				}
				$plan->stages[ $table ][] = $lookups;
			}
			$plan->has[ $table ] = array_keys( $features );
		}
		$this->plans[ $key ] = $plan;
		return $plan;
	}

	/**
	 * Whether a feature would change a sequence of glyphs (the Indic
	 * shaper asks this of halant + consonant to find below-base forms).
	 *
	 * @param Plan            $plan   Plan.
	 * @param string          $tag    Feature.
	 * @param array<int, int> $glyphs Glyph ids.
	 * @return bool
	 */
	public function would_substitute( Plan $plan, string $tag, array $glyphs ): bool {
		$bit = $plan->bits[ $tag ] ?? 0;
		if ( ! $bit ) {
			return false;
		}
		$buffer = array();
		foreach ( $glyphs as $n => $id ) {
			$glyph       = new Glyph( $id, $n, 0 );
			$glyph->mask = $bit;
			$buffer[]    = $glyph;
		}
		foreach ( $plan->stages['GSUB'] ?? array() as $stage ) {
			$only = array_filter( $stage, static fn( int $mask ): bool => (bool) ( $mask & $bit ) );
			if ( ! $only ) {
				continue;
			}
			$out = $this->engine->substitute( $buffer, $only );
			if ( count( $out ) !== count( $glyphs ) ) {
				return true;
			}
			foreach ( $out as $n => $glyph ) {
				if ( $glyph->id !== $glyphs[ $n ] ) {
					return true;
				}
			}
		}
		return false;
	}
}
