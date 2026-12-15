<?php
declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Admin\Tabs;

use WickedEvolutions\McpAdapter\Admin\Tabs\SafetyTab;
use WickedEvolutions\McpAdapter\Settings\SafetySettingsRepository as Repo;
use WickedEvolutions\McpAdapter\Tests\Fixtures\SafetySettingsOptionReader;
use WickedEvolutions\McpAdapter\Tests\RedirectException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class SafetyTabTest extends TestCase {
	private $prior_db;

	protected function set_up(): void {
		require_once dirname( __DIR__, 3 ) . '/fixtures/SafetySettingsOptionReader.php';
		$this->prior_db = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new SafetySettingsOptionReader();
		parent::set_up();
		$GLOBALS['wp_test_options'] = array( Repo::OPTION_MASTER_ENABLED => true );
		$GLOBALS['wp_test_fail_update_option'] = array();
		$GLOBALS['wp_test_fail_delete_option'] = array();
		$GLOBALS['wp_test_caps'] = array( 'manage_options' => true );
		$GLOBALS['wp_test_is_network_admin'] = false;
		$_GET = array();
		$_POST = array( 'mcp_safety_action' => 'master_toggle', 'mcp_safety_nonce' => 'test-nonce' );
	}

	protected function tear_down(): void {
		$GLOBALS['wpdb'] = $this->prior_db;
		unset( $GLOBALS['wp_test_fail_update_option'], $GLOBALS['wp_test_fail_delete_option'], $GLOBALS['wp_test_caps'], $GLOBALS['wp_test_is_network_admin'] );
		$GLOBALS['wp_test_transients'] = array();
		$_GET = array();
		$_POST = array();
		parent::tear_down();
	}

	public function test_unchecked_master_control_does_not_default_to_enabled_or_claim_success(): void {
		try { SafetyTab::handle_save(); $this->fail( 'Expected redirect sentinel.' ); } catch ( RedirectException $e ) {
			$this->assertStringContainsString( 'safety_result=rejected', $e->getMessage() );
			$this->assertStringNotContainsString( 'updated=1', $e->getMessage() );
		}
		$this->assertTrue( Repo::is_master_enabled() );
	}

	public function test_network_context_is_read_only(): void {
		$GLOBALS['wp_test_is_network_admin'] = true;
		ob_start(); SafetyTab::render(); $html = (string) ob_get_clean();
		$this->assertStringContainsString( 'read-only in this Network Admin context', $html );
	}

	public function test_keyword_rules_keep_group_and_size_across_pages(): void {
		$method = new \ReflectionMethod( SafetyTab::class, 'filtered_keyword_rules' );
		$_GET = array( 'mcp_rule_group' => '3', 'per_page' => '10', 'mcp_rule_page' => '2' );
		$result = $method->invoke( null );
		$this->assertSame( 10, $result['per_page'] );
		$this->assertSame( 2, $result['page'] );
		$this->assertCount( 10, $result['items'] );
		foreach ( $result['items'] as $rule ) { $this->assertSame( Repo::BUCKET_CONTACT, $rule['bucket'] ); }
		ob_start(); SafetyTab::render(); $html = html_entity_decode( (string) ob_get_clean(), ENT_QUOTES );
		$this->assertStringContainsString( 'name="per_page" value="10"', $html );
		$this->assertStringContainsString( 'mcp_rule_group=3', $html );
		$this->assertStringContainsString( 'mcp_rule_page=1&per_page=300', $html );
		$_GET['per_page'] = '300'; $_GET['mcp_rule_page'] = '1';
		$result = $method->invoke( null );
		$this->assertCount( $result['total'], $result['items'] );
		$this->assertSame( 1, $result['pages'] );
	}

	public function test_checked_master_control_confirms_enabled_state(): void {
		$GLOBALS['wp_test_options'][ Repo::OPTION_MASTER_ENABLED ] = false;
		$_POST['mcp_master_enabled'] = '1';
		try { SafetyTab::handle_save(); $this->fail( 'Expected redirect sentinel.' ); } catch ( RedirectException $e ) {
			$this->assertStringContainsString( 'safety_result=saved', $e->getMessage() );
		}
		$this->assertTrue( Repo::is_master_enabled() );
	}

	public function test_failed_master_enable_is_rejected_after_readback(): void {
		$GLOBALS['wp_test_options'][ Repo::OPTION_MASTER_ENABLED ] = false;
		$GLOBALS['wp_test_fail_update_option'][ Repo::OPTION_MASTER_ENABLED ] = true;
		$_POST['mcp_master_enabled'] = '1';
		try { SafetyTab::handle_save(); $this->fail( 'Expected redirect sentinel.' ); } catch ( RedirectException $e ) {
			$this->assertStringContainsString( 'safety_result=rejected', $e->getMessage() );
		}
		$this->assertFalse( Repo::is_master_enabled() );
	}

	public function test_failed_keyword_validation_retains_entered_value_for_the_next_render(): void {
		$_POST = array( 'mcp_safety_action' => 'add_keyword', 'mcp_safety_nonce' => 'test-nonce', 'mcp_keyword' => 'Keep This', 'mcp_bucket' => '1' );
		try { SafetyTab::handle_save(); $this->fail( 'Expected redirect sentinel.' ); } catch ( RedirectException $e ) {
			$this->assertStringContainsString( 'safety_result=rejected', $e->getMessage() );
		}
		$_GET = array( 'safety_result' => 'rejected' );
		ob_start(); SafetyTab::render(); $html = (string) ob_get_clean();
		$this->assertStringContainsString( 'value="Keep This"', $html );
	}

	public function test_rejected_network_proxy_save_keeps_settings_destination_and_entered_enabled_state(): void {
		$_POST = array( 'mcp_safety_action' => 'trusted_proxy', 'mcp_safety_nonce' => 'test-nonce', 'mcp_section' => 'network', 'mcp_proxy_enabled' => '1', 'mcp_proxy_mode' => 'custom', 'mcp_proxy_allowlist' => 'not-an-ip' );
		try { SafetyTab::handle_save(); $this->fail( 'Expected redirect sentinel.' ); } catch ( RedirectException $e ) { $this->assertStringContainsString( 'mcp_section=network', $e->getMessage() ); $this->assertStringContainsString( 'mycelium_area=settings', $e->getMessage() ); }
		$_GET = array( 'mcp_section' => 'network', 'safety_result' => 'rejected' );
		ob_start(); SafetyTab::render(); $html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/name="mcp_proxy_enabled"[^>]+checked="checked"/', $html );
		$this->assertStringNotContainsString( 'Redaction rules', $html );
	}

	public function test_rejected_network_proxy_save_keeps_an_explicit_unchecked_state(): void {
		$GLOBALS['wp_test_options'][ Repo::OPTION_TRUSTED_PROXY_ENABLED ] = true;
		$_POST = array( 'mcp_safety_action' => 'trusted_proxy', 'mcp_safety_nonce' => 'test-nonce', 'mcp_section' => 'network', 'mcp_proxy_mode' => 'custom', 'mcp_proxy_allowlist' => 'not-an-ip' );
		try { SafetyTab::handle_save(); $this->fail( 'Expected redirect sentinel.' ); } catch ( RedirectException $e ) { $this->assertStringContainsString( 'safety_result=rejected', $e->getMessage() ); }
		$_GET = array( 'mcp_section' => 'network', 'safety_result' => 'rejected' );
		ob_start(); SafetyTab::render(); $html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="mcp_proxy_enabled" value="1" ', $html );
		$this->assertDoesNotMatchRegularExpression( '/name="mcp_proxy_enabled"[^>]+checked="checked"/', $html );
	}

	public function test_data_protection_uses_compact_rule_and_exception_destinations_without_exposing_network_controls(): void {
		$_GET = array( 'mcp_protection_view' => 'rules' );
		ob_start(); SafetyTab::render(); $rules = (string) ob_get_clean();
		$this->assertStringContainsString( 'Filtering rules', $rules );
		$this->assertStringContainsString( 'Ability exceptions', $rules );
		$this->assertStringContainsString( 'Secrets are always filtered', $rules );
		$this->assertStringNotContainsString( 'Trusted proxy', $rules );

		$_GET = array( 'mcp_protection_view' => 'exceptions' );
		ob_start(); SafetyTab::render(); $exceptions = (string) ob_get_clean();
		$this->assertStringContainsString( 'Ability exceptions', $exceptions );
		$this->assertStringContainsString( 'Add exception', $exceptions );
		$this->assertStringNotContainsString( 'Redaction rules', $exceptions );
	}

	/** @dataProvider failed_mutation_provider */
	public function test_each_keyword_and_exemption_mutation_rejects_an_unconfirmed_write( array $post, string $option, array $stored ): void {
		$GLOBALS['wp_test_options'] = array_merge( $GLOBALS['wp_test_options'], $stored );
		$GLOBALS['wp_test_fail_update_option'][ $option ] = true;
		$_POST = array_merge( array( 'mcp_safety_nonce' => 'test-nonce' ), $post );
		try { SafetyTab::handle_save(); $this->fail( 'Expected redirect sentinel.' ); } catch ( RedirectException $e ) { $this->assertStringContainsString( 'safety_result=rejected', $e->getMessage() ); }
	}

	/** @dataProvider exception_redirect_provider */
	public function test_exception_outcomes_return_to_the_exception_controls( string $action, bool $reject ): void {
		$GLOBALS['wp_test_options'][ Repo::OPTION_BUCKET3_EXEMPTIONS ] = 'unset_exemption' === $action ? array( 'demo/read' ) : array();
		$GLOBALS['wp_test_fail_update_option'][ Repo::OPTION_BUCKET3_EXEMPTIONS ] = $reject;
		$_POST = array( 'mcp_safety_action' => $action, 'mcp_safety_nonce' => 'test-nonce', 'mcp_ability' => 'demo/read', 'mcp_bucket' => '3' );
		try { SafetyTab::handle_save(); $this->fail( 'Expected redirect sentinel.' ); } catch ( RedirectException $e ) {
			$this->assertStringContainsString( 'safety_result=' . ( $reject ? 'rejected' : 'saved' ), $e->getMessage() );
			parse_str( (string) parse_url( $e->getMessage(), PHP_URL_QUERY ), $_GET );
			$this->assertSame( 'exceptions', $_GET['mcp_protection_view'] ?? '' );
		}
		ob_start(); SafetyTab::render(); $html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Add exception', $html );
		$this->assertStringNotContainsString( 'Redaction rules', $html );
		if ( ( 'set_exemption' === $action && ! $reject ) || ( 'unset_exemption' === $action && $reject ) ) {
			$this->assertStringContainsString( '<code>demo/read</code>', $html );
		} else {
			$this->assertStringNotContainsString( '<code>demo/read</code>', $html );
		}
	}

	public static function exception_redirect_provider(): array {
		return array( 'add' => array( 'set_exemption', false ), 'remove' => array( 'unset_exemption', false ), 'rejected add' => array( 'set_exemption', true ), 'rejected remove' => array( 'unset_exemption', true ) );
	}

	public static function failed_mutation_provider(): array {
		return array(
			'add keyword' => array( array( 'mcp_safety_action' => 'add_keyword', 'mcp_keyword' => 'new_rule', 'mcp_bucket' => '3' ), Repo::OPTION_BUCKET3_KEYWORDS, array() ),
			'remove custom keyword' => array( array( 'mcp_safety_action' => 'remove_custom_keyword', 'mcp_keyword' => 'custom_rule', 'mcp_bucket' => '3' ), Repo::OPTION_BUCKET3_KEYWORDS, array( Repo::OPTION_BUCKET3_KEYWORDS => array( 'custom_rule' ) ) ),
			'remove default keyword' => array( array( 'mcp_safety_action' => 'remove_default_keyword', 'mcp_keyword' => 'card_number', 'mcp_bucket' => '2', 'mcp_default_confirm' => '1' ), Repo::OPTION_BUCKET2_REMOVED_DEFAULTS, array() ),
			'set exemption' => array( array( 'mcp_safety_action' => 'set_exemption', 'mcp_ability' => 'demo/read', 'mcp_bucket' => '3' ), Repo::OPTION_BUCKET3_EXEMPTIONS, array() ),
			'unset exemption' => array( array( 'mcp_safety_action' => 'unset_exemption', 'mcp_ability' => 'demo/read', 'mcp_bucket' => '3' ), Repo::OPTION_BUCKET3_EXEMPTIONS, array( Repo::OPTION_BUCKET3_EXEMPTIONS => array( 'demo/read' ) ) ),
		);
	}

	public function test_restore_defaults_keeps_custom_keywords_in_admin(): void {
		$GLOBALS['wp_test_options'][ Repo::OPTION_BUCKET3_KEYWORDS ] = array( 'custom_rule' );
		$GLOBALS['wp_test_options'][ Repo::OPTION_BUCKET3_REMOVED_DEFAULTS ] = array( 'email' );
		$GLOBALS['wp_test_fail_delete_option'][ Repo::OPTION_BUCKET3_KEYWORDS ] = true;
		$_POST = array( 'mcp_safety_action' => 'restore_defaults', 'mcp_safety_nonce' => 'test-nonce' );
		try { SafetyTab::handle_save(); $this->fail( 'Expected redirect sentinel.' ); } catch ( RedirectException $e ) { $this->assertStringContainsString( 'safety_result=saved', $e->getMessage() ); }
		$this->assertSame( array( 'custom_rule' ), Repo::get_custom_keywords( Repo::BUCKET_CONTACT ) );
		$this->assertContains( 'email', Repo::get_active_keywords( Repo::BUCKET_CONTACT ) );
	}

	/** @dataProvider restore_option_provider */
	public function test_restore_defaults_rejects_partial_delete_and_does_not_claim_success( string $option ): void {
		$GLOBALS['wp_test_options'][ $option ] = array( 'custom_rule' );
		$GLOBALS['wp_test_fail_delete_option'][ $option ] = true;
		$_POST = array( 'mcp_safety_action' => 'restore_defaults', 'mcp_safety_nonce' => 'test-nonce' );
		try { SafetyTab::handle_save(); $this->fail( 'Expected redirect sentinel.' ); } catch ( RedirectException $e ) { $this->assertStringContainsString( 'safety_result=rejected', $e->getMessage() ); }
		$this->assertSame( array( 'custom_rule' ), get_option( $option ) );
	}

	public static function restore_option_provider(): array {
		return array_map( static fn( string $option ): array => array( $option ), array( Repo::OPTION_BUCKET2_REMOVED_DEFAULTS, Repo::OPTION_BUCKET3_REMOVED_DEFAULTS ) );
	}
}
