<?php
/**
 * The static PRO badge manifest.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Core\App;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Text-only list of Cliezoo Pro features (id, label, one-line description,
 * slot, docs link) read from `config/pro-features.php`. It contains no Pro
 * code: the app shows a PRO badge in each slot until Cliezoo Pro is active
 * and licensed (Blueprint §3.4).
 */
final class ProManifest {

	/**
	 * Cache.
	 *
	 * @var array<int, array<string, string>>|null
	 */
	private static ?array $items = null;

	/**
	 * Every entry.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function all(): array {
		if ( null === self::$items ) {
			$file        = CLIEZOO_PATH . 'config/pro-features.php';
			$items       = is_readable( $file ) ? (array) require $file : array();
			self::$items = array();
			foreach ( $items as $item ) {
				if ( is_array( $item ) && isset( $item['id'], $item['label'], $item['slot'] ) ) {
					self::$items[] = array(
						'id'          => (string) $item['id'],
						'label'       => (string) $item['label'],
						'description' => (string) ( $item['description'] ?? '' ),
						'example'     => (string) ( $item['example'] ?? '' ),
						'slot'        => (string) $item['slot'],
						'group'       => (string) ( $item['group'] ?? '' ),
						'docs'        => (string) ( $item['docs'] ?? '' ),
					);
				}
			}
		}
		return self::$items;
	}

	/**
	 * Entries for one slot.
	 *
	 * @param string $slot Slot name.
	 * @return array<int, array<string, string>>
	 */
	public static function for_slot( string $slot ): array {
		return array_values( array_filter( self::all(), static fn( array $item ): bool => $item['slot'] === $slot ) );
	}
}
