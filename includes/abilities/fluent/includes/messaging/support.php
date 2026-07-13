<?php
/**
 * Security and validation helpers for the authenticated Messaging MVP.
 *
 * Kept local to the Messaging module so the inherited Fluent-wide helper
 * contract does not grow for issue #60.
 *
 * @package Fluent_Abilities
 */

defined( 'ABSPATH' ) || exit;

/**
 * Return a typed invalid-input error.
 *
 * @param string $message Public validation message.
 * @return WP_Error
 */
function fluent_abilities_messaging_invalid_input( $message ) {
	return fluent_abilities_error( 'ability_invalid_input', $message );
}

/**
 * Validate a positive integer without silently accepting fractions/garbage.
 *
 * @param mixed  $value Input value.
 * @param string $field Field name for the error.
 * @return int|WP_Error
 */
function fluent_abilities_messaging_positive_id( $value, $field ) {
	if ( is_int( $value ) ) {
		$id = $value;
	} elseif ( is_string( $value ) && preg_match( '/^[1-9][0-9]*$/', $value ) ) {
		$id = (int) $value;
	} else {
		return fluent_abilities_messaging_invalid_input( "{$field} must be a positive integer." );
	}

	return $id > 0 ? $id : fluent_abilities_messaging_invalid_input( "{$field} must be a positive integer." );
}

/**
 * Measure a string in characters where mbstring is available.
 *
 * @param string $value String value.
 * @return int
 */
function fluent_abilities_messaging_string_length( $value ) {
	return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
}

/**
 * Atomically claim a durable caller request key before a non-idempotent write.
 *
 * WordPress options provide a unique-name insert through add_option(), so two
 * concurrent transports cannot both execute the vendor write. Pending claims
 * are deliberately retained when persistence is unknown; this fails closed
 * against duplicate messages/threads until an operator reconciles the request.
 *
 * @param string $operation    Operation name.
 * @param int    $user_id      Authenticated principal.
 * @param int    $scope_id     Thread ID, or zero for thread creation.
 * @param mixed  $request_key  Caller-generated request key.
 * @param string $payload_hash Hash of the request semantics.
 * @return array|WP_Error
 */
function fluent_abilities_messaging_claim_request( $operation, $user_id, $scope_id, $request_key, $payload_hash ) {
	if ( ! is_string( $request_key )
		|| ! preg_match( '/\A[A-Za-z0-9._:-]{16,128}\z/', $request_key ) ) {
		return fluent_abilities_messaging_invalid_input( 'request_key must be 16 to 128 letters, numbers, dots, underscores, colons, or hyphens.' );
	}

	$fingerprint = hash( 'sha256', $operation . '|' . (int) $user_id . '|' . (int) $scope_id . '|' . $request_key );
	$option_name = 'mycelium_fm_request_' . $fingerprint;
	$existing    = get_option( $option_name, null );

	if ( is_array( $existing ) ) {
		if ( ! hash_equals( (string) ( $existing['payload_hash'] ?? '' ), $payload_hash ) ) {
			return fluent_abilities_error( 'idempotency_conflict', 'request_key was already used for different input.' );
		}
		if ( 'complete' === ( $existing['state'] ?? '' ) && is_array( $existing['result'] ?? null ) ) {
			return array( 'claimed' => false, 'result' => $existing['result'], 'option_name' => $option_name, 'fingerprint' => $fingerprint );
		}
		return new WP_Error(
			'request_in_progress',
			'This request was already claimed and its persistence state is not complete. Do not retry with a different key.',
			array( 'status' => 409, 'persistence_state' => 'unknown', 'retry_safe' => false )
		);
	}

	$record = array(
		'state'        => 'pending',
		'operation'    => $operation,
		'user_id'      => (int) $user_id,
		'scope_id'     => (int) $scope_id,
		'payload_hash' => $payload_hash,
		'created_at'   => time(),
	);
	if ( ! add_option( $option_name, $record, '', false ) ) {
		$existing = get_option( $option_name, null );
		if ( is_array( $existing ) && hash_equals( (string) ( $existing['payload_hash'] ?? '' ), $payload_hash )
			&& 'complete' === ( $existing['state'] ?? '' ) && is_array( $existing['result'] ?? null ) ) {
			return array( 'claimed' => false, 'result' => $existing['result'], 'option_name' => $option_name, 'fingerprint' => $fingerprint );
		}
		return new WP_Error(
			'request_in_progress',
			'This request was claimed concurrently. Do not retry with a different key.',
			array( 'status' => 409, 'persistence_state' => 'unknown', 'retry_safe' => false )
		);
	}

	return array( 'claimed' => true, 'option_name' => $option_name, 'fingerprint' => $fingerprint );
}

