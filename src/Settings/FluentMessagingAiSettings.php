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
	const SCHEMA_VERSION = 1;
	const MAX_WRITE_ATTEMPTS = 5;

	/** @return array{schema_version:int,revision:int,enabled:bool,ai_sender_user_id:int,agent_slug:string} */
	public static function get() {
		$missing = new \stdClass();
		$stored  = function_exists( 'get_option' ) ? get_option( self::OPTION, $missing ) : $missing;
		return self::normalize( $stored, $missing === $stored );
	}

	/** Bypass the per-request option cache for security-sensitive checkpoints. */
	public static function get_authoritative() {
		$raw = self::read_raw();
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		$valid = self::validate_stored_generation( $raw );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		return self::normalize( $raw['value'], ! $raw['exists'] );
	}

	/** Normalize one stored record without trusting caller-supplied generation data. */
	private static function normalize( $stored, $missing = false ) {
		$stored = is_array( $stored ) ? $stored : array();
		$schema = is_int( $stored['schema_version'] ?? null ) ? $stored['schema_version'] : 0;
		$revision = is_int( $stored['revision'] ?? null ) && $stored['revision'] >= 0 ? $stored['revision'] : 0;
		return array(
			'schema_version'    => $missing ? self::SCHEMA_VERSION : $schema,
			'revision'          => $revision,
			'enabled'           => true === ( $stored['enabled'] ?? false ),
			'ai_sender_user_id' => self::positive_id( $stored['ai_sender_user_id'] ?? 0 ),
			'agent_slug'        => self::agent_slug( $stored['agent_slug'] ?? '' ),
		);
	}

	/**
	 * Store one canonical revisioned record with bounded exact-value CAS retries.
	 *
	 * @param array         $input     Raw partial configuration.
	 * @param callable|null $readiness Optional exact-candidate readiness validator.
	 * @return array|\WP_Error
	 */
	public static function set( array $input, $readiness = null ) {
		for ( $attempt = 0; $attempt < self::MAX_WRITE_ATTEMPTS; $attempt++ ) {
			$raw = self::read_raw();
			if ( is_wp_error( $raw ) ) {
				return $raw;
			}
			$valid_stored = self::validate_stored_generation( $raw );
			if ( is_wp_error( $valid_stored ) ) {
				return $valid_stored;
			}
			$current = self::normalize( $raw['value'], ! $raw['exists'] );
			$next    = self::candidate_from( $input, $current );
			if ( is_wp_error( $next ) ) {
				return $next;
			}
			$valid_generation = $raw['exists']
				&& self::SCHEMA_VERSION === $current['schema_version']
				&& $current['revision'] > 0;
			$changed = ! $valid_generation || self::effective_tuple( $next ) !== self::effective_tuple( $current );
			if ( ! $changed ) {
				return $current;
			}
			if ( PHP_INT_MAX === $current['revision'] ) {
				return new \WP_Error( 'mycelium_member_messaging_revision_exhausted', 'Member messaging configuration revision cannot advance safely.', array( 'status' => 409 ) );
			}
			$next['schema_version'] = self::SCHEMA_VERSION;
			$next['revision']       = $current['revision'] > 0 ? $current['revision'] + 1 : 1;

			if ( $next['enabled'] ) {
				if ( ! is_callable( $readiness ) ) {
					return new \WP_Error( 'mycelium_member_messaging_readiness_required', 'Enabled member messaging configuration requires an exact readiness check.', array( 'status' => 409 ) );
				}
				$ready = call_user_func( $readiness, $next );
				if ( is_wp_error( $ready ) ) {
					return $ready;
				}
				if ( ! is_array( $ready ) || empty( $ready['ready'] ) ) {
					$issues = is_array( $ready ) && is_array( $ready['issues'] ?? null ) ? $ready['issues'] : array();
					return new \WP_Error( 'mycelium_member_messaging_not_ready', 'Member messaging cannot be enabled until every readiness issue is resolved.', array( 'status' => 409, 'issues' => $issues ) );
				}
			}

			$written = self::compare_and_write( $raw, $next );
			if ( is_wp_error( $written ) ) {
				return $written;
			}
			if ( $written ) {
				return $next;
			}
		}

		return new \WP_Error( 'mycelium_member_messaging_write_conflict', 'Member messaging configuration changed concurrently; retry the update.', array( 'status' => 409 ) );
	}

	/** Validate a partial update without persisting it. */
	public static function candidate( array $input ) {
		return self::candidate_from( $input, self::get() );
	}

	/** Validate a partial input against one exact canonical base record. */
	private static function candidate_from( array $input, array $current ) {
		$next    = array(
			'schema_version'    => (int) ( $current['schema_version'] ?? 0 ),
			'revision'          => (int) ( $current['revision'] ?? 0 ),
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

	/** @return array{bool,int,string} */
	private static function effective_tuple( array $config ) {
		return array( true === $config['enabled'], (int) $config['ai_sender_user_id'], (string) $config['agent_slug'] );
	}

	/** Reject malformed modern generations; only a field-free legacy row may migrate. */
	private static function validate_stored_generation( array $raw ) {
		if ( ! $raw['exists'] ) {
			return true;
		}
		$value = $raw['value'];
		$has_schema = array_key_exists( 'schema_version', $value );
		$has_revision = array_key_exists( 'revision', $value );
		if ( ! $has_schema && ! $has_revision ) {
			return true;
		}
		if ( ! $has_schema || ! $has_revision
			|| ! is_int( $value['schema_version'] ) || self::SCHEMA_VERSION !== $value['schema_version']
			|| ! is_int( $value['revision'] ) || $value['revision'] < 1 ) {
			return new \WP_Error( 'mycelium_member_messaging_record_invalid', 'Member messaging configuration generation is malformed.', array( 'status' => 409 ) );
		}
		return true;
	}

	/** Read the exact serialized row used by the compare-and-swap. */
	private static function read_raw() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->options )
			|| ! is_callable( array( $wpdb, 'prepare' ) ) || ! is_callable( array( $wpdb, 'get_results' ) ) ) {
			return new \WP_Error( 'mycelium_member_messaging_storage_unavailable', 'Member messaging configuration storage is unavailable.', array( 'status' => 503 ) );
		}
		try {
			$rows = $wpdb->get_results( $wpdb->prepare(
				'SELECT option_value FROM %i WHERE BINARY option_name = BINARY %s LIMIT 1',
				$wpdb->options,
				self::OPTION
			) );
		} catch ( \Throwable $throwable ) {
			return new \WP_Error( 'mycelium_member_messaging_storage_unavailable', 'Member messaging configuration storage is unavailable.', array( 'status' => 503 ) );
		}
		if ( ! is_array( $rows ) ) {
			return new \WP_Error( 'mycelium_member_messaging_storage_unavailable', 'Member messaging configuration storage is unavailable.', array( 'status' => 503 ) );
		}
		if ( array() === $rows ) {
			return array( 'exists' => false, 'raw' => null, 'value' => array() );
		}
		$row = reset( $rows );
		$raw = is_object( $row ) ? ( $row->option_value ?? null ) : null;
		if ( ! is_string( $raw ) ) {
			return new \WP_Error( 'mycelium_member_messaging_record_invalid', 'Member messaging configuration record is malformed.', array( 'status' => 409 ) );
		}
		$value = function_exists( 'maybe_unserialize' ) ? maybe_unserialize( $raw ) : @unserialize( $raw, array( 'allowed_classes' => false ) );
		if ( ! is_array( $value ) ) {
			return new \WP_Error( 'mycelium_member_messaging_record_invalid', 'Member messaging configuration record is malformed.', array( 'status' => 409 ) );
		}
		return array( 'exists' => true, 'raw' => $raw, 'value' => $value );
	}

	/** Attempt one exact prior-value write; false means a safe CAS conflict. */
	private static function compare_and_write( array $raw, array $next ) {
		global $wpdb;
		$encoded = function_exists( 'maybe_serialize' ) ? maybe_serialize( $next ) : serialize( $next );
		try {
			if ( ! $raw['exists'] ) {
				$changed = function_exists( 'add_option' ) && add_option( self::OPTION, $next, '', false );
			} else {
				if ( ! is_callable( array( $wpdb, 'query' ) ) ) {
					return new \WP_Error( 'mycelium_member_messaging_storage_unavailable', 'Member messaging configuration storage is unavailable.', array( 'status' => 503 ) );
				}
				$changed = 1 === $wpdb->query( $wpdb->prepare(
					'UPDATE %i SET option_value = %s, autoload = %s WHERE BINARY option_name = BINARY %s AND BINARY option_value = BINARY %s',
					$wpdb->options,
					$encoded,
					'off',
					self::OPTION,
					$raw['raw']
				) );
			}
		} catch ( \Throwable $throwable ) {
			return new \WP_Error( 'mycelium_member_messaging_write_failed', 'Member messaging configuration could not be persisted.', array( 'status' => 500 ) );
		}
		if ( ! $changed ) {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( self::OPTION, 'options' );
			}
			return false;
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::OPTION, 'options' );
		}
		$verified = self::read_raw();
		if ( is_wp_error( $verified ) || ! $verified['exists'] || ! hash_equals( $encoded, (string) $verified['raw'] ) ) {
			return new \WP_Error( 'mycelium_member_messaging_write_failed', 'Member messaging configuration write could not be verified.', array( 'status' => 500, 'operation_may_have_completed' => true ) );
		}
		return true;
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
