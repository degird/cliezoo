<?php
/**
 * Prints how the engine shapes a text, for comparing with HarfBuzz:
 * php tests/shape.php <font.ttf> <script> <rtl 0|1> <text>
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
use Cliezoo\Pdf\OpenType\Engine;
use Cliezoo\Pdf\Shaping\Face;
use Cliezoo\Pdf\Shaping\Run;
use Cliezoo\Pdf\Shaping\Shaper;
use Cliezoo\Pdf\Text\Unicode;

$face   = new Face( TrueType::from_file( $argv[1] ) );
$rtl    = '1' === $argv[3];
$codes  = Unicode::code_points( $argv[4] );
$shaper = Shaper::for_script( $argv[2] );
if ( getenv( 'TRACE' ) ) {
	Engine::$trace = static function ( $table, $lookup, $at, $glyph ) {
		fwrite( STDERR, "$table $lookup @$at g$glyph
" );
	};
}
// Words one at a time, as the layout shapes them, joined by spaces.
$glyphs = $shaper->shape( $face, $codes, 0, $rtl );
$run    = Run::resolve( $glyphs, $rtl );
echo json_encode(
	array(
		'glyphs' => array_map( static fn( array $g ): array => array( $g[0], $g[1], $g[2], $g[3] ), $run->glyphs ),
		'width'  => $run->width,
	)
), "\n";
if ( getenv( 'TRACE' ) ) {
	foreach ( $glyphs as $i => $g ) {
		fwrite( STDERR, "#$i g{$g->id} lig{$g->ligature} comp{$g->component} at{$g->attach} adv{$g->x_advance} xo{$g->x_offset}\n" );
	}
}
