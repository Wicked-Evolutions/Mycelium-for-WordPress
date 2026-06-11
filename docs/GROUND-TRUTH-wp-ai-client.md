# Ground Truth — the WordPress AI Client surface the TurnEngine compiles against

> Stage 7a (Arc 3, issue #19) deliverable. Verified statically against shallow
> read-only clones of `WordPress/wp-ai-client` and `WordPress/php-ai-client`
> (cloned 2026-06-11 to `~/dev/scratch/mycelium-stage7/`). **No WordPress 7.0
> runtime exists in this lane** — every claim below carries a file:line citation
> into the cloned source, and the live wiring is exercised when WordPress 7.0
> ships. State label on each claim: VERIFIED-STATIC (read from source) unless
> marked otherwise.

## The entry point — `wp_ai_client_prompt()`

VERIFIED-STATIC. `wp-ai-client/functions.php:34` defines the global helper. It is
guarded by `function_exists()` (`functions.php:22`) and the package mirrors core's
WordPress 7.0 `wp_ai_client_prompt()` (the function the AI Client ships natively in
7.0). On WordPress 6.9 the function is absent — which is exactly why
`WpAiClientProvider` is gated on `function_exists('wp_ai_client_prompt')` and
degrades to a typed `mycelium_ai_client_unavailable` error rather than fatalling.

`wp_ai_client_prompt( $prompt = null )` returns a `Prompt_Builder_With_WP_Error`
(`functions.php:35`), a `Prompt_Builder` subclass that returns `WP_Error` on
failure instead of throwing.

## The fluent builder — `Prompt_Builder`

VERIFIED-STATIC. `wp-ai-client/includes/Builders/Prompt_Builder.php`. The WordPress
flavour wraps the agnostic `php-ai-client` `PromptBuilder` (`Prompt_Builder.php:117`)
and proxies snake_case methods to the SDK's camelCase via `__call`
(`Prompt_Builder.php:191`, `snake_to_camel_case` at `:286`). The methods the
TurnEngine's `WpAiClientProvider` uses:

| Method | Source | Purpose |
|---|---|---|
| `using_system_instruction( string )` | `__call` proxy (`:53` docblock) | the assembled role+skills+memory system text |
| `using_abilities( WP_Ability\|string ... )` | `Prompt_Builder.php:149` | offers the resolved scope to the model |
| `with_text( string )` | `__call` proxy (`:44` docblock) | the running conversation |
| `with_history( Message ... )` | `__call` proxy (`:48` docblock) | richer multi-part history (later refinement) |
| `using_function_response( FunctionResponse )` | `__call` proxy (`:46` docblock) | feed a tool result back |
| `generate_text_result()` | `__call` proxy (`:80` docblock) | run the call → `GenerativeAiResult` |

`using_abilities()` (`Prompt_Builder.php:149-176`) converts each `WP_Ability` (or
ability-name string, resolved via `wp_get_ability()` at `:154`) into a
`FunctionDeclaration` named with the `wpab__` prefix (`:161`), passing the
ability's input schema (`:162`). This is HOW the agent's resolved scope is offered
to the model — and the only abilities the model can call are the ones passed here.

A `wp_ai_client_prevent_prompt` filter (`Prompt_Builder.php:202`) can veto any
generation call — an extension seam worth noting for a future approval/guard
integration (NOT wired in 7a).

## The result shape — `GenerativeAiResult` → `Message` → `MessagePart`

VERIFIED-STATIC. The engine reads the first candidate's message parts:

- `GenerativeAiResult::getCandidates()` — `php-ai-client` result DTO (`getCandidates` at result `:128`).
- `Candidate::getMessage(): Message` (`php-ai-client/.../Candidate.php:67`); `getFinishReason()` at `:79`.
- `Message::getParts(): MessagePart[]` (`php-ai-client/.../Messages/DTO/Message.php:77`); `getRole()` at `:65`.
- `MessagePart::getText(): ?string` (`MessagePart.php:167`).
- `MessagePart::getFunctionCall(): ?FunctionCall` (`MessagePart.php:191`).
- `FunctionCall::getId()` / `getName()` / `getArgs()` (`FunctionCall.php:70/82/94`).

Text parts concatenate into the turn text; function-call parts become the engine's
`ToolCall`s, with the `wpab__` prefix stripped back to the ability slug.

### The `wpab__` name ↔ slug mapping

VERIFIED-STATIC. `Ability_Function_Resolver`:
- prefix constant `ABILITY_PREFIX = 'wpab__'` (`Helpers/Ability_Function_Resolver.php:35`).
- `ability_name_to_function_name`: `wpab__ . str_replace('/', '__', $slug)` (`:218`) — `tec/create_event` → `wpab__tec__create_event`.
- `function_name_to_ability_name`: strip prefix, `str_replace('__', '/', …)` (`:235`).

`WpAiClientProvider::function_name_to_ability()` mirrors `:235` byte-for-byte.

## The open verification item — does the resolver execute through `$ability->execute()`?

**ANSWERED: YES. State label: VERIFIED-STATIC.**

`Ability_Function_Resolver::execute_ability()`
(`wp-ai-client/includes/Builders/Helpers/Ability_Function_Resolver.php:97-158`)
executes a requested ability THROUGH the registry:

1. allowed-list check (`:114`) — the resolver only runs abilities passed to its
   constructor (`:54`); an out-of-list call returns an `ability_not_allowed`
   `FunctionResponse` (`:115-122`), never executed.
2. `$ability = wp_get_ability( $ability_name )` (`:125`) — the registry lookup.
3. `$result = $ability->execute( $args )` (`:139`) — **the registry execute path.**

So had Mycelium delegated tool execution to the SDK resolver, the kernel
`ActivityListener` (which sits on `wp_before_execute_ability` /
`wp_after_execute_ability`, fired inside `WP_Ability::execute()`) would capture
the execution at the inside door for free.

### Why the TurnEngine dispatches itself anyway

The engine does NOT use `Ability_Function_Resolver` to execute. It owns dispatch
because:

1. **The scope gate is ours.** The resolver's allowed-list is a flat slug set; the
   agent's scope is `Agent::resolve_scope()` (deny-wins, category wildcards). The
   engine must enforce its own resolved scope and record a typed denial for an
   out-of-scope call — a richer contract than the resolver's allowed-list.
2. **The approval gate is ours.** 7a's deny-writes-default posture sits between
   the scope check and execution. The resolver has no such gate.
3. **The execute path is identical.** The engine calls
   `wp_get_ability( $slug )->execute( $args )` — the SAME `:139` path — so the
   inside-door observability fires either way. Owning dispatch costs no
   observability and gains the scope + approval gates.

This is consistent with the resolved fact from Abilities for AI exploration #119
(no execution bypass: REST, MCP, and AI-Client paths all funnel through
`WP_Ability::execute()`), recorded in the kernel `ActivityListener` docblock.
