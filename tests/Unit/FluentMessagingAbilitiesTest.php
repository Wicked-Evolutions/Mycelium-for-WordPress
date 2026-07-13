<?php

namespace FluentCommunity\App\Models {
	final class XProfile {
		public static function where( $field, $value ) {
			if ( ! empty( $GLOBALS['myc_messaging_profile_query_throw'] ) ) {
				throw new \RuntimeException( 'Injected profile runtime failure.' );
			}
			return new \MyceliumMessagingProfileQuery( $field, $value );
		}

		public static function whereIn( $field, $values ) {
			if ( ! empty( $GLOBALS['myc_messaging_profile_query_throw'] ) ) {
				throw new \RuntimeException( 'Injected profile runtime failure.' );
			}
			return ( new \MyceliumMessagingProfileQuery() )->whereIn( $field, $values );
		}
	}
}

namespace FluentCommunity\App\Services {
	final class ProfileHelper {
		public static function getXProfilePublicFields() {
			if ( ! empty( $GLOBALS['myc_messaging_fail_profile_fields'] ) ) {
				throw new \RuntimeException( 'Injected profile field failure.' );
			}
			return array( 'id', 'user_id', 'display_name', 'avatar' );
		}
	}
}

namespace FluentMessaging\App\Models {
	final class Message {
		public $id;
		public $thread_id;
		public $user_id;
		public $text;
		public $meta;
		public $created_at;
		public $updated_at;
		public $xprofile;

		public function __construct( $data ) {
			foreach ( $data as $key => $value ) {
				$this->{$key} = $value;
			}
		}

		public static function create( $data ) {
			$GLOBALS['myc_messaging_message_model_creates'] = (int) ( $GLOBALS['myc_messaging_message_model_creates'] ?? 0 ) + 1;
			if ( 'throw' === ( $GLOBALS['myc_messaging_fail_message_create'] ?? null ) ) {
				throw new \RuntimeException( 'Injected create uncertainty.' );
			}
			if ( ! empty( $GLOBALS['myc_messaging_fail_message_create'] )
				&& 'insert_then_throw' !== $GLOBALS['myc_messaging_fail_message_create'] ) {
				return null;
			}

			$now         = current_time( 'mysql' );
			$id          = ++$GLOBALS['myc_messaging_next_message_id'];
			$data['id']  = $id;
			$data        += array( 'meta' => null, 'created_at' => $now, 'updated_at' => $now );
			$GLOBALS['myc_messaging_tables']['fcom_chat_messages'][] = $data;

			foreach ( $GLOBALS['myc_messaging_tables']['fcom_chat_threads'] as &$thread ) {
				if ( (int) $thread['id'] === (int) $data['thread_id'] ) {
					$thread['message_count'] = (int) ( $thread['message_count'] ?? 0 ) + 1;
					$thread['updated_at']    = $now;
					break;
				}
			}
			unset( $thread );
			if ( 'insert_then_throw' === ( $GLOBALS['myc_messaging_fail_message_create'] ?? null ) ) {
				throw new \RuntimeException( 'Injected failure after message insert.' );
			}

			return new self( $data );
		}

		public function load( $relations ) {
			if ( ! empty( $GLOBALS['myc_messaging_fail_message_load'] ) ) {
				throw new \RuntimeException( 'Injected message load failure.' );
			}
			$callback = $relations['xprofile'] ?? null;
			if ( is_callable( $callback ) ) {
				$callback( new \MyceliumMessagingProfileLoadQuery() );
			}
			$user = get_userdata( $this->user_id );
			$this->xprofile = (object) array(
				'user_id'      => (int) $this->user_id,
				'display_name' => $user ? $user->display_name : '',
				'api_key'      => 'must-not-broadcast',
			);
			return $this;
		}

		public function toArray() {
			return array(
				'id'         => (int) $this->id,
				'thread_id'  => (int) $this->thread_id,
				'user_id'    => (int) $this->user_id,
				'text'       => (string) $this->text,
				'meta'       => $this->meta,
				'created_at' => (string) $this->created_at,
				'updated_at' => (string) $this->updated_at,
			);
		}
	}

	final class Thread {
		public $id;

		public function __construct( $id ) {
			$this->id = $id;
		}

		public static function create( $data ) {
			if ( ! empty( $GLOBALS['myc_messaging_fail_thread_create'] ) ) {
				return null;
			}
			$id         = ++$GLOBALS['myc_messaging_next_thread_id'];
			$data['id'] = $id;
			$data       += array( 'message_count' => 0, 'created_at' => '2026-07-13 00:00:00', 'updated_at' => '2026-07-13 00:00:00' );
			$GLOBALS['myc_messaging_tables']['fcom_chat_threads'][] = $data;
			return new self( $id );
		}

		public function delete() {
			(new \MyceliumMessagingQuery( 'fcom_chat_threads' ))->where( 'id', $this->id )->delete();
		}
	}

	final class ThreadUser {
		public static function create( $data ) {
			$GLOBALS['myc_messaging_pivot_attempts'] = (int) ( $GLOBALS['myc_messaging_pivot_attempts'] ?? 0 ) + 1;
			if ( ! empty( $GLOBALS['myc_messaging_fail_pivot_at'] )
				&& $GLOBALS['myc_messaging_pivot_attempts'] === $GLOBALS['myc_messaging_fail_pivot_at'] ) {
				if ( ! empty( $GLOBALS['myc_messaging_concurrent_pivot_on_failure'] ) ) {
					$GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'][] = $data + array( 'last_seen_message_id' => null );
				}
				return null;
			}
			$GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'][] = $data + array( 'last_seen_message_id' => null );
			return (object) $data;
		}

		public static function where( $field, $value ) {
			return (new \MyceliumMessagingQuery( 'fcom_chat_thread_users' ))->where( $field, $value );
		}
	}
}

namespace FluentMessaging\App\Services {
	final class ChatHelper {
		public static function broadcastToActiveDmRecipients( $thread_id, $exclude_user_id, $event, $payload ) {
			if ( ! empty( $GLOBALS['myc_messaging_fail_dm_broadcast'] ) ) {
				throw new \RuntimeException( 'Injected DM broadcast failure.' );
			}
			$GLOBALS['myc_messaging_dm_broadcasts'][] = array( $thread_id, $exclude_user_id, $event, $payload );
			return array( 11 );
		}
	}

	final class PusherHelper {
		public static function sendMessage( $channel, $event, $payload, $timeout = 5 ) {
			$GLOBALS['myc_messaging_space_broadcasts'][] = array( $channel, $event, $payload, $timeout );
			return true;
		}
	}
}

namespace {
	use PHPUnit\Framework\TestCase;

	final class MyceliumMessagingProfileLoadQuery {
		public function select( $fields ) {
			$GLOBALS['myc_messaging_profile_fields'] = $fields;
			return $this;
		}
	}

	final class MyceliumMessagingProfileQuery {
		private $wheres = array();
		private $where_in;

		public function __construct( $field = null, $value = null ) {
			if ( null !== $field ) {
				$this->where( $field, $value );
			}
		}

		public function where( $field, $value ) {
			$this->wheres[] = array( $field, $value );
			return $this;
		}

		public function whereIn( $field, $values ) {
			$this->where_in = array( $field, array_values( (array) $values ) );
			$GLOBALS['myc_messaging_profile_batch_ids'] = $this->where_in[1];
			return $this;
		}

		public function select( $fields ) {
			$GLOBALS['myc_messaging_profile_select'] = $fields;
			return $this;
		}

		private function matches( $row ) {
			foreach ( $this->wheres as $where ) {
				if ( ( $row[ $where[0] ] ?? null ) != $where[1] ) {
					return false;
				}
			}
			if ( $this->where_in && ! in_array( $row[ $this->where_in[0] ] ?? null, $this->where_in[1], true ) ) {
				return false;
			}
			return true;
		}

		public function first() {
			$GLOBALS['myc_messaging_profile_queries'] = (int) ( $GLOBALS['myc_messaging_profile_queries'] ?? 0 ) + 1;
			foreach ( $GLOBALS['myc_messaging_profiles'] ?? array() as $row ) {
				if ( $this->matches( $row ) ) {
					return (object) $row;
				}
			}
			return null;
		}

		public function get() {
			$GLOBALS['myc_messaging_profile_queries'] = (int) ( $GLOBALS['myc_messaging_profile_queries'] ?? 0 ) + 1;
			return array_map(
				static function( $row ) { return (object) $row; },
				array_values( array_filter( $GLOBALS['myc_messaging_profiles'] ?? array(), array( $this, 'matches' ) ) )
			);
		}
	}

