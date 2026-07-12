<?php
/**
 * Unit tests for the pre-release native ability-name migration.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Loop\AbilityName;
use WickedEvolutions\Mycelium\Loop\ToolCall;

class AbilityNameTest extends TestCase {

	public function test_three_segment_pre_release_name_becomes_wordpress_valid() {
		$this->assertSame( 'mycelium/skills-create', AbilityName::canonical( 'mycelium/skills/create' ) );
		$this->assertSame( 'mycelium/settings-set-provider-key', AbilityName::canonical( 'mycelium/settings/set-provider-key' ) );
	}

	public function test_canonical_and_non_native_names_are_unchanged() {
		$this->assertSame( 'mycelium/skills-create', AbilityName::canonical( 'mycelium/skills-create' ) );
		$this->assertSame( 'content/list-posts', AbilityName::canonical( 'content/list-posts' ) );
		$this->assertSame( 'skills/*', AbilityName::canonical( 'skills/*' ) );
	}

	public function test_pre_release_group_wildcard_keeps_a_native_only_canonical_form() {
		$this->assertSame( 'mycelium/agents-*', AbilityName::canonical( 'mycelium/agents/*' ) );
		$this->assertSame( 'mycelium/settings-*', AbilityName::canonical( 'mycelium/settings/*' ) );
		$this->assertSame( 'mycelium/settings-', AbilityName::native_wildcard_prefix( 'mycelium/settings/*' ) );
		$this->assertSame( '', AbilityName::native_wildcard_prefix( 'settings/*' ) );
	}

	public function test_legacy_spelling_is_available_for_stored_override_reads() {
		$this->assertSame( 'mycelium/skills/create', AbilityName::legacy( 'mycelium/skills-create' ) );
		$this->assertSame( 'mycelium/settings/*', AbilityName::legacy( 'mycelium/settings-*' ) );
		$this->assertSame( 'content/list-posts', AbilityName::legacy( 'content/list-posts' ) );
	}

	public function test_tool_call_normalizes_pre_release_name_at_the_runtime_boundary() {
		$call = new ToolCall( 'mycelium/abilities/call', array(), 'legacy-call' );
		$this->assertSame( 'mycelium/abilities-call', $call->ability );
		$this->assertSame( 'legacy-call', $call->call_id );
	}
}
