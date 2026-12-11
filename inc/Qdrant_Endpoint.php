<?php
/**
 * Qdrant endpoint validation.
 *
 * @package Codeinwp/HyveLite
 */

namespace ThemeIsle\HyveLite;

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
		$error    = new \WP_Error( 'qdrant_endpoint_invalid', __( 'Enter the Qdrant endpoint as a URL with only a scheme, host and optional port, for example https://your-cluster.qdrant.io:6333.', 'hyve-lite' ) );

		// A query or fragment would push the appended port out of the authority.
		if ( '' === $endpoint || preg_match( '/[\s?#@\\\\]/', $endpoint ) ) {
			return $error;
		}

		$parts = wp_parse_url( $endpoint );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ), [ 'http', 'https' ], true ) ) {
			return $error;
		}

		if ( ( isset( $parts['path'] ) && '/' !== $parts['path'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return $error;
		}

		$host = strtolower( $parts['host'] );

		if ( ! preg_match( '/^[a-z0-9_](?:[a-z0-9_-]*[a-z0-9_])?(?:\.[a-z0-9_](?:[a-z0-9_-]*[a-z0-9_])?)*$/', $host ) && ! ( preg_match( '/^\[([0-9a-f:.]+)\]$/', $host, $literal ) && filter_var( $literal[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) ) {
			return $error;
		}

		$normalized = strtolower( $parts['scheme'] ) . '://' . $host;

		// wp_parse_url() already fails on a port outside 1-65535.
		if ( isset( $parts['port'] ) ) {
			$normalized .= ':' . $parts['port'];
		}

		return $normalized;
	}

	/**
	 * Host and port for the Qdrant client. An endpoint without an explicit
	 * port, or stored before validation existed, is passed through as before.
	 *
	 * @since 2.1.0
	 *
	 * @param string $endpoint Stored endpoint.
	 *
	 * @return array{0: string, 1: int}
	 */
	public static function config_parts( $endpoint ) {
		$normalized = self::normalize( $endpoint );

		if ( is_string( $normalized ) && preg_match( '#^(https?://(?:\[[^\]]+\]|[^:]+)):(\d+)$#', $normalized, $parts ) ) {
			return [ $parts[1], (int) $parts[2] ];
		}

		return [ $endpoint, self::DEFAULT_PORT ];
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

		if ( 16 === strlen( $packed ) ) {
			$embedded = self::embedded_ipv4( $packed );

			if ( null !== $embedded ) {
				return self::is_public_ip( $embedded );
			}

			// Unspecified, loopback, unique local fc00::/7 and link-local fe80::/10, on every PHP version.
			if ( '' === ltrim( substr( $packed, 0, 15 ), "\0" ) || 0xfc === ( ord( $packed[0] ) & 0xfe ) || ( 0xfe === ord( $packed[0] ) && 0x80 === ( ord( $packed[1] ) & 0xc0 ) ) ) {
				return false;
			}
		} elseif ( 100 === ord( $packed[0] ) && 64 === ( ord( $packed[1] ) & 0xc0 ) ) {
			// Carrier-grade NAT 100.64.0.0/10.
			return false;
		}

		return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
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