/** Complete a durable request claim with its replay-safe response. */
function fluent_abilities_messaging_complete_request( $claim, $result ) {
	$record = get_option( $claim['option_name'], array() );
	if ( ! is_array( $record ) ) {
		return false;
	}
	$record['state']      = 'complete';
	$record['result']     = $result;
	$record['updated_at'] = time();
	update_option( $claim['option_name'], $record, false );
	$stored = get_option( $claim['option_name'], array() );
	return is_array( $stored ) && 'complete' === ( $stored['state'] ?? '' );
}

/** Release a claim only when the implementation proved no write persisted. */
function fluent_abilities_messaging_release_request( $claim ) {
	return delete_option( $claim['option_name'] );
}

/**
 * Whether one decoded claim is canonical, successfully complete, and expired.
 *
 * Shared by direct bridge-pointer cleanup and the bounded namespace scan so no
 * path weakens the replay-state retention rules.
 *
 * @param string $name              Option name.
 * @param mixed  $record            Decoded option value.
 * @param int    $retention_seconds Replay-retention window.
 * @param int    $now               Current Unix time.
 * @return bool
 */
function fluent_abilities_messaging_request_is_expired_complete( $name, $record, $retention_seconds, $now ) {
	$valid_name = is_string( $name ) && (bool) preg_match( '/\Amycelium_fm_request_[a-f0-9]{64}\z/', $name );
	$valid = $valid_name && is_array( $record )
		&& 'complete' === (string) ( $record['state'] ?? '' )
		&& in_array( (string) ( $record['operation'] ?? '' ), array( 'send-message', 'create-thread' ), true )
		&& is_int( $record['user_id'] ?? null ) && $record['user_id'] > 0
		&& is_int( $record['scope_id'] ?? null ) && $record['scope_id'] >= 0
		&& ( 'create-thread' !== (string) $record['operation'] || 0 === $record['scope_id'] )
		&& ( 'send-message' !== (string) $record['operation'] || $record['scope_id'] > 0 )
		&& is_string( $record['payload_hash'] ?? null )
		&& (bool) preg_match( '/\A[a-f0-9]{64}\z/', $record['payload_hash'] )
		&& is_int( $record['created_at'] ?? null ) && $record['created_at'] > 0
		&& is_int( $record['updated_at'] ?? null ) && $record['updated_at'] >= $record['created_at']
		&& is_array( $record['result'] ?? null )
		&& true === ( $record['result']['success'] ?? false );
	if ( $valid && 'send-message' === (string) $record['operation'] ) {
		$valid = is_int( $record['result']['id'] ?? null ) && $record['result']['id'] > 0
			&& is_int( $record['result']['message_id'] ?? null ) && $record['result']['message_id'] === $record['result']['id']
			&& is_int( $record['result']['thread_id'] ?? null ) && $record['result']['thread_id'] === $record['scope_id']
			&& is_int( $record['result']['user_id'] ?? null ) && $record['result']['user_id'] === $record['user_id'];
	} elseif ( $valid && 'create-thread' === (string) $record['operation'] ) {
		$valid = is_int( $record['result']['thread_id'] ?? null ) && $record['result']['thread_id'] > 0;
	}

	return $valid && $record['updated_at'] <= (int) $now
		&& ( (int) $now - $record['updated_at'] ) >= max( 1, (int) $retention_seconds );
}

/**
 * Atomically delete the exact raw claim row that was validated.
 *
 * Comparing both columns byte-for-byte prevents a stale cleanup worker from
 * deleting a newly reclaimed pending claim with the same deterministic name.
 *
 * @param string $name         Canonical request option name.
 * @param string $expected_raw Exact serialized option value read from storage.
 * @return bool True only when that exact row was deleted and remains absent.
 */
