<?php
/**
 * Focused contracts for Knowledge document REST authorization and sorting.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;
use WickedEvolutions\AbilitiesForAI\Knowledge\REST\DocumentsController;
use WickedEvolutions\AbilitiesForAI\Knowledge\Taggable;

if ( ! class_exists( 'WP_REST_Controller' ) ) {
	class WP_REST_Controller {}
}

if ( ! class_exists( 'WP_REST_Server' ) ) {
	class WP_REST_Server {
		const READABLE  = 'GET';
		const CREATABLE = 'POST';
		const EDITABLE  = 'POST,PUT,PATCH';
		const DELETABLE = 'DELETE';
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		public $data;
		public $status;
		public $headers = array();

		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}

		public function header( $name, $value ) {
			$this->headers[ $name ] = $value;
		}
	}
}

if ( ! function_exists( 'rest_ensure_response' ) ) {
	function rest_ensure_response( $data ) {
		return $data instanceof WP_REST_Response ? $data : new WP_REST_Response( $data );
	}
}

if ( ! function_exists( 'register_rest_route' ) ) {
	function register_rest_route( $namespace, $route, $args ) {
		$GLOBALS['_test_knowledge_rest_routes'][ $namespace . $route ] = $args;
		return true;
	}
}

if ( ! function_exists( 'get_post' ) ) {
	function get_post( $post_id ) {
		return $GLOBALS['_test_knowledge_posts'][ (int) $post_id ] ?? null;
	}
}

if ( ! function_exists( 'wp_insert_post' ) ) {
	function wp_insert_post( $post_data, $wp_error = false ) {
		$result = $GLOBALS['_test_wp_insert_post_result'] ?? 501;
		if ( is_callable( $result ) ) {
			$result = $result( $post_data );
		}
		if ( is_wp_error( $result ) || (int) $result < 1 ) {
			return $result;
		}
		$post_id = (int) $result;
		$GLOBALS['_test_knowledge_posts'][ $post_id ] = (object) array_merge(
			array(
				'ID'            => $post_id,
				'post_title'    => '',
				'post_content'  => '',
				'post_excerpt'  => '',
				'post_name'     => '',
				'post_status'   => 'draft',
				'post_author'   => 0,
				'post_category' => array(),
			),
			$post_data
		);
		if ( isset( $GLOBALS['_test_after_wp_post_write'] ) && is_callable( $GLOBALS['_test_after_wp_post_write'] ) ) {
			$GLOBALS['_test_after_wp_post_write']( $post_id );
		}
		return $post_id;
	}
}

if ( ! function_exists( 'wp_update_post' ) ) {
	function wp_update_post( $post_data, $wp_error = false ) {
		if ( array_key_exists( '_test_wp_update_post_result', $GLOBALS ) ) {
			$result = $GLOBALS['_test_wp_update_post_result'];
			if ( is_array( $result ) ) {
				$result = array_shift( $GLOBALS['_test_wp_update_post_result'] );
			}
			if ( is_wp_error( $result ) || (int) $result < 1 ) {
				return $result;
			}
		}
		$post_id = (int) $post_data['ID'];
		foreach ( $post_data as $field => $value ) {
			if ( 'ID' !== $field ) {
				$GLOBALS['_test_knowledge_posts'][ $post_id ]->{$field} = $value;
			}
		}
		if ( isset( $GLOBALS['_test_after_wp_post_write'] ) && is_callable( $GLOBALS['_test_after_wp_post_write'] ) ) {
			$GLOBALS['_test_after_wp_post_write']( $post_id );
		}
		return $post_id;
	}
}

if ( ! function_exists( 'wp_delete_post' ) ) {
	function wp_delete_post( $post_id, $force_delete = false ) {
		$post_id = (int) $post_id;
		$post    = $GLOBALS['_test_knowledge_posts'][ $post_id ] ?? null;
		$GLOBALS['_test_deleted_posts'][] = array( 'post_id' => $post_id, 'force' => $force_delete );
		unset( $GLOBALS['_test_knowledge_posts'][ $post_id ] );
		return $post;
	}
}

if ( ! function_exists( 'wp_set_post_tags' ) ) {
	function wp_set_post_tags( $post_id, $tags ) {
		$result = $GLOBALS['_test_wp_set_post_tags_result'] ?? array();
		if ( is_array( $result ) && isset( $result[0] ) && ( is_wp_error( $result[0] ) || false === $result[0] || is_array( $result[0] ) ) ) {
			$result = array_shift( $GLOBALS['_test_wp_set_post_tags_result'] );
		}
		if ( is_wp_error( $result ) || false === $result ) {
			return $result;
		}
		$GLOBALS['_test_post_tags'][ (int) $post_id ] = $tags;
		return $result;
	}
}

if ( ! function_exists( 'wp_get_post_tags' ) ) {
	function wp_get_post_tags( $post_id, $args = array() ) {
		return $GLOBALS['_test_post_tags'][ (int) $post_id ] ?? array();
	}
}

if ( ! function_exists( 'wp_get_post_categories' ) ) {
	function wp_get_post_categories( $post_id ) {
		$post = $GLOBALS['_test_knowledge_posts'][ (int) $post_id ] ?? null;
		return $post->post_category ?? array();
	}
}

if ( ! function_exists( 'get_edit_post_link' ) ) {
	function get_edit_post_link( $post_id, $context = 'display' ) {
		return 'https://example.test/wp-admin/post.php?post=' . (int) $post_id;
	}
}

require_once dirname( __DIR__, 2 ) . '/src/AbilitiesForAI/Knowledge/Document.php';
require_once dirname( __DIR__, 2 ) . '/src/AbilitiesForAI/Knowledge/REST/DocumentsController.php';

final class KnowledgeDocumentsRestTestWpdb {
	public $prefix = 'wp_';
	public $insert_id = 0;
	public $last_error = '';
	public $document_row;
	public $document_rows = array();
	public $row_reads = 0;
	public $var_reads = 0;
	public $document_existence_reads = 0;
	public $result_queries = array();
	public $query_calls = array();
	public $insert_calls = array();
	public $delete_calls = array();
	public $session_rows = array();
	public $observation_rows = array();
	public $tag_rows = array();
	public $tag_assignments = array();
	public $session_total = 0;
	public $observation_total = 0;
	public $fail_document_link = false;
	public $fail_document_update = false;
	public $fail_revision_insert = false;
	public $publication_lock_held = false;
	public $publication_lock_releases = 0;
	public $fail_tag_delete = false;
	public $fail_tag_insert = false;
	public $fail_tag_read = false;
	public $fail_transaction_begin = false;
	public $fail_transaction_commit = false;
	public $fail_transaction_rollback = false;
	public $revision_row;
	private $transaction_document_snapshot;
	private $transaction_document_rows_snapshot;
	private $transaction_tag_snapshot;

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}

		foreach ( $args as $arg ) {
			if ( ! preg_match( '/%[idsf]/', $query, $match, PREG_OFFSET_CAPTURE ) ) {
				break;
			}

			$placeholder = $match[0][0];
			$offset      = $match[0][1];
			switch ( $placeholder ) {
				case '%d':
					$replacement = (string) (int) $arg;
					break;
				case '%f':
					$replacement = (string) (float) $arg;
					break;
				case '%i':
					$replacement = (string) $arg;
					break;
				default:
					$replacement = "'" . addslashes( (string) $arg ) . "'";
			}

			$query = substr_replace( $query, $replacement, $offset, 2 );
		}

		return $query;
	}

	public function get_row( $query ) {
		$this->row_reads++;
		if ( false !== strpos( $query, 'kl_revisions' ) ) {
			return $this->revision_row ? clone $this->revision_row : null;
		}
		if ( false !== strpos( $query, 'kl_documents' ) ) {
			if ( $this->document_rows && preg_match( '/WHERE id = (\d+)/', $query, $matches ) ) {
				$id = (int) $matches[1];
				return isset( $this->document_rows[ $id ] ) ? clone $this->document_rows[ $id ] : null;
			}
			return $this->document_row ? clone $this->document_row : null;
		}
		if ( false !== strpos( $query, 'kl_tags' ) && preg_match( '/WHERE id = (\d+)/', $query, $matches ) ) {
			foreach ( $this->tag_rows as $tag ) {
				if ( (int) $tag->id === (int) $matches[1] ) {
					return clone $tag;
				}
			}
		}
		return null;
	}

	public function get_var( $query ) {
		$this->var_reads++;
		if ( preg_match( '/SELECT id FROM wp_kl_documents WHERE id = (\d+)/', $query, $matches ) ) {
			$this->document_existence_reads++;
			$id = (int) $matches[1];
			if ( $this->document_rows ) {
				return isset( $this->document_rows[ $id ] ) ? $id : null;
			}
			return $this->document_row && (int) $this->document_row->id === $id ? $id : null;
		}
		if ( false !== strpos( $query, 'GET_LOCK' ) ) {
			if ( $this->publication_lock_held ) {
				return 0;
			}
			$this->publication_lock_held = true;
			return 1;
		}
		if ( false !== strpos( $query, 'RELEASE_LOCK' ) ) {
			$this->publication_lock_held = false;
			++$this->publication_lock_releases;
			return 1;
		}
		if ( false !== strpos( $query, 'kl_sessions' ) ) {
			return $this->session_total;
		}
		if ( false !== strpos( $query, 'kl_observations' ) ) {
			return $this->observation_total;
		}
		return 0;
	}

	public function get_results( $query ) {
		$this->result_queries[] = $query;
		if ( false !== strpos( $query, 'kl_taggables' ) && false !== strpos( $query, 'INNER JOIN' ) ) {
			if ( $this->fail_tag_read ) {
				$this->last_error = 'tag read failed';
				return null;
			}
			return array_map(
				static function ( $tag ) {
					return clone $tag;
				},
				$this->tag_rows
			);
		}
		if ( false !== strpos( $query, 'kl_sessions' ) ) {
			return $this->session_rows;
		}
		if ( false !== strpos( $query, 'kl_observations' ) ) {
			return $this->observation_rows;
		}
		return array();
	}

	public function insert( $table, $data ) {
		$this->insert_calls[] = compact( 'table', 'data' );
		if ( $this->fail_revision_insert && false !== strpos( $table, 'kl_revisions' ) ) {
			$this->last_error = 'revision insert failed';
			return false;
		}
		$this->insert_id++;
		if ( false !== strpos( $table, 'kl_documents' ) ) {
			$data['id']        = $this->insert_id;
			$this->document_row = (object) $data;
		}
		return 1;
	}

	public function update( $table, $data, $where ) {
		if ( $this->fail_document_link && isset( $data['wp_post_id'] ) ) {
			return false;
		}
		if ( $this->fail_document_update && false !== strpos( $table, 'kl_documents' ) && isset( $data['version'] ) ) {
			$this->last_error = 'document update failed';
			return false;
		}

		if ( $this->document_rows && isset( $where['id'] ) ) {
			$id = (int) $where['id'];
			if ( ! isset( $this->document_rows[ $id ] ) ) {
				return 0;
			}
			$document = $this->document_rows[ $id ];
		} else {
			$document = $this->document_row;
		}
		foreach ( $where as $key => $value ) {
			if ( (string) ( $document->{$key} ?? null ) !== (string) $value ) {
				return 0;
			}
		}
		foreach ( $data as $key => $value ) {
			$document->{$key} = $value;
		}
		if ( $this->document_rows && isset( $where['id'] ) ) {
			$this->document_rows[ (int) $where['id'] ] = $document;
		} else {
			$this->document_row = $document;
		}
		if ( ! empty( $data['wp_post_id'] ) && isset( $GLOBALS['_test_after_document_link'] ) && is_callable( $GLOBALS['_test_after_document_link'] ) ) {
			$GLOBALS['_test_after_document_link']( (int) $data['wp_post_id'] );
		}
		return 1;
	}

	public function delete( $table, $where, $format = null ) {
		$this->delete_calls[] = compact( 'table', 'where' );
		if ( $this->fail_tag_delete && false !== strpos( $table, 'kl_taggables' ) ) {
			$this->last_error = 'tag delete failed';
			return false;
		}
		return 1;
	}

	public function query( $query ) {
		$this->query_calls[] = $query;
		if ( 'START TRANSACTION' === $query ) {
			if ( $this->fail_transaction_begin ) {
				$this->last_error = 'transaction begin failed';
				return false;
			}
			$this->transaction_document_snapshot      = $this->document_row ? clone $this->document_row : null;
			$this->transaction_document_rows_snapshot = array_map(
				static function ( $document ) {
					return clone $document;
				},
				$this->document_rows
			);
			$this->transaction_tag_snapshot = $this->tag_assignments;
			return 1;
		}
		if ( 'ROLLBACK' === $query ) {
			if ( $this->fail_transaction_rollback ) {
				$this->last_error = 'transaction rollback failed';
				return false;
			}
			$this->document_row    = $this->transaction_document_snapshot ? clone $this->transaction_document_snapshot : null;
			$this->document_rows   = $this->transaction_document_rows_snapshot;
			$this->tag_assignments = $this->transaction_tag_snapshot;
			return 1;
		}
		if ( 'COMMIT' === $query ) {
			if ( $this->fail_transaction_commit ) {
				$this->last_error = 'transaction commit failed';
				return false;
			}
			$this->transaction_document_snapshot      = null;
			$this->transaction_document_rows_snapshot = null;
			$this->transaction_tag_snapshot           = null;
			return 1;
		}
		if ( $this->fail_tag_insert && false !== strpos( $query, 'INSERT IGNORE INTO' ) ) {
			$this->last_error = 'tag insert failed';
			return false;
		}
		if ( false !== strpos( $query, 'INSERT IGNORE INTO' ) && preg_match( "/VALUES \\((\\d+), (\\d+), '([^']+)'/", $query, $matches ) ) {
			$assignment = array(
				'tag_id'       => (int) $matches[1],
				'taggable_id'   => (int) $matches[2],
				'taggable_type' => $matches[3],
			);
			if ( in_array( $assignment, $this->tag_assignments, true ) ) {
				return 0;
			}
			$this->tag_assignments[] = $assignment;
			return 1;
		}
		return 1;
	}

	public function esc_like( $value ) {
		return addcslashes( $value, '_%\\' );
	}
}

final class KnowledgeDocumentsRestTestRequest {
	private $params;
	private $json;

	public function __construct( array $params = array(), $json = array() ) {
		$this->params = $params;
		$this->json   = $json;
	}

	public function get_param( $name ) {
		return $this->params[ $name ] ?? null;
	}

	public function get_json_params() {
		return $this->json;
	}
}

final class KnowledgeDocumentsRestContractTest extends TestCase {
	private $wpdb;

	protected function setUp(): void {
		$this->wpdb = new KnowledgeDocumentsRestTestWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
		$GLOBALS['_test_user_caps'] = array();
		$GLOBALS['_test_knowledge_rest_routes'] = array();
		$GLOBALS['_test_knowledge_posts'] = array();
		$GLOBALS['_test_deleted_posts'] = array();
		$GLOBALS['_test_post_tags'] = array();
		$GLOBALS['wp_test_permalinks'] = array();
		unset( $GLOBALS['_test_wp_insert_post_result'], $GLOBALS['_test_wp_update_post_result'] );
		unset( $GLOBALS['_test_wp_set_post_tags_result'] );
		unset( $GLOBALS['_test_concurrent_publish_result'] );
		unset( $GLOBALS['_test_after_wp_post_write'] );
		unset( $GLOBALS['_test_after_document_link'] );
	}

	protected function tearDown(): void {
		unset(
			$GLOBALS['_test_user_caps'],
			$GLOBALS['_test_knowledge_rest_routes'],
			$GLOBALS['_test_knowledge_posts'],
			$GLOBALS['_test_deleted_posts'],
			$GLOBALS['_test_post_tags'],
			$GLOBALS['_test_wp_insert_post_result'],
			$GLOBALS['_test_wp_update_post_result'],
			$GLOBALS['_test_wp_set_post_tags_result'],
			$GLOBALS['_test_concurrent_publish_result'],
			$GLOBALS['_test_after_wp_post_write'],
			$GLOBALS['_test_after_document_link'],
			$GLOBALS['wp_test_permalinks']
		);
	}

	public function test_all_id_routes_use_document_visibility_checks(): void {
		$controller = new DocumentsController();
		$controller->register_routes();

		$item_route = $GLOBALS['_test_knowledge_rest_routes']['abilities-kl/v1/documents/(?P<id>[\d]+)'];
		$this->assertSame( 'item_permissions_check', $item_route[0]['permission_callback'][1] );
		$this->assertSame( 'item_permissions_check', $item_route[1]['permission_callback'][1] );
		$this->assertSame( 'item_permissions_check', $item_route[2]['permission_callback'][1] );
		$this->assertSame( 100, $item_route[0]['args']['sessions_per_page']['maximum'] );
		$this->assertSame( 100, $item_route[0]['args']['observations_per_page']['maximum'] );

		foreach ( array( 'fork', 'revisions', 'restore/(?P<version>[\d]+)' ) as $suffix ) {
			$route = $GLOBALS['_test_knowledge_rest_routes']["abilities-kl/v1/documents/(?P<id>[\\d]+)/{$suffix}"];
			$this->assertSame( 'item_permissions_check', $route['permission_callback'][1] );
		}

		$publish_route = $GLOBALS['_test_knowledge_rest_routes']['abilities-kl/v1/documents/(?P<id>[\d]+)/publish'];
		$this->assertSame( 'publish_check', $publish_route[0]['permission_callback'][1] );
		$this->assertSame( 'publish_check', $publish_route[1]['permission_callback'][1] );
		$this->assertTrue( $publish_route[0]['args']['expected_version']['required'] );
		$this->assertSame( 1, $publish_route[0]['args']['expected_version']['minimum'] );
		$this->assertTrue( $publish_route[1]['args']['expected_version']['required'] );
	}

	public function test_content_editor_cannot_probe_or_publish_a_guessed_document_id(): void {
		$GLOBALS['_test_user_caps'] = array( 'edit_posts', 'publish_posts' );
		$this->wpdb->document_row = $this->protected_document();
		$request = new KnowledgeDocumentsRestTestRequest( array( 'id' => 17 ) );
		$controller = new DocumentsController();

		$read_or_update = $controller->item_permissions_check( $request );
		$publish = $controller->publish_check( $request );

		$this->assertInstanceOf( WP_Error::class, $read_or_update );
		$this->assertSame( 'rest_forbidden', $read_or_update->get_error_code() );
		$this->assertSame( 403, $read_or_update->get_error_data()['status'] );
		$this->assertFalse( $publish );
		$this->assertSame( 0, $this->wpdb->row_reads, 'Capability checks must run before resolving a guessed ID.' );
		$this->assertSame( 0, $this->wpdb->var_reads, 'Capability checks must deny before even an existence query.' );
	}

	public function test_authorized_item_lifecycle_defers_the_single_document_read_to_the_handler(): void {
		$GLOBALS['_test_user_caps'] = array( 'manage_options' );
		$this->wpdb->document_row = $this->protected_document();
		$request = new KnowledgeDocumentsRestTestRequest( array( 'id' => 17 ) );
		$controller = new DocumentsController();

		$result = $controller->item_permissions_check( $request );
		$response = $controller->get_item( $request );

		$this->assertTrue( $result );
		$this->assertNotInstanceOf( WP_Error::class, $response );
		$this->assertSame( 1, $this->wpdb->row_reads );
		$this->assertSame( 0, $this->wpdb->document_existence_reads );
	}

	public function test_publish_requires_knowledge_access_and_post_publish_capability(): void {
		$this->wpdb->document_row = $this->protected_document();
		$request = new KnowledgeDocumentsRestTestRequest( array( 'id' => 17 ) );
		$controller = new DocumentsController();

		$GLOBALS['_test_user_caps'] = array( 'manage_options' );
		$denied = $controller->publish_check( $request );
		$this->assertFalse( $denied );

		$GLOBALS['_test_user_caps'] = array( 'manage_options', 'publish_posts' );
		$this->assertTrue( $controller->publish_check() );
		$this->assertTrue( $controller->publish_check( $request ) );
	}

	public function test_document_sort_parameters_reach_the_model_query(): void {
		$request = new KnowledgeDocumentsRestTestRequest( array(
			'page'     => 1,
			'per_page' => 20,
			'status'   => 'all',
			'order_by' => 'title',
			'order'    => 'asc',
		) );

		$controller = new DocumentsController();
		$controller->get_items( $request );

		$this->assertStringContainsString( 'ORDER BY title ASC', $this->wpdb->result_queries[0] );
	}

	public function test_document_model_rejects_unlisted_sort_values(): void {
		Document::list_documents( array(
			'status'   => 'all',
			'order_by' => 'title; DROP TABLE wp_users',
			'order'    => 'sideways',
		) );

		$this->assertStringContainsString( 'ORDER BY updated_at DESC', $this->wpdb->result_queries[0] );
		$this->assertStringNotContainsString( 'DROP TABLE', $this->wpdb->result_queries[0] );
	}

	public function test_document_update_syncs_numeric_tag_ids(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->tag_rows = array(
			(object) array( 'id' => 4, 'title' => 'Security', 'slug' => 'security', 'color' => '#42A5F5' ),
			(object) array( 'id' => 9, 'title' => 'Release', 'slug' => 'release', 'color' => '#66BB6A' ),
		);
		$request = new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'tag_ids' => array( 4, 9 ), 'expected_version' => 1 )
		);

		$response = ( new DocumentsController() )->update_item( $request );

		$this->assertSame( 'wp_kl_taggables', $this->wpdb->delete_calls[0]['table'] );
		$this->assertSame(
			array( 'taggable_id' => 17, 'taggable_type' => 'document' ),
			$this->wpdb->delete_calls[0]['where']
		);
		$tag_inserts = array_values( array_filter(
			$this->wpdb->query_calls,
			static function ( $query ) {
				return false !== strpos( $query, 'INSERT IGNORE INTO wp_kl_taggables' );
			}
		) );
		$this->assertCount( 2, $tag_inserts );
		$this->assertStringContainsString( 'VALUES (4, 17', $tag_inserts[0] );
		$this->assertStringContainsString( 'VALUES (9, 17', $tag_inserts[1] );
		$this->assertSame( array( 4, 9 ), array_column( $response->data['tags'], 'id' ) );
	}

	public function test_document_update_with_empty_tag_ids_removes_all_tags(): void {
		$this->wpdb->document_row = $this->editable_document();
		$request = new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'tag_ids' => array(), 'expected_version' => 1 )
		);

		$response = ( new DocumentsController() )->update_item( $request );

		$this->assertSame( 'wp_kl_taggables', $this->wpdb->delete_calls[0]['table'] );
		$this->assertSame(
			array( 'taggable_id' => 17, 'taggable_type' => 'document' ),
			$this->wpdb->delete_calls[0]['where']
		);
		$this->assertEmpty( array_filter(
			$this->wpdb->query_calls,
			static function ( $query ) {
				return false !== strpos( $query, 'INSERT IGNORE INTO wp_kl_taggables' );
			}
		) );
		$this->assertSame( array(), $response->data['tags'] );
	}

	public function test_document_update_requires_and_enforces_loaded_version(): void {
		$this->wpdb->document_row = $this->editable_document();
		$controller = new DocumentsController();

		$missing = $controller->update_item( new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'content' => 'No precondition' )
		) );
		$this->assertSame( 'missing_expected_version', $missing->get_error_code() );
		$this->assertSame( 428, $missing->get_error_data()['status'] );

		$this->wpdb->document_row->version = 2;
		$stale = $controller->update_item( new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'content' => 'Stale content', 'expected_version' => 1 )
		) );
		$this->assertSame( 'edit_conflict', $stale->get_error_code() );
		$this->assertSame( 409, $stale->get_error_data()['status'] );
		$this->assertSame( 2, $stale->get_error_data()['current_version'] );
		$this->assertSame( 'Sensitive content', $this->wpdb->document_row->content );
	}

	public function test_missing_transactional_update_preserves_rest_404_after_rollback(): void {
		$result = ( new DocumentsController() )->update_item( new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 999 ),
			array( 'tag_ids' => array(), 'expected_version' => 1 )
		) );

		$this->assertSame( 'not_found', $result->get_error_code() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
		$this->assertSame( 'succeeded', $result->get_error_data()['rollback_state'] );
	}

	public function test_mutations_with_null_json_bodies_require_expected_version(): void {
		$controller = new DocumentsController();

		$results = array(
			$controller->update_item( new KnowledgeDocumentsRestTestRequest( array( 'id' => 17 ), null ) ),
			$controller->delete_item( new KnowledgeDocumentsRestTestRequest( array( 'id' => 17 ), null ) ),
			$controller->restore_version( new KnowledgeDocumentsRestTestRequest( array( 'id' => 17, 'version' => 1 ), null ) ),
		);

		foreach ( $results as $result ) {
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'missing_expected_version', $result->get_error_code() );
			$this->assertSame( 428, $result->get_error_data()['status'] );
		}
	}

	public function test_tag_sync_failure_is_rolled_back_and_propagated(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->tag_rows = array(
			(object) array( 'id' => 4, 'title' => 'Security', 'slug' => 'security', 'color' => '#42A5F5' ),
		);
		$this->wpdb->fail_tag_insert = true;

		$result = ( new DocumentsController() )->update_item( new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'tag_ids' => array( 4 ), 'expected_version' => 1 )
		) );

		$this->assertSame( 'tag_assignment_failed', $result->get_error_code() );
		$this->assertContains( 'START TRANSACTION', $this->wpdb->query_calls );
		$this->assertContains( 'ROLLBACK', $this->wpdb->query_calls );
		$this->assertNotContains( 'COMMIT', $this->wpdb->query_calls );
	}

	public function test_tag_failure_rolls_back_document_content_and_version_in_the_same_transaction(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->tag_rows = array( (object) array( 'id' => 4, 'title' => 'Security' ) );
		$this->wpdb->fail_tag_insert = true;

		$result = ( new DocumentsController() )->update_item( new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'content' => 'Must roll back', 'tag_ids' => array( 4 ), 'expected_version' => 1 )
		) );

		$this->assertSame( 'tag_assignment_failed', $result->get_error_code() );
		$this->assertSame( 'Sensitive content', $this->wpdb->document_row->content );
		$this->assertSame( 1, $this->wpdb->document_row->version );
		$this->assertSame( 1, count( array_keys( $this->wpdb->query_calls, 'START TRANSACTION', true ) ) );
		$this->assertSame( 'ROLLBACK', end( $this->wpdb->query_calls ) );
	}

	public function test_document_creation_propagates_tag_failure_and_rolls_back_the_document(): void {
		$this->wpdb->tag_rows = array( (object) array( 'id' => 4, 'title' => 'Security' ) );
		$this->wpdb->fail_tag_insert = true;

		$result = ( new DocumentsController() )->create_item( new KnowledgeDocumentsRestTestRequest(
			array(),
			array( 'doc_type' => 'knowledge', 'title' => 'Atomic create', 'tag_ids' => array( 4 ) )
		) );

		$this->assertSame( 'tag_assignment_failed', $result->get_error_code() );
		$this->assertNull( $this->wpdb->document_row );
		$this->assertSame( 1, count( array_keys( $this->wpdb->query_calls, 'START TRANSACTION', true ) ) );
		$this->assertNotContains( 'COMMIT', $this->wpdb->query_calls );
		$this->assertContains( 'ROLLBACK', $this->wpdb->query_calls );
	}

	public function test_tagged_update_begin_failure_reports_not_started(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->fail_transaction_begin = true;

		$result = ( new DocumentsController() )->update_item( new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'tag_ids' => array(), 'expected_version' => 1 )
		) );

		$this->assertSame( 'document_transaction_failed', $result->get_error_code() );
		$this->assertSame( 'begin', $result->get_error_data()['operation'] );
		$this->assertSame( 'not_started', $result->get_error_data()['persistence_state'] );
		$this->assertNotContains( 'ROLLBACK', $this->wpdb->query_calls );
	}

	public function test_tagged_update_commit_failure_keeps_unknown_state_after_rollback(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->fail_transaction_commit = true;

		$result = ( new DocumentsController() )->update_item( new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'content' => 'Not durable', 'tag_ids' => array(), 'expected_version' => 1 )
		) );

		$this->assertSame( 'document_transaction_commit_failed', $result->get_error_code() );
		$this->assertSame( 'unknown', $result->get_error_data()['persistence_state'] );
		$this->assertSame( 'succeeded', $result->get_error_data()['rollback_state'] );
		$this->assertSame( 'Sensitive content', $this->wpdb->document_row->content );
	}

	public function test_tagged_update_rollback_failure_reports_unknown_state_and_cause(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->tag_rows = array( (object) array( 'id' => 4, 'title' => 'Security' ) );
		$this->wpdb->fail_tag_insert = true;
		$this->wpdb->fail_transaction_rollback = true;

		$result = ( new DocumentsController() )->update_item( new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'tag_ids' => array( 4 ), 'expected_version' => 1 )
		) );

		$this->assertSame( 'document_transaction_rollback_failed', $result->get_error_code() );
		$this->assertSame( 'unknown', $result->get_error_data()['persistence_state'] );
		$this->assertSame( 'tag_assignment_failed', $result->get_error_data()['cause']['code'] );
	}

	public function test_tag_read_failure_is_typed_instead_of_becoming_an_empty_list(): void {
		$this->wpdb->fail_tag_read = true;

		$result = Taggable::getFor( 17, 'document' );

		$this->assertSame( 'tag_read_failed', $result->get_error_code() );
	}

	public function test_document_detail_propagates_a_tag_read_failure(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->fail_tag_read = true;

		$result = ( new DocumentsController() )->get_item( new KnowledgeDocumentsRestTestRequest( array( 'id' => 17 ) ) );

		$this->assertSame( 'tag_read_failed', $result->get_error_code() );
	}

	public function test_bulk_tag_requires_a_version_for_every_target_before_writing(): void {
		$this->wpdb->document_row = $this->editable_document();

		$result = ( new DocumentsController() )->bulk_action( new KnowledgeDocumentsRestTestRequest(
			array(),
			array( 'action' => 'tag', 'ids' => array( 17 ), 'tag_ids' => array( 4 ) )
		) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'missing_expected_versions', $result->get_error_code() );
		$this->assertSame( 428, $result->get_error_data()['status'] );
		$this->assertSame( array( 17 ), $result->get_error_data()['document_ids'] );
		$this->assertSame( array(), $this->wpdb->query_calls );
		$this->assertSame( 1, $this->wpdb->document_row->version );
	}

	public function test_bulk_tag_advances_the_version_and_commits_the_revision_and_tags_together(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->tag_rows = array( (object) array( 'id' => 4, 'title' => 'Security' ) );

		$response = ( new DocumentsController() )->bulk_action( new KnowledgeDocumentsRestTestRequest(
			array(),
			array(
				'action'   => 'tag',
				'ids'      => array( 17 ),
				'tag_ids'  => array( 4 ),
				'versions' => array( 17 => 1 ),
			)
		) );

		$revision_writes = array_values( array_filter(
			$this->wpdb->insert_calls,
			static function ( $call ) {
				return 'wp_kl_revisions' === $call['table'];
			}
		) );

		$this->assertSame( 1, $response->data['processed'] );
		$this->assertSame( array(), $response->data['errors'] );
		$this->assertSame( 2, $this->wpdb->document_row->version );
		$this->assertCount( 1, $revision_writes );
		$this->assertSame( 1, $revision_writes[0]['data']['version'] );
		$this->assertSame( 'Tags added by bulk action', $revision_writes[0]['data']['change_summary'] );
		$this->assertSame(
			array( array( 'tag_id' => 4, 'taggable_id' => 17, 'taggable_type' => 'document' ) ),
			$this->wpdb->tag_assignments
		);
		$this->assertSame( 'START TRANSACTION', $this->wpdb->query_calls[0] );
		$this->assertSame( 'COMMIT', end( $this->wpdb->query_calls ) );
		$this->assertSame( 1, count( array_keys( $this->wpdb->query_calls, 'START TRANSACTION', true ) ) );
	}

	public function test_bulk_tag_stale_version_fails_without_revision_or_tag_writes(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->document_row->version = 2;
		$this->wpdb->tag_rows = array( (object) array( 'id' => 4, 'title' => 'Security' ) );

		$response = ( new DocumentsController() )->bulk_action( new KnowledgeDocumentsRestTestRequest(
			array(),
			array(
				'action'   => 'tag',
				'ids'      => array( 17 ),
				'tag_ids'  => array( 4 ),
				'versions' => array( 17 => 1 ),
			)
		) );

		$this->assertSame( 0, $response->data['processed'] );
		$this->assertSame( 'edit_conflict', $response->data['errors'][0]['code'] );
		$this->assertSame( 409, $response->data['errors'][0]['data']['status'] );
		$this->assertSame( 2, $this->wpdb->document_row->version );
		$this->assertSame( array(), $this->wpdb->insert_calls );
		$this->assertSame( array(), $this->wpdb->tag_assignments );
		$this->assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), $this->wpdb->query_calls );
	}

	public function test_bulk_tag_preserves_partial_results_across_current_and_stale_targets(): void {
		$current        = $this->editable_document();
		$stale          = clone $current;
		$stale->id      = 18;
		$stale->slug    = 'second-document';
		$stale->version = 2;
		$this->wpdb->document_rows = array( 17 => $current, 18 => $stale );
		$this->wpdb->tag_rows = array( (object) array( 'id' => 4, 'title' => 'Security' ) );

		$response = ( new DocumentsController() )->bulk_action( new KnowledgeDocumentsRestTestRequest(
			array(),
			array(
				'action'   => 'tag',
				'ids'      => array( 17, 18 ),
				'tag_ids'  => array( 4 ),
				'versions' => array( 17 => 1, 18 => 1 ),
			)
		) );

		$this->assertSame( 1, $response->data['processed'] );
		$this->assertCount( 1, $response->data['errors'] );
		$this->assertSame( 18, $response->data['errors'][0]['id'] );
		$this->assertSame( 'edit_conflict', $response->data['errors'][0]['code'] );
		$this->assertSame( 2, $this->wpdb->document_rows[17]->version );
		$this->assertSame( 2, $this->wpdb->document_rows[18]->version );
		$this->assertSame( 17, $this->wpdb->tag_assignments[0]['taggable_id'] );
		$this->assertSame( 2, count( array_keys( $this->wpdb->query_calls, 'START TRANSACTION', true ) ) );
		$this->assertContains( 'COMMIT', $this->wpdb->query_calls );
		$this->assertSame( 'ROLLBACK', end( $this->wpdb->query_calls ) );
	}

	public function test_bulk_tag_begin_failure_is_typed_per_target_without_writes(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->fail_transaction_begin = true;

		$response = ( new DocumentsController() )->bulk_action( new KnowledgeDocumentsRestTestRequest(
			array(),
			array( 'action' => 'tag', 'ids' => array( 17 ), 'tag_ids' => array( 4 ), 'versions' => array( 17 => 1 ) )
		) );

		$this->assertSame( 0, $response->data['processed'] );
		$this->assertSame( 'document_transaction_failed', $response->data['errors'][0]['code'] );
		$this->assertSame( 'begin', $response->data['errors'][0]['data']['operation'] );
		$this->assertSame( 'not_started', $response->data['errors'][0]['data']['persistence_state'] );
		$this->assertSame( array(), $this->wpdb->insert_calls );
		$this->assertSame( array(), $this->wpdb->tag_assignments );
		$this->assertSame( array( 'START TRANSACTION' ), $this->wpdb->query_calls );
	}

	public function test_bulk_tag_revision_write_failure_rolls_back_without_tag_writes(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->fail_revision_insert = true;

		$response = ( new DocumentsController() )->bulk_action( new KnowledgeDocumentsRestTestRequest(
			array(),
			array( 'action' => 'tag', 'ids' => array( 17 ), 'tag_ids' => array( 4 ), 'versions' => array( 17 => 1 ) )
		) );

		$this->assertSame( 0, $response->data['processed'] );
		$this->assertSame( 'revision_create_error', $response->data['errors'][0]['code'] );
		$this->assertSame( 'succeeded', $response->data['errors'][0]['data']['rollback_state'] );
		$this->assertSame( 1, $this->wpdb->document_row->version );
		$this->assertSame( array(), $this->wpdb->tag_assignments );
		$this->assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), $this->wpdb->query_calls );
	}

	public function test_bulk_tag_document_write_failure_rolls_back_before_tag_writes(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->fail_document_update = true;

		$response = ( new DocumentsController() )->bulk_action( new KnowledgeDocumentsRestTestRequest(
			array(),
			array( 'action' => 'tag', 'ids' => array( 17 ), 'tag_ids' => array( 4 ), 'versions' => array( 17 => 1 ) )
		) );

		$this->assertSame( 0, $response->data['processed'] );
		$this->assertSame( 'db_update_error', $response->data['errors'][0]['code'] );
		$this->assertSame( 'rolled_back', $response->data['errors'][0]['data']['persistence_state'] );
		$this->assertSame( 1, $this->wpdb->document_row->version );
		$this->assertSame( array(), $this->wpdb->tag_assignments );
		$this->assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), $this->wpdb->query_calls );
	}

	public function test_bulk_tag_failure_is_reported_and_rolls_back_the_version(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->tag_rows = array( (object) array( 'id' => 4, 'title' => 'Security' ) );
		$this->wpdb->fail_tag_insert = true;

		$response = ( new DocumentsController() )->bulk_action( new KnowledgeDocumentsRestTestRequest(
			array(),
			array( 'action' => 'tag', 'ids' => array( 17 ), 'tag_ids' => array( 4 ), 'versions' => array( 17 => 1 ) )
		) );

		$this->assertSame( 0, $response->data['processed'] );
		$this->assertSame( 'tag_assignment_failed', $response->data['errors'][0]['code'] );
		$this->assertSame( 'succeeded', $response->data['errors'][0]['data']['rollback_state'] );
		$this->assertSame( 1, $this->wpdb->document_row->version );
		$this->assertSame( array(), $this->wpdb->tag_assignments );
		$this->assertSame( 'ROLLBACK', end( $this->wpdb->query_calls ) );
	}

	public function test_bulk_tag_commit_failure_reports_unknown_state_and_rolls_back_observed_writes(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->tag_rows = array( (object) array( 'id' => 4, 'title' => 'Security' ) );
		$this->wpdb->fail_transaction_commit = true;

		$response = ( new DocumentsController() )->bulk_action( new KnowledgeDocumentsRestTestRequest(
			array(),
			array( 'action' => 'tag', 'ids' => array( 17 ), 'tag_ids' => array( 4 ), 'versions' => array( 17 => 1 ) )
		) );

		$this->assertSame( 0, $response->data['processed'] );
		$this->assertSame( 'document_transaction_commit_failed', $response->data['errors'][0]['code'] );
		$this->assertSame( 'unknown', $response->data['errors'][0]['data']['persistence_state'] );
		$this->assertSame( 'succeeded', $response->data['errors'][0]['data']['rollback_state'] );
		$this->assertSame( 1, $this->wpdb->document_row->version );
		$this->assertSame( array(), $this->wpdb->tag_assignments );
		$this->assertSame( array( 'COMMIT', 'ROLLBACK' ), array_slice( $this->wpdb->query_calls, -2 ) );
	}

	public function test_bulk_tag_rollback_failure_reports_unknown_state_and_original_cause(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->tag_rows = array( (object) array( 'id' => 4, 'title' => 'Security' ) );
		$this->wpdb->fail_tag_insert = true;
		$this->wpdb->fail_transaction_rollback = true;

		$response = ( new DocumentsController() )->bulk_action( new KnowledgeDocumentsRestTestRequest(
			array(),
			array( 'action' => 'tag', 'ids' => array( 17 ), 'tag_ids' => array( 4 ), 'versions' => array( 17 => 1 ) )
		) );

		$this->assertSame( 0, $response->data['processed'] );
		$this->assertSame( 'document_transaction_rollback_failed', $response->data['errors'][0]['code'] );
		$this->assertSame( 'unknown', $response->data['errors'][0]['data']['persistence_state'] );
		$this->assertSame( 'tag_assignment_failed', $response->data['errors'][0]['data']['cause']['code'] );
		$this->assertSame( 'ROLLBACK', end( $this->wpdb->query_calls ) );
	}

	public function test_single_archive_requires_the_loaded_version_and_rejects_stale_state(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->document_row->version = 2;
		$controller = new DocumentsController();

		$missing = $controller->delete_item( new KnowledgeDocumentsRestTestRequest( array( 'id' => 17 ) ) );
		$stale = $controller->delete_item( new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'expected_version' => 1 )
		) );

		$this->assertSame( 'missing_expected_version', $missing->get_error_code() );
		$this->assertSame( 'edit_conflict', $stale->get_error_code() );
		$this->assertSame( 409, $stale->get_error_data()['status'] );
		$this->assertSame( 'active', $this->wpdb->document_row->status );
		$this->assertSame( 2, $this->wpdb->document_row->version );
	}

	public function test_destructive_bulk_actions_require_versions_and_preserve_newer_documents(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->document_row->version = 2;
		$controller = new DocumentsController();

		$missing = $controller->bulk_action( new KnowledgeDocumentsRestTestRequest(
			array(),
			array( 'action' => 'archive', 'ids' => array( 17 ) )
		) );
		$this->assertSame( 'missing_expected_versions', $missing->get_error_code() );

		$response = $controller->bulk_action( new KnowledgeDocumentsRestTestRequest(
			array(),
			array( 'action' => 'status', 'ids' => array( 17 ), 'status' => 'draft', 'versions' => array( 17 => 1 ) )
		) );

		$this->assertSame( 0, $response->data['processed'] );
		$this->assertSame( 'edit_conflict', $response->data['errors'][0]['code'] );
		$this->assertSame( 409, $response->data['errors'][0]['data']['status'] );
		$this->assertSame( 'active', $this->wpdb->document_row->status );
		$this->assertSame( 2, $this->wpdb->document_row->version );
	}

	public function test_revision_restore_requires_and_enforces_the_loaded_version(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->document_row->version = 2;
		$this->wpdb->revision_row = (object) array(
			'id' => 9, 'document_id' => 17, 'version' => 1, 'title' => 'Old', 'content' => 'Old content', 'metadata' => '{}',
		);
		$controller = new DocumentsController();

		$missing = $controller->restore_version( new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17, 'version' => 1 )
		) );
		$stale = $controller->restore_version( new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17, 'version' => 1 ),
			array( 'expected_version' => 1 )
		) );

		$this->assertSame( 'missing_expected_version', $missing->get_error_code() );
		$this->assertSame( 'edit_conflict', $stale->get_error_code() );
		$this->assertSame( 'Sensitive content', $this->wpdb->document_row->content );
		$this->assertSame( 2, $this->wpdb->document_row->version );
	}

	public function test_document_history_is_bounded_and_reports_partial_pages(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->session_total = 125;
		$this->wpdb->observation_total = 37;
		$this->wpdb->session_rows = array(
			(object) array(
				'id' => 101,
				'session_id' => 'session-101',
				'agent_type' => 'reviewer',
				'model' => 'test',
				'started_at' => '2026-07-10 10:00:00',
				'ended_at' => null,
				'summary' => '',
				'protocols_run' => '[]',
				'documents_modified' => '[17]',
				'findings' => '[]',
				'whats_next' => null,
				'user_id' => 1,
				'created_at' => '2026-07-10 10:00:00',
			),
		);
		$this->wpdb->observation_rows = array(
			(object) array( 'id' => 201, 'session_id' => 'session-101', 'status' => 'open' ),
		);
		$request = new KnowledgeDocumentsRestTestRequest( array(
			'id'                    => 17,
			'sessions_page'         => 2,
			'sessions_per_page'     => 25,
			'observations_page'     => 2,
			'observations_per_page' => 10,
		) );

		$response = ( new DocumentsController() )->get_item( $request );
		$history  = $response->data['history'];

		$this->assertSame( 2, $history['sessions']['page'] );
		$this->assertSame( 25, $history['sessions']['per_page'] );
		$this->assertSame( 125, $history['sessions']['total'] );
		$this->assertSame( 5, $history['sessions']['total_pages'] );
		$this->assertTrue( $history['sessions']['truncated'] );
		$this->assertSame( 37, $history['observations']['total'] );
		$this->assertSame( 4, $history['observations']['total_pages'] );
		$this->assertTrue( $history['observations']['truncated'] );
		$this->assertTrue( $history['observations']['session_scope_truncated'] );
		$this->assertNotEmpty( array_filter(
			$this->wpdb->result_queries,
			static function ( $query ) {
				return false !== strpos( $query, 'kl_sessions' ) && false !== strpos( $query, 'LIMIT 25 OFFSET 25' );
			}
		) );
		$this->assertNotEmpty( array_filter(
			$this->wpdb->result_queries,
			static function ( $query ) {
				return false !== strpos( $query, 'kl_observations' ) && false !== strpos( $query, 'LIMIT 10 OFFSET 10' );
			}
		) );
	}

	public function test_publish_compensates_when_document_link_write_fails(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->fail_document_link = true;
		$GLOBALS['_test_wp_insert_post_result'] = 501;
		$request = new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'expected_version' => 1, 'post_status' => 'draft', 'post_category' => array( 3 ) )
		);

		$result = ( new DocumentsController() )->publish_item( $request );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'document_link_failed', $result->get_error_code() );
		$this->assertSame( 500, $result->get_error_data()['status'] );
		$this->assertTrue( $result->get_error_data()['compensated'] );
		$this->assertSame( array( array( 'post_id' => 501, 'force' => true ) ), $GLOBALS['_test_deleted_posts'] );
		$this->assertArrayNotHasKey( 501, $GLOBALS['_test_knowledge_posts'] );
	}

	public function test_publish_requires_expected_version_before_taking_the_lock(): void {
		$this->wpdb->document_row = $this->editable_document();
		$request = new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'post_status' => 'draft' )
		);

		$result = ( new DocumentsController() )->publish_item( $request );

		$this->assertSame( 'missing_expected_version', $result->get_error_code() );
		$this->assertSame( 428, $result->get_error_data()['status'] );
		$this->assertFalse( $this->wpdb->publication_lock_held );
		$this->assertSame( 0, $this->wpdb->publication_lock_releases );
		$this->assertSame( array(), $GLOBALS['_test_knowledge_posts'] );
	}

	public function test_publish_rejects_a_stale_version_after_acquiring_the_lock(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->document_row->version = 2;
		$request = new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'expected_version' => 1, 'post_status' => 'publish', 'post_category' => array( 3 ) )
		);

		$result = ( new DocumentsController() )->publish_item( $request );

		$this->assertSame( 'edit_conflict', $result->get_error_code() );
		$this->assertSame( 1, $result->get_error_data()['expected_version'] );
		$this->assertSame( 2, $result->get_error_data()['current_version'] );
		$this->assertSame( array(), $GLOBALS['_test_knowledge_posts'] );
		$this->assertSame( 1, $this->wpdb->publication_lock_releases );
	}

	public function test_publish_uses_knowledge_tags_when_post_tags_are_absent(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->tag_rows = array(
			(object) array( 'id' => 4, 'title' => 'Security' ),
			(object) array( 'id' => 9, 'title' => 'Release' ),
		);
		$GLOBALS['_test_wp_insert_post_result'] = 501;

		$response = ( new DocumentsController() )->publish_item( new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'expected_version' => 1, 'post_status' => 'draft', 'post_category' => array( 3 ) )
		) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( array( 'Security', 'Release' ), $GLOBALS['_test_post_tags'][ 501 ] );
	}

	public function test_publish_explicit_empty_post_tags_clears_existing_wordpress_tags(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->document_row->wp_post_id = 88;
		$this->wpdb->tag_rows = array( (object) array( 'id' => 4, 'title' => 'Knowledge fallback must not apply' ) );
		$GLOBALS['_test_user_caps'] = array( 'edit_post' );
		$GLOBALS['_test_knowledge_posts'][ 88 ] = $this->published_post( 88 );
		$GLOBALS['_test_post_tags'][ 88 ] = array( 'old-tag' );

		$response = ( new DocumentsController() )->publish_item( new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array(
				'expected_version' => 1,
				'post_status'      => 'draft',
				'post_category'    => array( 3 ),
				'post_tags'        => array(),
			)
		) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( array(), $GLOBALS['_test_post_tags'][ 88 ] );
	}

	public function test_publish_create_removes_post_when_document_changes_after_post_write(): void {
		$this->wpdb->document_row = $this->editable_document();
		$GLOBALS['_test_wp_insert_post_result'] = 501;
		$GLOBALS['_test_after_wp_post_write'] = function () {
			unset( $GLOBALS['_test_after_wp_post_write'] );
			$this->wpdb->document_row->version = 2;
			$this->wpdb->document_row->content = 'Concurrent edit';
		};
		$request = new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'expected_version' => 1, 'post_status' => 'publish', 'post_category' => array( 3 ) )
		);

		$result = ( new DocumentsController() )->publish_item( $request );

		$this->assertSame( 'edit_conflict', $result->get_error_code() );
		$this->assertTrue( $result->get_error_data()['compensated'] );
		$this->assertSame( 'create', $result->get_error_data()['operation'] );
		$this->assertNull( $this->wpdb->document_row->wp_post_id );
		$this->assertArrayNotHasKey( 501, $GLOBALS['_test_knowledge_posts'] );
		$this->assertSame( 'Concurrent edit', $this->wpdb->document_row->content );
	}

	public function test_publish_update_restores_post_when_document_changes_after_post_write(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->document_row->wp_post_id = 88;
		$GLOBALS['_test_user_caps'] = array( 'edit_post' );
		$GLOBALS['_test_knowledge_posts'][ 88 ] = $this->published_post( 88 );
		$GLOBALS['_test_post_tags'][ 88 ] = array( 'old-tag' );
		$GLOBALS['_test_after_wp_post_write'] = function () {
			unset( $GLOBALS['_test_after_wp_post_write'] );
			$this->wpdb->document_row->version = 2;
			$this->wpdb->document_row->content = 'Concurrent edit';
		};
		$request = new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array(
				'expected_version' => 1,
				'post_status'      => 'publish',
				'post_title'       => 'Replacement title',
				'post_category'    => array( 3 ),
			)
		);

		$result = ( new DocumentsController() )->publish_item( $request );

		$this->assertSame( 'edit_conflict', $result->get_error_code() );
		$this->assertTrue( $result->get_error_data()['compensated'] );
		$this->assertSame( 'update', $result->get_error_data()['operation'] );
		$this->assertSame( 'Original title', $GLOBALS['_test_knowledge_posts'][ 88 ]->post_title );
		$this->assertSame( 'Original content', $GLOBALS['_test_knowledge_posts'][ 88 ]->post_content );
		$this->assertSame( array( 'old-tag' ), $GLOBALS['_test_post_tags'][ 88 ] );
		$this->assertSame( 'Concurrent edit', $this->wpdb->document_row->content );
	}

	public function test_stale_publish_reports_restore_api_failure_even_when_observed_state_matches(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->document_row->wp_post_id = 88;
		$GLOBALS['_test_user_caps'] = array( 'edit_post' );
		$GLOBALS['_test_knowledge_posts'][ 88 ] = $this->published_post( 88 );
		$GLOBALS['_test_post_tags'][ 88 ] = array( 'old-tag' );
		$GLOBALS['_test_wp_update_post_result'] = array(
			88,
			new WP_Error( 'restore_failed', 'Post restore failed.' ),
		);
		$GLOBALS['_test_after_wp_post_write'] = function () {
			unset( $GLOBALS['_test_after_wp_post_write'] );
			$GLOBALS['_test_knowledge_posts'][ 88 ] = $this->published_post( 88 );
			$this->wpdb->document_row->version = 2;
			$this->wpdb->document_row->content = 'Concurrent edit';
		};

		$result = ( new DocumentsController() )->publish_item( new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'expected_version' => 1, 'post_title' => 'Replacement title', 'post_category' => array( 3 ) )
		) );

		$this->assertSame( 'publication_partial_write', $result->get_error_code() );
		$this->assertFalse( $result->get_error_data()['compensated'] );
		$this->assertFalse( $result->get_error_data()['post_fields_restored'] );
		$this->assertSame( 'restore_failed', $result->get_error_data()['post_restore_error'] );
	}

	public function test_publish_create_unlinks_post_when_document_changes_after_link_write(): void {
		$this->wpdb->document_row = $this->editable_document();
		$GLOBALS['_test_wp_insert_post_result'] = 501;
		$GLOBALS['_test_after_document_link'] = function () {
			unset( $GLOBALS['_test_after_document_link'] );
			$this->wpdb->document_row->version = 2;
			$this->wpdb->document_row->content = 'Concurrent edit after link';
		};
		$request = new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'expected_version' => 1, 'post_status' => 'publish', 'post_category' => array( 3 ) )
		);

		$result = ( new DocumentsController() )->publish_item( $request );

		$this->assertSame( 'edit_conflict', $result->get_error_code() );
		$this->assertTrue( $result->get_error_data()['compensated'] );
		$this->assertTrue( $result->get_error_data()['unlinked'] );
		$this->assertTrue( $result->get_error_data()['post_deleted'] );
		$this->assertNull( $this->wpdb->document_row->wp_post_id );
		$this->assertArrayNotHasKey( 501, $GLOBALS['_test_knowledge_posts'] );
		$this->assertSame( 'Concurrent edit after link', $this->wpdb->document_row->content );
	}

	public function test_publish_reports_partial_write_when_link_state_cannot_be_verified(): void {
		$this->wpdb->document_row = $this->editable_document();
		$GLOBALS['_test_wp_insert_post_result'] = 501;
		$GLOBALS['_test_after_document_link'] = function () {
			unset( $GLOBALS['_test_after_document_link'] );
			$this->wpdb->document_row = null;
		};
		$request = new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'expected_version' => 1, 'post_status' => 'publish', 'post_category' => array( 3 ) )
		);

		$result = ( new DocumentsController() )->publish_item( $request );

		$this->assertSame( 'publication_partial_write', $result->get_error_code() );
		$this->assertFalse( $result->get_error_data()['compensated'] );
		$this->assertFalse( $result->get_error_data()['unlinked'] );
		$this->assertTrue( $result->get_error_data()['post_deleted'] );
	}

	public function test_publish_create_deletes_unlinked_post_when_tag_assignment_fails(): void {
		$this->wpdb->document_row = $this->editable_document();
		$GLOBALS['_test_wp_insert_post_result'] = 501;
		$GLOBALS['_test_wp_set_post_tags_result'] = new WP_Error( 'term_write_failed', 'Terms could not be written.' );
		$request = new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array(
				'expected_version' => 1,
				'post_status'   => 'publish',
				'post_category' => array( 3 ),
				'post_tags'     => array( 'alpha' ),
			)
		);

		$result = ( new DocumentsController() )->publish_item( $request );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'publication_tags_failed', $result->get_error_code() );
		$this->assertTrue( $result->get_error_data()['compensated'] );
		$this->assertSame( 'create', $result->get_error_data()['operation'] );
		$this->assertSame( 'term_write_failed', $result->get_error_data()['cause']['code'] );
		$this->assertFalse( $result->get_error_data()['state']['post_exists'] );
		$this->assertNull( $result->get_error_data()['state']['document_wp_post_id'] );
		$this->assertNull( $this->wpdb->document_row->wp_post_id );
		$this->assertArrayNotHasKey( 501, $GLOBALS['_test_knowledge_posts'] );
		$this->assertSame( array( array( 'post_id' => 501, 'force' => true ) ), $GLOBALS['_test_deleted_posts'] );
		$this->assertSame( 1, $this->wpdb->publication_lock_releases );
	}

	public function test_publish_update_restores_post_and_tags_when_tag_assignment_fails(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->document_row->wp_post_id = 88;
		$GLOBALS['_test_user_caps'] = array( 'edit_post' );
		$GLOBALS['_test_knowledge_posts'][ 88 ] = $this->published_post( 88 );
		$GLOBALS['_test_post_tags'][ 88 ] = array( 'old-tag' );
		$GLOBALS['_test_wp_set_post_tags_result'] = array(
			new WP_Error( 'term_write_failed', 'Terms could not be written.' ),
			array( 11 ),
		);
		$request = new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array(
				'expected_version' => 1,
				'post_status'   => 'publish',
				'post_title'    => 'Replacement title',
				'post_category' => array( 3 ),
				'post_tags'     => array( 'new-tag' ),
			)
		);

		$result = ( new DocumentsController() )->publish_item( $request );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'publication_tags_failed', $result->get_error_code() );
		$this->assertTrue( $result->get_error_data()['compensated'] );
		$this->assertSame( 'update', $result->get_error_data()['operation'] );
		$this->assertTrue( $result->get_error_data()['state']['content_restored'] );
		$this->assertTrue( $result->get_error_data()['state']['status_restored'] );
		$this->assertTrue( $result->get_error_data()['state']['tags_restored'] );
		$this->assertSame( 'Original content', $GLOBALS['_test_knowledge_posts'][ 88 ]->post_content );
		$this->assertSame( 'draft', $GLOBALS['_test_knowledge_posts'][ 88 ]->post_status );
		$this->assertSame( 'Original title', $GLOBALS['_test_knowledge_posts'][ 88 ]->post_title );
		$this->assertSame( array( 9 ), $GLOBALS['_test_knowledge_posts'][ 88 ]->post_category );
		$this->assertSame( array( 'old-tag' ), $GLOBALS['_test_post_tags'][ 88 ] );
	}

	public function test_publish_update_reports_partial_write_when_post_restore_fails(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->document_row->wp_post_id = 88;
		$GLOBALS['_test_user_caps'] = array( 'edit_post' );
		$GLOBALS['_test_knowledge_posts'][ 88 ] = $this->published_post( 88 );
		$GLOBALS['_test_post_tags'][ 88 ] = array( 'old-tag' );
		$GLOBALS['_test_wp_update_post_result'] = array(
			88,
			new WP_Error( 'restore_failed', 'Post restore failed.' ),
		);
		$GLOBALS['_test_wp_set_post_tags_result'] = array(
			false,
			array( 11 ),
		);
		$request = new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array(
				'expected_version' => 1,
				'post_status'   => 'publish',
				'post_category' => array( 3 ),
				'post_tags'     => array( 'new-tag' ),
			)
		);

		$result = ( new DocumentsController() )->publish_item( $request );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'publication_partial_write', $result->get_error_code() );
		$this->assertFalse( $result->get_error_data()['compensated'] );
		$this->assertSame( 'wp_set_post_tags_failed', $result->get_error_data()['cause']['code'] );
		$this->assertTrue( $result->get_error_data()['state']['post_exists'] );
		$this->assertFalse( $result->get_error_data()['state']['content_restored'] );
		$this->assertFalse( $result->get_error_data()['state']['status_restored'] );
		$this->assertTrue( $result->get_error_data()['state']['tags_restored'] );
		$this->assertSame( array( 'old-tag' ), $GLOBALS['_test_post_tags'][ 88 ] );
	}

	public function test_publish_links_new_post_before_reporting_success(): void {
		$this->wpdb->document_row = $this->editable_document();
		$GLOBALS['_test_wp_insert_post_result'] = 501;
		$GLOBALS['wp_test_permalinks'][ 501 ] = 'https://example.test/published-document/';
		$request = new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'expected_version' => 1, 'post_status' => 'publish', 'post_category' => array( 3 ) )
		);

		$response = ( new DocumentsController() )->publish_item( $request );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 501, $response->data['post_id'] );
		$this->assertFalse( $response->data['is_update'] );
		$this->assertSame( 501, $this->wpdb->document_row->wp_post_id );
		$this->assertSame( array(), $GLOBALS['_test_deleted_posts'] );
		$this->assertSame( 1, $this->wpdb->publication_lock_releases );
	}

	public function test_concurrent_first_publish_is_rejected_before_creating_a_second_post(): void {
		$this->wpdb->document_row = $this->editable_document();
		$request = new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'expected_version' => 1, 'post_status' => 'draft', 'post_category' => array( 3 ) )
		);
		$controller = new DocumentsController();
		$GLOBALS['_test_wp_insert_post_result'] = function () use ( $controller, $request ) {
			$GLOBALS['_test_concurrent_publish_result'] = $controller->publish_item( $request );
			return 501;
		};

		$first = $controller->publish_item( $request );
		$second = $GLOBALS['_test_concurrent_publish_result'];

		$this->assertInstanceOf( WP_REST_Response::class, $first );
		$this->assertSame( 'publication_in_progress', $second->get_error_code() );
		$this->assertSame( 409, $second->get_error_data()['status'] );
		$this->assertSame( 501, $this->wpdb->document_row->wp_post_id );
		$this->assertCount( 1, $GLOBALS['_test_knowledge_posts'] );
		$this->assertSame( 1, $this->wpdb->publication_lock_releases );
	}

	public function test_publish_fails_closed_on_non_error_update_failure(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->document_row->wp_post_id = 88;
		$GLOBALS['_test_user_caps'] = array( 'edit_post' );
		$GLOBALS['_test_knowledge_posts'][ 88 ] = $this->published_post( 88 );
		$GLOBALS['_test_wp_update_post_result'] = 0;
		$request = new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'expected_version' => 1, 'post_status' => 'publish', 'post_category' => array( 3 ) )
		);

		$result = ( new DocumentsController() )->publish_item( $request );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'post_update_failed', $result->get_error_code() );
		$this->assertSame( 500, $result->get_error_data()['status'] );
		$this->assertSame( array(), $GLOBALS['_test_deleted_posts'] );
	}

	public function test_publish_does_not_recreate_a_missing_linked_post(): void {
		$this->wpdb->document_row = $this->editable_document();
		$this->wpdb->document_row->wp_post_id = 88;
		$request = new KnowledgeDocumentsRestTestRequest(
			array( 'id' => 17 ),
			array( 'expected_version' => 1, 'post_status' => 'publish', 'post_category' => array( 3 ) )
		);

		$result = ( new DocumentsController() )->publish_item( $request );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'linked_post_not_found', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( array(), $GLOBALS['_test_knowledge_posts'] );
	}

	private function protected_document() {
		return (object) array(
			'id'         => 17,
			'slug'       => 'protected-system-document',
			'doc_type'   => 'config',
			'title'      => 'Protected System Document',
			'content'    => 'Sensitive content',
			'excerpt'    => '',
			'status'     => 'active',
			'source'     => 'plugin',
			'version'    => 1,
			'locked'     => 1,
			'metadata'   => '{}',
			'author_id'  => 0,
			'parent_id'  => null,
			'wp_post_id' => null,
			'created_at' => '2026-01-01 00:00:00',
			'updated_at' => '2026-01-01 00:00:00',
		);
	}

	private function editable_document() {
		$document = $this->protected_document();
		$document->locked = 0;
		return $document;
	}

	private function published_post( $post_id ) {
		return (object) array(
			'ID'            => $post_id,
			'post_title'    => 'Original title',
			'post_content'  => 'Original content',
			'post_excerpt'  => 'Original excerpt',
			'post_name'     => 'original-title',
			'post_status'   => 'draft',
			'post_author'   => 7,
			'post_category' => array( 9 ),
		);
	}
}
