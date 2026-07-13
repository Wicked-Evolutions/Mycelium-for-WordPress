<?php
/**
 * Fluent Messaging Abilities — v2.0.0 (Phase B additions).
 *
 * Adds 8 messaging abilities (cluster 4.11) to the existing 5 v1.1.3 messaging
 * abilities in messaging/abilities.php (which remain frozen per Stable Contracts).
 *
 * Total messaging surface after this file loads: 13.
 *
 * Source: ABILITY REGISTRAR RESEARCH — FluentCommunity 2026-05-12 v2.0, §4.11.
 *
 * Storage layer note: this file follows the existing module's wpFluent()->table()
 * raw-query pattern (matching messaging/abilities.php) rather than Eloquent
 * models — vendor `fluent-messaging/app/Models/` exists (Thread.php, Message.php,
 * ThreadUser.php) but column-name parity with the existing module is the
 * primary correctness gate.
 *
 * @package Fluent_Abilities
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register all messaging v2 abilities. Public for unit tests.
 */
function fluent_abilities_register_messaging_v2() {
	$reg = new Fluent_Abilities_Registrar( 'messaging' );

	// =========================================================================
	// 4.11.1 — CREATE THREAD
	// =========================================================================

	$reg->write( 'fluent-messaging/create-thread', array(
		'label'       => 'Create Chat Thread',
		'description' => 'Create an active private chat thread. The authenticated creator and every initial participant must be existing WordPress users with active Fluent member profiles; all identities are validated before the first write.',
		'category'    => 'fluent-messaging',
		'input_schema' => array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'request_key' ),
			'properties' => array(
				'title'           => array( 'type' => array( 'string', 'null' ), 'maxLength' => 200, 'description' => 'Optional thread title' ),
				'participant_ids' => array(
					'type'        => 'array',
					'description' => 'Optional list of user IDs to add as initial participants (creator auto-added)',
					'items'       => array( 'type' => 'integer', 'minimum' => 1 ),
					'maxItems'    => 25,
					'uniqueItems' => true,
				),
				'status'   => array( 'type' => 'string', 'enum' => array( 'active' ), 'default' => 'active', 'description' => 'MVP thread status' ),
				'request_key' => array( 'type' => 'string', 'minLength' => 16, 'maxLength' => 128, 'pattern' => '^[A-Za-z0-9._:-]+$', 'description' => 'Durable caller-generated idempotency key' ),
			),
		),
		'output_schema' => fluent_abilities_schema_success_output( array(
			'thread_id' => array( 'type' => 'integer' ),
		) ),
		'capability'  => 'read',
		'annotations' => array( 'idempotent' => true ),
		'callback' => function( $input ) {
			if ( ! class_exists( '\\FluentMessaging\\App\\Models\\Thread' ) || ! class_exists( '\\FluentMessaging\\App\\Models\\ThreadUser' ) ) {
				return fluent_abilities_error( 'not_available', 'FluentMessaging Thread/ThreadUser model not available' );
			}

			$user_id = fluent_abilities_messaging_current_user_id( true );
			if ( is_wp_error( $user_id ) ) {
				return $user_id;
			}

			$status = isset( $input['status'] ) ? (string) $input['status'] : 'active';
			if ( 'active' !== $status ) {
				return fluent_abilities_messaging_invalid_input( 'status must be active.' );
			}

			$title = null;
			if ( array_key_exists( 'title', $input ) && null !== $input['title'] ) {
				if ( ! is_string( $input['title'] ) ) {
					return fluent_abilities_messaging_invalid_input( 'title must be a string or null.' );
				}
				if ( fluent_abilities_messaging_string_length( $input['title'] ) > 200 ) {
					return fluent_abilities_messaging_invalid_input( 'title must be at most 200 characters.' );
				}
				$title = sanitize_text_field( $input['title'] );
				if ( fluent_abilities_messaging_string_length( $title ) > 200 ) {
					return fluent_abilities_messaging_invalid_input( 'title must be at most 200 characters.' );
				}
			}

			// Issue #60 is private Messaging only. Space-bound conversations need
			// Community object-level authorization and are deliberately deferred.
			$unknown = array_diff( array_keys( (array) $input ), array( 'title', 'participant_ids', 'status', 'request_key' ) );
			if ( $unknown ) {
				return fluent_abilities_messaging_invalid_input( 'Only private-thread creation fields are supported.' );
			}

			$participants = array( $user_id );
			$requested    = $input['participant_ids'] ?? array();
			if ( ! is_array( $requested ) ) {
				return fluent_abilities_messaging_invalid_input( 'participant_ids must be an array.' );
			}
			if ( count( $requested ) > 25 ) {
				return fluent_abilities_messaging_invalid_input( 'participant_ids may contain at most 25 users.' );
			}

			$seen = array();
			foreach ( $requested as $pid ) {
				$pid = fluent_abilities_messaging_positive_id( $pid, 'participant_ids' );
				if ( is_wp_error( $pid ) ) {
					return $pid;
				}
				if ( isset( $seen[ $pid ] ) ) {
					return fluent_abilities_messaging_invalid_input( 'participant_ids must contain unique user IDs.' );
				}
				$seen[ $pid ] = true;
				if ( ! in_array( $pid, $participants, true ) ) {
					$participants[] = $pid;
				}
			}
			if ( count( $participants ) > 25 ) {
				return fluent_abilities_messaging_invalid_input( 'A thread may contain at most 25 participants.' );
			}

			// Validate the complete final identity set before the first insert.
			foreach ( $participants as $pid ) {
				$member = fluent_abilities_messaging_active_member( $pid );
				if ( is_wp_error( $member ) ) {
					return $member;
				}
			}

			$semantic_participants = $participants;
			sort( $semantic_participants );
			$claim = fluent_abilities_messaging_claim_request(
				'create-thread',
				$user_id,
				0,
				$input['request_key'] ?? null,
				hash( 'sha256', wp_json_encode( array( 'title' => $title, 'participants' => $semantic_participants ) ) )
			);
			if ( is_wp_error( $claim ) ) {
				return $claim;
			}
			if ( ! $claim['claimed'] ) {
				return $claim['result'];
			}

			$transaction = fluent_abilities_messaging_begin_transaction();
			if ( is_wp_error( $transaction ) ) {
				fluent_abilities_messaging_release_request( $claim );
				return $transaction;
			}

			$thread    = null;
			$thread_id = 0;
			try {
				$thread = \FluentMessaging\App\Models\Thread::create( array(
					'title'    => $title,
					'space_id' => null,
					'status'   => 'active',
					'provider' => null,
				) );

				if ( ! $thread || empty( $thread->id ) ) {
					throw new RuntimeException( 'Thread create failed.' );
				}

				$thread_id = (int) $thread->id;
				foreach ( $participants as $pid ) {
					$pivot = \FluentMessaging\App\Models\ThreadUser::create( array(
						'thread_id' => $thread_id,
						'user_id'   => $pid,
						'status'    => 'active',
					) );
					if ( ! $pivot ) {
						throw new RuntimeException( 'Participant create failed.' );
					}
				}
			} catch ( Throwable $e ) {
				$failure = fluent_abilities_messaging_rollback_creation(
					new WP_Error( 'create_failed', 'Thread could not be created.', array( 'status' => 500 ) ),
					$thread_id
				);
				if ( 'unknown' !== (string) ( $failure->get_error_data()['persistence_state'] ?? '' ) ) {
					fluent_abilities_messaging_release_request( $claim );
				}
				return $failure;
			}

			$committed = fluent_abilities_messaging_commit_creation( $thread_id );
			if ( is_wp_error( $committed ) ) {
				if ( 'unknown' !== (string) ( $committed->get_error_data()['persistence_state'] ?? '' ) ) {
					fluent_abilities_messaging_release_request( $claim );
				}
				return $committed;
			}

			$result = array(
				'success'   => true,
				'thread_id' => $thread_id,
			);
			if ( ! fluent_abilities_messaging_complete_request( $claim, $result ) ) {
				return new WP_Error(
					'request_state_unknown',
					'Thread was created but its request record could not be completed. Do not retry with a different key.',
					array( 'status' => 500, 'persistence_state' => 'persisted', 'thread_id' => $thread_id, 'retry_safe' => false )
				);
			}

			return $result;
		},
	) );

	// =========================================================================
	// 4.11.2 — UPDATE THREAD (title/status)
	// =========================================================================

	$reg->write( 'fluent-messaging/update-thread', array(
		'label'       => 'Update Chat Thread',
		'description' => 'Update a chat thread title and/or status. Non-admin users must be a participant of the thread.',
		'category'    => 'fluent-messaging',
		'input_schema' => array(
			'type'       => 'object',
			'required'   => array( 'id' ),
			'properties' => array(
				'id'     => array( 'type' => 'integer', 'description' => 'Thread ID' ),
				'title'  => array( 'type' => array( 'string', 'null' ), 'description' => 'New title' ),
				'status' => array( 'type' => 'string', 'description' => 'New status' ),
			),
		),
		'output_schema' => fluent_abilities_schema_success_output( array(
			'thread_id' => array( 'type' => 'integer' ),
		) ),
		'callback' => function( $input ) {
			$thread_id = (int) ( $input['id'] ?? 0 );
			$thread    = wpFluent()->table( 'fcom_chat_threads' )->where( 'id', $thread_id )->whereNull( 'space_id' )->first();
			if ( ! $thread ) {
				return fluent_abilities_error( 'not_found', 'Thread not found' );
			}

			$user_id = get_current_user_id();
			if ( ! current_user_can( 'manage_options' ) ) {
				$is_participant = wpFluent()->table( 'fcom_chat_thread_users' )
					->where( 'thread_id', $thread_id )
					->where( 'user_id', $user_id )
					->count();
				if ( ! $is_participant ) {
					return fluent_abilities_error( 'rest_forbidden', 'You are not a participant in this thread' );
				}
			}

			$update = array( 'updated_at' => current_time( 'mysql' ) );
			if ( array_key_exists( 'title', $input ) ) {
				$update['title'] = $input['title'] === null ? null : sanitize_text_field( (string) $input['title'] );
			}
			if ( ! empty( $input['status'] ) ) {
				$update['status'] = sanitize_text_field( $input['status'] );
			}

			wpFluent()->table( 'fcom_chat_threads' )->where( 'id', $thread_id )->update( $update );

			return array(
				'success'   => true,
				'thread_id' => $thread_id,
			);
		},
	) );

	// =========================================================================
	// 4.11.3 — DELETE THREAD
	// =========================================================================

	$reg->delete( 'fluent-messaging/delete-thread', array(
		'label'       => 'Delete Chat Thread',
		'description' => 'Delete a chat thread and cascade-delete its messages and thread-user pivot rows. Admin only.',
		'category'    => 'fluent-messaging',
		'input_schema' => array(
			'type'       => 'object',
			'required'   => array( 'id' ),
			'properties' => array(
				'id' => array( 'type' => 'integer', 'description' => 'Thread ID' ),
			),
		),
		'output_schema' => fluent_abilities_schema_success_output( array(
			'thread_id'       => array( 'type' => 'integer' ),
			'messages_deleted' => array( 'type' => 'integer' ),
			'participants_deleted' => array( 'type' => 'integer' ),
		) ),
		'capability'  => 'manage_options',
		'annotations' => array( 'idempotent' => true ),
		'callback' => function( $input ) {
			$thread_id = (int) ( $input['id'] ?? 0 );
			$thread    = wpFluent()->table( 'fcom_chat_threads' )->where( 'id', $thread_id )->whereNull( 'space_id' )->first();
			if ( ! $thread ) {
				return fluent_abilities_error( 'not_found', 'Thread not found' );
			}

			$messages_deleted = wpFluent()->table( 'fcom_chat_messages' )
				->where( 'thread_id', $thread_id )
				->delete();

			$participants_deleted = wpFluent()->table( 'fcom_chat_thread_users' )
				->where( 'thread_id', $thread_id )
				->delete();

			wpFluent()->table( 'fcom_chat_threads' )->where( 'id', $thread_id )->delete();

			return array(
				'success'              => true,
				'thread_id'            => $thread_id,
				'messages_deleted'     => (int) $messages_deleted,
				'participants_deleted' => (int) $participants_deleted,
			);
		},
	) );

	// =========================================================================
	// 4.11.4 — ADD PARTICIPANT
	// =========================================================================

	$reg->write( 'fluent-messaging/add-participant', array(
		'label'       => 'Add Thread Participant',
		'description' => 'Administrator-only: add an existing active Fluent member to an active private thread. Restricting this operation prevents ordinary participants from exposing prior thread history to a new member.',
		'category'    => 'fluent-messaging',
		'input_schema' => array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'thread_id', 'user_id' ),
			'properties' => array(
				'thread_id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Thread ID' ),
				'user_id'   => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'User ID to add' ),
				'status'    => array( 'type' => 'string', 'enum' => array( 'active' ), 'default' => 'active', 'description' => 'MVP participant status' ),
			),
		),
		'output_schema' => fluent_abilities_schema_success_output( array(
			'thread_id'       => array( 'type' => 'integer' ),
			'user_id'         => array( 'type' => 'integer' ),
			'already_present' => array( 'type' => 'boolean' ),
		) ),
			'capability'  => 'manage_options',
		'annotations' => array( 'idempotent' => true ),
		'callback' => function( $input ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return fluent_abilities_error( 'rest_forbidden', 'Only administrators may add thread participants.' );
			}
			$caller_id = fluent_abilities_messaging_current_user_id( true );
			if ( is_wp_error( $caller_id ) ) {
				return $caller_id;
			}

			$thread_id = fluent_abilities_messaging_positive_id( $input['thread_id'] ?? null, 'thread_id' );
			if ( is_wp_error( $thread_id ) ) {
				return $thread_id;
			}
			$user_id = fluent_abilities_messaging_positive_id( $input['user_id'] ?? null, 'user_id' );
			if ( is_wp_error( $user_id ) ) {
				return $user_id;
			}
			if ( isset( $input['status'] ) && 'active' !== (string) $input['status'] ) {
				return fluent_abilities_messaging_invalid_input( 'status must be active.' );
			}

			$thread = wpFluent()->table( 'fcom_chat_threads' )
				->where( 'id', $thread_id )
				->where( 'status', 'active' )
				->whereNull( 'space_id' )
				->first();
			if ( ! $thread ) {
				return fluent_abilities_error( 'not_found', 'Thread not found.' );
			}

			$member = fluent_abilities_messaging_active_member( $user_id );
			if ( is_wp_error( $member ) ) {
				return $member;
			}

			$existing = wpFluent()->table( 'fcom_chat_thread_users' )
				->where( 'thread_id', $thread_id )
				->where( 'user_id', $user_id )
				->first();

			if ( $existing ) {
				if ( 'active' !== (string) ( $existing->status ?? '' ) ) {
					return fluent_abilities_error( 'not_found', 'Participant not found.' );
				}
				return array(
					'success'   => true,
					'thread_id' => $thread_id,
					'user_id'   => $user_id,
					'already_present' => true,
				);
			}

			if ( ! class_exists( '\\FluentMessaging\\App\\Models\\ThreadUser' ) ) {
				return fluent_abilities_error( 'not_available', 'FluentMessaging ThreadUser model not available' );
			}

			try {
				$pivot = \FluentMessaging\App\Models\ThreadUser::create( array(
					'thread_id' => $thread_id,
					'user_id'   => $user_id,
					'status'    => 'active',
				) );
			} catch ( Throwable $e ) {
				$pivot = null;
			}
			if ( ! $pivot ) {
				// A concurrent request may have inserted the same active pivot after
				// our preflight read. Re-read before reporting failure so the
				// idempotent contract holds under that race.
				$concurrent = wpFluent()->table( 'fcom_chat_thread_users' )
					->where( 'thread_id', $thread_id )
					->where( 'user_id', $user_id )
					->where( 'status', 'active' )
					->first();
				if ( $concurrent ) {
					return array(
						'success'         => true,
						'thread_id'       => $thread_id,
						'user_id'         => $user_id,
						'already_present' => true,
					);
				}
				return fluent_abilities_error( 'create_failed', 'Participant could not be added.' );
			}

			return array(
				'success'   => true,
				'thread_id' => $thread_id,
				'user_id'   => $user_id,
				'already_present' => false,
			);
		},
	) );

	// =========================================================================
	// 4.11.5 — REMOVE PARTICIPANT
	// =========================================================================
	// Per research §7.Q2 — self-removal vs admin-removal semantics surfaced:
	// implementation chooses simplest interpretation: any participant may
	// remove themselves; manage_options users may remove anyone.

	// Outer permission_callback uses `level => 'write'` (fluent_messaging_write
	// cap exists; fluent_messaging_delete does NOT — security.php only registers
	// read+write for messaging). Inner callback enforces self-removal-or-admin
	// semantics per research §7.Q2 — author/admin check runs inside execute_callback.
	$reg->delete( 'fluent-messaging/remove-participant', array(
		'label'       => 'Remove Thread Participant',
		'description' => 'Remove a user from a chat thread. Users may always remove themselves; only admins (manage_options) may remove other participants.',
		'category'    => 'fluent-messaging',
		'level'       => 'write',
		'input_schema' => array(
			'type'       => 'object',
			'required'   => array( 'thread_id', 'user_id' ),
			'properties' => array(
				'thread_id' => array( 'type' => 'integer', 'description' => 'Thread ID' ),
				'user_id'   => array( 'type' => 'integer', 'description' => 'User ID to remove' ),
			),
		),
		'output_schema' => fluent_abilities_schema_success_output( array(
			'thread_id' => array( 'type' => 'integer' ),
			'user_id'   => array( 'type' => 'integer' ),
		) ),
		'annotations' => array( 'idempotent' => true ),
		'callback' => function( $input ) {
			$thread_id = (int) ( $input['thread_id'] ?? 0 );
			$user_id   = (int) ( $input['user_id'] ?? 0 );
			$caller_id = get_current_user_id();

			$thread = wpFluent()->table( 'fcom_chat_threads' )->where( 'id', $thread_id )->whereNull( 'space_id' )->first();
			if ( ! $thread ) {
				return fluent_abilities_error( 'not_found', 'Thread not found' );
			}

			$is_self = ( $caller_id === $user_id );
			$is_admin = current_user_can( 'manage_options' );

			if ( ! $is_admin && ! $is_self ) {
				return fluent_abilities_error( 'rest_forbidden', 'Only admins may remove other participants' );
			}

			$deleted = wpFluent()->table( 'fcom_chat_thread_users' )
				->where( 'thread_id', $thread_id )
				->where( 'user_id', $user_id )
				->delete();

			return array(
				'success'   => true,
				'thread_id' => $thread_id,
				'user_id'   => $user_id,
				'removed'   => (bool) $deleted,
			);
		},
	) );

	// =========================================================================
	// 4.11.6 — UPDATE MESSAGE
	// =========================================================================

	$reg->write( 'fluent-messaging/update-message', array(
		'label'       => 'Update Chat Message',
		'description' => 'Edit a chat message text. Only the original author or an admin (manage_options) may update.',
		'category'    => 'fluent-messaging',
		'input_schema' => array(
			'type'       => 'object',
			'required'   => array( 'id', 'text' ),
			'properties' => array(
				'id'   => array( 'type' => 'integer', 'description' => 'Message ID' ),
				'text' => array( 'type' => 'string', 'description' => 'New message text' ),
			),
		),
		'output_schema' => fluent_abilities_schema_success_output( array(
			'message_id' => array( 'type' => 'integer' ),
		) ),
		'callback' => function( $input ) {
			$message_id = (int) ( $input['id'] ?? 0 );
			$caller_id  = get_current_user_id();

			$message = wpFluent()->table( 'fcom_chat_messages' )->where( 'id', $message_id )->first();
			if ( ! $message ) {
				return fluent_abilities_error( 'not_found', 'Message not found' );
			}
			$thread = wpFluent()->table( 'fcom_chat_threads' )
				->where( 'id', (int) $message->thread_id )
				->whereNull( 'space_id' )
				->first();
			if ( ! $thread ) {
				return fluent_abilities_error( 'not_found', 'Message not found' );
			}

			if ( (int) $message->user_id !== $caller_id && ! current_user_can( 'manage_options' ) ) {
				return fluent_abilities_error( 'rest_forbidden', 'Only the message author or an admin may update this message' );
			}

			wpFluent()->table( 'fcom_chat_messages' )
				->where( 'id', $message_id )
				->update( array(
					'text'       => wp_kses_post( (string) $input['text'] ),
					'updated_at' => current_time( 'mysql' ),
				) );

			return array(
				'success'    => true,
				'message_id' => $message_id,
			);
		},
	) );

	// =========================================================================
	// 4.11.7 — DELETE MESSAGE
	// =========================================================================

	// Outer permission_callback uses `level => 'write'` (fluent_messaging_write
	// cap exists; fluent_messaging_delete does NOT — security.php only registers
	// read+write for messaging). Inner callback enforces author-or-admin check.
	$reg->delete( 'fluent-messaging/delete-message', array(
		'label'       => 'Delete Chat Message',
		'description' => 'Delete a chat message. Only the original author or an admin (manage_options) may delete. Decrements thread message_count.',
		'category'    => 'fluent-messaging',
		'level'       => 'write',
		'input_schema' => array(
			'type'       => 'object',
			'required'   => array( 'id' ),
			'properties' => array(
				'id' => array( 'type' => 'integer', 'description' => 'Message ID' ),
			),
		),
		'output_schema' => fluent_abilities_schema_success_output( array(
			'message_id' => array( 'type' => 'integer' ),
		) ),
		'annotations' => array( 'idempotent' => true ),
		'callback' => function( $input ) {
			$message_id = (int) ( $input['id'] ?? 0 );
			$caller_id  = get_current_user_id();

			$message = wpFluent()->table( 'fcom_chat_messages' )->where( 'id', $message_id )->first();
			if ( ! $message ) {
				return fluent_abilities_error( 'not_found', 'Message not found' );
			}
			$private_thread = wpFluent()->table( 'fcom_chat_threads' )
				->where( 'id', (int) $message->thread_id )
				->whereNull( 'space_id' )
				->first();
			if ( ! $private_thread ) {
				return fluent_abilities_error( 'not_found', 'Message not found' );
			}

			if ( (int) $message->user_id !== $caller_id && ! current_user_can( 'manage_options' ) ) {
				return fluent_abilities_error( 'rest_forbidden', 'Only the message author or an admin may delete this message' );
			}

			$thread_id = (int) $message->thread_id;

			wpFluent()->table( 'fcom_chat_messages' )->where( 'id', $message_id )->delete();

			$thread = wpFluent()->table( 'fcom_chat_threads' )->where( 'id', $thread_id )->first();
			if ( $thread ) {
				$new_count = max( 0, (int) $thread->message_count - 1 );
				wpFluent()->table( 'fcom_chat_threads' )
					->where( 'id', $thread_id )
					->update( array(
						'message_count' => $new_count,
						'updated_at'    => current_time( 'mysql' ),
					) );
			}

			return array(
				'success'    => true,
				'message_id' => $message_id,
				'thread_id'  => $thread_id,
			);
		},
	) );

	// =========================================================================
	// 4.11.8 — MARK THREAD READ
	// =========================================================================

	$reg->write( 'fluent-messaging/mark-thread-read', array(
		'label'       => 'Mark Thread Read',
		'description' => "Mark a thread as read for the current user by setting last_seen_message_id to the thread's most recent message ID. Caller must be a participant.",
		'category'    => 'fluent-messaging',
		'input_schema' => array(
			'type'       => 'object',
			'required'   => array( 'thread_id' ),
			'properties' => array(
				'thread_id' => array( 'type' => 'integer', 'description' => 'Thread ID' ),
			),
		),
		'output_schema' => fluent_abilities_schema_success_output( array(
			'thread_id'            => array( 'type' => 'integer' ),
			'last_seen_message_id' => array( 'type' => array( 'integer', 'null' ) ),
		) ),
		'callback' => function( $input ) {
			$thread_id = (int) ( $input['thread_id'] ?? 0 );
			$user_id   = get_current_user_id();
			if ( ! $user_id ) {
				return fluent_abilities_error( 'rest_forbidden', 'No authenticated user' );
			}
			$thread = wpFluent()->table( 'fcom_chat_threads' )
				->where( 'id', $thread_id )
				->where( 'status', 'active' )
				->whereNull( 'space_id' )
				->first();
			if ( ! $thread ) {
				return fluent_abilities_error( 'not_found', 'Thread not found' );
			}

			$pivot = wpFluent()->table( 'fcom_chat_thread_users' )
				->where( 'thread_id', $thread_id )
				->where( 'user_id', $user_id )
				->first();
			if ( ! $pivot ) {
				return fluent_abilities_error( 'rest_forbidden', 'You are not a participant in this thread' );
			}

			$last_message = wpFluent()->table( 'fcom_chat_messages' )
				->where( 'thread_id', $thread_id )
				->orderBy( 'id', 'DESC' )
				->first();

			$last_seen = $last_message ? (int) $last_message->id : null;

			wpFluent()->table( 'fcom_chat_thread_users' )
				->where( 'thread_id', $thread_id )
				->where( 'user_id', $user_id )
				->update( array(
					'last_seen_message_id' => $last_seen,
					'updated_at'           => current_time( 'mysql' ),
				) );

			return array(
				'success'              => true,
				'thread_id'            => $thread_id,
				'last_seen_message_id' => $last_seen,
			);
		},
	) );

	error_log( 'Abilities for Fluent: Registered 8 Messaging v2.0 abilities (cluster 4.11)' );
}

add_action( 'wp_abilities_api_init', 'fluent_abilities_register_messaging_v2', 100 );
