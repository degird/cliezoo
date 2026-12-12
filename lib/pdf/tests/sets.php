<?php
// The engine's autoloader refuses to load over the web; this is the command line.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
require dirname( __DIR__ ) . '/autoload.php';
$font   = Cliezoo\Pdf\Font\TrueType::from_file( $argv[1] );
$layout = new Cliezoo\Pdf\OpenType\Layout( $font );
foreach ( array_slice( $argv, 3 ) as $g ) {
	echo $g, ' in set ', $argv[2], ': ', $layout->in_mark_set( (int) $argv[2], (int) $g ) ? 'yes' : 'no', "\n";
}
$l = $layout->lookup( 'GPOS', 225 );
echo 'lookup 225 type ', $l[0], ' flag ', $l[1], ' set ', $l[2], ' subs ', count( $l[3] ), "\n";
$r = $layout->r;
foreach ( $l[3] as $sub ) {
	$m1 = $layout->coverage( $sub + $r->u16( $sub + 2 ) );
	$m2 = $layout->coverage( $sub + $r->u16( $sub + 4 ) );
	echo 'mark1 has 320: ', isset( $m1[320] ) ? 'y' : 'n', ' mark2 has 305: ', isset( $m2[305] ) ? 'y' : 'n', ' classes ', $r->u16( $sub + 6 ), "\n";
}
