<?php
/**
 * Transactional same-board subtask promotion for Fluent Boards.
 *
 * @package Fluent_Abilities
 */

defined( 'ABSPATH' ) || exit;

/** Match the vendor board-user and single-board write policies. */
function fluent_abilities_boards_can_promote_on_board( int $board_id, int $user_id ): bool {
	$policy = \FluentBoards\App\Services\PermissionManager::class;
	if ( $board_id < 1 || $user_id < 1
		|| ! is_callable( array( $policy, 'isAdmin' ) )
		|| ! is_callable( array( $policy, 'isFluentBoardsUser' ) )
		|| ! is_callable( array( $policy, 'userHasBoardPermission' ) ) ) {
		return false;
	}
	// Force fresh authority for this WordPress user and OAuth role context.
	$policy::isAdmin( $user_id, false );
	return $policy::isFluentBoardsUser( $user_id )
		&& $policy::userHasBoardPermission( $board_id, 'PUT', $user_id );
}

/** Parse a positive ID without truncating, accepting a numeric string for older callers. */
function fluent_abilities_boards_promotion_id( $value ): int {
	if ( is_int( $value ) || ( is_string( $value ) && preg_match( '/^[1-9][0-9]*$/D', $value ) ) ) {
		$id = filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		return false === $id ? 0 : $id;
	}
	return 0;
}

/**
 * Refuse to start a transaction over someone else's transaction. In autocommit
 * mode a standalone SAVEPOINT cannot persist. Releasing it then returns 1305.
 */
function fluent_abilities_boards_promotion_connection_idle( mysqli $db ): bool {
	$mode = $db->query( 'SELECT @@session.autocommit' );
	if ( ! $mode instanceof mysqli_result || '1' !== (string) ( $mode->fetch_row()[0] ?? '' ) ) {
		return false;
	}
	$name = 'mycelium_probe_' . bin2hex( random_bytes( 6 ) );
	if ( true !== $db->query( "SAVEPOINT {$name}" ) ) {
		return false;
	}
	try {
		$released = $db->query( "RELEASE SAVEPOINT {$name}" );
		return false === $released && 1305 === $db->errno;
	} catch ( mysqli_sql_exception $e ) {
		return 1305 === $e->getCode();
	}
}

/** Guard this move before WordPress 7.1 REST can coerce IDs or confirmation. */
function fluent_abilities_boards_validate_promotion_input( $valid, $input, string $ability_name ) {
	if ( true !== $valid || 'fluent-boards/move-subtask-to-board' !== $ability_name ) {
		return $valid;
	}
	$input = (array) $input;
	$board_id   = fluent_abilities_boards_promotion_id( $input['board_id'] ?? null );
	$subtask_id = fluent_abilities_boards_promotion_id( $input['subtask_id'] ?? null );
	$stage_id   = fluent_abilities_boards_promotion_id( $input['stage_id'] ?? null );
	if ( ! $board_id || ! $subtask_id || ! $stage_id ) {
		return fluent_abilities_error( 'ability_invalid_input', 'Board, subtask and stage IDs must be positive integers.' );
	}
	if ( true !== ( $input['confirm_move'] ?? null ) ) {
		return fluent_abilities_error( 'fluent_boards_move_unconfirmed', 'Pass confirm_move: true to promote the subtask and detach it from its group.' );
	}
	return $valid;
}
add_filter( 'wp_ability_validate_input', 'fluent_abilities_boards_validate_promotion_input', 10, 3 );

