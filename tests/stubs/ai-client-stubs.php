<?php
/**
 * Test stubs — a minimal stand-in for the WordPress AI Client SDK classes the
 * provider seam references by FQCN (Stage B2).
 *
 * Only ModelConfig is needed: WpAiClientProvider constructs one to carry the #28
 * fallback `models` array as a custom option (setCustomOption) before handing it to
 * the fluent builder via using_model_config(). This stub records the custom options
 * so a spy-builder test can assert the exact request shape without the real SDK
 * present. Guarded by class_exists so the REAL SDK (integration mode) is never
 * shadowed.
 *
 * @package WickedEvolutions\Mycelium\Tests
 */

namespace WordPress\AiClient\Providers\Models\DTO;

if ( ! class_exists( ModelConfig::class ) ) {
	/**
	 * Mirrors the pieces of php-ai-client's ModelConfig the provider touches:
	 * setCustomOption()/setCustomOptions()/getCustomOptions() (ModelConfig.php:782/794/806).
	 */
	class ModelConfig {

		/** @var array<string,mixed> */
		private $customOptions = array();

		public function setCustomOption( string $key, $value ): void {
			$this->customOptions[ $key ] = $value;
		}

		/** @param array<string,mixed> $customOptions */
		public function setCustomOptions( array $customOptions ): void {
			$this->customOptions = $customOptions;
		}

		/** @return array<string,mixed> */
		public function getCustomOptions(): array {
			return $this->customOptions;
		}
	}
}
