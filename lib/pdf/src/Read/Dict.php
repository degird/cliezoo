<?php
/**
 * A dictionary read from a PDF.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

namespace Cliezoo\Pdf\Read;

/**
 * Its own type rather than a PHP array, so an empty dictionary is still a
 * dictionary when it is written back, and a key that looks like a number
 * stays a key.
 */
final class Dict {

	/**
	 * Entries, by name without the slash.
	 *
	 * @var array<string, mixed>
	 */
	public array $items;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $items Entries.
	 */
	public function __construct( array $items = array() ) {
		$this->items = $items;
	}

	/**
	 * One entry, or null when it is not there.
	 *
	 * @param string $key Name without the slash.
	 * @return mixed
	 */
	public function get( string $key ) {
		return $this->items[ $key ] ?? null;
	}

	/**
	 * Whether an entry is the name given.
	 *
	 * @param string $key  Name of the entry.
	 * @param string $name The name it should be.
	 * @return bool
	 */
	public function is( string $key, string $name ): bool {
		$value = $this->items[ $key ] ?? null;
		return $value instanceof \Cliezoo\Pdf\Writer\Name && $value->value() === $name;
	}
}
