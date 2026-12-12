<?php
/**
 * Which lookups run, in which stages, for which feature bits.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Shaping;

/**
 * Plain data a Face makes.
 */
final class Plan {

	/**
	 * Feature tag => its bit.
	 *
	 * @var array<string, int>
	 */
	public array $bits = array();

	/**
	 * GSUB and GPOS stages: lookup index => mask of the features using it.
	 *
	 * @var array<string, array<int, array<int, int>>>
	 */
	public array $stages = array(
		'GSUB' => array(),
		'GPOS' => array(),
	);

	/**
	 * The features each table has for the script.
	 *
	 * @var array<string, array<int, string>>
	 */
	public array $has = array(
		'GSUB' => array(),
		'GPOS' => array(),
	);

	/**
	 * A feature's bit, or 0.
	 *
	 * @param string $tag Feature.
	 * @return int
	 */
	public function bit( string $tag ): int {
		return $this->bits[ $tag ] ?? 0;
	}
}
