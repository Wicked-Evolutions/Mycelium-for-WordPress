<?php
/**
 * Focused security tests for high-impact authored abilities.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;

if ( ! defined( 'MB_IN_BYTES' ) ) {
	define( 'MB_IN_BYTES', 1024 * 1024 );
}

if ( ! function_exists( 'get_stylesheet_directory' ) ) {
	function get_stylesheet_directory() {
		return $GLOBALS['wp_test_stylesheet_directory'];
	}
}

if ( ! function_exists( 'sanitize_file_name' ) ) {
	function sanitize_file_name( $filename ) {
		return preg_replace( '/[^A-Za-z0-9._-]/', '', basename( (string) $filename ) );
	}
}

#[RunClassInSeparateProcess]
#[PreserveGlobalState( false )]
final class AuthoredAbilitySecurityTest extends TestCase {

	private static $captured_actions = array();

	/** @var string */
	private $test_dir;

	/** @var string|null */
	private $outside_target;

	private static function capture_ability_actions(): void {
		global $_wp_test_action_callbacks;
		if ( ! empty( self::$captured_actions ) ) {
			return;
		}

		$root = dirname( __DIR__, 2 );
		require_once $root . '/includes/abilities/support/schemas.php';
		require_once $root . '/includes/abilities/support/helpers.php';
		require_once $root . '/includes/compat.php';

		$_wp_test_action_callbacks = array();
		require_once $root . '/includes/abilities/filesystem-abilities.php';
		require_once $root . '/includes/abilities/content-abilities.php';
		require_once $root . '/includes/abilities/user-abilities.php';
		require_once $root . '/includes/abilities/settings-abilities.php';

		self::$captured_actions = $_wp_test_action_callbacks['wp_abilities_api_init'] ?? array();
	}

	protected function setUp(): void {
		global $_wp_options_store, $_wp_registered_abilities, $_wp_test_action_callbacks;
		self::capture_ability_actions();

		$_wp_options_store         = array();
		$_wp_registered_abilities  = array();
		$_wp_test_action_callbacks = array(
			'wp_abilities_api_init' => self::$captured_actions,
		);

		$GLOBALS['_test_user_caps']             = array( 'manage_options', 'update_core', 'edit_plugins', 'edit_themes', 'edit_theme_options', 'create_users', 'promote_users' );
		$GLOBALS['wp_test_file_mod_allowed']     = true;
		$GLOBALS['wp_test_safe_http']            = array();
		$GLOBALS['wp_test_safe_http_responses']  = array();
		$GLOBALS['wp_test_inserted_users']       = array();
		$GLOBALS['wp_test_users']                = array();
		$GLOBALS['wp_test_user_notifications']   = array();
		$GLOBALS['wp_test_editable_roles']       = array(
			'administrator' => array( 'name' => 'Administrator' ),
			'editor'        => array( 'name' => 'Editor' ),
			'subscriber'    => array( 'name' => 'Subscriber' ),
		);
		unset( $GLOBALS['wp_test_insert_user_result'], $GLOBALS['wp_test_safe_http_response'] );

		$this->test_dir = rtrim( ABSPATH, '/\\' ) . '/mycelium-authored-security-' . getmypid();
		if ( ! is_dir( $this->test_dir ) ) {
			mkdir( $this->test_dir, 0777, true );
		}
		$GLOBALS['wp_test_stylesheet_directory'] = $this->test_dir;

		do_action( 'wp_abilities_api_init' );
	}

	protected function tearDown(): void {
		if ( is_dir( $this->test_dir ) ) {
			$entries = scandir( $this->test_dir );
			foreach ( $entries ?: array() as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$path = $this->test_dir . '/' . $entry;
				if ( is_link( $path ) || is_file( $path ) ) {
					unlink( $path );
				}
			}
			rmdir( $this->test_dir );
		}

		if ( $this->outside_target && file_exists( $this->outside_target ) ) {
			unlink( $this->outside_target );
		}
		$this->outside_target = null;
	}

	private function ability_args( $name ) {
		global $_wp_registered_abilities;
		$this->assertArrayHasKey( $name, $_wp_registered_abilities );
		return $_wp_registered_abilities[ $name ];
	}

	private function relative_test_path( $filename ) {
		return basename( $this->test_dir ) . '/' . $filename;
	}

	public function test_write_file_requires_update_core_and_conservative_annotations(): void {
		$args = $this->ability_args( 'filesystem/write-file' );

		$GLOBALS['_test_user_caps'] = array( 'manage_options' );
		$this->assertFalse( $args['permission_callback']() );

		$GLOBALS['_test_user_caps'] = array( 'update_core' );
		$this->assertTrue( $args['permission_callback']() );
		$this->assertTrue( $args['meta']['annotations']['destructive'] );
		$this->assertFalse( $args['meta']['annotations']['idempotent'] );
		$this->assertSame( 'write', $args['meta']['annotations']['permission'] );
	}

	public function test_write_file_rejects_php_payload_in_non_executable_extension(): void {
		$result = myc_test_execute_ability(
			'filesystem/write-file',
			array( 'path' => $this->relative_test_path( 'payload.txt' ), 'content' => '<?php echo 1;' )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		$this->assertFileDoesNotExist( $this->test_dir . '/payload.txt' );
	}

	public function test_write_file_rejects_php_extensions_case_insensitively(): void {
		$result = myc_test_execute_ability(
			'filesystem/write-file',
			array( 'path' => $this->relative_test_path( 'payload.PHP' ), 'content' => '<?php echo 1;' )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		$this->assertFileDoesNotExist( $this->test_dir . '/payload.PHP' );
	}

	public function test_all_generic_filesystem_mutators_require_update_core(): void {
		foreach ( array( 'filesystem/write-file', 'filesystem/create-directory', 'filesystem/write-binary', 'filesystem/fetch-remote', 'filesystem/delete-file' ) as $name ) {
			$args = $this->ability_args( $name );
			$GLOBALS['_test_user_caps'] = array( 'manage_options' );
			$this->assertFalse( $args['permission_callback'](), $name );
			$GLOBALS['_test_user_caps'] = array( 'update_core' );
			$this->assertTrue( $args['permission_callback'](), $name );
		}

		$args = $this->ability_args( 'theme/update-asset' );
		$GLOBALS['_test_user_caps'] = array( 'manage_options' );
		$this->assertFalse( $args['permission_callback']() );
		$GLOBALS['_test_user_caps'] = array( 'edit_themes' );
		$this->assertTrue( $args['permission_callback']() );
	}

	public function test_sibling_filesystem_mutators_recheck_capability_inside_callback(): void {
		$GLOBALS['_test_user_caps'] = array( 'manage_options' );

		$binary = myc_test_execute_ability(
			'filesystem/write-binary',
			array( 'path' => $this->relative_test_path( 'image.png' ), 'content' => base64_encode( 'png' ) )
		);
		$this->assertInstanceOf( WP_Error::class, $binary );
		$this->assertSame( 'rest_forbidden', $binary->get_error_code() );

		$remote = myc_test_execute_ability(
			'filesystem/fetch-remote',
			array( 'url' => 'https://8.8.8.8/file.txt', 'path' => $this->relative_test_path( 'remote.txt' ) )
		);
		$this->assertInstanceOf( WP_Error::class, $remote );
		$this->assertSame( 'rest_forbidden', $remote->get_error_code() );
		$this->assertSame( array(), $GLOBALS['wp_test_safe_http'] );
	}

	public function test_fetch_remote_rejects_oversized_response_without_replacing_destination(): void {
		$target = $this->test_dir . '/remote.txt';
		file_put_contents( $target, 'existing content' );
		$GLOBALS['wp_test_safe_http_responses'][] = array(
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'headers'  => array( 'Content-Length' => (string) ( WP_ABILITIES_SAFE_FETCH_MAX_RESPONSE_BYTES + 1 ) ),
			'body'     => 'truncated response',
		);

		$result = myc_test_execute_ability(
			'filesystem/fetch-remote',
			array(
				'url'       => 'https://8.8.8.8/file.txt',
				'path'      => $this->relative_test_path( 'remote.txt' ),
				'overwrite' => true,
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'existing content', file_get_contents( $target ) );
		$this->assertSame(
			WP_ABILITIES_SAFE_FETCH_MAX_RESPONSE_BYTES + 1,
			$GLOBALS['wp_test_safe_http'][0]['args']['limit_response_size']
		);
	}

	public function test_fetch_remote_atomically_replaces_destination_and_cleans_up_staging_file(): void {
		$target = $this->test_dir . '/remote.txt';
		file_put_contents( $target, 'existing content' );
		$GLOBALS['wp_test_safe_http_responses'][] = array(
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'headers'  => array( 'Content-Length' => '11', 'Content-Type' => 'text/plain' ),
			'body'     => 'new content',
		);

		$result = myc_test_execute_ability(
			'filesystem/fetch-remote',
			array(
				'url'       => 'https://8.8.8.8/file.txt',
				'path'      => $this->relative_test_path( 'remote.txt' ),
				'overwrite' => true,
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 11, $result['bytes_written'] );
		$this->assertSame( 'new content', file_get_contents( $target ) );
		$this->assertSame( array(), glob( $this->test_dir . '/.mycelium-fetch-*' ) );
	}

	public function test_delete_file_rejects_php_even_for_privileged_user(): void {
		$target = $this->test_dir . '/plugin.php';
		file_put_contents( $target, '<?php return;' );
		$result = myc_test_execute_ability(
			'filesystem/delete-file',
			array( 'path' => $this->relative_test_path( 'plugin.php' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		$this->assertFileExists( $target );
	}

	public function test_read_file_rejects_text_symlink_to_canonical_wp_config(): void {
		$target = $this->test_dir . '/wp-config.php';
		$link   = $this->test_dir . '/notes.txt';
		file_put_contents( $target, '<?php $db_password = "secret";' );
		$this->assertTrue( symlink( $target, $link ) );

		$result = myc_test_execute_ability(
			'filesystem/read-file',
			array( 'path' => $this->relative_test_path( 'notes.txt' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
		$this->assertFileExists( $target );
	}

	public function test_delete_file_rejects_text_symlink_to_canonical_php_file(): void {
		$target = $this->test_dir . '/plugin.php';
		$link   = $this->test_dir . '/notes.txt';
		file_put_contents( $target, '<?php return;' );
		$this->assertTrue( symlink( $target, $link ) );

		$result = myc_test_execute_ability(
			'filesystem/delete-file',
			array( 'path' => $this->relative_test_path( 'notes.txt' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		$this->assertFileExists( $target );
		$this->assertTrue( is_link( $link ) );
	}

	public function test_read_and_delete_allow_regular_in_root_text_files(): void {
		$read_target   = $this->test_dir . '/readable.txt';
		$delete_target = $this->test_dir . '/deletable.txt';
		file_put_contents( $read_target, 'legitimate content' );
		file_put_contents( $delete_target, 'remove me' );

		$read = myc_test_execute_ability(
			'filesystem/read-file',
			array( 'path' => $this->relative_test_path( 'readable.txt' ) )
		);
		$this->assertIsArray( $read );
		$this->assertSame( 'legitimate content', $read['content'] );

		$delete = myc_test_execute_ability(
			'filesystem/delete-file',
			array( 'path' => $this->relative_test_path( 'deletable.txt' ) )
		);
		$this->assertIsArray( $delete );
		$this->assertTrue( $delete['deleted'] );
		$this->assertFileDoesNotExist( $delete_target );
	}

	public function test_write_file_honors_wordpress_file_modification_boundary(): void {
		$GLOBALS['wp_test_file_mod_allowed'] = false;
		$result = myc_test_execute_ability(
			'filesystem/write-file',
			array( 'path' => $this->relative_test_path( 'notes.txt' ), 'content' => 'blocked' )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
		$this->assertFileDoesNotExist( $this->test_dir . '/notes.txt' );
	}

	public function test_write_file_does_not_follow_symbolic_link_targets(): void {
		$this->outside_target = tempnam( sys_get_temp_dir(), 'mycelium-security-' );
		file_put_contents( $this->outside_target, 'unchanged' );
		$link = $this->test_dir . '/alias.txt';
		$this->assertTrue( symlink( $this->outside_target, $link ) );

		$result = myc_test_execute_ability(
			'filesystem/write-file',
			array( 'path' => $this->relative_test_path( 'alias.txt' ), 'content' => 'changed' )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
		$this->assertSame( 'unchanged', file_get_contents( $this->outside_target ) );
	}

	public function test_theme_update_asset_does_not_follow_symbolic_link_targets(): void {
		$assets_dir = get_stylesheet_directory() . '/assets/css';
		if ( ! is_dir( $assets_dir ) ) {
			mkdir( $assets_dir, 0777, true );
		}

		$this->outside_target = tempnam( sys_get_temp_dir(), 'mycelium-theme-security-' );
		file_put_contents( $this->outside_target, 'unchanged' );
		$link = $assets_dir . '/custom.css';
		if ( file_exists( $link ) || is_link( $link ) ) {
			unlink( $link );
		}
		try {
			$this->assertTrue( symlink( $this->outside_target, $link ) );

			$result = myc_test_execute_ability(
				'theme/update-asset',
				array( 'filename' => 'custom.css', 'content' => 'changed' )
			);

			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'rest_forbidden', $result->get_error_code() );
			$this->assertSame( 'unchanged', file_get_contents( $this->outside_target ) );
		} finally {
			if ( is_link( $link ) ) {
				unlink( $link );
			}
			rmdir( $assets_dir );
			rmdir( dirname( $assets_dir ) );
		}
	}

	public function test_render_page_rejects_initial_loopback_without_requesting_it(): void {
		$result = myc_test_execute_ability(
			'content/render-page',
			array( 'url' => 'http://127.0.0.1/private' )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
		$this->assertSame( array(), $GLOBALS['wp_test_safe_http'] );
	}

	public function test_render_page_uses_safe_get_with_tls_verification(): void {
		$GLOBALS['wp_test_safe_http_responses'][] = array(
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'headers'  => array( 'content-type' => 'text/html' ),
			'body'     => '<html>safe</html>',
		);

		$result = myc_test_execute_ability(
			'content/render-page',
			array( 'url' => 'https://8.8.8.8/page', 'timeout' => 12 )
		);

		$this->assertIsArray( $result );
		$this->assertSame( '<html>safe</html>', $result['html'] );
		$this->assertCount( 1, $GLOBALS['wp_test_safe_http'] );
		$this->assertTrue( $GLOBALS['wp_test_safe_http'][0]['args']['sslverify'] );
		$this->assertSame( 12, $GLOBALS['wp_test_safe_http'][0]['args']['timeout'] );
		$this->assertArrayNotHasKey( 'redirection', $GLOBALS['wp_test_safe_http'][0]['args'] );
	}

	public function test_render_page_rejects_redirect_to_private_address(): void {
		$GLOBALS['wp_test_safe_http_responses'][] = array(
			'response' => array( 'code' => 302, 'message' => 'Found' ),
			'headers'  => array( 'location' => 'http://10.0.0.2/admin' ),
			'body'     => '',
		);

		$result = myc_test_execute_ability(
			'content/render-page',
			array( 'url' => 'https://8.8.8.8/start' )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
		$this->assertCount( 1, $GLOBALS['wp_test_safe_http'] );
	}

	public function test_create_user_requires_promote_users_for_explicit_role(): void {
		$GLOBALS['_test_user_caps'] = array( 'create_users' );
		$result = myc_test_execute_ability(
			'users/create',
			array( 'username' => 'writer', 'email' => 'writer@example.com', 'role' => 'editor' )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_cannot_edit_roles', $result->get_error_code() );
		$this->assertSame( array(), $GLOBALS['wp_test_inserted_users'] );
	}

	public function test_create_user_is_destructive_and_non_idempotent(): void {
		$args = $this->ability_args( 'users/create' );

		$this->assertFalse( $args['meta']['annotations']['readonly'] );
		$this->assertTrue( $args['meta']['annotations']['destructive'] );
		$this->assertFalse( $args['meta']['annotations']['idempotent'] );
	}

	public function test_create_user_enforces_editable_role_ceiling(): void {
		$GLOBALS['wp_test_editable_roles'] = array( 'subscriber' => array( 'name' => 'Subscriber' ) );
		$result = myc_test_execute_ability(
			'users/create',
			array( 'username' => 'admin2', 'email' => 'admin2@example.com', 'role' => 'administrator' )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
		$this->assertSame( array(), $GLOBALS['wp_test_inserted_users'] );
	}

	public function test_create_user_without_requested_role_uses_safe_default(): void {
		$GLOBALS['_test_user_caps'] = array( 'create_users' );
		$result = myc_test_execute_ability(
			'users/create',
			array( 'username' => 'reader', 'email' => 'reader@example.com', 'send_notification' => false )
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'subscriber', $result['role'] );
		$this->assertSame( 'subscriber', $GLOBALS['wp_test_inserted_users'][0]['role'] );
	}

	public function test_settings_get_denies_credentials_and_control_plane_options(): void {
		global $_wp_options_store;

		$blocked = array(
			'mycelium_permissions'                 => array( 'filesystem' => array( 'write' => true ) ),
			'wp_ai_client_provider_credentials'    => array( 'openai' => 'secret' ),
			'connectors_ai_openrouter_api_key'     => 'secret',
			'abilities_mcp_redaction_master_enabled' => false,
		);
		foreach ( $blocked as $name => $value ) {
			$_wp_options_store[ $name ] = $value;
			$result = myc_test_execute_ability( 'settings/get', array( 'option_name' => $name ) );
			$this->assertInstanceOf( WP_Error::class, $result, $name );
			$this->assertSame( 'rest_forbidden', $result->get_error_code(), $name );
		}
	}

	public function test_settings_delete_denies_credentials_and_protected_options(): void {
		global $_wp_options_store;

		$blocked = array( 'mycelium_permissions', 'connectors_ai_openai_api_key', 'active_plugins' );
		foreach ( $blocked as $name ) {
			$_wp_options_store[ $name ] = 'keep';
			$result = myc_test_execute_ability( 'settings/delete', array( 'option_name' => $name ) );
			$this->assertInstanceOf( WP_Error::class, $result, $name );
			$this->assertSame( 'rest_forbidden', $result->get_error_code(), $name );
			$this->assertArrayHasKey( $name, $_wp_options_store, $name );
		}
	}

	public function test_settings_get_denies_non_allowlisted_custom_option_but_delete_remains_available(): void {
		global $_wp_options_store;

		$_wp_options_store['monkey_business'] = 'bananas';
		$get = myc_test_execute_ability( 'settings/get', array( 'option_name' => 'monkey_business' ) );
		$this->assertInstanceOf( WP_Error::class, $get );
		$this->assertSame( 'rest_forbidden', $get->get_error_code() );

		$delete = myc_test_execute_ability( 'settings/delete', array( 'option_name' => 'monkey_business' ) );
		$this->assertTrue( $delete['deleted'] );
		$this->assertArrayNotHasKey( 'monkey_business', $_wp_options_store );
	}
}
