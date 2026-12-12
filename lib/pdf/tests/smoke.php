<?php
/**
 * Writes a sample PDF: php tests/smoke.php <out.pdf> [sign]
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

// The engine's autoloader refuses to load over the web; this is the command line.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
require dirname( __DIR__ ) . '/autoload.php';

use Cliezoo\Pdf\Document\Document;
use Cliezoo\Pdf\Sign\Signer;
use Cliezoo\Pdf\Text\Style;

$start = microtime( true );
$doc   = new Document(
	array(
		'title'    => 'Smoke — ধোঁয়া — دخان',
		'language' => 'en',
		'created'  => 1767225600,
	)
);
$page  = $doc->add_page();
$t     = $doc->typesetter;
$base  = Style::make( array( 'size' => 11 ) );
$y     = 50;
$y    += $page->lines( $t->lines( array( array( 'Invoice INV-2026-001', $base->with( array( 'size' => 20, 'bold' => true, 'color' => '#1d4ed8' ) ) ) ), 495 ), 50, $y );
$texts = array(
	'English: The quick brown fox jumps over the lazy dog. Office affluent fjord — £1,234.56.',
	'বাংলা: আমার সোনার বাংলা, আমি তোমায় ভালোবাসি। কৃতজ্ঞতা, স্বাক্ষর, যুক্তরাষ্ট্র, ৳১,২৩৪.৫৬',
	'العربية: بسم الله الرحمن الرحيم. رقم الفاتورة 2026-001 والمبلغ الإجمالي ١٢٣٤٥ ريال.',
	'Mixed: The client (العميل) signed চুক্তি on 12 Oct and paid 1,250.00 USD.',
);
foreach ( $texts as $text ) {
	$y += 8 + $page->lines( $t->lines( array( array( $text, $base ) ), 495, 'justify' ), 50, $y );
}
$y += 8 + $page->lines( $t->lines( array( array( 'هذا نص عربي طويل يجب أن يلتف على عدة أسطر داخل عمود ضيق لاختبار تقسيم الأسطر في الاتجاه من اليمين إلى اليسار.', $base ) ), 200 ), 345, $y );
$y += 8 + $page->lines( $t->lines( array( array( 'Bold ', $base->with( array( 'bold' => true ) ) ), array( 'link', $base->with( array( 'link' => 'https://example.com', 'underline' => true, 'color' => '#2563eb' ) ) ), array( ' and mono: ', $base ), array( 'sha256 3f1a…', $base->with( array( 'family' => 'mono' ) ) ) ), 495 ), 50, $y );
$page->rect( 50, $y + 10, 495, 40, Cliezoo\Pdf\Document\Color::rgb( '#f1f5f9' ), Cliezoo\Pdf\Document\Color::rgb( '#94a3b8' ), 0.5, 6 );
$page->save();
$page->opacity( 0.15 );
$page->rotate( 35, 297, 420 );
$page->lines( $t->lines( array( array( 'DRAFT', $base->with( array( 'size' => 110, 'bold' => true, 'color' => '#dc2626' ) ) ) ), 500, 'center' ), 47, 360 );
$page->restore();

$signer = null;
if ( ( $argv[2] ?? '' ) === 'sign' ) {
	$pair   = Signer::self_signed( array( 'commonName' => 'Test Studio', 'organizationName' => 'Test Studio' ) );
	$signer = ( new Signer( $pair['certificate'], $pair['key'], '', array( 'name' => 'Test Studio', 'reason' => 'Final copy' ) ) )
		->with_stamp( array( 'Digitally signed by Test Studio', 'Reason: Final copy', '2026-10-02 10:00 UTC' ), array( 345, 740, 200, 50 ) );
}
$pdf = $doc->output( $signer );
file_put_contents( $argv[1], $pdf );
fwrite( STDERR, sprintf( "%d bytes in %.1f ms\n", strlen( $pdf ), 1000 * ( microtime( true ) - $start ) ) );
