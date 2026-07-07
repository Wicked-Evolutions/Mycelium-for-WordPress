<?php
/**
 * Mycelium — OpenRouter model-metadata directory with the tool-capability gap
 * filled (the Slot-23 "overlay fills gaps, metadata wins" seam, B2 backend).
 *
 * The AI Provider for OpenRouter 1.0.0 hardcodes every model's capabilities to
 * text generation + chat history and never emits the functionDeclarations
 * supported-option — even though the OpenRouter catalog reports per-model tool
 * support in `supported_parameters`. The AI Client filters candidate models by
 * that option whenever abilities are attached to a prompt, so under the vendor
 * adapter NO OpenRouter model can drive an agent turn (observed live on the A2
 * run: "No models found that support text_generation for this prompt").
 *
 * This subclass changes ONLY the translation: when the catalog row says the
 * model supports `tools`, TWO supported-options are added. Metadata wins —
 * models whose catalog row lacks `tools` are left exactly as the vendor adapter
 * reports them. The generation request path is untouched (the SDK's
 * OpenAI-compatible base model already serializes function declarations).
 *
 *   1. functionDeclarations (Slot-23, original) — so the AI Client offers this
 *      model when abilities are attached to a prompt.
 *   2. customOptions (#28 mechanic (a), B2) — so a fallback `models` array carried
 *      as a CUSTOM OPTION does not filter this model out of candidate selection.
 *      Every custom option becomes a request-body param in the OpenAI-compatible
 *      base (AbstractOpenAiCompatibleTextGenerationModel), so OpenRouter genuinely
 *      supports arbitrary custom options — this metadata reflects a real capability
 *      the vendor adapter omits. WITHOUT this advertisement, setting the `models`
 *      custom option makes model discovery find ZERO candidates (a customOptions
 *      RequiredOption is checked against the model's supported options by
 *      ModelRequirements::areMetBy), reproducing the exact A2 "No models found"
 *      failure. So #28 mechanic (a) DEPENDS on this addition — and shares this
 *      overlay's retirement lifecycle: if the overlay is removed once upstream
 *      ships functionDeclarations, mechanic (a) needs upstream customOptions
 *      support (or a different injection path). FLAGGED for the reviewer + J.
 *
 * This class extends the third-party adapter and is only ever autoloaded after
 * the overlay bootstrap has verified the adapter is present.
 *
 * @package WickedEvolutions\Mycelium
 */

namespace WickedEvolutions\Mycelium\Providers;

use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\OpenRouterAiProvider\Metadata\OpenRouterModelMetadataDirectory;

defined( 'ABSPATH' ) || exit;

class ToolCapableOpenRouterModelMetadataDirectory extends OpenRouterModelMetadataDirectory {

	/**
	 * Adds the functionDeclarations + customOptions supported-options when the
	 * OpenRouter catalog row reports `tools` in supported_parameters.
	 *
	 * @param array $model Model data from the OpenRouter API.
	 * @return SupportedOption[]
	 */
	protected function determineSupportedOptions( array $model ): array {
		$options = parent::determineSupportedOptions( $model );

		$params = $model['supported_parameters'] ?? array();
		if ( ! is_array( $params ) || ! in_array( 'tools', $params, true ) ) {
			return $options;
		}

		// Duplicate-option skip (Slot-23 retirement guardrail): when the vendor
		// adapter starts emitting an option itself, add nothing FOR THAT OPTION — the
		// overlay becomes a pass-through for it and can eventually be removed outright.
		$has_function_declarations = false;
		$has_custom_options        = false;
		foreach ( $options as $option ) {
			$name = $option->getName()->value;
			if ( $name === OptionEnum::functionDeclarations()->value ) {
				$has_function_declarations = true;
			} elseif ( $name === OptionEnum::customOptions()->value ) {
				$has_custom_options = true;
			}
		}

		// Slot-23 (original): advertise tool-capability so the AI Client offers this
		// model when abilities are attached.
		if ( ! $has_function_declarations ) {
			$options[] = new SupportedOption( OptionEnum::functionDeclarations() );
		}

		// #28 mechanic (a): advertise customOptions so a fallback `models` array
		// (carried as a custom option) does not filter this model out of candidate
		// selection. See the class docblock for why this is metadata-accurate and
		// why mechanic (a) depends on it.
		if ( ! $has_custom_options ) {
			$options[] = new SupportedOption( OptionEnum::customOptions() );
		}

		return $options;
	}
}