	final class MyceliumMessagingQuery {
		private $table;
		private $wheres = array();
		private $where_in;
		private $offset = 0;
		private $limit;
		private $order_by;
		private $select_field;

		public function __construct( $table = null ) {
			$this->table = $table;
		}

		public function from( $table ) {
			$this->table = $table;
			return $this;
		}

		public function select( $field ) {
			$this->select_field = $field;
			return $this;
		}

		public function where( $field, $operator, $value = null ) {
			if ( 2 === func_num_args() ) {
				$value    = $operator;
				$operator = '=';
			}
			$this->wheres[] = array( $field, $operator, $value );
			return $this;
		}

		public function whereNull( $field ) {
			$this->wheres[] = array( $field, '=', null );
			return $this;
		}

		public function whereIn( $field, $callback ) {
			if ( is_callable( $callback ) ) {
				$sub = new self();
				$callback( $sub );
				$this->where_in = array( $field, $sub );
			} else {
				$this->where_in = array( $field, array_values( (array) $callback ) );
				$GLOBALS['myc_messaging_batch_where_in'][ $this->table . ':' . $field ] = $this->where_in[1];
			}
			return $this;
		}

		public function orderBy( $field, $direction = 'ASC' ) {
			$this->order_by = array( $field, strtoupper( $direction ) );
			return $this;
		}

		public function offset( $offset ) {
			$this->offset = (int) $offset;
			return $this;
		}

		public function limit( $limit ) {
			$this->limit = (int) $limit;
			return $this;
		}

		private function matches( $row ) {
			foreach ( $this->wheres as $where ) {
				list( $field, $operator, $value ) = $where;
				$actual = $row[ $field ] ?? null;
				if ( '=' === $operator && null === $value && null !== $actual ) {
					return false;
				}
				if ( '=' === $operator && $actual != $value ) {
					return false;
				}
				if ( '>=' === $operator && $actual < $value ) {
					return false;
				}
			}
			if ( $this->where_in ) {
				list( $field, $sub ) = $this->where_in;
				if ( is_array( $sub ) ) {
					$ids = $sub;
				} else {
					$selected = $sub->select_field ?: 'thread_id';
					$ids = array_map( static function( $item ) use ( $selected ) { return $item[ $selected ]; }, $sub->raw_rows() );
				}
				if ( ! in_array( $row[ $field ] ?? null, $ids, true ) ) {
					return false;
				}
			}
			return true;
		}

		public function raw_rows() {
			$rows = array_values( array_filter( $GLOBALS['myc_messaging_tables'][ $this->table ] ?? array(), array( $this, 'matches' ) ) );
			if ( $this->order_by ) {
				list( $field, $direction ) = $this->order_by;
				usort( $rows, static function( $a, $b ) use ( $field, $direction ) {
					$result = ( $a[ $field ] ?? null ) <=> ( $b[ $field ] ?? null );
					return 'DESC' === $direction ? -$result : $result;
				} );
			}
			return $rows;
		}

		public function first() {
			$GLOBALS['myc_messaging_table_queries'][ $this->table ] = (int) ( $GLOBALS['myc_messaging_table_queries'][ $this->table ] ?? 0 ) + 1;
			$rows = $this->raw_rows();
			return empty( $rows ) ? null : (object) $rows[0];
		}

		public function count() {
			$GLOBALS['myc_messaging_table_queries'][ $this->table ] = (int) ( $GLOBALS['myc_messaging_table_queries'][ $this->table ] ?? 0 ) + 1;
			if ( 'fcom_chat_threads' === $this->table && ! empty( $GLOBALS['myc_messaging_fail_thread_count'] ) ) {
				throw new \RuntimeException( 'Injected thread count failure.' );
			}
			if ( 'fcom_chat_threads' === $this->table && ! empty( $GLOBALS['myc_messaging_invalid_thread_count'] ) ) {
				return false;
			}
			return count( $this->raw_rows() );
		}

		public function get() {
			$GLOBALS['myc_messaging_table_queries'][ $this->table ] = (int) ( $GLOBALS['myc_messaging_table_queries'][ $this->table ] ?? 0 ) + 1;
			if ( 'fcom_chat_threads' === $this->table && ! empty( $GLOBALS['myc_messaging_fail_thread_read'] ) ) {
				throw new \RuntimeException( 'Injected thread read failure.' );
			}
			if ( 'fcom_chat_threads' === $this->table && ! empty( $GLOBALS['myc_messaging_invalid_thread_read'] ) ) {
				return false;
			}
			if ( 'fcom_chat_thread_users' === $this->table && ! empty( $GLOBALS['myc_messaging_fail_pivot_read'] ) ) {
				throw new \RuntimeException( 'Injected pivot read failure.' );
			}
			$rows = $this->raw_rows();
			$rows = array_slice( $rows, $this->offset, null === $this->limit ? null : $this->limit );
			return array_map( static function( $row ) { return (object) $row; }, $rows );
		}

		public function insertGetId( $data ) {
			$id         = ++$GLOBALS['myc_messaging_next_message_id'];
			$data['id'] = $id;
			$GLOBALS['myc_messaging_tables'][ $this->table ][] = $data;
			return $id;
		}

		public function update( $data ) {
			if ( 'fcom_chat_thread_users' === $this->table && ! empty( $GLOBALS['myc_messaging_fail_last_seen_update'] ) ) {
				throw new \RuntimeException( 'Injected last-seen update failure.' );
			}
			$updated = 0;
			foreach ( $GLOBALS['myc_messaging_tables'][ $this->table ] as &$row ) {
				if ( $this->matches( $row ) ) {
					$row = array_merge( $row, $data );
					++$updated;
				}
			}
			unset( $row );
			return $updated;
		}

		public function increment( $field, $amount = 1, $extra = array() ) {
			if ( ! empty( $GLOBALS['myc_messaging_fail_increment'] ) ) {
				return 0;
			}
			$updated = 0;
			foreach ( $GLOBALS['myc_messaging_tables'][ $this->table ] as &$row ) {
				if ( $this->matches( $row ) ) {
					$row[ $field ] = (int) ( $row[ $field ] ?? 0 ) + (int) $amount;
					$row = array_merge( $row, $extra );
					++$updated;
				}
			}
			unset( $row );
			return $updated;
		}

		public function delete() {
			$before = count( $GLOBALS['myc_messaging_tables'][ $this->table ] );
			$GLOBALS['myc_messaging_tables'][ $this->table ] = array_values( array_filter(
				$GLOBALS['myc_messaging_tables'][ $this->table ],
				function( $row ) { return ! $this->matches( $row ); }
			) );
			return $before - count( $GLOBALS['myc_messaging_tables'][ $this->table ] );
		}
	}

	final class MyceliumMessagingDb {
		public function table( $table ) {
			return new MyceliumMessagingQuery( $table );
		}
	}

	final class MyceliumMessagingWpdb {
		public $last_error = '';
		private $snapshot;

		public function query( $sql ) {
			$sql = strtoupper( trim( (string) $sql ) );
			if ( 'START TRANSACTION' === $sql ) {
				if ( ! empty( $GLOBALS['myc_messaging_fail_begin'] ) ) {
					$this->last_error = 'injected begin failure';
					return false;
				}
				$this->snapshot = $GLOBALS['myc_messaging_tables'];
				return 1;
			}
			if ( 'COMMIT' === $sql ) {
				if ( ! empty( $GLOBALS['myc_messaging_commit_applied_ack_lost'] ) ) {
					$this->snapshot   = null;
					$this->last_error = 'injected commit acknowledgement loss';
					return false;
				}
				if ( ! empty( $GLOBALS['myc_messaging_fail_commit'] ) ) {
					$this->last_error = 'injected commit failure';
					return false;
				}
				$this->snapshot = null;
				return 1;
			}
			if ( 'ROLLBACK' === $sql ) {
				if ( ! empty( $GLOBALS['myc_messaging_fail_rollback'] ) ) {
					$this->last_error = 'injected rollback failure';
					return false;
				}
				if ( null !== $this->snapshot ) {
					$GLOBALS['myc_messaging_tables'] = $this->snapshot;
				}
				$this->snapshot = null;
				return 1;
			}
			return 0;
		}
	}

	if ( ! function_exists( 'wpFluent' ) ) {
		function wpFluent() {
			return new MyceliumMessagingDb();
		}
	}

	final class FluentMessagingAbilitiesTest extends TestCase {
		private static $v1_registration;