function fluent_abilities_messaging_delete_request_if_unchanged( $name, $expected_raw ) {
	global $wpdb;

	if ( ! is_string( $name ) || ! preg_match( '/\Amycelium_fm_request_[a-f0-9]{64}\z/', $name )
		|| ! is_string( $expected_raw ) || ! is_object( $wpdb ) || ! isset( $wpdb->options )
		|| ! is_callable( array( $wpdb, 'prepare' ) ) || ! is_callable( array( $wpdb, 'query' ) ) ) {
		return false;
	}

	try {
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE BINARY option_name = BINARY %s AND BINARY option_value = BINARY %s',
				$wpdb->options,
				$name,
				$expected_raw
			)
		);
	} catch ( \Throwable $throwable ) {
		return false;
	}
	if ( 1 !== $deleted ) {
		return false;
	}

	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( $name, 'options' );
	}
	try {
		return null === get_option( $name, null );
	} catch ( \Throwable $throwable ) {
		return false;
	}
}

/**
 * Delete one expired claim by pointer without weakening compare-and-delete.
 *
 * @param string $name              Canonical request option name.
 * @param int    $retention_seconds Replay-retention window.
 * @param int    $now               Current Unix time.
 * @return bool True when the claim is already absent or safely deleted.
 */
function fluent_abilities_messaging_cleanup_completed_request( $name, $retention_seconds, $now ) {
	global $wpdb;

	if ( ! is_string( $name ) || ! preg_match( '/\Amycelium_fm_request_[a-f0-9]{64}\z/', $name )
		|| ! is_object( $wpdb ) || ! isset( $wpdb->options )
		|| ! is_callable( array( $wpdb, 'prepare' ) ) || ! is_callable( array( $wpdb, 'get_results' ) ) ) {
		return false;
	}

	try {
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT option_name, option_value FROM %i WHERE BINARY option_name = BINARY %s LIMIT 1',
				$wpdb->options,
				$name
			)
		);
	} catch ( \Throwable $throwable ) {
		return false;
	}
	if ( ! is_array( $rows ) ) {
		return false;
	}
	if ( array() === $rows ) {
		return true;
	}

	$row = reset( $rows );
	$raw = is_object( $row ) ? ( $row->option_value ?? null ) : null;
	if ( ! is_string( $raw ) ) {
		return false;
	}
	$decoded = @unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- malformed/tampered claim rows are retained.
	$record  = false !== $decoded || 'b:0;' === $raw ? $decoded : $raw;
	if ( ! fluent_abilities_messaging_request_is_expired_complete( $name, $record, $retention_seconds, $now ) ) {
		return false;
	}

	return fluent_abilities_messaging_delete_request_if_unchanged( $name, $raw );
}

/**
 * Delete one bounded page of expired, proven-complete Messaging request claims.
 *
 * The cursor advances across retained ambiguous rows so they cannot starve later
 * complete claims. A completed scan clears the cursor; the next daily run begins
 * again at the start of the namespace. Only canonical records created by
 * fluent_abilities_messaging_claim_request() are eligible.
 *
 * @param int      $retention_seconds Replay-retention window.
 * @param int      $limit             Maximum rows inspected in one run.
 * @param int|null $now               Testable current Unix time.
 * @param string[] $protected_options Claims still referenced by nonterminal bridge state.
 * @return array{scanned:int,deleted:int,retained:int}
 */
