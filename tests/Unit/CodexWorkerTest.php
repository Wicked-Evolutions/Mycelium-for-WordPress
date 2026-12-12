<?php
/**
 * Tests for the repository-local Codex worker adapter.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

final class CodexWorkerTest extends TestCase {

	/** @var string */
	private $fixture_root;

	/** @var string */
	private $worktree;

	/** @var string */
	private $bin;

	/** @var string */
	private $capture;

	protected function setUp(): void {
		parent::setUp();

		$this->fixture_root = sys_get_temp_dir() . '/mycelium-codex-worker-' . bin2hex( random_bytes( 8 ) );
		$this->worktree    = $this->fixture_root . '/worktree';
		$this->bin         = $this->fixture_root . '/bin';
		$this->capture     = $this->fixture_root . '/capture.txt';

		mkdir( $this->worktree . '/.codex/agents', 0777, true );
		mkdir( $this->bin, 0777, true );
		exec( 'git init --quiet ' . escapeshellarg( $this->worktree ), $output, $status );
		$this->assertSame( 0, $status );
		if ( ! is_dir( $this->worktree . '/.git/info' ) ) {
			mkdir( $this->worktree . '/.git/info', 0777, true );
		}
		file_put_contents( $this->worktree . '/.git/info/exclude', ".codex/\n" );

		$this->write_agent( 'test.toml', $this->valid_agent() );
		$this->write_fake_codex();
	}

	protected function tearDown(): void {
		$this->remove_tree( $this->fixture_root );
		parent::tearDown();
	}

	public function test_agent_applies_target_settings_prompt_prefix_and_subscription_guards(): void {
		$result = $this->run_worker(
			array( '--agent', 'test_researcher', '--workdir', $this->worktree, '--prompt', 'Map the repository.' )
		);

		$this->assertSame( 0, $result['status'], $result['stderr'] );
		$capture = file_get_contents( $this->capture );
		$this->assertStringContainsString( "OPENAI_API_KEY=unset\n", $capture );
		$this->assertStringContainsString( "ARG=--model\nARG=gpt-test-model\n", $capture );
		$this->assertStringContainsString( "ARG=--sandbox\nARG=read-only\n", $capture );
		$this->assertStringContainsString( "ARG=--config\nARG=model_reasoning_effort=\"medium\"\n", $capture );
		$this->assertStringContainsString( "ARG=--ignore-user-config\n", $capture );
		$this->assertStringContainsString( "Act as the test researcher.\n", $capture );
		$this->assertStringContainsString( "Parent assignment:\nMap the repository.\n", $capture );
		$this->assertStringContainsString( "native_custom_role=false\n", $result['stderr'] );
		$this->assertStringContainsString( "adapter=prompt-prefixed\n", $result['stderr'] );
		$this->assertStringContainsString( "invocation=launching\n", $result['stderr'] );
		$this->assertStringContainsString( "role=test_researcher\n", $result['stderr'] );
		$this->assertStringContainsString( "model=gpt-test-model\n", $result['stderr'] );
		$this->assertStringContainsString( "reasoning=medium\n", $result['stderr'] );
		$this->assertStringContainsString( "sandbox=read-only\n", $result['stderr'] );
	}

	public function test_unknown_agent_is_rejected(): void {
		$result = $this->run_worker(
			array( '--agent', 'missing_agent', '--workdir', $this->worktree, '--prompt', 'Do work.' )
		);

		$this->assertSame( 2, $result['status'] );
		$this->assertStringContainsString( 'Unknown project agent: missing_agent', $result['stderr'] );
	}

	public function test_agent_rejects_model_and_sandbox_overrides(): void {
		$model = $this->run_worker(
			array( '--agent', 'test_researcher', '--model', 'gpt-other', '--workdir', $this->worktree, '--prompt', 'Do work.' )
		);
		$sandbox = $this->run_worker(
			array( '--agent', 'test_researcher', '--sandbox', 'workspace-write', '--workdir', $this->worktree, '--prompt', 'Do work.' )
		);

		$this->assertSame( 2, $model['status'] );
		$this->assertStringContainsString( 'Use either --agent or --model', $model['stderr'] );
		$this->assertSame( 2, $sandbox['status'] );
		$this->assertStringContainsString( 'agent supplies its own sandbox', $sandbox['stderr'] );
	}

	public function test_duplicate_agent_names_are_rejected(): void {
		$this->write_agent( 'duplicate.toml', $this->valid_agent() );
		$result = $this->run_worker(
			array( '--agent', 'test_researcher', '--workdir', $this->worktree, '--prompt', 'Do work.' )
		);

		$this->assertSame( 2, $result['status'] );
		$this->assertStringContainsString( 'Project agent name is not unique: test_researcher', $result['stderr'] );
	}

	public function test_agent_derived_workspace_write_refuses_dirty_worktree(): void {
		$this->write_agent(
			'test.toml',
			str_replace( 'sandbox_mode = "read-only"', 'sandbox_mode = "workspace-write"', $this->valid_agent() )
		);
		$this->write_dirty_fixture();
		$result = $this->run_worker(
			array( '--agent', 'test_researcher', '--workdir', $this->worktree, '--prompt', 'Do work.' )
		);

		$this->assertSame( 2, $result['status'] );
		$this->assertStringContainsString( 'Refusing workspace-write in a dirty worktree', $result['stderr'] );
		$this->assertFileDoesNotExist( $this->capture );
	}

	public function test_agent_derived_workspace_write_allows_clean_worktree_after_status_check(): void {
		$this->write_agent(
			'test.toml',
			str_replace( 'sandbox_mode = "read-only"', 'sandbox_mode = "workspace-write"', $this->valid_agent() )
		);
		$result = $this->run_worker(
			array( '--agent', 'test_researcher', '--workdir', $this->worktree, '--prompt', 'Do work.' )
		);

		$this->assertSame( 0, $result['status'], $result['stderr'] );
		$this->assertFileExists( $this->capture );
	}

	public function test_agent_derived_workspace_write_allows_known_dirty_worktree_with_override(): void {
		$this->write_agent(
			'test.toml',
			str_replace( 'sandbox_mode = "read-only"', 'sandbox_mode = "workspace-write"', $this->valid_agent() )
		);
		$this->write_dirty_fixture();

		$result = $this->run_worker(
			array( '--agent', 'test_researcher', '--allow-dirty', '--workdir', $this->worktree, '--prompt', 'Do work.' )
		);

		$this->assertSame( 0, $result['status'], $result['stderr'] );
		$this->assertFileExists( $this->capture );
	}

	public function test_agent_derived_workspace_write_refuses_status_inspection_failure_with_or_without_override(): void {
		$this->write_agent(
			'test.toml',
			str_replace( 'sandbox_mode = "read-only"', 'sandbox_mode = "workspace-write"', $this->valid_agent() )
		);
		$this->write_failing_git();

		foreach ( array( array(), array( '--allow-dirty' ) ) as $override ) {
			$result = $this->run_worker(
				array_merge(
					array( '--agent', 'test_researcher' ),
					$override,
					array( '--workdir', $this->worktree, '--prompt', 'Do work.' )
				)
			);

			$this->assertSame( 2, $result['status'] );
			$this->assertStringContainsString( 'Unable to inspect the worktree status', $result['stderr'] );
			$this->assertFileDoesNotExist( $this->capture );
		}
	}

	public function test_non_chatgpt_authentication_is_rejected(): void {
		$result = $this->run_worker(
			array( '--agent', 'test_researcher', '--workdir', $this->worktree, '--prompt', 'Do work.' ),
			'Logged in using API key'
		);

		$this->assertSame( 3, $result['status'] );
		$this->assertStringContainsString( 'Codex is not authenticated with ChatGPT', $result['stderr'] );
	}

	private function valid_agent(): string {
		return <<<'TOML'
name = "test_researcher"
description = "Test researcher"
model = "gpt-test-model"
model_reasoning_effort = "medium"
sandbox_mode = "read-only"
developer_instructions = """
Act as the test researcher.
Return evidence only.
"""
TOML;
	}

	private function write_agent( string $name, string $contents ): void {
		file_put_contents( $this->worktree . '/.codex/agents/' . $name, $contents );
	}

	private function write_fake_codex(): void {
		$script = <<<'BASH'
#!/usr/bin/env bash
set -euo pipefail
if [[ "${1:-}" == "login" && "${2:-}" == "status" ]]; then
  printf '%s\n' "${AUTH_OUTPUT:-Logged in using ChatGPT}"
  exit 0
fi
{
  printf 'OPENAI_API_KEY=%s\n' "${OPENAI_API_KEY-unset}"
  for arg in "$@"; do
    printf 'ARG=%s\n' "$arg"
  done
} > "$CAPTURE_FILE"
BASH;
		file_put_contents( $this->bin . '/codex', $script );
		chmod( $this->bin . '/codex', 0755 );
	}

	private function write_dirty_fixture(): void {
		file_put_contents( $this->worktree . '/owned-change.txt', 'owned fixture change' );
	}

	private function write_failing_git(): void {
		$script = <<<'BASH'
#!/usr/bin/env bash
exit 73
BASH;
		file_put_contents( $this->bin . '/git', $script );
		chmod( $this->bin . '/git', 0755 );
	}

	/**
	 * @param string[] $arguments Worker arguments.
	 * @return array{status:int,stdout:string,stderr:string}
	 */
	private function run_worker( array $arguments, string $auth_output = 'Logged in using ChatGPT' ): array {
		$command = array_merge(
			array(
				'env',
				'OPENAI_API_KEY=must-not-reach-child',
				'CAPTURE_FILE=' . $this->capture,
				'AUTH_OUTPUT=' . $auth_output,
				'PATH=' . $this->bin . PATH_SEPARATOR . getenv( 'PATH' ),
			),
			array( 'bash', $this->worker_path() ),
			$arguments
		);
		$spec    = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		// Inherit the actual process environment so empty GIT_CONFIG_VALUE_* entries
		// remain paired with their configured keys. The explicit env command adds
		// only this fixture's controls.
		$process = proc_open( $command, $spec, $pipes );
		$this->assertIsResource( $process );
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$status = proc_close( $process );

		return array( 'status' => $status, 'stdout' => $stdout, 'stderr' => $stderr );
	}

	private function worker_path(): string {
		return dirname( __DIR__, 2 ) . '/scripts/codex-worker.sh';
	}

	private function remove_tree( string $path ): void {
		if ( ! is_dir( $path ) ) {
			return;
		}
		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		rmdir( $path );
	}
}
