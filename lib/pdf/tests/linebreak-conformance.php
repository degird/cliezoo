<?php
/**
 * Runs LineBreakTest.txt against LineBreak: php tests/linebreak-conformance.php <file>
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

// The engine's autoloader refuses to load over the web; this is the command line.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
require dirname( __DIR__ ) . '/autoload.php';

use Cliezoo\Pdf\Text\LineBreak;

$pass = 0;
$fail = 0;
foreach ( file( $argv[1] ) as $line ) {
	$line = trim( explode( '#', $line )[0] );
	if ( '' === $line ) {
		continue;
	}
	$codes = array();
	$want  = array();
	foreach ( preg_split( '/\s+/', $line ) as $token ) {
		if ( '÷' === $token ) {
			$want[] = 1;
		} elseif ( '×' === $token ) {
			$want[] = 0;
		} else {
			$codes[] = hexdec( $token );
		}
	}
	$got = array_map( static fn( int $o ): int => $o > 0 ? 1 : 0, LineBreak::opportunities( $codes ) );
	if ( $got === $want ) {
		++$pass;
	} else {
		++$fail;
		if ( $fail <= 20 ) {
			echo "FAIL $line\n  got  " . implode( ' ', $got ) . "\n  want " . implode( ' ', $want ) . "\n";
		}
	}
}
echo "$pass passed, $fail failed\n";