function fluent_abilities_messaging_cleanup_completed_requests( $retention_seconds, $limit = 200, $now = null, $protected_options = array() ) {
	global $wpdb;

	$retention_seconds = max( 1, (int) $retention_seconds );
	$limit             = max( 1, min( 500, (int) $limit ) );
	$now               = null === $now ? time() : (int) $now;
	$result            = array( 'scanned' => 0, 'deleted' => 0, 'retained' => 0 );
	$cursor_option     = 'mycelium_fm_claim_cleanup_cursor';

	if ( $now < 1 || ! is_object( $wpdb ) || ! isset( $wpdb->options )
		|| ! is_callable( array( $wpdb, 'prepare' ) ) || ! is_callable( array( $wpdb, 'get_results' ) ) ) {
		return $result;
	}

	try {
		$cursor = get_option( $cursor_option, '' );
	} catch ( \Throwable $throwable ) {
		return $result;
	}
	$prefix = 'mycelium_fm_request_';
	$protected_options = array_fill_keys( array_map( 'strval', is_array( $protected_options ) ? $protected_options : array() ), true );
	$cursor = is_string( $cursor )
		&& 0 === strpos( $cursor, $prefix )
		&& strlen( $cursor ) <= 191
		&& false === strpos( $cursor, "\0" )
		? $cursor
		: '';
	$like   = is_callable( array( $wpdb, 'esc_like' ) ) ? $wpdb->esc_like( $prefix ) . '%' : $prefix . '%';

	$query_page = static function ( $after, $through, $page_limit ) use ( $wpdb, $like ) {
		if ( '' === $after ) {
			if ( '' !== $through ) {
				return $wpdb->prepare(
					'SELECT option_name, option_value FROM %i WHERE BINARY option_name LIKE BINARY %s AND BINARY option_name <= BINARY %s ORDER BY BINARY option_name ASC LIMIT %d',
					$wpdb->options,
					$like,
					$through,
					$page_limit
				);
			}
			return $wpdb->prepare(
				'SELECT option_name, option_value FROM %i WHERE BINARY option_name LIKE BINARY %s ORDER BY BINARY option_name ASC LIMIT %d',
				$wpdb->options,
				$like,
				$page_limit
			);
		}
		return $wpdb->prepare(
			'SELECT option_name, option_value FROM %i WHERE BINARY option_name LIKE BINARY %s AND BINARY option_name > BINARY %s ORDER BY BINARY option_name ASC LIMIT %d',
			$wpdb->options,
			$like,
			$after,
			$page_limit
		);
	};

	try {
		$rows = $wpdb->get_results( $query_page( $cursor, '', $limit ) );
		// A stale cursor is only an optimization failure. Complete the circular
		// page from the namespace start, bounded at the original cursor and by the
		// unspent row budget, so retained tail rows and ABA inserts cannot starve.
		if ( '' !== $cursor && is_array( $rows ) && count( $rows ) < $limit ) {
			$remaining = $limit - count( $rows );
			$wrapped   = $wpdb->get_results( $query_page( '', $cursor, $remaining ) );
			if ( ! is_array( $wrapped ) ) {
				return $result;
			}
			$rows = array_merge( $rows, $wrapped );
		}
	} catch ( \Throwable $throwable ) {
		return $result;
	}
	if ( ! is_array( $rows ) ) {
		return $result;
	}

	$last_name = '';
	foreach ( $rows as $row ) {
		$name  = is_object( $row ) ? (string) ( $row->option_name ?? '' ) : '';
		$value = is_object( $row ) ? ( $row->option_value ?? null ) : null;
		if ( '' === $name ) {
			continue;
		}
		$last_name = $name;
		++$result['scanned'];
		$record = $value;
		if ( is_string( $value ) ) {
			$decoded = @unserialize( $value, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- malformed/tampered claim rows are retained.
			$record  = false !== $decoded || 'b:0;' === $value ? $decoded : $value;
		}
		$expired = fluent_abilities_messaging_request_is_expired_complete( $name, $record, $retention_seconds, $now );

		if ( ! $expired || isset( $protected_options[ $name ] ) ) {
			++$result['retained'];
			continue;
		}
		$deleted = is_string( $value )
			&& fluent_abilities_messaging_delete_request_if_unchanged( $name, $value );
		if ( $deleted ) {
			++$result['deleted'];
		} else {
			++$result['retained'];
		}
	}

	try {
		if ( count( $rows ) >= $limit && '' !== $last_name ) {
			update_option( $cursor_option, $last_name, false );
		} else {
			delete_option( $cursor_option );
		}
	} catch ( \Throwable $throwable ) {
		// Cursor persistence is an optimization only. Re-scanning is safe.
	}

	return $result;
}

/**
 * Validate target/current identity against WordPress and Fluent Community.
 *
 * All absent/deleted/inactive identities deliberately collapse to the same
 * result so callers cannot use this boundary as a WordPress-user oracle.
 *
 * @param int $user_id WordPress user ID.
 * @return object|WP_Error WordPress user object on success.
 */
function fluent_abilities_messaging_active_member( $user_id ) {
	if ( $user_id < 1 ) {
		return fluent_abilities_error( 'not_found', 'Member not found or inactive.' );
	}

	$user = get_userdata( $user_id );
	if ( ! $user ) {
		return fluent_abilities_error( 'not_found', 'Member not found or inactive.' );
	}

	if ( ! class_exists( '\\FluentCommunity\\App\\Models\\XProfile' ) ) {
		return fluent_abilities_error( 'not_available', 'Fluent Community member model is not available.' );
	}

	try {
		$profile = \FluentCommunity\App\Models\XProfile::where( 'user_id', $user_id )->first();
	} catch ( \Throwable $throwable ) {
		return fluent_abilities_error( 'not_available', 'Fluent Community member lookup is not available.' );
	}
	if ( ! $profile || 'active' !== (string) ( $profile->status ?? '' ) ) {
		return fluent_abilities_error( 'not_found', 'Member not found or inactive.' );
	}

	return $user;
}

/**
 * Batch-resolve active Fluent members to primed WordPress user objects.
 *
 * Only the requested user IDs are queried. Inactive profiles and missing
 * WordPress users are deliberately omitted instead of becoming identity
 * oracles in participant projections.
 *
 * @param int[] $user_ids Candidate WordPress user IDs.
 * @return array<int,object>|WP_Error Map keyed by WordPress user ID.
 */
function fluent_abilities_messaging_active_members( $user_ids ) {
	$user_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $user_ids ), static function( $user_id ) {
		return $user_id > 0;
	} ) ) );
	if ( empty( $user_ids ) ) {
		return array();
	}
	if ( ! class_exists( '\FluentCommunity\App\Models\XProfile' ) ) {
		return fluent_abilities_error( 'not_available', 'Fluent Community member model is not available.' );
	}

	try {
		$profiles = \FluentCommunity\App\Models\XProfile::whereIn( 'user_id', $user_ids )
			->where( 'status', 'active' )
			->select( array( 'user_id' ) )
			->get();
	} catch ( \Throwable $throwable ) {
		return fluent_abilities_error( 'not_available', 'Fluent Community member lookup is not available.' );
	}
	if ( ! is_array( $profiles ) && ! $profiles instanceof \Traversable ) {
		return fluent_abilities_error( 'not_available', 'Fluent Community member lookup is not available.' );
	}

	$active = array();
	foreach ( $profiles as $profile ) {
		$user_id = (int) ( $profile->user_id ?? 0 );
		if ( $user_id > 0 && in_array( $user_id, $user_ids, true ) ) {
			$active[ $user_id ] = true;
		}
	}
	if ( empty( $active ) ) {
		return array();
	}
	if ( ! function_exists( 'cache_users' ) || ! function_exists( 'wp_cache_get' ) ) {
		return fluent_abilities_error( 'not_available', 'WordPress user cache is not available.' );
	}

	try {
		cache_users( array_keys( $active ) );
		$members = array();
		foreach ( $user_ids as $user_id ) {
			$found = false;
			wp_cache_get( $user_id, 'users', false, $found );
			if ( isset( $active[ $user_id ] ) && $found ) {
				$user = get_userdata( $user_id );
				if ( $user ) {
					$members[ $user_id ] = $user;
				}
			}
		}
	} catch ( \Throwable $throwable ) {
		return fluent_abilities_error( 'not_available', 'WordPress member lookup is not available.' );
	}

	return $members;
}

