<?php
/**
 * Knowledge Layer — Document Model.
 *
 * Simple $wpdb wrapper for the kl_documents table.
 * Handles JSON encoding/decoding for the metadata column,
 * soft delete, version incrementing, and slug generation.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\AbilitiesForAI\Knowledge
 */

namespace WickedEvolutions\AbilitiesForAI\Knowledge;

defined( 'ABSPATH' ) || exit;

class Document {

	/**
	 * Valid document types.
	 */
	const TYPES = array(
		'knowledge',
		'agent',
		'skill',
		'essence',
		'site-identity',
		'site-state',
		'capabilities',
		'diagnostic',
		'boot',
		'course',
		'template',
		'config',
		// Arc 3 / Stage 7a — a TurnEngine run's transcript. Same kl_documents
		// model as skill/agent (no new tables): session id, agent slug, objective,
		// turn summaries, and linkage ids into kl_activity, all in metadata.
		'transcript',
		// Arc 3 / Stage 7b — approvals-with-memory + budgets. Two operator-curated
		// content types over the SAME kl_documents model (no new tables):
		//   approval-grant    a remembered allow/deny for an agent + ability pattern
		//                     (the Wayland learned-permissions pattern).
		//   precondition-rule "ability X requires ability Y earlier in this session"
		//                     (exploration #119's buildable remainder).
		'approval-grant',
		'precondition-rule',
		// Arc 3 / Stage 7c — the TurnEngine surfaces. Three content types over the
		// SAME kl_documents model (no new tables):
		//   agent-job   a scheduled autonomous run (agent + objective + schedule +
		//               delivery target + budget + enabled), run by the JobRunner.
		//   job-result  the always-available Knowledge Layer delivery of a job run's
		//               result (the audit trail a scheduled run owes).
		//   chat-session the cockpit chat door's per-session record (the admin's
		//               objective + the engine session id + turn linkage).
		'agent-job',
		'job-result',
		'chat-session',
	);

