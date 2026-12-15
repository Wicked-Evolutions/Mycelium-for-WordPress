<?php
/**
 * Private issuance and delivery coverage with synthetic Fluent Forms rows.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use FluentForm\App\Modules\Acl\Acl;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Admin\PermissionManager;
use WickedEvolutions\McpAdapter\Auth\OAuth\McpResourcePath;
use WickedEvolutions\McpAdapter\Auth\OAuth\OAuthRequestContext;
use WickedEvolutions\McpAdapter\Auth\OAuth\SelectedRoleEnforcer;
use WickedEvolutions\Mycelium\Integrations\FluentForms\EntryExport;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class FluentFormsEntryExportTest extends TestCase {
	protected function setUp(): void {
		$root = dirname( __DIR__, 2 );
		require_once __DIR__ . '/../fixtures/fluent-forms-export-fixtures.php';
		require_once $root . '/includes/compat.php';
		require_once $root . '/includes/abilities/fluent/_shared/helpers.php';
		require_once $root . '/includes/abilities/fluent/_shared/schemas.php';
		require_once $root . '/includes/abilities/fluent/_shared/security.php';
		require_once $root . '/includes/abilities/fluent/includes/forms/pro-abilities.php';

		define( 'FLUENTFORM_VERSION', 'test' );
		define( 'AUTH_KEY', str_repeat( 'synthetic-key-', 5 ) );
		define( 'AUTH_SALT', str_repeat( 'synthetic-salt-', 5 ) );
		if ( ! defined( 'ARRAY_A' ) ) {
			define( 'ARRAY_A', 'ARRAY_A' );
		}
		$GLOBALS['_test_current_user_id']     = 17;
		$GLOBALS['myc_forms_test_cookie']     = 17;
		$GLOBALS['myc_forms_test_roles']      = array( 'administrator' );
		$GLOBALS['myc_forms_test_store_gate'] = true;
		$GLOBALS['wpdb'] = new MyceliumFormsExportDatabaseFixture();
		$GLOBALS['wpdb']->entries = array( self::entry( 10 ), self::entry( 20, 99 ) );
		$_SERVER['HTTP_HOST'] = 'example.com';
		update_option( 'fluent_abilities_enabled_modules', array( 'forms' ) );
		update_option( PermissionManager::OPTION_NAME, array() );
		$prior_log = ini_set( 'error_log', '\\' === DIRECTORY_SEPARATOR ? 'NUL' : '/dev/null' );
		try {
			do_action( 'wp_abilities_api_init' );
		} finally {
			if ( false !== $prior_log ) {
				ini_set( 'error_log', $prior_log );
			}
		}
	}

	public function test_registered_read_issues_opaque_link_and_delivers_only_original_selection(): void {
		$ability = $GLOBALS['_wp_registered_abilities'][ EntryExport::ABILITY ];
		$this->assertTrue( $ability['meta']['annotations']['readonly'] );
		$this->assertNotEmpty( $GLOBALS['_wp_test_action_callbacks']['admin_post_' . EntryExport::ACTION ] );
		$this->assertArrayNotHasKey( 'admin_post_nopriv_' . EntryExport::ACTION, $GLOBALS['_wp_test_action_callbacks'] );

		$issues = $ability['execute_callback']( array( 'form_id' => 7, 'format' => 'json' ) );
		$this->assertSame( 1, $issues['count'] );
		$this->assertSame( array( 'form_id', 'format', 'download_url', 'expires_at', 'count' ), array_keys( $issues ) );
		$this->assertStringNotContainsString( 'synthetic submission', $issues['download_url'] );
		$this->assertStringNotContainsString( 'form_id', $issues['download_url'] );
		$this->assertStringNotContainsString( 'response END AS response', $GLOBALS['wpdb']->calls[0][0] );
		$GLOBALS['wpdb']->entries[] = self::entry( 11 );

		$file = EntryExport::download( self::ticket( $issues ) );
		$this->assertSame( 'application/json; charset=UTF-8', $file['content_type'] );
		$this->assertSame( 'form-7-entries.json', $file['filename'] );
		$data = json_decode( $file['body'], true, 16, JSON_THROW_ON_ERROR );
		$this->assertSame( array( 10 ), array_column( $data, 'id' ) );
		$this->assertStringContainsString( 'synthetic submission', $data[0]['response']['field'] );
		$this->assertSame( array( array( 'fluentform_entries_viewer', 7 ), array( 'fluentform_entries_viewer', 7 ) ), Acl::$calls );
	}

	public function test_changed_entries_and_oversize_selections_never_produce_a_file(): void {
		$ticket = self::ticket( EntryExport::issue( array( 'form_id' => 7, 'format' => 'json' ) ) );
		$GLOBALS['wpdb']->entries[0]['response'] = '{"field":"changed"}';
		$this->assertSame( 'fluent_forms_export_changed', EntryExport::download( $ticket )->get_error_code() );

		$GLOBALS['wpdb']->entries[0]['response'] = json_encode( str_repeat( 'x', 65537 ), JSON_THROW_ON_ERROR );
		$this->assertSame( 'fluent_forms_export_too_large', EntryExport::issue( array( 'form_id' => 7, 'format' => 'json' ) )->get_error_code() );
		$GLOBALS['wpdb']->entries = array_map( array( self::class, 'entry' ), range( 1, 101 ) );
		$this->assertSame( 'fluent_forms_export_too_large', EntryExport::issue( array( 'form_id' => 7, 'format' => 'json' ) )->get_error_code() );
	}

	public function test_authority_and_origin_are_rechecked_before_querying_rows(): void {
		$ticket = self::ticket( EntryExport::issue( array( 'form_id' => 7, 'format' => 'csv', 'submission_ids' => array( 10 ) ) ) );
		$initial_reads = count( $GLOBALS['wpdb']->calls );
		$GLOBALS['myc_forms_test_cookie'] = false;
		$this->assertSame( 'fluent_forms_export_denied', EntryExport::download( $ticket )->get_error_code() );
		$GLOBALS['myc_forms_test_cookie'] = 18;
		$GLOBALS['_test_current_user_id'] = 18;
		$this->assertSame( 'fluent_forms_export_denied', EntryExport::download( $ticket )->get_error_code() );
		$GLOBALS['myc_forms_test_cookie'] = 17;
		$GLOBALS['_test_current_user_id'] = 17;
		$_SERVER['HTTP_HOST'] = 'another.example.com';
		$this->assertSame( 'fluent_forms_export_denied', EntryExport::download( $ticket )->get_error_code() );
		$_SERVER['HTTP_HOST'] = 'example.com';
		$GLOBALS['wp_test_current_blog_id'] = 2;
		$this->assertSame( 'fluent_forms_export_denied', EntryExport::download( $ticket )->get_error_code() );
		$GLOBALS['wp_test_current_blog_id'] = 1;
		Acl::$allowed = false;
		$this->assertSame( 'fluent_forms_export_denied', EntryExport::download( $ticket )->get_error_code() );
		Acl::$allowed = true;
		$GLOBALS['myc_forms_test_store_gate'] = false;
		$this->assertSame( 'fluent_forms_export_denied', EntryExport::download( $ticket )->get_error_code() );
		$GLOBALS['myc_forms_test_store_gate'] = true;
		update_option( PermissionManager::OPTION_NAME, array( EntryExport::ABILITY => array( 'enabled' => false ) ) );
		PermissionManager::clear_cache();
		$this->assertSame( 'fluent_forms_export_denied', EntryExport::download( $ticket )->get_error_code() );
		$this->assertSame( $initial_reads, count( $GLOBALS['wpdb']->calls ) );
	}

	public function test_invalid_filters_cannot_turn_into_a_wider_selection(): void {
		foreach ( array(
			array( 'submission_ids' => array() ),
			array( 'submission_ids' => array( 1, '1' ) ),
			array( 'submission_ids' => array( -1 ) ),
			array( 'submission_ids' => '' ),
			array( 'submission_id' => 10 ),
			array( 'date_from' => '2025-02-29' ),
			array( 'date_from' => '2025-02-28', 'date_to' => '2025-02-27' ),
			array( 'status' => 'all' ),
		) as $invalid ) {
			$input = $invalid + array( 'form_id' => 7, 'format' => 'json' );
			$this->assertSame( 'ability_invalid_input', EntryExport::issue( $input )->get_error_code() );
			$this->assertSame( 'ability_invalid_input', apply_filters( 'wp_ability_validate_input', true, $input, EntryExport::ABILITY )->get_error_code() );
		}
		$this->assertSame( 'fluent_forms_export_format_unsupported', EntryExport::issue( array( 'form_id' => 7, 'format' => 'pdf' ) )->get_error_code() );
		$this->assertSame( array(), $GLOBALS['wpdb']->calls );
	}

	public function test_formula_prefixes_are_escaped_in_csv_attachments(): void {
		$GLOBALS['wpdb']->entries[0]['status'] = ' =1+1';
		$ticket = self::ticket( EntryExport::issue( array( 'form_id' => 7, 'format' => 'csv' ) ) );
		$file = EntryExport::download( $ticket );
		$this->assertSame( 'text/csv; charset=UTF-8', $file['content_type'] );
		$lines = explode( "\n", trim( $file['body'] ) );
		$this->assertSame( array( 'id', 'serial_number', 'status', 'created_at', 'response' ), str_getcsv( $lines[0], ',', '"', '' ) );
		$this->assertSame( "' =1+1", str_getcsv( $lines[1], ',', '"', '' )[2] );
	}

	public function test_no_browser_download_after_oauth_grant_revocation_or_role_change(): void {
		$resource = rest_url( McpResourcePath::PATH );
		$scope = 'abilities:fluent-forms:read';
		$GLOBALS['wpdb']->grant = (object) array(
			'resource'      => $resource,
			'client_id'     => 'example-client',
			'selected_role' => 'administrator',
			'scope'         => $scope,
			'created_at'    => '2026-01-01 10:00:00',
		);
		SelectedRoleEnforcer::set_resolver( static fn( string $role ): array => array( 'manage_options' => true, 'fluent_forms_read' => true ) );
		add_filter( 'user_has_cap', array( SelectedRoleEnforcer::class, 'apply' ), 10, 4 );
		OAuthRequestContext::set( 17, array( $scope ), $resource, 'example-client', 34, 'administrator' );
		$ticket = self::ticket( EntryExport::issue( array( 'form_id' => 7, 'format' => 'json' ) ) );
		$this->assertSame( 'fluent_forms_export_denied', EntryExport::download( $ticket )->get_error_code() );
		OAuthRequestContext::reset();
		$this->assertIsArray( EntryExport::download( $ticket ) );
		$this->assertFalse( OAuthRequestContext::is_oauth_request() );
		$GLOBALS['myc_forms_test_roles'] = array( 'editor' );
		$this->assertSame( 'fluent_forms_export_denied', EntryExport::download( $ticket )->get_error_code() );
		$this->assertFalse( OAuthRequestContext::is_oauth_request() );
		$GLOBALS['myc_forms_test_roles'] = array( 'administrator' );
		$GLOBALS['wpdb']->grant->scope .= ' abilities:fluent-forms:write';
		$this->assertSame( 'fluent_forms_export_denied', EntryExport::download( $ticket )->get_error_code() );
		$GLOBALS['wpdb']->grant = null; // No live token row after revocation or expiry.
		$this->assertSame( 'fluent_forms_export_denied', EntryExport::download( $ticket )->get_error_code() );
	}

	public function test_expired_or_tampered_ticket_is_rejected(): void {
		$ticket = self::ticket( EntryExport::issue( array( 'form_id' => 7, 'format' => 'csv' ) ) );
		$raw = sodium_base642bin( $ticket, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
		$altered = $raw;
		$altered[30] = chr( ord( $altered[30] ) ^ 1 );
		$invalid = sodium_bin2base64( $altered, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
		$this->assertSame( 'fluent_forms_export_denied', EntryExport::download( $invalid )->get_error_code() );
		$key = hash_hkdf( 'sha256', AUTH_KEY . "\0" . AUTH_SALT, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'mycelium:fluent-forms:entry-export:v1' );
		$offset = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
		$nonce = substr( $raw, 0, $offset );
		$claims = json_decode( sodium_crypto_secretbox_open( substr( $raw, $offset ), $nonce, $key ), true, 16, JSON_THROW_ON_ERROR );
		$claims['expires'] = time() - 1;
		$nonce = random_bytes( $offset );
		$expired = sodium_bin2base64( $nonce . sodium_crypto_secretbox( json_encode( $claims, JSON_THROW_ON_ERROR ), $nonce, $key ), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
		$this->assertSame( 'fluent_forms_export_denied', EntryExport::download( $expired )->get_error_code() );
	}

	private static function entry( int $id, int $form_id = 7 ): array {
		return array(
			'id'            => $id,
			'form_id'       => $form_id,
			'serial_number' => $id - 1,
			'status'        => 'unread',
			'created_at'    => '2026-01-01 10:00:00',
			'updated_at'    => '2026-01-01 10:00:00',
			'response'      => '{"field":"synthetic submission"}',
		);
	}

	private static function ticket( array $result ): string {
		parse_str( wp_parse_url( $result['download_url'], PHP_URL_QUERY ), $query );
		return $query['ticket'];
	}
}
