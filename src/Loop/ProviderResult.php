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
	 * @param string         $text       Assistant text.
	 * @param ToolCall[]      $tool_calls Requested tool calls.
	 * @param \WP_Error|null  $error      Typed error, or null on success.
	 */
	public function __construct( $text = '', array $tool_calls = array(), $error = null ) {
		$this->text       = (string) $text;
		$this->tool_calls = array_values( array_filter(
			$tool_calls,
			static function ( $c ) {
				return $c instanceof ToolCall;
			}
		) );
		$this->error = ( $error instanceof \WP_Error ) ? $error : null;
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
