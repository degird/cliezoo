<?php
/**
 * Prints a PDF's objects with streams inflated (for debugging):
 * php tests/dump.php <file.pdf> [pattern]
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

$pdf = (string) file_get_contents( $argv[1] );
preg_match_all( '/(\d+) 0 obj\n(.*?)\nendobj/s', $pdf, $m, PREG_SET_ORDER );
foreach ( $m as $obj ) {
	$body = $obj[2];
	if ( preg_match( '/^(.*?)\nstream\n(.*)\nendstream$/s', $body, $s ) ) {
		$data = str_contains( $s[1], '/FlateDecode' ) ? (string) @gzuncompress( $s[2] ) : $s[2];
		$body = $s[1] . "\nstream(" . strlen( $data ) . ")\n" . ( preg_match( '/[^\x09\x0A\x0D\x20-\x7E]/', substr( $data, 0, 200 ) ) ? '<binary>' : $data );
	}
	if ( ! isset( $argv[2] ) || str_contains( $body, $argv[2] ) ) {
		echo $obj[1], ': ', substr( $body, 0, 3000 ), "\n";
	}
}
