<?php
/**
 * Knowledge document persistence and concurrency regressions.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;
use WickedEvolutions\AbilitiesForAI\Knowledge\Revision;

final class KnowledgeDocumentPersistenceTest extends TestCase {

	private $previous_wpdb;

	protected function setUp(): void {
		global $wpdb;
		$this->previous_wpdb = $wpdb ?? null;
		$wpdb                = new KnowledgeDocumentPersistenceWpdbDouble();
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->previous_wpdb;
	}

	public function test_create_commits_document_readback_and_initial_revision_together(): void {
		global $wpdb;

		$result = Document::create( array( 'doc_type' => 'knowledge', 'title' => 'Atomic history' ) );

		$this->assertNotInstanceOf( WP_Error::class, $result );
		$this->assertCount( 1, $wpdb->documents );
		$this->assertCount( 1, $wpdb->revisions );
		$this->assertSame( array( 'START TRANSACTION', 'COMMIT' ), $wpdb->query_calls );
	}

	public function test_create_fails_closed_when_transaction_cannot_begin(): void {
		global $wpdb;
		$wpdb->fail_begin = true;

		$result = Document::create( array( 'doc_type' => 'knowledge', 'title' => 'No transaction' ) );

		$this->assertSame( 'document_transaction_failed', $result->get_error_code() );
		$this->assertSame( 'begin', $result->get_error_data()['operation'] );
		$this->assertSame( 'not_started', $result->get_error_data()['persistence_state'] );
		$this->assertSame( array(), $wpdb->documents );
		$this->assertSame( array( 'START TRANSACTION' ), $wpdb->query_calls );
	}

	public function test_create_rolls_back_when_document_insert_fails(): void {
		global $wpdb;
		$wpdb->fail_document_insert = true;

		$result = Document::create( array( 'doc_type' => 'knowledge', 'title' => 'Broken insert' ) );

		$this->assertSame( 'db_insert_error', $result->get_error_code() );
		$this->assertSame( 'rolled_back', $result->get_error_data()['persistence_state'] );
		$this->assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), $wpdb->query_calls );
		$this->assertSame( array(), $wpdb->documents );
	}

	public function test_create_rolls_back_when_inserted_document_cannot_be_read(): void {
		global $wpdb;
		$wpdb->fail_document_readback = true;

		$result = Document::create( array( 'doc_type' => 'knowledge', 'title' => 'Unreadable' ) );

		$this->assertSame( 'db_read_error', $result->get_error_code() );
		$this->assertSame( 'read', $result->get_error_data()['operation'] );
		$this->assertSame( 'rolled_back', $result->get_error_data()['persistence_state'] );
		$this->assertSame( array(), $wpdb->documents );
		$this->assertSame( array(), $wpdb->revisions );
	}

	public function test_create_rolls_back_when_initial_revision_insert_fails(): void {
		global $wpdb;
		$wpdb->fail_revision_insert = true;

		$result = Document::create( array( 'doc_type' => 'knowledge', 'title' => 'Broken history' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'revision_create_error', $result->get_error_code() );
		$this->assertSame( 'rolled_back', $result->get_error_data()['persistence_state'] );
		$this->assertSame( array(), $wpdb->documents );
		$this->assertSame( array(), $wpdb->revisions );
	}

	public function test_create_rolls_back_and_reports_commit_failure(): void {
		global $wpdb;
		$wpdb->fail_commit = true;

		$result = Document::create( array( 'doc_type' => 'knowledge', 'title' => 'Uncommitted' ) );

		$this->assertSame( 'document_transaction_commit_failed', $result->get_error_code() );
		$this->assertSame( 'commit', $result->get_error_data()['operation'] );
		$this->assertSame( 'unknown', $result->get_error_data()['persistence_state'] );
		$this->assertSame( 'succeeded', $result->get_error_data()['rollback_state'] );
		$this->assertSame( array(), $wpdb->documents );
		$this->assertSame( array(), $wpdb->revisions );
	}

	public function test_create_reports_uncertain_persistence_when_rollback_fails(): void {
		global $wpdb;
		$wpdb->fail_revision_insert = true;
		$wpdb->fail_rollback        = true;

		$result = Document::create( array( 'doc_type' => 'knowledge', 'title' => 'Uncertain orphan' ) );

		$this->assertSame( 'document_transaction_rollback_failed', $result->get_error_code() );
		$this->assertSame( 'rollback', $result->get_error_data()['operation'] );
		$this->assertSame( 'unknown', $result->get_error_data()['persistence_state'] );
		$this->assertSame( 'revision_create_error', $result->get_error_data()['cause']['code'] );
		$this->assertCount( 1, $wpdb->documents );
	}

	public function test_update_uses_version_compare_and_swap_and_preserves_concurrent_write(): void {
		global $wpdb;
		$doc = $this->create_document();
		$wpdb->before_document_update = static function ( $db, $id ) {
			$db->documents[ $id ]['title']   = 'Concurrent winner';
			$db->documents[ $id ]['version'] = 2;
		};

		$result = Document::update( (int) $doc->id, array( 'title' => 'Stale writer' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'edit_conflict', $result->get_error_code() );
		$this->assertSame( 'Concurrent winner', $wpdb->documents[ $doc->id ]['title'] );
		$this->assertSame( 2, $wpdb->documents[ $doc->id ]['version'] );
		$this->assertSame( 1, $result->get_error_data()['expected_version'] );
		$this->assertSame( 2, $result->get_error_data()['current_version'] );
	}

	public function test_update_rejects_a_version_loaded_before_an_already_committed_write(): void {
		global $wpdb;
		$doc = $this->create_document();
		$first = Document::update( (int) $doc->id, array( 'title' => 'Version two' ), false, 1 );
		$this->assertNotInstanceOf( WP_Error::class, $first );

		$stale = Document::update( (int) $doc->id, array( 'title' => 'Stale overwrite' ), false, 1 );

		$this->assertSame( 'edit_conflict', $stale->get_error_code() );
		$this->assertSame( 409, $stale->get_error_data()['status'] );
		$this->assertSame( 1, $stale->get_error_data()['expected_version'] );
		$this->assertSame( 2, $stale->get_error_data()['current_version'] );
		$this->assertSame( 'Version two', $wpdb->documents[ $doc->id ]['title'] );
	}

	public function test_update_database_failure_never_reports_success(): void {
		global $wpdb;
		$doc                        = $this->create_document();
		$wpdb->fail_document_update = true;

		$result = Document::update( (int) $doc->id, array( 'title' => 'Not persisted' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'db_update_error', $result->get_error_code() );
		$this->assertSame( 'Original', $wpdb->documents[ $doc->id ]['title'] );
		$this->assertSame( 1, $wpdb->documents[ $doc->id ]['version'] );
	}

	public function test_revision_failure_blocks_a_later_update_before_document_write(): void {
		global $wpdb;
		$doc = $this->create_document();
		$updated = Document::update( (int) $doc->id, array( 'title' => 'Version two' ) );
		$this->assertNotInstanceOf( WP_Error::class, $updated );
		$wpdb->fail_revision_insert = true;

		$result = Document::update( (int) $doc->id, array( 'title' => 'Version three' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'revision_create_error', $result->get_error_code() );
		$this->assertSame( 'Version two', $wpdb->documents[ $doc->id ]['title'] );
		$this->assertSame( 2, $wpdb->documents[ $doc->id ]['version'] );
	}

	public function test_archive_database_failure_never_reports_success(): void {
		global $wpdb;
		$doc                        = $this->create_document();
		$wpdb->fail_document_update = true;

		$result = Document::archive( (int) $doc->id );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'db_archive_error', $result->get_error_code() );
		$this->assertSame( 'active', $wpdb->documents[ $doc->id ]['status'] );
		$this->assertSame( 1, $wpdb->documents[ $doc->id ]['version'] );
	}

	public function test_archive_rejects_a_stale_loaded_version(): void {
		global $wpdb;
		$doc = $this->create_document();
		$updated = Document::update( (int) $doc->id, array( 'title' => 'Version two' ), false, 1 );
		$this->assertNotInstanceOf( WP_Error::class, $updated );

		$result = Document::archive( (int) $doc->id, 1 );

		$this->assertSame( 'edit_conflict', $result->get_error_code() );
		$this->assertSame( 'active', $wpdb->documents[ $doc->id ]['status'] );
		$this->assertSame( 2, $wpdb->documents[ $doc->id ]['version'] );
	}

	public function test_restore_rejects_a_stale_loaded_version(): void {
		global $wpdb;
		$doc = $this->create_document();
		$updated = Document::update( (int) $doc->id, array( 'title' => 'Version two' ), false, 1 );
		$this->assertNotInstanceOf( WP_Error::class, $updated );

		$result = Revision::restore( (int) $doc->id, 1, 1 );

		$this->assertSame( 'edit_conflict', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( 'Version two', $wpdb->documents[ $doc->id ]['title'] );
		$this->assertSame( 2, $wpdb->documents[ $doc->id ]['version'] );
	}

	public function test_revision_creation_is_idempotent_for_an_existing_version(): void {
		global $wpdb;
		$doc      = $this->create_document();
		$first_id = $wpdb->revisions[0]['id'];

		$this->assertSame( $first_id, Revision::create_from_document( $doc, 'Repeated' ) );
		$this->assertCount( 1, $wpdb->revisions );
	}

	public function test_duplicate_insert_race_returns_the_winning_revision(): void {
		global $wpdb;
		$doc = (object) array(
			'id'       => 9,
			'version'  => 4,
			'title'    => 'Concurrent snapshot',
			'content'  => 'Body',
			'excerpt'  => '',
			'status'   => 'active',
			'metadata' => array(),
		);
		$wpdb->inject_revision_after_miss = true;

		$result = Revision::create_from_document( $doc, 'Racing snapshot' );

		$this->assertSame( 700, $result );
		$this->assertCount( 1, $wpdb->revisions );
	}

	private function create_document(): object {
		$result = Document::create( array( 'doc_type' => 'knowledge', 'title' => 'Original' ) );
		$this->assertNotInstanceOf( WP_Error::class, $result );
		return $result;
	}
}

final class KnowledgeDocumentPersistenceWpdbDouble {
	public $prefix = 'wp_';
	public $insert_id = 0;
	public $last_error = '';
	public $documents = array();
	public $revisions = array();
	public $fail_begin = false;
	public $fail_commit = false;
	public $fail_rollback = false;
	public $fail_document_insert = false;
	public $fail_document_readback = false;
	public $fail_revision_insert = false;
	public $fail_document_update = false;
	public $inject_revision_after_miss = false;
	public $before_document_update;
	public $query_calls = array();
	private $next_document_id = 1;
	private $next_revision_id = 100;
	private $transaction_snapshot;

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$index = 0;
		return preg_replace_callback(
			'/%[dsif]|%i/',
			static function ( $match ) use ( &$index, $args ) {
				$value = $args[ $index ] ?? '';
				++$index;
				if ( '%d' === $match[0] ) {
					return (string) (int) $value;
				}
				if ( '%i' === $match[0] ) {
					return (string) $value;
				}
				return "'" . str_replace( "'", "''", (string) $value ) . "'";
			},
			$query
		);
	}

	public function insert( $table, $data ) {
		if ( false !== strpos( $table, 'kl_revisions' ) ) {
			if ( $this->fail_revision_insert ) {
				$this->last_error = 'revision insert failed';
				return false;
			}
			foreach ( $this->revisions as $revision ) {
				if ( (int) $revision['document_id'] === (int) $data['document_id']
					&& (int) $revision['version'] === (int) $data['version'] ) {
					$this->last_error = 'Duplicate entry';
					return false;
				}
			}
			$id                 = $this->next_revision_id++;
			$data['id']         = $id;
			$this->revisions[]  = $data;
			$this->insert_id    = $id;
			return 1;
		}
		if ( $this->fail_document_insert ) {
			$this->last_error = 'document insert failed';
			return false;
		}

		$id                    = $this->next_document_id++;
		$data['id']            = $id;
		$this->documents[ $id ] = $data;
		$this->insert_id       = $id;
		return 1;
	}

	public function update( $table, $data, $where ) {
		$id = (int) ( $where['id'] ?? 0 );
		if ( is_callable( $this->before_document_update ) ) {
			$callback                     = $this->before_document_update;
			$this->before_document_update = null;
			$callback( $this, $id );
		}
		if ( $this->fail_document_update ) {
			$this->last_error = 'document update failed';
			return false;
		}
		if ( ! isset( $this->documents[ $id ] ) ) {
			return 0;
		}
		foreach ( $where as $key => $value ) {
			if ( (string) ( $this->documents[ $id ][ $key ] ?? null ) !== (string) $value ) {
				return 0;
			}
		}
		$this->documents[ $id ] = array_merge( $this->documents[ $id ], $data );
		return 1;
	}

	public function get_row( $query ) {
		if ( false !== strpos( $query, 'kl_revisions' )
			&& preg_match( '/document_id = (\d+) AND version = (\d+)/', $query, $matches ) ) {
			foreach ( $this->revisions as $revision ) {
				if ( (int) $revision['document_id'] === (int) $matches[1]
					&& (int) $revision['version'] === (int) $matches[2] ) {
					return (object) $revision;
				}
			}
			if ( $this->inject_revision_after_miss ) {
				$this->inject_revision_after_miss = false;
				$this->revisions[] = array(
					'id'          => 700,
					'document_id' => (int) $matches[1],
					'version'     => (int) $matches[2],
				);
			}
			return null;
		}
		if ( false !== strpos( $query, 'kl_documents' ) && preg_match( '/WHERE id = (\d+)/', $query, $matches ) ) {
			if ( $this->fail_document_readback ) {
				$this->last_error = 'document read failed';
				return null;
			}
			$row = $this->documents[ (int) $matches[1] ] ?? null;
			return $row ? (object) $row : null;
		}
		if ( preg_match( "/doc_type = '([^']*)' AND slug = '([^']*)'/", $query, $matches ) ) {
			foreach ( $this->documents as $row ) {
				if ( $row['doc_type'] === $matches[1] && $row['slug'] === $matches[2] ) {
					return (object) $row;
				}
			}
		}
		return null;
	}

	public function get_var( $query ) {
		return false !== strpos( $query, 'kl_revisions' ) ? count( $this->revisions ) : 0;
	}

	public function query( $query ) {
		$this->query_calls[] = $query;
		if ( 'START TRANSACTION' === $query ) {
			if ( $this->fail_begin ) {
				$this->last_error = 'transaction begin failed';
				return false;
			}
			$this->transaction_snapshot = array( $this->documents, $this->revisions );
			return 1;
		}
		if ( 'COMMIT' === $query ) {
			if ( $this->fail_commit ) {
				$this->last_error = 'transaction commit failed';
				return false;
			}
			$this->transaction_snapshot = null;
			return 1;
		}
		if ( 'ROLLBACK' === $query ) {
			if ( $this->fail_rollback ) {
				$this->last_error = 'transaction rollback failed';
				return false;
			}
			if ( is_array( $this->transaction_snapshot ) ) {
				list( $this->documents, $this->revisions ) = $this->transaction_snapshot;
			}
			$this->transaction_snapshot = null;
			return 1;
		}
		return 0;
	}
}
