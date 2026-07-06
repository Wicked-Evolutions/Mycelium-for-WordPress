<?php
/**
 * Loop — ProviderResult value object (Stage 7a).
 *
 * The normalized result of one model call, as the engine consumes it — provider-
 * agnostic on purpose. A ProviderSeam implementation translates whatever its SDK
 * returns into this shape. It carries:
 *
 *   - $text         the assistant's natural-language text for this turn (may be '')
 *   - $tool_calls   ToolCall[] the model requested this turn (empty => the model
 *                   produced a final answer with no further tool use)
 *   - $error        a typed \WP_Error when the provider could not produce a result
 *                   (e.g. the AI Client is unavailable on WP 6.9) — never a fatal
 *
 * `is_error()` and `is_final()` are the two questions the loop asks each turn:
 * an error stops the loop with the typed error recorded; a final result (text,
 * no tool calls) completes it.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

final class ProviderResult {

	/** @var string Assistant text for the turn. */
	public $text;

	/** @var ToolCall[] Tool calls the model requested this turn. */
	public $tool_calls;

	/** @var \WP_Error|null Typed provider error, when the call could not run. */
	public $error;

	/**
	 * @var array|null Token usage for this turn, when the provider surfaces it
	 * (the WordPress AI Client DOES — GenerativeAiResult::getTokenUsage() ->
	 * TokenUsage with prompt/completion/total tokens; verified static against the
	 * cloned SDK). Shape: { prompt_tokens, completion_tokens, total_tokens }. Null
	 * when the provider does not surface usage (e.g. the FakeProvider unless
	 * scripted, or a provider returning TokenUsage(0,0,0)) — in which case a cost
	 * meter falls back to its turns/tool-call PROXY and FLAGS that real cost awaits
	 * a usage-bearing provider.
	 */
	public $usage;

	/**
	 * @var string The model that ACTUALLY served this turn, when the provider
	 * reports it (the WordPress AI Client DOES — GenerativeAiResult::getModelMetadata()
	 * ->getId(); verified static against the cloned SDK). This can DIFFER from the
	 * requested/resolved model under #28 fallback (e.g. OpenRouter server-side
	 * failover via the `models` array), which is why it is captured separately from
	 * the engine's resolved_model. '' when the provider does not surface it (e.g. the
	 * FakeProvider, or a WP_Error result). The engine records it as an additive trace
	 * key when non-empty, honoring the #28 guardrail: "the transcript must always
	 * show the model that actually served the turn."
	 */
	public $served_model;

	/**
	 * @param string         $text         Assistant text.
	 * @param ToolCall[]      $tool_calls   Requested tool calls.
	 * @param \WP_Error|null  $error        Typed error, or null on success.
	 * @param array|null      $usage        { prompt_tokens, completion_tokens,
	 *                                       total_tokens } when surfaced, else null.
	 * @param string          $served_model The model that actually served, when the
	 *                                       provider reports it; '' otherwise.
	 */
	public function __construct( $text = '', array $tool_calls = array(), $error = null, $usage = null, $served_model = '' ) {
		$this->text       = (string) $text;
		$this->tool_calls = array_values( array_filter(
			$tool_calls,
			static function ( $c ) {
				return $c instanceof ToolCall;
			}
		) );
		$this->error        = ( $error instanceof \WP_Error ) ? $error : null;
		$this->usage        = $this->normalize_usage( $usage );
		$this->served_model = (string) $served_model;
	}

	/**
	 * Normalize a usage array to the engine's { prompt_tokens, completion_tokens,
	 * total_tokens } shape, or null. A usage with a zero total is treated as
	 * absent (a provider that returns TokenUsage(0,0,0) surfaced no real signal —
	 * the proxy applies).
	 *
	 * @param mixed $usage
	 * @return array|null
	 */
	private function normalize_usage( $usage ) {
		if ( ! is_array( $usage ) ) {
			return null;
		}
		$prompt     = (int) ( $usage['prompt_tokens'] ?? 0 );
		$completion = (int) ( $usage['completion_tokens'] ?? 0 );
		$total      = (int) ( $usage['total_tokens'] ?? ( $prompt + $completion ) );
		if ( $total <= 0 ) {
			return null; // no real usage signal — the proxy applies.
		}
		return array(
			'prompt_tokens'     => $prompt,
			'completion_tokens' => $completion,
			'total_tokens'      => $total,
		);
	}

	/**
	 * Construct a typed-error result (the provider could not produce output).
	 *
	 * @param string $code    Error code (e.g. mycelium_ai_client_unavailable).
	 * @param string $message Human-readable message.
	 * @param array  $data    Optional error data.
	 * @return self
	 */
	public static function from_error( $code, $message, array $data = array() ) {
		return new self( '', array(), new \WP_Error( $code, $message, $data ) );
	}

	/** @return bool Whether this result is a typed provider error. */
	public function is_error() {
		return null !== $this->error;
	}

	/**
	 * Whether this result is final — the model produced an answer and requested
	 * no further tool calls. An error is never final (the loop ends on the error).
	 *
	 * @return bool
	 */
	public function is_final() {
		return ! $this->is_error() && empty( $this->tool_calls );
	}
}
