<?php
/**
 * Shared optimistic-concurrency input validation.
 *
 * @package WickedEvolutions\AbilitiesForAI\Knowledge
 */

namespace WickedEvolutions\AbilitiesForAI\Knowledge;

defined( 'ABSPATH' ) || exit;

final class ExpectedVersion {

	/**
	 * Read a positive expected_version from an input array.
	 *
	 * @param mixed $input Request or ability input.
	 * @return int|\WP_Error
	 */
	public static function from_input( $input ) {
		if ( ! is_array( $input )
			|| ! array_key_exists( 'expected_version', $input )
		) {
			return self::missing_error();
		}

		$value = $input['expected_version'];
		if ( is_int( $value ) && $value > 0 ) {
			return $value;
		}
		if ( is_string( $value ) && preg_match( '/^[1-9][0-9]*$/', $value ) ) {
			$maximum = (string) PHP_INT_MAX;
			if ( strlen( $value ) > strlen( $maximum )
				|| ( strlen( $value ) === strlen( $maximum ) && strcmp( $value, $maximum ) > 0 )
			) {
				return self::missing_error();
			}
			$version = (int) $value;
			if ( $version > 0 && (string) $version === $value ) {
				return $version;
			}
		}

		return self::missing_error();
	}

	/**
	 * Build the stable public precondition error.
	 *
	 * @return \WP_Error
	 */
	public static function missing_error() {
		return new \WP_Error(
			'missing_expected_version',
			__( 'An expected_version from the loaded document is required.', 'abilities-for-ai' ),
			array( 'status' => 428 )
		);
	}
}
