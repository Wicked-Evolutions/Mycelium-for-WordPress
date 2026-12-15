<?php

namespace FluentForm\App\Models {
	final class Form {
		public static array $ids = array( 7 );

		public static function find( int $id ): ?object {
			return in_array( $id, self::$ids, true ) ? (object) array( 'id' => $id ) : null;
		}
	}
}

namespace FluentForm\App\Modules\Acl {
	final class Acl {
		public static bool $allowed = true;
		public static array $calls = array();

		public static function hasPermission( string $permission, int $form ): bool {
			self::$calls[] = array( $permission, $form );
			return self::$allowed;
		}
	}
}

namespace {
	class_alias( Myc_Test_Ability::class, 'WP_Ability' );

	function mycelium_permission_gate(): callable {
		return static function ( string $name, string $module, string $operation ): bool {
			return $GLOBALS['myc_forms_test_store_gate'] && array( 'fluent-forms/export-entries', 'forms', 'read' ) === func_get_args();
		};
	}

	function wp_validate_auth_cookie( $cookie = '', $scheme = '' ) {
		return 'logged_in' === $scheme ? $GLOBALS['myc_forms_test_cookie'] : false;
	}

	function is_ssl(): bool {
		return $GLOBALS['myc_forms_test_https'] ?? true;
	}

	function rest_url( string $path ): string {
		return 'https://example.com/wp-json/' . $path;
	}

	function wp_get_current_user(): object {
		return (object) array( 'ID' => get_current_user_id(), 'roles' => $GLOBALS['myc_forms_test_roles'] );
	}

	function has_filter( string $hook, $callback = false ) {
		foreach ( $GLOBALS['_wp_test_filter_callbacks'][ $hook ] ?? array() as $item ) {
			if ( false === $callback || $callback === $item['callback'] ) {
				return $item['priority'];
			}
		}
		return false;
	}

	function oauth_log_boundary( string $event, array $metadata ): void {}

	final class MyceliumFormsExportDatabaseFixture {
		public string $prefix = 'wp_';
		public string $last_error = '';
		public array $entries = array();
		public ?object $grant = null;
		public array $calls = array();
		public bool $fail_read = false;
		private array $params = array();
		private bool $quiet = false;

		public function suppress_errors( bool $quiet ): bool {
			$prior = $this->quiet;
			$this->quiet = $quiet;
			return $prior;
		}

		public function prepare( string $query, ...$args ): string {
			$this->params = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
			$this->calls[] = array( $query, $this->params );
			return $query;
		}

		public function get_row( string $query ): ?object {
			$this->last_error = $this->fail_read ? 'synthetic database error' : '';
			return $this->grant;
		}

		public function get_results( string $query, string $mode ): array {
			$this->last_error = $this->fail_read ? 'synthetic database error' : '';
			if ( $this->fail_read ) {
				return array();
			}
			$values = $this->params;
			array_shift( $values ); // Table.
			$form = array_shift( $values );
			$limit = array_pop( $values );
			$status = str_contains( $query, 'status = %s' ) ? array_shift( $values ) : null;
			$from = str_contains( $query, 'created_at >= %s' ) ? array_shift( $values ) : null;
			$to = str_contains( $query, 'created_at <= %s' ) ? array_shift( $values ) : null;
			$ids = str_contains( $query, 'id IN (' ) ? $values : null;
			$result = array();
			foreach ( $this->entries as $entry ) {
				if ( $form !== $entry['form_id'] || ( null !== $status && $status !== $entry['status'] )
					|| ( null !== $from && $entry['created_at'] < $from )
					|| ( null !== $to && $entry['created_at'] > $to )
					|| ( null !== $ids && ! in_array( $entry['id'], $ids, true ) ) ) {
					continue;
				}
				$entry['response_bytes'] = strlen( $entry['response'] );
				$entry['response_digest'] = $entry['response_bytes'] <= 65536 ? hash( 'sha256', $entry['response'] ) : null;
				if ( ! str_contains( $query, 'THEN response END AS response' ) ) {
					unset( $entry['response'] );
				}
				$result[] = $entry;
			}
			usort( $result, static fn( array $a, array $b ): int => $a['id'] <=> $b['id'] );
			return array_slice( $result, 0, $limit );
		}
	}
}
