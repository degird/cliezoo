<?php
/**
 * Runs BidiCharacterTest.txt against Bidi: php tests/bidi-conformance.php <file>
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

// The engine's autoloader refuses to load over the web; this is the command line.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
require dirname( __DIR__ ) . '/autoload.php';

use Cliezoo\Pdf\Text\Bidi;

$pass = 0;
$fail = 0;
foreach ( file( $argv[1] ) as $line ) {
	$line = trim( $line );
	if ( '' === $line || '#' === $line[0] ) {
		continue;
	}
	list( $hex, $dir, , $want_levels, $want_order ) = explode( ';', $line );
	$codes = array_map( 'hexdec', explode( ' ', $hex ) );
	$base  = 2 === (int) $dir ? null : (int) $dir;
	$got   = Bidi::levels( $codes, $base );
	$want  = explode( ' ', $want_levels );
	$ok    = true;
	$line_levels = array();
	foreach ( $want as $i => $w ) {
		if ( 'x' === $w ) {
			continue;
		}
		$line_levels[ $i ] = $got[ $i ];
		if ( (int) $w !== $got[ $i ] ) {
			$ok = false;
		}
	}
	if ( $ok ) {
		$order = array_map( static fn( int $k ): int => array_keys( $line_levels )[ $k ], Bidi::reorder( array_values( $line_levels ) ) );
		$ok    = implode( ' ', $order ) === trim( $want_order );
	}
	if ( $ok ) {
		++$pass;
	} else {
		++$fail;
		if ( $fail <= 15 ) {
			echo "FAIL $line\n  got " . implode( ' ', $got ) . "\n";
		}
	}
}
echo "$pass passed, $fail failed\n";
