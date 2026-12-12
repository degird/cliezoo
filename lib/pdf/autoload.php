<?php
/**
 * The PDF engine's own autoloader: the engine has no dependencies and can
 * be copied into another project as this one folder.
 *
 * @package Cliezoo\Pdf
 */

declare( strict_types=1 );

// Loaded by the plugin (its own tools say where they are first); never
// asked for over the web.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'Cliezoo\\Pdf\\';
		if ( 0 !== strncmp( $class_name, $prefix, strlen( $prefix ) ) ) {
			return;
		}
		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);
