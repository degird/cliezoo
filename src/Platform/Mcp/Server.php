<?php
/**
 * Declaring the Cliezoo server to the MCP Adapter.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Mcp;

use Cliezoo\Core\Plugin;
use Cliezoo\Core\Rest\RestServer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One server, named cliezoo, carrying the tools that are switched on.
 *
 * The adapter is a separate plugin and is not a dependency: without it there is
 * no server, which is the right outcome — an MCP server needs a transport, and
 * the transport is the adapter's job. With it, the tools are the enabled
 * abilities and nothing else, so turning a group off here takes it away from
 * every agent at once.
 *
 * The adapter's shape is read defensively. It is somebody else's plugin at an
 * early version: if it does not offer what this expects, the answer is no
 * server rather than a fatal error on a site that was working a minute ago.
 */
final class Server {

	/**
	 * What the server is called.
	 */
	public const NAME = 'cliezoo';

	/**
	 * Where the adapter serves it, under Cliezoo's own REST namespace
	 * (/wp-json/cliezoo/v1/mcp), so the API's limits and rules apply to an
	 * agent as to any other caller: an agent that speaks HTTP is pointed
	 * here. The namespace's own index was where it used to point.
	 */
	public const ROUTE = 'mcp';

	/**
	 * Where how the last start went is kept.
	 */
	public const STARTED = 'cliezoo_mcp_started';

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin it reads its services from.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Whether this site could run a server at all.
	 *
	 * @return array<string, mixed>
	 */
	public function state(): array {
		$adapter = class_exists( '\WP\MCP\Core\McpAdapter' ) || class_exists( '\WP\MCP\McpAdapter' );
		$enabled = (bool) $this->plugin->settings()->get( 'mcp', 'enabled', false );
		// Running is what the last start said, not what the switches say: an
		// adapter whose API changed, or that threw, left the screen saying
		// "running" with nothing behind it (G-0565).
		$last    = get_option( self::STARTED, array() );
		$last    = is_array( $last ) ? $last : array();
		$started = 'ok' === (string) ( $last['status'] ?? '' );
		// Which adapter, so whoever reads the screen knows what the tools
		// were offered through (G-0500).
		$version = $adapter && defined( 'WP_MCP_VERSION' ) ? (string) constant( 'WP_MCP_VERSION' ) : '';
		$about   = __( 'The MCP Adapter plugin is not installed. It is what carries the connection; Cliezoo provides the tools.', 'cliezoo' );
		if ( $adapter ) {
			$about = '' === $version
				? __( 'The MCP Adapter is here. The Cliezoo server runs when you turn it on.', 'cliezoo' )
				: sprintf(
					/* translators: %s: the MCP Adapter plugin's version. */
					__( 'MCP Adapter %s is here. The Cliezoo server runs when you turn it on.', 'cliezoo' ),
					$version
				);
		}

		return array(
			'adapter' => $adapter,
			'version' => $version,
			'enabled' => $enabled,
			'running' => $adapter && $enabled && $started,
			'problem' => $adapter && $enabled && ! $started ? (string) ( $last['problem'] ?? '' ) : '',
			'name'    => self::NAME,
			'about'   => $about,
		);
	}

	/**
	 * Tells the adapter about the server, if it should exist at all.
	 *
	 * @param mixed $adapter The adapter, whatever it turns out to be.
	 * @return void
	 */
	public function declare_to( $adapter ): void {
		if ( ! $this->plugin->settings()->get( 'mcp', 'enabled', false ) ) {
			return;
		}
		if ( ! is_object( $adapter ) || ! method_exists( $adapter, 'create_server' ) ) {
			self::started( '', __( 'The MCP Adapter installed here does not offer what Cliezoo needs to start its server. Update the MCP Adapter plugin.', 'cliezoo' ) );
			return;
		}

		// Declared once: asked again (the adapter initialised twice in one
		// request), the server it already holds is the one that runs.
		if ( method_exists( $adapter, 'get_server' ) && null !== $adapter->get_server( self::NAME ) ) {
			self::started( 'ok', '' );
			return;
		}

		$abilities = array_map(
			static fn( array $one ): string => (string) $one['ability'],
			$this->plugin->get( Catalogue::class )->enabled()
		);
		if ( ! $abilities ) {
			self::started( '', __( 'No tools are switched on, so there is nothing to offer an agent.', 'cliezoo' ) );
			return;
		}
		// Offered as a search unless the workspace asked for every tool: an
		// agent loads every tool it is given into each request, so three that
		// find, read and use the switched-on ones keep it fast however many
		// there are. "Where am I" stays its own tool when it is on, because it
		// is the first thing an agent should read.
		if ( 'every' !== (string) $this->plugin->settings()->get( 'mcp', 'offer', 'search' ) ) {
			$context   = 'cliezoo/' . str_replace( array( '.', '_' ), '-', 'mcp.get_context' );
			$abilities = array_merge(
				in_array( $context, $abilities, true ) ? array( $context ) : array(),
				array_map(
					static fn( string $name ): string => 'cliezoo/' . str_replace( array( '.', '_' ), '-', $name ),
					Catalogue::FINDERS
				)
			);
		}

		// The adapter's own pieces, by class name: its HTTP transport, and
		// an error handler that writes to the PHP log. Read by name, so an
		// adapter without them is refused below rather than fatal here.
		$transport = '\WP\MCP\Transport\HttpTransport';
		$errors    = '\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler';
		try {
			// Server id, REST namespace and route, name, description,
			// version, transports, error handler, observability handler,
			// then the tools: the tools went where the error handler goes,
			// and the server never started (G-0256).
			$made = $adapter->create_server(
				self::NAME,
				RestServer::NAMESPACE,
				self::ROUTE,
				__( 'Cliezoo', 'cliezoo' ),
				__( 'Clients, projects, quotes, invoices and time in Cliezoo.', 'cliezoo' ),
				defined( 'CLIEZOO_VERSION' ) ? CLIEZOO_VERSION : '1.0.0',
				class_exists( $transport ) ? array( ltrim( $transport, '\\' ) ) : array(),
				class_exists( $errors ) ? ltrim( $errors, '\\' ) : null,
				null,
				$abilities
			);
			if ( is_wp_error( $made ) ) {
				self::started(
					'',
					sprintf(
						/* translators: %s: what the MCP Adapter said. */
						__( 'The MCP Adapter could not start the Cliezoo server: %s', 'cliezoo' ),
						mb_substr( wp_strip_all_tags( $made->get_error_message() ), 0, 200 )
					)
				);
				return;
			}
			self::started( 'ok', '' );
		} catch ( \Throwable $trouble ) {
			// Somebody else's plugin at an early version: a site that was
			// working a minute ago does not get a fatal error out of this,
			// and the screen says the server did not start.
			self::started(
				'',
				sprintf(
					/* translators: %s: what the MCP Adapter said. */
					__( 'The MCP Adapter could not start the Cliezoo server: %s', 'cliezoo' ),
					mb_substr( wp_strip_all_tags( $trouble->getMessage() ), 0, 200 )
				)
			);
		}
	}

	/**
	 * Writes down how the last start went, when it changed.
	 *
	 * @param string $status  "ok", or '' when it did not start.
	 * @param string $problem What went wrong.
	 * @return void
	 */
	private static function started( string $status, string $problem ): void {
		$now = array(
			'status'  => $status,
			'problem' => $problem,
		);
		if ( get_option( self::STARTED ) !== $now ) {
			update_option( self::STARTED, $now, false );
		}
	}
}
