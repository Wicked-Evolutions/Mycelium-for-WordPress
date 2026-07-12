<?php
/**
 * Fail-closed classification of globally reachable IP addresses.
 *
 * @package WickedEvolutions\Mycelium\Security
 */

namespace WickedEvolutions\Mycelium\Security;

defined( 'ABSPATH' ) || exit;

final class GlobalIpAddress {
	/**
	 * IPv4 ranges that must never be used as an outbound SSRF target.
	 *
	 * @var string[]
	 */
	private const NON_GLOBAL_IPV4 = array(
		'0.0.0.0/8',       // Current network and unspecified addresses.
		'10.0.0.0/8',      // Private use.
		'100.64.0.0/10',   // Shared carrier-grade NAT space.
		'127.0.0.0/8',     // Loopback.
		'169.254.0.0/16',  // Link-local, including cloud metadata endpoints.
		'172.16.0.0/12',   // Private use.
		'192.0.0.0/24',    // IETF protocol assignments; exceptions are allowlisted below.
		'192.0.2.0/24',    // Documentation TEST-NET-1.
		'192.88.99.0/24',  // Deprecated 6to4 relay anycast.
		'192.168.0.0/16',  // Private use.
		'198.18.0.0/15',   // Benchmarking.
		'198.51.100.0/24', // Documentation TEST-NET-2.
		'203.0.113.0/24',  // Documentation TEST-NET-3.
		'224.0.0.0/4',     // Multicast.
		'240.0.0.0/4',     // Reserved and limited broadcast.
	);

	/** @var string[] */
	private const GLOBAL_IPV4_EXCEPTIONS = array(
		'192.0.0.9/32',  // Port Control Protocol anycast.
		'192.0.0.10/32', // TURN anycast.
	);

	/**
	 * Non-global IPv6 allocations inside or adjacent to global unicast space.
	 *
	 * @var string[]
	 */
	private const NON_GLOBAL_IPV6 = array(
		'::/96',           // Unspecified, loopback, and deprecated IPv4-compatible space.
		'::ffff:0:0/96',   // IPv4-mapped addresses are not wire-routable IPv6 destinations.
		'64:ff9b:1::/48',  // Local-use IPv4/IPv6 translation prefix.
		'100::/64',        // Discard-only.
		'100:0:0:1::/64',  // Dummy IPv6 prefix.
		'2001::/23',       // IETF protocol assignments; global exceptions are allowlisted below.
		'2001:db8::/32',   // Documentation.
		'2002::/16',       // Deprecated 6to4 transition space.
		'3fff::/20',       // Documentation.
		'5f00::/16',       // Segment-routing SIDs, not globally reachable.
		'fc00::/7',        // Unique-local.
		'fec0::/10',       // Deprecated site-local.
		'fe80::/10',       // Link-local.
		'ff00::/8',        // Multicast.
	);

	/** @var string[] */
	private const GLOBAL_IPV6_EXCEPTIONS = array(
		'2001:1::1/128',   // Port Control Protocol anycast.
		'2001:1::2/128',   // TURN anycast.
		'2001:1::3/128',   // DNS-SD service registration anycast.
		'2001:3::/32',     // Automatic Multicast Tunneling.
		'2001:4:112::/48', // AS112-v6.
		'2001:20::/28',    // ORCHIDv2.
		'2001:30::/28',    // Drone Remote ID entity tags.
	);

	/**
	 * Determine whether an address is safe to treat as globally reachable.
	 *
	 * @param mixed $ip Candidate IP literal.
	 * @return bool
	 */
	public static function is_global( $ip ) {
		if ( ! is_string( $ip ) || false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			if ( self::matches_any( $ip, self::GLOBAL_IPV4_EXCEPTIONS ) ) {
				return true;
			}
			return ! self::matches_any( $ip, self::NON_GLOBAL_IPV4 );
		}

		// The well-known NAT64 prefix is globally reachable only when its embedded
		// IPv4 destination is itself global.
		if ( self::matches_cidr( $ip, '64:ff9b::/96' ) ) {
			$binary = inet_pton( $ip );
			$mapped = false === $binary ? false : inet_ntop( substr( $binary, 12, 4 ) );
			return is_string( $mapped ) && self::is_global( $mapped );
		}

		if ( self::matches_any( $ip, self::GLOBAL_IPV6_EXCEPTIONS ) ) {
			return true;
		}
		if ( self::matches_any( $ip, self::NON_GLOBAL_IPV6 ) ) {
			return false;
		}

		// IANA global-unicast allocations currently occupy 2000::/3. Keeping this
		// positive envelope makes unallocated IPv6 space fail closed.
		return self::matches_cidr( $ip, '2000::/3' );
	}

	/**
	 * @param string   $ip     IP literal.
	 * @param string[] $ranges CIDR ranges.
	 * @return bool
	 */
	private static function matches_any( $ip, array $ranges ) {
		foreach ( $ranges as $range ) {
			if ( self::matches_cidr( $ip, $range ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Compare an IP literal against an IPv4 or IPv6 CIDR using packed bytes.
	 *
	 * @param string $ip   IP literal.
	 * @param string $cidr Network and prefix length.
	 * @return bool
	 */
	private static function matches_cidr( $ip, $cidr ) {
		list( $network, $prefix_text ) = explode( '/', $cidr, 2 );
		$address_binary                = @inet_pton( $ip );
		$network_binary                = @inet_pton( $network );
		if ( false === $address_binary || false === $network_binary || strlen( $address_binary ) !== strlen( $network_binary ) ) {
			return false;
		}

		$prefix = (int) $prefix_text;
		$bits   = strlen( $address_binary ) * 8;
		if ( $prefix < 0 || $prefix > $bits ) {
			return false;
		}

		$bytes = intdiv( $prefix, 8 );
		if ( $bytes > 0 && substr( $address_binary, 0, $bytes ) !== substr( $network_binary, 0, $bytes ) ) {
			return false;
		}
		$remaining = $prefix % 8;
		if ( 0 === $remaining ) {
			return true;
		}

		$mask = ( 0xff << ( 8 - $remaining ) ) & 0xff;
		return ( ord( $address_binary[ $bytes ] ) & $mask ) === ( ord( $network_binary[ $bytes ] ) & $mask );
	}
}