		public static function setUpBeforeClass(): void {
			$root = dirname( __DIR__, 2 );
			require_once $root . '/includes/compat.php';
			require_once $root . '/includes/abilities/fluent/_shared/helpers.php';
			require_once $root . '/includes/abilities/fluent/_shared/schemas.php';
			require_once $root . '/includes/abilities/fluent/_shared/security.php';
			require_once $root . '/includes/abilities/fluent/includes/messaging/support.php';

			$GLOBALS['_wp_test_action_callbacks']['wp_abilities_api_init'] = array();
			require $root . '/includes/abilities/fluent/includes/messaging/abilities.php';
			self::$v1_registration = end( $GLOBALS['_wp_test_action_callbacks']['wp_abilities_api_init'] );
			require_once $root . '/includes/abilities/fluent/includes/messaging/abilities-v2.php';
		}

		protected function setUp(): void {
			// Exercise the registered ability object without inheriting unrelated
			// activity-listener callbacks registered by earlier unit classes.
			$GLOBALS['_wp_test_action_callbacks']['wp_before_execute_ability'] = array();
			$GLOBALS['_wp_test_action_callbacks']['wp_after_execute_ability']  = array();
			$GLOBALS['_wp_test_action_callbacks']['fluent_messaging/after_add_message'] = array();
			$GLOBALS['_test_current_user_id'] = 10;
			$GLOBALS['_test_user_caps']       = array( 'read' );
			$GLOBALS['_wp_options_store']     = array();
			$GLOBALS['myc_messaging_request_counter']  = 0;
			$GLOBALS['myc_messaging_table_queries']    = array();
			$GLOBALS['myc_messaging_profile_queries']  = 0;
			$GLOBALS['myc_messaging_user_cache_calls'] = 0;
			$GLOBALS['myc_messaging_user_cache_ids']   = array();
			$GLOBALS['myc_messaging_batch_where_in']   = array();
			$GLOBALS['myc_messaging_profile_batch_ids'] = array();
			$GLOBALS['myc_messaging_profile_select']    = array();
			$GLOBALS['myc_messaging_get_userdata_ids']  = array();
			$GLOBALS['myc_wp_user_cache']                = array();
			$GLOBALS['wp_test_users']         = array(
				10 => (object) array( 'ID' => 10, 'display_name' => 'Alice' ),
				11 => (object) array( 'ID' => 11, 'display_name' => 'Bob' ),
				12 => (object) array( 'ID' => 12, 'display_name' => 'Carol' ),
				13 => (object) array( 'ID' => 13, 'display_name' => 'Inactive' ),
			);
			$GLOBALS['myc_messaging_profiles'] = array(
				array( 'user_id' => 10, 'status' => 'active' ),
				array( 'user_id' => 11, 'status' => 'active' ),
				array( 'user_id' => 12, 'status' => 'active' ),
				array( 'user_id' => 13, 'status' => 'blocked' ),
			);
			$GLOBALS['myc_messaging_tables'] = array(
				'fcom_chat_threads' => array(
					array( 'id' => 1, 'title' => 'Private', 'space_id' => null, 'message_count' => 1, 'status' => 'active', 'provider' => 'web', 'created_at' => '2026-07-13 00:00:00', 'updated_at' => '2026-07-13 00:00:00' ),
					array( 'id' => 2, 'title' => 'Other', 'space_id' => null, 'message_count' => 0, 'status' => 'active', 'provider' => 'web', 'created_at' => '2026-07-13 00:00:00', 'updated_at' => '2026-07-13 00:00:00' ),
					array( 'id' => 3, 'title' => 'Archived', 'space_id' => null, 'message_count' => 0, 'status' => 'archived', 'provider' => 'web', 'created_at' => '2026-07-13 00:00:00', 'updated_at' => '2026-07-13 00:00:00' ),
					array( 'id' => 4, 'title' => 'Space', 'space_id' => 7, 'message_count' => 1, 'status' => 'active', 'provider' => 'web', 'created_at' => '2026-07-13 00:00:00', 'updated_at' => '2026-07-13 00:00:00' ),
				),
				'fcom_chat_thread_users' => array(
					array( 'thread_id' => 1, 'user_id' => 10, 'status' => 'active', 'last_seen_message_id' => null ),
					array( 'thread_id' => 1, 'user_id' => 11, 'status' => 'active', 'last_seen_message_id' => null ),
					array( 'thread_id' => 2, 'user_id' => 12, 'status' => 'active', 'last_seen_message_id' => null ),
					array( 'thread_id' => 3, 'user_id' => 10, 'status' => 'active', 'last_seen_message_id' => null ),
					array( 'thread_id' => 4, 'user_id' => 10, 'status' => 'active', 'last_seen_message_id' => null ),
					array( 'thread_id' => 4, 'user_id' => 11, 'status' => 'active', 'last_seen_message_id' => null ),
				),
				'fcom_chat_messages' => array(
					array( 'id' => 50, 'thread_id' => 1, 'user_id' => 11, 'text' => 'hello', 'meta' => serialize( array( 'api_key' => 'secret-value', 'safe' => 'visible' ) ), 'created_at' => '2026-07-13 00:00:00', 'updated_at' => '2026-07-13 00:00:00' ),
					array( 'id' => 51, 'thread_id' => 4, 'user_id' => 11, 'text' => 'space secret', 'meta' => null, 'created_at' => '2026-07-13 00:00:00', 'updated_at' => '2026-07-13 00:00:00' ),
				),
			);
			$GLOBALS['myc_messaging_next_thread_id']  = 100;
			$GLOBALS['myc_messaging_next_message_id'] = 51;
			$GLOBALS['myc_messaging_pivot_attempts']  = 0;
			$GLOBALS['myc_messaging_message_model_creates'] = 0;
			$GLOBALS['myc_messaging_dm_broadcasts']      = array();
			$GLOBALS['myc_messaging_space_broadcasts']   = array();
			$GLOBALS['wpdb']                           = new MyceliumMessagingWpdb();
			unset(
				$GLOBALS['myc_messaging_fail_thread_create'],
				$GLOBALS['myc_messaging_fail_message_create'],
				$GLOBALS['myc_messaging_fail_message_load'],
				$GLOBALS['myc_messaging_fail_profile_fields'],
				$GLOBALS['myc_messaging_fail_last_seen_update'],
				$GLOBALS['myc_messaging_fail_dm_broadcast'],
				$GLOBALS['myc_messaging_profile_query_throw'],
				$GLOBALS['myc_messaging_fail_pivot_at'],
				$GLOBALS['myc_messaging_fail_increment'],
				$GLOBALS['myc_messaging_concurrent_pivot_on_failure'],
				$GLOBALS['myc_messaging_fail_begin'],
				$GLOBALS['myc_messaging_fail_commit'],
				$GLOBALS['myc_messaging_commit_applied_ack_lost'],
				$GLOBALS['myc_messaging_fail_rollback'],
				$GLOBALS['myc_messaging_fail_pivot_read'],
				$GLOBALS['myc_messaging_fail_thread_count'],
				$GLOBALS['myc_messaging_fail_thread_read'],
				$GLOBALS['myc_messaging_invalid_thread_count'],
				$GLOBALS['myc_messaging_invalid_thread_read']
			);

			$GLOBALS['_wp_registered_abilities'] = array();
			call_user_func( self::$v1_registration );
			fluent_abilities_register_messaging_v2();
		}

		protected function tearDown(): void {
			unset(
				$GLOBALS['_test_current_user_id'],
				$GLOBALS['_test_user_caps'],
				$GLOBALS['wp_test_users'],
				$GLOBALS['myc_messaging_profiles'],
				$GLOBALS['myc_messaging_tables'],
				$GLOBALS['myc_messaging_next_thread_id'],
				$GLOBALS['myc_messaging_next_message_id'],
				$GLOBALS['myc_messaging_pivot_attempts'],
				$GLOBALS['myc_messaging_message_model_creates'],
				$GLOBALS['myc_messaging_dm_broadcasts'],
				$GLOBALS['myc_messaging_space_broadcasts'],
				$GLOBALS['myc_messaging_profile_fields'],
				$GLOBALS['wpdb'],
				$GLOBALS['myc_messaging_fail_thread_create'],
				$GLOBALS['myc_messaging_fail_message_create'],
				$GLOBALS['myc_messaging_fail_message_load'],
				$GLOBALS['myc_messaging_fail_profile_fields'],
				$GLOBALS['myc_messaging_fail_last_seen_update'],
				$GLOBALS['myc_messaging_fail_dm_broadcast'],
				$GLOBALS['myc_messaging_profile_query_throw'],
				$GLOBALS['myc_messaging_request_counter'],
				$GLOBALS['myc_messaging_profile_query_throw'],
				$GLOBALS['myc_messaging_fail_pivot_at'],
				$GLOBALS['myc_messaging_fail_increment'],
				$GLOBALS['myc_messaging_concurrent_pivot_on_failure'],
				$GLOBALS['myc_messaging_fail_begin'],
				$GLOBALS['myc_messaging_fail_commit'],
				$GLOBALS['myc_messaging_commit_applied_ack_lost'],
				$GLOBALS['myc_messaging_fail_rollback'],
				$GLOBALS['myc_messaging_fail_pivot_read'],
				$GLOBALS['myc_messaging_fail_thread_count'],
				$GLOBALS['myc_messaging_fail_thread_read'],
				$GLOBALS['myc_messaging_invalid_thread_count'],
				$GLOBALS['myc_messaging_invalid_thread_read'],
				$GLOBALS['myc_messaging_table_queries'],
				$GLOBALS['myc_messaging_profile_queries'],
				$GLOBALS['myc_messaging_user_cache_calls'],
				$GLOBALS['myc_messaging_user_cache_ids'],
				$GLOBALS['myc_messaging_batch_where_in'],
				$GLOBALS['myc_messaging_profile_batch_ids'],
				$GLOBALS['myc_messaging_profile_select'],
				$GLOBALS['myc_messaging_get_userdata_ids'],
				$GLOBALS['myc_wp_user_cache']
			);
		}

