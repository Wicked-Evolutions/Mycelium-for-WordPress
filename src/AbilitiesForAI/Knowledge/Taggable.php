<?php
/**
 * Knowledge Layer — Taggable Helper.
 *
 * Provides polymorphic tagging operations for any KL entity
 * (documents, sessions, observations) via the kl_taggables pivot table.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\AbilitiesForAI\Knowledge
 */

namespace WickedEvolutions\AbilitiesForAI\Knowledge;

defined( 'ABSPATH' ) || exit;

class Taggable {

	/**
	 * Allowed taggable types (short strings, not FQCNs).
	 */
	const TYPES = array( 'document', 'session', 'observation' );

	/**
	 * Get the pivot table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'kl_taggables';
	}

	/**
	 * Validate a taggable_type value.
	 *
	 * @param string $type Type to validate.
	 * @return true|WP_Error
	 */
	private static function validate_type( $type ) {
		if ( ! in_array( $type, self::TYPES, true ) ) {
			return new \WP_Error(
				'invalid_taggable_type',
				sprintf( 'Invalid taggable type: %s. Allowed: %s', $type, implode( ', ', self::TYPES ) )
			);
		}
		return true;
	}

	/**
	 * Verify that a polymorphic tag target exists before mutating the pivot.
	 *
	 * @param int    $taggable_id   Entity primary key.
	 * @param string $taggable_type Entity type.
	 * @return true|WP_Error
	 */
	private static function validate_target( $taggable_id, $taggable_type ) {
		global $wpdb;

		$taggable_id = (int) $taggable_id;
		if ( $taggable_id < 1 ) {
			return new \WP_Error( 'invalid_taggable_target', 'The tag target does not exist.' );
		}

		$tables = array(
			'document'    => Document::table(),
			'session'     => Session::table(),
			'observation' => Observation::table(),
		);
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare(
			'SELECT id FROM %i WHERE id = %d',
			$tables[ $taggable_type ],
			$taggable_id
		) );

		if ( false === $found || (int) $found !== $taggable_id ) {
			if ( '' !== (string) $wpdb->last_error ) {
				return new \WP_Error( 'tag_target_read_failed', 'Could not verify the tag target.' );
			}
			return new \WP_Error( 'invalid_taggable_target', 'The tag target does not exist.' );
		}

