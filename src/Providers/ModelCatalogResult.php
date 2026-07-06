<?php
/**
 * Providers — ModelCatalogResult: the normalized, typed result of a catalog read
 * (Stage B2 backend).
 *
 * A provider-agnostic snapshot of the models the AI-client registry can serve,
 * each entry carrying the capability data the model picker + the #28 fallback
 * router reason over. The result is ALWAYS a value — never a fatal: when the
 * registry/provider is absent, `error` is a typed \WP_Error and `entries` is
 * empty (the degrade-typed contract). Otherwise `error` is null and `entries`
 * is the normalized list.
 *
 * Each entry (see ModelCatalog::normalize_rows) is:
 *   - id                string  provider model id (e.g. openai/gpt-oss-20b:free)
 *   - label             string  human label (falls back to the id)
 *   - provider_id       string  the registry provider id (e.g. openrouter)
 *   - tool_capable      bool    whether the model can drive an agent turn — TRUE
 *                               iff the metadata directory advertises the
 *                               functionDeclarations supported-option
 *   - capability_source 'metadata'|'overlay' — where the tool-capability claim
 *                               originates. 'overlay' when an overlay-corrected
 *                               provider (openrouter) reports tool support the
 *                               vendor adapter never emits (the Slot-23 seam);
 *                               'metadata' otherwise (native claim, or a
 *                               text-only model whose "no tools" is metadata's).
 *   - context_length    int|null  when the metadata surfaces it (the SDK's
 *                               ModelMetadata does not, so this is null on the
 *                               live registry path — designed, filled by sources
 *                               that carry it).
 *   - is_free           bool    a free-pool model (OpenRouter `:free` suffix
 *                               convention) — the free->paid guardrail reads it.
 *   - reason            string  '' when tool_capable; otherwise WHY the model is
 *                               unusable for agent runs (the B2 acceptance:
 *                               "flagged unusable-for-agents with reason").
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Providers
 */

namespace WickedEvolutions\Mycelium\Providers;

defined( 'ABSPATH' ) || exit;

final class ModelCatalogResult {

	/** @var array[] Normalized model entries. */
	private $entries;

	/** @var \WP_Error|null Typed error when the registry/provider was absent. */
	private $error;

	/** @var int Unix time the underlying data was generated. */
	private $generated_at;

	/** @var bool Whether this result was served from the transient cache. */
	private $from_cache;

	/**
	 * @param array[]        $entries      Normalized entries.
	 * @param \WP_Error|null $error        Typed error, or null on success.
	 * @param int            $generated_at Unix time of generation.
	 * @param bool           $from_cache   Whether served from cache.
	 */
	public function __construct( array $entries = array(), $error = null, $generated_at = 0, $from_cache = false ) {
		$this->entries      = array_values( $entries );
		$this->error        = ( $error instanceof \WP_Error ) ? $error : null;
		$this->generated_at = (int) $generated_at;
		$this->from_cache   = (bool) $from_cache;
	}

	/**
	 * A typed-error result (registry/provider absent) — empty entries, error set.
	 *
	 * @param \WP_Error $error
	 * @return self
	 */
	public static function error( \WP_Error $error ) {
		return new self( array(), $error, 0, false );
	}

	/**
	 * A successful result carrying normalized entries.
	 *
	 * @param array[] $entries
	 * @param int     $generated_at
	 * @return self
	 */
	public static function ok( array $entries, $generated_at = 0 ) {
		return new self( $entries, null, $generated_at > 0 ? $generated_at : time(), false );
	}

	/** @return bool */
	public function is_error() {
		return null !== $this->error;
	}

	/** @return \WP_Error|null */
	public function error_object() {
		return $this->error;
	}

	/** @return array[] */
	public function entries() {
		return $this->entries;
	}

	/** @return int */
	public function generated_at() {
		return $this->generated_at;
	}

	/** @return bool */
	public function from_cache() {
		return $this->from_cache;
	}

	/**
	 * Only the entries usable for agent runs (tool_capable === true).
	 *
	 * @return array[]
	 */
	public function tool_capable_entries() {
		return array_values(
			array_filter(
				$this->entries,
				static function ( $e ) {
					return ! empty( $e['tool_capable'] );
				}
			)
		);
	}

	/**
	 * The normalized entry for a model id, or null when unknown to the catalog.
	 *
	 * @param string $model_id
	 * @return array|null
	 */
	public function entry_for( $model_id ) {
		$model_id = (string) $model_id;
		foreach ( $this->entries as $e ) {
			if ( isset( $e['id'] ) && (string) $e['id'] === $model_id ) {
				return $e;
			}
		}
		return null;
	}

	/**
	 * The provider id serving a model, or '' when the model is unknown.
	 *
	 * @param string $model_id
	 * @return string
	 */
	public function provider_for( $model_id ) {
		$entry = $this->entry_for( $model_id );
		return ( is_array( $entry ) && isset( $entry['provider_id'] ) ) ? (string) $entry['provider_id'] : '';
	}

	/**
	 * Whether a model is tool_capable per the catalog. Returns null when the model
	 * is UNKNOWN to the catalog — the caller decides the conservative default (the
	 * fallback router treats unknown as NOT tool_capable so the floor never relaxes).
	 *
	 * @param string $model_id
	 * @return bool|null
	 */
	public function is_tool_capable( $model_id ) {
		$entry = $this->entry_for( $model_id );
		if ( ! is_array( $entry ) ) {
			return null;
		}
		return ! empty( $entry['tool_capable'] );
	}

	/**
	 * Whether a model is a free-pool model per the catalog. Returns null when the
	 * model is unknown (the caller may then apply the `:free` id-suffix heuristic).
	 *
	 * @param string $model_id
	 * @return bool|null
	 */
	public function is_free( $model_id ) {
		$entry = $this->entry_for( $model_id );
		if ( ! is_array( $entry ) ) {
			return null;
		}
		return ! empty( $entry['is_free'] );
	}

	/**
	 * A plain-array shape for transient storage (round-trips through from_cache_array).
	 *
	 * @return array
	 */
	public function to_cache_array() {
		return array(
			'entries'      => $this->entries,
			'generated_at' => $this->generated_at,
		);
	}

	/**
	 * Rebuild a (cache-flagged) result from a stored cache array. Returns null when
	 * the stored shape is not recognizable (a stale/corrupt transient is ignored).
	 *
	 * @param mixed $stored
	 * @return self|null
	 */
	public static function from_cache_array( $stored ) {
		if ( ! is_array( $stored ) || ! isset( $stored['entries'] ) || ! is_array( $stored['entries'] ) ) {
			return null;
		}
		return new self( $stored['entries'], null, (int) ( $stored['generated_at'] ?? 0 ), true );
	}
}
