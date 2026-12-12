<?php
/**
 * Shaping for the Indic scripts: Bengali, Devanagari and their kin.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Shaping;

use Cliezoo\Pdf\OpenType\Glyph;
use Cliezoo\Pdf\Text\Unicode;

/**
 * The OpenType Indic model ("v2" script tags such as bng2), as Microsoft's
 * script development specifications describe it and HarfBuzz implements
 * it: characters are grouped into syllables; a syllable's base consonant
 * is found (from the end, past consonants the font gives below- or
 * post-base forms); Ra + halant at its start becomes reph; pre-base vowel
 * signs move in front; each part gets the features its position asks for;
 * the basic features run one at a time; and after them reph and pre-base
 * signs move to where they are drawn.
 */
final class IndicShaper extends Shaper {

	// Categories.
	private const X  = 0;  // Other.
	private const C  = 1;  // Consonant.
	private const V  = 2;  // Independent vowel.
	private const N  = 3;  // Nukta.
	private const H  = 4;  // Halant (virama).
	private const M  = 5;  // Dependent vowel sign (matra).
	private const SM = 6;  // Syllable modifier (bindu, visarga).
	private const J  = 7;  // ZWJ.
	private const K  = 8;  // ZWNJ.
	private const P  = 9;  // Placeholder (dotted circle, no-break space).
	private const RA = 10; // The consonant that becomes reph.

	// Positions in a syllable.
	private const POS_REPH        = 1;
	private const POS_PRE_M       = 2;
	private const POS_PRE_C       = 3;
	private const POS_BASE_C      = 4;
	private const POS_AFTER_MAIN  = 5;
	private const POS_ABOVE_C     = 6;
	private const POS_BELOW_C     = 8;
	private const POS_AFTER_SUB   = 9;
	private const POS_BEFORE_POST = 10;
	private const POS_POST_C      = 11;
	private const POS_AFTER_POST  = 12;
	private const POS_SMVD        = 14;

	/**
	 * Script => [v2 tag, v1 tag, the Ra].
	 */
	private const SCRIPTS = array(
		'Bengali'    => array( 'bng2', 'beng', array( 0x09B0, 0x09F0 ) ),
		'Devanagari' => array( 'dev2', 'deva', array( 0x0930 ) ),
		'Gujarati'   => array( 'gjr2', 'gujr', array( 0x0AB0 ) ),
		'Gurmukhi'   => array( 'gur2', 'guru', array() ),
		'Kannada'    => array( 'knd2', 'knda', array( 0x0CB0 ) ),
		'Malayalam'  => array( 'mlm2', 'mlym', array( 0x0D30 ) ),
		'Oriya'      => array( 'ory2', 'orya', array( 0x0B30 ) ),
		'Tamil'      => array( 'tml2', 'taml', array() ),
		'Telugu'     => array( 'tel2', 'telu', array( 0x0C30 ) ),
	);

	/**
	 * Split vowel signs, decomposed (canonical decompositions).
	 */
	private const SPLIT = array(
		0x09CB => array( 0x09C7, 0x09BE ),
		0x09CC => array( 0x09C7, 0x09D7 ),
		0x0B48 => array( 0x0B47, 0x0B56 ),
		0x0B4B => array( 0x0B47, 0x0B3E ),
		0x0B4C => array( 0x0B47, 0x0B57 ),
		0x0BCA => array( 0x0BC6, 0x0BBE ),
		0x0BCB => array( 0x0BC7, 0x0BBE ),
		0x0BCC => array( 0x0BC6, 0x0BD7 ),
		0x0C48 => array( 0x0C46, 0x0C56 ),
		0x0CC0 => array( 0x0CBF, 0x0CD5 ),
		0x0CC7 => array( 0x0CC6, 0x0CD5 ),
		0x0CC8 => array( 0x0CC6, 0x0CD6 ),
		0x0CCA => array( 0x0CC6, 0x0CC2 ),
		0x0CCB => array( 0x0CC6, 0x0CC2, 0x0CD5 ),
		0x0D4A => array( 0x0D46, 0x0D3E ),
		0x0D4B => array( 0x0D47, 0x0D3E ),
		0x0D4C => array( 0x0D46, 0x0D57 ),
	);

