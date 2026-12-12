<?php
/**
 * The isolated app shell (/dash). Theme templates are never used here.
 *
 * @package Cliezoo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?><!DOCTYPE html>
<html <?php language_attributes(); ?> class="cliezoo-html">
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="color-scheme" content="light dark">
<?php wp_head(); ?>
</head>
<body <?php body_class( 'cliezoo-app cliezoo-shell-app' ); ?>>
<?php wp_body_open(); ?>
<div id="cliezoo-root" class="cliezoo-root" aria-busy="true">
	<div class="cliezoo-boot" role="status">
		<span class="cliezoo-boot__mark" aria-hidden="true"><svg viewBox="0 0 100 100" focusable="false"><g transform="translate(50 50) scale(.72) translate(-49.25 -50)"><path d="M63.8 30.2A28 28 0 1 0 63.8 69.8" fill="none" stroke="currentColor" stroke-width="13" stroke-linecap="round"/><path d="M76 37C78.6 45.06 80.94 47.4 89 50C80.94 52.6 78.6 54.94 76 63C73.4 54.94 71.06 52.6 63 50C71.06 47.4 73.4 45.06 76 37Z" fill="currentColor"/></g></svg></span>
		<span class="cliezoo-boot__text"><?php esc_html_e( 'Loading…', 'cliezoo' ); ?></span>
	</div>
	<noscript><p class="cliezoo-boot__noscript"><?php esc_html_e( 'Please turn on JavaScript to use this app.', 'cliezoo' ); ?></p></noscript>
</div>
<?php wp_footer(); ?>
</body>
</html>
