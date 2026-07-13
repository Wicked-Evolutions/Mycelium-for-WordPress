<?php
/**
 * Loop\Chat - ChatSessionLease: a connection-owned per-session execution lock.
 *
 * @package WickedEvolutions\Mycelium\Loop\Chat
 */

namespace WickedEvolutions\Mycelium\Loop\Chat;

defined( 'ABSPATH' ) || exit;

final class ChatSessionLease {

	const LOCK_PREFIX = 'mycelium_chat_';

	/** @var array<string,string> Locks held by this PHP process. */
	private static $held = array();

	/**
	 * Acquire the connection-owned lock for a chat session without waiting.
	 *
	 * MySQL advisory locks remain owned until explicitly released or the database
	 * connection closes. Unlike an expiring option lease, a live long-running turn
	 * therefore cannot be overtaken, while a terminated request cannot leave a stale
	 * lock behind indefinitely.
	 *
	 * @param int $session_id Chat-session document id.
	 * @return array|\WP_Error Opaque lock data or a typed busy/storage error.
	 */
	public function acquire( $session_id ) {
		return $this->acquire_key( $this->key_for( (int) $session_id ) );
	}

	/**
	 * Acquire the one connection-owned serialization lock for a Fluent thread.
	 *
	 * Generation-specific session documents must never create parallel execution
	 * lanes for the same native conversation.
	 *
	 * @param int $thread_id Fluent Messaging thread ID.
	 * @return array|\WP_Error
	 */
	public function acquire_fluent_thread( $thread_id ) {
		$thread_id = (int) $thread_id;
		if ( $thread_id < 1 ) {
			return $this->storage_error();
		}
		return $this->acquire_key( $this->key_for_scope( 'fluent-thread', $thread_id ) );
	}

	/** Acquire one already-namespaced advisory-lock key. */
	private function acquire_key( $key ) {
		if ( isset( self::$held[ $key ] ) ) {
			return $this->busy_error();
		}

		$wpdb = $this->lock_database();
		if ( null === $wpdb ) {
			return $this->storage_error();
		}

		try {
			$query = $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $key );
			if ( ! is_string( $query ) || '' === $query ) {
				return $this->storage_error();
			}
			$result = $wpdb->get_var( $query );
		} catch ( \Throwable $error ) {
			return $this->storage_error();
		}

		if ( '0' === (string) $result ) {
			return $this->busy_error();
		}
		if ( '1' !== (string) $result ) {
			return $this->storage_error();
		}
		try {
			$connection_id = $wpdb->get_var( 'SELECT CONNECTION_ID()' );
		} catch ( \Throwable $error ) {
			$connection_id = null;
		}
		if ( ! is_numeric( $connection_id ) || (int) $connection_id < 1 ) {
			$this->release_by_key( $wpdb, $key );
			return $this->storage_error();
		}

		$token              = hash( 'sha256', $key . uniqid( '', true ) . microtime( true ) );
		self::$held[ $key ] = $token;
		return array(
			'key'           => $key,
			'token'         => $token,
			'connection_id' => (int) $connection_id,
		);
	}

	/**
	 * Verify that the current WordPress DB connection still owns this lock.
	 *
	 * WordPress can reconnect transparently after a dropped connection. That new
	 * connection must never inherit authority from the process-local token.
	 *
	 * @param array $lease Opaque value returned by acquire().
	 * @return true|\WP_Error
	 */
	public function verify( array $lease ) {
		$key           = (string) ( $lease['key'] ?? '' );
		$token         = (string) ( $lease['token'] ?? '' );
		$connection_id = (int) ( $lease['connection_id'] ?? 0 );
		if ( '' === $key || '' === $token || $connection_id < 1
			|| ! isset( self::$held[ $key ] )
			|| ! hash_equals( $token, (string) self::$held[ $key ] ) ) {
			return $this->lost_error();
		}

		$wpdb = $this->lock_database();
		if ( null === $wpdb ) {
			return $this->lost_error();
		}

		try {
			$query = $wpdb->prepare(
				'SELECT CASE WHEN CONNECTION_ID() = %d AND IS_USED_LOCK(%s) = %d THEN 1 ELSE 0 END',
				$connection_id,
				$key,
				$connection_id
			);
			$result = is_string( $query ) && '' !== $query ? $wpdb->get_var( $query ) : null;
		} catch ( \Throwable $error ) {
			$result = null;
		}

		return '1' === (string) $result ? true : $this->lost_error();
	}

	/**
	 * Release the exact lock acquired by this process and verify the result.
	 *
	 * @param array $lease Opaque value returned by acquire().
	 * @return true|\WP_Error True on release or a typed storage error.
	 */
	public function release( array $lease ) {
		$key   = (string) ( $lease['key'] ?? '' );
		$token = (string) ( $lease['token'] ?? '' );
		if ( '' === $key || '' === $token
			|| ! isset( self::$held[ $key ] )
			|| ! hash_equals( $token, (string) self::$held[ $key ] ) ) {
			return $this->release_error();
		}

		$verified = $this->verify( $lease );
		if ( is_wp_error( $verified ) ) {
			return $this->release_error();
		}

		$wpdb = $this->lock_database();
		if ( null === $wpdb ) {
			return $this->release_error();
		}

		if ( ! $this->release_by_key( $wpdb, $key ) ) {
			return $this->release_error();
		}

		unset( self::$held[ $key ] );
		return true;
	}

	/** @param int $session_id @return string */
	private function key_for( $session_id ) {
		return $this->key_for_scope( 'id', (int) $session_id );
	}

	/** @param string $scope @param int $id @return string */
	private function key_for_scope( $scope, $id ) {
		global $wpdb;
		$database = defined( 'DB_NAME' ) ? (string) DB_NAME : '';
		$prefix   = isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
		$identity = $database . ':' . $prefix . ':' . (string) $scope . ':' . (int) $id;
		return self::LOCK_PREFIX . substr( hash( 'sha256', $identity ), 0, 40 );
	}

	/** @param object $wpdb @param string $key @return bool */
	private function release_by_key( $wpdb, $key ) {
		try {
			$query = $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key );
			if ( ! is_string( $query ) || '' === $query ) {
				return false;
			}
			return '1' === (string) $wpdb->get_var( $query );
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/** @return object|null */
	private function lock_database() {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb )
			|| ! is_callable( array( $wpdb, 'prepare' ) )
			|| ! is_callable( array( $wpdb, 'get_var' ) ) ) {
			return null;
		}
		return $wpdb;
	}

	/** @return \WP_Error */
	private function busy_error() {
		return new \WP_Error(
			'mycelium_chat_session_busy',
			'This chat session already has an active turn or close operation.',
			array( 'status' => 409 )
		);
	}

	/** @return \WP_Error */
	private function storage_error() {
		return new \WP_Error(
			'mycelium_chat_lease_storage_error',
			'The chat session lock could not be acquired atomically.',
			array( 'status' => 503 )
		);
	}

	/** @return \WP_Error */
	private function release_error() {
		return new \WP_Error(
			'mycelium_chat_lease_release_error',
			'The chat operation may have completed, but its database lock could not be released. Do not retry automatically.',
			array(
				'status'                      => 503,
				'operation_may_have_completed' => true,
			)
		);
	}

	/** @return \WP_Error */
	private function lost_error() {
		return new \WP_Error(
			'mycelium_chat_lease_lost',
			'The chat operation lost its database lock and was stopped before further execution.',
			array( 'status' => 503 )
		);
	}
}
