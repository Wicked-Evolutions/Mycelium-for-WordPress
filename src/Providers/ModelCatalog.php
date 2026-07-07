<?php
/**
 * Providers — ModelCatalog: the model-picker SERVICE (Stage B2 backend).
 *
 * Fetches + normalizes the provider model list THROUGH the WordPress AI-client
 * registry (the same registry the Slot-23 overlay corrects), turning each
 * provider's model-metadata directory into a flat, provider-agnostic capability
 * list the model picker + the #28 fallback router reason over. Nothing here
 * speaks any provider's dialect; the registry + metadata directories are the
 * single source of truth (metadata wins — the Slot-23 C-shape).
 *
 * ── Capability derivation (the B2 acceptance) ──────────────────────────────────
 * `tool_capable` derives from the metadata directory: a model is tool-capable
 * IFF its ModelMetadata advertises the functionDeclarations supported-option —
 * exactly the option the AI Client filters candidates by when abilities are
 * attached (and exactly what the Slot-23 overlay adds for OpenRouter models whose
 * catalog row lists `tools`). A KNOWN text-only model (no functionDeclarations)
 * comes back tool_capable=false WITH a reason string ("flagged unusable-for-agents
 * with reason").
 *
 * ── Degrade typed, never fatal ─────────────────────────────────────────────────
 * When the AI Client / registry is absent (WordPress 6.9, or no provider adapter),
 * a read returns a ModelCatalogResult carrying a typed \WP_Error and an EMPTY
 * entry list — never a fatal, never a partial silent success. The live registry
 * enumeration is wrapped per-provider so one failing provider does not sink the
 * whole catalog.
 *
 * ── Cache ──────────────────────────────────────────────────────────────────────
 * A successful read is cached in a site transient with a TTL; `refresh()` forces a
 * re-fetch (the manual refresh path). An error result is NOT cached (so a transient
 * outage does not pin an empty catalog).
 *
 * ── Testability ────────────────────────────────────────────────────────────────
 * The raw-row SOURCE is injectable (a callable yielding provider rows), so
 * normalization + caching + typed-degrade are exercised without the AI Client SDK
 * present. The live source (fetch_from_registry) is a thin, fully guarded adapter.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Providers
 */

namespace WickedEvolutions\Mycelium\Providers;

defined( 'ABSPATH' ) || exit;

final class ModelCatalog {

	/** Site transient key holding the normalized catalog snapshot. */
	const TRANSIENT_KEY = 'mycelium_model_catalog';

	/** Default cache TTL in seconds (= HOUR_IN_SECONDS). */
	const DEFAULT_TTL = 3600;

	/**
	 * The functionDeclarations supported-option value — a model advertising THIS
	 * option is tool-capable (verified against php-ai-client:
	 * ModelConfig::KEY_FUNCTION_DECLARATIONS = 'functionDeclarations', the value
	 * OptionEnum::functionDeclarations() carries).
	 */
	const OPTION_FUNCTION_DECLARATIONS = 'functionDeclarations';

	/**
	 * Provider ids whose tool-capability metadata is supplied by the Mycelium
	 * overlay (the Slot-23 seam) rather than the vendor adapter. A tool-capable
	 * model served by one of these providers has capability_source = 'overlay'.
	 */
	const OVERLAY_PROVIDER_IDS = array( 'openrouter' );

	/** @var callable|null Raw-row source; null => the live registry adapter. */
	private $source;

	/** @var int Cache TTL in seconds. */
	private $ttl;

	/**
	 * @param callable|null $source A callable returning an array of raw provider
	 *                              rows (see normalize_rows for the row shape); null
	 *                              uses the live AI-client registry adapter.
	 * @param int           $ttl    Cache TTL in seconds.
	 */
	public function __construct( $source = null, $ttl = self::DEFAULT_TTL ) {
		$this->source = is_callable( $source ) ? $source : null;
		$this->ttl    = (int) $ttl > 0 ? (int) $ttl : self::DEFAULT_TTL;
	}

	/**
	 * The normalized catalog, from cache when fresh, else fetched + cached.
	 *
	 * @param bool $force_refresh Skip the cache and re-fetch (the manual refresh).
	 * @return ModelCatalogResult
	 */
	public function get( $force_refresh = false ) {
		if ( ! $force_refresh ) {
			$cached = $this->read_cache();
			if ( $cached instanceof ModelCatalogResult ) {
				return $cached;
			}
		}

		$result = $this->build_fresh();

		// Only a successful read is cached — an error must not pin an empty catalog.
		if ( ! $result->is_error() ) {
			$this->write_cache( $result );
		}

		return $result;
	}

