<?php
/**
 * Knowledge Layer — Session Model.
 *
 * Append-only model for the kl_sessions table.
 * Sessions are never updated or deleted — only inserted.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\AbilitiesForAI\Knowledge
 */

namespace WickedEvolutions\AbilitiesForAI\Knowledge;

defined( 'ABSPATH' ) || exit;

class Session {

	/**
	 * Get the table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'kl_sessions';
	}

	/**
	 * Find a session by session_id.
	 *
	 * @param string $session_id Unique session identifier.
	 * @return object|null
	 */
	public static function find( $session_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i WHERE session_id = %s",
			self::table(),
			$session_id
		) );
		return $row ? self::decode( $row ) : null;
	}

	/**
	 * List sessions with filters.
	 *
	 * @param array $args {
	 *     @type string $agent_type Filter by agent type.
	 *     @type string $since      ISO date — only sessions started after this.
	 *     @type int    $document_id Only sessions that modified this document ID.
	 *     @type int    $per_page   Items per page. Default 20.
	 *     @type int    $page       Page number. Default 1.
	 * }
	 * @return array { 'items' => array, 'total' => int, 'page' => int, 'per_page' => int }
	 */
	public static function list_sessions( $args = array() ) {
		global $wpdb;

		$table  = self::table();
		$where  = array( '1=1' );
		$values = array();

		if ( ! empty( $args['agent_type'] ) ) {
			$where[]  = 'agent_type = %s';
			$values[] = $args['agent_type'];
		}

		if ( ! empty( $args['since'] ) ) {
			$where[]  = 'started_at >= %s';
			$values[] = $args['since'];
		}

		if ( array_key_exists( 'document_id', $args ) ) {
			$document_ids = self::normalize_documents_modified( array( $args['document_id'] ) );
			if ( empty( $document_ids ) ) {
				// An invalid requested document must not broaden a filtered history view.
				$where[] = '1=0';
			} else {
				$document_id = $document_ids[0];
				// Existing installations can contain JSON numbers or the pre-normalization
				// JSON strings. Keep both readable without changing the table contract.
				// JSON predicates may scan legacy rows, so this remains one count plus one
				// pagination-bounded item query rather than a schema expansion.
				$where[]  = '(JSON_CONTAINS(documents_modified, %s) OR JSON_CONTAINS(documents_modified, JSON_QUOTE(%s)))';
				$values[] = wp_json_encode( $document_id );
				$values[] = (string) $document_id;
			}
		}

		$per_page = min( 100, max( 1, intval( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, intval( $args['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;

		$where_sql = implode( ' AND ', $where );

		$total = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM %i WHERE {$where_sql}",
			array_merge( array( $table ), $values )
		) );

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, session_id, agent_type, model, started_at, ended_at, summary, protocols_run, documents_modified, findings, whats_next, user_id, created_at FROM %i WHERE {$where_sql} ORDER BY started_at DESC LIMIT %d OFFSET %d",
			array_merge( array( $table ), $values, array( $per_page, $offset ) )
		) );

		return array(
			'items'    => array_map( array( self::class, 'decode' ), $rows ?: array() ),
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * Log a new session (append-only).
	 *
	 * @param array $data Session data.
	 * @return object|WP_Error Created session or error.
	 */
	public static function log( $data ) {
		global $wpdb;

		$session_id = $data['session_id'] ?? '';
		if ( empty( $session_id ) ) {
			return new \WP_Error( 'empty_session_id', 'Session ID is required.' );
		}

		// Reject duplicates.
		if ( self::find( $session_id ) ) {
			return new \WP_Error( 'duplicate_session', "Session '{$session_id}' already exists." );
		}

		$insert = array(
			'session_id'         => $session_id,
			'agent_type'         => $data['agent_type'] ?? '',
			'model'              => $data['model'] ?? '',
			'started_at'         => $data['started_at'] ?? current_time( 'mysql', true ),
			'ended_at'           => $data['ended_at'] ?? null,
			'summary'            => $data['summary'] ?? '',
			'protocols_run'      => wp_json_encode( $data['protocols_run'] ?? array() ),
			'documents_modified' => wp_json_encode( self::normalize_documents_modified( $data['documents_modified'] ?? array() ) ),
			'findings'           => wp_json_encode( $data['findings'] ?? array() ),
			'whats_next'         => $data['whats_next'] ?? null,
			'user_id'            => $data['user_id'] ?? get_current_user_id(),
			'created_at'         => current_time( 'mysql', true ),
		);

		$result = $wpdb->insert( self::table(), $insert );
		if ( false === $result ) {
			return new \WP_Error( 'db_insert_error', 'Failed to log session: ' . $wpdb->last_error );
		}

		return self::find( $session_id );
	}

	/**
	 * Update an existing session.
	 *
	 * @param string $session_id Session identifier.
	 * @param array  $data       Updatable fields.
	 * @return object|WP_Error Updated session or error.
	 */
	public static function update( $session_id, $data ) {
		global $wpdb;
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'no_fields', 'No updatable fields provided.', array( 'status' => 400 ) );
		}

		$session = self::find( $session_id );
		if ( ! $session ) {
			return new \WP_Error( 'not_found', 'Session not found.' );
		}

		$allowed = array( 'summary', 'findings', 'whats_next', 'protocols_run', 'documents_modified' );
		$update  = array();

		foreach ( $allowed as $field ) {
			if ( ! array_key_exists( $field, $data ) ) {
				continue;
			}

			$value = $data[ $field ];

			// JSON-encode array fields.
			if ( in_array( $field, array( 'findings', 'protocols_run', 'documents_modified' ), true ) ) {
				$value = wp_json_encode(
					'documents_modified' === $field
						? self::normalize_documents_modified( $value )
						: ( is_array( $value ) ? $value : array() )
				);
			}

			$update[ $field ] = $value;
		}

		if ( empty( $update ) ) {
			return new \WP_Error( 'no_fields', 'No updatable fields provided.', array( 'status' => 400 ) );
		}

		$result = $wpdb->update( self::table(), $update, array( 'session_id' => $session_id ) );
		if ( false === $result ) {
			return new \WP_Error( 'db_update_error', 'Failed to update session: ' . $wpdb->last_error );
		}

		return self::find( $session_id );
	}

	/**
	 * Delete a session by session_id.
	 *
	 * @param string $session_id Session identifier.
	 * @return true|WP_Error
	 */
	public static function delete( $session_id ) {
		global $wpdb;

		$session = self::find( $session_id );
		if ( ! $session ) {
			return new \WP_Error( 'not_found', 'Session not found.' );
		}

		$result = $wpdb->delete( self::table(), array( 'session_id' => $session_id ) );
		if ( false === $result ) {
			return new \WP_Error( 'db_delete_error', 'Failed to delete session: ' . $wpdb->last_error );
		}

		return true;
	}

	/**
	 * Get the most recent session.
	 *
	 * @return object|null
	 */
	public static function latest() {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i ORDER BY started_at DESC LIMIT 1",
			self::table()
		) );
		return $row ? self::decode( $row ) : null;
	}

	/**
	 * Count total sessions.
	 *
	 * @return int
	 */
	public static function count() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM %i",
			self::table()
		) );
	}

	/**
	 * Normalize document references at every model and REST boundary.
	 *
	 * Numeric strings remain readable for rows written before canonical storage;
	 * new writes always use unique positive integer IDs.
	 *
	 * @param mixed $document_ids Candidate document IDs.
	 * @return int[]
	 */
	public static function normalize_documents_modified( $document_ids ) {
		if ( ! is_array( $document_ids ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $document_ids as $document_id ) {
			if ( is_int( $document_id ) ) {
				$id = $document_id;
			} elseif ( is_string( $document_id ) && preg_match( '/^[1-9][0-9]*$/', $document_id ) ) {
				$digits  = $document_id;
				$maximum = (string) PHP_INT_MAX;
				if ( '' === $digits
					|| strlen( $digits ) > strlen( $maximum )
					|| ( strlen( $digits ) === strlen( $maximum ) && strcmp( $digits, $maximum ) > 0 )
				) {
					continue;
				}
				$id = (int) $digits;
			} else {
				continue;
			}

			if ( $id > 0 ) {
				$normalized[ $id ] = $id;
			}
		}

		return array_values( $normalized );
	}

	/**
	 * Decode JSON columns on a row object.
	 *
	 * @param object $row Database row.
	 * @return object
	 */
	private static function decode( $row ) {
		$row->id      = (int) $row->id;
		$row->user_id = (int) $row->user_id;
		$row->duration_minutes = null;
		if ( ! empty( $row->started_at ) && ! empty( $row->ended_at ) ) {
			$duration = strtotime( $row->ended_at ) - strtotime( $row->started_at );
			$row->duration_minutes = max( 0, (int) round( $duration / 60 ) );
		}

		foreach ( array( 'protocols_run', 'documents_modified', 'findings' ) as $col ) {
			if ( isset( $row->$col ) && is_string( $row->$col ) ) {
				$row->$col = json_decode( $row->$col, true );
			}
		}
		$row->documents_modified = self::normalize_documents_modified( $row->documents_modified ?? array() );

		return $row;
	}
}
