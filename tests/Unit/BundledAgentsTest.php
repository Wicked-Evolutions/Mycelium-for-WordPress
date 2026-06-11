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

	public function test_exactly_five_bundled_agents_ship() {
		$files = $this->agent_files();
		$slugs = array_map( static fn( $f ) => basename( $f, '.md' ), $files );
		sort( $slugs );
		$this->assertSame(
			array( 'designer', 'diagnostician', 'maintainer', 'operator', 'publisher' ),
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
}
