<?php
/**
 * Shaping for scripts with no special rules: Latin, Greek, Cyrillic and
 * the rest.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Shaping;

/**
 * Composition, standard ligatures, contextual alternates, kerning and mark
 * positioning, in one stage each.
 */
final class DefaultShaper extends Shaper {

	/**
	 * OpenType script tags by script name.
	 */
	private const TAGS = array(
		'Latin'    => 'latn',
		'Greek'    => 'grek',
		'Cyrillic' => 'cyrl',
		'Armenian' => 'armn',
		'Georgian' => 'geor',
		'Hebrew'   => 'hebr',
		'Thai'     => 'thai',
		'Han'      => 'hani',
		'Hiragana' => 'kana',
		'Katakana' => 'kana',
		'Hangul'   => 'hang',
	);

	/**
	 * The script.
	 *
	 * @var string
	 */
	private string $script;

	/**
	 * Constructor.
	 *
	 * @param string $script Script name.
	 */
	public function __construct( string $script ) {
		$this->script = $script;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function scripts(): array {
		return array( self::TAGS[ $this->script ] ?? 'DFLT' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function gsub(): array {
		return array( array( 'ccmp', 'locl' ), array( 'rlig', 'liga', 'clig', 'calt', 'rclt' ) );
	}
}
