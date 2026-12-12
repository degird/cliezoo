<?php
/**
 * Asking an address whether it can be shown, and what it is.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Embeds;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Kitchen let anyone embed anything and showed a grey box when the site
 * refused to be framed (cliezoo.md §8.2, K r23). This asks first: does the
 * address answer, does it forbid framing — `X-Frame-Options` or a CSP
 * `frame-ancestors` that leaves this site out — and what is it called, so
 * a link can show a card and an embed a warning before anyone saves it.
 *
 * Requests go through WordPress's safe HTTP API and, before every hop of a
 * redirect, a stricter check of our own: every address the host has must
 * be on the public internet — not this server, its network, the link-local
 * range cloud providers keep instance secrets on, or IPv6's private ranges.
 * At most a quarter of a megabyte is read, and only the head of a page.
 * The answer is kept for ten minutes, so typing an address does not ask
 * the same site over and over.
 */
final class UrlCheck {

	/**
	 * Most of a page read for its title and pictures.
	 */
	private const READ = 262144;

	/**
	 * Checks an address.
	 *
	 * @param string $url   The address.
	 * @param bool   $fresh Ask again rather than use the last answer.
	 * @return array<string, mixed>
	 */
	public function check( string $url, bool $fresh = false ): array {
		$key    = 'cliezoo_url_' . md5( $url );
		$result = $fresh ? false : get_transient( $key );
		if ( ! is_array( $result ) ) {
			$result = $this->ask( $url );
			set_transient( $key, $result, 10 * MINUTE_IN_SECONDS );
		}
		// Said in the language of whoever is asking, not whoever asked first.
		return $result + array( 'reason' => self::reason( (string) ( $result['problem'] ?? '' ), (int) ( $result['status'] ?? 0 ) ) );
	}

	/**
	 * What a problem found is, in words.
	 *
	 * @param string $problem unreachable|error|blocked|signin, or ''.
	 * @param int    $status  The HTTP status.
	 * @return string
	 */
	private static function reason( string $problem, int $status ): string {
		switch ( $problem ) {
			case 'unreachable':
				return __( 'The address could not be reached.', 'cliezoo' );
			case 'error':
				return sprintf(
					/* translators: %d: an HTTP status code, e.g. 404. */
					__( 'The address answered with an error (%d).', 'cliezoo' ),
					$status
				);
			case 'blocked':
				return __( 'This site does not allow itself to be shown inside other sites. It can still be opened in a new window.', 'cliezoo' );
			case 'signin':
				return __( 'This address asks for a sign-in. It will show for people signed in to that site; to show it to everyone, share it publicly there first.', 'cliezoo' );
		}
		return '';
	}

