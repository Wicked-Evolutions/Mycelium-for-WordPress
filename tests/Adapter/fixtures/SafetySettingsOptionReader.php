<?php
/**
 * Simulate the durable site options SELECT used by redaction restore tests.
 *
 * @package WickedEvolutions\McpAdapter\Tests
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Fixtures;

final class SafetySettingsOptionReader {
	public string $options = 'wp_options';
	public string $last_error = '';
	public bool $fail_read = false;
	private array $names = array();

	public function prepare( string $query, string $table, string ...$names ): string {
		$this->names = $names;
		return $query;
	}

	public function get_results( string $query, string $mode ): array {
		$this->last_error = $this->fail_read ? 'fixture database read error' : '';
		if ( $this->fail_read ) {
			return array();
		}
		$rows = array();
		foreach ( $this->names as $name ) {
			if ( array_key_exists( $name, $GLOBALS['wp_test_options'] ) ) {
				$rows[] = array( 'option_name' => $name, 'option_value' => maybe_serialize( $GLOBALS['wp_test_options'][ $name ] ) );
			}
		}
		return $rows;
	}
}