/**
 * Resolve the authenticated principal and optionally require active membership.
 *
 * @param bool $require_member Whether an active XProfile is required.
 * @return int|WP_Error
 */
function fluent_abilities_messaging_current_user_id( $require_member = true ) {
	$user_id = get_current_user_id();
	if ( $user_id < 1 ) {
		return fluent_abilities_error( 'rest_forbidden', 'Authentication is required.' );
	}
	if ( ! get_userdata( $user_id ) ) {
		return fluent_abilities_error( 'rest_forbidden', 'Authentication is required.' );
	}

	if ( $require_member ) {
		$member = fluent_abilities_messaging_active_member( $user_id );
		if ( is_wp_error( $member ) ) {
			return $member;
		}
	}

	return $user_id;
}

/**
 * Look up an active thread with participant/admin authorization.
 *
 * Missing threads, inactive threads, inactive members, inactive pivots, and
 * non-participants share one not_found result after authentication.
 *
 * @param mixed  $thread_id Input thread ID.
 * @param string $mode      read or write. Writes never grant an admin bypass.
 * @return object|WP_Error
 */
function fluent_abilities_messaging_authorized_thread( $thread_id, $mode = 'read' ) {
	$thread_id = fluent_abilities_messaging_positive_id( $thread_id, 'thread_id' );
	if ( is_wp_error( $thread_id ) ) {
		return $thread_id;
	}

	$user_id = fluent_abilities_messaging_current_user_id( false );
	if ( is_wp_error( $user_id ) ) {
		return $user_id;
	}

	$is_admin = current_user_can( 'manage_options' );
	if ( 'read' !== $mode || ! $is_admin ) {
		$member = fluent_abilities_messaging_active_member( $user_id );
		if ( is_wp_error( $member ) ) {
			return 'not_available' === $member->get_error_code()
				? $member
				: fluent_abilities_error( 'not_found', 'Thread not found.' );
		}
	}

	$thread = wpFluent()->table( 'fcom_chat_threads' )
		->where( 'id', $thread_id )
		->where( 'status', 'active' )
		->whereNull( 'space_id' )
		->first();

	if ( ! $thread ) {
		return fluent_abilities_error( 'not_found', 'Thread not found.' );
	}

	if ( 'read' === $mode && $is_admin ) {
		return $thread;
	}

	$pivot = wpFluent()->table( 'fcom_chat_thread_users' )
		->where( 'thread_id', $thread_id )
		->where( 'user_id', $user_id )
		->where( 'status', 'active' )
		->first();

	return $pivot ? $thread : fluent_abilities_error( 'not_found', 'Thread not found.' );
}

