<?php
/**
 * Unit Tests — emitted-registration schema validation.
 *
 * The harness eats its own dog food: every input/output schema the merged
 * Core\Registrar emits must pass the SAME strict JSON Schema draft-2020-12
 * meta-validator the contracts harness uses (contracts/bin/check_schemas.py).
 * Rather than duplicate the validator's rules into PHP (drift risk), this test
 * dumps the registrations to a candidate snapshot and invokes the real Python
 * validator — the cleaner choice, and it keeps a single source of truth for the
 * schema rules.
 *
 * Skips gracefully if python3 is unavailable on the runner.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

class SchemaValidationTest extends TestCase {

	private function repo_root(): string {
		return dirname( __DIR__, 2 );
	}

	private function have_python(): bool {
		$out = array();
		$rc  = 0;
		exec( 'command -v python3 2>/dev/null', $out, $rc );
		return 0 === $rc && ! empty( $out );
	}

	public function test_dump_tool_emits_valid_no_arg_class_a_shape() {
		// The dump tool's first ability is the no-arg Class A case. Verify the
		// emitted shape directly: { "type": "object" }, NO properties key.
		$json = shell_exec(
			'php ' . escapeshellarg( $this->repo_root() . '/tests/tools/dump-registrations.php' )
		);
		$data = json_decode( (string) $json, true );

		$this->assertIsArray( $data, 'Dump tool must emit JSON.' );
		$this->assertNotEmpty( $data['abilities'] ?? array() );

		$by_slug = array();
		foreach ( $data['abilities'] as $a ) {
			$by_slug[ $a['slug'] ] = $a;
		}
		$this->assertArrayHasKey( 'cron/list-events', $by_slug );
		$schema = $by_slug['cron/list-events']['input_schema'];
		$this->assertSame( array( 'type' => 'object' ), $schema );
		$this->assertArrayNotHasKey( 'properties', $schema );
	}

	public function test_emitted_schemas_pass_strict_draft202012_validator() {
		if ( ! $this->have_python() ) {
			$this->markTestSkipped( 'python3 not available; CI runs the strict validator.' );
		}

		$root      = $this->repo_root();
		$candidate = tempnam( sys_get_temp_dir(), 'mycelium-reg-' );
		$this->assertIsString( $candidate );

		try {
			// Dump emitted registrations -> candidate snapshot.
			$dump = shell_exec( 'php ' . escapeshellarg( $root . '/tests/tools/dump-registrations.php' ) );
			file_put_contents( $candidate, (string) $dump );

			// Run the real contracts validator over the emitted shapes.
			$cmd = sprintf(
				'python3 %s %s --fixture %s 2>&1',
				escapeshellarg( $root . '/contracts/bin/check_schemas.py' ),
				escapeshellarg( $candidate ),
				escapeshellarg( $root . '/contracts/fixtures/afa-abilities.json' )
			);
			$output = array();
			$rc     = 0;
			exec( $cmd, $output, $rc );

			$joined = implode( "\n", $output );
			$this->assertSame( 0, $rc, "check_schemas.py FAILED:\n$joined" );
			$this->assertStringContainsString( 'RESULT: PASS', $joined );
			// The representative dump carries at least 5 schemas. Capture the exact
			// count (1+ digits, so the assertion stays correct past 9) and assert the
			// floor — a regression that drops emitted schemas fails here.
			$this->assertMatchesRegularExpression( '/schemas found: \d+/', $joined );
			preg_match( '/schemas found: (\d+)/', $joined, $m );
			$this->assertGreaterThanOrEqual( 5, (int) ( $m[1] ?? 0 ), 'Dump tool must emit at least 5 schemas.' );
		} finally {
			if ( file_exists( $candidate ) ) {
				$this->assertTrue( unlink( $candidate ), 'Unable to clean up temporary schema candidate.' );
			}
		}
	}
}
