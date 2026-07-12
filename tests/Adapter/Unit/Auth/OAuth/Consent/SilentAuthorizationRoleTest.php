<?php
/**
 * Tests for fail-closed role preservation during silent authorization.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth\Consent
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth\Consent;

use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\SilentAuthorizationRole;

final class SilentAuthorizationRoleTest extends TestCase {

	public function test_preserves_proven_role_user_still_holds(): void {
		$grant = array( 'scopes' => array( 'abilities:read' ), 'selected_role' => 'editor' );
		$this->assertSame( 'editor', SilentAuthorizationRole::resolve( $grant, array( 'administrator', 'editor' ) ) );
	}

	public function test_missing_prior_grant_requires_interactive_consent(): void {
		$this->assertNull( SilentAuthorizationRole::resolve( null, array( 'administrator' ) ) );
	}

	public function test_legacy_empty_role_requires_interactive_consent(): void {
		$grant = array( 'scopes' => array( 'abilities:read' ), 'selected_role' => null );
		$this->assertNull( SilentAuthorizationRole::resolve( $grant, array( 'administrator' ) ) );
	}

	public function test_role_user_no_longer_holds_requires_interactive_consent(): void {
		$grant = array( 'scopes' => array( 'abilities:read' ), 'selected_role' => 'editor' );
		$this->assertNull( SilentAuthorizationRole::resolve( $grant, array( 'subscriber' ) ) );
	}
}
