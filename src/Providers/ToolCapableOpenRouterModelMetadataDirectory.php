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
 * model supports `tools`, the functionDeclarations option is added. Metadata
 * wins — models whose catalog row lacks `tools` are left exactly as the vendor
 * adapter reports them. The generation request path is untouched (the SDK's
 * OpenAI-compatible base model already serializes function declarations).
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
	 * Adds the functionDeclarations supported-option when the OpenRouter
	 * catalog row reports `tools` in supported_parameters.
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
		// adapter starts emitting functionDeclarations itself, add nothing — the
		// overlay becomes a pass-through and can be removed outright.
		foreach ( $options as $option ) {
			if ( $option->getName()->value === OptionEnum::functionDeclarations()->value ) {
				return $options;
			}
		}

		$options[] = new SupportedOption( OptionEnum::functionDeclarations() );

		return $options;
	}
}