		private function execute( $slug, $input ) {
			if ( in_array( $slug, array( 'fluent-messaging/send-message', 'fluent-messaging/create-thread' ), true )
				&& ! array_key_exists( 'request_key', $input ) ) {
				$input['request_key'] = sprintf( 'test-request-%08d', ++$GLOBALS['myc_messaging_request_counter'] );
			}
			$ability = wp_get_ability( $slug );
			if ( ! $ability->check_permissions( $input ) ) {
				return new \WP_Error( 'rest_forbidden', 'You are not allowed to execute this ability.' );
			}

			$schema = $ability->get_input_schema();
			if ( false === ( $schema['additionalProperties'] ?? true ) ) {
				$unknown = array_diff( array_keys( (array) $input ), array_keys( $schema['properties'] ?? array() ) );
				if ( $unknown ) {
					return new \WP_Error( 'ability_invalid_input', 'Input contains unknown properties.' );
				}
			}

			return $ability->execute( $input );
		}

		private function execute_callback( $slug, $input ) {
			if ( in_array( $slug, array( 'fluent-messaging/send-message', 'fluent-messaging/create-thread' ), true )
				&& ! array_key_exists( 'request_key', $input ) ) {
				$input['request_key'] = sprintf( 'test-request-%08d', ++$GLOBALS['myc_messaging_request_counter'] );
			}
			return $GLOBALS['_wp_registered_abilities'][ $slug ]['execute_callback']( $input );
		}

		public function test_target_capabilities_are_explicit_without_widening_other_messaging_abilities(): void {
			$admin_only = array(
				'fluent-messaging/get-messaging-stats',
				'fluent-messaging/create-thread',
				'fluent-messaging/update-thread',
				'fluent-messaging/delete-thread',
				'fluent-messaging/add-participant',
				'fluent-messaging/remove-participant',
				'fluent-messaging/update-message',
				'fluent-messaging/delete-message',
				'fluent-messaging/mark-thread-read',
			);
			$GLOBALS['_test_user_caps'] = array( 'read' );
			$this->assertTrue( $GLOBALS['_wp_registered_abilities']['fluent-messaging/get-thread']['permission_callback']() );
			$this->assertTrue( $GLOBALS['_wp_registered_abilities']['fluent-messaging/send-message']['permission_callback']() );
			foreach ( $admin_only as $slug ) {
				$this->assertFalse( $GLOBALS['_wp_registered_abilities'][ $slug ]['permission_callback'](), $slug . ' must deny read-only callers.' );
			}
			$this->assertSame(
				'rest_forbidden',
				$this->execute( 'fluent-messaging/create-thread', array( 'participant_ids' => array( 11 ) ) )->get_error_code()
			);

			$GLOBALS['_test_user_caps'] = array( 'manage_options' );
			foreach ( $admin_only as $slug ) {
				$this->assertTrue( $GLOBALS['_wp_registered_abilities'][ $slug ]['permission_callback'](), $slug . ' must allow administrators.' );
			}
			$registered = array_keys( $GLOBALS['_wp_registered_abilities'] );
			sort( $registered );
			$this->assertSame(
				array(
					'fluent-messaging/add-participant',
					'fluent-messaging/create-thread',
					'fluent-messaging/delete-message',
					'fluent-messaging/delete-thread',
					'fluent-messaging/get-messaging-stats',
					'fluent-messaging/get-thread',
					'fluent-messaging/list-messages',
					'fluent-messaging/list-threads',
					'fluent-messaging/mark-thread-read',
					'fluent-messaging/remove-participant',
					'fluent-messaging/send-message',
					'fluent-messaging/update-message',
					'fluent-messaging/update-thread',
				),
				$registered
			);
		}

		public function test_list_threads_scopes_participants_and_paginates_admin_results(): void {
			$participant = $this->execute( 'fluent-messaging/list-threads', array( 'page' => 1, 'per_page' => 1 ) );
			$this->assertSame( 1, $participant['total'] );
			$this->assertSame( array( 1 ), array_column( $participant['threads'], 'id' ) );
			$this->assertSame( array( 10, 11 ), array_column( $participant['threads'][0]['participants'], 'user_id' ) );
			$this->assertSame( array( 1 ), $GLOBALS['myc_messaging_batch_where_in']['fcom_chat_thread_users:thread_id'] );
			$this->assertSame( array( 10, 11 ), $GLOBALS['myc_messaging_profile_batch_ids'] );

			$GLOBALS['_test_current_user_id'] = 99;
			$GLOBALS['_test_user_caps']       = array( 'read', 'manage_options' );
			$GLOBALS['wp_test_users'][99]     = (object) array( 'ID' => 99, 'display_name' => 'Admin' );
			$page_two = $this->execute( 'fluent-messaging/list-threads', array( 'page' => 2, 'per_page' => 1 ) );
			$this->assertSame( 2, $page_two['total'] );
			$this->assertSame( 2, $page_two['page'] );
			$this->assertSame( array( 2 ), array_column( $page_two['threads'], 'id' ) );
		}

		public function test_list_threads_batches_one_hundred_threads_under_constant_query_ceiling(): void {
			$GLOBALS['myc_messaging_tables']['fcom_chat_threads'] = array();
			$GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'] = array();
			for ( $id = 1; $id <= 100; $id++ ) {
				$updated = sprintf( '2026-07-13 00:%02d:%02d', intdiv( $id - 1, 60 ), ( $id - 1 ) % 60 );
				$GLOBALS['myc_messaging_tables']['fcom_chat_threads'][] = array(
					'id' => $id, 'title' => 'Private ' . $id, 'space_id' => null, 'message_count' => 0,
					'status' => 'active', 'provider' => 'web', 'created_at' => $updated, 'updated_at' => $updated,
				);
				$GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'][] = array(
					'thread_id' => $id, 'user_id' => 10, 'status' => 'active', 'last_seen_message_id' => null,
				);
				$GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'][] = array(
					'thread_id' => $id, 'user_id' => 11, 'status' => 'active', 'last_seen_message_id' => null,
				);
			}

			$result = $this->execute( 'fluent-messaging/list-threads', array( 'per_page' => 100 ) );
			$this->assertSame( 100, $result['total'] );
			$this->assertCount( 100, $result['threads'] );
			foreach ( $result['threads'] as $thread ) {
				$this->assertSame( array( 10, 11 ), array_column( $thread['participants'], 'user_id' ) );
			}
			$this->assertSame( 2, $GLOBALS['myc_messaging_table_queries']['fcom_chat_threads'] );
			$this->assertSame( 1, $GLOBALS['myc_messaging_table_queries']['fcom_chat_thread_users'] );
			$this->assertSame( 2, $GLOBALS['myc_messaging_profile_queries'], 'Principal preflight plus one profile batch.' );
			$this->assertSame( 1, $GLOBALS['myc_messaging_user_cache_calls'] );
			$this->assertSame( array( 10, 11 ), $GLOBALS['myc_messaging_user_cache_ids'] );
			$this->assertSame( array( 10, 11 ), $GLOBALS['myc_messaging_profile_batch_ids'] );
			$this->assertSame( array( 'user_id' ), $GLOBALS['myc_messaging_profile_select'] );

