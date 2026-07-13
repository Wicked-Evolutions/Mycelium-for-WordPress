<?php
/**
 * Fluent Community Messaging (DM) Abilities
 *
 * Chat threads, messages, participants, and messaging stats.
 * Uses wpFluent query builder against fcom_chat_* tables.
 *
 * 5 abilities in the 'fluent-messaging' category.
 *
 * @package Fluent_Abilities
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_init', function() {

	$reg = new Fluent_Abilities_Registrar( 'messaging' );

	// =========================================================================
	// LIST THREADS
	// =========================================================================

	$reg->read( 'fluent-messaging/list-threads', array(
		'label'       => 'List Chat Threads',
		'description' => 'List active chat threads with pagination. Administrators may read all active threads; other authenticated callers only see threads where they are an active Fluent member and active participant.',
		'category'    => 'fluent-messaging',
		'input_schema' => array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties' => array_merge( array(
				'status' => array( 'type' => 'string', 'enum' => array( 'active' ), 'default' => 'active', 'description' => 'MVP thread status filter.' ),
			), fluent_abilities_messaging_pagination_schema() ),
		),
		'output_schema' => fluent_abilities_schema_list_output( 'threads', array(
			'id'            => array( 'type' => 'integer' ),
			'title'         => array( 'type' => 'string' ),
			'space_id'      => array( 'type' => 'integer' ),
			'message_count' => array( 'type' => 'integer' ),
			'status'        => array( 'type' => 'string' ),
			'provider'      => array( 'type' => 'string' ),
			'participants'  => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
			'created_at'    => array( 'type' => 'string' ),
			'updated_at'    => array( 'type' => 'string' ),
		) ),
		'capability' => 'read',
		'callback' => function( $input ) {
			$pagination = fluent_abilities_messaging_pagination( $input );
			if ( is_wp_error( $pagination ) ) {
				return $pagination;
			}
			if ( isset( $input['status'] ) && 'active' !== (string) $input['status'] ) {
				return fluent_abilities_messaging_invalid_input( 'status must be active.' );
			}

			$current_user_id = fluent_abilities_messaging_current_user_id( false );
			if ( is_wp_error( $current_user_id ) ) {
				return $current_user_id;
			}
			$is_admin = current_user_can( 'manage_options' );
			if ( ! $is_admin ) {
				$member = fluent_abilities_messaging_active_member( $current_user_id );
				if ( is_wp_error( $member ) ) {
					return 'not_available' === $member->get_error_code()
						? $member
						: array( 'threads' => array(), 'total' => 0, 'page' => $pagination['page'], 'per_page' => $pagination['per_page'] );
				}
			}

			try {
				$query = wpFluent()->table( 'fcom_chat_threads' )
					->where( 'status', 'active' )
					->whereNull( 'space_id' )
					->orderBy( 'updated_at', 'DESC' );

				// Non-admin users: scope to active participant pivots only.
				if ( ! $is_admin ) {
					$query->whereIn( 'id', function( $sub ) use ( $current_user_id ) {
						$sub->select( 'thread_id' )
							->from( 'fcom_chat_thread_users' )
							->where( 'user_id', $current_user_id )
							->where( 'status', 'active' );
					});
				}

				$total   = $query->count();
				$threads = $query->offset( $pagination['offset'] )
					->limit( $pagination['per_page'] )
					->get();
			} catch ( \Throwable $throwable ) {
				return fluent_abilities_error( 'not_available', 'Fluent Messaging thread lookup is not available.' );
			}
			if ( ! is_numeric( $total ) || ( ! is_array( $threads ) && ! $threads instanceof \Traversable ) ) {
				return fluent_abilities_error( 'not_available', 'Fluent Messaging thread lookup is not available.' );
			}
			$total = (int) $total;
			$thread_ids = array();
			foreach ( $threads as $thread ) {
				$thread_id = (int) ( $thread->id ?? 0 );
				if ( $thread_id > 0 ) {
					$thread_ids[] = $thread_id;
				}
			}

			$participants_by_thread = array();
			$members = array();
			if ( ! empty( $thread_ids ) ) {
				try {
					$participants_raw = wpFluent()->table( 'fcom_chat_thread_users' )
						->whereIn( 'thread_id', $thread_ids )
						->where( 'status', 'active' )
						->get();
				} catch ( \Throwable $throwable ) {
					return fluent_abilities_error( 'not_available', 'Fluent Messaging participant lookup is not available.' );
				}
				if ( ! is_array( $participants_raw ) && ! $participants_raw instanceof \Traversable ) {
					return fluent_abilities_error( 'not_available', 'Fluent Messaging participant lookup is not available.' );
				}

				$participant_ids = array();
				foreach ( $participants_raw as $participant ) {
					$thread_id = (int) ( $participant->thread_id ?? 0 );
					$user_id   = (int) ( $participant->user_id ?? 0 );
					if ( $thread_id < 1 || $user_id < 1 || ! in_array( $thread_id, $thread_ids, true ) ) {
						continue;
					}
					$participants_by_thread[ $thread_id ][] = $user_id;
					$participant_ids[] = $user_id;
				}
				$members = fluent_abilities_messaging_active_members( $participant_ids );
				if ( is_wp_error( $members ) ) {
					return $members;
				}
			}

			$items = array();
			foreach ( $threads as $thread ) {
				$participants = array();
				foreach ( $participants_by_thread[ (int) $thread->id ] ?? array() as $participant_id ) {
					if ( ! isset( $members[ $participant_id ] ) ) {
						continue;
					}
					$participants[] = array(
						'user_id'      => $participant_id,
						'display_name' => (string) $members[ $participant_id ]->display_name,
					);
				}

				$items[] = array(
					'id'            => (int) $thread->id,
					'title'         => $thread->title ?? '',
					'space_id'      => (int) ( $thread->space_id ?? 0 ),
					'message_count' => (int) ( $thread->message_count ?? 0 ),
					'status'        => $thread->status ?? '',
					'provider'      => $thread->provider ?? '',
					'participants'  => $participants,
					'created_at'    => (string) $thread->created_at,
					'updated_at'    => (string) ( $thread->updated_at ?? $thread->created_at ),
				);
			}

			return array( 'threads' => $items, 'total' => $total, 'page' => $pagination['page'], 'per_page' => $pagination['per_page'] );
		},
	) );

	// =========================================================================
	// GET THREAD
	// =========================================================================

	$reg->read( 'fluent-messaging/get-thread', array(
		'label'       => 'Get Chat Thread',
		'description' => 'Get a single chat thread by ID with full participant details. Non-admin users must be a participant. Note: the parameter is `id` (the thread ID), not `thread_id`.',
		'category'    => 'fluent-messaging',
		'input_schema' => array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id' ),
			'properties' => array(
				'id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Thread ID' ),
			),
		),
		'output_schema' => fluent_abilities_schema_item_output( array(
			'id'            => array( 'type' => 'integer' ),
			'title'         => array( 'type' => array( 'string', 'null' ) ),
			'space_id'      => array( 'type' => array( 'integer', 'null' ) ),
			'message_count' => array( 'type' => 'integer' ),
			'status'        => array( 'type' => 'string' ),
			'provider'      => array( 'type' => array( 'string', 'null' ) ),
			'participants'  => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
			'created_at'    => array( 'type' => 'string' ),
			'updated_at'    => array( 'type' => 'string' ),
		) ),
		'capability' => 'read',
		'callback' => function( $input ) {
			$thread = fluent_abilities_messaging_authorized_thread( $input['id'] ?? null, 'read' );
			if ( is_wp_error( $thread ) ) {
				return $thread;
			}

			// Resolve participants with full details.
			$participants_raw = wpFluent()->table( 'fcom_chat_thread_users' )
				->where( 'thread_id', $thread->id )
				->where( 'status', 'active' )
				->get();

			$participants = array();
			foreach ( $participants_raw as $p ) {
				$user = fluent_abilities_messaging_active_member( (int) $p->user_id );
				if ( is_wp_error( $user ) ) {
					if ( 'not_available' === $user->get_error_code() ) {
						return $user;
					}
					continue;
				}
				$participants[] = array(
					'user_id'              => (int) $p->user_id,
					'display_name'         => (string) $user->display_name,
					'last_seen_message_id' => ! empty( $p->last_seen_message_id ) ? (int) $p->last_seen_message_id : null,
					'status'               => $p->status,
				);
			}

			return array(
				'id'            => (int) $thread->id,
				'title'         => $thread->title,
				'space_id'      => $thread->space_id ? (int) $thread->space_id : null,
				'message_count' => (int) $thread->message_count,
				'status'        => $thread->status,
				'provider'      => $thread->provider,
				'participants'  => $participants,
				'created_at'    => (string) $thread->created_at,
				'updated_at'    => (string) $thread->updated_at,
			);
		},
	) );

	// =========================================================================
	// LIST MESSAGES
	// =========================================================================

	$reg->read( 'fluent-messaging/list-messages', array(
		'label'       => 'List Thread Messages',
		'description' => 'List messages for an active chat thread with pagination. Participants must have active WordPress, Fluent member, and thread-pivot identities; administrators have an explicit read bypass. Metadata is safely projected and redacted.',
		'category'    => 'fluent-messaging',
		'input_schema' => array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'thread_id' ),
			'properties' => array_merge( array(
				'thread_id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Thread ID' ),
			), fluent_abilities_messaging_pagination_schema() ),
		),
		'output_schema' => fluent_abilities_schema_list_output( 'messages', array(
			'id'           => array( 'type' => 'integer' ),
			'thread_id'    => array( 'type' => 'integer' ),
			'user_id'      => array( 'type' => 'integer' ),
			'display_name' => array( 'type' => 'string' ),
			'message'      => array( 'type' => 'string' ),
			'text'         => array( 'type' => 'string' ),
			'meta'         => array( 'type' => array( 'object', 'array', 'null' ), 'items' => array() ),
			'created_at'   => array( 'type' => 'string' ),
			'updated_at'   => array( 'type' => 'string' ),
		) ),
		'capability' => 'read',
		'callback' => function( $input ) {
			$thread = fluent_abilities_messaging_authorized_thread( $input['thread_id'] ?? null, 'read' );
			if ( is_wp_error( $thread ) ) {
				return $thread;
			}

			$pagination = fluent_abilities_messaging_pagination( $input );
			if ( is_wp_error( $pagination ) ) {
				return $pagination;
			}

			$query = wpFluent()->table( 'fcom_chat_messages' )
				->where( 'thread_id', (int) $input['thread_id'] )
				->orderBy( 'created_at', 'ASC' );

			$total = $query->count();
			$messages = $query->offset( $pagination['offset'] )
				->limit( $pagination['per_page'] )
				->get();

			$items = array();
			foreach ( $messages as $msg ) {
				$user = get_userdata( (int) $msg->user_id );
				$text = (string) ( $msg->text ?? '' );
				$items[] = array(
					'id'           => (int) $msg->id,
					'thread_id'    => (int) $thread->id,
					'user_id'      => (int) $msg->user_id,
					'display_name' => $user ? $user->display_name : '(unknown)',
					'text'         => $text,
					'message'      => $text,
					'meta'         => fluent_abilities_messaging_safe_meta( $msg->meta ?? null ),
					'created_at'   => (string) $msg->created_at,
					'updated_at'   => (string) ( $msg->updated_at ?? $msg->created_at ),
				);
			}

			return array( 'messages' => $items, 'total' => $total, 'page' => $pagination['page'], 'per_page' => $pagination['per_page'] );
		},
	) );

	// =========================================================================
	// GET MESSAGING STATS
	// =========================================================================

	$reg->read( 'fluent-messaging/get-messaging-stats', array(
		'label'       => 'Get Messaging Stats',
		'description' => 'Administrator-only: dashboard stats for total threads, total messages, active threads, messages today, messages this week, and the top five active threads.',
		'category'    => 'fluent-messaging',
		'input_schema' => array(
			'type'       => 'object',
		),
		'output_schema' => fluent_abilities_schema_item_output( array(
			'total_threads'      => array( 'type' => 'integer' ),
			'total_messages'     => array( 'type' => 'integer' ),
			'active_threads'     => array( 'type' => 'integer' ),
			'messages_today'     => array( 'type' => 'integer' ),
			'messages_this_week' => array( 'type' => 'integer' ),
			'top_threads'        => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
		) ),
		'capability' => 'manage_options',
		'callback' => function( $input ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return fluent_abilities_error( 'rest_forbidden', 'Only administrators may read Messaging statistics.' );
			}
			$private_thread_ids = function( $query ) {
				$query->select( 'id' )->from( 'fcom_chat_threads' )->whereNull( 'space_id' );
			};
			$total_threads  = (int) wpFluent()->table( 'fcom_chat_threads' )->whereNull( 'space_id' )->count();
			$total_messages = (int) wpFluent()->table( 'fcom_chat_messages' )->whereIn( 'thread_id', $private_thread_ids )->count();
			$active_threads = (int) wpFluent()->table( 'fcom_chat_threads' )
				->whereNull( 'space_id' )
				->where( 'status', 'active' )
				->count();

			$today = current_time( 'Y-m-d' ) . ' 00:00:00';
			$messages_today = (int) wpFluent()->table( 'fcom_chat_messages' )
				->whereIn( 'thread_id', $private_thread_ids )
				->where( 'created_at', '>=', $today )
				->count();

			$week_start = gmdate( 'Y-m-d', strtotime( 'monday this week', strtotime( current_time( 'Y-m-d' ) ) ) ) . ' 00:00:00';
			$messages_this_week = (int) wpFluent()->table( 'fcom_chat_messages' )
				->whereIn( 'thread_id', $private_thread_ids )
				->where( 'created_at', '>=', $week_start )
				->count();

			// Top 5 most active threads.
			$top_threads_raw = wpFluent()->table( 'fcom_chat_threads' )
				->whereNull( 'space_id' )
				->orderBy( 'message_count', 'DESC' )
				->limit( 5 )
				->get();

			$top_threads = array();
			foreach ( $top_threads_raw as $t ) {
				$top_threads[] = array(
					'id'            => (int) $t->id,
					'title'         => $t->title,
					'message_count' => (int) $t->message_count,
					'status'        => $t->status,
				);
			}

			return array(
				'total_threads'      => $total_threads,
				'total_messages'     => $total_messages,
				'active_threads'     => $active_threads,
				'messages_today'     => $messages_today,
				'messages_this_week' => $messages_this_week,
				'top_threads'        => $top_threads,
			);
		},
	) );

	// =========================================================================
	// SEND MESSAGE
	// =========================================================================

	$reg->write( 'fluent-messaging/send-message', array(
		'label'       => 'Send Message',
		'description' => 'Send a bounded message to an active chat thread. The sender is always the current authenticated WordPress user and must also have an active Fluent member profile and active participant pivot; administrators do not bypass sender membership.',
		'category'    => 'fluent-messaging',
		'input_schema' => array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'thread_id', 'text', 'request_key' ),
			'properties' => array(
				'thread_id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Thread ID to send the message to' ),
				'text'      => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 5000, 'description' => 'Message text content' ),
				'request_key' => array( 'type' => 'string', 'minLength' => 16, 'maxLength' => 128, 'pattern' => '^[A-Za-z0-9._:-]+$', 'description' => 'Durable caller-generated idempotency key' ),
			),
		),
		'output_schema' => fluent_abilities_schema_success_output( array(
			'id'         => array( 'type' => 'integer' ),
			'message_id' => array( 'type' => 'integer' ),
			'thread_id'  => array( 'type' => 'integer' ),
			'user_id'    => array( 'type' => 'integer' ),
			'created_at' => array( 'type' => 'string' ),
			'delivery_state' => array( 'type' => 'string', 'enum' => array( 'dispatched', 'degraded' ) ),
			'warnings'       => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
		) ),
		'capability'  => 'read',
		'annotations' => array( 'idempotent' => true ),
		'callback' => function( $input ) {
			$thread = fluent_abilities_messaging_authorized_thread( $input['thread_id'] ?? null, 'write' );
			if ( is_wp_error( $thread ) ) {
				return $thread;
			}
			$user_id = get_current_user_id();

			if ( ! isset( $input['text'] ) || ! is_string( $input['text'] ) ) {
				return fluent_abilities_messaging_invalid_input( 'text must be a string between 1 and 5000 characters.' );
			}
			if ( fluent_abilities_messaging_string_length( $input['text'] ) > 5000 ) {
				return fluent_abilities_messaging_invalid_input( 'text must be a string between 1 and 5000 characters.' );
			}
			$text = trim( wp_kses_post( $input['text'] ) );
			if ( '' === $text || fluent_abilities_messaging_string_length( $text ) > 5000 ) {
				return fluent_abilities_messaging_invalid_input( 'text must be a string between 1 and 5000 characters.' );
			}

			$claim = fluent_abilities_messaging_claim_request(
				'send-message',
				$user_id,
				(int) $thread->id,
				$input['request_key'] ?? null,
				hash( 'sha256', $text )
			);
			if ( is_wp_error( $claim ) ) {
				return $claim;
			}
			if ( ! $claim['claimed'] ) {
				return $claim['result'];
			}

			$sent = fluent_abilities_messaging_send_native_message( $thread, $user_id, $text, $claim['fingerprint'] );
			if ( is_wp_error( $sent ) ) {
				if ( 'create_failed' === $sent->get_error_code() ) {
					fluent_abilities_messaging_release_request( $claim );
				}
				return $sent;
			}
			$message    = $sent['message'];
			$message_id = (int) $message->id;

			$result = array(
				'success'    => true,
				'id'         => $message_id,
				'message_id' => $message_id,
				'thread_id'  => (int) $input['thread_id'],
				'user_id'    => $user_id,
				'created_at' => (string) $message->created_at,
				'delivery_state' => $sent['delivery_state'],
				'warnings'       => $sent['warnings'],
			);
			if ( ! fluent_abilities_messaging_complete_request( $claim, $result ) ) {
				$result['delivery_state'] = 'degraded';
				$result['warnings'][]     = 'idempotency_record_failed';
			}

			return $result;
		},
	) );

	$count = 5;
	error_log( "Abilities for Fluent: Registered {$count} Messaging abilities" );

}, 100 );