	/**
	 * The basic features, one stage each, in order.
	 */
	private const BASIC = array( 'nukt', 'akhn', 'rphf', 'rkrf', 'pref', 'blwf', 'abvf', 'half', 'pstf', 'vatu', 'cjct' );

	/**
	 * The script.
	 *
	 * @var string
	 */
	private string $script;

	/**
	 * Consonant positions already asked of a font: font name + glyph => position.
	 *
	 * @var array<string, int>
	 */
	private array $consonants = array();

	/**
	 * Constructor.
	 *
	 * @param string $script Script name.
	 */
	public function __construct( string $script ) {
		$this->script = isset( self::SCRIPTS[ $script ] ) ? $script : 'Devanagari';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function scripts(): array {
		return array( self::SCRIPTS[ $this->script ][0], self::SCRIPTS[ $this->script ][1] );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function gsub(): array {
		$stages = array( array( 'locl', 'ccmp' ) );
		foreach ( self::BASIC as $tag ) {
			$stages[] = array( $tag );
		}
		$stages[] = array( 'init', 'pres', 'abvs', 'blws', 'psts', 'haln' );
		$stages[] = array( 'calt', 'clig', 'rlig', 'liga' );
		return $stages;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function gpos(): array {
		return array( array( 'kern', 'dist', 'abvm', 'blwm', 'mark', 'mkmk' ) );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function global_features(): array {
		return array( 'locl', 'ccmp', 'nukt', 'akhn', 'rkrf', 'vatu', 'cjct', 'pres', 'abvs', 'blws', 'psts', 'haln', 'calt', 'clig', 'rlig', 'liga', 'kern', 'dist', 'abvm', 'blwm', 'mark', 'mkmk' );
	}

	/**
	 * Characters to glyphs, split vowels decomposed (both halves keep the
	 * character's cluster).
	 *
	 * @param Face            $face  The font.
	 * @param array<int, int> $codes Code points.
	 * @param int             $first First cluster.
	 * @param bool            $rtl   Right to left (never, for these).
	 * @return array<int, Glyph>
	 */
	protected function map( Face $face, array $codes, int $first, bool $rtl ): array {
		$buffer = array();
		foreach ( $codes as $n => $code ) {
			$parts = self::SPLIT[ $code ] ?? array( $code );
			foreach ( $parts as $part ) {
				$glyph           = new Glyph( $face->font->glyph( $part ), $first + $n, $part );
				$glyph->mark     = Unicode::is_mark( $part );
				$glyph->category = $this->category( $part );
				$buffer[]        = $glyph;
			}
		}
		return $buffer;
	}

	/**
	 * A character's category for the syllable grammar.
	 *
	 * @param int $code Code point.
	 * @return int
	 */
	private function category( int $code ): int {
		if ( 0x200D === $code ) {
			return self::J;
		}
		if ( 0x200C === $code ) {
			return self::K;
		}
		if ( 0x25CC === $code || 0x00A0 === $code ) {
			return self::P;
		}
		if ( in_array( $code, self::SCRIPTS[ $this->script ][2], true ) ) {
			return self::RA;
		}
		switch ( Unicode::indic_syllabic( $code ) ) {
			case 'Consonant':
			case 'Consonant_Dead':
			case 'Consonant_Head_Letter':
			case 'Consonant_Initial_Postfixed':
			case 'Consonant_Killer':
			case 'Consonant_Medial':
			case 'Consonant_Preceding_Repha':
			case 'Consonant_Prefixed':
			case 'Consonant_Subjoined':
			case 'Consonant_Succeeding_Repha':
			case 'Consonant_With_Stacker':
				return self::C;
			case 'Consonant_Placeholder':
				return self::P;
			case 'Vowel_Independent':
				return self::V;
			case 'Vowel_Dependent':
				return self::M;
			case 'Nukta':
				return self::N;
			case 'Virama':
			case 'Invisible_Stacker':
				return self::H;
			case 'Bindu':
			case 'Visarga':
			case 'Cantillation_Mark':
			case 'Syllable_Modifier':
			case 'Gemination_Mark':
			case 'Tone_Mark':
				return self::SM;
		}
		return self::X;
	}

	/**
	 * Finds syllables, inserts dotted circles in broken ones, reorders
	 * each, and gives every glyph the features its position asks for.
	 *
	 * @param Face              $face   The font.
	 * @param Plan              $plan   Plan.
	 * @param array<int, Glyph> $buffer Glyphs.
	 * @return array<int, Glyph>
	 */
	protected function setup( Face $face, Plan $plan, array $buffer ): array {
		$letters = '';
		foreach ( $buffer as $glyph ) {
			$letters .= 'XCVNHMSJKPR'[ $glyph->category ];
		}
		$c         = '[CPR]N?';
		$h         = '(?:[JK]?H[JK]?)';
		$consonant = "/\\G(?:{$c}{$h})*{$c}(?:{$h}|J)?(?:N?M)*N?H?S*/";
		$vowel     = "/\\GVN?(?:{$h}{$c})*{$h}?(?:N?M)*N?H?S*/";
		$broken    = '/\G(?:N?M|N|H|S)+/';
		$out       = array();
		$at        = 0;
		$syllable  = 0;
		$length    = strlen( $letters );
		$dotted    = $face->font->glyph( 0x25CC );
		while ( $at < $length ) {
			++$syllable;
			$kind = 'other';
			if ( preg_match( $consonant, $letters, $m, 0, $at ) ) {
				$kind = 'consonant';
			} elseif ( preg_match( $vowel, $letters, $m, 0, $at ) ) {
				$kind = 'vowel';
			} elseif ( preg_match( $broken, $letters, $m, 0, $at ) ) {
				$kind = 'broken';
			} else {
				$m = array( $letters[ $at ] );
			}
			$part = array_slice( $buffer, $at, strlen( $m[0] ) );
			$at  += strlen( $m[0] );
			if ( 'broken' === $kind && $dotted ) {
				// A vowel sign with nothing to sit on sits on a dotted circle.
				$circle           = new Glyph( $dotted, $part[0]->cluster, 0x25CC );
				$circle->category = self::P;
				$circle->mask     = $part[0]->mask;
				array_unshift( $part, $circle );
				$kind = 'consonant';
			}
			foreach ( $part as $glyph ) {
				$glyph->syllable = $syllable;
			}
			if ( 'consonant' === $kind || 'vowel' === $kind ) {
				$part = $this->initial_reorder( $face, $plan, $part, 'vowel' === $kind );
			}
			foreach ( $part as $glyph ) {
				$out[] = $glyph;
			}
		}
		return $out;
	}

	/**
	 * Where a consonant after the base goes: below, after, or it is a base.
	 *
	 * @param Face  $face  The font.
	 * @param Plan  $plan  Plan.
	 * @param Glyph $glyph The consonant.
	 * @return int
	 */
	private function consonant_position( Face $face, Plan $plan, Glyph $glyph ): int {
		$key = $face->font->postscript_name . ':' . $glyph->id;
		if ( isset( $this->consonants[ $key ] ) ) {
			return $this->consonants[ $key ];
		}
		$halant   = $face->font->glyph( $this->halant() );
		$position = self::POS_BASE_C;
		if ( $halant ) {
			foreach ( array( array( $halant, $glyph->id ), array( $glyph->id, $halant ) ) as $pair ) {
				if ( $face->would_substitute( $plan, 'blwf', $pair ) || $face->would_substitute( $plan, 'vatu', $pair ) ) {
					$position = self::POS_BELOW_C;
					break;
				}
				if ( $face->would_substitute( $plan, 'pstf', $pair ) ) {
					$position = self::POS_POST_C;
					break;
				}
				if ( $face->would_substitute( $plan, 'pref', $pair ) ) {
					$position = self::POS_POST_C;
					break;
				}
			}
		}
		$this->consonants[ $key ] = $position;
		return $position;
	}

	/**
	 * The script's virama.
	 *
	 * @return int
	 */
	private function halant(): int {
		return array(
			'Bengali'    => 0x09CD,
			'Devanagari' => 0x094D,
			'Gujarati'   => 0x0ACD,
			'Gurmukhi'   => 0x0A4D,
			'Kannada'    => 0x0CCD,
			'Malayalam'  => 0x0D4D,
			'Oriya'      => 0x0B4D,
			'Tamil'      => 0x0BCD,
			'Telugu'     => 0x0C4D,
		)[ $this->script ];
	}

	/**
	 * Where a vowel sign goes, by its positional category.
	 *
	 * @param int $code Code point.
	 * @return int
	 */
	private static function matra_position( int $code ): int {
		switch ( Unicode::indic_positional( $code ) ) {
			case 'Left':
				return self::POS_PRE_M;
			case 'Top':
			case 'Top_And_Bottom':
			case 'Top_And_Right':
				return self::POS_ABOVE_C;
			case 'Bottom':
			case 'Bottom_And_Right':
				return self::POS_BELOW_C;
		}
		return self::POS_AFTER_POST;
	}

	/**
	 * Initial reordering of one syllable: reph, base, positions, pre-base
	 * vowel signs in front, and feature masks.
	 *
	 * @param Face              $face  The font.
	 * @param Plan              $plan  Plan.
	 * @param array<int, Glyph> $part  The syllable's glyphs.
	 * @param bool              $vowel A vowel syllable (its base is the vowel).
	 * @return array<int, Glyph>
	 */
	private function initial_reorder( Face $face, Plan $plan, array $part, bool $vowel ): array {
		$count = count( $part );
		$limit = 0;
		$reph  = false;
		// Ra + halant at the start becomes reph when something follows and
		// the font has the form (not when ZWJ asks for the half form).
		if ( ! $vowel && $count > 2 && self::RA === $part[0]->category && self::H === $part[1]->category && self::J !== ( $part[2]->category ?? -1 )
			&& $face->would_substitute( $plan, 'rphf', array( $part[0]->id, $part[1]->id ) ) ) {
			$reph  = true;
			$limit = 2;
		}
		// The base: from the end, past consonants with below- or post-base forms.
		$base = $vowel ? 0 : $limit;
		if ( ! $vowel ) {
			for ( $i = $count - 1; $i >= $limit; $i-- ) {
				$category = $part[ $i ]->category;
				if ( self::C === $category || self::RA === $category || self::P === $category ) {
					$position = $i > $limit && self::H === ( $part[ $i - 1 ]->category ?? -1 ) ? $this->consonant_position( $face, $plan, $part[ $i ] ) : self::POS_BASE_C;
					if ( self::POS_BASE_C === $position ) {
						$base = $i;
						break;
					}
					$part[ $i ]->position = $position;
					$base                 = $i;
				}
				// An explicit half form (halant + ZWJ) ends the search.
				if ( $i > $limit && self::J === $category && self::H === $part[ $i - 1 ]->category ) {
					break;
				}
			}
		}
		// Positions.
		for ( $i = 0; $i < $count; $i++ ) {
			$glyph    = $part[ $i ];
			$category = $glyph->category;
			if ( $reph && $i < 2 ) {
				$glyph->position = self::POS_REPH;
			} elseif ( $i === $base ) {
				$glyph->position = self::POS_BASE_C;
			} elseif ( self::M === $category ) {
				$glyph->position = self::matra_position( $glyph->code );
			} elseif ( self::SM === $category ) {
				$glyph->position = self::POS_SMVD;
			} elseif ( self::C === $category || self::RA === $category || self::P === $category || self::V === $category ) {
				if ( $i < $base ) {
					$glyph->position = self::POS_PRE_C;
				} elseif ( self::POS_BELOW_C !== $glyph->position && self::POS_POST_C !== $glyph->position ) {
					$glyph->position = $this->consonant_position( $face, $plan, $glyph );
					if ( self::POS_BASE_C === $glyph->position ) {
						$glyph->position = self::POS_AFTER_MAIN;
					}
				}
			} else {
				// Halant, nukta and joiners go with what is before them.
				$glyph->position = $i > 0 ? $part[ $i - 1 ]->position : self::POS_BASE_C;
			}
		}
		// Feature masks by position.
		$half = $plan->bit( 'half' );
		$blwf = $plan->bit( 'blwf' );
		$abvf = $plan->bit( 'abvf' );
		$pstf = $plan->bit( 'pstf' );
		$pref = $plan->bit( 'pref' );
		$rphf = $plan->bit( 'rphf' );
		foreach ( $part as $i => $glyph ) {
			if ( self::POS_REPH === $glyph->position ) {
				$glyph->mask |= $rphf;
			} elseif ( $i < $base ) {
				$glyph->mask |= $half | $blwf;
			} elseif ( $i > $base ) {
				$glyph->mask |= $blwf | $abvf | $pstf | $pref;
			}
		}
		// Stable sort by position: pre-base vowel signs come in front.
		$order = array_keys( $part );
		usort( $order, static fn( int $a, int $b ): int => array( $part[ $a ]->position, $a ) <=> array( $part[ $b ]->position, $b ) );
		$sorted = array();
		foreach ( $order as $i ) {
			$sorted[] = $part[ $i ];
		}
		return $sorted;
	}

	/**
	 * After the last basic feature: final reordering, and init.
	 *
	 * @param Face              $face   The font.
	 * @param Plan              $plan   Plan.
	 * @param array<int, Glyph> $buffer Glyphs.
	 * @param int               $stage  The stage just done.
	 * @return array<int, Glyph>
	 */
	protected function after_stage( Face $face, Plan $plan, array $buffer, int $stage ): array {
		if ( count( self::BASIC ) !== $stage ) {
			return $buffer;
		}
		$out   = array();
		$count = count( $buffer );
		$init  = $plan->bit( 'init' );
		for ( $start = 0; $start < $count; ) {
			$end = $start + 1;
			while ( $end < $count && $buffer[ $end ]->syllable === $buffer[ $start ]->syllable ) {
				++$end;
			}
			$part = $this->final_reorder( array_slice( $buffer, $start, $end - $start ) );
			// A syllable at the start of a word takes initial forms.
			$before = $start > 0 ? $buffer[ $start - 1 ]->code : 0;
			if ( $init && ( 0 === $start || ! ( $this->is_letter( $before ) ) ) ) {
				$part[0]->mask |= $init;
			}
			foreach ( $part as $glyph ) {
				$out[] = $glyph;
			}
			$start = $end;
		}
		return $out;
	}

	/**
	 * Whether a character is a letter or a mark of a word (so the next
	 * syllable is not at a word start).
	 *
	 * @param int $code Code point.
	 * @return bool
	 */
	private function is_letter( int $code ): bool {
		$script = Unicode::script( $code );
		return $script === $this->script || Unicode::is_mark( $code ) || 0x200C === $code || 0x200D === $code;
	}

	/**
	 * Final reordering of one syllable: reph to after the subjoined forms,
	 * pre-base vowel signs after any visible halant before the base.
	 *
	 * @param array<int, Glyph> $part The syllable.
	 * @return array<int, Glyph>
	 */
	private function final_reorder( array $part ): array {
		$count = count( $part );
		if ( $count < 2 ) {
			return $part;
		}
		$base = -1;
		foreach ( $part as $i => $glyph ) {
			if ( self::POS_BASE_C === $glyph->position && self::H !== $glyph->category && self::N !== $glyph->category ) {
				$base = $i;
				break;
			}
		}
		// Reph formed (Ra + halant became one glyph): move it after the base
		// and the forms below it, before what follows.
		if ( self::POS_REPH === $part[0]->position && self::POS_REPH !== $part[1]->position ) {
			$reph   = $part[0];
			$target = 0;
			for ( $i = 1; $i < $count; $i++ ) {
				$position = $part[ $i ]->position;
				if ( $position >= self::POS_BASE_C && $position <= self::POS_AFTER_SUB ) {
					$target = $i;
				}
				if ( $position >= self::POS_BEFORE_POST && self::POS_SMVD !== $position ) {
					break;
				}
			}
			if ( $target > 0 ) {
				array_splice( $part, 0, 1 );
				array_splice( $part, $target, 0, array( $reph ) );
				if ( $base > 0 && $base <= $target ) {
					--$base;
				}
			}
		}
		// Pre-base vowel signs: after the last halant still visible before
		// the base (one that made no half form or conjunct).
		if ( $base > 0 ) {
			$matras = array();
			foreach ( $part as $i => $glyph ) {
				if ( self::POS_PRE_M === $glyph->position && $i < $base ) {
					$matras[] = $i;
				}
			}
			if ( $matras ) {
				$after = -1;
				for ( $i = max( $matras ) + 1; $i < $base; $i++ ) {
					if ( self::H === $part[ $i ]->category && $part[ $i ]->code === $this->halant() ) {
						$after = $i;
					}
				}
				if ( $after > 0 ) {
					$moving = array();
					foreach ( array_reverse( $matras ) as $i ) {
						array_unshift( $moving, $part[ $i ] );
						array_splice( $part, $i, 1 );
						--$after;
					}
					array_splice( $part, $after + 1, 0, $moving );
				}
			}
		}
		return $part;
	}
}
