<?php
/**
 * Security regression tests for authored WordPress abilities.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class ZZAuthoredAbilitiesSecurityTest extends TestCase {
	protected function setUp(): void {
		$root = dirname( __DIR__, 2 );
		require_once $root . '/tests/fixtures/authored-abilities-stubs.php';
		require_once $root . '/includes/abilities/support/schemas.php';
		require_once $root . '/includes/abilities/support/helpers.php';
		require_once $root . '/includes/compat.php';

		$GLOBALS['_wp_test_action_callbacks'] = array();
		require_once $root . '/includes/abilities/filesystem-abilities.php';
		require_once $root . '/includes/abilities/content-abilities.php';
		require_once $root . '/includes/abilities/user-abilities.php';
		require_once $root . '/includes/abilities/settings-abilities.php';
		$captured_actions = $GLOBALS['_wp_test_action_callbacks']['wp_abilities_api_init'] ?? array();

		$GLOBALS['_wp_registered_abilities']  = array();
		$GLOBALS['_wp_options_store']         = array();
		$GLOBALS['_wp_test_action_callbacks'] = array(
			'wp_abilities_api_init' => $captured_actions,
		);
		$GLOBALS['_test_user_caps']             = array();
		$GLOBALS['wp_test_safe_http']            = array();
		$GLOBALS['wp_test_safe_http_responses']  = array();
		$GLOBALS['wp_test_editable_roles']       = array(
			'subscriber' => array( 'name' => 'Subscriber' ),
		);
		unset( $GLOBALS['myc_test_inserted_user'] );

		if ( ! is_dir( ABSPATH . 'wp-content/plugins/example' ) ) {
			mkdir( ABSPATH . 'wp-content/plugins/example', 0777, true );
		}
		if ( ! is_dir( ABSPATH . 'wp-content/themes/example' ) ) {
			mkdir( ABSPATH . 'wp-content/themes/example', 0777, true );
		}
		do_action( 'wp_abilities_api_init' );
	}

	protected function tearDown(): void {
		@unlink( ABSPATH . 'wp-content/plugins/example/security-test.css' );
		@unlink( ABSPATH . 'wp-content/themes/example/security-test.css' );
	}

	private function assertAbilityError( $result, $code = 'rest_forbidden' ): void {
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( $code, $result->get_error_code(), $result->get_error_message() );
	}

	public function test_filesystem_write_is_destructive_and_requires_update_core(): void {
		$args = $GLOBALS['_wp_registered_abilities']['filesystem/write-file'];
		$this->assertTrue( $args['meta']['annotations']['destructive'] );
		$this->assertFalse( $args['meta']['annotations']['idempotent'] );
		$this->assertFalse( $args['permission_callback']() );

		$GLOBALS['_test_user_caps'] = array( 'update_core' );
		$this->assertTrue( $args['permission_callback']() );
	}

	public function test_filesystem_write_rejects_php_extensions_and_opening_tags(): void {
		$GLOBALS['_test_user_caps'] = array( 'update_core', 'edit_plugins' );

		$this->assertAbilityError( myc_test_execute_ability( 'filesystem/write-file', array(
			'path'    => 'wp-content/plugins/example/payload.php',
			'content' => 'plain text',
		) ), 'ability_invalid_input' );
		$this->assertAbilityError( myc_test_execute_ability( 'filesystem/write-file', array(
			'path'    => 'wp-content/plugins/example/security-test.css',
			'content' => '<?php echo "unsafe";',
		) ), 'ability_invalid_input' );
	}

	public function test_filesystem_write_enforces_target_specific_capability(): void {
		$this->assertSame(
			'edit_plugins',
			wp_abilities_filesystem_target_capability( realpath( ABSPATH . 'wp-content/plugins/example' ) . '/security-test.css' )
		);
		$GLOBALS['_test_user_caps'] = array( 'update_core' );
		$result = myc_test_execute_ability( 'filesystem/write-file', array(
			'path'    => 'wp-content/plugins/example/security-test.css',
			'content' => 'body { color: black; }',
		) );
		$this->assertAbilityError( $result );

		$GLOBALS['_test_user_caps'][] = 'edit_plugins';
		$result = myc_test_execute_ability( 'filesystem/write-file', array(
			'path'    => 'wp-content/plugins/example/security-test.css',
			'content' => 'body { color: black; }',
		) );
		$this->assertFalse( is_wp_error( $result ) );
		$this->assertSame( 'body { color: black; }', file_get_contents( ABSPATH . 'wp-content/plugins/example/security-test.css' ) );

		$result = myc_test_execute_ability( 'filesystem/write-file', array(
			'path'    => 'wp-content/themes/example/security-test.css',
			'content' => 'body { color: white; }',
		) );
		$this->assertAbilityError( $result );

		$GLOBALS['_test_user_caps'][] = 'edit_themes';
		$result = myc_test_execute_ability( 'filesystem/write-file', array(
			'path'    => 'wp-content/themes/example/security-test.css',
			'content' => 'body { color: white; }',
		) );
		$this->assertFalse( is_wp_error( $result ) );
		$this->assertSame( 'body { color: white; }', file_get_contents( ABSPATH . 'wp-content/themes/example/security-test.css' ) );
	}

	public function test_render_page_rejects_private_and_redirect_to_private_urls(): void {
		$this->assertAbilityError( myc_test_execute_ability( 'content/render-page', array(
			'url' => 'http://127.0.0.1/private',
		) ) );

		$GLOBALS['wp_test_safe_http_responses'][] = array(
			'response' => array( 'code' => 302 ),
			'headers'  => array( 'Location' => 'http://169.254.169.254/latest/meta-data/' ),
			'body'     => '',
		);
		$result = myc_test_execute_ability( 'content/render-page', array(
			'url' => 'https://93.184.216.34/start',
		) );
		$this->assertAbilityError( $result );
		$this->assertCount( 1, $GLOBALS['wp_test_safe_http'] );
	}

	public function test_render_page_uses_safe_http_tls_and_no_automatic_redirects(): void {
		$GLOBALS['wp_test_safe_http_responses'][] = array(
			'response' => array( 'code' => 200 ),
			'headers'  => array( 'Content-Type' => 'text/html' ),
			'body'     => '<html>safe</html>',
		);
		$result = myc_test_execute_ability( 'content/render-page', array(
			'url'     => 'https://93.184.216.34/page',
			'timeout' => 99,
		) );

		$this->assertFalse( is_wp_error( $result ) );
		$this->assertSame( '<html>safe</html>', $result['html'] );
		$args = $GLOBALS['wp_test_safe_http'][0]['args'];
		$this->assertTrue( $args['sslverify'] );
		$this->assertArrayNotHasKey( 'redirection', $args );
		$this->assertSame( 60, $args['timeout'] );
	}

	public function test_user_creation_requires_create_and_promote_capabilities(): void {
		$input = array( 'username' => 'new-user', 'email' => 'user@example.com', 'role' => 'subscriber' );

		$GLOBALS['_test_user_caps'] = array( 'create_users' );
		$this->assertAbilityError( myc_test_execute_ability( 'users/create', $input ), 'rest_cannot_edit_roles' );
		$GLOBALS['_test_user_caps'] = array( 'promote_users' );
		$this->assertFalse( $GLOBALS['_wp_registered_abilities']['users/create']['permission_callback']() );
	}

	public function test_user_creation_enforces_editable_role_ceiling(): void {
		$GLOBALS['_test_user_caps'] = array( 'create_users', 'promote_users' );
		$this->assertAbilityError( myc_test_execute_ability( 'users/create', array(
			'username' => 'new-admin',
			'email'    => 'admin@example.com',
			'role'     => 'administrator',
		) ) );

		$result = myc_test_execute_ability( 'users/create', array(
			'username'          => 'new-subscriber',
			'email'             => 'subscriber@example.com',
			'role'              => 'subscriber',
			'send_notification' => false,
		) );
		$this->assertFalse( is_wp_error( $result ) );
		$this->assertSame( 'subscriber', $GLOBALS['wp_test_inserted_users'][0]['role'] );
	}

	public function test_settings_get_only_exposes_safe_core_options(): void {
		update_option( 'blogname', 'Safe Site Name' );
		update_option( 'mycelium_permissions', array( 'filesystem' => array( 'write' => false ) ) );
		update_option( 'wp_ai_client_provider_credentials', array( 'openai' => array( 'api_key' => 'secret' ) ) );

		$result = myc_test_execute_ability( 'settings/get', array( 'option_name' => 'blogname' ) );
		$this->assertSame( 'Safe Site Name', $result['value'] );
		$this->assertAbilityError( myc_test_execute_ability( 'settings/get', array( 'option_name' => 'mycelium_permissions' ) ) );
		$this->assertAbilityError( myc_test_execute_ability( 'settings/get', array( 'option_name' => 'wp_ai_client_provider_credentials' ) ) );
	}

	public function test_settings_delete_protects_control_plane_without_substring_rules(): void {
		update_option( 'mycelium_permissions', array( 'filesystem' => array( 'write' => false ) ) );
		update_option( 'abilities_oauth_test_policy', array( 'enabled' => true ) );
		update_option( 'newsletter_api_key_label', 'non-secret display label' );

		$this->assertAbilityError( myc_test_execute_ability( 'settings/delete', array( 'option_name' => 'mycelium_permissions' ) ) );
		$this->assertAbilityError( myc_test_execute_ability( 'settings/delete', array( 'option_name' => 'abilities_oauth_test_policy' ) ) );
		$this->assertNotFalse( get_option( 'mycelium_permissions' ) );

		$result = myc_test_execute_ability( 'settings/delete', array( 'option_name' => 'newsletter_api_key_label' ) );
		$this->assertFalse( is_wp_error( $result ) );
		$this->assertTrue( $result['deleted'] );
	}
}
