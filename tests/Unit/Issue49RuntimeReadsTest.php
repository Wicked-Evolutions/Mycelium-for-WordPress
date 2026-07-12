<?php
/**
 * Unit Tests — Issue #49 runtime document reads.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;
use WickedEvolutions\Mycelium\Loop\GrantStore;
use WickedEvolutions\Mycelium\Loop\Jobs\AgentJob;
use WickedEvolutions\Mycelium\Loop\Jobs\JobRunner;
use WickedEvolutions\Mycelium\Loop\PreconditionStore;

final class Issue49RuntimeReadsTest extends TestCase {

	protected function setUp(): void {
		unset( $GLOBALS['wpdb'] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}

	public function test_public_document_listing_keeps_its_paginated_array_contract(): void {
		$GLOBALS['wpdb'] = $this->database( array( $this->document( 1, 'skill', 'one', array() ) ) );

		$result = Document::list_documents( array( 'doc_type' => 'skill' ) );

		$this->assertSame( array( 'items', 'total', 'page', 'per_page' ), array_keys( $result ) );
		$this->assertSame( 1, $result['total'] );
		$this->assertSame( 1, $result['page'] );
		$this->assertSame( 20, $result['per_page'] );
	}

	public function test_grants_filter_by_agent_preserve_deny_wins_and_cache_runtime_reads(): void {
		$rows = array();
		for ( $i = 0; $i < 150; $i++ ) {
			$rows[] = $this->document( $i + 1, GrantStore::DOC_TYPE, 'grant-agent-x-bulk-action-' . $i, array(
				'agent_slug' => 'agent-x',
				'ability'    => 'bulk/action-' . $i,
				'decision'   => GrantStore::ALLOW,
			) );
		}
		$rows[] = $this->document( 151, GrantStore::DOC_TYPE, 'grant-agent-x-content-all', array(
			'agent_slug' => 'agent-x',
			'ability'    => 'content/*',
			'decision'   => GrantStore::DENY,
		) );
		$rows[] = $this->document( 152, GrantStore::DOC_TYPE, 'grant-agent-x-content-update', array(
			'agent_slug' => 'agent-x',
			'ability'    => 'content/update',
			'decision'   => GrantStore::ALLOW,
		) );
		$rows[] = $this->document( 153, GrantStore::DOC_TYPE, 'grant-other-content-update', array(
			'agent_slug' => 'other',
			'ability'    => 'content/update',
			'decision'   => GrantStore::ALLOW,
		) );
		$db                = $this->database( $rows );
		$GLOBALS['wpdb']  = $db;
		$store             = new GrantStore();

		$this->assertSame( GrantStore::DENY, $store->decision_for( 'agent-x', 'content/update' ) );
		$this->assertSame( 1, $db->runtime_queries );
		$this->assertStringContainsString( "slug LIKE 'grant-agent-x-%'", $db->queries[0] );
		$this->assertSame( GrantStore::ALLOW, $store->decision_for( 'agent-x', 'bulk/action-149' ) );
		$this->assertSame( 1, $db->runtime_queries, 'Repeated dispatches reuse the request-local grant cache.' );
		$this->assertCount( 152, $store->grants_for_agent( 'agent-x' ) );
	}

	public function test_grant_identity_is_collision_resistant_and_cache_is_shared_across_instances(): void {
		$db              = $this->database( array() );
		$GLOBALS['wpdb'] = $db;
		$first           = new GrantStore();
		$second          = new GrantStore();
		$slug_for        = new ReflectionMethod( GrantStore::class, 'slug_for' );
		$identity        = new ReflectionMethod( GrantStore::class, 'document_matches_identity' );

		$this->assertNotSame( $slug_for->invoke( $first, 'a-b', 'c/d' ), $slug_for->invoke( $first, 'a', 'b-c/d' ) );
		$legacy_collision = (object) array( 'metadata' => array( 'agent_slug' => 'a-b', 'ability' => 'c/d' ) );
		$this->assertFalse( $identity->invoke( $first, $legacy_collision, 'a', 'b-c/d' ) );
		$this->assertTrue( $identity->invoke( $first, $legacy_collision, 'a-b', 'c/d' ) );
		$this->assertSame( array(), $first->grants_for_agent( 'agent-x' ) );
		$this->assertSame( array(), $second->grants_for_agent( 'agent-x' ) );
		$this->assertSame( 1, $db->runtime_queries, 'All store instances share one request-local cache.' );

		$invalidate = new ReflectionMethod( GrantStore::class, 'invalidate_agent_cache' );
		$invalidate->invoke( $second, 'agent-x' );
		$this->assertSame( array(), $first->grants_for_agent( 'agent-x' ) );
		$this->assertSame( 2, $db->runtime_queries, 'A mutation through any instance invalidates every instance.' );
	}

	public function test_preconditions_and_jobs_read_more_than_one_hundred_rows_once_per_request(): void {
		$rows = array();
		for ( $i = 0; $i < 150; $i++ ) {
			$rows[] = $this->document( $i + 1, PreconditionStore::DOC_TYPE, 'rule-' . $i, array(
				'target'       => 'bulk/delete-' . $i,
				'prerequisite' => 'bulk/get-' . $i,
				'scope'        => '',
			) );
			$rows[] = $this->document( $i + 1001, AgentJob::DOC_TYPE, 'job-' . $i, array(
				'agent_slug' => 'agent-x',
				'objective'  => 'Job ' . $i,
				'schedule'   => array( 'interval' => 'daily' ),
				'delivery'   => array( 'target' => 'knowledge', 'options' => array() ),
				'enabled'    => true,
			) );
		}
		$db               = $this->database( $rows );
		$GLOBALS['wpdb'] = $db;
		$preconditions    = new PreconditionStore();

		$this->assertCount( 150, $preconditions->all_rules() );
		$this->assertSame( 1, $db->runtime_queries );
		$this->assertNull( $preconditions->requirement_for( 'agent-x', 'bulk/read', array() ) );
		$this->assertSame( 1, $db->runtime_queries, 'Repeated dispatches reuse the request-local precondition cache.' );

		$this->assertCount( 150, AgentJob::all() );
		$this->assertSame( 2, $db->runtime_queries );
		$this->assertCount( 150, AgentJob::all() );
		$this->assertSame( 2, $db->runtime_queries, 'Repeated scheduling reads reuse the request-local job cache.' );
	}

	public function test_runtime_readers_fail_closed_when_the_document_query_is_unreadable(): void {
		$db               = $this->database( array() );
		$db->fail_reads   = true;
		$GLOBALS['wpdb'] = $db;

		$this->assertSame( 'mycelium_approval_store_unreadable', ( new GrantStore() )->decision_for( 'agent-x', 'content/update' )->get_error_code() );
		$this->assertSame( 'mycelium_precondition_store_unreadable', ( new PreconditionStore() )->requirement_for( 'agent-x', 'content/update', array() )->get_error_code() );
		$this->assertSame( 'mycelium_job_store_unreadable', AgentJob::all()->get_error_code() );
		$this->assertSame( 'mycelium_job_store_unreadable', ( new JobRunner() )->sync_schedule()->get_error_code() );
		$this->assertSame( 'mycelium_job_store_unreadable', ( new JobRunner() )->run_due_jobs()->get_error_code() );
	}

	public function test_malformed_active_policy_rows_fail_closed(): void {
		$malformed_grant = $this->document( 1, GrantStore::DOC_TYPE, 'grant-agent-x-bad', array() );
		$malformed_grant['metadata'] = '{not-json';
		$GLOBALS['wpdb'] = $this->database( array( $malformed_grant ) );
		$this->assertSame( 'mycelium_approval_store_unreadable', ( new GrantStore() )->decision_for( 'agent-x', 'content/update' )->get_error_code() );

		$malformed_rule = $this->document( 2, PreconditionStore::DOC_TYPE, 'rule-bad', array( 'target' => '', 'prerequisite' => '' ) );
		$GLOBALS['wpdb'] = $this->database( array( $malformed_rule ) );
		$this->assertSame( 'mycelium_precondition_store_unreadable', ( new PreconditionStore() )->requirement_for( 'agent-x', 'content/update', array() )->get_error_code() );

		$malformed_job = $this->document( 3, AgentJob::DOC_TYPE, 'job-bad', array() );
		$GLOBALS['wpdb'] = $this->database( array( $malformed_job ) );
		$this->assertSame( 'mycelium_job_store_unreadable', AgentJob::all()->get_error_code() );
	}

	public function test_job_cache_is_scoped_to_the_multisite_table_prefix(): void {
		$first = $this->document( 1, AgentJob::DOC_TYPE, 'job-one', array( 'agent_slug' => 'agent-x', 'objective' => 'Site one' ) );
		$db = $this->database( array( $first ) );
		$GLOBALS['wpdb'] = $db;
		$this->assertSame( 'Site one', AgentJob::all()[0]['objective'] );

		$second = $this->document( 2, AgentJob::DOC_TYPE, 'job-two', array( 'agent_slug' => 'agent-x', 'objective' => 'Site two' ) );
		$db->prefix = 'wp_2_';
		$db->set_rows( array( $second ) );
		$this->assertSame( 'Site two', AgentJob::all()[0]['objective'] );
		$this->assertSame( 2, $db->runtime_queries );
	}

	/**
	 * @param int    $id
	 * @param string $doc_type
	 * @param string $slug
	 * @param array  $metadata
	 * @return array
	 */
	private function document( $id, $doc_type, $slug, array $metadata ): array {
		return array(
			'id'         => $id,
			'doc_type'   => $doc_type,
			'slug'       => $slug,
			'title'      => $slug,
			'content'    => '',
			'excerpt'    => '',
			'status'     => 'active',
			'source'     => 'operator',
			'version'    => 1,
			'locked'     => 0,
			'metadata'   => wp_json_encode( $metadata ),
			'author_id'  => 0,
			'parent_id'  => null,
			'wp_post_id' => null,
			'created_at' => '2026-01-01 00:00:00',
			'updated_at' => '2026-01-01 00:00:00',
		);
	}

	/**
	 * @param array[] $rows
	 * @return object
	 */
	private function database( array $rows ): object {
		return new class( $rows ) {
			public $prefix = 'wp_';
			public $last_error = '';
			public $fail_reads = false;
			public $runtime_queries = 0;
			public $queries = array();
			private $rows;

			public function __construct( array $rows ) {
				$this->rows = $rows;
			}

			public function set_rows( array $rows ) {
				$this->rows = $rows;
			}

			public function prepare( $query, ...$args ) {
				if ( 1 === count( $args ) && is_array( $args[0] ) ) {
					$args = $args[0];
				}
				$i = 0;
				return preg_replace_callback( '/%[dsif]|%i/', static function ( $match ) use ( &$i, $args ) {
					$value = $args[ $i++ ] ?? '';
					return '%d' === $match[0] ? (string) (int) $value : "'" . str_replace( "'", "''", (string) $value ) . "'";
				}, $query );
			}

			public function esc_like( $text ) {
				return $text;
			}

			public function get_var( $query ) {
				return count( $this->matching_rows( $query ) );
			}

			public function get_results( $query ) {
				++$this->runtime_queries;
				$this->queries[] = $query;
				if ( $this->fail_reads ) {
					$this->last_error = 'server has gone away';
					return false;
				}
				$this->last_error = '';
				return array_map( static fn( $row ) => (object) $row, $this->matching_rows( $query ) );
			}

			private function matching_rows( $query ): array {
				$doc_type = null;
				$status   = null;
				$prefixes = array();
				if ( preg_match( "/doc_type = '([^']*)'/", $query, $match ) ) {
					$doc_type = $match[1];
				}
				if ( preg_match( "/status = '([^']*)'/", $query, $match ) ) {
					$status = $match[1];
				}
				if ( preg_match_all( "/slug LIKE '([^']*)%'/", $query, $matches ) ) {
					$prefixes = $matches[1];
				}
				return array_values( array_filter( $this->rows, static function ( $row ) use ( $doc_type, $status, $prefixes ) {
					$prefix_match = empty( $prefixes );
					foreach ( $prefixes as $prefix ) {
						if ( 0 === strpos( $row['slug'], $prefix ) ) {
							$prefix_match = true;
							break;
						}
					}
					return ( null === $doc_type || $row['doc_type'] === $doc_type )
						&& ( null === $status || $row['status'] === $status )
						&& $prefix_match;
				} ) );
			}
		};
	}
}
