<?php
/**
 * Mycelium — OpenRouter provider whose metadata directory carries the
 * tool-capability overlay (see ToolCapableOpenRouterModelMetadataDirectory).
 *
 * Identical to the vendor adapter's provider in every other respect: same
 * provider id ('openrouter', inherited — so core Connectors feed it the same
 * key), same transport, same model class. Only the metadata translation is
 * corrected. Autoloaded only after the overlay bootstrap verified the adapter
 * is present.
 *
 * @package WickedEvolutions\Mycelium
 */

namespace WickedEvolutions\Mycelium\Providers;

use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\OpenRouterAiProvider\Provider\OpenRouterProvider;

defined( 'ABSPATH' ) || exit;

class ToolCapableOpenRouterProvider extends OpenRouterProvider {

	/**
	 * {@inheritDoc}
	 */
	protected static function createModelMetadataDirectory(): ModelMetadataDirectoryInterface {
		return new ToolCapableOpenRouterModelMetadataDirectory();
	}
}
