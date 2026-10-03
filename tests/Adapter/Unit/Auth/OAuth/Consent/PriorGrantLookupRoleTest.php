<?php
/**
 * Silent authorization must preserve a previously consented role downgrade.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth\Consent
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth\Consent;

use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\PriorGrantLookup;

final class PriorGrantLookupRoleTest extends TestCase {

	private object $original_wpdb;

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'];
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
	}

	public function test_latest_grant_returns_scopes_and_selected_role(): void {
		$row = (object) array(
			'scope'         => 'abilities:content:read abilities:media:read',
			'selected_role' => 'editor',
		);
		$GLOBALS['wpdb'] = $this->wpdb_returning( $row );

		$this->assertSame(
			array(
				'scopes'        => array( 'abilities:content:read', 'abilities:media:read' ),
				'selected_role' => 'editor',
			),
			PriorGrantLookup::grant_for( 'client-1', 7 )
		);
		$this->assertStringContainsString( 'selected_role', $GLOBALS['wpdb']->prepared );
	}

	/** @dataProvider unprovable_role_provider */
	public function test_missing_or_empty_role_is_not_treated_as_proven( object $row ): void {
		$GLOBALS['wpdb'] = $this->wpdb_returning( $row );
		$grant = PriorGrantLookup::grant_for( 'client-1', 7 );

		$this->assertNull( $grant['selected_role'] );
	}

	public static function unprovable_role_provider(): array {
		return array(
			'legacy row' => array( (object) array( 'scope' => 'abilities:content:read' ) ),
			'empty role' => array( (object) array( 'scope' => 'abilities:content:read', 'selected_role' => '' ) ),
		);
	}

	public function test_missing_grant_returns_null_and_empty_scopes_wrapper(): void {
		$GLOBALS['wpdb'] = $this->wpdb_returning( null );
		$this->assertNull( PriorGrantLookup::grant_for( 'client-1', 7 ) );
		$this->assertSame( array(), PriorGrantLookup::scopes_for( 'client-1', 7 ) );
	}

	public function test_newest_expired_finite_deadline_forces_interactive_authorization_without_fallback(): void {
		$GLOBALS['wpdb'] = $this->wpdb_returning( (object) array(
			'revoked' => 0,
			'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 300 ),
			'authorization_expires_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ),
		) );

		$this->assertNull( PriorGrantLookup::deadline_evidence_for_silent( 'client-1', 7 ) );
		$this->assertStringContainsString( 'ORDER BY created_at DESC, id DESC', $GLOBALS['wpdb']->prepared );
		$this->assertStringNotContainsString( 'expires_at >', $GLOBALS['wpdb']->prepared );
		$this->assertStringNotContainsString( 'revoked = 0', $GLOBALS['wpdb']->prepared );
	}

	public function test_valid_explicit_null_deadline_is_eligible_for_legacy_silent_authorization(): void {
		$GLOBALS['wpdb'] = $this->wpdb_returning( (object) array(
			'revoked' => 0,
			'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 300 ),
			'authorization_expires_at' => null,
		) );

		$this->assertSame(
			array( 'eligible' => true, 'deadline' => null ),
			PriorGrantLookup::deadline_evidence_for_silent( 'client-1', 7 )
		);
	}

	private function wpdb_returning( ?object $row ): object {
		return new class( $row ) {
			public string $prefix = 'wp_';
			public string $prepared = '';
			public function __construct( private ?object $row ) {}
			public function prepare( $query, ...$args ) {
				$this->prepared = (string) $query;
				return $query;
			}
			public function get_row( $query ) { return $this->row; }
		};
	}
}
