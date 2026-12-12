<?php
/**
 * The file formats a table of rows can be exported in.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One table — a header and rows — written as a file. CSV, which every
 * spreadsheet opens and which keeps a typed name from running as a formula
 * (Csv), and JSON, which a script reads without guessing at quoting. An
 * add-on adds a format through `cliezoo_export_formats`, and every export
 * that writes through here offers it.
 */
final class ExportFormats {

	/**
	 * Every format, by id.
	 *
	 * @return array<string, array{label: string, type: string, extension: string, write: callable}>
	 */
	public static function all(): array {
		$formats = array(
			'csv'  => array(
				'label'     => __( 'CSV (a spreadsheet)', 'cliezoo' ),
				'type'      => 'text/csv',
				'extension' => 'csv',
				'write'     => static function ( array $header, array $rows ): string {
					$lines = array( Csv::line( $header ) );
					foreach ( $rows as $row ) {
						$lines[] = Csv::line( array_values( (array) $row ) );
					}
					return implode( "\r\n", $lines ) . "\r\n";
				},
			),
			'json' => array(
				'label'     => __( 'JSON (for a script)', 'cliezoo' ),
				'type'      => 'application/json',
				'extension' => 'json',
				'write'     => static function ( array $header, array $rows ): string {
					$out = array();
					foreach ( $rows as $row ) {
						$out[] = array_combine( array_map( 'strval', $header ), array_pad( array_values( (array) $row ), count( $header ), '' ) );
					}
					return (string) wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				},
			),
		);

		/**
		 * The formats a table can be exported in. Each: label, type (a
		 * media type), extension, and write — a callable taking the header
		 * and the rows and returning the file's contents.
		 *
		 * @param array $formats Format id => description.
		 */
		$formats = (array) apply_filters( 'cliezoo_export_formats', $formats );
		return array_filter(
			$formats,
			static fn( $one ): bool => is_array( $one ) && is_callable( $one['write'] ?? null ) && '' !== (string) ( $one['extension'] ?? '' )
		);
	}

	/**
	 * A table written in a format, with the name and type it goes out as.
	 *
	 * @param string                        $format Format id; an unknown one is CSV.
	 * @param string                        $name   The file's name, without its extension.
	 * @param array<int, string>            $header The column names.
	 * @param array<int, array<int, mixed>> $rows   The rows, in the header's order.
	 * @return array{name: string, type: string, contents: string, format: string}
	 */
	public static function write( string $format, string $name, array $header, array $rows ): array {
		$all  = self::all();
		$id   = isset( $all[ $format ] ) ? $format : 'csv';
		$used = $all[ $id ];
		return array(
			'name'     => $name . '.' . sanitize_key( (string) $used['extension'] ),
			'type'     => (string) $used['type'],
			'contents' => (string) ( $used['write'] )( $header, $rows ),
			'format'   => $id,
		);
	}
}
