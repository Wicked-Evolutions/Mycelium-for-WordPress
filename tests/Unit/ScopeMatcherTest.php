<?php
/**
 * Unit Tests — ScopeMatcher: the ONE category-wildcard matcher (issue #35).
 *
 * The PERMANENT semantic gate for the fixed wildcard rule. Where the scoped
 * precise-diff gate (contracts/tests/precise_diff_c1.py) proved the 28 rename
 * NAMES, and contracts/tests/redgreen.py locks the fixture INVARIANT that makes
 * category wildcards resolvable, THIS suite pins the matcher SEMANTICS in PHP,
 * CI-enforced by the Unit testsuite forever:
 *
 *   - a `<name>/*` wildcard matches by REGISTERED category OR slug PREFIX;
 *   - it is a strict SUPERSET of prefix-only (nothing that matched stops), and
 *     never resolves MORE than (category ∪ prefix) — the privilege-widening guard;
 *   - degraded mode (no category source) is prefix-only, never a throw;
 *   - a bare `*` is NOT universal here (byte-identical to the grant/precondition
 *     stores' historical per-slug matcher);
 *   - the live category map reads both registry shapes (WP_Ability object /
 *     args array) and degrades to empty when the registry is absent.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Loop\ScopeMatcher;

class ScopeMatcherTest extends TestCase {

	protected function setUp(): void {
		global $_wp_registered_abilities;
		$_wp_registered_abilities = array();
	}

	protected function tearDown(): void {
		global $_wp_registered_abilities;
		$_wp_registered_abilities = array();
	}

	/** slug→category map: natives (category != prefix) + a prefix-aligned slug. */
	private function map(): array {
		return array(
			'mycelium/agents-list'                => 'agents',
			'mycelium/agents-update'              => 'agents',
			'mycelium/skills-list'                => 'skills',
			'mycelium/settings-get-models'        => 'settings',
			'mycelium/settings-set-default-model' => 'settings',
			'settings/update'                     => 'settings',
			'settings/delete'                     => 'settings',
			'content/list-posts'                  => 'content',
		);
	}

	// ── literal + empty ──────────────────────────────────────────────────────────

	public function test_literal_matches_exact_slug_only() {
		$this->assertTrue( ScopeMatcher::matches( 'content/list-posts', 'content/list-posts' ) );
		$this->assertFalse( ScopeMatcher::matches( 'content/list-posts', 'content/create-post' ) );
	}

	public function test_pre_release_native_literal_matches_canonical_slug() {
		$this->assertTrue( ScopeMatcher::matches( 'mycelium/skills/list', 'mycelium/skills-list' ) );
		$this->assertTrue( ScopeMatcher::matches( 'mycelium/skills-list', 'mycelium/skills/list' ) );
		$this->assertFalse( ScopeMatcher::matches( 'mycelium/skills/get', 'mycelium/skills-list' ) );
	}

	public function test_empty_pattern_never_matches() {
		$this->assertFalse( ScopeMatcher::matches( '', 'content/list-posts' ) );
		$this->assertFalse( ScopeMatcher::matches( '', '' ) );
	}

	// ── category wildcard: prefix clause (degraded, no category source) ──────────

	public function test_wildcard_matches_by_prefix_in_degraded_mode() {
		// Null category source => prefix-only. Byte-identical to the pre-#35 matcher.
		$this->assertTrue( ScopeMatcher::matches( 'content/*', 'content/list-posts' ) );
		$this->assertFalse( ScopeMatcher::matches( 'content/*', 'media/upload' ) );
		// The native is NOT reachable by prefix — this is exactly the pre-fix bug,
		// pinned here as the documented degraded behaviour.
		$this->assertFalse( ScopeMatcher::matches( 'agents/*', 'mycelium/agents-list' ) );
	}

	// ── category wildcard: category clause (map + callable) ─────────────────────

	public function test_wildcard_matches_native_by_registered_category_map() {
		$this->assertTrue( ScopeMatcher::matches( 'agents/*', 'mycelium/agents-list', $this->map() ) );
		$this->assertTrue( ScopeMatcher::matches( 'agents/*', 'mycelium/agents-update', $this->map() ) );
	}

	public function test_wildcard_matches_native_by_registered_category_callable() {
		$resolver = function ( $slug ) {
			return $this->map()[ $slug ] ?? '';
		};
		$this->assertTrue( ScopeMatcher::matches( 'agents/*', 'mycelium/agents-list', $resolver ) );
	}

	public function test_legacy_native_wildcard_never_widens_to_same_category_non_natives() {
		foreach ( array( 'mycelium/settings/*', 'mycelium/settings-*' ) as $pattern ) {
			$this->assertTrue( ScopeMatcher::matches( $pattern, 'mycelium/settings-get-models', $this->map() ) );
			$this->assertTrue( ScopeMatcher::matches( $pattern, 'mycelium/settings-set-default-model', $this->map() ) );
			$this->assertFalse( ScopeMatcher::matches( $pattern, 'settings/update', $this->map() ) );
			$this->assertFalse( ScopeMatcher::matches( $pattern, 'settings/delete', $this->map() ) );
		}

		// The explicit category wildcard keeps its broader category semantics.
		$this->assertTrue( ScopeMatcher::matches( 'settings/*', 'mycelium/settings-get-models', $this->map() ) );
		$this->assertTrue( ScopeMatcher::matches( 'settings/*', 'settings/update', $this->map() ) );
	}

	// ── superset-only / privilege-widening guard ────────────────────────────────

	public function test_wildcard_never_widens_beyond_category_or_prefix() {
		// agents/* must NOT reach a skills-category native (neither category nor prefix).
		$this->assertFalse( ScopeMatcher::matches( 'agents/*', 'mycelium/skills-list', $this->map() ) );
		// A slug with an unknown category and a non-matching prefix never matches.
		$this->assertFalse( ScopeMatcher::matches( 'agents/*', 'content/list-posts', $this->map() ) );
	}

	public function test_category_clause_is_purely_additive_over_prefix() {
		// For a prefix-aligned wildcard the category clause adds nothing new: the
		// prefix path already matches, so map vs no-map is identical.
		$this->assertSame(
			ScopeMatcher::matches( 'content/*', 'content/list-posts' ),
			ScopeMatcher::matches( 'content/*', 'content/list-posts', $this->map() )
		);
		$this->assertTrue( ScopeMatcher::matches( 'content/*', 'content/list-posts', $this->map() ) );
	}

	public function test_empty_category_never_matches_an_empty_name_wildcard() {
		// A slug whose resolved category is '' must not match a `/*` (empty-name)
		// wildcard via the category clause — the guard against '' === '' widening.
		$this->assertFalse( ScopeMatcher::matches( '/*', 'no-slash-slug', array( 'no-slash-slug' => '' ) ) );
	}

	// ── bare `*` is NOT universal (grant/precondition byte-compat) ──────────────

	public function test_bare_star_is_not_universal() {
		// The historical per-slug matcher in GrantStore/PreconditionStore treated
		// `*` as a literal (`'*' === $slug`), never as "match everything". Preserve
		// that exactly — bare `*` is expanded by Agent's own set logic, not here.
		$this->assertFalse( ScopeMatcher::matches( '*', 'content/list-posts', $this->map() ) );
		$this->assertTrue( ScopeMatcher::matches( '*', '*' ) );
	}

	// ── live category map: both registry shapes + degraded ──────────────────────

	public function test_build_live_category_map_reads_args_array_shape() {
		global $_wp_registered_abilities;
		$_wp_registered_abilities['mycelium/agents-list'] = array( 'category' => 'agents' );
		$map = ScopeMatcher::build_live_category_map();
		$this->assertSame( 'agents', $map['mycelium/agents-list'] ?? null );
	}

	public function test_build_live_category_map_reads_object_shape() {
		global $_wp_registered_abilities;
		// A WP_Ability-like object exposing get_category() (the live WordPress shape).
		$_wp_registered_abilities['mycelium/skills-list'] = new Myc_Test_Ability(
			array( 'category' => 'skills' ),
			'mycelium/skills-list'
		);
		$map = ScopeMatcher::build_live_category_map();
		$this->assertSame( 'skills', $map['mycelium/skills-list'] ?? null );
	}

	public function test_live_resolver_resolves_registered_category() {
		global $_wp_registered_abilities;
		$_wp_registered_abilities['mycelium/agents-update'] = array( 'category' => 'agents' );
		$resolver = ScopeMatcher::live_category_resolver();
		$this->assertTrue( ScopeMatcher::matches( 'agents/*', 'mycelium/agents-update', $resolver ) );
	}

	public function test_live_resolver_degrades_to_empty_when_registry_absent() {
		global $_wp_registered_abilities;
		$_wp_registered_abilities = array(); // registry booted but empty.
		$resolver = ScopeMatcher::live_category_resolver();
		// Unknown slug => '' => category clause skipped => prefix-only.
		$this->assertSame( '', $resolver( 'mycelium/agents-list' ) );
		$this->assertFalse( ScopeMatcher::matches( 'agents/*', 'mycelium/agents-list', $resolver ) );
	}
}
