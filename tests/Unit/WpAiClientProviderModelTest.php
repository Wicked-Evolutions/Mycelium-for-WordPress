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
use WickedEvolutions\Mycelium\Settings\FallbackPolicy;
use WickedEvolutions\Mycelium\Providers\ModelCatalog;

/**
 * A spy standing in for the WordPress AI Client's Prompt_Builder. Records the model
 * preference (and whether it was set at all) and the model config passed for the
 * #28 fallback wiring, and returns an empty-candidates result so the provider's
 * translate_result yields a clean (non-error) ProviderResult.
 */
class WpAiClientSpyBuilder {

	/** @var array Global capture of what the provider asked the builder for. */
	public static $captured = array( 'model_preference' => null, 'model_called' => false, 'model_config' => null, 'model_config_called' => false );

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

	// #28 mechanic (a): the provider hands a ModelConfig carrying the fallback
	// `models` custom option through this method.
	public function using_model_config( $config ) {
		self::$captured['model_config_called'] = true;
		self::$captured['model_config'] = $config;
		return $this;
	}

	/** @var mixed When non-null, generate_text_result() returns THIS instead. */
	public static $result_override = null;

	public function generate_text_result() {
		if ( null !== self::$result_override ) {
			return self::$result_override;
		}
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
		global $_wp_transient_store;
		$_wp_transient_store                   = array();
		WpAiClientSpyBuilder::$captured        = array( 'model_preference' => null, 'model_called' => false, 'model_config' => null, 'model_config_called' => false );
		WpAiClientSpyBuilder::$result_override = null;
	}

	/**
	 * A catalog whose source yields the fallback fixture. `primary:free` is the
	 * resolved free tool-capable OpenRouter model; `sibling:free` a free tool-capable
	 * fallback; `paid-tools` a paid tool-capable fallback; `text-only:free` free but
	 * not tool-capable.
	 */
	private function fallback_catalog() {
		return new ModelCatalog(
			static function () {
				return array(
					array( 'provider_id' => 'openrouter', 'id' => 'primary:free', 'supported_options' => array( 'functionDeclarations' ) ),
					array( 'provider_id' => 'openrouter', 'id' => 'sibling:free', 'supported_options' => array( 'functionDeclarations' ) ),
					array( 'provider_id' => 'openrouter', 'id' => 'paid-tools', 'supported_options' => array( 'functionDeclarations' ), 'is_free' => false ),
					array( 'provider_id' => 'openrouter', 'id' => 'text-only:free', 'supported_options' => array( 'text' ) ),
				);
			}
		);
	}

	/** A catalog where the resolved model is served by a NON-OpenRouter provider. */
	private function non_openrouter_catalog() {
		return new ModelCatalog(
			static function () {
				return array(
					array( 'provider_id' => 'openai', 'id' => 'gpt-4o', 'supported_options' => array( 'functionDeclarations' ), 'is_free' => false ),
					array( 'provider_id' => 'openrouter', 'id' => 'sibling:free', 'supported_options' => array( 'functionDeclarations' ) ),
				);
			}
		);
	}

