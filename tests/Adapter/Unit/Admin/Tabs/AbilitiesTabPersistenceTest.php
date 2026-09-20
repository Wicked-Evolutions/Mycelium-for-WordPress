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
		$GLOBALS['wp_test_is_network_admin']  = false;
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
		$GLOBALS['wp_test_is_network_admin']  = false;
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

	public function test_mcp_catalog_uses_requested_page_size_and_keeps_search(): void {
		for ( $i = 0; $i < 251; $i++ ) {
			$name = sprintf( 'test/paged-%03d', $i );
			$GLOBALS['wp_test_abilities'][ $name ] = new \WP_Ability( $name, array( 'label' => $name, 'meta' => array( 'mcp' => array( 'public' => true ) ) ) );
		}
		$method = new \ReflectionMethod( AbilitiesTab::class, 'filtered_catalog' );
		foreach ( array( 10, 20, 50, 100, 150, 300 ) as $size ) {
			$_GET = array( 'subtab' => 'mcp-access', 'ability_query' => 'paged-', 'per_page' => (string) $size );
			$result = $method->invoke( null );
			$this->assertCount( min( $size, 251 ), $result['items'] );
			$this->assertSame( 251, $result['total'] );
		}
		$_GET['per_page'] = '150'; $_GET['ability_page'] = '2';
		$result = $method->invoke( null );
		$this->assertCount( 101, $result['items'] );
		$this->assertSame( 'test/paged-150', $result['items'][0]['name'] );
		ob_start(); AbilitiesTab::render(); $html = html_entity_decode( (string) ob_get_clean(), ENT_QUOTES );
		$this->assertStringContainsString( '151–251 of 251', $html );
		$this->assertStringContainsString( 'name="per_page" value="150"', $html );
		$this->assertStringContainsString( 'ability_query=paged-', $html );
	}

	public function test_explicit_access_patch_preserves_unseen_settings(): void {
		$GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ] = array(
			'test/ability' => array( 'enabled' => true ),
			'test/unseen' => array( 'enabled' => false ),
		);
		PermissionManager::clear_cache();
		$this->assertSame( 'saved', AbilitiesTab::patch_access( '{"test/ability":"blocked"}', true, true ) );
		$this->assertFalse( PermissionManager::is_enabled( 'test/ability' ) );
		$this->assertFalse( PermissionManager::is_enabled( 'test/unseen' ) );
	}

	public function test_explicit_access_patch_rejects_bad_nonce_without_write(): void {
		$this->assertSame( 'invalid_nonce', AbilitiesTab::patch_access( '{"test/ability":"blocked"}', false, true ) );
		$this->assertArrayNotHasKey( PermissionManager::OPTION_NAME, $GLOBALS['wp_test_options'] );
	}

	public function test_successful_patch_receipt_is_bound_to_the_submitted_draft_transaction(): void {
		$transaction = 'mcpDraftTransaction_123';
		$_POST = array(
			AbilitiesTab::ACCESS_NONCE_FIELD => 'test-nonce',
			AbilitiesTab::ACCESS_CHANGES_FIELD => '{"test/ability":"blocked"}',
			AbilitiesTab::ACCESS_TRANSACTION_FIELD => $transaction,
		);
		try { AbilitiesTab::handle_patch_access(); $this->fail( 'Expected redirect sentinel.' ); } catch ( RedirectException $e ) {
			parse_str( (string) parse_url( $e->getMessage(), PHP_URL_QUERY ), $query );
			$this->assertArrayHasKey( 'mcp_access_ack', $query );
			$receipt = json_decode( (string) base64_decode( rawurldecode( (string) $query['mcp_access_ack'] ), true ), true );
			$this->assertSame( $transaction, $receipt['transaction'] ?? null );
			$this->assertSame( array( 'test/ability' => 'blocked' ), $receipt['changes'] ?? null );
		}
	}

	public function test_network_context_renders_a_distinct_authoritatively_readonly_draft_form(): void {
		ob_start(); AbilitiesTab::render(); $site = (string) ob_get_clean();
		preg_match( '/data-mcp-access-scope="([^"]+)"/', $site, $site_scope );
		$GLOBALS['wp_test_is_network_admin'] = true;
		ob_start(); AbilitiesTab::render(); $network = (string) ob_get_clean();
		preg_match( '/data-mcp-access-scope="([^"]+)"/', $network, $network_scope );
		$this->assertStringContainsString( 'data-mcp-access-readonly="true"', $network );
		$this->assertStringContainsString( 'disabled', $network );
		$this->assertNotSame( $site_scope[1] ?? '', $network_scope[1] ?? '' );
	}

	public function test_mcp_access_catalog_has_selectable_rows_and_a_reviewable_bulk_control_surface(): void {
		ob_start(); AbilitiesTab::render(); $html = (string) ob_get_clean();
		$this->assertStringContainsString( 'data-mcp-access-select-page', $html );
		$this->assertStringContainsString( 'data-mcp-access-select="test/ability"', $html );
		$this->assertStringContainsString( 'data-mcp-access-bulk="allowed"', $html );
		$this->assertStringContainsString( 'data-mcp-access-review', $html );
		$this->assertStringContainsString( 'Blocked', $html );
	}
}
