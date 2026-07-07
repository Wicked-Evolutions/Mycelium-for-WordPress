<?php
/**
 * Unit Tests — Settings\FallbackPolicy + ModelSettings fallback storage (Stage B2 / #28).
 *
 * Proves the #28 fallback value object and its guardrail-enforcing candidate
 * resolution:
 *   - opt-in, default OFF; array round-trip; per-agent override merge (the contract
 *     shape — no agent is touched).
 *   - Tool floor: a tools-bearing run drops fallback candidates the catalog does not
 *     confirm tool_capable (UNKNOWN counts as not-tool-capable — the floor never
 *     relaxes on faith).
 *   - No silent free->paid: a free selection drops paid candidates unless the
 *     explicit allow flag is set.
 *   - The resolved model is always first; dedup; disabled => [].
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Settings\FallbackPolicy;
use WickedEvolutions\Mycelium\Settings\ModelSettings;
use WickedEvolutions\Mycelium\Providers\ModelCatalog;
use WickedEvolutions\Mycelium\Providers\ModelCatalogResult;

class FallbackPolicyTest extends TestCase {

	protected function setUp(): void {
		global $_wp_options_store;
		$_wp_options_store = array();
	}

	/**
	 * A catalog result for the guardrail tests. `primary:free` is the free
	 * tool-capable selection; `sibling:free` is a free tool-capable fallback;
	 * `paid-tools` is a PAID tool-capable model; `text-only:free` is free but NOT
	 * tool-capable; `unknown` is deliberately absent.
	 */
	private function catalog() {
		return ModelCatalogResult::ok(
			ModelCatalog::normalize_rows(
				array(
					array( 'provider_id' => 'openrouter', 'id' => 'primary:free', 'supported_options' => array( 'functionDeclarations' ) ),
					array( 'provider_id' => 'openrouter', 'id' => 'sibling:free', 'supported_options' => array( 'functionDeclarations' ) ),
					array( 'provider_id' => 'openrouter', 'id' => 'paid-tools', 'supported_options' => array( 'functionDeclarations' ), 'is_free' => false ),
					array( 'provider_id' => 'openrouter', 'id' => 'text-only:free', 'supported_options' => array( 'text' ) ),
				)
			)
		);
	}

	// ── Value object ────────────────────────────────────────────────────────────────

	public function test_disabled_is_the_default() {
		$p = FallbackPolicy::disabled();
		$this->assertFalse( $p->enabled );
		$this->assertSame( array(), $p->candidates );
		$this->assertFalse( $p->allow_free_to_paid );
	}

	public function test_from_array_round_trip_and_dialects() {
		$p = FallbackPolicy::from_array(
			array( 'enabled' => true, 'candidates' => array( 'a', 'b', 'a', '' ), 'allow_free_to_paid' => true )
		);
		$this->assertTrue( $p->enabled );
		$this->assertSame( array( 'a', 'b' ), $p->candidates, 'dedup + drop empties, order preserved.' );
		$this->assertTrue( $p->allow_free_to_paid );

		// The `models` dialect (OpenRouter-native key) is accepted too.
		$q = FallbackPolicy::from_array( array( 'enabled' => true, 'models' => array( 'x', 'y' ) ) );
		$this->assertSame( array( 'x', 'y' ), $q->candidates );

		// to_array is the canonical shape.
		$this->assertSame(
			array( 'enabled' => true, 'candidates' => array( 'a', 'b' ), 'allow_free_to_paid' => true ),
			$p->to_array()
		);
	}

	public function test_from_array_tolerates_garbage() {
		$this->assertFalse( FallbackPolicy::from_array( null )->enabled );
		$this->assertFalse( FallbackPolicy::from_array( 'nope' )->enabled );
	}

	// ── ModelSettings site storage ──────────────────────────────────────────────────

	public function test_site_policy_is_disabled_until_set() {
		$this->assertFalse( ModelSettings::has_fallback_policy() );
		$this->assertFalse( ModelSettings::get_fallback_policy()->enabled );
	}

	public function test_set_and_get_site_policy_round_trips() {
		$ok = ModelSettings::set_fallback_policy(
			new FallbackPolicy( true, array( 'sibling:free', 'paid-tools' ), false )
		);
		$this->assertTrue( $ok );
		$this->assertTrue( ModelSettings::has_fallback_policy() );

		$loaded = ModelSettings::get_fallback_policy();
		$this->assertSame( array( 'sibling:free', 'paid-tools' ), $loaded->candidates );
		$this->assertFalse( $loaded->allow_free_to_paid );

		// It is stored under the documented option key.
		$this->assertSame( 'mycelium_fallback_policy', ModelSettings::OPTION_FALLBACK_POLICY );
	}

	// ── Idempotent writes report success truthfully (train item 4 — the #36
	//    read-back pattern applied to ModelSettings::set_fallback_policy()). Real
	//    WordPress returns FALSE from update_option() when the submitted value is
	//    byte-identical to what is already stored; that is a no-op, not a failure. ──

	public function test_idempotent_reset_of_the_same_fallback_policy_reports_success() {
		$policy = new FallbackPolicy( true, array( 'sibling:free' ), false );
		$this->assertTrue( ModelSettings::set_fallback_policy( $policy ) );

		// Re-setting the SAME policy: update_option() returns false (real WP: the
		// submitted value already equals what's stored — a no-op) — the store
		// already matches intent, so this must be reported as success.
		$this->assertTrue( ModelSettings::set_fallback_policy( $policy ) );
		$this->assertSame( $policy->to_array(), get_option( ModelSettings::OPTION_FALLBACK_POLICY ) );
	}

	public function test_clearing_an_already_disabled_fallback_policy_reports_success() {
		// Fresh site: no policy ever configured. Writing the disabled() policy is
		// itself a no-op relative to the documented default, and once written,
		// re-writing it again must still succeed — the store already matches the
		// "disabled" intent either way.
		$this->assertFalse( ModelSettings::has_fallback_policy() );
		$this->assertTrue( ModelSettings::set_fallback_policy( FallbackPolicy::disabled() ) );
		$this->assertFalse( ModelSettings::has_fallback_policy() );
		// Re-clear: still a no-op success.
		$this->assertTrue( ModelSettings::set_fallback_policy( FallbackPolicy::disabled() ) );
		$this->assertFalse( ModelSettings::has_fallback_policy() );
	}

	public function test_fallback_policy_store_matches_intent_after_idempotent_writes() {
		$enabled = new FallbackPolicy( true, array( 'a', 'b' ), true );
		ModelSettings::set_fallback_policy( $enabled );
		$ok = ModelSettings::set_fallback_policy( $enabled ); // no-op re-set
		$this->assertTrue( $ok );
		$this->assertSame( $enabled->to_array(), get_option( ModelSettings::OPTION_FALLBACK_POLICY ) );

		$disabled = FallbackPolicy::disabled();
		ModelSettings::set_fallback_policy( $disabled );
		$ok = ModelSettings::set_fallback_policy( $disabled ); // no-op re-set
		$this->assertTrue( $ok );
		$this->assertSame( $disabled->to_array(), get_option( ModelSettings::OPTION_FALLBACK_POLICY ) );
	}

	// ── Guardrail: disabled + resolution order ───────────────────────────────────────

	public function test_disabled_policy_yields_no_candidates() {
		$p = new FallbackPolicy( false, array( 'sibling:free' ) );
		$this->assertSame( array(), $p->candidate_models( 'primary:free', true, $this->catalog() ) );
	}

	public function test_empty_resolved_model_yields_no_candidates() {
		$p = new FallbackPolicy( true, array( 'sibling:free' ) );
		$this->assertSame( array(), $p->candidate_models( '', true, $this->catalog() ) );
	}

	public function test_resolved_model_is_always_first_and_deduped() {
		$p = new FallbackPolicy( true, array( 'primary:free', 'sibling:free' ) );
		$out = $p->candidate_models( 'primary:free', true, $this->catalog() );
		$this->assertSame( 'primary:free', $out[0], 'resolved model leads.' );
		$this->assertSame( array( 'primary:free', 'sibling:free' ), $out, 'the duplicate resolved candidate is dropped.' );
	}

	// ── Guardrail 1: tool floor ──────────────────────────────────────────────────────

	public function test_tool_floor_drops_non_tool_capable_candidates_when_abilities_attached() {
		$p   = new FallbackPolicy( true, array( 'text-only:free', 'sibling:free' ) );
		$out = $p->candidate_models( 'primary:free', true, $this->catalog() );
		$this->assertSame(
			array( 'primary:free', 'sibling:free' ),
			$out,
			'text-only:free is dropped on a tools-bearing run; the tool-capable sibling stays.'
		);
	}

	public function test_tool_floor_treats_unknown_candidates_as_not_tool_capable() {
		$p   = new FallbackPolicy( true, array( 'unknown-model:free', 'sibling:free' ) );
		$out = $p->candidate_models( 'primary:free', true, $this->catalog() );
		$this->assertSame(
			array( 'primary:free', 'sibling:free' ),
			$out,
			'a model absent from the catalog is dropped when abilities are attached — the floor never relaxes on faith.'
		);
	}

	public function test_tool_floor_does_not_apply_without_abilities() {
		$p   = new FallbackPolicy( true, array( 'text-only:free' ) );
		$out = $p->candidate_models( 'primary:free', false, $this->catalog() );
		$this->assertSame(
			array( 'primary:free', 'text-only:free' ),
			$out,
			'with no abilities attached, a text-only fallback is allowed.'
		);
	}

	// ── Guardrail 2: no silent free -> paid ──────────────────────────────────────────

	public function test_free_selection_drops_paid_candidate_without_the_flag() {
		$p   = new FallbackPolicy( true, array( 'paid-tools', 'sibling:free' ), false );
		$out = $p->candidate_models( 'primary:free', true, $this->catalog() );
		$this->assertSame(
			array( 'primary:free', 'sibling:free' ),
			$out,
			'a free selection does not silently fall back to a paid model.'
		);
	}

	public function test_free_selection_keeps_paid_candidate_with_the_flag() {
		$p   = new FallbackPolicy( true, array( 'paid-tools', 'sibling:free' ), true );
		$out = $p->candidate_models( 'primary:free', true, $this->catalog() );
		$this->assertSame(
			array( 'primary:free', 'paid-tools', 'sibling:free' ),
			$out,
			'the explicit allow_free_to_paid flag admits the paid fallback.'
		);
	}

	public function test_paid_selection_may_fall_back_to_paid_without_the_flag() {
		// The free->paid guard only fires when the SELECTION is free.
		$p   = new FallbackPolicy( true, array( 'sibling:free' ), false );
		$out = $p->candidate_models( 'paid-tools', true, $this->catalog() );
		$this->assertSame( array( 'paid-tools', 'sibling:free' ), $out );
	}

	// ── Conservative behavior with no catalog ────────────────────────────────────────

	public function test_no_catalog_drops_tool_bearing_candidates_but_keeps_them_without_tools() {
		$p = new FallbackPolicy( true, array( 'sibling:free' ) );
		// With abilities attached and no catalog to confirm capability, the floor holds.
		$this->assertSame( array( 'primary:free' ), $p->candidate_models( 'primary:free', true, null ) );
		// Without abilities, the free candidate (by :free suffix) is admitted.
		$this->assertSame(
			array( 'primary:free', 'sibling:free' ),
			$p->candidate_models( 'primary:free', false, null )
		);
	}

	// ── Per-agent override (documented contract shape) ───────────────────────────────

	public function test_merge_agent_override_wins_where_present() {
		$site = new FallbackPolicy( true, array( 'sibling:free' ), false );

		$merged = FallbackPolicy::merge_agent_override(
			$site,
			array( 'candidates' => array( 'paid-tools' ), 'allow_free_to_paid' => true )
		);
		$this->assertSame( array( 'paid-tools' ), $merged->candidates );
		$this->assertTrue( $merged->allow_free_to_paid );
		$this->assertTrue( $merged->enabled, 'enabled inherited from the site policy when the override omits it.' );
	}

	public function test_merge_agent_override_null_keeps_site_policy() {
		$site   = new FallbackPolicy( true, array( 'sibling:free' ), false );
		$merged = FallbackPolicy::merge_agent_override( $site, null );
		$this->assertSame( $site, $merged );
	}
}
