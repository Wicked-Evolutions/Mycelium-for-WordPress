<?php
/**
 * #88: SelectedRoleEnforcer — caps downgrade for OAuth-bound user.
 *
 * Pins the contract for the `user_has_cap` filter that scopes a multi-role
 * operator's effective capabilities to the role they selected at consent.
 *
 * Pass-through paths (must not mutate $allcaps):
 *   - Not an OAuth request
 *   - selected_role is empty (the token carries no role restriction)
 *   - User being checked is not the OAuth-bound user (defensive — no
 *     downgrade for other users on the same request)
 *
 * Downgrade path:
 *   - Only WordPress grants supported by the selected role survive
 *
 * Fail-closed:
 *   - Unknown role slug → empty caps (never silently full caps)
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Auth\OAuth\OAuthRequestContext;
use WickedEvolutions\McpAdapter\Auth\OAuth\SelectedRoleEnforcer;

final class SelectedRoleEnforcerTest extends TestCase {

	private const ADMIN_PREREQUISITES = array(
		'install_plugins' => true,
		'activate_plugins' => true,
		'switch_themes' => true,
	);

	private const DERIVED_GRANTS = array(
		'view_site_health_checks' => true,
		'install_languages' => true,
		'resume_plugins' => true,
		'resume_themes' => true,
	);

	protected function setUp(): void {
		OAuthRequestContext::reset();
		SelectedRoleEnforcer::set_resolver( null );
		$GLOBALS['wp_test_roles'] = array(
			'administrator' => array(
				'name'         => 'Administrator',
				'capabilities' => array(
					'manage_options' => true,
					'edit_posts'     => true,
					'edit_pages'     => true,
				),
			),
			'editor' => array(
				'name'         => 'Editor',
				'capabilities' => array(
					'edit_posts' => true,
					'edit_pages' => true,
				),
			),
			'author' => array(
				'name'         => 'Author',
				'capabilities' => array(
					'edit_posts' => true,
				),
			),
		);
	}

	protected function tearDown(): void {
		OAuthRequestContext::reset();
		SelectedRoleEnforcer::set_resolver( null );
		unset( $GLOBALS['wp_test_roles'] );
	}

	// -------------------------------------------------------------------------
	// Pass-through paths
	// -------------------------------------------------------------------------

	public function test_passthrough_when_not_an_oauth_request(): void {
		$allcaps = array( 'manage_options' => true, 'edit_posts' => true );
		$user    = (object) array( 'ID' => 7 );

		$result = SelectedRoleEnforcer::apply( $allcaps, array( 'manage_options' ), array(), $user );

		$this->assertSame( $allcaps, $result, 'Non-OAuth requests must pass through untouched.' );
	}

	public function test_passthrough_when_selected_role_is_empty(): void {
		// The OAuth token has an empty selected_role.
		OAuthRequestContext::set( 7, array( 'abilities:read' ), 'https://example.com/wp-json/mcp/x', 'client-x', 1, '' );

		$allcaps = array( 'manage_options' => true );
		$user    = (object) array( 'ID' => 7 );

		$result = SelectedRoleEnforcer::apply( $allcaps, array( 'manage_options' ), array(), $user );

		$this->assertSame( $allcaps, $result, 'Empty selected_role must not downgrade.' );
	}

	public function test_passthrough_when_checked_user_is_not_oauth_bound_user(): void {
		// OAuth bound to user 7; cap check is against user 42 (e.g. admin UI
		// inspecting another user's caps). We must not downgrade user 42.
		OAuthRequestContext::set( 7, array(), 'https://example.com/wp-json/mcp/x', 'client-x', 1, 'editor' );

		$allcaps = array( 'manage_options' => true, 'edit_posts' => true );
		$user    = (object) array( 'ID' => 42 );

		$result = SelectedRoleEnforcer::apply( $allcaps, array( 'manage_options' ), array(), $user );

		$this->assertSame( $allcaps, $result );
	}

	public function test_passthrough_when_user_id_unresolvable(): void {
		// Edge: filter called with a $user that has no ID property and isn't numeric.
		OAuthRequestContext::set( 7, array(), 'https://example.com/wp-json/mcp/x', 'client-x', 1, 'editor' );

		$allcaps = array( 'manage_options' => true );
		$result  = SelectedRoleEnforcer::apply( $allcaps, array( 'manage_options' ), array(), null );

		$this->assertSame( $allcaps, $result );
	}

	// -------------------------------------------------------------------------
	// Downgrade path
	// -------------------------------------------------------------------------

	public function test_downgrades_oauth_bound_user_caps_to_selected_role(): void {
		OAuthRequestContext::set( 7, array(), 'https://example.com/wp-json/mcp/x', 'client-x', 1, 'editor' );

		$allcaps = array( 'manage_options' => true, 'edit_posts' => true, 'edit_pages' => true );
		$user    = (object) array( 'ID' => 7 );

		$result = SelectedRoleEnforcer::apply( $allcaps, array( 'manage_options' ), array(), $user );

		// Only the caps granted by both WordPress and the selected role survive.
		$this->assertArrayNotHasKey( 'manage_options', $result, 'Admin-only cap must not survive editor downgrade.' );
		$this->assertSame( true, $result['edit_posts'] ?? null );
		$this->assertSame( true, $result['edit_pages'] ?? null );
	}

	public function test_downgrade_is_deterministic_across_repeated_calls(): void {
		OAuthRequestContext::set( 7, array(), 'https://example.com/wp-json/mcp/x', 'client-x', 1, 'author' );

		$allcaps = array( 'manage_options' => true, 'edit_posts' => true );
		$user    = (object) array( 'ID' => 7 );

		$first  = SelectedRoleEnforcer::apply( $allcaps, array( 'edit_posts' ), array(), $user );
		$second = SelectedRoleEnforcer::apply( $allcaps, array( 'edit_posts' ), array(), $user );

		$this->assertSame( $first, $second );
		$this->assertArrayNotHasKey( 'manage_options', $first );
	}

	public function test_downgrade_resolves_user_id_from_numeric_argument(): void {
		// Some callers pass a user ID rather than a WP_User object.
		OAuthRequestContext::set( 7, array(), 'https://example.com/wp-json/mcp/x', 'client-x', 1, 'editor' );

		$allcaps = array( 'manage_options' => true, 'edit_posts' => true );

		$result = SelectedRoleEnforcer::apply( $allcaps, array( 'manage_options' ), array(), 7 );

		$this->assertArrayNotHasKey( 'manage_options', $result );
		$this->assertSame( true, $result['edit_posts'] ?? null );
	}

	public static function derived_grant_cases(): iterable {
		yield 'administrator only' => array( 'administrator', array( 'administrator' ), false, array_keys( self::DERIVED_GRANTS ) );
		yield 'editor only' => array( 'editor', array( 'editor' ), false, array() );
		yield 'administrator selected from two roles' => array( 'administrator', array( 'administrator', 'editor' ), false, array_keys( self::DERIVED_GRANTS ) );
		yield 'editor selected from two roles' => array( 'editor', array( 'administrator', 'editor' ), false, array() );
		// Compare the primitive filter output. WordPress map_meta_cap separately
		// denies the requested install_languages check for a site administrator.
		yield 'multisite primitive capability map' => array( 'administrator', array( 'administrator' ), true, array( 'install_languages', 'resume_plugins', 'resume_themes' ) );
	}

	#[DataProvider( 'derived_grant_cases' )]
	public function test_derived_grants_require_the_selected_role( string $role, array $assigned, bool $multisite, array $granted ): void {
		$this->register_core_grant_filters();
		try {
			$GLOBALS['wp_test_is_multisite'] = $multisite;
			$GLOBALS['wp_test_roles']['administrator']['capabilities'] += self::ADMIN_PREREQUISITES;
			OAuthRequestContext::set( 7, array(), 'https://example.com/wp-json/mcp/x', 'client-x', 1, $role );
			$raw_grants = array( 'moderate_comments' => true );
			foreach ( $assigned as $role_slug ) {
				$raw_grants += $GLOBALS['wp_test_roles'][ $role_slug ]['capabilities'];
			}
			$user = (object) array( 'ID' => 7, 'allcaps' => $raw_grants );
			$filtered = $this->apply_cap_filters( $user );

			$this->assertEqualsCanonicalizing( $granted, array_keys( array_intersect_key( array_filter( $filtered ), self::DERIVED_GRANTS ) ) );
			$this->assertArrayNotHasKey( 'moderate_comments', $filtered );
		} finally {
			remove_all_filters( 'user_has_cap' );
			unset( $GLOBALS['wp_test_is_multisite'] );
		}
	}

	public static function stored_denials(): iterable {
		yield 'boolean false' => array( false );
		yield 'numeric zero' => array( 0 );
		yield 'string zero' => array( '0' );
	}

	#[DataProvider( 'stored_denials' )]
	public function test_preserves_denied_prerequisites_and_derived_caps( bool|int|string $denial ): void {
		$this->register_core_grant_filters();
		try {
			$GLOBALS['wp_test_roles']['administrator']['capabilities'] += self::ADMIN_PREREQUISITES;
			OAuthRequestContext::set( 7, array(), 'https://example.com/wp-json/mcp/x', 'client-x', 1, 'administrator' );
			$user = (object) array(
				'ID' => 7,
				'allcaps' => array(
					'manage_options' => true,
					'install_plugins' => true,
					'activate_plugins' => true,
					'switch_themes' => true,
					'resume_plugins' => $denial,
				),
				'caps' => array( 'resume_plugins' => $denial ),
			);
			\add_filter( 'user_has_cap', static function ( array $grants ): array {
				unset( $grants['install_plugins'], $grants['manage_options'] );
				$grants['resume_themes'] = false;
				return $grants;
			}, 5 );
			$result = $this->apply_cap_filters( $user );

			$this->assertEmpty( $result['install_plugins'] ?? null );
			$this->assertEmpty( $result['manage_options'] ?? null );
			foreach ( array_keys( self::DERIVED_GRANTS ) as $cap ) {
				$this->assertEmpty( $result[ $cap ] ?? null, $cap );
			}
		} finally {
			remove_all_filters( 'user_has_cap' );
		}
	}

	public function test_excludes_raw_prerequisite_denials_even_when_filtered_grant_is_true(): void {
		$this->register_core_grant_filters();
		try {
			$GLOBALS['wp_test_roles']['administrator']['capabilities'] += self::ADMIN_PREREQUISITES;
			OAuthRequestContext::set( 7, array(), 'https://example.com/wp-json/mcp/x', 'client-x', 1, 'administrator' );
			$user = (object) array(
				'ID' => 7,
				'allcaps' => array_replace( self::ADMIN_PREREQUISITES, array( 'install_plugins' => false ) ),
			);
			\add_filter( 'user_has_cap', static function ( array $grants ): array {
				$grants['install_plugins'] = true;
				$grants['view_site_health_checks'] = true;
				$grants['install_languages'] = true;
				return $grants;
			}, 5 );
			$result = $this->apply_cap_filters( $user );

			$this->assertEmpty( $result['install_plugins'] ?? null );
			$this->assertEmpty( $result['view_site_health_checks'] ?? null );
			$this->assertEmpty( $result['install_languages'] ?? null );
			$this->assertTrue( $result['resume_plugins'] );
			$this->assertTrue( $result['resume_themes'] );
		} finally {
			remove_all_filters( 'user_has_cap' );
		}
	}

	public function test_respects_removed_core_callback_and_later_denials(): void {
		$this->register_core_grant_filters( false );
		try {
			$GLOBALS['wp_test_roles']['administrator']['capabilities'] += self::ADMIN_PREREQUISITES;
			OAuthRequestContext::set( 7, array(), 'https://example.com/wp-json/mcp/x', 'client-x', 1, 'administrator' );
			$user = (object) array(
				'ID' => 7,
				'allcaps' => self::ADMIN_PREREQUISITES + array( 'view_site_health_checks' => true ),
			);
			\add_filter( 'user_has_cap', static function ( array $grants ): array {
				$grants['resume_themes'] = false;
				return $grants;
			}, 11 );
			$result = $this->apply_cap_filters( $user );

			$this->assertEmpty( $result['view_site_health_checks'] ?? null );
			$this->assertFalse( $result['resume_themes'] );
			$this->assertTrue( $result['resume_plugins'] );
			$this->assertTrue( $result['install_languages'] );
		} finally {
			remove_all_filters( 'user_has_cap' );
		}
	}

	private function register_core_grant_filters( bool $register_site_health = true ): void {
		require_once dirname( __DIR__, 3 ) . '/fixtures/wordpress-derived-caps.php';
		\add_filter( 'user_has_cap', 'wp_maybe_grant_install_languages_cap', 1 );
		\add_filter( 'user_has_cap', 'wp_maybe_grant_resume_extensions_caps', 1 );
		if ( $register_site_health ) {
			\add_filter( 'user_has_cap', 'wp_maybe_grant_site_health_caps', 1, 4 );
		}
		\add_filter( 'user_has_cap', array( SelectedRoleEnforcer::class, 'apply' ), 10, 4 );
	}

	private function apply_cap_filters( object $user ): array {
		// The adapter test bootstrap dispatches in registration order.
		usort( $GLOBALS['wp_test_filters']['user_has_cap'], static fn( array $a, array $b ): int => $a['pri'] <=> $b['pri'] );
		return \apply_filters( 'user_has_cap', $user->allcaps, array( 'view_site_health_checks' ), array( 'view_site_health_checks', $user->ID ), $user );
	}

	// -------------------------------------------------------------------------
	// Fail-closed: unknown role
	// -------------------------------------------------------------------------

	public function test_unknown_role_yields_empty_caps_not_full_caps(): void {
		// If a token somehow carried a role slug that no longer exists (role
		// removed by an admin between consent and bearer-auth), the enforcer
		// must fail closed — zero caps, not the user's underlying allcaps.
		OAuthRequestContext::set( 7, array(), 'https://example.com/wp-json/mcp/x', 'client-x', 1, 'phantom_role' );

		$allcaps = array( 'manage_options' => true, 'edit_posts' => true );
		$user    = (object) array( 'ID' => 7 );

		$result = SelectedRoleEnforcer::apply( $allcaps, array( 'manage_options' ), array(), $user );

		$this->assertSame( array(), $result );
	}

	public function test_role_with_empty_capabilities_yields_empty_caps(): void {
		$GLOBALS['wp_test_roles']['empty_role'] = array(
			'name'         => 'Empty',
			'capabilities' => array(),
		);
		OAuthRequestContext::set( 7, array(), 'https://example.com/wp-json/mcp/x', 'client-x', 1, 'empty_role' );

		$allcaps = array( 'manage_options' => true );
		$user    = (object) array( 'ID' => 7 );

		$result = SelectedRoleEnforcer::apply( $allcaps, array( 'manage_options' ), array(), $user );

		$this->assertSame( array(), $result );
	}

	// -------------------------------------------------------------------------
	// Resolver injection (tests / future overrides)
	// -------------------------------------------------------------------------

	public function test_custom_resolver_overrides_wp_roles_default(): void {
		SelectedRoleEnforcer::set_resolver( static function ( string $role ): array {
			return $role === 'custom' ? array( 'custom_cap' => true ) : array();
		} );

		OAuthRequestContext::set( 7, array(), 'https://example.com/wp-json/mcp/x', 'client-x', 1, 'custom' );

		$allcaps = array( 'manage_options' => true, 'custom_cap' => true );
		$user    = (object) array( 'ID' => 7 );

		$result = SelectedRoleEnforcer::apply( $allcaps, array( 'custom_cap' ), array(), $user );

		$this->assertSame( array( 'custom_cap' => true ), $result );
	}

	public function test_resolver_returning_non_array_falls_back_to_empty(): void {
		SelectedRoleEnforcer::set_resolver( static function ( string $role ) {
			return null;
		} );

		OAuthRequestContext::set( 7, array(), 'https://example.com/wp-json/mcp/x', 'client-x', 1, 'editor' );

		$allcaps = array( 'manage_options' => true );
		$user    = (object) array( 'ID' => 7 );

		$result = SelectedRoleEnforcer::apply( $allcaps, array( 'manage_options' ), array(), $user );

		$this->assertSame( array(), $result );
	}

	// -------------------------------------------------------------------------
	// role_capabilities() direct contract (used by future callers + diagnostics)
	// -------------------------------------------------------------------------

	public function test_role_capabilities_returns_role_caps_for_known_slug(): void {
		$caps = SelectedRoleEnforcer::role_capabilities( 'editor' );

		$this->assertSame( true, $caps['edit_posts'] ?? null );
		$this->assertArrayNotHasKey( 'manage_options', $caps );
	}

	public function test_role_capabilities_empty_string_returns_empty_array(): void {
		$this->assertSame( array(), SelectedRoleEnforcer::role_capabilities( '' ) );
	}

	public function test_role_capabilities_unknown_role_returns_empty_array(): void {
		$this->assertSame( array(), SelectedRoleEnforcer::role_capabilities( 'phantom_role' ) );
	}
}
