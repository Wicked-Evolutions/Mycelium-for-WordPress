<?php
/**
 * Tests for PolicyStore — Appendix H.2.4 silent-cap resolution.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth\Consent
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth\Consent;

use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\PolicyStore;

final class PolicyStoreTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['wp_test_options']  = array();
		$GLOBALS['wp_test_filters']  = array();
	}

	public function test_default_when_no_option_or_filter(): void {
		$this->assertSame( PolicyStore::DEFAULT_SILENT_DAYS, PolicyStore::consent_max_silent_days() );
	}

	public function test_renewal_policy_defaults_to_no_scheduled_reauthorization(): void {
		$this->assertSame(
			array(
				'access_ttl_seconds' => 86400,
				'refresh_token_timeout_seconds' => 7776000,
				'authorization_deadline_days' => 0,
			),
			PolicyStore::renewal_policy()
		);
		$this->assertNull( PolicyStore::new_authorization_deadline( 1_700_000_000 ) );
	}

	public function test_renewal_policy_uses_valid_per_field_values_and_rejects_malformed_ones(): void {
		update_option( PolicyStore::OPTION_RENEWAL_POLICY, array(
			'access_ttl_seconds' => '600',
			'refresh_token_timeout_seconds' => 'not-a-number',
			'authorization_deadline_days' => 31,
		) );

		$this->assertSame(
			array(
				'access_ttl_seconds' => 600,
				'refresh_token_timeout_seconds' => PolicyStore::DEFAULT_REFRESH_TIMEOUT,
				'authorization_deadline_days' => 31,
			),
			PolicyStore::renewal_policy()
		);
		$this->assertSame( gmdate( 'Y-m-d H:i:s', 1_700_000_000 + ( 31 * DAY_IN_SECONDS ) ), PolicyStore::new_authorization_deadline( 1_700_000_000 ) );
	}

	public function test_option_overrides_default(): void {
		update_option( PolicyStore::OPTION_SILENT_DAYS, 90 );
		$this->assertSame( 90, PolicyStore::consent_max_silent_days() );
	}

	public function test_filter_overrides_option(): void {
		update_option( PolicyStore::OPTION_SILENT_DAYS, 90 );
		add_filter( PolicyStore::OPTION_SILENT_DAYS, fn( $val ) => 30 );
		$this->assertSame( 30, PolicyStore::consent_max_silent_days() );
	}

	public function test_clamped_below_min(): void {
		update_option( PolicyStore::OPTION_SILENT_DAYS, 0 );
		$this->assertSame( PolicyStore::DEFAULT_SILENT_DAYS, PolicyStore::consent_max_silent_days(), '0 collapses to default before clamping.' );

		add_filter( PolicyStore::OPTION_SILENT_DAYS, fn( $val ) => -5 );
		$this->assertSame( PolicyStore::DEFAULT_SILENT_DAYS, PolicyStore::consent_max_silent_days(), 'negative filter result collapses to upstream value.' );
	}

	public function test_clamped_above_max(): void {
		update_option( PolicyStore::OPTION_SILENT_DAYS, 9_999 );
		$this->assertSame( PolicyStore::MAX_SILENT_DAYS, PolicyStore::consent_max_silent_days() );
	}

	public function test_clamp_helper_respects_floor_and_ceiling(): void {
		$this->assertSame( PolicyStore::MIN_SILENT_DAYS, PolicyStore::clamp( -1 ) );
		$this->assertSame( PolicyStore::MIN_SILENT_DAYS, PolicyStore::clamp( 0 ) );
		$this->assertSame( PolicyStore::MAX_SILENT_DAYS, PolicyStore::clamp( 100_000 ) );
		$this->assertSame( 100, PolicyStore::clamp( 100 ) );
	}
}
