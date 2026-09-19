<?php
/**
 * Focused regression tests for PermissionStore's expected-state admin write.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Core\Module;
use WickedEvolutions\Mycelium\Core\ModuleRegistry;
use WickedEvolutions\Mycelium\Core\PermissionStore;

class PermissionConditionalSaveWpdb {
	public $options = 'wp_options';
	public $sitemeta = 'wp_sitemeta';
	public $site_rows = array();
	public $network_rows = array();
	public $prepared = array();
	public $query_calls = array();
	public $before_update;
	public $fail_reads = false;
	public $fail_writes = false;
	public $empty_read_error = false;
	public $match_read_error = false;
	public $last_error = '';
	private $last_args = array();

	public function prepare( $query, ...$args ) {
		$this->prepared[] = array( $query, $args );
		$this->last_args  = $args;
		return $query;
	}

	public function get_results( $query, $output = null ) {
		if ( $this->fail_reads ) {
			$this->last_error = 'SELECT command denied';
			return false;
		}
		if ( $this->empty_read_error ) {
			$this->last_error = 'SELECT command denied';
			return array();
		}
		$this->last_error = '';
		if ( false !== strpos( $query, $this->sitemeta ) ) {
			$network_id = (int) ( $this->last_args[0] ?? 0 );
			return array_values( array_map( static function ( $row ) {
				$result = array( 'meta_id' => $row['id'], 'site_id' => $row['site_id'] ?? $row['network_id'], 'meta_value' => $row['raw'] );
				if ( ! empty( $row['unexpected_shape'] ) ) {
					$result['unexpected'] = true;
				}
				return $result;
			}, array_filter( $this->network_rows, static function ( $row ) use ( $network_id ) {
				return $network_id === $row['network_id'];
			} ) ) );
		}
		return array_values( array_map( static function ( $row ) {
			return array( 'option_id' => $row['id'], 'option_value' => $row['raw'], 'autoload' => $row['autoload'] ?? 'yes' );
		}, $this->site_rows ) );
	}

	public function query( $query ) {
		$this->query_calls[] = $query;
		$this->last_error = '';
		if ( $this->fail_writes ) {
			$this->last_error = 'UPDATE command denied';
			return false;
		}
		if ( 0 === strpos( $query, 'INSERT INTO ' ) ) {
			foreach ( $this->site_rows as $row ) {
				if ( PermissionStore::OPTION === ( $this->last_args[0] ?? null ) ) {
					$this->last_error = "Duplicate entry 'mycelium_permissions' for key 'option_name'";
					return false;
				}
			}
			$this->site_rows[] = array(
				'id'       => empty( $this->site_rows ) ? 1 : max( array_column( $this->site_rows, 'id' ) ) + 1,
				'raw'      => $this->last_args[1],
				'autoload' => $this->last_args[2],
			);
			return 1;
		}
		if ( is_callable( $this->before_update ) ) {
			$callback = $this->before_update;
			$this->before_update = null;
			$callback( $this );
		}
		if ( false !== strpos( $query, $this->sitemeta ) ) {
			list( $next, $id, $network_id, $_key, $expected ) = $this->last_args;
			foreach ( $this->network_rows as &$row ) {
				if ( $id === $row['id'] && $network_id === $row['network_id'] && $expected === $row['raw'] ) {
					$row['raw'] = $next;
					return 1;
				}
			}
			return 0;
		}
		list( $next, $id, $_key, $expected ) = $this->last_args;
		foreach ( $this->site_rows as &$row ) {
			if ( $id === $row['id'] && $expected === $row['raw'] ) {
				$row['raw'] = $next;
				return 1;
			}
		}
		return 0;
	}

	public function get_var( $query ) {
		if ( $this->match_read_error ) {
			$this->last_error = 'SELECT command denied';
			return null;
		}
		$this->last_error = '';
		if ( false !== strpos( $query, $this->sitemeta ) ) {
			list( $id, $network_id, $_key, $expected ) = $this->last_args;
			foreach ( $this->network_rows as $row ) {
				if ( $id === $row['id'] && $network_id === $row['network_id'] && $expected === $row['raw'] ) {
					return '1';
				}
			}
			return null;
		}
		list( $id, $_key, $expected ) = $this->last_args;
		foreach ( $this->site_rows as $row ) {
			if ( $id === $row['id'] && $expected === $row['raw'] ) {
				return '1';
			}
		}
		return null;
	}
}

class PermissionConditionalSaveTest extends TestCase {
	protected function setUp(): void {
		global $_wp_options_store;
		$_wp_options_store = array();
		$GLOBALS['_wp_test_cache_deletes'] = array();
		$GLOBALS['_wp_test_action_callbacks'] = array();
		$GLOBALS['_wp_test_filter_callbacks'] = array();
		unset( $GLOBALS['wpdb'], $GLOBALS['_wp_test_is_multisite'], $GLOBALS['wp_test_current_network_id'], $GLOBALS['wp_test_current_blog_id'], $GLOBALS['_wp_test_stale_option_cache'], $GLOBALS['_wp_test_fail_add_option'] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['_wp_test_action_callbacks'] );
		unset( $GLOBALS['wpdb'], $GLOBALS['_wp_test_is_multisite'], $GLOBALS['wp_test_current_network_id'], $GLOBALS['wp_test_current_blog_id'], $GLOBALS['_wp_test_stale_option_cache'], $GLOBALS['_wp_test_fail_add_option'], $GLOBALS['_wp_test_filter_callbacks'] );
		parent::tearDown();
	}

	private function store(): PermissionStore {
		$registry = new ModuleRegistry();
		$registry->register( new Module( 'content', array( 'categories' => array( 'content' ), 'detection' => null ) ) );
		$registry->register( new Module( 'crm', array( 'categories' => array( 'crm' ), 'detection' => null ) ) );
		return new PermissionStore( $registry );
	}

	private function state( bool $content_write = true, bool $crm_write = true, array $overrides = array() ): array {
		$state = array(
			'content' => array( 'read' => true, 'write' => $content_write, 'delete' => false ),
			'crm'     => array( 'read' => true, 'write' => $crm_write, 'delete' => false ),
		);
		if ( $overrides ) {
			$state['_overrides'] = $overrides;
		}
		return $state;
	}

	private function local_db( array $state, int $id = 11 ): PermissionConditionalSaveWpdb {
		$db = new PermissionConditionalSaveWpdb();
		$db->site_rows[] = array( 'id' => $id, 'raw' => maybe_serialize( $state ), 'autoload' => 'yes' );
		$GLOBALS['wpdb'] = $db;
		return $db;
	}

	public function test_interleaved_module_and_ability_denial_conflicts_and_survives(): void {
		$db       = $this->local_db( $this->state() );
		$store    = $this->store();
		$snapshot = $store->conditional_snapshot();
		$proposed = $store->patch_permissions( $snapshot['state'], array( 'content' => array( 'read' => '1' ) ) );
		$winner   = $this->state( true, false, array( 'content/update-post' => false ) );
		$db->before_update = static function ( $database ) use ( $winner ): void {
			$database->site_rows[0]['raw'] = maybe_serialize( $winner );
		};

		$result = $store->conditional_update_option( $snapshot, $proposed );

		$this->assertSame( array( 'ok' => false, 'code' => 'conflict' ), $result );
		$this->assertSame( $winner, maybe_unserialize( $db->site_rows[0]['raw'] ) );
		$this->assertStringContainsString( 'BINARY option_value = BINARY', $db->query_calls[0] );
	}

	public function test_snapshot_uses_database_bytes_not_a_stale_option_cache_and_invalidates_wp_caches(): void {
		$db = $this->local_db( $this->state( false ) );
		$GLOBALS['_wp_test_stale_option_cache'][ PermissionStore::OPTION ] = $this->state( true );
		$store = $this->store();

		$snapshot = $store->conditional_snapshot();
		$result   = $store->conditional_update_option( $snapshot, $this->state( true ) );

		$this->assertFalse( $snapshot['display']['content']['write'] );
		$this->assertSame( array( 'ok' => true, 'code' => 'saved' ), $result );
		$this->assertSame(
			array(
				array( PermissionStore::OPTION, 'options' ),
				array( 'alloptions', 'options' ),
				array( 'notoptions', 'options' ),
			),
			$GLOBALS['_wp_test_cache_deletes']
		);
		$this->assertSame( $this->state( true ), maybe_unserialize( $db->site_rows[0]['raw'] ) );
	}

	public function test_unchanged_value_verifies_the_exact_snapshot_without_a_write(): void {
		$db = $this->local_db( $this->state() );
		$store = $this->store();
		$snapshot = $store->conditional_snapshot();

		$this->assertSame( array( 'ok' => true, 'code' => 'unchanged' ), $store->conditional_update_option( $snapshot, $this->state() ) );
		$this->assertSame( array(), $db->query_calls );
		$this->assertNotEmpty( $db->prepared );
		$this->assertSame(
			array(
				array( PermissionStore::OPTION, 'options' ),
				array( 'alloptions', 'options' ),
				array( 'notoptions', 'options' ),
			),
			$GLOBALS['_wp_test_cache_deletes']
		);
	}

	public function test_unchanged_value_reports_a_database_read_error_instead_of_a_conflict(): void {
		$db = $this->local_db( $this->state() );
		$db->match_read_error = true;
		$store = $this->store();

		$this->assertSame( array( 'ok' => false, 'code' => 'storage_read_failed' ), $store->conditional_update_option( $store->conditional_snapshot(), $this->state() ) );
		$this->assertSame( array(), $db->query_calls );
	}

	public function test_site_snapshot_rejects_a_changed_blog_or_options_table_before_noop_and_initialization(): void {
		$db = $this->local_db( $this->state() );
		$store = $this->store();
		$snapshot = $store->conditional_snapshot();
		$GLOBALS['wp_test_current_blog_id'] = 2;
		$this->assertSame( array( 'ok' => false, 'code' => 'conflict' ), $store->conditional_update_option( $snapshot, $this->state() ) );
		$this->assertSame( array(), $db->query_calls );

		$GLOBALS['wp_test_current_blog_id'] = 1;
		$db->site_rows = array();
		$absent = $store->conditional_snapshot();
		$db->options = 'wp_2_options';
		$this->assertSame( array( 'ok' => false, 'code' => 'conflict' ), $store->conditional_update_option( $absent, $this->state() ) );
		$this->assertArrayNotHasKey( PermissionStore::OPTION, $GLOBALS['_wp_options_store'] );
	}

	public function test_pre_update_hook_cannot_apply_a_snapshot_to_a_switched_site_table(): void {
		$db = $this->local_db( $this->state() );
		$store = $this->store();
		$snapshot = $store->conditional_snapshot();
		add_action( 'update_option', static function () use ( $db ): void {
			$db->options = 'wp_2_options';
			$GLOBALS['wp_test_current_blog_id'] = 2;
		} );

		$this->assertSame( array( 'ok' => false, 'code' => 'conflict' ), $store->conditional_update_option( $snapshot, $this->state( false ) ) );
		$this->assertSame( $this->state(), maybe_unserialize( $db->site_rows[0]['raw'] ) );
		$this->assertSame( array(), $db->query_calls );
	}

	public function test_legacy_boolean_state_is_normalized_on_conditional_save(): void {
		$legacy = array( 'content' => array( 'read' => '1', 'write' => 1, 'delete' => '0' ), 'crm' => array( 'read' => 1, 'write' => '0', 'delete' => 0 ) );
		$db = $this->local_db( $legacy );
		$store = $this->store();
		$snapshot = $store->conditional_snapshot();

		$this->assertSame( $legacy, $snapshot['state'] );
		$this->assertSame( array( 'ok' => true, 'code' => 'saved' ), $store->conditional_update_option( $snapshot, $snapshot['state'] ) );
		$this->assertSame( $this->state( true, false ), maybe_unserialize( $db->site_rows[0]['raw'] ) );
	}

	public function test_malformed_and_read_failure_fail_closed_without_writes(): void {
		$db = new PermissionConditionalSaveWpdb();
		$db->site_rows[] = array( 'id' => 11, 'raw' => 'not a serialized permission map' );
		$GLOBALS['wpdb'] = $db;
		$this->assertSame( array( 'ok' => false, 'code' => 'malformed_storage' ), $this->store()->conditional_snapshot() );
		$this->assertSame( array(), $db->query_calls );

		$db->fail_reads = true;
		$this->assertSame( array( 'ok' => false, 'code' => 'storage_read_failed' ), $this->store()->conditional_snapshot() );
		$db->fail_reads = false;
		$db->empty_read_error = true;
		$this->assertSame( array( 'ok' => false, 'code' => 'storage_read_failed' ), $this->store()->conditional_snapshot() );
		$this->assertSame( array(), $db->query_calls );
	}

	public function test_single_site_absence_initializes_once_and_competing_initialization_conflicts(): void {
		$db = new PermissionConditionalSaveWpdb();
		$GLOBALS['wpdb'] = $db;
		$store = $this->store();
		$insert_events = array();
		add_action( 'add_option', static function ( $option, $value ) use ( &$insert_events ): void {
			$insert_events[] = array( 'before', $option, $value );
		}, 10, 2 );
		add_action( 'add_option_' . PermissionStore::OPTION, static function ( $option, $value ) use ( &$insert_events, $db ): void {
			self::assertSame( $value, maybe_unserialize( $db->site_rows[0]['raw'] ) );
			$insert_events[] = array( 'specific_after', $option, $value );
		}, 10, 2 );
		add_action( 'added_option', static function ( $option, $value ) use ( &$insert_events, $db ): void {
			self::assertSame( $value, maybe_unserialize( $db->site_rows[0]['raw'] ) );
			$insert_events[] = array( 'generic_after', $option, $value );
		}, 10, 2 );
		$snapshot = $store->conditional_snapshot();
		$this->assertFalse( $snapshot['exists'] );
		$this->assertSame( array( 'ok' => true, 'code' => 'saved' ), $store->conditional_update_option( $snapshot, $this->state() ) );
		$this->assertSame( $this->state(), maybe_unserialize( $db->site_rows[0]['raw'] ) );
		$this->assertStringStartsWith( 'INSERT INTO wp_options', $db->query_calls[0] );
		$this->assertSame( array( 'before', PermissionStore::OPTION, $this->state() ), $insert_events[0] );
		$this->assertSame( array( 'specific_after', PermissionStore::OPTION, $this->state() ), $insert_events[1] );
		$this->assertSame( array( 'generic_after', PermissionStore::OPTION, $this->state() ), $insert_events[2] );

		$db->site_rows = array();
		$snapshot      = $store->conditional_snapshot();
		$this->assertFalse( $snapshot['exists'] );
		$winner = $this->state( false );
		add_action( 'add_option', static function ( $option ) use ( $db, $winner ): void {
			if ( PermissionStore::OPTION === $option ) {
				$db->site_rows[] = array( 'id' => 12, 'raw' => maybe_serialize( $winner ), 'autoload' => 'on' );
			}
		}, 10, 1 );
		$this->assertSame( array( 'ok' => false, 'code' => 'conflict' ), $store->conditional_update_option( $snapshot, $this->state() ) );
		$this->assertSame( $winner, maybe_unserialize( $db->site_rows[0]['raw'] ) );
		$this->assertCount( 4, $insert_events, 'The conflict emits only the pre-insert action.' );
	}

	public function test_deletion_and_recreation_with_a_new_row_identity_conflicts(): void {
		$db = $this->local_db( $this->state(), 11 );
		$store = $this->store();
		$snapshot = $store->conditional_snapshot();
		$db->before_update = static function ( $database ): void {
			$database->site_rows = array( array( 'id' => 12, 'raw' => maybe_serialize( array( 'content' => array( 'read' => true, 'write' => false, 'delete' => false ) ) ) ) );
		};

		$this->assertSame( array( 'ok' => false, 'code' => 'conflict' ), $store->conditional_update_option( $snapshot, $this->state( false ) ) );
		$this->assertSame( 12, $db->site_rows[0]['id'] );
	}

	public function test_site_filters_and_success_hooks_match_wordpress_order_and_arguments(): void {
		$db       = $this->local_db( $this->state() );
		$store    = $this->store();
		$snapshot = $store->conditional_snapshot();
		$events   = array();
		add_filter( 'pre_update_option_' . PermissionStore::OPTION, static function ( $value, $old, $option ) use ( &$events ) {
			$events[] = array( 'specific_filter', $old, $option );
			return $value;
		}, 10, 3 );
		add_filter( 'pre_update_option', static function ( $value, $option, $old ) use ( &$events ) {
			$events[] = array( 'generic_filter', $option, $old );
			return $value;
		}, 10, 3 );
		add_action( 'update_option', static function ( $option, $old, $value ) use ( &$events ) {
			$events[] = array( 'pre_action', $option, $old, $value );
		}, 10, 3 );
		add_action( 'update_option_' . PermissionStore::OPTION, static function ( $old, $value, $option ) use ( &$events, $db ) {
			$events[] = array( 'success_action', $old, $value, $option, maybe_unserialize( $db->site_rows[0]['raw'] ) );
		}, 10, 3 );
		add_action( 'updated_option', static function ( ...$args ) use ( &$events ) {
			$events[] = array_merge( array( 'generic_success_action' ), $args );
		}, 10, 4 );

		$next = $this->state( false );
		$this->assertSame( array( 'ok' => true, 'code' => 'saved' ), $store->conditional_update_option( $snapshot, $next ) );
		$this->assertSame( 'specific_filter', $events[0][0] );
		$this->assertSame( array( 'generic_filter', PermissionStore::OPTION, $this->state() ), $events[1] );
		$this->assertSame( array( 'pre_action', PermissionStore::OPTION, $this->state(), $next ), $events[2] );
		$this->assertSame( 'success_action', $events[3][0] );
		$this->assertSame( $next, $events[3][4] );
		$this->assertSame( array( 'generic_success_action', PermissionStore::OPTION, $this->state(), $next ), $events[4] );
	}

	public function test_network_filter_and_success_hook_keep_network_scope_and_failed_write_does_not_notify(): void {
		$GLOBALS['_wp_test_is_multisite']      = true;
		$GLOBALS['wp_test_current_network_id'] = 2;
		$db = new PermissionConditionalSaveWpdb();
		$db->network_rows[] = array( 'id' => 32, 'network_id' => 2, 'raw' => maybe_serialize( $this->state() ) );
		$GLOBALS['wpdb'] = $db;
		$store       = $this->store();
		$filter_args = array();
		$successes   = array();
		add_filter( 'pre_update_site_option_' . PermissionStore::OPTION, static function ( $value, $old, $option, $network_id ) use ( &$filter_args ) {
			$filter_args = array( $old, $option, $network_id );
			return $value;
		}, 10, 4 );
		add_action( 'update_site_option_' . PermissionStore::OPTION, static function ( $option, $value, $old, $network_id ) use ( &$successes, $db ) {
			$successes[] = array( 'specific', $option, $value, $old, $network_id );
			self::assertSame( PermissionStore::OPTION, $option );
			self::assertSame( 2, $network_id );
			self::assertSame( $value, maybe_unserialize( $db->network_rows[0]['raw'] ) );
		}, 10, 4 );
		add_action( 'update_site_option', static function ( $option, $value, $old, $network_id ) use ( &$successes, $db ) {
			$successes[] = array( 'generic', $option, $value, $old, $network_id );
			self::assertSame( PermissionStore::OPTION, $option );
			self::assertSame( 2, $network_id );
			self::assertSame( $value, maybe_unserialize( $db->network_rows[0]['raw'] ) );
		}, 10, 4 );

		$snapshot = $store->conditional_snapshot();
		$next     = $this->state( false );
		$this->assertSame( array( 'ok' => true, 'code' => 'saved' ), $store->conditional_update_option( $snapshot, $next ) );
		$this->assertSame( array( $this->state(), PermissionStore::OPTION, 2 ), $filter_args );
		$this->assertSame( array(
			array( 'specific', PermissionStore::OPTION, $next, $this->state(), 2 ),
			array( 'generic', PermissionStore::OPTION, $next, $this->state(), 2 ),
		), $successes );

		$db->fail_writes = true;
		$this->assertSame( array( 'ok' => false, 'code' => 'storage_write_failed' ), $store->conditional_update_option( $store->conditional_snapshot(), $this->state( true ) ) );
		$this->assertCount( 2, $successes );
		$db->fail_writes = false;
		$stale = $store->conditional_snapshot();
		$db->network_rows[0]['raw'] = maybe_serialize( $this->state( false, false ) );
		$this->assertSame( array( 'ok' => false, 'code' => 'conflict' ), $store->conditional_update_option( $stale, $this->state() ) );
		$this->assertCount( 2, $successes );
	}

	public function test_network_sanitization_follows_its_filter_and_can_restrict_the_value(): void {
		$GLOBALS['_wp_test_is_multisite'] = true;
		$db = new PermissionConditionalSaveWpdb();
		$db->network_rows[] = array( 'id' => 31, 'network_id' => 1, 'raw' => maybe_serialize( $this->state() ) );
		$GLOBALS['wpdb'] = $db;
		$events = array();
		add_filter( 'pre_update_site_option_' . PermissionStore::OPTION, static function ( $value ) use ( &$events ) {
			$events[] = 'filter';
			$value['content']['write'] = true;
			return $value;
		} );
		add_filter( 'sanitize_option_' . PermissionStore::OPTION, static function ( $value, $option, $original ) use ( &$events ) {
			$events[] = 'sanitize';
			self::assertSame( PermissionStore::OPTION, $option );
			self::assertSame( $value, $original );
			$value['content']['write'] = false;
			return $value;
		}, 10, 3 );
		$store = $this->store();

		$this->assertSame( array( 'ok' => true, 'code' => 'saved' ), $store->conditional_update_option( $store->conditional_snapshot(), $this->state( false ) ) );
		$this->assertSame( array( 'filter', 'sanitize' ), $events );
		$this->assertSame( $this->state( false ), maybe_unserialize( $db->network_rows[0]['raw'] ) );
	}

	public function test_sanitizer_cannot_move_a_captured_network_snapshot_to_another_network(): void {
		$GLOBALS['_wp_test_is_multisite'] = true;
		$db = new PermissionConditionalSaveWpdb();
		$db->network_rows[] = array( 'id' => 31, 'network_id' => 1, 'raw' => maybe_serialize( $this->state() ) );
		$GLOBALS['wpdb'] = $db;
		add_filter( 'sanitize_option_' . PermissionStore::OPTION, static function ( $value ) {
			$GLOBALS['wp_test_current_network_id'] = 2;
			return $value;
		} );
		$store = $this->store();
		$this->assertSame( array( 'ok' => false, 'code' => 'conflict' ), $store->conditional_update_option( $store->conditional_snapshot(), $this->state( false ) ) );
		$this->assertSame( array(), $db->query_calls );
	}

	public function test_network_success_observer_exceptions_are_typed_after_persistence(): void {
		$GLOBALS['_wp_test_is_multisite'] = true;
		foreach ( array( 'update_site_option_' . PermissionStore::OPTION, 'update_site_option' ) as $hook ) {
			$GLOBALS['_wp_test_action_callbacks'] = array();
			$db = new PermissionConditionalSaveWpdb();
			$db->network_rows[] = array( 'id' => 31, 'network_id' => 1, 'raw' => maybe_serialize( $this->state() ) );
			$GLOBALS['wpdb'] = $db;
			add_action( $hook, static function (): void { throw new RuntimeException( 'observer failure' ); } );
			$store = $this->store();
			$this->assertSame( array( 'ok' => false, 'code' => 'post_write_observer_failed' ), $store->conditional_update_option( $store->conditional_snapshot(), $this->state( false ) ) );
			$this->assertSame( $this->state( false ), maybe_unserialize( $db->network_rows[0]['raw'] ) );
		}
	}

	public function test_insert_success_observer_exceptions_are_typed_after_persistence(): void {
		foreach ( array( 'add_option_' . PermissionStore::OPTION, 'added_option' ) as $hook ) {
			$GLOBALS['_wp_test_action_callbacks'] = array();
			$db = new PermissionConditionalSaveWpdb();
			$GLOBALS['wpdb'] = $db;
			add_action( $hook, static function (): void { throw new RuntimeException( 'observer failure' ); } );
			$store = $this->store();
			$this->assertSame( array( 'ok' => false, 'code' => 'post_write_observer_failed' ), $store->conditional_update_option( $store->conditional_snapshot(), $this->state() ) );
			$this->assertSame( $this->state(), maybe_unserialize( $db->site_rows[0]['raw'] ) );
		}
	}

	public function test_throwing_success_observer_returns_a_typed_failure_after_the_write(): void {
		$db       = $this->local_db( $this->state() );
		$store    = $this->store();
		$snapshot = $store->conditional_snapshot();
		add_action( 'update_option_' . PermissionStore::OPTION, static function (): void {
			throw new RuntimeException( 'observer failure' );
		} );

		$this->assertSame( array( 'ok' => false, 'code' => 'post_write_observer_failed' ), $store->conditional_update_option( $snapshot, $this->state( false ) ) );
		$this->assertSame( $this->state( false ), maybe_unserialize( $db->site_rows[0]['raw'] ) );
	}

	public function test_database_write_failure_is_distinguished_from_conflict(): void {
		$db = $this->local_db( $this->state() );
		$db->fail_writes = true;
		$store = $this->store();

		$this->assertSame( array( 'ok' => false, 'code' => 'storage_write_failed' ), $store->conditional_update_option( $store->conditional_snapshot(), $this->state( false ) ) );
	}

	public function test_network_scope_uses_captured_network_row_and_rejects_ambiguity_and_absence(): void {
		$GLOBALS['_wp_test_is_multisite'] = true;
		$GLOBALS['wp_test_current_network_id'] = 2;
		$db = new PermissionConditionalSaveWpdb();
		$db->network_rows = array(
			array( 'id' => 31, 'network_id' => 1, 'raw' => maybe_serialize( $this->state( false ) ) ),
			array( 'id' => 32, 'network_id' => 2, 'raw' => maybe_serialize( $this->state() ) ),
		);
		$GLOBALS['wpdb'] = $db;
		$store = $this->store();
		$snapshot = $store->conditional_snapshot();
		$this->assertSame( 2, $snapshot['network_id'] );
		$this->assertSame( array( 'ok' => true, 'code' => 'saved' ), $store->conditional_update_option( $snapshot, $this->state( false ) ) );
		$this->assertSame( $this->state( false ), maybe_unserialize( $db->network_rows[1]['raw'] ) );
		$this->assertSame( $this->state( false ), maybe_unserialize( $db->network_rows[0]['raw'] ) );

		$db->network_rows[] = array( 'id' => 33, 'network_id' => 2, 'raw' => maybe_serialize( $this->state() ) );
		$this->assertSame( array( 'ok' => false, 'code' => 'ambiguous_storage' ), $store->conditional_snapshot() );
		$db->network_rows = array();
		$this->assertSame( array( 'ok' => false, 'code' => 'network_option_absent' ), $store->conditional_snapshot() );
	}

	public function test_network_snapshot_validates_network_identity_and_observed_row_shape(): void {
		$GLOBALS['_wp_test_is_multisite'] = true;
		$GLOBALS['wp_test_current_network_id'] = 2;
		$db = new PermissionConditionalSaveWpdb();
		$db->network_rows[] = array( 'id' => 32, 'network_id' => 2, 'raw' => maybe_serialize( $this->state() ) );
		$GLOBALS['wpdb'] = $db;
		$store = $this->store();
		$snapshot = $store->conditional_snapshot();
		$GLOBALS['wp_test_current_network_id'] = 3;
		$this->assertSame( array( 'ok' => false, 'code' => 'conflict' ), $store->conditional_update_option( $snapshot, $this->state( false ) ) );
		$this->assertSame( array(), $db->query_calls );

		$GLOBALS['wp_test_current_network_id'] = 2;
		$db->network_rows[0]['site_id'] = 7;
		$this->assertSame( array( 'ok' => false, 'code' => 'storage_read_failed' ), $store->conditional_snapshot() );
		$db->network_rows[0]['site_id'] = 2;
		$db->network_rows[0]['unexpected_shape'] = true;
		$this->assertSame( array( 'ok' => false, 'code' => 'storage_read_failed' ), $store->conditional_snapshot() );
	}
}
