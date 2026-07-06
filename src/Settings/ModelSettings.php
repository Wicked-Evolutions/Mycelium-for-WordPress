<?php
/**
 * Settings — ModelSettings: the global default-model option (Stage A1, B1 slice).
 *
 * The minimal backend behind the loop's model resolution. The TurnEngine resolves
 * the model for a run in a fixed order — per-agent model, then THIS global default
 * — and hard-errors (mycelium_no_model_selected) when neither is set: it NEVER
 * silently auto-selects a model. This service is the read/write surface for that
 * global default.
 *
 * Backend only in this stage: no screen, no settings ability. Stage B1 proper
 * builds the operator UI + the AI-callable setting ability on top of this store.
 * A single `mycelium_`-prefixed option holds a model identifier string (the same
 * kind of id the WordPress AI Client's using_model_preference() accepts — e.g.
 * `gpt-4o`, `claude-sonnet-4`). An empty/unset value means "no default configured"
 * — the resolution then falls to the hard error unless the agent names a model.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Settings
 */

namespace WickedEvolutions\Mycelium\Settings;

defined( 'ABSPATH' ) || exit;

final class ModelSettings {

	/** Option key for the global default model identifier. */
	const OPTION_DEFAULT_MODEL = 'mycelium_default_model';

	/** Option key for the site-level #28 model-fallback policy. */
	const OPTION_FALLBACK_POLICY = 'mycelium_fallback_policy';

	/**
	 * The configured global default model identifier, or '' when none is set.
	 *
	 * @return string
	 */
	public static function get_default_model() {
		if ( ! function_exists( 'get_option' ) ) {
			return '';
		}
		return trim( (string) get_option( self::OPTION_DEFAULT_MODEL, '' ) );
	}

	/**
	 * Whether a global default model is configured.
	 *
	 * @return bool
	 */
	public static function has_default_model() {
		return '' !== self::get_default_model();
	}

	/**
	 * Set (or clear, with an empty string) the global default model identifier.
	 *
	 * @param string $model_id A model identifier, or '' to clear the default.
	 * @return bool Whether the option write succeeded.
	 */
	public static function set_default_model( $model_id ) {
		if ( ! function_exists( 'update_option' ) ) {
			return false;
		}
		$model_id = function_exists( 'sanitize_text_field' )
			? sanitize_text_field( (string) $model_id )
			: trim( (string) $model_id );
		return (bool) update_option( self::OPTION_DEFAULT_MODEL, $model_id );
	}

	/**
	 * The site-level #28 fallback policy (opt-in; default the inert disabled policy).
	 *
	 * The A1 resolution order is untouched by this: fallback is what happens when
	 * the ALREADY-resolved model is unavailable at call time, never a substitute
	 * for resolution. A per-agent override (agent metadata key `fallback`) layers on
	 * top of this via FallbackPolicy::merge_agent_override — that AGENT-CONTRACT
	 * WIRING is a flagged seam (see the B2 PR); this accessor is the site surface.
	 *
	 * @return FallbackPolicy
	 */
	public static function get_fallback_policy() {
		if ( ! function_exists( 'get_option' ) ) {
			return FallbackPolicy::disabled();
		}
		$stored = get_option( self::OPTION_FALLBACK_POLICY, array() );
		return FallbackPolicy::from_array( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Whether the site-level fallback policy is enabled (opt-in).
	 *
	 * @return bool
	 */
	public static function has_fallback_policy() {
		return self::get_fallback_policy()->enabled;
	}

	/**
	 * Persist the site-level fallback policy (its canonical array shape).
	 *
	 * @param FallbackPolicy $policy
	 * @return bool Whether the option write succeeded.
	 */
	public static function set_fallback_policy( FallbackPolicy $policy ) {
		if ( ! function_exists( 'update_option' ) ) {
			return false;
		}
		return (bool) update_option( self::OPTION_FALLBACK_POLICY, $policy->to_array() );
	}
}
