<?php
/**
 * Writes a multi-page sample through Flow: php tests/flow-smoke.php <out.pdf>
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

// The engine's autoloader refuses to load over the web; this is the command line.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
require dirname( __DIR__ ) . '/autoload.php';

use Cliezoo\Pdf\Document\Color;
use Cliezoo\Pdf\Document\Document;
use Cliezoo\Pdf\Document\Page;
use Cliezoo\Pdf\Layout\Flow;

$start = microtime( true );
$doc   = new Document( array( 'title' => 'Flow sample', 'created' => 1767225600 ) );
$flow  = new Flow(
	$doc,
	array(
		'size'          => 'A4',
		'header_height' => 20,
		'footer_height' => 20,
		'watermark'     => 'DRAFT',
		'style'         => array( 'size' => 10 ),
		'header'        => static function ( Page $page, int $n, int $total, Flow $flow ): void {
			$flow->place( $page, 'Studio Name · INV-2026-001', 50, 30, $page->width - 100, array( 'style' => array( 'size' => 8, 'color' => '#64748b' ) ) );
		},
		'footer'        => static function ( Page $page, int $n, int $total, Flow $flow ): void {
			$flow->place( $page, "Page $n of $total", 50, $page->height - 40, $page->width - 100, array( 'align' => 'end', 'style' => array( 'size' => 8, 'color' => '#64748b' ) ) );
		},
	)
);
$flow->heading( 'Invoice INV-2026-001' );
$flow->table(
	array( array( 'width' => '50%' ), array( 'width' => '50%' ) ),
	array(
		array(
			array( 'text' => array( array( "Billed to\n", array( 'bold' => true, 'size' => 8, 'color' => '#64748b' ) ), "Ada Lovelace\nআমার কোম্পানি লিমিটেড\nشركة المثال\n12 Analytical Row, London" ) ),
			array( 'text' => array( array( "From\n", array( 'bold' => true, 'size' => 8, 'color' => '#64748b' ) ), "Studio Name\n1 Market Street\nDhaka 1207" ), 'align' => 'end' ),
		),
	),
	array( 'border' => null, 'padding' => 0, 'after' => 16 )
);
$rows = array( array( 'Description', 'Qty', 'Price', 'Amount' ) );
for ( $i = 1; $i <= 60; $i++ ) {
	$rows[] = array( "Line item $i — design work, revisions and a longer description that wraps onto a second line when it is long enough", '1.5', '£120.00', '£180.00' );
}
$rows[] = array( array( 'text' => 'Total', 'span' => 3, 'align' => 'end', 'style' => array( 'bold' => true ) ), array( 'text' => '£10,800.00', 'style' => array( 'bold' => true ) ) );
$flow->table(
	array( array( 'width' => '*' ), array( 'width' => 40, 'align' => 'end' ), array( 'width' => 70, 'align' => 'end' ), array( 'width' => 80, 'align' => 'end' ) ),
	$rows,
	array( 'header' => 1, 'header_fill' => '#eef2ff', 'stripe' => '#f8fafc' )
);
$flow->heading( 'Terms', 2 );
$flow->items( array( 'Payment is due within 14 days.', 'বিলম্বে পরিশোধে মাসিক ২% চার্জ প্রযোজ্য।', 'يرجى ذكر رقم الفاتورة عند الدفع.' ), true );
$flow->rule();
$flow->text( str_repeat( 'A long paragraph of terms that keeps going so the flow has to continue it across a page boundary. ', 40 ), array( 'align' => 'justify' ) );
$flow->finish();

$rtl = new Flow( $doc, array( 'direction' => 'rtl', 'style' => array( 'size' => 11 ) ) );
$rtl->heading( 'فاتورة رقم ٢٠٢٦-٠٠١' );
$rtl->table(
	array( array( 'width' => '*' ), array( 'width' => 60, 'align' => 'end' ), array( 'width' => 90, 'align' => 'end' ) ),
	array( array( 'الوصف', 'الكمية', 'المبلغ' ), array( 'تصميم الشعار', '١', '٥٠٠ ر.س' ), array( 'Website (English)', '2', '1,000 SAR' ) ),
	array( 'header' => 1, 'header_fill' => Color::rgb( '#ecfdf5' ), 'lines' => 'all' )
);
$rtl->items( array( 'الدفع خلال ١٤ يومًا.', 'شكرًا لتعاملكم معنا.' ) );
$rtl->finish();

$pdf = $doc->output();
file_put_contents( $argv[1], $pdf );
fwrite( STDERR, sprintf( "%d pages, %d bytes in %.1f ms, peak %.1f MB\n", count( $doc->pages() ), strlen( $pdf ), 1000 * ( microtime( true ) - $start ), memory_get_peak_usage() / 1048576 ) );
