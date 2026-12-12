<?php
/**
 * Debug: php tests/inspect.php <font> <script tag> <glyph>
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

// The engine's autoloader refuses to load over the web; this is the command line.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
require dirname( __DIR__ ) . '/autoload.php';

use Cliezoo\Pdf\Font\TrueType;
use Cliezoo\Pdf\OpenType\Layout;

$font   = TrueType::from_file( $argv[1] );
$layout = new Layout( $font );
$glyph  = (int) $argv[3];
echo 'class ', $layout->glyph_class( $glyph ), ' markclass ', $layout->mark_class( $glyph ), ' adv ', $font->advance( $glyph ), "\n";
foreach ( array( 'GSUB', 'GPOS' ) as $table ) {
	echo $table, ' scripts: ', implode( ',', $layout->scripts( $table ) ), "\n";
	foreach ( $layout->features( $table, array( $argv[2] ) ) as $tag => $lookups ) {
		echo '  ', $tag, ': ', implode( ',', $lookups ), "\n";
		if ( 'GPOS' === $table ) {
			foreach ( $lookups as $index ) {
				list( $type, $flag, $set, $subs ) = $layout->lookup( $table, $index );
				$covered = array();
				foreach ( $subs as $sub ) {
					if ( ! in_array( $type, array( 1, 2, 3, 4, 5, 6 ), true ) ) {
						continue;
					}
					$cov = $layout->coverage( $sub + $layout->r->u16( $sub + 2 ) );
					if ( isset( $cov[ $glyph ] ) ) {
						$covered[] = $sub;
					}
					if ( in_array( $type, array( 4, 5, 6 ), true ) ) {
						$cov2 = $layout->coverage( $sub + $layout->r->u16( $sub + 4 ) );
						if ( isset( $cov2[ $glyph ] ) ) {
							$covered[] = 'base:' . $sub;
						}
					}
				}
				echo '    lookup ', $index, ' type ', $type, ' flag ', dechex( $flag ), ' set ', $set, ' covers: ', implode( ' ', $covered ), "\n";
			}
		}
	}
}