	/**
	 * Force a re-fetch, refreshing the cache (the manual refresh path).
	 *
	 * @return ModelCatalogResult
	 */
	public function refresh() {
		return $this->get( true );
	}

	/**
	 * Clear the cached catalog (e.g. after a credential change invalidates it).
	 *
	 * @return void
	 */
	public function forget() {
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::TRANSIENT_KEY );
		}
	}

	/**
	 * Fetch raw rows (source or registry) and normalize them, catching any
	 * fetch-side failure into a typed error result (never a fatal).
	 *
	 * @return ModelCatalogResult
	 */
	private function build_fresh() {
		try {
			$rows = $this->fetch_rows();
		} catch ( \Throwable $e ) {
			return ModelCatalogResult::error(
				new \WP_Error(
					'mycelium_model_catalog_unavailable',
					$e->getMessage(),
					array( 'status' => 503 )
				)
			);
		}

		if ( ! is_array( $rows ) ) {
			return ModelCatalogResult::error(
				new \WP_Error(
					'mycelium_model_catalog_unavailable',
					'The model source returned no readable rows.',
					array( 'status' => 503 )
				)
			);
		}

		return ModelCatalogResult::ok( self::normalize_rows( $rows ) );
	}

	/**
	 * @return array Raw provider rows from the injected source or the registry.
	 */
	private function fetch_rows() {
		if ( null !== $this->source ) {
			return (array) call_user_func( $this->source );
		}
		return self::fetch_from_registry();
	}

	/**
	 * Normalize raw provider rows into catalog entries.
	 *
	 * Raw row shape (provider-agnostic — what the registry adapter and the test
	 * source both yield):
	 *   - provider_id       string (required)
	 *   - id                string (required)
	 *   - label             string (optional; defaults to the id)
	 *   - supported_options string[] (option NAME values from the metadata
	 *                       directory; tool_capable is derived from the presence of
	 *                       'functionDeclarations' here — the metadata directory is
	 *                       the source of truth)
	 *   - context_length    int|null (optional)
	 *   - is_free           bool (optional; defaults to the `:free` id-suffix
	 *                       convention when absent)
	 *
	 * @param array $rows Raw provider rows.
	 * @return array[] Normalized entries (see ModelCatalogResult for the shape).
	 */
	public static function normalize_rows( array $rows ) {
		$entries = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$id = isset( $row['id'] ) ? (string) $row['id'] : '';
			if ( '' === $id ) {
				continue; // an entry without an id is not addressable.
			}

			$provider_id = isset( $row['provider_id'] ) ? (string) $row['provider_id'] : '';
			$label       = isset( $row['label'] ) && '' !== (string) $row['label'] ? (string) $row['label'] : $id;

			$supported    = isset( $row['supported_options'] ) && is_array( $row['supported_options'] )
				? array_map( 'strval', $row['supported_options'] )
				: array();
			$tool_capable = in_array( self::OPTION_FUNCTION_DECLARATIONS, $supported, true );

			// The overlay is the source of an OpenRouter tool-capability claim (the
			// vendor adapter never emits functionDeclarations); a native adapter's
			// claim, and any "no tools" verdict, is metadata's.
			$capability_source = ( $tool_capable && in_array( $provider_id, self::OVERLAY_PROVIDER_IDS, true ) )
				? 'overlay'
				: 'metadata';

			$context_length = null;
			if ( isset( $row['context_length'] ) && is_numeric( $row['context_length'] ) ) {
				$context_length = (int) $row['context_length'];
			}

			$is_free = array_key_exists( 'is_free', $row )
				? (bool) $row['is_free']
				: self::looks_free( $id );

			$reason = $tool_capable
				? ''
				: 'Model does not advertise tool/function-calling support (no functionDeclarations option); unusable for agent runs.';

			$entries[] = array(
				'id'                => $id,
				'label'             => $label,
				'provider_id'       => $provider_id,
				'tool_capable'      => $tool_capable,
				'capability_source' => $capability_source,
				'context_length'    => $context_length,
				'is_free'           => $is_free,
				'reason'            => $reason,
			);
		}

		return $entries;
	}

	/**
	 * The OpenRouter free-pool convention: a model id ending in `:free`. A future
	 * refinement can read real pricing from the metadata; the suffix is the signal
	 * the A2 free-pool episode exercised (openai/gpt-oss-120b:free et al.).
	 *
	 * @param string $model_id
	 * @return bool
	 */
	public static function looks_free( $model_id ) {
		$model_id = (string) $model_id;
		return '' !== $model_id && str_ends_with( $model_id, ':free' );
	}

	/**
	 * Enumerate the AI-client registry's providers and their model-metadata
	 * directories into raw rows. FULLY GUARDED: absent AI Client => a typed
	 * RuntimeException the caller converts to a typed error result (degrade typed).
	 * Per-provider listing failures are swallowed so one provider cannot sink the
	 * catalog.
	 *
	 * VERIFIED-STATIC against php-ai-client:
	 *   AiClient::defaultRegistry() : ProviderRegistry            (used by the overlay)
	 *   ProviderRegistry::getRegisteredProviderIds() : string[]   ProviderRegistry.php:137
	 *   ProviderRegistry::getProviderClassName(id) : class-string ProviderRegistry.php:165
	 *   {ProviderClass}::modelMetadataDirectory() : Directory     ProviderInterface.php:59
	 *   Directory::listModelMetadata() : ModelMetadata[]          ModelMetadataDirectoryInterface.php:27
	 *   ModelMetadata::getId()/getName()/getSupportedOptions()    ModelMetadata.php:93/105/129
	 *   SupportedOption::getName()->value : string                SupportedOption.php:69
	 * NOTE: ModelMetadata carries no context length in this SDK version, so
	 * context_length is null on the live path (designed — the field is filled by
	 * sources that carry it). Live behavior is exercised on WordPress 7.0 (no SDK in
	 * this lane's vendor); the injected-source tests cover normalization.
	 *
	 * @return array Raw provider rows.
	 * @throws \RuntimeException When the AI Client registry is not available.
	 */
	public static function fetch_from_registry() {
		if ( ! class_exists( '\WordPress\AiClient\AiClient' )
			|| ! method_exists( '\WordPress\AiClient\AiClient', 'defaultRegistry' ) ) {
			throw new \RuntimeException(
				'The WordPress AI Client is not available on this site. It ships with WordPress 7.0.'
			);
		}

		$registry = \WordPress\AiClient\AiClient::defaultRegistry();
		if ( ! is_object( $registry ) || ! method_exists( $registry, 'getRegisteredProviderIds' ) ) {
			throw new \RuntimeException( 'The AI Client registry surface was not recognizable.' );
		}

		$rows = array();

		foreach ( (array) $registry->getRegisteredProviderIds() as $provider_id ) {
			$provider_id = (string) $provider_id;
			try {
				$class_name = (string) $registry->getProviderClassName( $provider_id );
				if ( '' === $class_name || ! method_exists( $class_name, 'modelMetadataDirectory' ) ) {
					continue;
				}
				$directory = $class_name::modelMetadataDirectory();
				if ( ! is_object( $directory ) || ! method_exists( $directory, 'listModelMetadata' ) ) {
					continue;
				}

				foreach ( (array) $directory->listModelMetadata() as $meta ) {
					if ( ! is_object( $meta ) || ! method_exists( $meta, 'getId' ) ) {
						continue;
					}
					$supported = array();
					if ( method_exists( $meta, 'getSupportedOptions' ) ) {
						foreach ( (array) $meta->getSupportedOptions() as $opt ) {
							if ( is_object( $opt ) && method_exists( $opt, 'getName' ) ) {
								$name = $opt->getName();
								$supported[] = is_object( $name ) && isset( $name->value ) ? (string) $name->value : (string) $name;
							}
						}
					}
					$rows[] = array(
						'provider_id'       => $provider_id,
						'id'                => (string) $meta->getId(),
						'label'             => method_exists( $meta, 'getName' ) ? (string) $meta->getName() : (string) $meta->getId(),
						'supported_options' => $supported,
						'context_length'    => null,
					);
				}
			} catch ( \Throwable $e ) {
				// One provider's listing failure (network, auth) must not sink the
				// catalog — skip it and keep the rest.
				continue;
			}
		}

		return $rows;
	}

	/**
	 * Read a fresh (unexpired) cached result, or null when absent/unrecognizable.
	 *
	 * @return ModelCatalogResult|null
	 */
	private function read_cache() {
		if ( ! function_exists( 'get_transient' ) ) {
			return null;
		}
		$stored = get_transient( self::TRANSIENT_KEY );
		if ( false === $stored ) {
			return null;
		}
		return ModelCatalogResult::from_cache_array( $stored );
	}

	/**
	 * @param ModelCatalogResult $result
	 * @return void
	 */
	private function write_cache( ModelCatalogResult $result ) {
		if ( ! function_exists( 'set_transient' ) ) {
			return;
		}
		set_transient( self::TRANSIENT_KEY, $result->to_cache_array(), $this->ttl );
	}
}
