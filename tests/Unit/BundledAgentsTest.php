<?php
/**
 * Unit Tests — the 5 bundled agent modes (Stage 6 — issue #17).
 *
 * The five proven modes (Diagnostician, Publisher, Designer, Maintainer,
 * Operator) ship as the bundled starter library in the convergent Agent format
 * (seed-content/agents/*.md). This test verifies each seed file parses through
 * Agent::import() into the frozen Agent contract shape, round-trips byte-faithful,
 * and carries provenance `bundled` and a valid approval policy + surfaces.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\AbilitiesForAI\Knowledge\Agent;

class BundledAgentsTest extends TestCase {

	private function repo_root(): string {
		return dirname( __DIR__, 2 );
	}

	private function agent_files(): array {
		return glob( $this->repo_root() . '/seed-content/agents/*.md' );
	}

	public function test_exactly_six_bundled_agents_ship() {
		// Stage 6 shipped five admin/mcp modes; Stage 7c adds `concierge`, the
		// frontend visitor-agent SHAPE.
		$files = $this->agent_files();
		$slugs = array_map( static fn( $f ) => basename( $f, '.md' ), $files );
		sort( $slugs );
		$this->assertSame(
			array( 'concierge', 'designer', 'diagnostician', 'maintainer', 'operator', 'publisher' ),
			$slugs
		);
	}

	public function test_each_bundled_agent_imports_into_contract_shape() {
		foreach ( $this->agent_files() as $file ) {
			$raw  = file_get_contents( $file );
			$data = Agent::import( $raw, array(), array( 'provenance' => 'bundled' ) );

			$slug = basename( $file, '.md' );
			$this->assertSame( 'agent', $data['doc_type'], $slug );
			$this->assertSame( $slug, $data['slug'], $slug );
			$this->assertSame( 'bundled', $data['metadata']['provenance'], $slug );
			$this->assertContains( $data['metadata']['approval_policy'], Agent::APPROVAL_POLICIES, $slug );
			$this->assertNotSame( '', $data['metadata']['role'], "$slug has role prose" );
			$this->assertIsArray( $data['metadata']['allowed_abilities'], $slug );
			$this->assertIsArray( $data['metadata']['surfaces'], $slug );
			foreach ( $data['metadata']['surfaces'] as $s ) {
				$this->assertContains( $s, Agent::SURFACES, "$slug surface" );
			}
		}
	}

	public function test_each_bundled_agent_round_trips_byte_faithful() {
		foreach ( $this->agent_files() as $file ) {
			$raw  = file_get_contents( $file );
			$data = Agent::import( $raw, array(), array( 'provenance' => 'bundled' ) );
			$doc  = (object) array( 'metadata' => $data['metadata'], 'content' => $data['content'] );
			$this->assertSame( $raw, Agent::export( $doc ), 'Round-trip ' . basename( $file ) );
		}
	}

	public function test_operator_grants_all_when_registry_present() {
		$raw   = file_get_contents( $this->repo_root() . '/seed-content/agents/operator.md' );
		$known = array( 'content/list-posts', 'media/upload', 'surecart/create-product' );
		$data  = Agent::import( $raw, $known, array( 'provenance' => 'bundled' ) );
		$expected = $known;
		sort( $expected );
		$this->assertSame( $expected, $data['metadata']['resolved_scope'], 'Operator [*] grants the full present surface.' );
	}

	public function test_publisher_denies_deletes() {
		$raw   = file_get_contents( $this->repo_root() . '/seed-content/agents/publisher.md' );
		$known = array( 'content/create-post', 'content/list-posts', 'content/delete-post', 'media/upload', 'media/delete-file' );
		$data  = Agent::import( $raw, $known, array( 'provenance' => 'bundled' ) );
		$this->assertNotContains( 'content/delete-post', $data['metadata']['resolved_scope'] );
		$this->assertNotContains( 'media/delete-file', $data['metadata']['resolved_scope'] );
		$this->assertContains( 'content/create-post', $data['metadata']['resolved_scope'] );
	}

	// ── Concierge: the frontend visitor-agent SHAPE (Stage 7c) ────────────────────

	public function test_concierge_is_a_frontend_read_only_agent() {
		$raw  = file_get_contents( $this->repo_root() . '/seed-content/agents/concierge.md' );
		$data = Agent::import( $raw, array(), array( 'provenance' => 'bundled' ) );
		$this->assertSame( array( 'frontend' ), $data['metadata']['surfaces'], 'the visitor agent runs on the frontend surface.' );
		$this->assertSame( 'read-only', $data['metadata']['approval_policy'], 'the visitor agent uses the strictest posture.' );
	}

	/**
	 * The binding assertion: a frontend agent's resolved scope contains ZERO
	 * destructive abilities BY CONSTRUCTION. The Concierge's resolved scope is
	 * checked against a known-annotation map that includes destructive slugs on the
	 * same categories — none must survive into the resolved scope.
	 */
	public function test_concierge_resolved_scope_has_zero_destructive_abilities() {
		$raw = file_get_contents( $this->repo_root() . '/seed-content/agents/concierge.md' );

		// A registry that has BOTH the reads the Concierge wants AND destructive
		// neighbours on the same categories — the positive control: if the shape
		// leaked a destructive slug, this map would catch it.
		$known       = array(
			'content/get', 'content/list', 'content/delete',
			'knowledge/get', 'knowledge/list', 'knowledge/delete',
			'site-health/get-overview',
			'media/delete-file',
		);
		$annotations = array(
			'content/get'               => array( 'readonly' => true,  'destructive' => false ),
			'content/list'              => array( 'readonly' => true,  'destructive' => false ),
			'content/delete'            => array( 'readonly' => false, 'destructive' => true ),
			'knowledge/get'             => array( 'readonly' => true,  'destructive' => false ),
			'knowledge/list'            => array( 'readonly' => true,  'destructive' => false ),
			'knowledge/delete'          => array( 'readonly' => false, 'destructive' => true ),
			'site-health/get-overview'  => array( 'readonly' => true,  'destructive' => false ),
			'media/delete-file'         => array( 'readonly' => false, 'destructive' => true ),
		);

		$data     = Agent::import( $raw, $known, array( 'provenance' => 'bundled' ) );
		$resolved = $data['metadata']['resolved_scope'];

		// Positive control: the destructive slugs ARE in the known registry, so a
		// leaky scope WOULD include them. The literal read-only allow-list does not.
		$this->assertNotContains( 'content/delete', $resolved );
		$this->assertNotContains( 'knowledge/delete', $resolved );
		$this->assertNotContains( 'media/delete-file', $resolved );

		// The by-construction guarantee, asserted through the VisitorScope guard.
		$this->assertFalse(
			\WickedEvolutions\Mycelium\Loop\VisitorScope::has_destructive( $resolved, $annotations ),
			'a frontend agent resolved scope must contain ZERO destructive abilities.'
		);
		$this->assertTrue(
			\WickedEvolutions\Mycelium\Loop\VisitorScope::is_read_only( $resolved, $annotations ),
			'the visitor scope is provably read-only.'
		);
	}

	public function test_visitor_scope_harden_strips_a_leaked_destructive_slug() {
		// Defence in depth: even a HYPOTHETICAL leaked scope is stripped to reads.
		$leaked      = array( 'content/get', 'content/delete', 'mystery/unknown' );
		$annotations = array(
			'content/get'    => array( 'readonly' => true, 'destructive' => false ),
			'content/delete' => array( 'readonly' => false, 'destructive' => true ),
			// mystery/unknown deliberately absent => unknown shape => stripped.
		);
		$hardened = \WickedEvolutions\Mycelium\Loop\VisitorScope::harden( $leaked, $annotations );
		$this->assertSame( array( 'content/get' ), $hardened, 'harden keeps only provably-read slugs.' );
	}

	public function test_visitor_budget_is_keyed_per_ip_session() {
		// The per-IP / per-session budget primitive: the 7c session key carries the
		// visitor identity so spend can be capped per IP/session.
		$budget = new \WickedEvolutions\Mycelium\Loop\CostBudgetMeter( array(
			'max_turns'   => 3,
			'max_cost'    => 5000,
			'session_key' => 'visitor:ip:198.51.100.4',
		) );
		$this->assertSame( 'visitor:ip:198.51.100.4', $budget->session_key() );
		$this->assertSame( 5000, $budget->max_cost() );
	}
}
