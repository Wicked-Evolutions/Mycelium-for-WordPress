<?php
/**
 * Loop\Jobs — JobExecutionGuard: a per-job execution lease.
 *
 * @package WickedEvolutions\Mycelium\Loop\Jobs
 */

namespace WickedEvolutions\Mycelium\Loop\Jobs;

defined( 'ABSPATH' ) || exit;

final class JobExecutionGuard {

	const OPTION_PREFIX       = '_mycelium_job_lock_';
	const DEFAULT_LEASE_TTL   = 3600;
	const WALL_TIME_GRACE_TTL = 60;

	/** @var array<string,string> Locks held by this PHP process. */
	private static $held = array();

	/**
	 * Acquire a lease for one job.
	 *
	 * WordPress add_option() is backed by a unique option name, making acquisition
	 * atomic across concurrent requests. The process-local map keeps the same property
	 * on degraded hosts where the option API is unavailable.
	 *
	 * @param array $job
	 * @return array|null Opaque lease data, or null when another run owns the job.
	 */
	public function acquire( array $job ) {
		$key = $this->key_for( $job );
		if ( isset( self::$held[ $key ] ) ) {
			return null;
		}

		$token              = hash( 'sha256', $key . uniqid( '', true ) . microtime( true ) );
		self::$held[ $key ] = $token;
		$lease              = array(
			'key'        => $key,
			'token'      => $token,
			'expires_at' => time() + $this->lease_seconds( $job ),
		);

		if ( ! function_exists( 'add_option' ) ) {
			return $lease;
		}
		if ( add_option( $key, $lease, '', false ) ) {
			return $lease;
		}

		// Recover a lease left behind by a terminated request with a compare-and-swap;
		// only the worker that still sees this exact expired value can take ownership.
		$existing = function_exists( 'get_option' ) ? get_option( $key, null ) : null;
		if ( is_array( $existing )
			&& isset( $existing['expires_at'] )
			&& (int) $existing['expires_at'] < time()
			&& $this->replace_expired_lease( $key, $existing, $lease ) ) {
			return $lease;
		}

		unset( self::$held[ $key ] );
		return null;
	}

	/**
	 * Release a lease only when it is still owned by this run.
	 *
	 * @param array $lease Opaque value returned by acquire().
	 * @return void
	 */
	public function release( array $lease ) {
		$key   = (string) ( $lease['key'] ?? '' );
		$token = (string) ( $lease['token'] ?? '' );
		if ( '' === $key || '' === $token ) {
			return;
		}

		$this->delete_owned_lease( $key, $lease );
		if ( isset( self::$held[ $key ] ) && hash_equals( $token, (string) self::$held[ $key ] ) ) {
			unset( self::$held[ $key ] );
		}
	}

	/**
	 * Atomically delete only the exact lease value returned to this owner.
	 *
	 * There is deliberately no delete_option() fallback: its name-only delete
	 * cannot prevent an expired owner from removing a successor lease.
	 *
	 * @param string $key
	 * @param array  $lease
	 * @return bool
	 */
	private function delete_owned_lease( $key, array $lease ) {
		global $wpdb;
		if ( ! isset( $wpdb )
			|| ! is_object( $wpdb )
			|| ! isset( $wpdb->options )
			|| ! method_exists( $wpdb, 'delete' )
			|| ! function_exists( 'maybe_serialize' ) ) {
			return false;
		}

		try {
			$deleted = $wpdb->delete(
				$wpdb->options,
				array(
					'option_name'  => (string) $key,
					'option_value' => maybe_serialize( $lease ),
				),
				array( '%s', '%s' )
			);
		} catch ( \Throwable $error ) {
			return false;
		}

		if ( 1 !== (int) $deleted ) {
			return false;
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $key, 'options' );
		}
		return true;
	}

	/**
	 * @param array $job
	 * @return string
	 */
	private function key_for( array $job ) {
		if ( ! empty( $job['id'] ) ) {
			$identity = 'id:' . (int) $job['id'];
		} elseif ( '' !== (string) ( $job['slug'] ?? '' ) ) {
			$identity = 'slug:' . (string) $job['slug'];
		} else {
			$identity = 'definition:' . wp_json_encode( array(
				'agent_slug' => (string) ( $job['agent_slug'] ?? '' ),
				'objective'  => (string) ( $job['objective'] ?? '' ),
				'schedule'   => $job['schedule'] ?? array(),
			) );
		}
		return self::OPTION_PREFIX . substr( hash( 'sha256', $identity ), 0, 40 );
	}

	/**
	 * Atomically replace one exact expired option value without a delete gap.
	 *
	 * @param string $key
	 * @param array  $existing
	 * @param array  $lease
	 * @return bool
	 */
	private function replace_expired_lease( $key, array $existing, array $lease ) {
		global $wpdb;
		if ( ! isset( $wpdb )
			|| ! is_object( $wpdb )
			|| ! isset( $wpdb->options )
			|| ! method_exists( $wpdb, 'update' )
			|| ! function_exists( 'maybe_serialize' ) ) {
			return false;
		}

		$updated = $wpdb->update(
			$wpdb->options,
			array( 'option_value' => maybe_serialize( $lease ) ),
			array(
				'option_name'  => (string) $key,
				'option_value' => maybe_serialize( $existing ),
			)
		);
		if ( 1 !== (int) $updated ) {
			return false;
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $key, 'options' );
		}
		return true;
	}

	/**
	 * @param array $job
	 * @return int
	 */
	private function lease_seconds( array $job ) {
		$wall = is_array( $job['budget'] ?? null ) ? (float) ( $job['budget']['max_wall_seconds'] ?? 0 ) : 0.0;
		return max( self::DEFAULT_LEASE_TTL, (int) ceil( $wall ) + self::WALL_TIME_GRACE_TTL );
	}
}