/** Run one locked promotion with verified writes on a single native connection. */
function fluent_abilities_boards_promote_subtask( array $input ) {
	global $wpdb;

	$valid = fluent_abilities_boards_validate_promotion_input( true, $input, 'fluent-boards/move-subtask-to-board' );
	if ( is_wp_error( $valid ) ) {
		return $valid;
	}
	$board_id   = (int) $input['board_id'];
	$subtask_id = (int) $input['subtask_id'];
	$stage_id   = (int) $input['stage_id'];
	$user_id    = (int) get_current_user_id();
	$started    = false;
	$committing = false;

	try {
		if ( ! fluent_abilities_boards_can_promote_on_board( $board_id, $user_id ) ) {
			return fluent_abilities_error( 'forbidden', 'The current user cannot modify the target board.' );
		}
		// Native queries never retry on a new connection. A routing drop-in
		// may not use this handle for the vendors or even point at the same DB.
		if ( ! $wpdb instanceof wpdb || wpdb::class !== get_class( $wpdb )
			|| ! $wpdb->dbh instanceof mysqli || ! method_exists( $wpdb->dbh, 'execute_query' )
			|| ! preg_match( '/^[A-Za-z0-9_]+$/D', $wpdb->prefix ) ) {
			return fluent_abilities_error( 'fluent_boards_move_unavailable', 'Subtask promotion requires a transaction-capable WordPress database connection.' );
		}
		$db = $wpdb->dbh;
		if ( ! fluent_abilities_boards_promotion_connection_idle( $db ) ) {
			return fluent_abilities_error( 'fluent_boards_move_unavailable', 'Subtask promotion cannot run while another database transaction is active.' );
		}

		$tables = array_map(
			static fn( string $name ): string => $wpdb->prefix . 'fbs_' . $name,
			array( 'boards', 'board_terms', 'tasks', 'task_metas' )
		);
		list( $boards, $terms, $tasks, $meta ) = $tables;
		$now = current_time( 'mysql' );
		$rows = static function ( string $sql, array $params ) use ( $db ): array {
			$result = $db->execute_query( $sql, $params );
			if ( ! $result instanceof mysqli_result ) {
				throw new RuntimeException( 'Read failed.' );
			}
			return $result->fetch_all( MYSQLI_ASSOC );
		};
		$write_one = static function ( string $sql, array $params ) use ( $db ): void {
			if ( true !== $db->execute_query( $sql, $params ) || 1 !== $db->affected_rows ) {
				throw new RuntimeException( 'Write did not affect exactly one row.' );
			}
		};

		// Read source identity before taking write locks. The source and
		// both permissions are rechecked on locked state before any write.
		$source = $rows( "SELECT child.parent_id, COALESCE(child.board_id, parent.board_id) AS board_id FROM `{$tasks}` AS child LEFT JOIN `{$tasks}` AS parent ON parent.id = child.parent_id WHERE child.id = ? AND child.type IN ('task', 'roadmap', 'subtask')", array( $subtask_id ) )[0] ?? null;
		if ( ! $source || ! (int) $source['parent_id']
			|| ! fluent_abilities_boards_can_promote_on_board( (int) $source['board_id'], $user_id ) ) {
			return fluent_abilities_error( 'not_found', 'The source subtask is unavailable.' );
		}
		if ( (int) $source['board_id'] !== $board_id ) {
			return fluent_abilities_error( 'fluent_boards_cross_board_unsupported', 'This ability supports promotion within the original board only.' );
		}
		if ( $wpdb->dbh !== $db || ! fluent_abilities_boards_promotion_connection_idle( $db )
			|| true !== $db->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' )
			|| true !== $db->begin_transaction() ) {
			return fluent_abilities_error( 'fluent_boards_move_unavailable', 'Subtask promotion could not start a dedicated database transaction.' );
		}
		$started = true;
		if ( true !== $db->query( 'SAVEPOINT mycelium_subtask_promotion' ) ) {
			throw new RuntimeException( 'Transaction savepoint failed.' );
		}

		$board = $rows( "SELECT type FROM `{$boards}` WHERE id = ? AND type IN ('to-do', 'roadmap') AND archived_at IS NULL FOR UPDATE", array( $board_id ) )[0] ?? null;
		$stage = $rows( "SELECT id FROM `{$terms}` WHERE id = ? AND board_id = ? AND type = 'stage' AND archived_at IS NULL FOR UPDATE", array( $stage_id, $board_id ) )[0] ?? null;
		$parent_id = (int) $source['parent_id'];
		$subtask = $rows( "SELECT id FROM `{$tasks}` WHERE id = ? AND (board_id = ? OR board_id IS NULL) AND parent_id = ? AND type IN ('task', 'roadmap', 'subtask') AND archived_at IS NULL FOR UPDATE", array( $subtask_id, $board_id, $parent_id ) )[0] ?? null;
		$parent = $rows( "SELECT settings FROM `{$tasks}` WHERE id = ? AND board_id = ? AND id <> ? AND type IN ('task', 'roadmap', 'subtask') AND archived_at IS NULL FOR UPDATE", array( $parent_id, $board_id, $subtask_id ) )[0] ?? null;
		if ( ! $board || ! $stage || ! $subtask || ! $parent ) {
			return fluent_abilities_error( 'not_found', 'The source subtask, parent, target board or stage is unavailable on the original board.' );
		}

		$children = $rows( "SELECT board_id, status FROM `{$tasks}` WHERE parent_id = ? AND id <> ? AND type IN ('task', 'roadmap', 'subtask') FOR UPDATE", array( $parent_id, $subtask_id ) );
		$groups   = $rows( "SELECT id, task_id, `key`, value FROM `{$meta}` WHERE (task_id = ? AND `key` = 'subtask_group_id') OR (task_id = ? AND `key` = 'subtask_group_child') FOR UPDATE", array( $subtask_id, $parent_id ) );

		// Table metadata locks cover all four tables from the reads above.
		$engines = $rows( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?, ?, ?)', $tables );
		if ( count( $engines ) !== count( $tables ) || array_filter( $engines, static fn( array $row ): bool => 'innodb' !== strtolower( $row['ENGINE'] ?? '' ) ) ) {
			return fluent_abilities_error( 'fluent_boards_move_unavailable', 'Subtask promotion requires transactional InnoDB tables.' );
		}

		$raw_settings = $parent['settings'];
		$has_settings = ! in_array( $raw_settings, array( null, '' ), true );
		$settings     = $has_settings ? @unserialize( $raw_settings, array( 'allowed_classes' => false ) ) : array();
		if ( ! is_array( $settings ) || ( $has_settings && serialize( $settings ) !== $raw_settings ) ) {
			return fluent_abilities_error( 'fluent_boards_move_unavailable', 'The parent task settings cannot be updated safely.' );
		}
		foreach ( $children as $child ) {
			if ( null !== $child['board_id'] && (int) $child['board_id'] !== $board_id ) {
				return fluent_abilities_error( 'fluent_boards_move_unavailable', 'The parent has tasks outside the original board.' );
			}
		}
		$settings['subtask_count'] = count( $children );
		$settings['subtask_completed_count'] = count( array_filter( $children, static fn( array $child ): bool => 'closed' === $child['status'] ) );

		$remove = array();
		foreach ( $groups as $group ) {
			if ( 'subtask_group_id' === $group['key'] ) {
				$remove[] = $group;
				continue;
			}
			$legacy = @unserialize( $group['value'] ?? '', array( 'allowed_classes' => false ) );
			if ( ! is_array( $legacy ) || ! fluent_abilities_boards_promotion_id( $legacy['subtask_id'] ?? null ) ) {
				return fluent_abilities_error( 'fluent_boards_move_unavailable', 'A historical subtask group mapping cannot be read safely.' );
			}
			if ( $subtask_id === fluent_abilities_boards_promotion_id( $legacy['subtask_id'] ) ) {
				$remove[] = $group;
			}
		}

		if ( ! fluent_abilities_boards_can_promote_on_board( $board_id, $user_id ) ) {
			return fluent_abilities_error( 'forbidden', 'The current user cannot modify the source and target board.' );
		}
		if ( $wpdb->dbh !== $db || true !== $db->query( 'RELEASE SAVEPOINT mycelium_subtask_promotion' ) ) {
			throw new RuntimeException( 'Transaction was interrupted.' );
		}

		foreach ( $remove as $group ) {
			$write_one( "DELETE FROM `{$meta}` WHERE id = ? AND task_id = ? AND `key` = ?", array( (int) $group['id'], (int) $group['task_id'], $group['key'] ) );
		}
		$type = 'roadmap' === $board['type'] ? 'roadmap' : 'task';
		$write_one( "UPDATE `{$tasks}` SET parent_id = NULL, board_id = ?, stage_id = ?, type = ?, updated_at = ? WHERE id = ? AND (board_id = ? OR board_id IS NULL) AND parent_id = ?", array( $board_id, $stage_id, $type, $now, $subtask_id, $board_id, $parent_id ) );
		$serialized = serialize( $settings );
		if ( $serialized !== $parent['settings'] ) {
			$write_one( "UPDATE `{$tasks}` SET settings = ?, updated_at = ? WHERE id = ? AND board_id = ?", array( $serialized, $now, $parent_id, $board_id ) );
		}
		// In non-strict SQL modes, an UPDATE can succeed while truncating
		// settings. Verify persisted state before reporting a committed move.
		$promoted = $rows( "SELECT id FROM `{$tasks}` WHERE id = ? AND board_id = ? AND stage_id = ? AND type = ? AND parent_id IS NULL FOR UPDATE", array( $subtask_id, $board_id, $stage_id, $type ) );
		$saved_settings = $rows( "SELECT settings FROM `{$tasks}` WHERE id = ? AND board_id = ? FOR UPDATE", array( $parent_id, $board_id ) )[0]['settings'] ?? null;
		$remaining_links = $rows( "SELECT id FROM `{$meta}` WHERE (task_id = ? AND `key` = 'subtask_group_id') OR (task_id = ? AND `key` = 'subtask_group_child') FOR UPDATE", array( $subtask_id, $parent_id ) );
		$expected_links = array_diff( array_column( $groups, 'id' ), array_column( $remove, 'id' ) );
		if ( 1 !== count( $promoted ) || $serialized !== $saved_settings
			|| count( $expected_links ) !== count( $remaining_links )
			|| array_diff( array_column( $remaining_links, 'id' ), $expected_links ) ) {
			throw new RuntimeException( 'Promotion postconditions were not met.' );
		}
		$committing = true;
		if ( true !== $db->query( 'COMMIT AND NO CHAIN NO RELEASE' ) ) {
			throw new RuntimeException( 'Commit acknowledgement unavailable.' );
		}
		$started = false;
		return array( 'success' => true, 'subtask_id' => $subtask_id, 'new_board_id' => $board_id, 'new_task_id' => $subtask_id );
	} catch ( Throwable $e ) {
		if ( $committing ) {
			return fluent_abilities_error( 'fluent_boards_move_commit_unknown', 'The promotion commit could not be confirmed. Verify the task before retrying.' );
		}
		return fluent_abilities_error( 'fluent_boards_move_failed', 'The subtask promotion failed.' );
	} finally {
		if ( $started ) {
			try {
				$rolled_back = true === $db->query( 'ROLLBACK AND NO CHAIN NO RELEASE' );
			} catch ( Throwable $e ) {
				$rolled_back = false;
			}
			if ( ! $rolled_back && ! $committing ) {
				return fluent_abilities_error( 'fluent_boards_move_rollback_unknown', 'Promotion rollback could not be confirmed. Verify the task before retrying.' );
			}
		}
	}
}