			// cache_users() can issue at most two physical SQL reads (users +
			// usermeta); all other counters are one terminal storage query each.
			$physical_query_ceiling = array_sum( $GLOBALS['myc_messaging_table_queries'] )
				+ $GLOBALS['myc_messaging_profile_queries']
				+ ( 2 * $GLOBALS['myc_messaging_user_cache_calls'] );
			$this->assertLessThanOrEqual( 7, $physical_query_ceiling );
		}

		public function test_list_threads_preserves_pivot_order_and_omits_inactive_or_missing_identities(): void {
			$GLOBALS['myc_messaging_profiles'][] = array( 'user_id' => 14, 'status' => 'active' );
			$GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'][] = array(
				'thread_id' => 1, 'user_id' => 13, 'status' => 'active', 'last_seen_message_id' => null,
			);
			$GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'][] = array(
				'thread_id' => 1, 'user_id' => 14, 'status' => 'active', 'last_seen_message_id' => null,
			);
			$GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'][] = array(
				'thread_id' => 1, 'user_id' => 11, 'status' => 'active', 'last_seen_message_id' => null,
			);

			$result = $this->execute( 'fluent-messaging/list-threads', array( 'per_page' => 1 ) );
			$this->assertSame( array( 10, 11, 11 ), array_column( $result['threads'][0]['participants'], 'user_id' ) );
			$this->assertSame( array( 10, 11, 13, 14 ), $GLOBALS['myc_messaging_profile_batch_ids'] );
			$this->assertSame( array( 10, 11, 14 ), $GLOBALS['myc_messaging_user_cache_ids'] );
			$this->assertNotContains( 14, $GLOBALS['myc_messaging_get_userdata_ids'], 'Missing cached users must not trigger per-ID lookups.' );
		}

		public function test_list_threads_many_missing_wp_users_do_not_restore_n_plus_one_reads(): void {
			for ( $user_id = 1000; $user_id < 1100; $user_id++ ) {
				$GLOBALS['myc_messaging_profiles'][] = array( 'user_id' => $user_id, 'status' => 'active' );
				$GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'][] = array(
					'thread_id' => 1, 'user_id' => $user_id, 'status' => 'active', 'last_seen_message_id' => null,
				);
			}

			$result = $this->execute( 'fluent-messaging/list-threads', array( 'per_page' => 1 ) );
			$this->assertSame( array( 10, 11 ), array_column( $result['threads'][0]['participants'], 'user_id' ) );
			$this->assertCount( 102, $GLOBALS['myc_messaging_user_cache_ids'] );
			$this->assertSame( 1, $GLOBALS['myc_messaging_user_cache_calls'] );
			$this->assertSame( array(), array_values( array_filter(
				$GLOBALS['myc_messaging_get_userdata_ids'],
				static function( $user_id ) { return $user_id >= 1000; }
			) ) );

			$physical_query_ceiling = array_sum( $GLOBALS['myc_messaging_table_queries'] )
				+ $GLOBALS['myc_messaging_profile_queries']
				+ ( 2 * $GLOBALS['myc_messaging_user_cache_calls'] );
			$this->assertLessThanOrEqual( 7, $physical_query_ceiling );
		}

		public function test_list_threads_skips_hydration_for_empty_pages_or_empty_pivots(): void {
			$empty_page = $this->execute( 'fluent-messaging/list-threads', array( 'page' => 99 ) );
			$this->assertSame( array(), $empty_page['threads'] );
			$this->assertArrayNotHasKey( 'fcom_chat_thread_users', $GLOBALS['myc_messaging_table_queries'] );
			$this->assertSame( 1, $GLOBALS['myc_messaging_profile_queries'], 'Only member preflight may run.' );
			$this->assertSame( 0, $GLOBALS['myc_messaging_user_cache_calls'] );

			$GLOBALS['_test_user_caps'][] = 'manage_options';
			$GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'] = array();
			$GLOBALS['myc_messaging_table_queries'] = array();
			$GLOBALS['myc_messaging_profile_queries'] = 0;
			$result = $this->execute( 'fluent-messaging/list-threads', array() );
			$this->assertNotEmpty( $result['threads'] );
			$this->assertSame( array(), $result['threads'][0]['participants'] );
			$this->assertSame( 1, $GLOBALS['myc_messaging_table_queries']['fcom_chat_thread_users'] );
			$this->assertSame( 0, $GLOBALS['myc_messaging_profile_queries'] );
			$this->assertSame( 0, $GLOBALS['myc_messaging_user_cache_calls'] );
		}

		public function test_list_threads_batch_vendor_failures_use_typed_unavailable_error(): void {
			$GLOBALS['_test_user_caps'][] = 'manage_options';
			$GLOBALS['myc_messaging_fail_pivot_read'] = true;
			$this->assertSame( 'not_available', $this->execute( 'fluent-messaging/list-threads', array() )->get_error_code() );

			$GLOBALS['myc_messaging_fail_pivot_read'] = false;
			$GLOBALS['myc_messaging_profile_query_throw'] = true;
			$this->assertSame( 'not_available', $this->execute( 'fluent-messaging/list-threads', array() )->get_error_code() );
		}

		public function test_list_threads_primary_query_failures_use_typed_unavailable_error(): void {
			$GLOBALS['_test_user_caps'][] = 'manage_options';
			$GLOBALS['myc_messaging_fail_thread_count'] = true;
			$this->assertSame( 'not_available', $this->execute( 'fluent-messaging/list-threads', array() )->get_error_code() );

			$GLOBALS['myc_messaging_fail_thread_count'] = false;
			$GLOBALS['myc_messaging_invalid_thread_count'] = true;
			$this->assertSame( 'not_available', $this->execute( 'fluent-messaging/list-threads', array() )->get_error_code() );

			$GLOBALS['myc_messaging_invalid_thread_count'] = false;
			$GLOBALS['myc_messaging_fail_thread_read'] = true;
			$this->assertSame( 'not_available', $this->execute( 'fluent-messaging/list-threads', array() )->get_error_code() );

			$GLOBALS['myc_messaging_fail_thread_read'] = false;
			$GLOBALS['myc_messaging_invalid_thread_read'] = true;
			$this->assertSame( 'not_available', $this->execute( 'fluent-messaging/list-threads', array() )->get_error_code() );
		}

		public function test_participant_reads_succeed_and_outsider_cannot_enumerate_thread_ids(): void {
			$result = $this->execute( 'fluent-messaging/get-thread', array( 'id' => 1 ) );
			$this->assertSame( 1, $result['id'] );

			$GLOBALS['_test_current_user_id'] = 12;
			$existing = $this->execute( 'fluent-messaging/get-thread', array( 'id' => 1 ) );
			$missing  = $this->execute( 'fluent-messaging/get-thread', array( 'id' => 999 ) );
			$this->assertSame( 'not_found', $existing->get_error_code() );
			$this->assertSame( $existing->get_error_message(), $missing->get_error_message() );
		}

		public function test_inactive_profile_pivot_and_thread_all_fail_closed(): void {
			$GLOBALS['myc_messaging_profiles'][0]['status'] = 'blocked';
			$this->assertSame( 'not_found', $this->execute( 'fluent-messaging/get-thread', array( 'id' => 1 ) )->get_error_code() );

			$GLOBALS['myc_messaging_profiles'][0]['status'] = 'active';
			$GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'][0]['status'] = 'inactive';
			$this->assertSame( 'not_found', $this->execute( 'fluent-messaging/get-thread', array( 'id' => 1 ) )->get_error_code() );
			$this->assertSame( 'not_found', $this->execute( 'fluent-messaging/get-thread', array( 'id' => 3 ) )->get_error_code() );
		}

		public function test_admin_read_bypasses_member_and_pivot_but_not_active_thread_rule(): void {
			$GLOBALS['_test_current_user_id'] = 99;
			$GLOBALS['_test_user_caps']       = array( 'read', 'manage_options' );
			$GLOBALS['wp_test_users'][99]     = (object) array( 'ID' => 99, 'display_name' => 'Admin' );
			$this->assertSame( 1, $this->execute( 'fluent-messaging/get-thread', array( 'id' => 1 ) )['id'] );
			$this->assertSame( 'not_found', $this->execute( 'fluent-messaging/get-thread', array( 'id' => 3 ) )->get_error_code() );
		}

		public function test_admin_reads_propagate_unavailable_member_runtime(): void {
			$GLOBALS['_test_current_user_id'] = 99;
			$GLOBALS['_test_user_caps']       = array( 'read', 'manage_options' );
			$GLOBALS['wp_test_users'][99]     = (object) array( 'ID' => 99, 'display_name' => 'Admin' );
			$GLOBALS['myc_messaging_profile_query_throw'] = true;

			$this->assertSame( 'not_available', $this->execute( 'fluent-messaging/list-threads', array() )->get_error_code() );
			$this->assertSame( 'not_available', $this->execute( 'fluent-messaging/get-thread', array( 'id' => 1 ) )->get_error_code() );
		}

		public function test_send_uses_authenticated_sender_and_native_message_lifecycle(): void {
			$observed_message_id = null;
			add_action( 'fluent_messaging/after_add_message', static function( $message ) use ( &$observed_message_id ) {
				$observed_message_id = (int) $message->id;
			} );

			$result = $this->execute_callback( 'fluent-messaging/send-message', array(
				'thread_id' => 1,
				'text'      => 'authored',
				'user_id'   => 999,
				'sender_id' => 999,
				'identity'  => array( 'user_id' => 999 ),
			) );
			$this->assertTrue( $result['success'] );
			$stored_message = end( $GLOBALS['myc_messaging_tables']['fcom_chat_messages'] );
			$this->assertSame( 10, $stored_message['user_id'] );
			$this->assertSame( 'customer_ability', $stored_message['meta']['mycelium_origin'] );
			$this->assertMatchesRegularExpression( '/\A[a-f0-9]{64}\z/', $stored_message['meta']['mycelium_request'] );
			$this->assertSame( 2, $GLOBALS['myc_messaging_tables']['fcom_chat_threads'][0]['message_count'] );
			$this->assertSame( $result['id'], $result['message_id'] );
			$this->assertSame( 1, $GLOBALS['myc_messaging_message_model_creates'] );
			$this->assertSame( $result['id'], $observed_message_id );
			$this->assertSame( $result['id'], $GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'][0]['last_seen_message_id'] );
			$this->assertCount( 1, $GLOBALS['myc_messaging_dm_broadcasts'] );
			$this->assertSame( array( 1, 10, 'message' ), array_slice( $GLOBALS['myc_messaging_dm_broadcasts'][0], 0, 3 ) );
			$this->assertSame( $result['id'], $GLOBALS['myc_messaging_dm_broadcasts'][0][3]['message']['id'] );
			$this->assertSame( 10, $GLOBALS['myc_messaging_dm_broadcasts'][0][3]['message']['xprofile']['user_id'] );
			$this->assertArrayNotHasKey( 'meta', $GLOBALS['myc_messaging_dm_broadcasts'][0][3]['message'] );
			$this->assertArrayNotHasKey( 'api_key', $GLOBALS['myc_messaging_dm_broadcasts'][0][3]['message']['xprofile'] );
			$this->assertSame( 'dispatched', $result['delivery_state'] );
			$this->assertSame( array(), $result['warnings'] );
			$this->assertSame( array( 'id', 'user_id', 'display_name', 'avatar' ), $GLOBALS['myc_messaging_profile_fields'] );
			$this->assertCount( 0, $GLOBALS['myc_messaging_space_broadcasts'] );
		}

		public function test_admin_cannot_bypass_sender_participation(): void {
			$GLOBALS['_test_current_user_id'] = 12;
			$GLOBALS['_test_user_caps'][]     = 'manage_options';
			$this->assertSame( 'not_found', $this->execute( 'fluent-messaging/send-message', array( 'thread_id' => 1, 'text' => 'no' ) )->get_error_code() );
		}

		public function test_failed_native_message_create_has_no_partial_dispatch(): void {
			$GLOBALS['myc_messaging_fail_message_create'] = true;
			$before = count( $GLOBALS['myc_messaging_tables']['fcom_chat_messages'] );
			$result = $this->execute( 'fluent-messaging/send-message', array( 'thread_id' => 1, 'text' => 'fail' ) );
			$this->assertSame( 'create_failed', $result->get_error_code() );
			$this->assertCount( $before, $GLOBALS['myc_messaging_tables']['fcom_chat_messages'] );
			$this->assertCount( 0, $GLOBALS['myc_messaging_dm_broadcasts'] );
			$this->assertCount( 0, $GLOBALS['myc_messaging_space_broadcasts'] );
		}

		public function test_all_six_mvp_operations_reject_or_exclude_space_threads(): void {
			$list = $this->execute( 'fluent-messaging/list-threads', array() );
			$this->assertNotContains( 4, array_column( $list['threads'], 'id' ) );
			$this->assertSame( 'not_found', $this->execute( 'fluent-messaging/get-thread', array( 'id' => 4 ) )->get_error_code() );
			$this->assertSame( 'not_found', $this->execute( 'fluent-messaging/list-messages', array( 'thread_id' => 4 ) )->get_error_code() );
			$this->assertSame( 'not_found', $this->execute( 'fluent-messaging/send-message', array( 'thread_id' => 4, 'text' => 'no' ) )->get_error_code() );

			$GLOBALS['_test_user_caps'][] = 'manage_options';
			$this->assertSame( 'not_found', $this->execute( 'fluent-messaging/add-participant', array( 'thread_id' => 4, 'user_id' => 12 ) )->get_error_code() );
			$this->assertSame( 'ability_invalid_input', $this->execute_callback( 'fluent-messaging/create-thread', array( 'space_id' => 7 ) )->get_error_code() );
			$this->assertCount( 0, $GLOBALS['myc_messaging_dm_broadcasts'] );
			$this->assertCount( 0, $GLOBALS['myc_messaging_space_broadcasts'] );
		}

		public function test_post_persistence_failures_return_degraded_success_without_throwing(): void {
			add_action( 'fluent_messaging/after_add_message', static function() {
				throw new \RuntimeException( 'Injected hook failure.' );
			} );
			$hook = $this->execute( 'fluent-messaging/send-message', array( 'thread_id' => 1, 'text' => 'hook' ) );
			$this->assertTrue( $hook['success'] );
			$this->assertSame( 'degraded', $hook['delivery_state'] );
			$this->assertContains( 'after_add_message_failed', $hook['warnings'] );

			$GLOBALS['_wp_test_action_callbacks']['fluent_messaging/after_add_message'] = array();
			$GLOBALS['myc_messaging_fail_last_seen_update'] = true;
			$pivot = $this->execute( 'fluent-messaging/send-message', array( 'thread_id' => 1, 'text' => 'pivot' ) );
			$this->assertTrue( $pivot['success'] );
			$this->assertContains( 'last_seen_update_failed', $pivot['warnings'] );

			$GLOBALS['myc_messaging_fail_last_seen_update'] = false;
			$GLOBALS['myc_messaging_fail_message_load'] = true;
			$load = $this->execute( 'fluent-messaging/send-message', array( 'thread_id' => 1, 'text' => 'load' ) );
			$this->assertTrue( $load['success'] );
			$this->assertContains( 'realtime_payload_failed', $load['warnings'] );

			$GLOBALS['myc_messaging_fail_message_load'] = false;
			$GLOBALS['myc_messaging_fail_profile_fields'] = true;
			$profile = $this->execute( 'fluent-messaging/send-message', array( 'thread_id' => 1, 'text' => 'profile' ) );
			$this->assertTrue( $profile['success'] );
			$this->assertContains( 'realtime_payload_failed', $profile['warnings'] );

			$GLOBALS['myc_messaging_fail_profile_fields'] = false;
			$GLOBALS['myc_messaging_fail_dm_broadcast'] = true;
			$broadcast = $this->execute( 'fluent-messaging/send-message', array( 'thread_id' => 1, 'text' => 'broadcast' ) );
			$this->assertTrue( $broadcast['success'] );
			$this->assertContains( 'realtime_broadcast_failed', $broadcast['warnings'] );
		}

		public function test_create_exception_reports_unknown_persistence_and_unsafe_retry(): void {
			$GLOBALS['myc_messaging_fail_message_create'] = 'throw';
			$result = $this->execute( 'fluent-messaging/send-message', array( 'thread_id' => 1, 'text' => 'unknown' ) );
			$this->assertSame( 'message_state_unknown', $result->get_error_code() );
			$this->assertSame( 'unknown', $result->get_error_data()['persistence_state'] );
			$this->assertFalse( $result->get_error_data()['retry_safe'] );
		}

		public function test_send_request_key_replays_once_and_rejects_changed_input(): void {
			$events = 0;
			add_action( 'fluent_messaging/after_add_message', static function() use ( &$events ) {
				++$events;
			} );
			$key    = 'send-replay-00000001';
			$before = count( $GLOBALS['myc_messaging_tables']['fcom_chat_messages'] );
			$first  = $this->execute( 'fluent-messaging/send-message', array( 'thread_id' => 1, 'text' => 'once', 'request_key' => $key ) );
			$replay = $this->execute( 'fluent-messaging/send-message', array( 'thread_id' => 1, 'text' => 'once', 'request_key' => $key ) );

			$this->assertSame( $first, $replay );
			$this->assertCount( $before + 1, $GLOBALS['myc_messaging_tables']['fcom_chat_messages'] );
			$this->assertSame( 1, $events );
			$conflict = $this->execute( 'fluent-messaging/send-message', array( 'thread_id' => 1, 'text' => 'changed', 'request_key' => $key ) );
			$this->assertSame( 'idempotency_conflict', $conflict->get_error_code() );
		}

		public function test_insert_then_throw_claim_blocks_duplicate_retry(): void {
			$key    = 'send-unknown-0000001';
			$before = count( $GLOBALS['myc_messaging_tables']['fcom_chat_messages'] );
			$GLOBALS['myc_messaging_fail_message_create'] = 'insert_then_throw';
			$first = $this->execute( 'fluent-messaging/send-message', array( 'thread_id' => 1, 'text' => 'uncertain', 'request_key' => $key ) );
			$this->assertSame( 'message_state_unknown', $first->get_error_code() );
			$this->assertCount( $before + 1, $GLOBALS['myc_messaging_tables']['fcom_chat_messages'] );

			$GLOBALS['myc_messaging_fail_message_create'] = false;
			$retry = $this->execute( 'fluent-messaging/send-message', array( 'thread_id' => 1, 'text' => 'uncertain', 'request_key' => $key ) );
			$this->assertSame( 'request_in_progress', $retry->get_error_code() );
			$this->assertFalse( $retry->get_error_data()['retry_safe'] );
			$this->assertCount( $before + 1, $GLOBALS['myc_messaging_tables']['fcom_chat_messages'] );
		}

		public function test_message_meta_is_object_safe_and_secret_redacted(): void {
			$result = $this->execute( 'fluent-messaging/list-messages', array( 'thread_id' => 1 ) );
			$this->assertSame( 'visible', $result['messages'][0]['meta']['safe'] );
			$this->assertNotSame( 'secret-value', $result['messages'][0]['meta']['api_key'] );
			$this->assertSame( 'hello', $result['messages'][0]['message'] );
			$this->assertSame( 1, $result['messages'][0]['thread_id'] );
			$this->assertSame( 20, $result['per_page'] );

			$object_payload = serialize( array( 'payload' => new \stdClass() ) );
			$this->assertSame( array( 'payload' => null ), fluent_abilities_messaging_safe_meta( $object_payload ) );
		}

		public function test_list_messages_denies_outsider_and_paginates_admin_results(): void {
			$GLOBALS['_test_current_user_id'] = 12;
			$denied = $this->execute( 'fluent-messaging/list-messages', array( 'thread_id' => 1 ) );
			$this->assertSame( 'not_found', $denied->get_error_code() );

			$GLOBALS['myc_messaging_tables']['fcom_chat_messages'][] = array(
				'id' => 60, 'thread_id' => 1, 'user_id' => 10, 'text' => 'second', 'meta' => null,
				'created_at' => '2026-07-13 00:00:01', 'updated_at' => '2026-07-13 00:00:01',
			);
			$GLOBALS['_test_current_user_id'] = 99;
			$GLOBALS['_test_user_caps']       = array( 'read', 'manage_options' );
			$GLOBALS['wp_test_users'][99]     = (object) array( 'ID' => 99, 'display_name' => 'Admin' );
			$page_two = $this->execute( 'fluent-messaging/list-messages', array( 'thread_id' => 1, 'page' => 2, 'per_page' => 1 ) );
			$this->assertSame( 2, $page_two['total'] );
			$this->assertSame( array( 60 ), array_column( $page_two['messages'], 'id' ) );
		}

		public function test_create_validates_every_member_before_write_and_cleans_partial_creation(): void {
			$GLOBALS['_test_user_caps'][] = 'manage_options';
			$before = count( $GLOBALS['myc_messaging_tables']['fcom_chat_threads'] );
			$invalid = $this->execute( 'fluent-messaging/create-thread', array( 'participant_ids' => array( 999 ) ) );
			$this->assertSame( 'not_found', $invalid->get_error_code() );
			$this->assertCount( $before, $GLOBALS['myc_messaging_tables']['fcom_chat_threads'] );

			$GLOBALS['myc_messaging_fail_pivot_at'] = 2;
			$partial = $this->execute( 'fluent-messaging/create-thread', array( 'participant_ids' => array( 11 ) ) );
			$this->assertSame( 'create_failed', $partial->get_error_code() );
			$this->assertCount( $before, $GLOBALS['myc_messaging_tables']['fcom_chat_threads'] );
			$this->assertCount( 6, $GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'] );
			$this->assertSame( 'succeeded', $partial->get_error_data()['rollback_state'] );
		}

		public function test_create_reports_begin_commit_and_rollback_uncertainty(): void {
			$GLOBALS['_test_user_caps'][] = 'manage_options';
			$GLOBALS['myc_messaging_fail_begin'] = true;
			$begin = $this->execute( 'fluent-messaging/create-thread', array( 'participant_ids' => array( 11 ) ) );
			$this->assertSame( 'create_transaction_failed', $begin->get_error_code() );
			$this->assertSame( 'not_started', $begin->get_error_data()['persistence_state'] );

			$GLOBALS['myc_messaging_fail_begin']    = false;
			$GLOBALS['myc_messaging_fail_commit']   = true;
			$GLOBALS['myc_messaging_fail_rollback'] = true;
			$key       = 'thread-unknown-000001';
			$uncertain = $this->execute( 'fluent-messaging/create-thread', array( 'participant_ids' => array( 11 ), 'request_key' => $key ) );
			$this->assertSame( 'create_transaction_commit_failed', $uncertain->get_error_code() );
			$this->assertSame( 'unknown', $uncertain->get_error_data()['persistence_state'] );
			$this->assertFalse( $uncertain->get_error_data()['retry_safe'] );
			$this->assertSame( 'failed', $uncertain->get_error_data()['rollback_state'] );
			$thread_count = count( $GLOBALS['myc_messaging_tables']['fcom_chat_threads'] );
			$GLOBALS['myc_messaging_fail_commit']   = false;
			$GLOBALS['myc_messaging_fail_rollback'] = false;
			$retry = $this->execute( 'fluent-messaging/create-thread', array( 'participant_ids' => array( 11 ), 'request_key' => $key ) );
			$this->assertSame( 'request_in_progress', $retry->get_error_code() );
			$this->assertCount( $thread_count, $GLOBALS['myc_messaging_tables']['fcom_chat_threads'] );
		}

		public function test_create_commit_acknowledgement_loss_retains_claim_after_successful_rollback_response(): void {
			$GLOBALS['_test_user_caps'][] = 'manage_options';
			$key          = 'thread-ack-lost-0001';
			$before_count = count( $GLOBALS['myc_messaging_tables']['fcom_chat_threads'] );
			$GLOBALS['myc_messaging_commit_applied_ack_lost'] = true;

			$uncertain = $this->execute( 'fluent-messaging/create-thread', array( 'participant_ids' => array( 11 ), 'request_key' => $key ) );
			$this->assertSame( 'create_transaction_commit_failed', $uncertain->get_error_code() );
			$this->assertSame( 'unknown', $uncertain->get_error_data()['persistence_state'] );
			$this->assertFalse( $uncertain->get_error_data()['retry_safe'] );
			$this->assertSame( 'succeeded', $uncertain->get_error_data()['rollback_state'] );
			$this->assertCount( $before_count + 1, $GLOBALS['myc_messaging_tables']['fcom_chat_threads'] );

			$GLOBALS['myc_messaging_commit_applied_ack_lost'] = false;
			$retry = $this->execute( 'fluent-messaging/create-thread', array( 'participant_ids' => array( 11 ), 'request_key' => $key ) );
			$this->assertSame( 'request_in_progress', $retry->get_error_code() );
			$this->assertCount( $before_count + 1, $GLOBALS['myc_messaging_tables']['fcom_chat_threads'] );
		}

		public function test_create_thread_request_key_replays_one_thread(): void {
			$GLOBALS['_test_user_caps'][] = 'manage_options';
			$key           = 'thread-replay-000001';
			$before_threads = count( $GLOBALS['myc_messaging_tables']['fcom_chat_threads'] );
			$before_pivots  = count( $GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'] );
			$first = $this->execute( 'fluent-messaging/create-thread', array( 'title' => 'Once', 'participant_ids' => array( 11 ), 'request_key' => $key ) );
			$again = $this->execute( 'fluent-messaging/create-thread', array( 'title' => 'Once', 'participant_ids' => array( 11 ), 'request_key' => $key ) );

			$this->assertSame( $first, $again );
			$this->assertCount( $before_threads + 1, $GLOBALS['myc_messaging_tables']['fcom_chat_threads'] );
			$this->assertCount( $before_pivots + 2, $GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'] );
			$conflict = $this->execute( 'fluent-messaging/create-thread', array( 'title' => 'Changed', 'participant_ids' => array( 11 ), 'request_key' => $key ) );
			$this->assertSame( 'idempotency_conflict', $conflict->get_error_code() );
		}

		public function test_create_rejects_duplicates_and_bounds_then_creates_valid_private_thread(): void {
			$GLOBALS['_test_user_caps'][] = 'manage_options';
			$before        = count( $GLOBALS['myc_messaging_tables']['fcom_chat_threads'] );
			$before_pivots = count( $GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'] );
			$claim_count   = count( array_filter( array_keys( $GLOBALS['_wp_options_store'] ), static function ( $name ) {
				return str_starts_with( $name, 'mycelium_fm_request_' );
			} ) );

			foreach ( array( array(), array( 10 ), array( 11, 12 ), array( 11, 11 ) ) as $participants ) {
				$this->assertSame(
					'ability_invalid_input',
					$this->execute( 'fluent-messaging/create-thread', array( 'participant_ids' => $participants ) )->get_error_code()
				);
			}
			$this->assertSame( 'ability_invalid_input', $this->execute( 'fluent-messaging/create-thread', array( 'title' => str_repeat( 'x', 201 ) ) )->get_error_code() );
			$this->assertSame( 'ability_invalid_input', $this->execute_callback( 'fluent-messaging/create-thread', array( 'space_id' => 7 ) )->get_error_code() );
			$this->assertCount( $before, $GLOBALS['myc_messaging_tables']['fcom_chat_threads'] );
			$this->assertCount( $before_pivots, $GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'] );
			$this->assertSame( $claim_count, count( array_filter( array_keys( $GLOBALS['_wp_options_store'] ), static function ( $name ) {
				return str_starts_with( $name, 'mycelium_fm_request_' );
			} ) ) );

			$result = $this->execute( 'fluent-messaging/create-thread', array( 'title' => 'Safe', 'participant_ids' => array( 11 ) ) );
			$this->assertTrue( $result['success'] );
			$created = array_values( array_filter( $GLOBALS['myc_messaging_tables']['fcom_chat_threads'], static function( $row ) use ( $result ) {
				return $row['id'] === $result['thread_id'];
			} ) );
			$this->assertNull( $created[0]['space_id'] );
			$pivots = array_values( array_filter( $GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'], static function( $row ) use ( $result ) {
				return $row['thread_id'] === $result['thread_id'];
			} ) );
			$this->assertSame( array( 10, 11 ), array_column( $pivots, 'user_id' ) );
		}

		public function test_add_participant_is_admin_only_and_validates_both_identity_layers(): void {
			$this->assertSame( 'rest_forbidden', $this->execute( 'fluent-messaging/add-participant', array( 'thread_id' => 1, 'user_id' => 12 ) )->get_error_code() );

			$GLOBALS['_test_user_caps'][] = 'manage_options';
			$missing_wp = $this->execute( 'fluent-messaging/add-participant', array( 'thread_id' => 1, 'user_id' => 999 ) );
			$inactive   = $this->execute( 'fluent-messaging/add-participant', array( 'thread_id' => 1, 'user_id' => 13 ) );
			$this->assertSame( $missing_wp->get_error_message(), $inactive->get_error_message() );

			$added = $this->execute( 'fluent-messaging/add-participant', array( 'thread_id' => 1, 'user_id' => 12 ) );
			$this->assertTrue( $added['success'] );
			$this->assertFalse( $added['already_present'] );
			$again = $this->execute( 'fluent-messaging/add-participant', array( 'thread_id' => 1, 'user_id' => 12 ) );
			$this->assertTrue( $again['already_present'] );
		}

		public function test_add_participant_handles_vendor_failure_and_concurrent_idempotent_race(): void {
			$GLOBALS['_test_user_caps'][]          = 'manage_options';
			$GLOBALS['myc_messaging_fail_pivot_at'] = 1;
			$failed = $this->execute( 'fluent-messaging/add-participant', array( 'thread_id' => 1, 'user_id' => 12 ) );
			$this->assertSame( 'create_failed', $failed->get_error_code() );

			$GLOBALS['myc_messaging_pivot_attempts']              = 0;
			$GLOBALS['myc_messaging_concurrent_pivot_on_failure'] = true;
			$raced = $this->execute( 'fluent-messaging/add-participant', array( 'thread_id' => 1, 'user_id' => 12 ) );
			$this->assertTrue( $raced['success'] );
			$this->assertTrue( $raced['already_present'] );
		}

		public function test_target_schemas_reject_unknown_identity_fields_and_declare_bounds(): void {
			$send = $GLOBALS['_wp_registered_abilities']['fluent-messaging/send-message']['input_schema'];
			$this->assertFalse( $send['additionalProperties'] );
			$this->assertSame( 5000, $send['properties']['text']['maxLength'] );
			$this->assertContains( 'request_key', $send['required'] );
			$this->assertArrayNotHasKey( 'user_id', $send['properties'] );
			$this->assertSame(
				'ability_invalid_input',
				$this->execute( 'fluent-messaging/send-message', array( 'thread_id' => 1, 'text' => 'no', 'user_id' => 999 ) )->get_error_code()
			);

			$defence_in_depth = $this->execute_callback( 'fluent-messaging/send-message', array( 'thread_id' => 1, 'text' => 'authored', 'user_id' => 999 ) );
			$this->assertSame( 10, $defence_in_depth['user_id'] );

			$create = $GLOBALS['_wp_registered_abilities']['fluent-messaging/create-thread']['input_schema'];
			$this->assertTrue( $create['properties']['participant_ids']['uniqueItems'] );
			$this->assertSame( 1, $create['properties']['participant_ids']['minItems'] );
			$this->assertSame( 1, $create['properties']['participant_ids']['maxItems'] );
			$this->assertContains( 'participant_ids', $create['required'] );
			$this->assertContains( 'request_key', $create['required'] );
			$this->assertArrayNotHasKey( 'space_id', $create['properties'] );
			$this->assertArrayNotHasKey( 'provider', $create['properties'] );
			$GLOBALS['_test_user_caps'][] = 'manage_options';
			$this->assertSame(
				'ability_invalid_input',
				$this->execute_callback( 'fluent-messaging/create-thread', array( 'provider' => 'spoofed-ai' ) )->get_error_code()
			);
		}

		public function test_admin_only_messaging_descriptions_match_the_outer_gate(): void {
			foreach ( array(
				'fluent-messaging/get-messaging-stats',
				'fluent-messaging/create-thread',
				'fluent-messaging/update-thread',
				'fluent-messaging/delete-thread',
				'fluent-messaging/add-participant',
				'fluent-messaging/remove-participant',
				'fluent-messaging/update-message',
				'fluent-messaging/delete-message',
				'fluent-messaging/mark-thread-read',
			) as $slug ) {
				$this->assertStringStartsWith( 'Administrator-only:', $GLOBALS['_wp_registered_abilities'][ $slug ]['description'] );
			}
			$this->assertStringNotContainsString( "level => 'write'", file_get_contents( dirname( __DIR__, 2 ) . '/includes/abilities/fluent/includes/messaging/abilities-v2.php' ) );
		}

		public function test_direct_execution_cannot_bypass_any_admin_only_messaging_gate(): void {
			$GLOBALS['_test_user_caps'] = array( 'read' );
			$before_tables  = $GLOBALS['myc_messaging_tables'];
			$before_options = $GLOBALS['_wp_options_store'];
			$attempts = array(
				'fluent-messaging/get-messaging-stats' => array(),
				'fluent-messaging/create-thread'      => array( 'participant_ids' => array( 11 ) ),
				'fluent-messaging/update-thread'      => array( 'id' => 1, 'title' => 'forged' ),
				'fluent-messaging/delete-thread'      => array( 'id' => 2 ),
				'fluent-messaging/add-participant'    => array( 'thread_id' => 1, 'user_id' => 12 ),
				'fluent-messaging/remove-participant' => array( 'thread_id' => 1, 'user_id' => 10 ),
				'fluent-messaging/update-message'     => array( 'id' => 50, 'text' => 'forged' ),
				'fluent-messaging/delete-message'     => array( 'id' => 50 ),
				'fluent-messaging/mark-thread-read'   => array( 'thread_id' => 1 ),
			);

			foreach ( $attempts as $slug => $input ) {
				$result = $this->execute_callback( $slug, $input );
				$this->assertTrue( is_wp_error( $result ), $slug . ' must reject direct execution.' );
				$this->assertSame( 'rest_forbidden', $result->get_error_code(), $slug );
			}

			$this->assertSame( $before_tables, $GLOBALS['myc_messaging_tables'] );
			$this->assertSame( $before_options, $GLOBALS['_wp_options_store'], 'Denials must not create idempotency claims.' );
		}
	}
}
