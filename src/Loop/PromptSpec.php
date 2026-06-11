<?php
/**
 * Loop — PromptSpec value object (Stage 7a).
 *
 * The provider-agnostic description of one model call the engine wants made. The
 * engine assembles it once per turn from: the agent's role (system instruction),
 * the injected skill bodies + memory context (prepended to the system text), the
 * objective + running conversation, and the set of ability slugs the model is
 * allowed to call this turn (the resolved scope — the model can ONLY be offered
 * what the agent's scope grants).
 *
 * A ProviderSeam implementation maps this onto its SDK (for WpAiClientProvider:
 * system text -> using_system_instruction(); allowed_abilities -> using_abilities();
 * messages -> the prompt body). The engine never speaks any provider's dialect.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

final class PromptSpec {

	/** @var string The assembled system instruction (role + skills + memory). */
	public $system;

	/** @var array<int,array{role:string,content:string}> The running conversation. */
	public $messages;

	/**
	 * @var string[] Ability slugs the model may call this turn. This is the
	 * agent's resolved scope — the ONLY abilities the model is offered. Out-of-list
	 * calls are a typed denial in the loop; they are never even presented.
	 */
	public $allowed_abilities;

	/**
	 * @param string   $system            Assembled system instruction.
	 * @param array    $messages          Conversation messages ({role, content}).
	 * @param string[] $allowed_abilities Resolved scope (ability slugs).
	 */
	public function __construct( $system, array $messages, array $allowed_abilities ) {
		$this->system            = (string) $system;
		$this->messages          = $messages;
		$this->allowed_abilities = array_values( array_map( 'strval', $allowed_abilities ) );
	}
}
