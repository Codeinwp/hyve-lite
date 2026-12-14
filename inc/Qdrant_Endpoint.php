<?php
/**
 * Qdrant endpoint validation.
 *
 * @package Codeinwp/HyveLite
 */

namespace ThemeIsle\HyveLite;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;

/**
 * Keeps the Qdrant endpoint to a scheme, host and port, and optionally to
 * public addresses.
 */
class Qdrant_Endpoint {

	/**
	 * Port the Qdrant client uses when the endpoint names none.
	 *
	 * @var int
	 */
	public const DEFAULT_PORT = 6333;

	/**
	 * Ranges the IANA special-purpose registries mark not globally reachable.
	 *
	 * @var array<int, string>
	 */
	private const NON_PUBLIC = [
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'192.88.99.0/24',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/4',
		'240.0.0.0/4',
		'::/127',
		'64:ff9b:1::/48',
		'100::/64',
		'2001::/23',
		'2001:db8::/32',
		'3fff::/20',
		'5f00::/16',
		'fc00::/7',
		'fe80::/10',
		'fec0::/10',
		'ff00::/8',
	];

	/**
	 * Reduce an endpoint to `scheme://host[:port]`, or refuse it.
	 *
	 * @since 2.1.0
	 *
	 * @param string $endpoint Endpoint as entered.
	 *
	 * @return string|\WP_Error
	 */
	public static function normalize( $endpoint ) {
		$endpoint = trim( (string) $endpoint );

		// A query or fragment would push the appended port out of the authority.
		if ( '' === $endpoint || preg_match( '/[\s?#@\\\\]/', $endpoint ) ) {
			return self::invalid();
		}

		$parts = wp_parse_url( $endpoint );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ), [ 'http', 'https' ], true ) ) {
			return self::invalid();
		}

		if ( ( isset( $parts['path'] ) && '/' !== $parts['path'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return self::invalid();
		}

		$host = strtolower( $parts['host'] );

		if ( ! preg_match( '/^[a-z0-9_](?:[a-z0-9_-]*[a-z0-9_])?(?:\.[a-z0-9_](?:[a-z0-9_-]*[a-z0-9_])?)*$/', $host ) && ! ( preg_match( '/^\[([0-9a-f:.]+)\]$/', $host, $literal ) && filter_var( $literal[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) ) {
			return self::invalid();
		}

		$normalized = strtolower( $parts['scheme'] ) . '://' . $host;

		// wp_parse_url() already fails on a port outside 1-65535.
		if ( isset( $parts['port'] ) ) {
			$normalized .= ':' . $parts['port'];
		}

		return $normalized;
	}

	/**
	 * The error for an endpoint that is not a scheme, host and port. Built
	 * only on failure: the client parses the endpoint on plugins_loaded,
	 * before translations may load.
	 *
	 * @return \WP_Error
	 */
	private static function invalid() {
		return new \WP_Error( 'qdrant_endpoint_invalid', __( 'Enter the Qdrant endpoint as a URL with only a scheme, host and optional port, for example https://your-cluster.qdrant.io:6333.', 'hyve-lite' ) );
	}

	/**
	 * Scheme with host, and port, the Qdrant client connects to. An endpoint
	 * without an explicit port gets the client's `:6333` appended, so a value
	 * stored before validation existed keeps the target it always reached
	 * (a root slash, `?` or `#` moved that port into the path, query or
	 * fragment) and loses everything else. Also identifies a cluster.
	 *
	 * @since 2.1.0
	 *
	 * @param string $endpoint Stored endpoint.
	 *
	 * @return array{0: string, 1: int}|null Null when no request could be built.
	 */
	public static function config_parts( $endpoint ) {
		$normalized = self::normalize( $endpoint );

		if ( is_string( $normalized ) && preg_match( '#^(https?://(?:\[[^\]]+\]|[^:]+)):(\d+)$#', $normalized, $parts ) ) {
			return [ $parts[1], (int) $parts[2] ];
		}

		try {
			$uri = UriResolver::resolve( new Uri( trim( (string) $endpoint ) . ':' . self::DEFAULT_PORT ), new Uri( '/collections' ) );
		} catch ( \Throwable $e ) {
			return null;
		}

		$scheme = strtolower( $uri->getScheme() );
		$host   = strtolower( $uri->getHost() );

		if ( '' === $host || ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return null;
		}

		return [ $scheme . '://' . $host, $uri->getPort() ?? ( 'https' === $scheme ? 443 : 80 ) ];
	}

	/**
	 * Refuse an endpoint that resolves to a loopback, private, link-local or
	 * reserved address, unless private endpoints are allowed. By default they
	 * are, except for multisite users who are not super admins.
	 *
	 * The address can change after this check (DNS rebinding); it only stops
	 * the endpoint from naming an internal host outright.
	 *
	 * @since 2.1.0
	 *
	 * @param string $endpoint Normalized endpoint.
	 *
	 * @return true|\WP_Error
	 */
	public static function check_address( $endpoint ) {
		/**
		 * Whether the Qdrant endpoint may point at a private address.
		 *
		 * @since 2.1.0
		 *
		 * @param bool   $allow    Default: true, except for a multisite user who is not a super admin.
		 * @param string $endpoint The endpoint being saved.
		 */
		if ( apply_filters( 'hyve_qdrant_allow_private_endpoint', ! is_multisite() || is_super_admin(), $endpoint ) ) {
			return true;
		}

		$host = (string) wp_parse_url( $endpoint, PHP_URL_HOST );
		$ips  = self::resolve( trim( $host, '[]' ) );

		if ( empty( $ips ) ) {
			return new \WP_Error( 'qdrant_endpoint_unresolved', __( 'The Qdrant endpoint host could not be resolved.', 'hyve-lite' ) );
		}

		foreach ( $ips as $ip ) {
			if ( ! self::is_public_ip( $ip ) ) {
				return new \WP_Error( 'qdrant_endpoint_private', __( 'The Qdrant endpoint must be a public address. Ask your network administrator to allow private Qdrant endpoints.', 'hyve-lite' ) );
			}
		}

		return true;
	}

	/**
	 * Every A and AAAA address of a host; a literal IP resolves to itself.
	 *
	 * @param string $host Host.
	 *
	 * @return array<int, string>
	 */
	private static function resolve( $host ) {
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return [ $host ];
		}

		$ips = gethostbynamel( $host );
		$ips = is_array( $ips ) ? $ips : [];

		if ( function_exists( 'dns_get_record' ) ) {
			$records = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed lookup is an empty result.

			foreach ( is_array( $records ) ? $records : [] as $record ) {
				if ( ! empty( $record['ipv6'] ) ) {
					$ips[] = $record['ipv6'];
				}
			}
		}

		return array_values( array_unique( $ips ) );
	}

	/**
	 * Whether an address is public. IPv4 written inside IPv6 (mapped,
	 * compatible, NAT64, 6to4) is judged by the IPv4 address, whatever the
	 * PHP version's filter does with it.
	 *
	 * @since 2.1.0
	 *
	 * @param string $ip Address.
	 *
	 * @return bool
	 */
	public static function is_public_ip( $ip ) {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		$packed = (string) inet_pton( $ip );

		// The list, not PHP's filter alone, whose ranges vary by version. Checked
		// before the embedded IPv4: a local-use NAT64 prefix is never public.
		foreach ( self::NON_PUBLIC as $range ) {
			if ( self::in_range( $packed, $range ) ) {
				return false;
			}
		}

		$embedded = 16 === strlen( $packed ) ? self::embedded_ipv4( $packed ) : null;

		if ( null !== $embedded ) {
			return self::is_public_ip( $embedded );
		}

		return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Whether a packed address is inside a CIDR range of the same family.
	 *
	 * @param string $packed Address from inet_pton().
	 * @param string $range  CIDR range.
	 *
	 * @return bool
	 */
	private static function in_range( $packed, $range ) {
		list( $network, $bits ) = explode( '/', $range );

		$network = (string) inet_pton( $network );
		$bytes   = intdiv( (int) $bits, 8 );
		$rest    = (int) $bits % 8;

		if ( strlen( $network ) !== strlen( $packed ) || substr( $packed, 0, $bytes ) !== substr( $network, 0, $bytes ) ) {
			return false;
		}

		$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;

		return 0 === $rest || ( ord( $packed[ $bytes ] ) & $mask ) === ( ord( $network[ $bytes ] ) & $mask );
	}

	/**
	 * The IPv4 address carried in an IPv6 one, if any.
	 *
	 * @param string $packed 16 bytes.
	 *
	 * @return string|null
	 */
	private static function embedded_ipv4( $packed ) {
		$prefix = substr( $packed, 0, 12 );

		// ::ffff:0:0/96 mapped, ::/96 compatible (not :: or ::1), 64:ff9b::/96 NAT64.
		if ( str_repeat( "\0", 10 ) . "\xff\xff" === $prefix || "\0\x64\xff\x9b" . str_repeat( "\0", 8 ) === $prefix || ( str_repeat( "\0", 12 ) === $prefix && ltrim( substr( $packed, 12 ), "\0" ) !== '' && "\0\0\0\x01" !== substr( $packed, 12 ) ) ) {
			return (string) inet_ntop( substr( $packed, 12 ) );
		}

		// 2002::/16 6to4.
		if ( "\x20\x02" === substr( $packed, 0, 2 ) ) {
			return (string) inet_ntop( substr( $packed, 2, 4 ) );
		}

		return null;
	}
}
