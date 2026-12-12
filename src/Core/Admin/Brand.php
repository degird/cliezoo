<?php
/**
 * The Cliezoo mark, in one place.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Core\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The app icon of the logo masters (assets/logo/svg/cliezoo-icon.svg at
 * the root of the repository): a white C with a spark in its opening, on
 * a rounded Cliezoo Blue tile. The Welcome page shows it, and so does the
 * header Cliezoo Pro puts over its licence screens.
 */
final class Brand {

	/**
	 * Cliezoo Blue.
	 */
	public const BLUE = '#0458FB';

	/**
	 * The C, an open arc stroked 13 wide (in the mark's 80 × 80 box).
	 */
	public const C_PATH = 'M63.8 30.2A28 28 0 1 0 63.8 69.8';

	/**
	 * The four-point spark in the C's opening.
	 */
	public const SPARK_PATH = 'M76 37C78.6 45.06 80.94 47.4 89 50C80.94 52.6 78.6 54.94 76 63C73.4 54.94 71.06 52.6 63 50C71.06 47.4 73.4 45.06 76 37Z';

	/**
	 * The mark as inline SVG: decoration, so it is hidden from screen
	 * readers (the name is always written beside it).
	 *
	 * @param int    $size Width and height in px.
	 * @param string $css  CSS class.
	 * @return string
	 */
	public static function mark( int $size, string $css = '' ): string {
		return '<svg' . ( '' !== $css ? ' class="' . esc_attr( $css ) . '"' : '' ) . ' width="' . $size . '" height="' . $size . '" viewBox="0 0 100 100" aria-hidden="true" focusable="false">'
			. '<rect width="100" height="100" rx="23" fill="' . self::BLUE . '"/>'
			. '<g transform="translate(50 50) scale(.72) translate(-49.25 -50)">'
			. '<path d="' . self::C_PATH . '" fill="none" stroke="#fff" stroke-width="13" stroke-linecap="round"/>'
			. '<path d="' . self::SPARK_PATH . '" fill="#fff"/>'
			. '</g></svg>';
	}
}
