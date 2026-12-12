<?php
/**
 * Shapes a batch of cases for comparison with HarfBuzz:
 * php tests/shape-batch.php <cases.json>   (cases: [{font, script, rtl, text}])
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
use Cliezoo\Pdf\Shaping\Face;
use Cliezoo\Pdf\Shaping\Run;
use Cliezoo\Pdf\Shaping\Shaper;
use Cliezoo\Pdf\Text\Unicode;

$cases = json_decode( (string) file_get_contents( $argv[1] ), true );
$faces = array();
$out   = array();
$start = microtime( true );
foreach ( $cases as $case ) {
	$path            = dirname( __DIR__ ) . '/fonts/' . $case['font'];
	$faces[ $path ] ??= new Face( TrueType::from_file( $path ) );
	$glyphs          = Shaper::for_script( $case['script'] )->shape( $faces[ $path ], Unicode::code_points( $case['text'] ), 0, (bool) $case['rtl'] );
	$run             = Run::resolve( $glyphs, (bool) $case['rtl'] );
	$out[]           = array(
		'glyphs' => array_map( static fn( array $g ): array => array( $g[0], $g[1], $g[2] ), $run->glyphs ),
		'width'  => $run->width,
	);
}
fwrite( STDERR, sprintf( "shaped %d cases in %.1f ms\n", count( $cases ), 1000 * ( microtime( true ) - $start ) ) );
echo json_encode( $out );