/**
 * Persist and dispatch a message through Fluent Messaging's native lifecycle.
 *
 * This deliberately uses the vendor model instead of writing the chat tables
 * directly. Fluent Messaging's Message::creating hook owns the thread counter,
 * and its public after_add_message action is the integration seam consumed by
 * notifications and the event-to-agent bridge. The realtime payload mirrors
 * ChatController::addMessage() in Fluent Messaging 2.4.01.
 *
 * @param object $thread  Authorized active Fluent Messaging thread.
 * @param int    $user_id Authenticated, active participant WordPress user ID.
 * @param string $text    Sanitized message body.
 * @param string $request_fingerprint Server-owned request fingerprint.
 * @return array|WP_Error Persisted message and delivery state, or typed error.
 */
function fluent_abilities_messaging_send_native_message( $thread, $user_id, $text, $request_fingerprint ) {
	$required_calls = array(
		array( '\\FluentMessaging\\App\\Models\\Message', 'create' ),
		array( '\\FluentMessaging\\App\\Models\\ThreadUser', 'where' ),
		array( '\\FluentMessaging\\App\\Services\\ChatHelper', 'broadcastToActiveDmRecipients' ),
		array( '\\FluentCommunity\\App\\Services\\ProfileHelper', 'getXProfilePublicFields' ),
	);

	foreach ( $required_calls as $required_call ) {
		if ( ! is_callable( $required_call ) ) {
			return fluent_abilities_error( 'not_available', 'The supported Fluent Messaging runtime is not available.' );
		}
	}

	try {
		$message = \FluentMessaging\App\Models\Message::create( array(
			'thread_id' => (int) $thread->id,
			'user_id'   => (int) $user_id,
			'text'      => $text,
			'meta'      => array(
				'mycelium_origin'  => 'customer_ability',
				'mycelium_request' => $request_fingerprint,
			),
		) );
	} catch ( \Throwable $throwable ) {
		return new WP_Error(
			'message_state_unknown',
			'Message persistence could not be confirmed. Do not retry automatically.',
			array( 'status' => 500, 'persistence_state' => 'unknown', 'retry_safe' => false )
		);
	}

	if ( ! is_object( $message ) ) {
		return fluent_abilities_error( 'create_failed', 'Message could not be persisted.' );
	}
	if ( empty( $message->id ) ) {
		return new WP_Error(
			'message_state_unknown',
			'Message persistence could not be confirmed. Do not retry automatically.',
			array( 'status' => 500, 'persistence_state' => 'unknown', 'retry_safe' => false )
		);
	}

	$warnings = array();

	// This is Fluent Messaging's native post-persistence integration seam.
	try {
		do_action( 'fluent_messaging/after_add_message', $message );
	} catch ( \Throwable $throwable ) {
		$warnings[] = 'after_add_message_failed';
	}

	try {
		$updated = \FluentMessaging\App\Models\ThreadUser::where( 'user_id', (int) $user_id )
			->where( 'thread_id', (int) $thread->id )
			->update( array( 'last_seen_message_id' => (int) $message->id ) );
		if ( ! $updated ) {
			$warnings[] = 'last_seen_update_failed';
		}
	} catch ( \Throwable $throwable ) {
		$warnings[] = 'last_seen_update_failed';
	}

	$payload = null;
	try {
		if ( ! is_callable( array( $message, 'load' ) ) ) {
			throw new RuntimeException( 'Message relation loader unavailable.' );
		}
		$message->load( array(
			'xprofile' => function( $query ) {
				$query->select( \FluentCommunity\App\Services\ProfileHelper::getXProfilePublicFields() );
			},
		) );
		$payload = fluent_abilities_messaging_realtime_payload( $thread, $message );
	} catch ( \Throwable $throwable ) {
		$warnings[] = 'realtime_payload_failed';
	}

	if ( null !== $payload ) {
		try {
			$broadcast = \FluentMessaging\App\Services\ChatHelper::broadcastToActiveDmRecipients(
				(int) $thread->id,
				(int) $user_id,
				'message',
				$payload
			);
			if ( is_wp_error( $broadcast ) ) {
				$warnings[] = 'realtime_broadcast_failed';
			}
		} catch ( \Throwable $throwable ) {
			$warnings[] = 'realtime_broadcast_failed';
		}
	}

	return array(
		'message'        => $message,
		'delivery_state' => $warnings ? 'degraded' : 'dispatched',
		'warnings'       => array_values( array_unique( $warnings ) ),
	);
}