	/**
	 * Get the table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'kl_documents';
	}

	/**
	 * Find a document by ID.
	 *
	 * @param int $id Document ID.
	 * @return object|null Row with decoded metadata, or null.
	 */
	public static function find( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i WHERE id = %d",
			self::table(),
			$id
		) );
		return $row ? self::decode( $row ) : null;
	}

	/**
	 * Find a document by doc_type + slug.
	 *
	 * @param string $doc_type Document type.
	 * @param string $slug     Document slug.
	 * @return object|null
	 */
	public static function find_by_slug( $doc_type, $slug ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i WHERE doc_type = %s AND slug = %s",
			self::table(),
			$doc_type,
			$slug
		) );
		return $row ? self::decode( $row ) : null;
	}

	/**
	 * List documents with filters.
	 *
	 * @param array $args {
	 *     @type string $doc_type Filter by type.
	 *     @type string $status   Filter by status. Default 'active'.
	 *     @type string $search   Search title and excerpt.
	 *     @type int[]  $tag_ids  Filter to documents tagged with ANY of the given tag IDs (OR-semantics).
	 *     @type int    $per_page Items per page. Default 20.
	 *     @type int    $page     Page number. Default 1.
	 *     @type string $order_by Column to sort by. One of title, status, created_at, or updated_at. Default updated_at.
	 *     @type string $order    Sort direction, asc or desc. Default desc.
	 * }
	 * @return array { 'items' => array, 'total' => int, 'page' => int, 'per_page' => int }
	 */
	public static function list_documents( $args = array() ) {
		global $wpdb;

		$table    = self::table();
		$where    = array( '1=1' );
		$values   = array();

		if ( ! empty( $args['doc_type'] ) ) {
			$where[]  = 'doc_type = %s';
			$values[] = $args['doc_type'];
		}

		$status   = $args['status'] ?? 'active';
		if ( $status !== 'all' ) {
			$where[]  = 'status = %s';
			$values[] = $status;
		}

		// Exclude archived by default unless explicitly requested.
		if ( $status === 'all' ) {
			$where[] = "status != 'archived'";
		}

		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[]  = '(title LIKE %s OR excerpt LIKE %s)';
			$values[] = $like;
			$values[] = $like;
		}

		// Tag filter as a correlated EXISTS subquery against kl_taggables, so
		// LIMIT/OFFSET applies to the filtered set (and the COUNT(*) reflects
		// the true total of matching docs). OR-semantics across tag_ids
		// matches the prior controller-side array_intersect behavior.
		if ( ! empty( $args['tag_ids'] ) ) {
			$tag_ids = array_values( array_filter( array_map( 'intval', (array) $args['tag_ids'] ) ) );
			if ( ! empty( $tag_ids ) ) {
				$taggable_table = $wpdb->prefix . 'kl_taggables';
				$placeholders   = implode( ',', array_fill( 0, count( $tag_ids ), '%d' ) );
				$where[]        = "EXISTS (SELECT 1 FROM {$taggable_table} kl_tg "
					. "WHERE kl_tg.taggable_id = {$table}.id "
					. "AND kl_tg.taggable_type = 'document' "
					. "AND kl_tg.tag_id IN ({$placeholders}))";
				foreach ( $tag_ids as $tid ) {
					$values[] = $tid;
				}
			}
		}

		$per_page = min( 100, max( 1, intval( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, intval( $args['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;
		$order_by = in_array( $args['order_by'] ?? '', array( 'title', 'status', 'created_at', 'updated_at' ), true )
			? $args['order_by']
			: 'updated_at';
		$order    = 'asc' === strtolower( (string) ( $args['order'] ?? 'desc' ) ) ? 'ASC' : 'DESC';

		$where_sql = implode( ' AND ', $where );

		// Count total.
		$count_sql = "SELECT COUNT(*) FROM %i WHERE {$where_sql}";
		$total     = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, array_merge( array( $table ), $values ) ) );

		// Fetch page.
		$query_sql = "SELECT id, slug, doc_type, title, excerpt, status, source, version, locked, author_id, parent_id, wp_post_id, created_at, updated_at FROM %i WHERE {$where_sql} ORDER BY {$order_by} {$order} LIMIT %d OFFSET %d";
		$rows      = $wpdb->get_results( $wpdb->prepare( $query_sql, array_merge( array( $table ), $values, array( $per_page, $offset ) ) ) );

		return array(
			'items'    => $rows ?: array(),
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * Read complete document rows for internal runtime policy and job consumers.
	 *
	 * This intentionally does not share list_documents()' paginated public shape:
	 * runtime callers need decoded metadata, must distinguish an empty set from a
	 * failed query, and should not hydrate each result with a separate find().
	 * Keep the accepted filters deliberately narrow so this remains an internal
	 * read seam rather than a second public listing API.
	 *
	 * @param array $args {
	 *     @type string $doc_type    Required document type filter.
	 *     @type string $status      Status filter. Default 'active'.
	 *     @type string $slug_prefix Optional deterministic slug prefix filter.
	 *     @type array  $slug_prefixes Optional deterministic slug prefixes matched with OR.
	 * }
	 * @return object[]|\WP_Error Decoded rows, or a typed persistence error.
	 */
	public static function read_runtime_documents( $args = array() ) {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return self::runtime_read_error( 'unavailable' );
		}
		if ( empty( $args['doc_type'] ) ) {
			return self::runtime_read_error( 'invalid_filter' );
		}

		$table  = self::table();
		$where  = array( '1=1' );
		$values = array( $table );

		$where[]  = 'doc_type = %s';
		$values[] = (string) $args['doc_type'];

		$status = $args['status'] ?? 'active';
		if ( 'all' !== $status ) {
			$where[]  = 'status = %s';
			$values[] = (string) $status;
		}

		$prefixes = isset( $args['slug_prefixes'] ) && is_array( $args['slug_prefixes'] )
			? $args['slug_prefixes']
			: array( $args['slug_prefix'] ?? '' );
		$prefixes = array_values( array_unique( array_filter( array_map( 'strval', $prefixes ), 'strlen' ) ) );
		if ( ! empty( $prefixes ) ) {
			$likes = array();
			foreach ( $prefixes as $prefix ) {
				$likes[]  = 'slug LIKE %s';
				$values[] = ( method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $prefix ) : addcslashes( $prefix, '_%\\' ) ) . '%';
			}
			$where[] = '(' . implode( ' OR ', $likes ) . ')';
		}

		$sql = 'SELECT * FROM %i WHERE ' . implode( ' AND ', $where ) . ' ORDER BY id ASC';
		$wpdb->last_error = '';
		$rows              = $wpdb->get_results( $wpdb->prepare( $sql, $values ) );
		if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
			return self::runtime_read_error( 'select' );
		}

		return array_map( array( self::class, 'decode' ), $rows );
	}

	/**
	 * Create a new document.
	 *
	 * @param array $data               Document data.
	 * @param bool  $manage_transaction Whether this method owns the transaction boundary.
	 * @return object|WP_Error Created document or error.
	 */
	public static function create( $data, $manage_transaction = true ) {
		global $wpdb;

		$doc_type = $data['doc_type'] ?? '';
		if ( ! in_array( $doc_type, self::TYPES, true ) ) {
			return new \WP_Error( 'invalid_doc_type', 'Invalid document type: ' . $doc_type );
		}

		$slug = $data['slug'] ?? sanitize_title( $data['title'] ?? '' );
		if ( empty( $slug ) ) {
			return new \WP_Error( 'empty_slug', 'Document slug cannot be empty.' );
		}

		// Check unique constraint.
		if ( self::find_by_slug( $doc_type, $slug ) ) {
			return new \WP_Error( 'duplicate_slug', "A {$doc_type} document with slug '{$slug}' already exists." );
		}

		$now = current_time( 'mysql', true );

		$insert = array(
			'slug'       => $slug,
			'doc_type'   => $doc_type,
			'title'      => $data['title'] ?? '',
			'content'    => $data['content'] ?? '',
			'excerpt'    => $data['excerpt'] ?? '',
			'status'     => $data['status'] ?? 'active',
			'source'     => $data['source'] ?? 'ai',
			'version'    => 1,
			'locked'     => ! empty( $data['locked'] ) ? 1 : 0,
			'metadata'   => wp_json_encode( $data['metadata'] ?? new \stdClass() ),
			'author_id'  => $data['author_id'] ?? get_current_user_id(),
			'parent_id'  => $data['parent_id'] ?? null,
			'created_at' => $now,
			'updated_at' => $now,
		);

		if ( $manage_transaction && false === $wpdb->query( 'START TRANSACTION' ) ) {
			return self::create_persistence_error(
				'document_transaction_failed',
				'Could not start the document creation transaction.',
				'begin',
				0,
				'not_started'
			);
		}

		$result = $wpdb->insert( self::table(), $insert );
		if ( false === $result ) {
			return self::rollback_failed_create(
				self::create_persistence_error( 'db_insert_error', 'Failed to create document: ' . $wpdb->last_error, 'insert' ),
				0,
				$manage_transaction
			);
		}

		$document_id = (int) $wpdb->insert_id;
		$doc         = self::find( $document_id );
		if ( ! $doc ) {
			return self::rollback_failed_create(
				self::create_persistence_error( 'db_read_error', 'Document was inserted but could not be read back.', 'read', $document_id ),
				$document_id,
				$manage_transaction
			);
		}

		// Create initial revision.
		if ( false === Revision::create_from_document( $doc, 'Initial version' ) ) {
			return self::rollback_failed_create(
				self::create_persistence_error( 'revision_create_error', 'Failed to create the initial document revision: ' . $wpdb->last_error, 'revision', $document_id ),
				$document_id,
				$manage_transaction
			);
		}

		if ( $manage_transaction && false === $wpdb->query( 'COMMIT' ) ) {
			return self::rollback_failed_create(
				self::create_persistence_error(
					'document_transaction_commit_failed',
					'Failed to commit document creation.',
					'commit',
					$document_id,
					'unknown'
				),
				$document_id
			);
		}

		return $doc;
	}

	/**
	 * Update a document. Creates a revision before updating.
	 *
	 * @param int      $id               Document ID.
	 * @param array    $data             Fields to update.
	 * @param bool     $replace_metadata Whether metadata replaces instead of merges.
	 * @param int|null $expected_version Version held by the caller, when concurrency must be enforced.
	 * @return object|WP_Error Updated document or error.
	 */
	public static function update( $id, $data, $replace_metadata = false, $expected_version = null ) {
		global $wpdb;

		$doc = self::find( $id );
		if ( ! $doc ) {
			return new \WP_Error( 'not_found', 'Document not found.' );
		}

		if ( $doc->locked ) {
			return new \WP_Error( 'locked', 'This document is locked. Use knowledge/fork to create an editable copy.' );
		}

		if ( null !== $expected_version && (int) $expected_version !== (int) $doc->version ) {
			return self::write_conflict( $id, (int) $expected_version, $doc );
		}

		$write_version = null === $expected_version ? (int) $doc->version : (int) $expected_version;

		// Snapshot current state before updating.
		$change_summary = $data['change_summary'] ?? 'Updated';
		if ( false === Revision::create_from_document( $doc, $change_summary ) ) {
			return new \WP_Error( 'revision_create_error', 'Failed to snapshot the document before updating.' );
		}

		$update = array( 'updated_at' => current_time( 'mysql', true ) );

		$allowed = array( 'title', 'content', 'excerpt', 'status' );
		foreach ( $allowed as $field ) {
			if ( isset( $data[ $field ] ) ) {
				$update[ $field ] = $data[ $field ];
			}
		}

		if ( isset( $data['metadata'] ) ) {
			if ( $replace_metadata ) {
				$update['metadata'] = wp_json_encode( (array) $data['metadata'] );
			} else {
				$existing_meta      = $doc->metadata ?: array();
				$merged             = array_merge( (array) $existing_meta, (array) $data['metadata'] );
				$update['metadata'] = wp_json_encode( $merged );
			}
		}

		// Increment version.
		$update['version'] = $write_version + 1;

		$result = $wpdb->update(
			self::table(),
			$update,
			array(
				'id'      => $id,
					'version' => $write_version,
			)
		);
		if ( false === $result ) {
			return new \WP_Error( 'db_update_error', 'Failed to update document: ' . $wpdb->last_error );
		}
		if ( 0 === $result ) {
			return self::write_conflict( $id, $write_version );
		}

		// Prune old revisions.
		Revision::prune( $id );

		$updated = self::find( $id );
		if ( ! $updated ) {
			return new \WP_Error( 'db_read_error', 'Document was updated but could not be read back.' );
		}

		return $updated;
	}

	/**
	 * Soft-delete a document (status → archived).
	 *
	 * @param int      $id               Document ID.
	 * @param int|null $expected_version Version held by the caller, when concurrency must be enforced.
	 * @return true|WP_Error
	 */
	public static function archive( $id, $expected_version = null ) {
		global $wpdb;

		$doc = self::find( $id );
		if ( ! $doc ) {
			return new \WP_Error( 'not_found', 'Document not found.' );
		}
		if ( $doc->locked ) {
			return new \WP_Error( 'locked', 'Locked documents cannot be archived.' );
		}
		if ( null !== $expected_version && (int) $expected_version !== (int) $doc->version ) {
			return self::write_conflict( $id, (int) $expected_version, $doc );
		}

		$write_version = null === $expected_version ? (int) $doc->version : (int) $expected_version;

		if ( false === Revision::create_from_document( $doc, 'Archived' ) ) {
			return new \WP_Error( 'revision_create_error', 'Failed to snapshot the document before archiving.' );
		}

		$result = $wpdb->update(
			self::table(),
			array(
				'status'     => 'archived',
				'version'    => $write_version + 1,
				'updated_at' => current_time( 'mysql', true ),
			),
			array(
				'id'      => $id,
				'version' => $write_version,
			)
		);
		if ( false === $result ) {
			return new \WP_Error( 'db_archive_error', 'Failed to archive document: ' . $wpdb->last_error );
		}
		if ( 0 === $result ) {
			return self::write_conflict( $id, $write_version );
		}

		Revision::prune( $id );

		return true;
	}

	/**
	 * Roll back a failed create and promote an unconfirmed rollback to an auditable error.
	 *
	 * @param WP_Error $failure           Original persistence failure.
	 * @param int      $document_id       Inserted document ID, when available.
	 * @param bool     $manage_transaction Whether this method owns the transaction boundary.
	 * @return WP_Error
	 */
	private static function rollback_failed_create( $failure, $document_id = 0, $manage_transaction = true ) {
		global $wpdb;

		if ( ! $manage_transaction ) {
			return $failure;
		}

		if ( false === $wpdb->query( 'ROLLBACK' ) ) {
			return new \WP_Error(
				'document_transaction_rollback_failed',
				'Document creation failed and rollback could not be confirmed.',
				array(
					'status'            => 500,
					'operation'         => 'rollback',
					'document_id'       => $document_id,
					'persistence_state' => 'unknown',
					'database_error'    => (string) $wpdb->last_error,
					'cause'             => array(
						'code'    => $failure->get_error_code(),
						'message' => $failure->get_error_message(),
						'data'    => $failure->get_error_data(),
					),
				)
			);
		}

		$data                   = (array) $failure->get_error_data();
		$data['rollback_state'] = 'succeeded';
		if ( 'unknown' !== ( $data['persistence_state'] ?? '' ) ) {
			$data['persistence_state'] = 'rolled_back';
		}

		return new \WP_Error( $failure->get_error_code(), $failure->get_error_message(), $data );
	}

	/**
	 * Build a typed, auditable document-create persistence error.
	 *
	 * @param string $code              Stable public error code.
	 * @param string $message           Public error message.
	 * @param string $operation         Failed transaction operation.
	 * @param int    $document_id       Inserted document ID, when available.
	 * @param string $persistence_state Known persistence state.
	 * @return WP_Error
	 */
	private static function create_persistence_error( $code, $message, $operation, $document_id = 0, $persistence_state = 'transaction_open' ) {
		global $wpdb;

		return new \WP_Error(
			$code,
			$message,
			array(
				'status'            => 500,
				'operation'         => $operation,
				'document_id'       => $document_id,
				'persistence_state' => $persistence_state,
				'database_error'    => (string) $wpdb->last_error,
			)
		);
	}

	/**
	 * Build a stable, non-sensitive error for internal runtime document reads.
	 *
	 * @param string $operation Failed read operation.
	 * @return \WP_Error
	 */
	private static function runtime_read_error( $operation ) {
		return new \WP_Error(
			'mycelium_document_store_unreadable',
			'Runtime document controls could not be read.',
			array( 'operation' => (string) $operation )
		);
	}

	/**
	 * Build a consistent optimistic-concurrency error for document writes.
	 *
	 * @param int         $id               Document ID.
	 * @param int         $expected_version Version read before the attempted write.
	 * @param object|null $current          Already-read current document, when available.
	 * @return WP_Error
	 */
	private static function write_conflict( $id, $expected_version, $current = null ) {
		$current = $current ?: self::find( $id );
		if ( ! $current ) {
			return new \WP_Error( 'not_found', 'Document no longer exists.' );
		}

		return new \WP_Error(
			'edit_conflict',
			'The document changed while this write was in progress. Reload it and retry.',
			array(
				'status'           => 409,
				'expected_version' => $expected_version,
				'current_version'  => (int) $current->version,
			)
		);
	}

	/**
	 * Fork a locked document — create an editable copy.
	 *
	 * @param int   $id    Document ID to fork.
	 * @param array $overrides Optional title/slug overrides.
	 * @return object|WP_Error The new forked document.
	 */
	public static function fork( $id, $overrides = array() ) {
		$doc = self::find( $id );
		if ( ! $doc ) {
			return new \WP_Error( 'not_found', 'Document not found.' );
		}
		if ( ! $doc->locked ) {
			return new \WP_Error( 'not_locked', 'Only locked documents can be forked. Use knowledge/update for unlocked documents.' );
		}

		$title = $overrides['title'] ?? $doc->title . ' (Custom)';
		$slug  = $overrides['slug'] ?? sanitize_title( $title );

		return self::create( array(
			'doc_type'  => $doc->doc_type,
			'title'     => $title,
			'slug'      => $slug,
			'content'   => $doc->content,
			'excerpt'   => $doc->excerpt,
			'status'    => 'active',
			'source'    => 'fork',
			'locked'    => false,
			'metadata'  => $doc->metadata,
			'parent_id' => $doc->id,
		) );
	}

	/**
	 * Set the WordPress post ID for a published document.
	 *
	 * @param int      $id               Document ID.
	 * @param int      $wp_post_id       WordPress post ID.
	 * @param int|null $expected_version Document version that is being published.
	 * @return bool
	 */
	public static function set_wp_post_id( $id, $wp_post_id, $expected_version = null ) {
		global $wpdb;
		$where = array( 'id' => $id );
		if ( null !== $expected_version ) {
			$where['version'] = (int) $expected_version;
		}

		return 1 === (int) $wpdb->update(
			self::table(),
			array( 'wp_post_id' => $wp_post_id ),
			$where
		);
	}

	/**
	 * Clear a publication link only when it still points at the compensated post.
	 *
	 * @param int $id         Document ID.
	 * @param int $wp_post_id WordPress post ID being removed.
	 * @return bool
	 */
	public static function clear_wp_post_id( $id, $wp_post_id ) {
		global $wpdb;

		return 1 === (int) $wpdb->update(
			self::table(),
			array( 'wp_post_id' => null ),
			array(
				'id'         => $id,
				'wp_post_id' => $wp_post_id,
			)
		);
	}

	/**
	 * Decode metadata JSON on a row object.
	 *
	 * @param object $row Database row.
	 * @return object Row with decoded metadata.
	 */
	private static function decode( $row ) {
		if ( isset( $row->metadata ) && is_string( $row->metadata ) ) {
			$row->metadata = json_decode( $row->metadata, true );
		}
		$row->id        = (int) $row->id;
		$row->version   = (int) $row->version;
		$row->locked    = (bool) $row->locked;
		$row->author_id = (int) $row->author_id;
		$row->parent_id  = $row->parent_id ? (int) $row->parent_id : null;
		$row->wp_post_id = isset( $row->wp_post_id ) ? ( $row->wp_post_id ? (int) $row->wp_post_id : null ) : null;
		return $row;
	}
}
