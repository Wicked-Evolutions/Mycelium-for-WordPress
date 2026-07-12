<?php
/**
 * H-4: Atomic rate-limit counters — object cache path and site-transient fallback.
 *
 * Pre-fix: record_dcr used get_transient + increment + set_transient, which is
 * non-atomic and per-blog in multisite. On a network with N subsites, an attacker
 * got N independent 10/min budgets.
 *
 * After fix:
 *   - Object-cache path: wp_cache_add (atomic init) + wp_cache_incr (atomic incr).
 *   - Fallback path: one DB advisory lock spans both network-wide site-transient
 *     counters, and lock uncertainty denies admission.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth;

use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Auth\OAuth\RateLimiter;

final class RateLimiterAtomicTest extends TestCase {
	private object $original_wpdb;

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'];
		$GLOBALS['wp_test_site_transients'] = array();
		$GLOBALS['wp_test_transients']      = array();
		$GLOBALS['wp_test_object_cache']    = array();
		wp_using_ext_object_cache( false );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
		$GLOBALS['wp_test_site_transients'] = array();
		$GLOBALS['wp_test_transients']      = array();
		$GLOBALS['wp_test_object_cache']    = array();
		wp_using_ext_object_cache( false );
	}

	public function test_site_transient_admission_consumes_both_windows_under_one_lock(): void {
		$db = $this->locking_wpdb();
		$GLOBALS['wpdb'] = $db;
		$ip = '198.51.100.30';

		$this->assertTrue( RateLimiter::admit_dcr( $ip ) );
		$this->assertSame( 1, (int) get_site_transient( 'abilities_oauth_dcr_rpm_' . md5( $ip ) ) );
		$this->assertSame( 1, (int) get_site_transient( 'abilities_oauth_dcr_rph_' . md5( $ip ) ) );
		$this->assertCount( 1, array_filter( $db->queries, fn( string $q ): bool => str_contains( $q, 'GET_LOCK' ) ) );
		$this->assertCount( 1, array_filter( $db->queries, fn( string $q ): bool => str_contains( $q, 'RELEASE_LOCK' ) ) );
	}

	public function test_site_transient_admission_allows_exactly_ten_per_minute(): void {
		$GLOBALS['wpdb'] = $this->locking_wpdb();
		$ip = '198.51.100.31';

		for ( $i = 0; $i < 10; ++$i ) {
			$this->assertTrue( RateLimiter::admit_dcr( $ip ) );
		}
		$this->assertSame( 60, RateLimiter::admit_dcr( $ip ) );
		$this->assertSame( 10, (int) get_site_transient( 'abilities_oauth_dcr_rpm_' . md5( $ip ) ) );
	}

	public function test_site_transient_admission_preserves_hour_retry_semantics(): void {
		$GLOBALS['wpdb'] = $this->locking_wpdb();
		$ip = '198.51.100.32';
		set_site_transient( 'abilities_oauth_dcr_rph_' . md5( $ip ), 100, 3600 );

		$this->assertSame( 3600, RateLimiter::admit_dcr( $ip ) );
	}

	public function test_site_transient_admission_fails_closed_when_lock_cannot_be_acquired(): void {
		$GLOBALS['wpdb'] = $this->locking_wpdb( false );
		$ip = '198.51.100.33';

		$this->assertSame( 60, RateLimiter::admit_dcr( $ip ) );
		$this->assertFalse( get_site_transient( 'abilities_oauth_dcr_rpm_' . md5( $ip ) ) );
		$this->assertFalse( get_site_transient( 'abilities_oauth_dcr_rph_' . md5( $ip ) ) );
	}

	public function test_site_transient_admission_fails_closed_when_lock_release_is_uncertain(): void {
		$GLOBALS['wpdb'] = $this->locking_wpdb( true, false );
		$this->assertSame( 60, RateLimiter::admit_dcr( '198.51.100.34' ) );
	}

	public function test_object_cache_admission_uses_atomic_values_and_blocks_eleventh_request(): void {
		wp_using_ext_object_cache( true );
		$ip = '198.51.100.35';

		for ( $i = 0; $i < 10; ++$i ) {
			$this->assertTrue( RateLimiter::admit_dcr( $ip ) );
		}
		$this->assertSame( 60, RateLimiter::admit_dcr( $ip ) );
		$this->assertSame( 11, (int) wp_cache_get( 'abilities_oauth_dcr_rpm_' . md5( $ip ), 'oauth_rate' ) );
		$this->assertSame( 10, (int) wp_cache_get( 'abilities_oauth_dcr_rph_' . md5( $ip ), 'oauth_rate' ) );
	}

	public function test_revoke_site_transient_admission_allows_only_final_slot(): void {
		$GLOBALS['wpdb'] = $this->locking_wpdb();
		$ip      = '198.51.100.36';
		$key_min = 'abilities_oauth_rev_rpm_' . md5( $ip );
		$key_hr  = 'abilities_oauth_rev_rph_' . md5( $ip );
		set_site_transient( $key_min, 19, 60 );
		set_site_transient( $key_hr, 199, 3600 );

		$this->assertTrue( RateLimiter::admit_revoke( $ip ) );
		$this->assertSame( 60, RateLimiter::admit_revoke( $ip ) );
		$this->assertSame( 20, (int) get_site_transient( $key_min ) );
		$this->assertSame( 200, (int) get_site_transient( $key_hr ) );
	}

	public function test_revoke_object_cache_admission_allows_only_final_slot(): void {
		wp_using_ext_object_cache( true );
		$ip      = '198.51.100.37';
		$key_min = 'abilities_oauth_rev_rpm_' . md5( $ip );
		$key_hr  = 'abilities_oauth_rev_rph_' . md5( $ip );
		wp_cache_set( $key_min, 19, 'oauth_rate' );
		wp_cache_set( $key_hr, 199, 'oauth_rate' );

		$this->assertTrue( RateLimiter::admit_revoke( $ip ) );
		$this->assertSame( 60, RateLimiter::admit_revoke( $ip ) );
		$this->assertSame( 21, (int) wp_cache_get( $key_min, 'oauth_rate' ) );
		$this->assertSame( 200, (int) wp_cache_get( $key_hr, 'oauth_rate' ) );
	}

	public function test_revoke_site_transient_admission_fails_closed_on_lock_failure(): void {
		$GLOBALS['wpdb'] = $this->locking_wpdb( false );
		$ip = '198.51.100.38';

		$this->assertSame( 60, RateLimiter::admit_revoke( $ip ) );
		$this->assertFalse( get_site_transient( 'abilities_oauth_rev_rpm_' . md5( $ip ) ) );
		$this->assertFalse( get_site_transient( 'abilities_oauth_rev_rph_' . md5( $ip ) ) );
	}

	public function test_revoke_site_transient_admission_fails_closed_on_release_failure(): void {
		$GLOBALS['wpdb'] = $this->locking_wpdb( true, false );

		$this->assertSame( 60, RateLimiter::admit_revoke( '198.51.100.39' ) );
	}

	public function test_revoke_object_cache_admission_fails_closed_on_increment_failure(): void {
		wp_using_ext_object_cache( true );
		$GLOBALS['wp_test_cache_add_result']  = false;
		$GLOBALS['wp_test_cache_incr_result'] = false;

		$this->assertSame( 60, RateLimiter::admit_revoke( '198.51.100.40' ) );

		unset( $GLOBALS['wp_test_cache_add_result'], $GLOBALS['wp_test_cache_incr_result'] );
	}

	private function locking_wpdb( bool $acquire = true, bool $release = true ): object {
		return new class( $acquire, $release ) {
			public array $queries = array();
			public function __construct( private bool $acquire, private bool $release ) {}
			public function prepare( $query, ...$args ) { return $query; }
			public function get_var( $query ) {
				$this->queries[] = (string) $query;
				return str_contains( (string) $query, 'RELEASE_LOCK' )
					? ( $this->release ? '1' : '0' )
					: ( $this->acquire ? '1' : '0' );
			}
		};
	}

	// -------------------------------------------------------------------------
	// Site-transient path (default, no external object cache)
	// -------------------------------------------------------------------------

	public function test_site_transient_path_increments_network_wide_counter(): void {
		$ip  = '198.51.100.1';
		$key = 'abilities_oauth_dcr_rpm_' . md5( $ip );

		// No entry → check returns allowed, counter is 0.
		$this->assertTrue( RateLimiter::check_dcr( $ip ) === true );
		$this->assertSame( 0, (int) get_site_transient( $key ) );

		RateLimiter::record_dcr( $ip );
		$this->assertSame( 1, (int) get_site_transient( $key ) );

		RateLimiter::record_dcr( $ip );
		$this->assertSame( 2, (int) get_site_transient( $key ) );
	}

	public function test_site_transient_path_does_not_write_per_blog_transient(): void {
		$ip  = '198.51.100.2';
		$key = 'abilities_oauth_dcr_rpm_' . md5( $ip );

		RateLimiter::record_dcr( $ip );

		// Per-blog transient must remain untouched.
		$this->assertFalse( get_transient( $key ), 'Per-blog transient must not be written' );
	}

	public function test_site_transient_limit_blocks_at_threshold(): void {
		$ip     = '198.51.100.3';
		$key_hr = 'abilities_oauth_dcr_rph_' . md5( $ip );

		set_site_transient( $key_hr, 100, 3600 );

		$result = RateLimiter::check_dcr( $ip );
		$this->assertSame( 3600, $result, 'Hour limit must block via site_transient' );
	}

	// -------------------------------------------------------------------------
	// Object-cache path
	// -------------------------------------------------------------------------

	public function test_object_cache_path_uses_wp_cache_add_and_incr(): void {
		wp_using_ext_object_cache( true );
		$ip      = '198.51.100.10';
		$key_min = 'abilities_oauth_dcr_rpm_' . md5( $ip );

		// First record: cache is empty → wp_cache_add inits to 0, incr → 1.
		RateLimiter::record_dcr( $ip );
		$this->assertSame( 1, (int) wp_cache_get( $key_min, 'oauth_rate' ) );

		// Second record: incr → 2.
		RateLimiter::record_dcr( $ip );
		$this->assertSame( 2, (int) wp_cache_get( $key_min, 'oauth_rate' ) );
	}

	public function test_object_cache_path_check_reads_from_cache(): void {
		wp_using_ext_object_cache( true );
		$ip      = '198.51.100.11';
		$key_min = 'abilities_oauth_dcr_rpm_' . md5( $ip );

		wp_cache_set( $key_min, 10, 'oauth_rate' ); // at limit

		$result = RateLimiter::check_dcr( $ip );
		$this->assertSame( 60, $result, 'check_dcr must read from object cache' );
	}

	public function test_object_cache_path_does_not_write_site_transient(): void {
		wp_using_ext_object_cache( true );
		$ip  = '198.51.100.12';
		$key = 'abilities_oauth_dcr_rpm_' . md5( $ip );

		RateLimiter::record_dcr( $ip );

		// Site transient must remain untouched.
		$this->assertFalse( get_site_transient( $key ), 'Site transient must not be written on object-cache path' );
	}

	// -------------------------------------------------------------------------
	// Revoke uses same primitives (regression guard)
	// -------------------------------------------------------------------------

	public function test_record_revoke_increments_site_transient(): void {
		$ip  = '198.51.100.20';
		$key = 'abilities_oauth_rev_rpm_' . md5( $ip );

		RateLimiter::record_revoke( $ip );
		$this->assertSame( 1, (int) get_site_transient( $key ) );
	}

	public function test_record_revoke_uses_object_cache_when_available(): void {
		wp_using_ext_object_cache( true );
		$ip  = '198.51.100.21';
		$key = 'abilities_oauth_rev_rpm_' . md5( $ip );

		RateLimiter::record_revoke( $ip );
		$this->assertSame( 1, (int) wp_cache_get( $key, 'oauth_rate' ) );
	}
}