	/** A spec carrying a resolved model + (optionally) attached abilities. */
	private function spec( $model, array $abilities = array() ) {
		return new PromptSpec( 'system text', array( array( 'role' => 'user', 'content' => 'hi' ) ), $abilities, $model );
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

	public function test_a_wp_error_result_passes_through_verbatim_not_as_empty() {
		// The WP 7.0 glue returns a WP_Error from generate_text_result() on provider
		// failure (observed live: prompt_client_error / "Unauthorized (401) …"). The
		// provider must surface THAT code/message/data — not flatten it into the
		// generic mycelium_ai_client_empty (the A2 diagnosability finding).
		WpAiClientSpyBuilder::$result_override = new WP_Error(
			'prompt_client_error',
			'Unauthorized (401) - Missing Authentication header',
			array( 'status' => 401 )
		);

		$provider = new WpAiClientProvider();
		$spec     = new PromptSpec( 'system text', array( array( 'role' => 'user', 'content' => 'hi' ) ), array(), 'agent/preferred-model' );
		$result   = $provider->generate( $spec );

		$this->assertTrue( $result->is_error(), 'a WP_Error result is an error result.' );
		$this->assertSame( 'prompt_client_error', $result->error->get_error_code(), 'the real provider code survives verbatim.' );
		$this->assertSame( 'Unauthorized (401) - Missing Authentication header', $result->error->get_error_message() );
		$data = $result->error->get_error_data();
		$this->assertSame( 401, is_array( $data ) ? ( $data['status'] ?? null ) : null, 'the error data (status) survives.' );
	}

	// ── B2 / #28: mechanic (a) — OpenRouter-native `models` fallback via customOptions ──

	public function test_default_provider_sets_no_fallback_models() {
		// No fallback policy / catalog wired => the provider behaves exactly as before.
		$provider = new WpAiClientProvider();
		$provider->generate( $this->spec( 'primary:free', array( 'content/get' ) ) );
		$this->assertFalse( WpAiClientSpyBuilder::$captured['model_config_called'], 'no fallback wiring => no model config.' );
	}

	public function test_fallback_passes_the_ordered_models_array_as_a_custom_option() {
		$policy   = new FallbackPolicy( true, array( 'sibling:free', 'paid-tools' ), false );
		$provider = new WpAiClientProvider( 'wp-ai-client', $policy, $this->fallback_catalog() );

		// A tools-bearing run on a free OpenRouter selection: sibling:free survives;
		// paid-tools is dropped by the free->paid guard (no flag).
		$provider->generate( $this->spec( 'primary:free', array( 'content/get' ) ) );

		$this->assertTrue( WpAiClientSpyBuilder::$captured['model_config_called'], 'a >1 fallback list sets a model config.' );
		$config = WpAiClientSpyBuilder::$captured['model_config'];
		$this->assertInstanceOf( \WordPress\AiClient\Providers\Models\DTO\ModelConfig::class, $config );

		$custom = $config->getCustomOptions();
		$this->assertArrayHasKey( 'models', $custom, 'the fallback list rides the `models` custom option.' );
		$this->assertSame(
			array( 'primary:free', 'sibling:free' ),
			$custom['models'],
			'the resolved model leads; the paid candidate is dropped without the allow flag.'
		);
	}

	public function test_fallback_admits_paid_candidate_with_the_allow_flag() {
		$policy   = new FallbackPolicy( true, array( 'sibling:free', 'paid-tools' ), true );
		$provider = new WpAiClientProvider( 'wp-ai-client', $policy, $this->fallback_catalog() );
		$provider->generate( $this->spec( 'primary:free', array( 'content/get' ) ) );

		$custom = WpAiClientSpyBuilder::$captured['model_config']->getCustomOptions();
		$this->assertSame(
			array( 'primary:free', 'sibling:free', 'paid-tools' ),
			$custom['models'],
			'allow_free_to_paid admits the paid fallback in policy order.'
		);
	}

	public function test_no_model_config_when_only_the_resolved_model_survives() {
		// Every fallback candidate is non-tool-capable => filtered out on a
		// tools-bearing run => only the resolved model remains => no `models` array.
		$policy   = new FallbackPolicy( true, array( 'text-only:free' ), false );
		$provider = new WpAiClientProvider( 'wp-ai-client', $policy, $this->fallback_catalog() );
		$provider->generate( $this->spec( 'primary:free', array( 'content/get' ) ) );

		$this->assertFalse(
			WpAiClientSpyBuilder::$captured['model_config_called'],
			'a single-survivor list makes no fallback arrangement.'
		);
	}

	public function test_no_model_config_for_a_non_openrouter_resolved_model() {
		// Mechanic (a) is OpenRouter-only.
		$policy   = new FallbackPolicy( true, array( 'sibling:free' ), false );
		$provider = new WpAiClientProvider( 'wp-ai-client', $policy, $this->non_openrouter_catalog() );
		$provider->generate( $this->spec( 'gpt-4o', array( 'content/get' ) ) );

		$this->assertFalse(
			WpAiClientSpyBuilder::$captured['model_config_called'],
			'a non-OpenRouter selection gets no OpenRouter-native fallback array.'
		);
	}

	public function test_disabled_policy_sets_no_fallback_models() {
		$policy   = new FallbackPolicy( false, array( 'sibling:free' ), false );
		$provider = new WpAiClientProvider( 'wp-ai-client', $policy, $this->fallback_catalog() );
		$provider->generate( $this->spec( 'primary:free', array( 'content/get' ) ) );
		$this->assertFalse( WpAiClientSpyBuilder::$captured['model_config_called'] );
	}

	// ── B2 / #28: served_model capture (the model that ACTUALLY served) ────────────────

	public function test_served_model_is_captured_from_the_result_metadata() {
		WpAiClientSpyBuilder::$result_override = new class {
			public function getCandidates() {
				return array(
					new class {
						public function getMessage() {
							return new class {
								public function getParts() {
									return array(
										new class {
											public function getText() {
												return 'the answer';
											}
											public function getFunctionCall() {
												return null;
											}
										},
									);
								}
							};
						}
					},
				);
			}
			public function getModelMetadata() {
				return new class {
					public function getId() {
						return 'openai/gpt-oss-20b:free';
					}
				};
			}
			public function getTokenUsage() {
				return null;
			}
		};

		$provider = new WpAiClientProvider();
		$result   = $provider->generate( $this->spec( 'openai/gpt-oss-120b:free' ) );

		$this->assertFalse( $result->is_error() );
		$this->assertSame( 'the answer', $result->text );
		$this->assertSame(
			'openai/gpt-oss-20b:free',
			$result->served_model,
			'the served model comes from getModelMetadata()->getId(), which can differ from the requested model.'
		);
	}

	public function test_served_model_is_empty_when_the_result_does_not_surface_it() {
		// The default spy result exposes no getModelMetadata() => served_model is ''.
		$provider = new WpAiClientProvider();
		$result   = $provider->generate( $this->spec( 'primary:free' ) );
		$this->assertSame( '', $result->served_model );
	}
}