	/**
	 * Asks the address itself.
	 *
	 * @param string $url The address.
	 * @return array<string, mixed>
	 */
	private function ask( string $url ): array {
		list( $response, $final ) = $this->fetch( $url );
		if ( is_wp_error( $response ) ) {
			return array(
				'reachable' => false,
				'blocked'   => false,
				'problem'   => 'unreachable',
				'status'    => 0,
				'preview'   => $this->oembed( $url ),
				'final_url' => $final,
			);
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		// Sent to another site to sign in, or refused for want of one: what
		// that answer says about frames is the sign-in page's, not the
		// page's itself.
		$signin  = in_array( $status, array( 401, 403 ), true ) || self::site( $final ) !== self::site( $url );
		$blocked = ! $signin && self::refuses_frames(
			self::header( $response, 'x-frame-options' ),
			self::header( $response, 'content-security-policy' ),
			(string) wp_parse_url( home_url(), PHP_URL_HOST )
		);
		$type    = self::header( $response, 'content-type' );
		$preview = $this->oembed( $url );
		if ( ! $preview && ! $signin && str_contains( $type, 'html' ) ) {
			$preview = self::read_page( (string) wp_remote_retrieve_body( $response ), $final );
		}
		$problem = '';
		if ( $signin ) {
			$problem = 'signin';
		} elseif ( $status >= 400 ) {
			$problem = 'error';
		} elseif ( $blocked ) {
			$problem = 'blocked';
		}
		return array(
			'reachable' => $status > 0 && $status < 400,
			'blocked'   => $blocked,
			'problem'   => $problem,
			'status'    => $status,
			'preview'   => $preview,
			'final_url' => $final,
		);
	}

	/**
	 * A host without its www.
	 *
	 * @param string $url An address.
	 * @return string
	 */
	private static function site( string $url ): string {
		return (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
	}

	/**
	 * One response header as text, however many times it was sent.
	 *
	 * @param array<string, mixed> $response The response.
	 * @param string               $name     The header.
	 * @return string
	 */
	private static function header( array $response, string $name ): string {
		$value = wp_remote_retrieve_header( $response, $name );
		return is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
	}

	/**
	 * Fetches an address, one hop at a time, refusing any hop that lands
	 * on this server's own network — WordPress's own check leaves out the
	 * link-local range cloud servers keep their secrets on, shared address
	 * space and IPv6's private ranges.
	 *
	 * @param string $url The address.
	 * @return array{0: array<string, mixed>|\WP_Error, 1: string} The response, and where it came from in the end.
	 */
	private function fetch( string $url ): array {
		for ( $hop = 0; $hop <= 3; $hop++ ) {
			$ips = self::public_ips( $url );
			if ( null === $ips ) {
				return array( new \WP_Error( 'cliezoo_unsafe_address', 'Not a public address.' ), $url );
			}
			// The connection goes to the address just checked, not to
			// whatever the name resolves to a moment later (DNS rebinding).
			$host = trim( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ), '[]' );
			$port = (int) ( wp_parse_url( $url, PHP_URL_PORT ) ?? 0 );
			$port = $port ? $port : ( 'http' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ? 80 : 443 );
			$ip   = str_contains( $ips[0], ':' ) ? '[' . $ips[0] . ']' : $ips[0];
			$pin  = static function ( $handle ) use ( $host, $port, $ip ): void {
				if ( defined( 'CURLOPT_RESOLVE' ) ) {
					curl_setopt( $handle, CURLOPT_RESOLVE, array( $host . ':' . $port . ':' . $ip ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Pinning the address is only possible on the handle itself.
				}
			};
			add_action( 'http_api_curl', $pin );
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => 5,
					'redirection'         => 0,
					'limit_response_size' => self::READ,
					'user-agent'          => 'Mozilla/5.0 (compatible; Cliezoo; +' . home_url( '/' ) . ')',
					'headers'             => array( 'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8' ),
				)
			);
			remove_action( 'http_api_curl', $pin );
			if ( is_wp_error( $response ) ) {
				return array( $response, $url );
			}
			$code     = (int) wp_remote_retrieve_response_code( $response );
			$location = (string) wp_remote_retrieve_header( $response, 'location' );
			if ( $code < 300 || $code >= 400 || '' === $location ) {
				return array( $response, $url );
			}
			$url = self::absolute( $location, $url );
		}
		return array( new \WP_Error( 'cliezoo_redirects', 'Too many redirects.' ), $url );
	}

	/**
	 * Whether an address is one this server may ask: http or https on the
	 * usual ports, at a host whose every address is on the public internet.
	 *
	 * @param string $url The address.
	 * @return bool
	 */
	public static function public_address( string $url ): bool {
		return null !== self::public_ips( $url );
	}

	/**
	 * The addresses a host has, when every one is on the public internet.
	 *
	 * @param string $url The address.
	 * @return array<int, string>|null Null when it may not be asked.
	 */
	public static function public_ips( string $url ): ?array {
		$parts  = wp_parse_url( $url );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( trim( (string) ( $parts['host'] ?? '' ), '[]' ) );
		$port   = (int) ( $parts['port'] ?? 0 );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host || ( $port && ! in_array( $port, array( 80, 443 ), true ) ) ) {
			return null;
		}
		/**
		 * The addresses a host has. For tests, which have no DNS.
		 *
		 * @param string[]|null $ips  Null: look them up.
		 * @param string        $host The host.
		 */
		$ips = apply_filters( 'cliezoo_resolve_host', null, $host );
		if ( ! is_array( $ips ) ) {
			$ips = array();
			if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
				$ips[] = $host;
			} else {
				foreach ( (array) @dns_get_record( $host, DNS_A | DNS_AAAA ) as $record ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A host that does not resolve is an answer, not an error.
					if ( is_array( $record ) ) {
						$ips[] = (string) ( $record['ip'] ?? $record['ipv6'] ?? '' );
					}
				}
			}
		}
		$ips = array_values( array_filter( array_map( 'strval', $ips ) ) );
		if ( ! $ips ) {
			return null;
		}
		foreach ( $ips as $ip ) {
			if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return null;
			}
			// Shared address space (100.64.0.0/10), which the flags leave in.
			if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				$long = (int) ip2long( $ip );
				if ( ( $long & 0xFFC00000 ) === ( (int) ip2long( '100.64.0.0' ) & 0xFFC00000 ) ) {
					return null;
				}
			}
		}
		return $ips;
	}

	/**
	 * Whether a response's headers forbid showing it in a frame here.
	 *
	 * @param string $frame_options The X-Frame-Options header.
	 * @param string $policy        The Content-Security-Policy header.
	 * @param string $host          This site's host.
	 * @return bool
	 */
	public static function refuses_frames( string $frame_options, string $policy, string $host ): bool {
		// A frame-ancestors directive wins over X-Frame-Options, as browsers
		// have it; several policies may be sent, and every one is obeyed.
		$ruled = false;
		foreach ( explode( ',', $policy ) as $one ) {
			if ( ! preg_match( '/(?:^|;)\s*frame-ancestors\s+([^;]*)/i', $one, $match ) ) {
				continue;
			}
			$ruled = true;
			if ( ! self::ancestors_allow( strtolower( trim( $match[1] ) ), $host ) ) {
				return true;
			}
		}
		if ( $ruled ) {
			return false;
		}
		// ALLOW-FROM is ignored by today's browsers, which is to say allowed.
		$frame_options = strtolower( $frame_options );
		return str_contains( $frame_options, 'deny' ) || str_contains( $frame_options, 'sameorigin' );
	}

	/**
	 * Whether a frame-ancestors source list lets this site frame the page.
	 *
	 * @param string $sources The sources.
	 * @param string $host This site's host.
	 * @return bool
	 */
	private static function ancestors_allow( string $sources, string $host ): bool {
		foreach ( preg_split( '/\s+/', $sources ) as $source ) {
			$source = (string) $source;
			if ( in_array( $source, array( '*', 'https:', 'http:' ), true ) ) {
				return true;
			}
			if ( '' === $host || str_starts_with( $source, "'" ) ) {
				// 'none'; 'self' is the page's own site, never this one.
				continue;
			}
			// Scheme, port and path aside, the host is what is matched.
			$bare = (string) preg_replace( '~^[a-z][a-z0-9+.-]*://~', '', $source );
			$bare = (string) preg_replace( '~[:/].*$~', '', $bare );
			if ( $bare === $host || ( str_starts_with( $bare, '*.' ) && str_ends_with( $host, substr( $bare, 1 ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What WordPress's own oEmbed knows of an address, from providers it
	 * already trusts — without looking for new ones on the page.
	 *
	 * @param string $url The address.
	 * @return array<string, string>
	 */
	private function oembed( string $url ): array {
		$oembed = _wp_oembed_get_object();
		if ( ! $oembed->get_provider( $url, array( 'discover' => false ) ) ) {
			return array();
		}
		$data = $oembed->get_data( $url, array( 'discover' => false ) );
		if ( ! is_object( $data ) ) {
			return array();
		}
		return self::clean(
			array(
				'title' => (string) ( $data->title ?? '' ),
				'site'  => (string) ( $data->provider_name ?? '' ),
				'image' => (string) ( $data->thumbnail_url ?? '' ),
			)
		);
	}

	/**
	 * A page's title, summary, picture and icon, from its own markup.
	 *
	 * @param string $html The page.
	 * @param string $url  Where it came from, for its relative addresses.
	 * @return array<string, string>
	 */
	public static function read_page( string $html, string $url ): array {
		// What a card needs is in the head: read no further, and no more
		// than 64 KB of a page somebody else wrote.
		$html = substr( $html, 0, 65536 );
		$head = stripos( $html, '</head>' );
		if ( false !== $head ) {
			$html = substr( $html, 0, $head );
		}
		$meta  = static function ( string $name ) use ( $html ): string {
			$quoted = preg_quote( $name, '~' );
			if (
				// Up to the quote the value opened with: "Ada's page" keeps
				// its apostrophe.
				preg_match( '~<meta[^>]+(?:property|name)=["\']' . $quoted . '["\'][^>]*content=(?:"([^"]*)"|\'([^\']*)\')~i', $html, $match )
				|| preg_match( '~<meta[^>]+content=(?:"([^"]*)"|\'([^\']*)\')[^>]*(?:property|name)=["\']' . $quoted . '["\']~i', $html, $match )
			) {
				return html_entity_decode( '' !== ( $match[1] ?? '' ) ? $match[1] : (string) ( $match[2] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
			return '';
		};
		$title = $meta( 'og:title' );
		if ( '' === $title && preg_match( '~<title[^>]*>(.*?)</title>~is', $html, $match ) ) {
			$title = html_entity_decode( $match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		$icon = '';
		if ( preg_match( '~<link[^>]+rel=["\'][^"\']*icon[^"\']*["\'][^>]*href=["\']([^"\']+)["\']~i', $html, $match )
			|| preg_match( '~<link[^>]+href=["\']([^"\']+)["\'][^>]*rel=["\'][^"\']*icon[^"\']*["\']~i', $html, $match ) ) {
			$icon = $match[1];
		}
		return self::clean(
			array(
				'title'       => $title,
				'description' => '' !== $meta( 'og:description' ) ? $meta( 'og:description' ) : $meta( 'description' ),
				'site'        => $meta( 'og:site_name' ),
				'image'       => self::absolute( '' !== $meta( 'og:image' ) ? $meta( 'og:image' ) : $meta( 'twitter:image' ), $url ),
				'icon'        => self::absolute( '' !== $icon ? html_entity_decode( $icon, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '/favicon.ico', $url ),
			)
		);
	}

	/**
	 * An address from a page, made whole.
	 *
	 * @param string $found What the page says.
	 * @param string $base  Where the page is.
	 * @return string
	 */
	private static function absolute( string $found, string $base ): string {
		$found = trim( $found );
		if ( '' === $found ) {
			return '';
		}
		if ( preg_match( '~^https?://~i', $found ) ) {
			return $found;
		}
		$parts  = wp_parse_url( $base );
		$origin = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' );
		if ( str_starts_with( $found, '//' ) ) {
			return ( $parts['scheme'] ?? 'https' ) . ':' . $found;
		}
		if ( str_starts_with( $found, '/' ) ) {
			return $origin . $found;
		}
		$dir = rtrim( (string) preg_replace( '~/[^/]*$~', '/', (string) ( $parts['path'] ?? '/' ) ), '/' ) . '/';
		return $origin . $dir . $found;
	}

	/**
	 * A preview with only what may be kept: short text, and web addresses.
	 *
	 * @param array<string, string> $preview What was found.
	 * @return array<string, string>
	 */
	private static function clean( array $preview ): array {
		$out = array();
		foreach ( $preview as $key => $value ) {
			if ( in_array( $key, array( 'image', 'icon' ), true ) ) {
				$value = str_starts_with( $value, 'https://' ) ? esc_url_raw( $value, array( 'https' ) ) : '';
			} else {
				$value = mb_substr( trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $value ) ) ), 0, 'description' === $key ? 300 : 200 );
			}
			if ( '' !== $value ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}
}
