<?php
/**
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

final class FluentMessagingLoaderTimingTest extends TestCase {
	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_repeat_scan_loads_late_vendor_once_and_absence_loads_nothing(): void {
		$root = dirname( __DIR__, 2 );
		require_once $root . '/tests/stubs/wordpress-stubs.php';
		require_once $root . '/includes/compat.php';
		if ( ! defined( 'MYCELIUM_PATH' ) ) {
			define( 'MYCELIUM_PATH', $root . '/' );
		}
		require_once $root . '/includes/abilities/fluent/loader.php';

		$guard = new class {
			public function should_register() { return true; }
		};
		$GLOBALS['_wp_test_action_callbacks'] = array();

		mycelium_load_fluent_suite( $guard );
		$this->assertEmpty( $GLOBALS['_wp_test_action_callbacks']['wp_abilities_api_init'] ?? array() );
		mycelium_schedule_fluent_suite_rescan( $guard );
		$this->assertCount( 1, $GLOBALS['_wp_test_action_callbacks']['plugins_loaded'] ?? array() );

		define( 'FLUENT_MESSAGING_CHAT_VERSION', '2.5.0' );
		do_action( 'plugins_loaded' );
		$after_late_load = count( $GLOBALS['_wp_test_action_callbacks']['wp_abilities_api_init'] ?? array() );
		$this->assertSame( 3, $after_late_load, 'Both Messaging registration files plus the any-Fluent cross-module file must load after the late constant appears.' );
		$this->assertContains( 'fluent_abilities_register_messaging_v2', $GLOBALS['_wp_test_action_callbacks']['wp_abilities_api_init'] );

		do_action( 'plugins_loaded' );
		$this->assertSame( $after_late_load, count( $GLOBALS['_wp_test_action_callbacks']['wp_abilities_api_init'] ?? array() ), 'require_once must keep the repeat scan idempotent.' );
	}
}