/**
 * Build the exact allowlisted payload sent to Fluent Messaging subscribers.
 *
 * @param object $thread  Private thread.
 * @param object $message Persisted message with loaded public xprofile.
 * @return array
 */
function fluent_abilities_messaging_realtime_payload( $thread, $message ) {
	$profile        = $message->xprofile ?? null;
	$profile_values = array();
	if ( is_object( $profile ) && is_callable( array( $profile, 'toArray' ) ) ) {
		$profile_values = $profile->toArray();
	} elseif ( is_object( $profile ) ) {
		$profile_values = get_object_vars( $profile );
	} elseif ( is_array( $profile ) ) {
		$profile_values = $profile;
	}

	$public_profile = array();
	foreach ( \FluentCommunity\App\Services\ProfileHelper::getXProfilePublicFields() as $field ) {
		if ( is_string( $field ) && array_key_exists( $field, $profile_values ) ) {
			$public_profile[ $field ] = $profile_values[ $field ];
		}
	}

	$dto = array(
		'id'         => (int) $message->id,
		'thread_id'  => (int) $thread->id,
		'user_id'    => (int) $message->user_id,
		'text'       => (string) $message->text,
		'created_at' => (string) $message->created_at,
		'updated_at' => (string) ( $message->updated_at ?? $message->created_at ),
		'xprofile'   => $public_profile,
	);

	return array(
		'thread_id' => (int) $thread->id,
		'message'   => fluent_abilities_redact_secret_fields( $dto ),
	);
}

/**
 * Validate pagination at the callback boundary (schemas are not the only door).
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function fluent_abilities_messaging_pagination( $input ) {
	$page     = array_key_exists( 'page', $input ) ? fluent_abilities_messaging_positive_id( $input['page'], 'page' ) : 1;
	$per_page = array_key_exists( 'per_page', $input ) ? fluent_abilities_messaging_positive_id( $input['per_page'], 'per_page' ) : 20;

	if ( is_wp_error( $page ) ) {
		return $page;
	}
	if ( is_wp_error( $per_page ) ) {
		return $per_page;
	}
	if ( $per_page > 100 ) {
		return fluent_abilities_messaging_invalid_input( 'per_page must be between 1 and 100.' );
	}

	return array(
		'page'     => $page,
		'per_page' => $per_page,
		'offset'   => ( $page - 1 ) * $per_page,
	);
}

/**
 * Messaging-local pagination schema with explicit bounds.
 *
 * @return array
 */
function fluent_abilities_messaging_pagination_schema() {
	return array(
		'page' => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'default'     => 1,
			'description' => 'Page number.',
		),
		'per_page' => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => 100,
			'default'     => 20,
			'description' => 'Items per page.',
		),
	);
}

/**
 * Convert an unserialized value to arrays/scalars only with hard traversal caps.
 *
 * @param mixed $value Value to project.
 * @param int   $depth Current depth.
 * @param int   $nodes Traversed node count.
 * @return mixed|null
 */
