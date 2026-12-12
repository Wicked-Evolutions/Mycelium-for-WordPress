<?php
/**
 * Unit Tests — Skills + Agents emitted-schema gate (Stage 6).
 *
 * These are OUR FIRST authored ability schemas (issue #17) — frozen public
 * contracts the day they ship. The schema gate runs over the emission with ZERO
 * tolerance: every input/output schema the two new ability files emit through the
 * kernel Core\Registrar must pass the SAME strict JSON Schema draft-2020-12
 * meta-validator the contracts harness uses (contracts/bin/check_schemas.py),
 * with NO allowlist entries. Like SchemaValidationTest, this dumps the emitted
 * registrations and invokes the real Python validator (single source of truth for
 * the schema rules; skips gracefully if python3 is unavailable).
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

class SkillsAgentsSchemaTest extends TestCase {

	private function repo_root(): string {
		return dirname( __DIR__, 2 );
	}

	private function have_python(): bool {
		$out = array();
		$rc  = 0;
		exec( 'command -v python3 2>/dev/null', $out, $rc );
		return 0 === $rc && ! empty( $out );
	}

	public function test_thirty_eight_native_abilities_emit() {
		$json = shell_exec( 'php ' . escapeshellarg( $this->repo_root() . '/tests/tools/dump-skills-agents.php' ) );
		$data = json_decode( (string) $json, true );

		$this->assertIsArray( $data );
		// Stage 7c adds jobs/* (6) + chat/* (4); Stage B1 adds settings/* (2);
		// the Stage B2 stitch adds 3 more settings/* (get-models,
		// set-default-model, set-agent-model):
		// Stage C7 adds abilities/* (2):
		// Issue #62 adds 3 authenticated member-messaging settings abilities.
		// 8 skills + 6 agents + 2 abilities + 4 approvals + 6 jobs + 4 chat + 8 settings = 38.
		$this->assertCount( 38, $data['abilities'] ?? array() );

		$slugs = array_map( static fn( $a ) => $a['slug'], $data['abilities'] );
		foreach ( $slugs as $slug ) {
			$this->assertMatchesRegularExpression(
				'/^[a-z0-9-]+\/[a-z0-9-]+$/',
				$slug,
				'WordPress ability names must contain exactly one namespace separator.'
			);
		}
		sort( $slugs );
		$this->assertSame(
			array(
				'mycelium/abilities-call', 'mycelium/abilities-search',
				'mycelium/agents-archive', 'mycelium/agents-create', 'mycelium/agents-get', 'mycelium/agents-list',
				'mycelium/agents-resolve-scope', 'mycelium/agents-update',
				'mycelium/approvals-grant', 'mycelium/approvals-list', 'mycelium/approvals-respond', 'mycelium/approvals-revoke',
				'mycelium/chat-close-session', 'mycelium/chat-get-transcript', 'mycelium/chat-send-turn', 'mycelium/chat-start-session',
				'mycelium/jobs-create', 'mycelium/jobs-delete', 'mycelium/jobs-get', 'mycelium/jobs-list', 'mycelium/jobs-run-now', 'mycelium/jobs-update',
				'mycelium/settings-get-member-messaging', 'mycelium/settings-get-models', 'mycelium/settings-get-provider-config',
				'mycelium/settings-retry-member-message',
				'mycelium/settings-set-agent-model', 'mycelium/settings-set-default-model',
				'mycelium/settings-set-member-messaging', 'mycelium/settings-set-provider-key',
				'mycelium/skills-archive', 'mycelium/skills-create', 'mycelium/skills-export', 'mycelium/skills-get',
				'mycelium/skills-import', 'mycelium/skills-list', 'mycelium/skills-resolve', 'mycelium/skills-update',
			),
			$slugs
		);
	}

	public function test_every_array_property_declares_items() {
		// The array-without-items silent-failure class — assert it directly on the
		// emitted shapes (independent of the Python gate).
		$json = shell_exec( 'php ' . escapeshellarg( $this->repo_root() . '/tests/tools/dump-skills-agents.php' ) );
		$data = json_decode( (string) $json, true );

		foreach ( $data['abilities'] as $a ) {
			foreach ( array( 'input_schema', 'output_schema' ) as $which ) {
				if ( empty( $a[ $which ]['properties'] ) ) {
					continue;
				}
				foreach ( $a[ $which ]['properties'] as $prop => $spec ) {
					if ( ( $spec['type'] ?? null ) === 'array' ) {
						$this->assertArrayHasKey(
							'items',
							$spec,
							"{$a['slug']}.{$which}.{$prop} is array and must declare items."
						);
					}
				}
			}
		}
	}

	public function test_every_knowledge_backed_mutation_requires_a_caller_held_version() {
		$json = shell_exec( 'php ' . escapeshellarg( $this->repo_root() . '/tests/tools/dump-skills-agents.php' ) );
		$data = json_decode( (string) $json, true );
		$by_slug = array_column( $data['abilities'] ?? array(), null, 'slug' );

		foreach ( array(
			'mycelium/agents-update',
			'mycelium/agents-archive',
			'mycelium/skills-update',
			'mycelium/skills-archive',
			'mycelium/jobs-update',
			'mycelium/jobs-delete',
		) as $slug ) {
			$schema = $by_slug[ $slug ]['input_schema'] ?? array();
			$this->assertContains( 'expected_version', $schema['required'] ?? array(), "{$slug} must require a caller-held version." );
			$this->assertSame( 1, $schema['properties']['expected_version']['minimum'] ?? null, "{$slug} must reject non-positive versions." );
		}
	}

	public function test_emitted_schemas_pass_strict_validator_zero_allowlist() {
		if ( ! $this->have_python() ) {
			$this->markTestSkipped( 'python3 not available; CI runs the strict validator.' );
		}

		$root      = $this->repo_root();
		$candidate = tempnam( sys_get_temp_dir(), 'mycelium-sa-' );
		$this->assertIsString( $candidate );

		try {
			$dump = shell_exec( 'php ' . escapeshellarg( $root . '/tests/tools/dump-skills-agents.php' ) );
			file_put_contents( $candidate, (string) $dump );

			$cmd = sprintf(
				'python3 %s %s --fixture %s 2>&1',
				escapeshellarg( $root . '/contracts/bin/check_schemas.py' ),
				escapeshellarg( $candidate ),
				escapeshellarg( $root . '/contracts/fixtures/mycelium-abilities.json' )
			);
			$output = array();
			$rc     = 0;
			exec( $cmd, $output, $rc );

			$joined = implode( "\n", $output );
			$this->assertSame( 0, $rc, "check_schemas.py FAILED:\n$joined" );
			$this->assertStringContainsString( 'RESULT: PASS', $joined );
			// ZERO allowlist entries — new code gets none.
			$this->assertStringContainsString( 'allowlist: 0 entries', $joined );
			// 53 schemas across 35 abilities: 28 native input_schemas (8 skills + 6
			// agents + 4 approvals + 6 jobs + 4 chat) + 11 read output_schemas (Slot
			// 15 enrichment) + 4 B1 settings schemas (2 abilities x input AND output,
			// born enriched) = 43 (arithmetic pre-verified by the external reviewer's
			// scratch-merge of the full train), PLUS the Stage B2 stitch's 3 more
			// settings/* abilities (get-models, set-default-model, set-agent-model),
			// each ALSO born enriched with full input AND output schemas: +3 inputs
			// +3 outputs = +6. 43 + 6 = 49. Stage C7 adds abilities/search and
			// abilities/call, both born enriched with input AND output schemas: +4.
			// 49 + 4 = 53. Issue #62 adds three settings abilities, each born with
			// input and output schemas: +6 = 59 schemas across 38 abilities.
			$this->assertStringContainsString( 'schemas found: 59', $joined );
		} finally {
			if ( file_exists( $candidate ) ) {
				$this->assertTrue( unlink( $candidate ), 'Unable to clean up temporary schema candidate.' );
			}
		}
	}

	public function test_scoped_diff_zero_drift_against_native_fixture() {
		if ( ! $this->have_python() ) {
			$this->markTestSkipped( 'python3 not available; CI runs the scoped diff.' );
		}

		$root      = $this->repo_root();
		$candidate = tempnam( sys_get_temp_dir(), 'mycelium-sa-diff-' );
		$this->assertIsString( $candidate );

		try {
			$dump = shell_exec( 'php ' . escapeshellarg( $root . '/tests/tools/dump-skills-agents.php' ) );
			file_put_contents( $candidate, (string) $dump );

			$cmd = sprintf(
				'python3 %s %s --fixture %s 2>&1',
				escapeshellarg( $root . '/contracts/bin/check_abilities.py' ),
				escapeshellarg( $candidate ),
				escapeshellarg( $root . '/contracts/fixtures/mycelium-abilities.json' )
			);
			$output = array();
			$rc     = 0;
			exec( $cmd, $output, $rc );

			$joined = implode( "\n", $output );
			$this->assertSame( 0, $rc, "check_abilities.py FAILED:\n$joined" );
			$this->assertStringContainsString( 'missing=0 changed=0 added=0', $joined );
		} finally {
			if ( file_exists( $candidate ) ) {
				$this->assertTrue( unlink( $candidate ), 'Unable to clean up temporary ability candidate.' );
			}
		}
	}
}
