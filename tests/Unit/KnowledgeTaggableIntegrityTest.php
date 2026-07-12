<?php
/**
 * Knowledge tag synchronization integrity regressions.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\AbilitiesForAI\Knowledge\Taggable;

final class KnowledgeTaggableIntegrityTest extends TestCase {

	private $previous_wpdb;

	protected function setUp(): void {
		global $wpdb;
		$this->previous_wpdb = $wpdb ?? null;
		$wpdb = new KnowledgeTaggableIntegrityWpdbDouble();
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->previous_wpdb;
	}

	public function test_failed_insert_rolls_back_to_the_complete_previous_assignment_set(): void {
		global $wpdb;
		$wpdb->assignments = array( 2, 3 );
		$wpdb->fail_tag_id = 5;

		$result = Taggable::sync( array( 4, 5 ), 17, 'document' );

		$this->assertSame( 'tag_assignment_failed', $result->get_error_code() );
		$this->assertSame( array( 2, 3 ), $wpdb->assignments );
		$this->assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), $wpdb->transaction_events );
	}

	public function test_successful_sync_commits_the_exact_unique_requested_set(): void {
		global $wpdb;
		$wpdb->assignments = array( 2, 3 );

		$result = Taggable::sync( array( 4, 4, 5 ), 17, 'document' );

		$this->assertSame( array( 4, 5 ), $result );
		$this->assertSame( array( 4, 5 ), $wpdb->assignments );
		$this->assertSame( array( 'START TRANSACTION', 'COMMIT' ), $wpdb->transaction_events );
	}

	public function test_standalone_assignment_rolls_back_partial_results(): void {
		global $wpdb;
		$wpdb->assignments = array( 2 );
		$wpdb->fail_tag_id = 5;

		$result = Taggable::assign( array( 4, 5 ), 17, 'document' );

		$this->assertSame( 'tag_assignment_failed', $result->get_error_code() );
		$this->assertSame( array( 2 ), $wpdb->assignments );
		$this->assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), $wpdb->transaction_events );
	}

	public function test_assignment_rejects_a_nonexistent_tag_before_starting_a_transaction(): void {
		global $wpdb;
		$wpdb->assignments = array( 2 );

		$result = Taggable::assign( array( 4, 999 ), 17, 'document' );

		$this->assertSame( 'invalid_tag_id', $result->get_error_code() );
		$this->assertSame( array( 2 ), $wpdb->assignments );
		$this->assertSame( array(), $wpdb->transaction_events );
	}

	/**
	 * @dataProvider target_type_provider
	 */
	public function test_assignment_accepts_an_existing_target_for_each_supported_type( string $type, string $table ): void {
		global $wpdb;
		$wpdb->existing_targets[ $table ] = array( 17 );

		$result = Taggable::assign( array( 4 ), 17, $type );

		$this->assertSame( array( 4 ), $result );
		$this->assertSame( array( 'START TRANSACTION', 'COMMIT' ), $wpdb->transaction_events );
	}

	public static function target_type_provider(): array {
		return array(
			'document'    => array( 'document', 'wp_kl_documents' ),
			'session'     => array( 'session', 'wp_kl_sessions' ),
			'observation' => array( 'observation', 'wp_kl_observations' ),
		);
	}

	/**
	 * @dataProvider target_type_provider
	 */
	public function test_assignment_rejects_a_missing_target_before_transaction( string $type, string $table ): void {
		global $wpdb;
		$wpdb->existing_targets[ $table ] = array();

		$result = Taggable::assign( array( 4 ), 999999, $type );

		$this->assertSame( 'invalid_taggable_target', $result->get_error_code() );
		$this->assertSame( array(), $wpdb->transaction_events );
		$this->assertSame( array(), $wpdb->assignments );
	}

	/**
	 * @dataProvider target_type_provider
	 */
	public function test_assignment_fails_closed_when_target_lookup_fails( string $type, string $table ): void {
		global $wpdb;
		$wpdb->fail_target_read = true;

		$result = Taggable::assign( array( 4 ), 17, $type );

		$this->assertSame( 'tag_target_read_failed', $result->get_error_code() );
		$this->assertSame( array(), $wpdb->transaction_events );
		$this->assertSame( array(), $wpdb->assignments );
	}

	public function test_sync_rejects_a_missing_target_before_delete_or_transaction(): void {
		global $wpdb;
		$wpdb->assignments = array( 2, 3 );
		$wpdb->existing_targets['wp_kl_documents'] = array();

		$result = Taggable::sync( array( 4 ), 17, 'document' );

		$this->assertSame( 'invalid_taggable_target', $result->get_error_code() );
		$this->assertSame( array( 2, 3 ), $wpdb->assignments );
		$this->assertSame( array(), $wpdb->transaction_events );
	}

	public function test_unassignment_failure_rolls_back_prior_removals(): void {
		global $wpdb;
		$wpdb->assignments       = array( 2, 3, 4 );
		$wpdb->fail_delete_tag_id = 3;

		$result = Taggable::unassign( array( 2, 3 ), 17, 'document' );

		$this->assertSame( 'tag_unassignment_failed', $result->get_error_code() );
		$this->assertSame( array( 2, 3, 4 ), $wpdb->assignments );
		$this->assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), $wpdb->transaction_events );
	}

	public function test_begin_failure_is_typed_without_attempting_rollback(): void {
		global $wpdb;
		$wpdb->fail_begin = true;

		$result = Taggable::assign( array( 4 ), 17, 'document' );

		$this->assertSame( 'tag_assignment_transaction_failed', $result->get_error_code() );
		$this->assertSame( 'begin', $result->get_error_data()['operation'] );
		$this->assertSame( 'not_started', $result->get_error_data()['persistence_state'] );
		$this->assertSame( array( 'START TRANSACTION' ), $wpdb->transaction_events );
	}

	public function test_commit_failure_reports_unknown_state_after_confirmed_rollback(): void {
		global $wpdb;
		$wpdb->assignments = array( 2, 3 );
		$wpdb->fail_commit = true;

		$result = Taggable::sync( array( 4 ), 17, 'document' );

		$this->assertSame( 'tag_sync_commit_failed', $result->get_error_code() );
		$this->assertSame( 'unknown', $result->get_error_data()['persistence_state'] );
		$this->assertSame( 'succeeded', $result->get_error_data()['rollback_state'] );
		$this->assertSame( array( 2, 3 ), $wpdb->assignments );
		$this->assertSame( array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ), $wpdb->transaction_events );
	}

	public function test_rollback_failure_promotes_original_failure_as_cause(): void {
		global $wpdb;
		$wpdb->fail_tag_id  = 5;
		$wpdb->fail_rollback = true;

		$result = Taggable::assign( array( 4, 5 ), 17, 'document' );

		$this->assertSame( 'tag_transaction_rollback_failed', $result->get_error_code() );
		$this->assertSame( 'unknown', $result->get_error_data()['persistence_state'] );
		$this->assertSame( 'tag_assignment_failed', $result->get_error_data()['cause']['code'] );
	}

	public function test_unassign_does_not_manage_an_outer_transaction_when_disabled(): void {
		global $wpdb;
		$wpdb->assignments        = array( 2, 3 );
		$wpdb->fail_delete_tag_id = 3;

		$result = Taggable::unassign( array( 2, 3 ), 17, 'document', false );

		$this->assertSame( 'tag_unassignment_failed', $result->get_error_code() );
		$this->assertSame( array(), $wpdb->transaction_events );
	}
}

