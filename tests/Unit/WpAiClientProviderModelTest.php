<?php
/**
 * Unit Tests — Loop\WpAiClientProvider model wiring (Stage A1).
 *
 * Proves the provider FORWARDS the PromptSpec's resolved model to the WordPress AI
 * Client's fluent builder via using_model_preference() — the exact wire A1 adds.
 * The real AI Client is absent in this lane (it ships with WordPress 7.0), so we
 * stand in a SPY builder behind wp_ai_client_prompt() and capture what the provider
 * asks it for. (The engine-level resolution ORDER is covered in ModelResolutionTest
 * against the FakeProvider; this file covers the provider→SDK translation.)
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Loop\WpAiClientProvider;
use WickedEvolutions\Mycelium\Loop\PromptSpec;

/**
 * A spy standing in for the WordPress AI Client's Prompt_Builder. Records the model
 * preference (and whether it was set at all) and returns an empty-candidates result
 * so the provider's translate_result yields a clean (non-error) ProviderResult.
 */
class WpAiClientSpyBuilder {

	/** @var array Global capture of what the provider asked the builder for. */
	public static $captured = array( 'model_preference' => null, 'model_called' => false );

	public function using_model_preference( ...$preferred ) {
		self::$captured['model_called'] = true;
		self::$captured['model_preference'] = $preferred;
		return $this;
	}

	public function using_system_instruction( $s ) {
		return $this;
	}

	public function using_abilities( ...$a ) {
		return $this;
	}

	public function with_text( $t ) {
		return $this;
	}

	public function generate_text_result() {
		return new class {
			public function getCandidates() {
				return array(); // empty => provider yields ProviderResult('', []).
			}
		};
	}
}

// The AI Client entrypoint the provider gates on (function_exists) and calls. Only
// WpAiClientProvider::generate() invokes it, and only this test constructs a real
// WpAiClientProvider — so defining it here does not perturb other tests.
if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
	function wp_ai_client_prompt( $prompt = null ) {
		return new WpAiClientSpyBuilder();
	}
}

class WpAiClientProviderModelTest extends TestCase {

	protected function setUp(): void {
		WpAiClientSpyBuilder::$captured = array( 'model_preference' => null, 'model_called' => false );
	}

	public function test_provider_forwards_the_resolved_model_via_using_model_preference() {
		$provider = new WpAiClientProvider();
		$this->assertTrue( $provider->is_available(), 'the spy makes the AI Client entrypoint present.' );

		$spec   = new PromptSpec( 'system text', array( array( 'role' => 'user', 'content' => 'hi' ) ), array(), 'agent/preferred-model' );
		$result = $provider->generate( $spec );

		$this->assertFalse( $result->is_error(), 'a clean spy result is not an error.' );
		$this->assertTrue( WpAiClientSpyBuilder::$captured['model_called'], 'using_model_preference() must be called.' );
		$this->assertSame(
			array( 'agent/preferred-model' ),
			WpAiClientSpyBuilder::$captured['model_preference'],
			'the resolved model is passed to using_model_preference() verbatim.'
		);
	}

	public function test_provider_does_not_call_using_model_preference_for_an_empty_model() {
		$provider = new WpAiClientProvider();

		// A spec with an empty model (a legacy/unresolved construction) — the provider
		// must NOT call using_model_preference() with an empty arg (the SDK throws on
		// an empty preference). In production the engine hard-errors before this.
		$spec = new PromptSpec( 'system text', array( array( 'role' => 'user', 'content' => 'hi' ) ), array(), '' );
		$provider->generate( $spec );

		$this->assertFalse(
			WpAiClientSpyBuilder::$captured['model_called'],
			'using_model_preference() is skipped when the spec carries no model.'
		);
	}
}
