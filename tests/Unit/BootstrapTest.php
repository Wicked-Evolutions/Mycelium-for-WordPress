<?php
/**
 * Unit Tests — Kernel bootstrap (Stage 1.1).
 *
 * Verifies the skeleton seams that issue #2 establishes are present and shaped
 * correctly without needing a full WordPress boot: the main file parses, its
 * constants are guarded, the PHP floor is declared, and the PSR-4 namespace
 * resolves through the test autoloader.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

class BootstrapTest extends TestCase {

	/** @var string Absolute path to the main plugin file. */
	private function main_file(): string {
		return dirname( __DIR__, 2 ) . '/mycelium.php';
	}

	public function test_main_plugin_file_exists() {
		$this->assertFileExists( $this->main_file() );
	}

	public function test_main_plugin_file_parses() {
		// php -l equivalent: a parse error makes php_check_syntax-style lint fail.
		$output     = array();
		$return_var = 0;
		exec( 'php -l ' . escapeshellarg( $this->main_file() ) . ' 2>&1', $output, $return_var );
		$this->assertSame( 0, $return_var, implode( "\n", $output ) );
	}

	public function test_header_declares_php_82_floor() {
		$contents = file_get_contents( $this->main_file() );
		$this->assertMatchesRegularExpression(
			'/Requires PHP:\s*8\.2/',
			$contents,
			'Main file must declare the ratified PHP 8.2 floor.'
		);
	}

	public function test_header_declares_network_true() {
		$contents = file_get_contents( $this->main_file() );
		$this->assertMatchesRegularExpression( '/Network:\s*true/', $contents );
	}

	public function test_license_header_line_is_deferred_with_tbd() {
		$contents = file_get_contents( $this->main_file() );
		// Slot 4 deferred: no active "License: GPL-..." header line yet, a TBD note instead.
		$this->assertStringContainsString( 'License: TBD', $contents );
		$this->assertDoesNotMatchRegularExpression( '/^\s*\*\s*License:\s*GPL-2\.0/m', $contents );
	}

	public function test_constants_are_guarded() {
		$contents = file_get_contents( $this->main_file() );
		foreach ( array( 'MYCELIUM_VERSION', 'MYCELIUM_PATH', 'MYCELIUM_URL' ) as $const ) {
			$this->assertMatchesRegularExpression(
				'/!\s*defined\(\s*\'' . preg_quote( $const, '/' ) . '\'\s*\)/',
				$contents,
				"$const must be guarded with ! defined()."
			);
		}
	}

	public function test_main_file_declares_psr4_autoloader_for_namespace() {
		// The bootstrap encodes the PSR-4 mapping with an spl fallback. Since the
		// Stage 3 Abilities MCP Adapter move, TWO prefixes are wired (mirroring
		// composer.json): WickedEvolutions\Mycelium\ -> src/ and
		// WickedEvolutions\McpAdapter\ -> src/McpAdapter/. Assert both prefixes,
		// both base dirs, and the spl fallback are present — independent of which
		// classes exist yet.
		$contents = file_get_contents( $this->main_file() );
		$this->assertStringContainsString( "WickedEvolutions\\\\Mycelium\\\\", $contents );
		$this->assertStringContainsString( "WickedEvolutions\\\\McpAdapter\\\\", $contents );
		$this->assertStringContainsString( 'spl_autoload_register', $contents );
		// The base dirs are mapped as PSR-4 roots and joined to MYCELIUM_PATH.
		$this->assertMatchesRegularExpression( "/'src\/'/", $contents );
		$this->assertMatchesRegularExpression( "/'src\/McpAdapter\/'/", $contents );
		$this->assertMatchesRegularExpression( '/MYCELIUM_PATH\s*\.\s*\$base_dir/', $contents );
	}

	public function test_composer_declares_psr4_mcp_adapter_namespace() {
		// Stage 3: the moved Abilities MCP Adapter subsystem keeps its
		// WickedEvolutions\McpAdapter\ namespace, mapped to src/McpAdapter/.
		$composer = json_decode( file_get_contents( dirname( __DIR__, 2 ) . '/composer.json' ), true );
		$this->assertSame(
			'src/McpAdapter/',
			$composer['autoload']['psr-4']['WickedEvolutions\\McpAdapter\\'] ?? null
		);
	}

	public function test_composer_declares_psr4_root() {
		$composer = json_decode( file_get_contents( dirname( __DIR__, 2 ) . '/composer.json' ), true );
		$this->assertSame(
			'src/',
			$composer['autoload']['psr-4']['WickedEvolutions\\Mycelium\\'] ?? null
		);
	}

	public function test_composer_declares_php_82_floor() {
		$composer = json_decode( file_get_contents( dirname( __DIR__, 2 ) . '/composer.json' ), true );
		$this->assertSame( '>=8.2', $composer['require']['php'] ?? null );
	}

	public function test_boot_order_seams_present_in_order() {
		$contents = file_get_contents( $this->main_file() );
		$seams    = array(
			'wp_abilities_api_categories_init',
			'wp_abilities_api_init',
			'register_activation_hook',
			'register_deactivation_hook',
		);
		$last_pos = -1;
		foreach ( $seams as $seam ) {
			$pos = strpos( $contents, $seam );
			$this->assertNotFalse( $pos, "Boot seam '$seam' must be present." );
			$this->assertGreaterThan( $last_pos, $pos, "Boot seam '$seam' is out of order." );
			$last_pos = $pos;
		}
	}
}