function fluent_abilities_messaging_plain_value( $value, $depth = 0, &$nodes = 0 ) {
	++$nodes;
	if ( $depth > 20 || $nodes > 1000 || is_object( $value ) || is_resource( $value ) ) {
		return null;
	}
	if ( is_null( $value ) || is_scalar( $value ) ) {
		return $value;
	}
	if ( ! is_array( $value ) ) {
		return null;
	}

	$out = array();
	foreach ( $value as $key => $item ) {
		if ( ! is_int( $key ) && ! is_string( $key ) ) {
			continue;
		}
		$out[ $key ] = fluent_abilities_messaging_plain_value( $item, $depth + 1, $nodes );
	}
	return $out;
}

/**
 * Safely decode and redact vendor message metadata.
 *
 * Object construction is disabled during unserialize. Only decoded arrays are
 * returned; raw/invalid/scalar/object payloads fail closed to null.
 *
 * @param mixed $raw Stored vendor metadata.
 * @return array|null
 */
function fluent_abilities_messaging_safe_meta( $raw ) {
	if ( is_array( $raw ) ) {
		$decoded = $raw;
	} elseif ( is_string( $raw ) && '' !== $raw ) {
		$decoded = json_decode( $raw, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
			$decoded = @unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid vendor metadata fails closed.
		}
	} else {
		return null;
	}

	if ( ! is_array( $decoded ) ) {
		return null;
	}

	$nodes = 0;
	$plain = fluent_abilities_messaging_plain_value( $decoded, 0, $nodes );
	return is_array( $plain ) ? fluent_abilities_redact_secret_fields( $plain ) : null;
}

/**
 * Start the transaction that owns thread + initial-participant creation.
 *
 * Fluent Messaging stores both models in the WordPress database. Its query
 * layer uses the active WordPress connection, so the explicit SQL boundary
 * covers both model writes without depending on optional vendor helpers.
 *
 * @return true|WP_Error
 */
function fluent_abilities_messaging_begin_transaction() {
	global $wpdb;

	if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) ) {
		return new WP_Error(
			'create_transaction_failed',
			'Thread creation could not start safely.',
			array( 'status' => 500, 'operation' => 'begin', 'persistence_state' => 'not_started' )
		);
	}

	if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
		return new WP_Error(
			'create_transaction_failed',
			'Thread creation could not start safely.',
			array( 'status' => 500, 'operation' => 'begin', 'persistence_state' => 'not_started' )
		);
	}

	return true;
}

/**
 * Roll back thread creation and make an unconfirmed state explicit.
 *
 * @param WP_Error $failure Original creation failure.
 * @param int      $thread_id Inserted thread ID, when known.
 * @return WP_Error
 */
function fluent_abilities_messaging_rollback_creation( $failure, $thread_id = 0 ) {
	global $wpdb;

	if ( false === $wpdb->query( 'ROLLBACK' ) ) {
		return new WP_Error(
			'create_transaction_rollback_failed',
			'Thread creation failed and rollback could not be confirmed.',
			array(
				'status'            => 500,
				'operation'         => 'rollback',
				'thread_id'         => (int) $thread_id,
				'persistence_state' => 'unknown',
				'retry_safe'        => false,
				'cause'             => array(
					'code'    => $failure->get_error_code(),
					'message' => $failure->get_error_message(),
				),
			)
		);
	}

	$data                      = (array) $failure->get_error_data();
	$data['status']            = $data['status'] ?? 500;
	$data['rollback_state']    = 'succeeded';
	$data['persistence_state'] = 'rolled_back';

	return new WP_Error( $failure->get_error_code(), $failure->get_error_message(), $data );
}

/**
 * Commit thread creation, retaining ambiguity if its acknowledgement is lost.
 *
 * Once COMMIT has been sent, a false return cannot distinguish a rejected
 * commit from an applied commit whose acknowledgement was lost. A subsequent
 * ROLLBACK is only best-effort cleanup and cannot prove that nothing persisted.
 *
 * @param int $thread_id Inserted thread ID.
 * @return true|WP_Error
 */
function fluent_abilities_messaging_commit_creation( $thread_id ) {
	global $wpdb;

	if ( false !== $wpdb->query( 'COMMIT' ) ) {
		return true;
	}

	$rollback_state = false === $wpdb->query( 'ROLLBACK' ) ? 'failed' : 'succeeded';

	return new WP_Error(
		'create_transaction_commit_failed',
		'Thread creation commit could not be confirmed.',
		array(
			'status'            => 500,
			'operation'         => 'commit',
			'thread_id'         => (int) $thread_id,
			'rollback_state'    => $rollback_state,
			'persistence_state' => 'unknown',
			'retry_safe'        => false,
		)
	);
}
