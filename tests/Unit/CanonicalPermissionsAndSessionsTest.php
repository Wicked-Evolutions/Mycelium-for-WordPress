<?php
/**
 * Issue #50 regression coverage for canonical override and session ID storage.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\AbilitiesForAI\Knowledge\REST\SessionsController;
use WickedEvolutions\AbilitiesForAI\Knowledge\Session;
use WickedEvolutions\Mycelium\Core\Module;
use WickedEvolutions\Mycelium\Core\ModuleRegistry;
use WickedEvolutions\Mycelium\Core\PermissionStore;

if ( ! class_exists( 'WP_REST_Controller' ) ) {
	class WP_REST_Controller {}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		public $data;
		public $headers = array();

		public function __construct( $data = null ) {
			$this->data = $data;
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

final class CanonicalPermissionsAndSessionsTest extends TestCase {

	private $previous_wpdb;

	protected function setUp(): void {
		global $wpdb;
		$GLOBALS['_wp_options_store'] = array();
		unset( $GLOBALS['_wp_test_is_multisite'] );
		$this->previous_wpdb   = $wpdb ?? null;
		$wpdb                  = new CanonicalSessionsWpdbDouble();
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->previous_wpdb;
	}

	public function test_read_collapses_aliases_and_conflicts_deny_by_default(): void {
		update_option( PermissionStore::OPTION, array(
			'skills'     => array( 'read' => true, 'write' => true, 'delete' => false ),
			'_overrides' => array(
				'mycelium/skills/create' => true,
				'mycelium/skills-create' => false,
			),
		) );

		$store     = $this->permission_store();
		$overrides = $store->resolved()['_overrides'];

		$this->assertSame( array( 'mycelium/skills-create' => false ), $overrides );
		$this->assertFalse( $store->is_ability_enabled( 'mycelium/skills/create', 'skills', 'write' ) );

		$this->assertTrue( $store->update_option( $store->patch_permissions( get_option( PermissionStore::OPTION ), array() ) ) );
		$this->assertSame(
			array( 'mycelium/skills-create' => false ),
			get_option( PermissionStore::OPTION )['_overrides']
		);
	}

	public function test_legacy_only_override_is_canonical_after_save_without_coexisting_aliases(): void {
		$store = $this->permission_store();
		$raw   = array(
			'skills'     => array( 'read' => true, 'write' => true, 'delete' => false ),
			'_overrides' => array( 'mycelium/skills/create' => false ),
		);

		$saved = $store->patch_permissions( $raw, array() );
		$this->assertTrue( $store->update_option( $saved ) );
		$this->assertSame(
			array( 'mycelium/skills-create' => false ),
			get_option( PermissionStore::OPTION )['_overrides']
		);
		$this->assertFalse( $store->is_ability_enabled( 'mycelium/skills-create', 'skills', 'write' ) );
	}

	public function test_malformed_alias_values_cannot_be_rewritten_into_an_allow(): void {
		$store = $this->permission_store();
		$raw = array(
				'_overrides' => array(
					'mycelium/skills/create' => 'false',
					'mycelium/skills-create' => '1',
				),
		);
		$saved = $store->patch_permissions( $raw, array() );

		$this->assertSame( $raw, $saved );
		$this->assertFalse( $store->update_option( $saved ) );
	}

	public function test_log_and_rest_update_store_unique_positive_document_ids(): void {
		global $wpdb;
		$logged = Session::log( array(
			'session_id'         => 'canonical-session',
			'documents_modified' => array( 9, '9', 0, '0', -3, 'bad', true, 4, 4.5 ),
		) );

		$this->assertNotInstanceOf( WP_Error::class, $logged );
		$this->assertSame( '[9,4]', $wpdb->session_rows[0]->documents_modified );

		$request = new CanonicalSessionsRequest( 1, array(
			'documents_modified' => array( '12', 12, -1, '0', 'not-an-id', 7 ),
		) );
		$response = ( new SessionsController() )->update_item( $request );

		$this->assertSame( '[12,7]', $wpdb->session_rows[0]->documents_modified );
		$this->assertSame( array( 12, 7 ), $response->data['documents_modified'] );
	}

	public function test_document_filter_matches_numeric_and_legacy_string_rows_with_bounded_queries(): void {
		global $wpdb;
		$wpdb->session_rows = array(
			$this->session_row( 1, 'numeric-session', '[42]' ),
			$this->session_row( 2, 'legacy-session', '["42"]' ),
		);

		$result = Session::list_sessions( array( 'document_id' => 42, 'per_page' => 2, 'page' => 1 ) );
		$queries = $wpdb->session_queries;

		$this->assertCount( 2, $queries, 'A document history page performs one count and one bounded item query.' );
		$this->assertStringContainsString( "JSON_CONTAINS(documents_modified, '42')", $queries[0] );
		$this->assertStringContainsString( "JSON_CONTAINS(documents_modified, JSON_QUOTE('42'))", $queries[0] );
		$this->assertStringContainsString( 'LIMIT 2 OFFSET 0', $queries[1] );
		$this->assertCount( 2, $result['items'] );
		$this->assertSame( array( 42 ), $result['items'][0]->documents_modified );
		$this->assertSame( array( 42 ), $result['items'][1]->documents_modified );
	}

	public function test_invalid_document_filter_fails_closed_and_page_size_stays_bounded(): void {
		global $wpdb;
		Session::list_sessions( array( 'document_id' => 0, 'per_page' => 1000, 'page' => 0 ) );

		$this->assertCount( 2, $wpdb->session_queries );
		$this->assertStringContainsString( 'WHERE 1=1 AND 1=0', $wpdb->session_queries[0] );
		$this->assertStringContainsString( 'LIMIT 300 OFFSET 0', $wpdb->session_queries[1] );
	}

	public function test_document_id_normalization_rejects_overflow_without_casting(): void {
		$this->assertSame(
			array( 42 ),
			Session::normalize_documents_modified( array( '42', '00042', '999999999999999999999999999999' ) )
		);
	}

	private function permission_store(): PermissionStore {
		$registry = new ModuleRegistry();
		$registry->register( new Module( 'skills', array( 'categories' => array( 'skills' ), 'detection' => null ) ) );
		return new PermissionStore( $registry );
	}

	private function session_row( int $id, string $session_id, string $documents_modified ): object {
		return (object) array(
			'id'                 => $id,
			'session_id'         => $session_id,
			'agent_type'         => 'reviewer',
			'model'              => 'test',
			'started_at'         => '2026-07-12 10:00:00',
			'ended_at'           => null,
			'summary'            => '',
			'protocols_run'      => '[]',
			'documents_modified' => $documents_modified,
			'findings'           => '[]',
			'whats_next'         => null,
			'user_id'            => 1,
			'created_at'         => '2026-07-12 10:00:00',
		);
	}
}

final class CanonicalSessionsRequest {
	private $id;
	private $json;

	public function __construct( int $id, array $json ) {
		$this->id   = $id;
		$this->json = $json;
	}

	public function get_param( $name ) {
		return 'id' === $name ? $this->id : null;
	}

	public function get_json_params() {
		return $this->json;
	}
}

final class CanonicalSessionsWpdbDouble {
	public $prefix = 'wp_';
	public $last_error = '';
	public $session_rows = array();
	public $session_queries = array();

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$index = 0;
		return preg_replace_callback(
			'/%[dsif]|%i/',
			static function ( $match ) use ( &$index, $args ) {
				$value = $args[ $index++ ] ?? '';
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

	public function get_row( $query ) {
		foreach ( $this->session_rows as $row ) {
			if ( preg_match( '/WHERE id = (\d+)/', $query, $matches ) && (int) $row->id === (int) $matches[1] ) {
				return clone $row;
			}
			if ( preg_match( "/WHERE session_id = '([^']+)'/", $query, $matches ) && $row->session_id === $matches[1] ) {
				return clone $row;
			}
		}
		return null;
	}

	public function get_var( $query ) {
		$this->session_queries[] = $query;
		return count( $this->matching_rows( $query ) );
	}

	public function get_results( $query ) {
		$this->session_queries[] = $query;
		$rows = $this->matching_rows( $query );
		if ( preg_match( '/LIMIT (\d+) OFFSET (\d+)/', $query, $matches ) ) {
			$rows = array_slice( $rows, (int) $matches[2], (int) $matches[1] );
		}
		return array_map( static function ( $row ) {
			return clone $row;
		}, $rows );
	}

	private function matching_rows( $query ): array {
		if ( false !== strpos( $query, '1=0' ) ) {
			return array();
		}
		$document_id = null;
		if ( preg_match( "/JSON_CONTAINS\(documents_modified, '(\d+)'\)/", $query, $matches ) ) {
			$document_id = (int) $matches[1];
		}
		return array_values( array_filter( $this->session_rows, static function ( $row ) use ( $document_id ) {
			if ( null === $document_id ) {
				return true;
			}
			$ids = json_decode( $row->documents_modified, true );
			foreach ( is_array( $ids ) ? $ids : array() as $id ) {
				if ( (string) $id === (string) $document_id ) {
					return true;
				}
			}
			return false;
		} ) );
	}

	public function insert( $table, $data ) {
		$data['id'] = count( $this->session_rows ) + 1;
		$this->session_rows[] = (object) $data;
		return 1;
	}

	public function update( $table, $data, $where ) {
		foreach ( $this->session_rows as $index => $row ) {
			if ( $row->session_id === ( $where['session_id'] ?? '' ) ) {
				$this->session_rows[ $index ] = (object) array_merge( (array) $row, $data );
				return 1;
			}
		}
		return 0;
	}
}
