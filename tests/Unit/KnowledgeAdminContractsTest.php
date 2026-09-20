<?php
/**
 * Knowledge admin REST/model contract regressions.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;
use WickedEvolutions\AbilitiesForAI\Knowledge\REST\SessionsController;
use WickedEvolutions\AbilitiesForAI\Knowledge\Revision;
use WickedEvolutions\AbilitiesForAI\Knowledge\Session;

if ( ! class_exists( 'WP_REST_Controller' ) ) {
	class WP_REST_Controller {}
}

final class KnowledgeAdminContractsTest extends TestCase {

	private $previous_wpdb;

	protected function setUp(): void {
		global $wpdb;
		$this->previous_wpdb = $wpdb ?? null;
		$wpdb = new KnowledgeAdminWpdbDouble();
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->previous_wpdb;
	}

	public function test_document_list_honors_only_allowlisted_sort_fields_and_directions(): void {
		global $wpdb;

		Document::list_documents( array(
			'status'   => 'all',
			'order_by' => 'title',
			'order'    => 'asc',
		) );
		$this->assertStringContainsString( 'ORDER BY title ASC', $wpdb->last_results_query );

		Document::list_documents( array(
			'status'   => 'all',
			'order_by' => 'title; DROP TABLE wp_kl_documents',
			'order'    => 'sideways',
		) );
		$this->assertStringContainsString( 'ORDER BY updated_at DESC', $wpdb->last_results_query );
	}

	public function test_knowledge_lists_apply_large_page_sizes_to_both_limit_and_offset(): void {
		global $wpdb;
		$loaders = array(
			static fn( $args ) => Document::list_documents( $args ),
			static fn( $args ) => Session::list_sessions( $args ),
			static fn( $args ) => \WickedEvolutions\AbilitiesForAI\Knowledge\Observation::list_observations( $args ),
			static fn( $args ) => \WickedEvolutions\AbilitiesForAI\Knowledge\Tag::all( $args ),
			static fn( $args ) => Revision::list_for_document( 1, $args['per_page'], $args['page'] ),
			static fn( $args ) => ( new \WickedEvolutions\AbilitiesForAI\Knowledge\Search\Fulltext_Search_Provider() )->search( 'welcome', $args ),
		);
		foreach ( $loaders as $load ) {
			foreach ( array( 150, 300, 999 ) as $requested ) {
				$size = min( 300, $requested );
				$result = $load( array( 'per_page' => $requested, 'page' => 2, 'query' => 'welcome' ) );
				$this->assertSame( $size, $result['per_page'] );
				$this->assertStringContainsString( "LIMIT {$size} OFFSET {$size}", $wpdb->last_results_query );
			}
		}
	}

	public function test_collection_schemas_accept_all_admin_page_sizes_without_changing_defaults(): void {
		foreach ( array( 'Documents', 'Sessions', 'Observations', 'Activity', 'Boundary', 'Tags' ) as $name ) {
			$class = '\\WickedEvolutions\\AbilitiesForAI\\Knowledge\\REST\\' . $name . 'Controller';
			$controller = new $class();
			$params = $controller->get_collection_params();
			$this->assertGreaterThanOrEqual( 300, $params['per_page']['maximum'], $name );
			$this->assertSame( 'Tags' === $name ? 100 : 20, $params['per_page']['default'], $name );
		}
		$params = ( new \WickedEvolutions\AbilitiesForAI\Knowledge\REST\BoundaryController() )->get_timeline_params();
		$this->assertSame( 300, $params['per_page']['maximum'] );
	}

	public function test_revision_restore_round_trips_excerpt_status_and_replaces_metadata(): void {
		global $wpdb;

		$version_one = (object) array(
			'id'        => 1,
			'version'   => 1,
			'title'     => 'Original title',
			'content'   => 'Original content',
			'excerpt'   => 'Original excerpt',
			'status'    => 'active',
			'metadata'  => array( 'owner' => 'original' ),
		);
		$this->assertSame( 1, Revision::create_from_document( $version_one, 'Initial version' ) );

		$wpdb->documents[1] = array(
			'id'         => 1,
			'slug'       => 'original-title',
			'doc_type'   => 'knowledge',
			'title'      => 'New title',
			'content'    => 'New content',
			'excerpt'    => 'New excerpt',
			'status'     => 'draft',
			'source'     => 'human',
			'version'    => 2,
			'locked'     => 0,
			'metadata'   => wp_json_encode( array( 'owner' => 'new', 'new_only' => true ) ),
			'author_id'  => 1,
			'parent_id'  => null,
			'wp_post_id' => null,
			'created_at' => '2026-07-01 10:00:00',
			'updated_at' => '2026-07-02 10:00:00',
		);

		$restored = Revision::restore( 1, 1, 2 );

		$this->assertNotInstanceOf( WP_Error::class, $restored );
		$this->assertSame( 'Original title', $restored->title );
		$this->assertSame( 'Original content', $restored->content );
		$this->assertSame( 'Original excerpt', $restored->excerpt );
		$this->assertSame( 'active', $restored->status );
		$this->assertSame( array( 'owner' => 'original' ), $restored->metadata );
		$this->assertSame( 3, $restored->version );

		$version_two = Revision::get_version( 1, 2 );
		$this->assertSame( 'New excerpt', $version_two->excerpt );
		$this->assertSame( 'draft', $version_two->status );
		$this->assertSame( array( 'owner' => 'new', 'new_only' => true ), $version_two->metadata );
	}

	public function test_session_list_decodes_detail_fields_and_filters_by_document_id(): void {
		global $wpdb;
		$wpdb->session_rows = array(
			(object) array(
				'id'                 => '7',
				'session_id'         => 'session-7',
				'agent_type'         => 'reviewer',
				'model'              => 'test-model',
				'started_at'         => '2026-07-10 10:00:00',
				'ended_at'           => '2026-07-10 10:42:00',
				'summary'            => 'Done',
				'protocols_run'      => '["review"]',
				'documents_modified' => '[42]',
				'findings'           => '["one"]',
				'whats_next'         => 'Ship',
				'user_id'            => '3',
				'created_at'         => '2026-07-10 10:00:00',
			),
		);

		$result = Session::list_sessions( array( 'document_id' => 42 ) );

		$this->assertStringContainsString( "JSON_CONTAINS(documents_modified, '42')", $wpdb->last_results_query );
		$this->assertSame( 42, $result['items'][0]->duration_minutes );
		$this->assertSame( array( 'review' ), $result['items'][0]->protocols_run );
		$this->assertSame( array( 42 ), $result['items'][0]->documents_modified );
		$this->assertSame( array( 'one' ), $result['items'][0]->findings );
	}

	public function test_session_update_with_null_json_body_returns_no_fields_error(): void {
		global $wpdb;
		$wpdb->session_rows = array(
			(object) array( 'id' => 7, 'session_id' => 'session-7', 'user_id' => 1 ),
		);
		$request = new class() {
			public function get_param( $name ) {
				return 'id' === $name ? 7 : null;
			}
			public function get_json_params() {
				return null;
			}
		};

		$result = ( new SessionsController() )->update_item( $request );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'no_fields', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}
}

final class KnowledgeAdminWpdbDouble {
	public $prefix = 'wp_';
	public $insert_id = 0;
	public $last_error = '';
	public $last_results_query = '';
	public $documents = array();
	public $revisions = array();
	public $session_rows = array();
	private $next_revision_id = 1;

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$index = 0;
		return preg_replace_callback(
			'/%[dsif]|%i/',
			static function ( $match ) use ( &$index, $args ) {
				$value = $args[ $index ] ?? '';
				$index++;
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

	public function esc_like( $text ) {
		return $text;
	}

	public function insert( $table, $data ) {
		if ( false === strpos( $table, 'kl_revisions' ) ) {
			return false;
		}

		$id                 = $this->next_revision_id++;
		$data['id']         = $id;
		$this->revisions[]  = $data;
		$this->insert_id    = $id;
		return 1;
	}

	public function update( $table, $data, $where ) {
		if ( false === strpos( $table, 'kl_documents' ) ) {
			return false;
		}
		$id = (int) ( $where['id'] ?? 0 );
		if ( ! isset( $this->documents[ $id ] ) ) {
			return false;
		}
		$this->documents[ $id ] = array_merge( $this->documents[ $id ], $data );
		return 1;
	}

	public function get_row( $query ) {
		if ( false !== strpos( $query, 'kl_sessions' ) ) {
			foreach ( $this->session_rows as $session ) {
				if ( preg_match( '/WHERE id = (\d+)/', $query, $matches ) && (int) $session->id === (int) $matches[1] ) {
					return (object) array( 'session_id' => $session->session_id );
				}
				if ( preg_match( "/WHERE session_id = '([^']+)'/", $query, $matches ) && (string) $session->session_id === $matches[1] ) {
					return clone $session;
				}
			}
			return null;
		}
		if ( false !== strpos( $query, 'kl_revisions' )
			&& preg_match( '/document_id = (\d+) AND version = (\d+)/', $query, $matches ) ) {
			foreach ( $this->revisions as $revision ) {
				if ( (int) $revision['document_id'] === (int) $matches[1]
					&& (int) $revision['version'] === (int) $matches[2] ) {
					return (object) $revision;
				}
			}
			return null;
		}

		if ( false !== strpos( $query, 'kl_documents' ) && preg_match( '/WHERE id = (\d+)/', $query, $matches ) ) {
			$row = $this->documents[ (int) $matches[1] ] ?? null;
			return $row ? (object) $row : null;
		}

		return null;
	}

	public function get_results( $query ) {
		$this->last_results_query = $query;
		if ( false !== strpos( $query, 'kl_sessions' ) ) {
			return $this->session_rows;
		}
		return array();
	}

	public function get_var( $query ) {
		if ( false !== strpos( $query, 'kl_revisions' ) ) {
			return count( $this->revisions );
		}
		if ( false !== strpos( $query, 'kl_sessions' ) ) {
			return count( $this->session_rows );
		}
		return 0;
	}

	public function query() {
		return 0;
	}
}
