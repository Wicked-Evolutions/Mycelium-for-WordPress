<?php
/**
 * Approval abilities reject malformed decisions before storage.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
use PHPUnit\Framework\TestCase;

#[RunClassInSeparateProcess]
#[PreserveGlobalState( false )]
final class ApprovalDecisionValidationTest extends TestCase {

	protected function setUp(): void {
		global $_wp_registered_abilities, $_wp_test_action_callbacks;

		$_wp_registered_abilities  = array();
		$_wp_test_action_callbacks = array();
		unset( $GLOBALS['wpdb'] );

		require_once dirname( __DIR__, 2 ) . '/includes/abilities/approvals-abilities.php';
		do_action( 'wp_abilities_api_init' );
	}

	public function test_grant_and_respond_schemas_constrain_decisions(): void {
		global $_wp_registered_abilities;

		foreach ( array( 'mycelium/approvals-grant', 'mycelium/approvals-respond' ) as $name ) {
			$this->assertSame(
				array( 'allow', 'deny' ),
				$_wp_registered_abilities[ $name ]['input_schema']['properties']['decision']['enum']
			);
		}
	}

	public function test_grant_and_respond_callbacks_reject_unknown_decisions(): void {
		global $_wp_registered_abilities;

		foreach ( array( 'mycelium/approvals-grant', 'mycelium/approvals-respond' ) as $name ) {
			$callback = $_wp_registered_abilities[ $name ]['execute_callback'];
			foreach ( array( 'block', 'denied', 'ALLOW', '', null, true ) as $invalid ) {
				$result = $callback(
					array(
						'agent_slug' => 'agent-x',
						'ability'    => 'content/update',
						'decision'   => $invalid,
					)
				);

				$this->assertTrue( is_wp_error( $result ), $name . ' must reject malformed decisions.' );
				$this->assertSame( 'mycelium_invalid_approval_decision', $result->get_error_code() );
			}
		}
	}

	public function test_list_callback_propagates_grant_store_read_errors_at_the_top_level(): void {
		global $_wp_registered_abilities;

		$GLOBALS['wpdb'] = new class() {
			public $prefix = 'wp_';
			public $last_error = '';

			public function prepare( $query, ...$args ) {
				return $query;
			}

			public function get_results( $query ) {
				$this->last_error = 'Forced approval store read failure.';
				return false;
			}
		};

		$callback = $_wp_registered_abilities['mycelium/approvals-list']['execute_callback'];
		$result   = $callback( array( 'agent_slug' => 'agent-x' ) );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'mycelium_approval_store_unreadable', $result->get_error_code() );
		$this->assertSame( array( 'operation' => 'list_grants' ), $result->get_error_data() );
	}

	public function test_grant_and_respond_callbacks_propagate_create_and_update_failures(): void {
		global $_wp_registered_abilities;

		foreach ( array( 'mycelium/approvals-grant', 'mycelium/approvals-respond' ) as $name ) {
			$callback = $_wp_registered_abilities[ $name ]['execute_callback'];

			$wpdb                           = $this->approval_store_wpdb();
			$wpdb->fail_document_insert     = true;
			$GLOBALS['wpdb']                = $wpdb;
			$create_failure                  = $callback( array(
				'agent_slug' => 'agent-x',
				'ability'    => 'content/update',
				'decision'   => 'allow',
			) );

			$this->assertTrue( is_wp_error( $create_failure ), $name . ' must expose create failures.' );
			$this->assertSame( 'db_insert_error', $create_failure->get_error_code() );

			$wpdb            = $this->approval_store_wpdb();
			$GLOBALS['wpdb'] = $wpdb;
			$seed            = ( new \WickedEvolutions\Mycelium\Loop\GrantStore() )->grant( 'agent-x', 'content/update', 'allow' );
			$this->assertFalse( is_wp_error( $seed ) );
			$wpdb->fail_document_update = true;
			$update_failure              = $callback( array(
				'agent_slug' => 'agent-x',
				'ability'    => 'content/update',
				'decision'   => 'deny',
			) );

			$this->assertTrue( is_wp_error( $update_failure ), $name . ' must expose update failures.' );
			$this->assertSame( 'db_update_error', $update_failure->get_error_code() );
		}
	}

	public function test_grant_and_respond_callbacks_propagate_lookup_failures(): void {
		global $_wp_registered_abilities;

		foreach ( array( 'mycelium/approvals-grant', 'mycelium/approvals-respond' ) as $name ) {
			$wpdb                     = $this->approval_store_wpdb();
			$wpdb->fail_document_read = true;
			$GLOBALS['wpdb']          = $wpdb;

			$result = $_wp_registered_abilities[ $name ]['execute_callback']( array(
				'agent_slug' => 'agent-x',
				'ability'    => 'content/update',
				'decision'   => 'allow',
			) );

			$this->assertTrue( is_wp_error( $result ) );
			$this->assertSame( 'mycelium_approval_store_unreadable', $result->get_error_code() );
			$this->assertSame( array( 'operation' => 'find_grant_for_write' ), $result->get_error_data() );
		}
	}

	public function test_revoke_distinguishes_unavailable_not_found_and_persistence_failure(): void {
		global $_wp_registered_abilities;

		$store = new \WickedEvolutions\Mycelium\Loop\GrantStore();
		$this->assertNull( $store->revoke( 'agent-x', 'content/update' ) );

		$wpdb            = $this->approval_store_wpdb();
		$GLOBALS['wpdb'] = $wpdb;
		$this->assertFalse( ( new \WickedEvolutions\Mycelium\Loop\GrantStore() )->revoke( 'agent-x', 'content/update' ) );
		$wpdb->fail_document_read = true;
		$read_failure             = ( new \WickedEvolutions\Mycelium\Loop\GrantStore() )->revoke( 'agent-x', 'content/update' );
		$this->assertTrue( is_wp_error( $read_failure ) );
		$this->assertSame( 'mycelium_approval_store_unreadable', $read_failure->get_error_code() );
		$this->assertSame( array( 'operation' => 'find_grant_for_revoke' ), $read_failure->get_error_data() );

		$wpdb                      = $this->approval_store_wpdb();
		$GLOBALS['wpdb']           = $wpdb;
		$seed = ( new \WickedEvolutions\Mycelium\Loop\GrantStore() )->grant( 'agent-x', 'content/update', 'allow' );
		$this->assertFalse( is_wp_error( $seed ) );
		$wpdb->fail_document_update = true;
		$callback                    = $_wp_registered_abilities['mycelium/approvals-revoke']['execute_callback'];
		$result                      = $callback( array( 'agent_slug' => 'agent-x', 'ability' => 'content/update' ) );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'db_archive_error', $result->get_error_code() );
	}

	private function approval_store_wpdb() {
		return new class() {
			public $prefix = 'wp_';
			public $insert_id = 0;
			public $last_error = '';
			public $fail_document_insert = false;
			public $fail_document_update = false;
			public $fail_document_read = false;
			private $rows = array();
			private $next_id = 1;

			public function prepare( $query, ...$args ) {
				if ( 1 === count( $args ) && is_array( $args[0] ) ) {
					$args = $args[0];
				}
				$i = 0;
				return preg_replace_callback( '/%[dsif]|%i/', function ( $match ) use ( &$i, $args ) {
					$value = $args[ $i ] ?? '';
					$i++;
					if ( '%d' === $match[0] ) {
						return (string) (int) $value;
					}
					return "'" . str_replace( "'", "''", (string) $value ) . "'";
				}, $query );
			}

			public function insert( $table, $data ) {
				if ( false !== strpos( $table, 'kl_revisions' ) ) {
					$this->insert_id = $this->next_id++;
					return 1;
				}
				if ( $this->fail_document_insert ) {
					$this->last_error = 'forced document insert failure';
					return false;
				}
				$id                = $this->next_id++;
				$data['id']        = $id;
				$this->rows[ $id ] = $data;
				$this->insert_id   = $id;
				return 1;
			}

			public function update( $table, $data, $where ) {
				if ( $this->fail_document_update ) {
					$this->last_error = 'forced document update failure';
					return false;
				}
				$id = (int) ( $where['id'] ?? 0 );
				if ( ! isset( $this->rows[ $id ] ) ) {
					return 0;
				}
				if ( isset( $where['version'] ) && (int) $this->rows[ $id ]['version'] !== (int) $where['version'] ) {
					return 0;
				}
				$this->rows[ $id ] = array_merge( $this->rows[ $id ], $data );
				return 1;
			}

			public function get_row( $query ) {
				if ( $this->fail_document_read && false !== strpos( $query, 'kl_documents' ) ) {
					$this->last_error = 'forced document read failure';
					return null;
				}
				if ( preg_match( "/WHERE id = '?(\\d+)'?/", $query, $matches ) ) {
					$id = (int) $matches[1];
					return isset( $this->rows[ $id ] ) ? (object) $this->rows[ $id ] : null;
				}
				if ( preg_match( "/doc_type = '([^']*)' AND slug = '([^']*)'/", $query, $matches ) ) {
					foreach ( $this->rows as $row ) {
						if ( $row['doc_type'] === $matches[1] && $row['slug'] === $matches[2] ) {
							return (object) $row;
						}
					}
				}
				return null;
			}

			public function get_results( $query ) {
				return array();
			}

			public function get_var( $query ) {
				return 0;
			}

			public function get_col( $query ) {
				return array();
			}

			public function query( $query ) {
				return 1;
			}
		};
	}
}
