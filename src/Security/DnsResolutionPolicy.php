<?php
/**
 * Shared fail-closed DNS resolution policy for outbound HTTP targets.
 *
 * @package WickedEvolutions\Mycelium\Security
 */

namespace WickedEvolutions\Mycelium\Security;

defined( 'ABSPATH' ) || exit;

final class DnsResolutionPolicy {

	/** Strip URL brackets from an IPv6 host literal. */
	public static function normalize_host( $host ) {
		$host = is_string( $host ) ? trim( $host ) : '';
		if ( strlen( $host ) >= 2 && '[' === $host[0] && ']' === substr( $host, -1 ) ) {
			return substr( $host, 1, -1 );
		}
		return $host;
	}

	/**
	 * Resolve every A and AAAA answer for a host.
	 *
	 * An injected resolver may return one string or an array of strings. Invalid
	 * entries are retained so all_global() rejects the complete answer set.
	 *
	 * @return string[]
	 */
	public static function resolve_all( $host, ?callable $resolver = null ) {
		$host = self::normalize_host( $host );
		if ( '' === $host ) {
			return array();
		}
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return array( $host );
		}

		if ( null !== $resolver ) {
			return self::normalize_answers( $resolver( $host ) );
		}

		$answers = array();
		if ( function_exists( 'dns_get_record' ) && defined( 'DNS_A' ) && defined( 'DNS_AAAA' ) ) {
			$records = @dns_get_record( $host, DNS_A | DNS_AAAA );
			if ( is_array( $records ) ) {
				foreach ( $records as $record ) {
					if ( isset( $record['ip'] ) ) {
						$answers[] = $record['ip'];
					}
					if ( isset( $record['ipv6'] ) ) {
						$answers[] = $record['ipv6'];
					}
				}
			}
		}

		if ( array() === $answers && function_exists( 'gethostbynamel' ) ) {
			$ipv4 = @gethostbynamel( $host );
			if ( is_array( $ipv4 ) ) {
				$answers = $ipv4;
			}
		}

		return self::normalize_answers( $answers );
	}

	/** A DNS answer set is usable only when every address is globally reachable. */
	public static function all_global( array $addresses ) {
		if ( array() === $addresses ) {
			return false;
		}
		foreach ( $addresses as $address ) {
			if ( ! GlobalIpAddress::is_global( $address ) ) {
				return false;
			}
		}
		return true;
	}

	/** Build one CURLOPT_RESOLVE entry from a validated address. */
	public static function curl_resolve_entry( $host, $port, $address ) {
		$host    = self::normalize_host( $host );
		$curl_ip = false !== strpos( (string) $address, ':' ) ? '[' . $address . ']' : $address;
		return $host . ':' . (int) $port . ':' . $curl_ip;
	}

	/** @return string[] */
	private static function normalize_answers( $answers ) {
		$answers = is_array( $answers ) ? $answers : array( $answers );
		$out     = array();
		foreach ( $answers as $answer ) {
			if ( ! is_string( $answer ) ) {
				$out[] = '';
				continue;
			}
			$answer = self::normalize_host( $answer );
			if ( ! in_array( $answer, $out, true ) ) {
				$out[] = $answer;
			}
		}
		return $out;
	}
}
