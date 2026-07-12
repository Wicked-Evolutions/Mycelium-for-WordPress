<?php
/**
 * Knowledge publishing must not bypass the admin-only document boundary.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\AbilitiesForAI\Knowledge\REST\DocumentsController;

if ( ! class_exists( 'WP_REST_Controller' ) ) {
	class WP_REST_Controller {}
}

class KnowledgePublishAuthorizationTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['_test_user_caps'] );
	}

	public function test_author_capability_cannot_publish_protected_knowledge_document(): void {
		$GLOBALS['_test_user_caps'] = array( 'publish_posts' );

		$this->assertFalse( ( new DocumentsController() )->publish_check() );
	}

	public function test_admin_still_needs_wordpress_publish_capability(): void {
		$controller = new DocumentsController();

		$GLOBALS['_test_user_caps'] = array( 'manage_options' );
		$this->assertFalse( $controller->publish_check() );

		$GLOBALS['_test_user_caps'] = array( 'manage_options', 'publish_posts' );
		$this->assertTrue( $controller->publish_check() );
	}
}
