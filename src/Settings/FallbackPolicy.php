<?php
/**
 * Settings — FallbackPolicy: the #28 model-fallback value object + guardrail
 * resolution (Stage B2 backend).
 *
 * Issue #28: when the resolved model is unavailable at call time (free-pool 429,
 * rate/daily limits, provider outage), a run may fall back to another model
 * SUITABLE FOR THE JOB rather than erroring or waiting. This value carries the
 * operator's opt-in configuration:
 *   - enabled            bool     the whole feature is OFF by default (opt-in).
 *   - candidates         string[] the ordered fallback model ids, most-preferred
 *                                 first, tried after the resolved model.
 *   - allow_free_to_paid bool     whether a free selection may fall back to a PAID
 *                                 model (a cost surprise — OFF by default).
 *
 * This object does NOT decide the RESOLVED model — the A1 resolution order
 * (per-agent -> global default -> hard error) is untouched. Fallback is strictly
 * "what happens when the ALREADY-resolved model is unavailable": the resolved
 * model is always candidate[0]; the configured fallbacks are appended AFTER
 * guardrail filtering.
 *
 * ── Guardrails enforced IN candidate_models() (binding, #28) ────────────────────
 *   1. Tool floor: when the run carries abilities ($requires_tools), a fallback
 *      candidate is DROPPED unless the catalog confirms it is tool_capable. An
 *      UNKNOWN model (absent from the catalog) is treated as NOT tool_capable —
 *      the floor is never relaxed on faith. The resolved model itself is never
 *      dropped (A1 already resolved it); the floor governs the ADDED candidates.
 *   2. No silent free->paid: when the resolved model is free and
 *      allow_free_to_paid is false, a PAID fallback candidate is dropped. A
 *      candidate whose cost we cannot confirm free is treated as paid (conservative)
 *      unless the `:free` id-suffix convention says otherwise.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Settings
 */

namespace WickedEvolutions\Mycelium\Settings;

use WickedEvolutions\Mycelium\Providers\ModelCatalog;
use WickedEvolutions\Mycelium\Providers\ModelCatalogResult;

defined( 'ABSPATH' ) || exit;

final class FallbackPolicy {

	/** @var bool Whether fallback routing is enabled at all (opt-in; default OFF). */
	public $enabled;

	/** @var string[] Ordered fallback model ids, tried after the resolved model. */
	public $candidates;

	/** @var bool Whether a free selection may fall back to a paid model. */
	public $allow_free_to_paid;

	/**
	 * @param bool     $enabled
	 * @param string[] $candidates
	 * @param bool     $allow_free_to_paid
	 */
	public function __construct( $enabled = false, array $candidates = array(), $allow_free_to_paid = false ) {
		$this->enabled            = (bool) $enabled;
		$this->candidates         = self::clean_ids( $candidates );
		$this->allow_free_to_paid = (bool) $allow_free_to_paid;
	}

	/** The default, inert policy: fallback OFF, no candidates. */
	public static function disabled() {
		return new self( false, array(), false );
	}

	/**
	 * Build from a stored/plain array (tolerant of partial shapes).
	 *
	 * @param mixed $arr { enabled, candidates|models, allow_free_to_paid }
	 * @return self
	 */
	public static function from_array( $arr ) {
		if ( ! is_array( $arr ) ) {
			return self::disabled();
		}
		// Accept `candidates` (canonical) or `models` (the OpenRouter-native key
		// name) so the per-agent override contract can speak either dialect.
		$candidates = array();
		if ( isset( $arr['candidates'] ) && is_array( $arr['candidates'] ) ) {
			$candidates = $arr['candidates'];
		} elseif ( isset( $arr['models'] ) && is_array( $arr['models'] ) ) {
			$candidates = $arr['models'];
		}
		return new self(
			! empty( $arr['enabled'] ),
			$candidates,
			! empty( $arr['allow_free_to_paid'] )
		);
	}

	/**
	 * The canonical stored shape.
	 *
	 * @return array
	 */
	public function to_array() {
		return array(
			'enabled'            => $this->enabled,
			'candidates'         => $this->candidates,
			'allow_free_to_paid' => $this->allow_free_to_paid,
		);
	}

