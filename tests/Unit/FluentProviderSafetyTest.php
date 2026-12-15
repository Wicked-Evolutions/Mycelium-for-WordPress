<?php
/**
 * Regression tests for Bunny reads and FluentCRM definition replacements.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use FluentPlayerPro\App\Integrations\BunnyCDNStreamIntegration;
use FluentPlayerPro\App\Libraries\BunnyCDN;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class FluentProviderSafetyTest extends TestCase {
	protected function setUp(): void {
		$root = dirname( __DIR__, 2 );
		require_once __DIR__ . '/../fixtures/fluent-provider-safety-stubs.php';
		require_once $root . '/includes/compat.php';
		require_once $root . '/includes/abilities/fluent/_shared/helpers.php';
		require_once $root . '/includes/abilities/fluent/_shared/schemas.php';
		require_once $root . '/includes/abilities/fluent/includes/crm/extended-misc-medium.php';
		require_once $root . '/includes/abilities/fluent/includes/player/abilities-bunny.php';

		define( 'FLUENT_PLAYER_PRO_VERSION', 'test' );
		$GLOBALS['_wp_registered_abilities'] = array();
		$GLOBALS['mycelium_fluent_safety_requests'] = array();
		$GLOBALS['mycelium_fluent_bunny_integrations'] = array( 'bunnycdn_stream' => BunnyCDNStreamIntegration::class );
		add_filter( 'fluent_player/integrations', static fn(): array => $GLOBALS['mycelium_fluent_bunny_integrations'] );
		fluent_abilities_crm_register_extended_misc_medium();
		fluent_abilities_player_register_bunny_abilities();
	}

	public function test_bunny_returns_only_flat_library_records_and_counts(): void {
		BunnyCDN::$response = array(
			array( 'Id' => 17, 'Name' => 'First', 'ApiKey' => 'private-provider-value' ),
			array( 'Id' => '31', 'Name' => 'Second', 'PullZoneId' => 4 ),
		);
		$ability = $GLOBALS['_wp_registered_abilities']['fluent-player/bunny-stream-list-libraries'];
		$this->assertTrue( $ability['meta']['annotations']['readonly'] );
		$this->assertSame(
			array( 'libraries' => array( array( 'id' => 17, 'name' => 'First' ), array( 'id' => '31', 'name' => 'Second' ) ), 'total' => 2 ),
			$ability['execute_callback']()
		);
		BunnyCDN::$response = array();
		$this->assertSame( array( 'libraries' => array(), 'total' => 0 ), $ability['execute_callback']() );
		$this->assertSame( 2, BunnyCDN::$requests );
	}

	public function test_bunny_disabled_and_invalid_responses_fail_without_provider_details(): void {
		$callback = $GLOBALS['_wp_registered_abilities']['fluent-player/bunny-stream-list-libraries']['execute_callback'];
		BunnyCDNStreamIntegration::$enabled = false;
		$error = $callback();
		$this->assertSame( 'integration_not_configured', $error->get_error_code() );
		$this->assertStringNotContainsString( 'private data', $error->get_error_message() );
		$this->assertSame( 0, BunnyCDN::$requests );

		BunnyCDNStreamIntegration::$enabled = true;
		foreach ( array( new WP_Error( 'remote', 'private data' ), array( 'items' => array() ), array( new stdClass() ), array( array( 'Id' => -1, 'Name' => 'Invalid' ) ) ) as $bad_response ) {
			BunnyCDN::$response = $bad_response;
			$error = $callback();
			$this->assertSame( 'vendor_error', $error->get_error_code() );
			$this->assertStringNotContainsString( 'private data', $error->get_error_message() );
		}
	}

	public function test_bunny_respects_vendor_integration_removal_and_replacement(): void {
		$callback = $GLOBALS['_wp_registered_abilities']['fluent-player/bunny-stream-list-libraries']['execute_callback'];
		foreach ( array( array(), array( 'bunnycdn_stream' => 'UnverifiedProvider' ) ) as $integrations ) {
			$GLOBALS['mycelium_fluent_bunny_integrations'] = $integrations;
			$this->assertSame( 'integration_unavailable', $callback()->get_error_code() );
		}
		$this->assertSame( 0, BunnyCDN::$requests );
	}

	public function test_crm_requires_literal_true_for_both_empty_and_partial_sets(): void {
		$ability = $GLOBALS['_wp_registered_abilities']['fluent-crm/update-contact-custom-fields'];
		$this->assertTrue( $ability['meta']['annotations']['destructive'] );
		$this->assertContains( 'confirm_full_replace', $ability['input_schema']['required'] );
		$callback = $ability['execute_callback'];
		foreach ( array( array(), array( self::field( 'first' ) ) ) as $fields ) {
			foreach ( array( null, false, 1, '1', 'true', 'false' ) as $confirmation ) {
				$input = array( 'fields' => $fields );
				if ( null !== $confirmation ) {
					$input['confirm_full_replace'] = $confirmation;
				}
				$this->assertSame( 'fluent_crm_custom_fields_destructive_unconfirmed', $callback( $input )->get_error_code() );
			}
		}
		$this->assertSame( array(), $GLOBALS['mycelium_fluent_safety_requests'] );
	}

	public function test_crm_rejects_malformed_and_vendor_duplicate_fields(): void {
		$callback = $GLOBALS['_wp_registered_abilities']['fluent-crm/update-contact-custom-fields']['execute_callback'];
		foreach ( array(
			array( array( 'slug' => 'missing-type', 'label' => 'Missing type' ) ),
			array( self::field( '1' ), self::field( '01' ) ),
			array( self::field( '' ), self::field( '0' ) ),
		) as $fields ) {
			$this->assertSame(
				'fluent_crm_custom_fields_invalid',
				$callback( array( 'fields' => $fields, 'confirm_full_replace' => true ) )->get_error_code()
			);
		}
		$this->assertSame(
			'fluent_crm_custom_fields_missing',
			$callback( array( 'fields' => array( 'first' => self::field( 'first' ) ), 'confirm_full_replace' => true ) )->get_error_code()
		);
		$this->assertSame( array(), $GLOBALS['mycelium_fluent_safety_requests'] );
	}

	public function test_crm_preserves_vendor_route_and_field_definitions(): void {
		$callback = $GLOBALS['_wp_registered_abilities']['fluent-crm/update-contact-custom-fields']['execute_callback'];
		$read_shape = array( self::field( 'existing' ) + array( 'custom_metadata' => 'kept' ), self::field( '' ) );
		foreach ( array( $read_shape, array() ) as $fields ) {
			$this->assertSame( array( 'success' => true ), $callback( array( 'fields' => $fields, 'confirm_full_replace' => true, 'confirm_clear_all' => true ) ) );
			$request = end( $GLOBALS['mycelium_fluent_safety_requests'] );
			$this->assertSame( 'PUT', $request->method );
			$this->assertSame( '/fluent-crm/v2/custom-fields/contacts', $request->route );
			$this->assertSame( array( 'fields' => $fields ), $request->params );
		}
		$GLOBALS['mycelium_fluent_safety_rest_deny'] = true;
		$error = $callback( array( 'fields' => $read_shape, 'confirm_full_replace' => true ) );
		$this->assertSame( 'rest_forbidden', $error->get_error_code() );
	}

	public function test_crm_requires_separate_clear_confirmation_and_rejects_rest_coercion(): void {
		$slug     = 'fluent-crm/update-contact-custom-fields';
		$callback = $GLOBALS['_wp_registered_abilities'][ $slug ]['execute_callback'];
		$input    = array( 'fields' => array(), 'confirm_full_replace' => true );
		$this->assertSame( 'fluent_crm_custom_fields_clear_unconfirmed', $callback( $input )->get_error_code() );
		$this->assertSame( 'fluent_crm_custom_fields_clear_unconfirmed', $callback( $input + array( 'confirm_clear_all' => 'true' ) )->get_error_code() );
		$this->assertSame( 'fluent_crm_custom_fields_missing', apply_filters( 'wp_ability_validate_input', true, array( 'fields' => '', 'confirm_full_replace' => true ), $slug )->get_error_code() );
		$this->assertSame( 'fluent_crm_custom_fields_destructive_unconfirmed', apply_filters( 'wp_ability_validate_input', true, array( 'fields' => array( self::field( 'first' ) ), 'confirm_full_replace' => '1' ), $slug )->get_error_code() );
		$this->assertTrue( apply_filters( 'wp_ability_validate_input', true, array(), 'fluent-crm/get-contact-custom-fields' ) );
		$this->assertSame( array(), $GLOBALS['mycelium_fluent_safety_requests'] );
	}

	public function test_crm_rest_compatibility_only_normalizes_an_explicit_confirmed_replacement_on_its_route(): void {
		$route = '/wp-abilities/v1/abilities/fluent-crm/update-contact-custom-fields/run';
		$valid = array( 'fields' => array( self::field( 'first' ) ), 'confirm_full_replace' => 'true' );
		foreach ( array(
			array( 'DELETE', $route, $valid, true ),
			array( 'POST', $route, $valid, 'true' ),
			array( 'DELETE', $route . '-other', $valid, 'true' ),
			array( 'DELETE', $route, array( 'fields' => '', 'confirm_full_replace' => 'true' ), 'true' ),
			array( 'DELETE', $route, array( 'fields' => array(), 'confirm_full_replace' => 'true' ), 'true' ),
			array( 'DELETE', $route, array_replace( $valid, array( 'confirm_full_replace' => '1' ) ), '1' ),
		) as list( $method, $path, $input, $expected ) ) {
			$request = new WP_REST_Request( $method, $path );
			$request->set_query_params( array( 'input' => $input ) );
			$this->assertNull( apply_filters( 'rest_pre_dispatch', null, null, $request ) );
			$this->assertSame( $expected, $request->get_query_params()['input']['confirm_full_replace'] );
		}
	}

	private static function field( string $slug ): array {
		return array( 'slug' => $slug, 'label' => 'Field label', 'type' => 'text' );
	}
}
