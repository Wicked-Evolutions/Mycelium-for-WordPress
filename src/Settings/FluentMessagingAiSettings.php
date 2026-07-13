<?php
/**
 * Disabled-by-default configuration for the authenticated member messaging bridge.
 *
 * @package WickedEvolutions\Mycelium\Settings
 */

namespace WickedEvolutions\Mycelium\Settings;

defined( 'ABSPATH' ) || exit;

final class FluentMessagingAiSettings {

	const OPTION = 'mycelium_fm_ai_config';
	const STATE_PREFIX = 'mycelium_fm_ai_state_';

	/** @return array{enabled:bool,ai_sender_user_id:int,agent_slug:string} */
	public static function get() {
		$stored = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'enabled'           => true === ( $stored['enabled'] ?? false ),
			'ai_sender_user_id' => self::positive_id( $stored['ai_sender_user_id'] ?? 0 ),
			'agent_slug'        => self::agent_slug( $stored['agent_slug'] ?? '' ),
		);
	}

	/**
	 * Store only the three canonical configuration fields.
	 *
	 * @param array $input Raw configuration.
	 * @return array|\WP_Error
	 */
	public static function set( array $input ) {
		$next = self::candidate( $input );
		if ( is_wp_error( $next ) ) {
			return $next;
		}

		if ( ! function_exists( 'update_option' ) || ! update_option( self::OPTION, $next, false ) ) {
			$stored = self::get();
			if ( $stored !== $next ) {
				return new \WP_Error( 'mycelium_member_messaging_write_failed', 'Member messaging configuration could not be persisted.', array( 'status' => 500 ) );
			}
		}
		return $next;
	}

	/** Validate a partial update without persisting it. */
	public static function candidate( array $input ) {
		$current = self::get();
		$next    = array(
			'enabled'           => array_key_exists( 'enabled', $input ) ? true === $input['enabled'] : $current['enabled'],
			'ai_sender_user_id' => array_key_exists( 'ai_sender_user_id', $input ) ? self::positive_id( $input['ai_sender_user_id'] ) : $current['ai_sender_user_id'],
			'agent_slug'        => array_key_exists( 'agent_slug', $input ) ? self::agent_slug( $input['agent_slug'] ) : $current['agent_slug'],
		);

		if ( array_key_exists( 'ai_sender_user_id', $input ) && 0 === $next['ai_sender_user_id'] && 0 !== $input['ai_sender_user_id'] && '0' !== $input['ai_sender_user_id'] ) {
			return new \WP_Error( 'mycelium_member_messaging_invalid_sender', 'ai_sender_user_id must be a positive integer or zero while disabled.', array( 'status' => 400 ) );
		}
		if ( array_key_exists( 'agent_slug', $input )
			&& ( ! is_string( $input['agent_slug'] ) || ( '' !== trim( $input['agent_slug'] ) && '' === $next['agent_slug'] ) ) ) {
			return new \WP_Error( 'mycelium_member_messaging_invalid_agent', 'agent_slug must be a canonical kebab-case slug.', array( 'status' => 400 ) );
		}
		if ( $next['enabled'] && ( $next['ai_sender_user_id'] < 1 || '' === $next['agent_slug'] ) ) {
			return new \WP_Error( 'mycelium_member_messaging_incomplete', 'A valid AI sender and agent slug are required before enabling member messaging.', array( 'status' => 400 ) );
		}

		return $next;
	}

	/** @param mixed $value @return int */
	private static function positive_id( $value ) {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}
		if ( is_string( $value ) && preg_match( '/\A[1-9][0-9]*\z/', $value ) ) {
			$id = (int) $value;
			return $id > 0 && (string) $id === $value ? $id : 0;
		}
		return 0;
	}

	/** @param mixed $value @return string */
	private static function agent_slug( $value ) {
		$value = is_string( $value ) ? trim( $value ) : '';
		return preg_match( '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $value ) ? $value : '';
	}
}