	/**
	 * Merge a per-agent override array on top of a site policy. The per-agent
	 * field WINS where present (enabled, candidates, allow_free_to_paid), else the
	 * site policy stands. This is the DOCUMENTED contract shape for the per-agent
	 * override (agent metadata key `fallback`) — the resolution WIRING into the
	 * agent contract is a flagged seam (see the B2 PR); nothing here reads or
	 * mutates an agent.
	 *
	 * @param FallbackPolicy $site           The site-level policy.
	 * @param mixed          $agent_override  Agent metadata `fallback` array, or null.
	 * @return self
	 */
	public static function merge_agent_override( FallbackPolicy $site, $agent_override ) {
		if ( ! is_array( $agent_override ) || array() === $agent_override ) {
			return $site;
		}
		$enabled            = array_key_exists( 'enabled', $agent_override )
			? ! empty( $agent_override['enabled'] )
			: $site->enabled;
		$allow_free_to_paid = array_key_exists( 'allow_free_to_paid', $agent_override )
			? ! empty( $agent_override['allow_free_to_paid'] )
			: $site->allow_free_to_paid;

		$candidates = $site->candidates;
		if ( isset( $agent_override['candidates'] ) && is_array( $agent_override['candidates'] ) ) {
			$candidates = $agent_override['candidates'];
		} elseif ( isset( $agent_override['models'] ) && is_array( $agent_override['models'] ) ) {
			$candidates = $agent_override['models'];
		}

		return new self( $enabled, $candidates, $allow_free_to_paid );
	}

	/**
	 * The ordered model list for a run: the resolved model first, then the
	 * guardrail-filtered fallback candidates. Returns an empty array when fallback
	 * is disabled OR the resolved model is empty — the caller then makes NO fallback
	 * arrangement (mechanic (a) sets no `models` array).
	 *
	 * A single-element result (only the resolved model survived filtering) is also
	 * returned as [] by the mechanic-(a) caller's own "need > 1 to fall back" check;
	 * here we return the resolved model + any survivors verbatim so the caller can
	 * decide.
	 *
	 * @param string                   $resolved_model The A1-resolved model id.
	 * @param bool                     $requires_tools Whether the run attaches abilities.
	 * @param ModelCatalogResult|null  $catalog        Capability data; null => the
	 *                                                 conservative defaults apply.
	 * @return string[] Ordered, deduped model ids (resolved first).
	 */
	public function candidate_models( $resolved_model, $requires_tools, $catalog = null ) {
		$resolved_model = (string) $resolved_model;
		if ( ! $this->enabled || '' === $resolved_model ) {
			return array();
		}

		$requires_tools    = (bool) $requires_tools;
		$catalog           = ( $catalog instanceof ModelCatalogResult ) ? $catalog : null;
		$resolved_is_free  = $this->is_free( $resolved_model, $catalog );

		$ordered = array( $resolved_model );

		foreach ( $this->candidates as $candidate ) {
			if ( $candidate === $resolved_model || in_array( $candidate, $ordered, true ) ) {
				continue; // dedup — the resolved model + prior survivors are already in.
			}

			// Guardrail 1 — tool floor: on a tools-bearing run, a candidate must be
			// CONFIRMED tool_capable. Unknown (not in the catalog) is treated as not
			// tool_capable; the floor is never relaxed on faith.
			if ( $requires_tools && true !== $this->is_tool_capable( $candidate, $catalog ) ) {
				continue;
			}

			// Guardrail 2 — no silent free->paid: a free selection does not fall back
			// to a paid model unless the operator explicitly allowed it.
			if ( $resolved_is_free && ! $this->allow_free_to_paid && ! $this->is_free( $candidate, $catalog ) ) {
				continue;
			}

			$ordered[] = $candidate;
		}

		return $ordered;
	}

	/**
	 * Tool-capability for a model: the catalog's verdict when known, else null
	 * (UNKNOWN — the caller treats unknown as not-tool-capable so the floor holds).
	 *
	 * @param string                  $model_id
	 * @param ModelCatalogResult|null $catalog
	 * @return bool|null
	 */
	private function is_tool_capable( $model_id, $catalog ) {
		if ( $catalog instanceof ModelCatalogResult ) {
			return $catalog->is_tool_capable( $model_id );
		}
		return null;
	}

	/**
	 * Free-ness for a model: the catalog's verdict when known, else the `:free`
	 * id-suffix convention (conservative — an unknown model that does not look free
	 * is treated as paid).
	 *
	 * @param string                  $model_id
	 * @param ModelCatalogResult|null $catalog
	 * @return bool
	 */
	private function is_free( $model_id, $catalog ) {
		if ( $catalog instanceof ModelCatalogResult ) {
			$known = $catalog->is_free( $model_id );
			if ( null !== $known ) {
				return (bool) $known;
			}
		}
		return ModelCatalog::looks_free( $model_id );
	}

	/**
	 * Sanitize + dedup an ordered id list, preserving order and dropping empties.
	 *
	 * @param array $ids
	 * @return string[]
	 */
	private static function clean_ids( array $ids ) {
		$out = array();
		foreach ( $ids as $id ) {
			$id = trim( (string) $id );
			if ( '' === $id || in_array( $id, $out, true ) ) {
				continue;
			}
			$out[] = $id;
		}
		return $out;
	}
}
