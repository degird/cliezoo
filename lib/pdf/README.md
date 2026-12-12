# Cliezoo PDF

A PDF writer in plain PHP 8.1 with no dependencies. It covers what business
documents need: Unicode text in any direction, Bengali, Arabic and Latin
shaping, tables over many pages, pictures, links and digital signatures. It
does not use WordPress, mbstring or intl, and it can be copied into another
project as this one folder.

```php
require 'lib/pdf/autoload.php';

use Cliezoo\Pdf\Document\Document;
use Cliezoo\Pdf\Layout\Flow;

$doc  = new Document( [ 'title' => 'Invoice', 'language' => 'en' ] );
$flow = new Flow( $doc, [ 'size' => 'A4', 'style' => [ 'size' => 10 ] ] );
$flow->heading( 'Invoice INV-001' );
$flow->text( 'আমার সোনার বাংলা — مرحبا — hello' );
$flow->table( [ [ 'width' => '*' ], [ 'width' => 80, 'align' => 'end' ] ],
	[ [ 'Item', 'Amount' ], [ 'Design', '£120.00' ] ], [ 'header' => 1 ] );
$flow->finish();
file_put_contents( 'out.pdf', $doc->output() );
```

## Layers

| Folder | What it does |
|---|---|
| `Font/` | Reads TrueType fonts (bounds-checked), subsets them, and embeds them as Type 0 / CIDFontType2 fonts with Identity-H encoding and a ToUnicode map. `FontSet` holds families and picks the font that has each character. |
| `OpenType/` | GSUB and GPOS: every lookup type, lookup flags, mark filtering sets, contextual and chaining lookups. |
| `Shaping/` | The default, Arabic (joining forms) and Indic (Bengali and the bng2 model) shapers. They match HarfBuzz on the bundled fonts. |
| `Text/` | The Unicode bidirectional algorithm (UAX #9), line breaking (UAX #14), the Unicode tables, and the `Typesetter` that turns styled text into lines. |
| `Document/` | Pages (text, shapes, pictures, links, opacity, rotation) and the document, which writes the file and signs it. |
| `Layout/Flow` | Paragraphs, headings, lists, tables, pictures and rules, flowed over pages, with headers, footers and a watermark. |
| `Image/` | JPEG (passed through) and PNG (predictors, palettes, transparency, Adam7). |
| `Sign/` | Detached CMS signatures (adbe.pkcs7.detached, SHA-256) through PHP's openssl extension, with an optional visible stamp. |
| `Writer/` | PDF syntax, objects, streams and the cross-reference table. |

## Correctness

- Bidi passes all 91,707 cases of Unicode 15.1 `BidiCharacterTest.txt`.
- Line breaking passes all 10,274 cases of `LineBreakTest.txt`.
- Shaping matches HarfBuzz 8 glyph for glyph and position for position on
  270 Bengali, Arabic, Latin, Cyrillic and Greek cases.

The project's PHPUnit suite keeps samples of all three (`tests/php/Unit/Pdf*Test.php`).
`tests/` here holds the tools that run the full files.

## Limits

Every input is bounded, so a hostile font, picture or text costs a known amount:

- fonts up to 32 MB with at most 200 tables; layout tables have work budgets
- pictures up to 20 MB and 25 million pixels; PNGs that must be decoded in
  PHP (alpha, transparent palettes, interlacing) up to 8 million pixels.
  Compressed data is inflated in bounded chunks and checked against the size it
  should have.
- one typesetting call takes up to 1,000,000 characters; a document has up to
  5,000 pages
- links can only be `http`, `https` or `mailto`; nothing a reader would run

## Fonts

Noto Sans, Noto Sans Bengali, Noto Naskh Arabic (each regular and bold) and
Noto Sans Mono are bundled under the SIL Open Font License (`fonts/OFL.txt`).
Any TrueType font can be added with `FontSet::add_family()`. Fonts with
PostScript (CFF) outlines are refused.

## Unicode tables

`data/*.php` is generated from the Unicode Character Database 15.1:

    node tools/scripts/pdf-unicode.mjs <directory with the UCD files>
