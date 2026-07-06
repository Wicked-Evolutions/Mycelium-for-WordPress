<?php
/**
 * Unit Tests — Agent::resolve_scope() pure-function matrix (Stage 6).
 *
 * resolve_scope is the Stage 6 Agent acceptance (issue #17): given allowed +
 * denied patterns and the live registry's known slugs, return the concrete
 * allowed set = (allowed minus denied), with `category/*` wildcards expanded,
 * deny winning, and unknown literal allowed slugs flagged. Pure function — no
 * WordPress, no globals. Matrix-tested hard: literals, wildcards, bare `*`,
 * deny-wins, unknown-flagging, empty inputs, no-runtime-enforcement.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\AbilitiesForAI\Knowledge\Agent;

class AgentResolveScopeTest extends TestCase {

	/** A representative known-registry slug set spanning several categories. */
	private function known(): array {
		return array(
			'content/list-posts',
			'content/create-post',
			'content/delete-post',
			'media/upload',
			'media/delete-file',
			'site-health/status',
			'cron/list-events',
			'mycelium/skills/list',
			'mycelium/agents/list',
		);
	}

	// ── Literal allow ─────────────────────────────────────────────────────────

	public function test_literal_allow_grants_exactly_that_slug() {
		$r = Agent::resolve_scope( array( 'content/list-posts' ), array(), $this->known() );
		$this->assertSame( array( 'content/list-posts' ), $r['resolved'] );
		$this->assertSame( array(), $r['unknown'] );
		$this->assertSame( array(), $r['denied'] );
	}

	public function test_unknown_literal_allow_is_flagged_not_granted() {
		$r = Agent::resolve_scope( array( 'content/no-such-ability' ), array(), $this->known() );
		$this->assertSame( array(), $r['resolved'], 'Unknown literal is not granted.' );
		$this->assertSame( array( 'content/no-such-ability' ), $r['unknown'] );
	}

	// ── Category wildcard ─────────────────────────────────────────────────────

	public function test_category_wildcard_expands_against_registry() {
		$r = Agent::resolve_scope( array( 'content/*' ), array(), $this->known() );
		$this->assertSame(
			array( 'content/create-post', 'content/delete-post', 'content/list-posts' ),
			$r['resolved']
		);
		$this->assertSame( array(), $r['unknown'], 'Wildcards never flag unknown.' );
	}

	public function test_wildcard_matching_nothing_is_not_unknown() {
		$r = Agent::resolve_scope( array( 'surecart/*' ), array(), $this->known() );
		$this->assertSame( array(), $r['resolved'] );
		$this->assertSame( array(), $r['unknown'], 'An absent category is skipped, not unknown.' );
	}

	public function test_bare_star_grants_all_known() {
		$r = Agent::resolve_scope( array( '*' ), array(), $this->known() );
		$expected = $this->known();
		sort( $expected );
		$this->assertSame( $expected, $r['resolved'] );
	}

	// ── Deny wins ─────────────────────────────────────────────────────────────

	public function test_deny_literal_removes_from_wildcard_grant() {
		$r = Agent::resolve_scope( array( 'content/*' ), array( 'content/delete-post' ), $this->known() );
		$this->assertSame(
			array( 'content/create-post', 'content/list-posts' ),
			$r['resolved']
		);
		$this->assertSame( array( 'content/delete-post' ), $r['denied'] );
	}

	public function test_deny_wildcard_beats_allow_wildcard() {
		// Allow everything, deny the entire content category.
		$r = Agent::resolve_scope( array( '*' ), array( 'content/*' ), $this->known() );
		$this->assertNotContains( 'content/list-posts', $r['resolved'] );
		$this->assertNotContains( 'content/create-post', $r['resolved'] );
		$this->assertContains( 'media/upload', $r['resolved'] );
		$this->assertContains( 'content/list-posts', $r['denied'] );
	}

	public function test_deny_wins_on_exact_overlap() {
		// Same slug in allow AND deny — deny wins.
		$r = Agent::resolve_scope(
			array( 'content/list-posts' ),
			array( 'content/list-posts' ),
			$this->known()
		);
		$this->assertSame( array(), $r['resolved'] );
		$this->assertSame( array( 'content/list-posts' ), $r['denied'] );
	}

	public function test_unknown_deny_is_not_flagged_unknown() {
		// An unknown literal in deny matches nothing and is NOT reported unknown
		// (deny is a constraint, not a grant).
		$r = Agent::resolve_scope(
			array( 'content/*' ),
			array( 'content/ghost' ),
			$this->known()
		);
		$this->assertSame( array(), $r['unknown'] );
		$this->assertContains( 'content/list-posts', $r['resolved'] );
	}

	// ── Mixed + edge cases ────────────────────────────────────────────────────

	public function test_mixed_literals_and_wildcards() {
		$r = Agent::resolve_scope(
			array( 'content/*', 'media/upload', 'cron/no-such' ),
			array( 'content/delete-post' ),
			$this->known()
		);
		$this->assertSame(
			array( 'content/create-post', 'content/list-posts', 'media/upload' ),
			$r['resolved']
		);
		$this->assertSame( array( 'cron/no-such' ), $r['unknown'] );
		$this->assertSame( array( 'content/delete-post' ), $r['denied'] );
	}

	public function test_empty_allow_grants_nothing() {
		$r = Agent::resolve_scope( array(), array( 'content/*' ), $this->known() );
		$this->assertSame( array(), $r['resolved'] );
		$this->assertSame( array(), $r['unknown'] );
		$this->assertSame( array(), $r['denied'], 'No grant means deny took effect on nothing.' );
	}

	public function test_empty_inputs_yield_empty_resolved() {
		$r = Agent::resolve_scope( array(), array(), $this->known() );
		$this->assertSame( array(), $r['resolved'] );
		$this->assertSame( array(), $r['unknown'] );
		$this->assertSame( array(), $r['denied'] );
	}

	public function test_empty_registry_flags_all_literals_unknown() {
		$r = Agent::resolve_scope( array( 'content/list-posts', 'media/*' ), array(), array() );
		$this->assertSame( array(), $r['resolved'] );
		$this->assertSame( array( 'content/list-posts' ), $r['unknown'] );
	}

	public function test_blank_patterns_skipped() {
		$r = Agent::resolve_scope( array( '', 'content/list-posts' ), array( '' ), $this->known() );
		$this->assertSame( array( 'content/list-posts' ), $r['resolved'] );
		$this->assertSame( array(), $r['unknown'] );
	}

	public function test_duplicate_allow_collapses() {
		$r = Agent::resolve_scope(
			array( 'content/list-posts', 'content/list-posts', 'content/*' ),
			array(),
			$this->known()
		);
		$this->assertSame(
			array( 'content/create-post', 'content/delete-post', 'content/list-posts' ),
			$r['resolved']
		);
	}

	public function test_resolved_set_is_sorted_and_unique() {
		$r = Agent::resolve_scope( array( 'media/*', 'content/*' ), array(), $this->known() );
		$sorted = $r['resolved'];
		$copy   = $sorted;
		sort( $copy );
		$this->assertSame( $copy, $sorted, 'resolved is sorted.' );
		$this->assertSame( count( array_unique( $sorted ) ), count( $sorted ), 'resolved is unique.' );
	}
}
