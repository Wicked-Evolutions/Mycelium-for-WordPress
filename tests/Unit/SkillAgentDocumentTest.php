<?php
/**
 * Unit Tests — SkillDocument + Agent document services (Stage 6).
 *
 * Covers import (parse -> Document::create-ready data), export (byte-faithful
 * reconstruction), unresolved-required_abilities flagging (stored + marked,
 * never rejected), provenance + curation metadata, and the Agent scope
 * derivation stored at import. Includes the 7 seeded skills imported through
 * SkillDocument and exported back to verify body-only fidelity end to end.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\AbilitiesForAI\Knowledge\SkillDocument;
use WickedEvolutions\AbilitiesForAI\Knowledge\Agent;

class SkillAgentDocumentTest extends TestCase {

	private function repo_root(): string {
		return dirname( __DIR__, 2 );
	}

	private function known(): array {
		return array( 'filesystem/write-file', 'themes/list', 'site-health/status', 'plugins/list', 'cron/list-events', 'cache/list-transients' );
	}

	// ── SkillDocument import ──────────────────────────────────────────────────

	public function test_skill_import_builds_document_data() {
		$raw = "---\n"
			. "name: deploy-theme\n"
			. "description: Deploy a child theme safely\n"
			. "when_to_use: Shipping theme changes\n"
			. "required_abilities: [filesystem/write-file, themes/list]\n"
			. "required_permissions: [write]\n"
			. "provenance: bundled\n"
			. "version: 1.0.0\n"
			. "---\n"
			. "# Deploy Theme\n\nProcedure.\n";

		$data = SkillDocument::import( $raw, $this->known() );

		$this->assertSame( 'skill', $data['doc_type'] );
		$this->assertSame( 'deploy-theme', $data['slug'] );
		$this->assertSame( 'Deploy a child theme safely', $data['title'] );
		$this->assertSame( 'Deploy a child theme safely', $data['excerpt'] );
		$this->assertStringContainsString( '# Deploy Theme', $data['content'] );
		$this->assertSame( 'bundled', $data['metadata']['provenance'] );
		$this->assertSame( '1.0.0', $data['metadata']['version'] );
		$this->assertTrue( $data['metadata']['resolved'] );
		$this->assertSame( array(), $data['metadata']['unresolved_abilities'] );
	}

	public function test_skill_import_flags_unresolved_abilities_but_stores() {
		$raw = "---\n"
			. "name: future-skill\n"
			. "description: Uses an ability the registry does not know yet\n"
			. "required_abilities: [filesystem/write-file, crm/send-email, surecart/create-product]\n"
			. "provenance: hub\n"
			. "version: 0.1.0\n"
			. "---\nbody\n";

		$data = SkillDocument::import( $raw, $this->known() );

		// Stored, not rejected.
		$this->assertSame( 'future-skill', $data['slug'] );
		// Marked unresolved.
		$this->assertFalse( $data['metadata']['resolved'] );
		$this->assertSame(
			array( 'crm/send-email', 'surecart/create-product' ),
			$data['metadata']['unresolved_abilities']
		);
		// The full required list is preserved verbatim.
		$this->assertSame(
			array( 'filesystem/write-file', 'crm/send-email', 'surecart/create-product' ),
			$data['metadata']['required_abilities']
		);
	}

	public function test_skill_curation_defaults() {
		$data = SkillDocument::import( "---\nname: x\ndescription: y\nversion: 1.0.0\n---\nb", $this->known() );
		$this->assertSame( 0, $data['metadata']['use_count'] );
		$this->assertNull( $data['metadata']['last_used_at'] );
		$this->assertSame( 'active', $data['metadata']['state'] );
		$this->assertFalse( $data['metadata']['pinned'] );
	}

	public function test_skill_unknown_provenance_falls_back_to_user() {
		$data = SkillDocument::import( "---\nname: x\nprovenance: bogus\nversion: 1.0.0\n---\nb", $this->known() );
		$this->assertSame( 'user', $data['metadata']['provenance'] );
	}

	// ── SkillDocument export (round-trip) ─────────────────────────────────────

	public function test_skill_import_export_round_trip() {
		$raw = "---\n"
			. "name: deploy-theme\n"
			. "description: Deploy a child theme safely\n"
			. "when_to_use: Shipping theme changes\n"
			. "required_abilities: [filesystem/write-file, themes/list]\n"
			. "required_permissions: [write]\n"
			. "provenance: bundled\n"
			. "version: 1.0.0\n"
			. "tags: [structure, deploy]\n"
			. "related_skills: [health-check]\n"
			. "---\n"
			. "# Deploy Theme\n\nProcedure.\n";

		$data = SkillDocument::import( $raw, $this->known() );
		// Simulate the stored document row.
		$doc  = (object) array( 'metadata' => $data['metadata'], 'content' => $data['content'] );

		$this->assertSame( $raw, SkillDocument::export( $doc ) );
	}

	public function test_seeded_skills_import_export_body_only_round_trip() {
		$files = glob( $this->repo_root() . '/seed-content/skills/*.md' );
		$this->assertCount( 7, $files );

		foreach ( $files as $file ) {
			$raw  = file_get_contents( $file );
			$data = SkillDocument::import( $raw, $this->known() );
			$doc  = (object) array( 'metadata' => $data['metadata'], 'content' => $data['content'] );
			// A body-only skill exports as the body verbatim — byte-faithful.
			$this->assertSame( $raw, SkillDocument::export( $doc ), 'Body-only export for ' . basename( $file ) );
		}
	}

	// ── Agent import / export ─────────────────────────────────────────────────

	public function test_agent_import_builds_document_data_and_resolves_scope() {
		$raw = "---\n"
			. "name: maintainer\n"
			. "role: System lane operator\n"
			. "allowed_abilities: [site-health/*, plugins/list, cron/list-events]\n"
			. "denied_abilities: [plugins/delete]\n"
			. "assigned_skills: [health-check, plugin-audit]\n"
			. "approval_policy: ask-on-destructive\n"
			. "surfaces: [admin, mcp]\n"
			. "provenance: bundled\n"
			. "---\n"
			. "The Maintainer keeps the system healthy.\n";

		$data = Agent::import( $raw, $this->known() );

		$this->assertSame( 'agent', $data['doc_type'] );
		$this->assertSame( 'maintainer', $data['slug'] );
		$this->assertSame( 'ask-on-destructive', $data['metadata']['approval_policy'] );
		$this->assertSame( array( 'admin', 'mcp' ), $data['metadata']['surfaces'] );
		$this->assertSame( 'bundled', $data['metadata']['provenance'] );
		// Resolved scope: site-health/status (wildcard) + plugins/list + cron/list-events.
		$this->assertSame(
			array( 'cron/list-events', 'plugins/list', 'site-health/status' ),
			$data['metadata']['resolved_scope']
		);
		// budget is a placeholder (null until set).
		$this->assertNull( $data['metadata']['budget']['max_turns'] );
		$this->assertNull( $data['metadata']['budget']['max_cost'] );
		$this->assertNull( $data['metadata']['budget']['max_tool_calls'] );
		$this->assertNull( $data['metadata']['budget']['max_wall_seconds'] );
		// wp_user_binding optional + absent here.
		$this->assertArrayNotHasKey( 'wp_user_binding', $data['metadata'] );
	}

	public function test_agent_invalid_approval_policy_falls_back() {
		$data = Agent::import( "---\nname: x\nrole: r\napproval_policy: nonsense\n---\nb", $this->known() );
		$this->assertSame( 'ask-on-write', $data['metadata']['approval_policy'] );
	}

	public function test_agent_with_budget_and_user_binding_round_trips() {
		$raw = "---\n"
			. "name: operator\n"
			. "role: Full access\n"
			. "allowed_abilities: [*]\n"
			. "denied_abilities: []\n"
			. "assigned_skills: []\n"
			. "approval_policy: auto\n"
			. "max_turns: 50\n"
			. "max_tool_calls: 12\n"
			. "max_wall_seconds: 30\n"
			. "surfaces: [admin]\n"
			. "provenance: bundled\n"
			. "wp_user_binding: 7\n"
			. "---\n"
			. "Operator role prose.\n";

		$data = Agent::import( $raw, $this->known() );
		$this->assertSame( 50, $data['metadata']['budget']['max_turns'] );
		$this->assertSame( 12, $data['metadata']['budget']['max_tool_calls'] );
		$this->assertSame( 30, $data['metadata']['budget']['max_wall_seconds'] );
		$this->assertSame( 7, $data['metadata']['wp_user_binding'] );

		$doc = (object) array( 'metadata' => $data['metadata'], 'content' => $data['content'] );
		$this->assertSame( $raw, Agent::export( $doc ) );
	}

	public function test_agent_export_round_trip_basic() {
		$raw = "---\n"
			. "name: publisher\n"
			. "role: Content lane\n"
			. "allowed_abilities: [content/*]\n"
			. "denied_abilities: [content/delete-post]\n"
			. "assigned_skills: [content-structure]\n"
			. "approval_policy: ask-on-write\n"
			. "surfaces: [admin, frontend]\n"
			. "provenance: bundled\n"
			. "---\n"
			. "Publisher prose.\n";

		$data = Agent::import( $raw, $this->known() );
		$doc  = (object) array( 'metadata' => $data['metadata'], 'content' => $data['content'] );
		$this->assertSame( $raw, Agent::export( $doc ) );
	}
}