		return true;
	}

	/**
	 * Assign tags to an entity.
	 *
	 * Uses INSERT IGNORE to skip duplicates (UNIQUE index prevents them at DB level).
	 *
	 * @param array  $tag_ids       Tag IDs to assign.
	 * @param int    $taggable_id   Entity ID.
	 * @param string $taggable_type Entity type.
	 * @param bool   $manage_transaction Whether this method owns the transaction boundary.
	 * @return array|WP_Error List of assigned tag IDs, or error.
	 */
	public static function assign( $tag_ids, $taggable_id, $taggable_type, $manage_transaction = true ) {
		global $wpdb;

		$valid = self::validate_type( $taggable_type );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$valid = self::validate_target( $taggable_id, $taggable_type );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$tag_ids = array_values( array_unique( array_map( 'intval', (array) $tag_ids ) ) );
		foreach ( $tag_ids as $tag_id ) {
			if ( $tag_id < 1 || ! Tag::find( $tag_id ) ) {
				return new \WP_Error( 'invalid_tag_id', sprintf( 'Tag %d does not exist.', $tag_id ) );
			}
		}

		if ( $manage_transaction && false === $wpdb->query( 'START TRANSACTION' ) ) {
			return self::transaction_error( 'tag_assignment_transaction_failed', 'Could not start the tag assignment transaction.', 'begin', 'not_started' );
		}

		$now      = current_time( 'mysql', true );
		$assigned = array();

		foreach ( $tag_ids as $tag_id ) {
			// INSERT IGNORE skips an existing assignment without treating it as a failure.
			$inserted = $wpdb->query( $wpdb->prepare(
				"INSERT IGNORE INTO %i (tag_id, taggable_id, taggable_type, created_at) VALUES (%d, %d, %s, %s)",
				self::table(),
				$tag_id,
				$taggable_id,
				$taggable_type,
				$now
			) );
			if ( false === $inserted ) {
				$failure = new \WP_Error( 'tag_assignment_failed', 'Failed to assign tags: ' . $wpdb->last_error );
				return self::rollback_transaction_failure( $failure, $manage_transaction );
			}

			$assigned[] = $tag_id;
		}
		if ( $manage_transaction ) {
			$committed = self::commit_transaction( 'tag_assignment_commit_failed', 'Failed to commit tag assignments.' );
			if ( is_wp_error( $committed ) ) {
				return $committed;
			}
		}

		return $assigned;
	}

	/**
	 * Remove tags from an entity.
	 *
	 * @param array  $tag_ids       Tag IDs to remove.
	 * @param int    $taggable_id   Entity ID.
	 * @param string $taggable_type Entity type.
	 * @param bool   $manage_transaction Whether this method owns the transaction boundary.
	 * @return array|WP_Error List of removed tag IDs, or error.
	 */
	public static function unassign( $tag_ids, $taggable_id, $taggable_type, $manage_transaction = true ) {
		global $wpdb;

		$valid = self::validate_type( $taggable_type );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$tag_ids = array_values( array_unique( array_map( 'intval', (array) $tag_ids ) ) );
		if ( $manage_transaction && false === $wpdb->query( 'START TRANSACTION' ) ) {
			return self::transaction_error( 'tag_unassignment_transaction_failed', 'Could not start the tag unassignment transaction.', 'begin', 'not_started' );
		}

		$removed = array();

		foreach ( $tag_ids as $tag_id ) {
			$tag_id = (int) $tag_id;

			$deleted = $wpdb->delete( self::table(), array(
				'tag_id'        => $tag_id,
				'taggable_id'   => $taggable_id,
				'taggable_type' => $taggable_type,
			), array( '%d', '%d', '%s' ) );

			if ( false === $deleted ) {
				$failure = new \WP_Error( 'tag_unassignment_failed', 'Failed to remove tag assignments: ' . $wpdb->last_error );
				return self::rollback_transaction_failure( $failure, $manage_transaction );
			}

			if ( $deleted > 0 ) {
				$removed[] = $tag_id;
			}
		}

		if ( $manage_transaction ) {
			$committed = self::commit_transaction( 'tag_unassignment_commit_failed', 'Failed to commit tag removals.' );
			if ( is_wp_error( $committed ) ) {
				return $committed;
			}
		}

		return $removed;
	}

	/**
	 * Get all tags for an entity.
	 *
	 * @param int    $taggable_id   Entity ID.
	 * @param string $taggable_type Entity type.
	 * @return array|WP_Error Array of tag objects, or error.
	 */
	public static function getFor( $taggable_id, $taggable_type ) {
		global $wpdb;

		$valid = self::validate_type( $taggable_type );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$tags_table = Tag::table();
		$pivot      = self::table();

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT t.* FROM %i t INNER JOIN %i p ON t.id = p.tag_id WHERE p.taggable_id = %d AND p.taggable_type = %s ORDER BY t.title ASC",
			$tags_table,
			$pivot,
			$taggable_id,
			$taggable_type
		) );
		if ( null === $rows || false === $rows ) {
			return new \WP_Error( 'tag_read_failed', 'Failed to read tag assignments: ' . $wpdb->last_error );
		}

		return array_map( function( $row ) {
			$row->id = (int) $row->id;
			return $row;
		}, $rows );
	}

	/**
	 * Get all entity IDs with a specific tag.
	 *
	 * @param int    $tag_id        Tag ID.
	 * @param string $taggable_type Entity type.
	 * @return array|WP_Error Array of entity IDs, or error.
	 */
	public static function getEntities( $tag_id, $taggable_type ) {
		global $wpdb;

		$valid = self::validate_type( $taggable_type );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT taggable_id FROM %i WHERE tag_id = %d AND taggable_type = %s",
			self::table(),
			$tag_id,
			$taggable_type
		) );
		if ( null === $ids || false === $ids ) {
			return new \WP_Error( 'tag_entity_read_failed', 'Failed to read tagged entities: ' . $wpdb->last_error );
		}

		return array_map( 'intval', $ids );
	}

	/**
	 * Sync tags for an entity — replace all current tags with the given set.
	 *
	 * @param array  $tag_ids       Tag IDs to sync.
	 * @param int    $taggable_id   Entity ID.
	 * @param string $taggable_type Entity type.
	 * @param bool   $manage_transaction Whether this method owns the transaction boundary.
	 * @return array|WP_Error List of synced tag IDs, or error.
	 */
	public static function sync( $tag_ids, $taggable_id, $taggable_type, $manage_transaction = true ) {
		global $wpdb;

		$valid = self::validate_type( $taggable_type );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$valid = self::validate_target( $taggable_id, $taggable_type );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$tag_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $tag_ids ) ) ) );
		foreach ( $tag_ids as $tag_id ) {
			if ( ! Tag::find( $tag_id ) ) {
				return new \WP_Error( 'invalid_tag_id', sprintf( 'Tag %d does not exist.', $tag_id ) );
			}
		}

		if ( $manage_transaction && false === $wpdb->query( 'START TRANSACTION' ) ) {
			return self::transaction_error( 'tag_sync_transaction_failed', 'Could not start the tag synchronization transaction.', 'begin', 'not_started' );
		}

		$deleted = $wpdb->delete( self::table(), array(
			'taggable_id'   => $taggable_id,
			'taggable_type' => $taggable_type,
		), array( '%d', '%s' ) );
		if ( false === $deleted ) {
			$failure = new \WP_Error( 'tag_sync_delete_failed', 'Failed to replace existing tag assignments: ' . $wpdb->last_error );
			return self::rollback_transaction_failure( $failure, $manage_transaction );
		}

		$assigned = self::assign( $tag_ids, $taggable_id, $taggable_type, false );
		if ( is_wp_error( $assigned ) ) {
			return self::rollback_transaction_failure( $assigned, $manage_transaction );
		}

		if ( $manage_transaction ) {
			$committed = self::commit_transaction( 'tag_sync_commit_failed', 'Failed to commit tag synchronization.' );
			if ( is_wp_error( $committed ) ) {
				return $committed;
			}
		}

		return $assigned;
	}

	/**
	 * Roll back an owned tag transaction and surface an unconfirmed state.
	 *
	 * @param \WP_Error $failure            Original failure.
	 * @param bool      $manage_transaction Whether this method owns the transaction.
	 * @return \WP_Error
	 */
	private static function rollback_transaction_failure( $failure, $manage_transaction ) {
		global $wpdb;

		if ( ! $manage_transaction ) {
			return $failure;
		}

		if ( false === $wpdb->query( 'ROLLBACK' ) ) {
			return new \WP_Error(
				'tag_transaction_rollback_failed',
				'Tag persistence failed and rollback could not be confirmed.',
				array(
					'status'            => 500,
					'operation'         => 'rollback',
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
		$data['status']         = $data['status'] ?? 500;
		$data['rollback_state'] = 'succeeded';
		if ( 'unknown' !== ( $data['persistence_state'] ?? '' ) ) {
			$data['persistence_state'] = 'rolled_back';
		}

		return new \WP_Error( $failure->get_error_code(), $failure->get_error_message(), $data );
	}

	/**
	 * Commit an owned tag transaction or resolve its uncertain failure.
	 *
	 * @param string $code    Commit error code.
	 * @param string $message Commit error message.
	 * @return true|\WP_Error
	 */
	private static function commit_transaction( $code, $message ) {
		global $wpdb;

		if ( false !== $wpdb->query( 'COMMIT' ) ) {
			return true;
		}

		return self::rollback_transaction_failure(
			self::transaction_error( $code, $message, 'commit', 'unknown' ),
			true
		);
	}

	/**
	 * Build a typed tag transaction error.
	 *
	 * @param string $code              Error code.
	 * @param string $message           Error message.
	 * @param string $operation         Failed operation.
	 * @param string $persistence_state Known persistence state.
	 * @return \WP_Error
	 */
	private static function transaction_error( $code, $message, $operation, $persistence_state ) {
		global $wpdb;

		return new \WP_Error(
			$code,
			$message,
			array(
				'status'            => 500,
				'operation'         => $operation,
				'persistence_state' => $persistence_state,
				'database_error'    => (string) $wpdb->last_error,
			)
		);
	}
}
