<?php
/**
 * Unit Tests — legacy Knowledge Layer activity-logger helpers.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/abilities/activity-logger.php';

class LegacyActivityLoggerTest extends TestCase {

	protected function setUp(): void {
		global $_wp_registered_abilities;
		$_wp_registered_abilities = array();
	}

	private function register_meta( $slug, array $meta ) {
		wp_register_ability(
			$slug,
			array(
				'category'            => 'diagnostic',
				'meta'                => $meta,
				'execute_callback'    => static function () {
					return array( 'ok' => true );
				},
				'permission_callback' => static function () {
					return true;
				},
			)
		);
	}

	public function test_compiled_and_replaces_read_from_namespaced_bucket() {
		$this->register_meta(
			'diagnostic/site-overview',
			array(
				'wicked_evolutions' => array(
					'compiled' => true,
					'replaces' => 'site-health.php',
				),
			)
		);

		$this->assertTrue( abilities_kl_detect_is_compiled( 'diagnostic/site-overview', array( 'ok' => true ) ) );
		$this->assertSame( 'site-health.php', abilities_kl_get_replaced_surface( 'diagnostic/site-overview' ) );
	}

	public function test_top_level_compiled_and_replaces_are_ignored() {
		$this->register_meta(
			'diagnostic/site-overview',
			array(
				'compiled' => true,
				'replaces' => 'site-health.php',
			)
		);

		$this->assertFalse(
			abilities_kl_detect_is_compiled( 'diagnostic/site-overview', array( 'ok' => true ) ),
			'top-level meta.compiled must not be read after the #7 namespace migration.'
		);
		$this->assertNull(
			abilities_kl_get_replaced_surface( 'diagnostic/site-overview' ),
			'top-level meta.replaces must not be read after the #7 namespace migration.'
		);
	}
}