final class KnowledgeTaggableIntegrityWpdbDouble {
	public $prefix = 'wp_';
	public $last_error = '';
	public $assignments = array();
	public $fail_tag_id;
	public $fail_delete_tag_id;
	public $fail_target_read = false;
	public $fail_begin = false;
	public $fail_commit = false;
	public $fail_rollback = false;
	public $existing_targets = array(
		'wp_kl_documents'    => array( 17 ),
		'wp_kl_sessions'     => array( 17 ),
		'wp_kl_observations' => array( 17 ),
	);
	public $transaction_events = array();
	private $snapshot = array();

	public function prepare( $query, ...$args ) {
		foreach ( $args as $arg ) {
			if ( ! preg_match( '/%[ids]/', $query, $match, PREG_OFFSET_CAPTURE ) ) {
				break;
			}
			$replacement = '%d' === $match[0][0]
				? (string) (int) $arg
				: ( '%i' === $match[0][0] ? (string) $arg : "'" . addslashes( (string) $arg ) . "'" );
			$query = substr_replace( $query, $replacement, $match[0][1], 2 );
		}
		return $query;
	}

	public function get_row( $query ) {
		if ( false !== strpos( $query, 'kl_tags' ) && preg_match( '/WHERE id = (\d+)/', $query, $matches ) ) {
			return in_array( (int) $matches[1], array( 2, 3, 4, 5 ), true )
				? (object) array( 'id' => (int) $matches[1] )
				: null;
		}
		return null;
	}

	public function get_var( $query ) {
		if ( $this->fail_target_read ) {
			$this->last_error = 'injected target lookup failure';
			return null;
		}
		if ( preg_match( '/SELECT id FROM ([^ ]+) WHERE id = (\d+)/', $query, $matches ) ) {
			$id = (int) $matches[2];
			return in_array( $id, $this->existing_targets[ $matches[1] ] ?? array(), true ) ? (string) $id : null;
		}
		return null;
	}

	public function delete( $table, $where, $format = null ) {
		if ( isset( $where['tag_id'] ) ) {
			$tag_id = (int) $where['tag_id'];
			if ( $tag_id === $this->fail_delete_tag_id ) {
				$this->last_error = 'injected tag delete failure';
				return false;
			}
			$before = count( $this->assignments );
			$this->assignments = array_values( array_diff( $this->assignments, array( $tag_id ) ) );
			return $before - count( $this->assignments );
		}
		$this->assignments = array();
		return 1;
	}

	public function query( $query ) {
		if ( 'START TRANSACTION' === $query ) {
			$this->snapshot = $this->assignments;
			$this->transaction_events[] = $query;
			return $this->fail_begin ? false : 1;
		}
		if ( 'ROLLBACK' === $query ) {
			$this->transaction_events[] = $query;
			if ( $this->fail_rollback ) {
				$this->last_error = 'injected rollback failure';
				return false;
			}
			$this->assignments = $this->snapshot;
			return 1;
		}
		if ( 'COMMIT' === $query ) {
			$this->transaction_events[] = $query;
			if ( $this->fail_commit ) {
				$this->last_error = 'injected commit failure';
				return false;
			}
			return 1;
		}
		if ( preg_match( '/INSERT IGNORE.+VALUES \((\d+),/', $query, $matches ) ) {
			$tag_id = (int) $matches[1];
			if ( $tag_id === $this->fail_tag_id ) {
				$this->last_error = 'injected tag insert failure';
				return false;
			}
			$this->assignments[] = $tag_id;
			return 1;
		}
		return 1;
	}
}
