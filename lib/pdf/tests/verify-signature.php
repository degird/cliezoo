<?php
/**
 * Checks a signed PDF's signature against its byte range:
 * php tests/verify-signature.php <file.pdf> [tamper]
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

$pdf = (string) file_get_contents( $argv[1] );
if ( ( $argv[2] ?? '' ) === 'tamper' ) {
	$at         = strpos( $pdf, 'Cliezoo PDF' );
	$pdf[ $at ] = 'X';
}
if ( 1 !== preg_match( '/\/ByteRange \[0 (\d+) (\d+) (\d+)\]/', $pdf, $m ) ) {
	exit( "no byte range\n" );
}
list( , $a, $b, $c ) = array_map( 'intval', $m );
if ( $b + $c !== strlen( $pdf ) ) {
	exit( "byte range does not cover the file\n" );
}
$data = substr( $pdf, 0, $a ) . substr( $pdf, $b );
$hex  =substr( $pdf, $a + 1, $b - $a - 2 );
$head = hex2bin( substr( $hex, 0, 8 ) );
$size = 0x82 === ord( $head[1] ) ? 4 + unpack( 'n', substr( $head, 2, 2 ) )[1] : 3 + ord( $head[2] );
$der  = hex2bin( substr( $hex, 0, 2 * $size ) );
$dir  = sys_get_temp_dir();
$sig  = tempnam( $dir, 'v' );
$dat  = tempnam( $dir, 'v' );
$out  = tempnam( $dir, 'v' );
file_put_contents( $sig, $der );
file_put_contents( $dat, $data );
// Detached: the input is the signed content, the signature is sigfile.
$ok = openssl_cms_verify( $dat, OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY | OPENSSL_CMS_NOVERIFY, $out, array(), null, null, null, $sig, OPENSSL_ENCODING_DER );
echo $ok ? "signature valid\n" : 'signature INVALID: ' . openssl_error_string() . "\n";
foreach ( array( $sig, $dat, $out ) as $f ) {
	unlink( $f );
}
