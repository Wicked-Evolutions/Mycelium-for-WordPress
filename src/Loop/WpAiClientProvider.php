<?php
/**
 * Loop — WpAiClientProvider: the real model call over the WordPress AI Client.
 *
 * A THIN adapter over the WordPress AI Client's fluent prompt API. It is compiled
 * against the documented surface of the WordPress/wp-ai-client transition package
 * (which mirrors core's WordPress 7.0 wp_ai_client_prompt()), and is GATED on
 * function_exists('wp_ai_client_prompt'): on WordPress 6.9, where the AI Client is
 * absent, it reports is_available() === false and generate() returns a typed
 * `mycelium_ai_client_unavailable` error — never a fatal.
 *
 * ── The API this maps onto (verified statically against the clone) ─────────────
 *   wp_ai_client_prompt( $prompt = null )                         functions.php:34
 *       -> Prompt_Builder (Builders/Prompt_Builder.php)
 *   ->using_system_instruction( string )                          (magic __call)
 *   ->using_abilities( WP_Ability|string ... )    includes/Builders/Prompt_Builder.php:149
 *       converts each ability to a FunctionDeclaration (wpab__ prefix) — this is
 *       how the resolved scope is OFFERED to the model.
 *   ->with_history( Message ... ) / with_text( string )           (magic __call)
 *   ->generate_text_result() : GenerativeAiResult                 (magic __call)
 *       result->getCandidates()[0]->getMessage() : Message
 *       message->getParts() : MessagePart[]
 *           part->getText() : ?string
 *           part->getFunctionCall() : ?FunctionCall
 *               call->getId() / ->getName() / ->getArgs()
 *
 * The model's requested function name carries the `wpab__` prefix the resolver
 * uses; we translate it back to an ability slug for the engine. We do NOT use the
 * SDK's Ability_Function_Resolver to EXECUTE — tool dispatch (scope check +
 * wp_get_ability()->execute()) is the engine's job, so observability fires through
 * the kernel ActivityListener and the scope gate is never bypassed. The resolver's
 * name<->slug mapping is the only piece we mirror.
 *
 * ── Resolver verification (the brief's open item) — VERIFIED STATIC ────────────
 * Ability_Function_Resolver::execute_ability() DOES execute through
 * $ability->execute( $args ) at includes/Builders/Helpers/Ability_Function_Resolver.php:139,
 * after wp_get_ability( $ability_name ) at :125 and an allowed-list check at :114.
 * So had we used the SDK resolver, the inside-door observability would fire for
 * free. We dispatch ourselves for the same reason AND to own the scope gate; the
 * execute path is identical ($ability->execute()), so observability fires either
 * way. (Verified against the cloned wp-ai-client; no WordPress 7.0 runtime in this
 * lane — the live wiring is exercised when WordPress 7.0 ships.)
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

use WickedEvolutions\Mycelium\Settings\FallbackPolicy;
use WickedEvolutions\Mycelium\Settings\ModelSettings;
use WickedEvolutions\Mycelium\Providers\ModelCatalog;

defined( 'ABSPATH' ) || exit;

final class WpAiClientProvider implements ProviderSeam {

	/** The function-name prefix the AI Client uses for ability calls. */
	const ABILITY_FN_PREFIX = 'wpab__';

	/**
	 * The SDK ModelConfig class — the ONLY builder surface that carries an
	 * OpenRouter-native `models` fallback array into the request body, via a custom
	 * option (verified static against php-ai-client: setCustomOption() is passed
	 * straight through to the request params in
	 * AbstractOpenAiCompatibleTextGenerationModel::prepareGenerationConfigParams,
	 * so customOptions['models'] => request body `models`). Referenced by string so
	 * this file never hard-depends on the SDK (absent on WordPress 6.9 / in tests).
	 */
	const MODEL_CONFIG_CLASS = '\\WordPress\\AiClient\\Providers\\Models\\DTO\\ModelConfig';

	/** Provider ids that support the OpenRouter-native `models` fallback array. */
	const OPENROUTER_PROVIDER_ID = 'openrouter';

	/** @var string Reported model id. */
	private $model_id;

	/** @var FallbackPolicy|null The #28 fallback policy, when fallback is wired. */
	private $fallback;

	/** @var ModelCatalog|null Capability data for the fallback guardrails. */
	private $catalog;

	/**
	 * @param string             $model_id Optional model id label (informational
	 *                                     only; the AI Client selects a
	 *                                     provider/model from capability).
	 * @param FallbackPolicy|null $fallback The #28 fallback policy. When null (the
	 *                                     default), NO fallback arrangement is made
	 *                                     and the provider behaves exactly as before.
	 * @param ModelCatalog|null   $catalog  Capability data the fallback guardrails
	 *                                     read (tool floor, free->paid). When null,
	 *                                     no fallback `models` array is set (mechanic
	 *                                     (a) is inert without capability data).
	 */
	public function __construct( $model_id = 'wp-ai-client', $fallback = null, $catalog = null ) {
		$this->model_id = (string) $model_id;
		$this->fallback = ( $fallback instanceof FallbackPolicy ) ? $fallback : null;
		$this->catalog  = ( $catalog instanceof ModelCatalog ) ? $catalog : null;
	}

	/**
	 * The production provider, wired with the site-level #28 fallback policy, the
	 * optional per-agent CANDIDATE override, and the live model catalog. Fallback is
	 * OFF by default (opt-in), so this adds ZERO behavior when unconfigured:
	 * fallback_models() short-circuits before touching the catalog when the merged
	 * policy is disabled — no registry/transient hit.
	 *
	 * @param string $model_id
	 * @param array|null $agent_metadata Agent metadata; `fallback.candidates` is
	 *                                   merged when present.
	 *                                   Agent metadata cannot enable fallback or
	 *                                   relax allow_free_to_paid.
	 * @return self
	 */
	public static function from_site_settings( $model_id = 'wp-ai-client', $agent_metadata = null ) {
		$policy = ModelSettings::get_fallback_policy();
		if ( is_array( $agent_metadata ) && array_key_exists( 'fallback', $agent_metadata ) ) {
			$agent_fallback = is_array( $agent_metadata['fallback'] ) ? $agent_metadata['fallback'] : array();
			$override       = array();
			if ( isset( $agent_fallback['candidates'] ) && is_array( $agent_fallback['candidates'] ) ) {
				$override['candidates'] = $agent_fallback['candidates'];
			}
			$policy = FallbackPolicy::merge_agent_override( $policy, $override );
		}
		return new self( $model_id, $policy, new ModelCatalog() );
	}

	/**
	 * Available only when the WordPress AI Client prompt API is present.
	 *
	 * @return bool
	 */
	public function is_available() {
		return function_exists( 'wp_ai_client_prompt' );
	}

	/**
	 * Run one model call through the AI Client, returning the engine's shape.
	 *
	 * @param PromptSpec $spec
	 * @return ProviderResult
	 */
	public function generate( PromptSpec $spec ) {
		if ( ! $this->is_available() ) {
			return ProviderResult::from_error(
				'mycelium_ai_client_unavailable',
				'The WordPress AI Client (wp_ai_client_prompt) is not available on this site. It ships with WordPress 7.0.',
				array( 'status' => 503 )
			);
		}

		try {
			$builder = wp_ai_client_prompt();

			// Wire the RESOLVED model (the engine chose it: per-agent model, else the
			// global default — never a silent auto-select) into the builder as a model
			// PREFERENCE. using_model_preference() accepts a plain model-id string
			// (verified against the cloned SDK: PromptBuilder::usingModelPreference(
			// ...$preferredModels) takes string ids, and throws on an EMPTY arg — so we
			// only call it with a non-empty model). A real call always carries a model
			// (the engine hard-errors before reaching here when none is configured);
			// the guard is belt-and-braces.
			if ( '' !== (string) $spec->model ) {
				$builder = $builder->using_model_preference( $spec->model );
			}

			if ( '' !== $spec->system ) {
				$builder = $builder->using_system_instruction( $spec->system );
			}

			// Offer ONLY the resolved scope to the model. using_abilities accepts
			// ability-name strings and resolves them to FunctionDeclarations.
			if ( ! empty( $spec->allowed_abilities ) ) {
				$builder = $builder->using_abilities( ...$spec->allowed_abilities );
			}

			// Flatten the running conversation into the prompt text. The transition
			// SDK's with_text accumulates user content; richer multi-part history is
			// a later refinement (the engine's message shape already supports it).
			$builder = $builder->with_text( $this->flatten_messages( $spec->messages ) );

			// #28 mechanic (a) — OpenRouter-native server-side failover. When the
			// resolved model is an OpenRouter model and a fallback list is configured
			// (guardrail-filtered), pass the ordered `models` array as a custom option:
			// the OpenAI-compatible base serializes any custom option straight into
			// the request body, so `models` reaches OpenRouter, which fails over
			// server-side in ONE request. Zero engine change; scoped to OpenRouter.
			$fallback_models = $this->fallback_models( $spec );
			if ( count( $fallback_models ) > 1 && class_exists( self::MODEL_CONFIG_CLASS ) ) {
				$config_class = self::MODEL_CONFIG_CLASS;
				$config       = new $config_class();
				$config->setCustomOption( 'models', $fallback_models );
				$builder = $builder->using_model_config( $config );
			}

			$result = $builder->generate_text_result();
		} catch ( \Throwable $e ) {
			// Any SDK-side failure becomes a typed error — never a fatal escaping
			// the engine (conservative: a provider fault stops the run, recorded).
			return ProviderResult::from_error(
				'mycelium_ai_client_error',
				$e->getMessage(),
				array( 'status' => 502 )
			);
		}

		return $this->translate_result( $result );
	}

	/** @return string */
	public function model_id() {
		return $this->model_id;
	}

	/**
	 * Translate a GenerativeAiResult into the engine's ProviderResult.
	 *
	 * Reads the first candidate's message parts: text parts concatenate into the
	 * turn text; function-call parts become ToolCalls (name un-prefixed to the
	 * ability slug). Defensive against the result being absent or malformed — a
	 * shape we cannot read becomes a typed error, not a fatal.
	 *
	 * @param mixed $result A WordPress\AiClient\Results\DTO\GenerativeAiResult.
	 * @return ProviderResult
	 */
	private function translate_result( $result ) {
		// The WP 7.0 glue returns a WP_Error (e.g. code `prompt_client_error`,
		// message "Unauthorized (401) …") instead of throwing — observed live on
		// the A2 run. Pass its code/message/data through VERBATIM: collapsing it
		// to the generic empty-result error below masked a real provider failure
		// behind "returned no readable result" (the A2 diagnosability finding).
		if ( is_wp_error( $result ) ) {
			return new ProviderResult( '', array(), $result );
		}

		if ( ! is_object( $result ) || ! method_exists( $result, 'getCandidates' ) ) {
			return ProviderResult::from_error(
				'mycelium_ai_client_empty',
				'The AI Client returned no readable result.',
				array( 'status' => 502 )
			);
		}

		$served = $this->served_model_of( $result );

		$candidates = $result->getCandidates();
		if ( empty( $candidates ) ) {
			return ProviderResult::from_error(
				'mycelium_ai_client_empty',
				'The AI Client returned no candidates.',
				array( 'status' => 502 )
			);
		}

		$message = $candidates[0]->getMessage();
		$parts   = is_object( $message ) && method_exists( $message, 'getParts' ) ? $message->getParts() : array();

		$text       = '';
		$tool_calls = array();

		foreach ( $parts as $part ) {
			if ( ! is_object( $part ) ) {
				continue;
			}

			if ( method_exists( $part, 'getText' ) ) {
				$t = $part->getText();
				if ( is_string( $t ) && '' !== $t ) {
					$text .= ( '' === $text ? '' : "\n" ) . $t;
				}
			}

			if ( method_exists( $part, 'getFunctionCall' ) ) {
				$fc = $part->getFunctionCall();
				if ( is_object( $fc ) && method_exists( $fc, 'getName' ) ) {
					$slug = $this->function_name_to_ability( (string) $fc->getName() );
					$args = method_exists( $fc, 'getArgs' ) ? (array) $fc->getArgs() : array();
					$id   = method_exists( $fc, 'getId' ) ? (string) $fc->getId() : '';
					$tool_calls[] = new ToolCall( $slug, $args, $id );
				}
			}
		}

		return new ProviderResult( $text, $tool_calls, null, $this->usage_of( $result ), $served );
	}

	/**
	 * The model that ACTUALLY served, when the SDK result reports it.
	 *
	 * VERIFIED-STATIC: GenerativeAiResult::getModelMetadata() (php-ai-client
	 * src/Results/DTO/GenerativeAiResult.php:162) returns a ModelMetadata whose
	 * getId() (ModelMetadata.php:93) is the model the result is attributed to. The
	 * engine records this separately from the resolved model so a #28 fallback (the
	 * served model differing from the requested one) is visible in the transcript.
	 *
	 * FLAG (needs live verification): whether getModelMetadata()->getId() reflects
	 * OpenRouter's server-side FAILOVER model (mechanic (a)) — i.e. the model
	 * OpenRouter's response `model` field names when it fails over — depends on how
	 * the OpenRouter adapter builds ModelMetadata from the response. The adapter is
	 * not in this lane's vendor, so this captures the SDK's best available signal;
	 * the failover-attribution fidelity is confirmed on a WordPress 7.0 live run.
	 *
	 * @param mixed $result A GenerativeAiResult.
	 * @return string The served model id, or '' when not surfaced.
	 */
	private function served_model_of( $result ) {
		if ( ! is_object( $result ) || ! method_exists( $result, 'getModelMetadata' ) ) {
			return '';
		}
		$meta = $result->getModelMetadata();
		if ( ! is_object( $meta ) || ! method_exists( $meta, 'getId' ) ) {
			return '';
		}
		return (string) $meta->getId();
	}

	/**
	 * The guardrail-filtered ordered fallback list for a run, or [] when mechanic
	 * (a) does not apply. Applies ONLY when: a fallback policy + a catalog are wired,
	 * the policy is enabled, the resolved model is an OpenRouter model (per the
	 * catalog), and — after the FallbackPolicy guardrails (tool floor, free->paid) —
	 * more than one candidate survives. Absent any of these, [] => no `models` array
	 * is set and the provider behaves exactly as before.
	 *
	 * The guardrails themselves (tool-capability floor when abilities are attached;
	 * no silent free->paid) are enforced inside FallbackPolicy::candidate_models();
	 * this method only supplies it the run's shape (resolved model, tools-attached?)
	 * and the capability data.
	 *
	 * @param PromptSpec $spec
	 * @return string[] Ordered model ids (resolved first), or [].
	 */
	private function fallback_models( PromptSpec $spec ) {
		if ( null === $this->fallback || null === $this->catalog || ! $this->fallback->enabled ) {
			return array();
		}

		$resolved = (string) $spec->model;
		if ( '' === $resolved ) {
			return array();
		}

		$catalog = $this->catalog->get();

		// Mechanic (a) is OpenRouter-only (the `models` array is an OpenRouter API
		// feature). When the catalog cannot confirm the resolved model is an
		// OpenRouter model, make no fallback arrangement.
		if ( self::OPENROUTER_PROVIDER_ID !== $catalog->provider_for( $resolved ) ) {
			return array();
		}

		$requires_tools = ! empty( $spec->allowed_abilities );

		return $this->fallback->candidate_models( $resolved, $requires_tools, $catalog );
	}

	/**
	 * Read token usage off the result, when the SDK surfaces it.
	 *
	 * VERIFIED-STATIC: GenerativeAiResult::getTokenUsage() (php-ai-client
	 * src/Results/DTO/GenerativeAiResult.php:138) returns a TokenUsage with
	 * getPromptTokens()/getCompletionTokens()/getTotalTokens() (TokenUsage.php:80/92/104).
	 * The engine's ProviderResult mirrors that to { prompt_tokens,
	 * completion_tokens, total_tokens }, so a cost meter can read REAL tokens. A
	 * result without usage (or a TokenUsage of 0,0,0 from a provider that omitted
	 * it) yields null — the meter then applies its turns/tool-call proxy.
	 *
	 * @param mixed $result A GenerativeAiResult.
	 * @return array|null
	 */
	private function usage_of( $result ) {
		if ( ! is_object( $result ) || ! method_exists( $result, 'getTokenUsage' ) ) {
			return null;
		}
		$usage = $result->getTokenUsage();
		if ( ! is_object( $usage ) || ! method_exists( $usage, 'getTotalTokens' ) ) {
			return null;
		}
		return array(
			'prompt_tokens'     => method_exists( $usage, 'getPromptTokens' ) ? (int) $usage->getPromptTokens() : 0,
			'completion_tokens' => method_exists( $usage, 'getCompletionTokens' ) ? (int) $usage->getCompletionTokens() : 0,
			'total_tokens'      => (int) $usage->getTotalTokens(),
		);
	}

	/**
	 * Concatenate the conversation into a single prompt string.
	 *
	 * @param array $messages [{role, content}, ...]
	 * @return string
	 */
	private function flatten_messages( array $messages ) {
		$lines = array();
		foreach ( $messages as $m ) {
			$role    = isset( $m['role'] ) ? (string) $m['role'] : 'user';
			$content = isset( $m['content'] ) ? (string) $m['content'] : '';
			$lines[] = $role . ': ' . $content;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Strip the AI Client's wpab__ function-name prefix back to the ability slug.
	 *
	 * The resolver maps a slug `a/b` to `wpab__a__b` (double-underscore segments).
	 * This is the inverse the engine needs to scope-check and dispatch the call.
	 *
	 * @param string $function_name e.g. wpab__content__list.
	 * @return string Ability slug e.g. content/list.
	 */
	private function function_name_to_ability( $function_name ) {
		if ( 0 !== strpos( $function_name, self::ABILITY_FN_PREFIX ) ) {
			return $function_name;
		}
		$body = substr( $function_name, strlen( self::ABILITY_FN_PREFIX ) );
		return str_replace( '__', '/', $body );
	}
}
