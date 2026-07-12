<?php
/**
 * Unit Tests — vendor-suite lifecycle timing and idempotency.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

final class VendorSuiteLifecycleTest extends TestCase {

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_loader_schedules_each_lifecycle_callback_once(): void {
		$guard = $this->boot_loader();

		mycelium_load_vendor_suites( $guard );
		mycelium_load_vendor_suites( $guard );

		$this->assertCount( 1, $GLOBALS['_wp_test_action_callbacks']['plugins_loaded'] ?? array() );
		$this->assertCount( 1, $GLOBALS['_wp_test_action_callbacks']['after_setup_theme'] ?? array() );
		$this->assertArrayNotHasKey( 'wp_abilities_api_init', $GLOBALS['_wp_test_action_callbacks'] );

		do_action( 'plugins_loaded' );
		do_action( 'plugins_loaded' );
		do_action( 'after_setup_theme' );
		do_action( 'after_setup_theme' );

		$this->assertArrayNotHasKey( 'wp_abilities_api_init', $GLOBALS['_wp_test_action_callbacks'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_plugin_suite_detection_waits_until_plugins_loaded_and_is_idempotent(): void {
		$guard = $this->boot_loader();
		mycelium_load_vendor_suites( $guard );

		$this->assertFalse( function_exists( 'abilities_for_ai_surecart_call' ) );
		define( 'SURECART_PLUGIN_FILE', '/plugins/surecart/surecart.php' );
		$this->assertFalse( function_exists( 'abilities_for_ai_surecart_call' ) );

		do_action( 'plugins_loaded' );
		$this->assertTrue( function_exists( 'abilities_for_ai_surecart_call' ) );
		$ability_callbacks = count( $GLOBALS['_wp_test_action_callbacks']['wp_abilities_api_init'] ?? array() );
		$this->assertGreaterThan( 0, $ability_callbacks );

		do_action( 'plugins_loaded' );
		$this->assertSame(
			$ability_callbacks,
			count( $GLOBALS['_wp_test_action_callbacks']['wp_abilities_api_init'] ?? array() ),
			'Re-firing plugins_loaded must not add duplicate suite registration callbacks.'
		);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_astra_detection_waits_until_after_setup_theme_and_is_idempotent(): void {
		$guard = $this->boot_loader();
		mycelium_load_vendor_suites( $guard );

		define( 'ASTRA_THEME_VERSION', '4.6.0' );
		do_action( 'plugins_loaded' );
		$this->assertFalse( function_exists( 'astra_abilities_is_pro_active' ) );

		do_action( 'after_setup_theme' );
		$this->assertTrue( function_exists( 'astra_abilities_is_pro_active' ) );
		$ability_callbacks = count( $GLOBALS['_wp_test_action_callbacks']['wp_abilities_api_init'] ?? array() );
		$this->assertGreaterThan( 0, $ability_callbacks );

		do_action( 'after_setup_theme' );
		$this->assertSame(
			$ability_callbacks,
			count( $GLOBALS['_wp_test_action_callbacks']['wp_abilities_api_init'] ?? array() ),
			'Re-firing after_setup_theme must not add duplicate Astra callbacks.'
		);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_sibling_guard_denial_schedules_nothing(): void {
		$guard = $this->boot_loader( false );

		mycelium_load_vendor_suites( $guard );

		$this->assertArrayNotHasKey( 'plugins_loaded', $GLOBALS['_wp_test_action_callbacks'] );
		$this->assertArrayNotHasKey( 'after_setup_theme', $GLOBALS['_wp_test_action_callbacks'] );
		$this->assertArrayNotHasKey( 'wp_abilities_api_init', $GLOBALS['_wp_test_action_callbacks'] );
	}

	/**
	 * Reset the hook queue, load the runtime loader, and return a guard fake.
	 *
	 * @param bool $allowed Whether the sibling guard permits registration.
	 * @return object
	 */
	private function boot_loader( bool $allowed = true ): object {
		if ( ! defined( 'MYCELIUM_PATH' ) ) {
			define( 'MYCELIUM_PATH', dirname( __DIR__, 2 ) . '/' );
		}

		$GLOBALS['_wp_test_action_callbacks'] = array();
		require_once MYCELIUM_PATH . 'includes/abilities/suites/loader.php';

		return new class( $allowed ) {
			private bool $allowed;

			public function __construct( bool $allowed ) {
				$this->allowed = $allowed;
			}

			public function should_register(): bool {
				return $this->allowed;
			}
		};
	}
}
