<?php
/**
 * Abilities admin saves report their persisted outcome truthfully.
 *
 * @package WickedEvolutions\McpAdapter\Tests
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Admin\Tabs;

use WickedEvolutions\McpAdapter\Admin\PermissionManager;
use WickedEvolutions\McpAdapter\Admin\Tabs\AbilitiesTab;
use WickedEvolutions\McpAdapter\Tests\RedirectException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class AbilitiesTabPersistenceTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_test_options']            = array();
		$GLOBALS['wp_test_fail_update_option'] = array();
		$GLOBALS['wp_test_caps']               = array( 'manage_options' => true );
		$GLOBALS['wp_test_redirect']           = null;
		$GLOBALS['wp_test_abilities']          = array(
			'test/ability' => new \WP_Ability( 'test/ability', array(
				'meta' => array( 'mcp' => array( 'public' => true ) ),
			) ),
		);
		$_GET  = array();
		$_POST = array(
			'mcp_adapter_abilities_nonce' => 'test-nonce',
			'mcp_abilities_enabled'        => array( 'test/ability' ),
		);
		PermissionManager::clear_cache();
	}

	protected function tear_down(): void {
		$GLOBALS['wp_test_fail_update_option'] = array();
		$GLOBALS['wp_test_abilities']          = array();
		$_GET                                  = array();
		$_POST                                 = array();
		PermissionManager::clear_cache();
		parent::tear_down();
	}

	public function test_failed_save_redirects_to_error_and_keeps_previous_settings(): void {
		$GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ] = array(
			'test/ability' => array( 'enabled' => false ),
		);
		$GLOBALS['wp_test_fail_update_option'][ PermissionManager::OPTION_NAME ] = true;

		try {
			AbilitiesTab::handle_save_abilities();
			$this->fail( 'Expected redirect sentinel.' );
		} catch ( RedirectException $exception ) {
			$this->assertStringContainsString( 'save_error=1', $exception->getMessage() );
			$this->assertStringNotContainsString( 'updated=1', $exception->getMessage() );
		}

		$this->assertFalse( $GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ]['test/ability']['enabled'] );

		$_GET = array( 'save_error' => '1' );
		ob_start();
		AbilitiesTab::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Ability settings could not be saved', $html );
		$this->assertStringNotContainsString( 'Ability settings saved.', $html );
	}

	public function test_successful_save_redirects_to_success(): void {
		try {
			AbilitiesTab::handle_save_abilities();
			$this->fail( 'Expected redirect sentinel.' );
		} catch ( RedirectException $exception ) {
			$this->assertStringContainsString( 'updated=1', $exception->getMessage() );
			$this->assertStringNotContainsString( 'save_error=1', $exception->getMessage() );
		}

		$this->assertTrue( $GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ]['test/ability']['enabled'] );
	}
}
