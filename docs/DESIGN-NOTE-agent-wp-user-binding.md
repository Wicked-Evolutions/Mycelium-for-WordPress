# Design Note — Agent ↔ WordPress-user binding

> Stage 6 (issue #17) deliverable. **Analysis only — no decision is encoded.** J
> reads this and decides; Arc 3 (the Agentic Operations Layer) would implement
> whatever is chosen. Nothing in this note is wired into runtime in this lane.

## What exists today (Stage 6, this lane)

An Agent is a stored asset (doc_type `agent` over the existing `kl_documents`
table). Its contract carries an OPTIONAL field:

```
wp_user_binding   OPTIONAL WordPress user ID
```

In this lane the field is parsed, stored, round-tripped, and exported — and
nothing else. It is **not** consulted by any code path. `Agent::resolve_scope()`
computes the ability scope from `allowed_abilities` minus `denied_abilities`
against the live registry; it never reads `wp_user_binding`. There is no runtime
enforcement of agent scope at all in this lane (the brief is explicit: Arc 3
wires the resolved set into the loop).

So today, when an AI client executes an ability, the actor is whatever WordPress
user the request authenticated as — the MCP bearer token's user (the Abilities
MCP Adapter's OAuth subject) or the logged-in admin operating the cockpit. The
agent definition is advisory metadata, not an identity.

## The question

Should each Agent be bound to a **dedicated WordPress user account**, so that
when the agent acts, it acts *as* that user — with that user's role/capabilities
as a hard floor and that user's authorship on everything it creates?

This is the ledger research item. Below is the analysis of the dedicated-user
model, how it composes with the permission architecture, what Arc 3 would
enforce, and the risks.

## The dedicated-WordPress-user model

One WordPress user per agent (e.g. a user `agent-publisher` with role
`editor`, a user `agent-maintainer` with a custom role carrying
`manage_options` but not `delete_plugins`, etc.). `wp_user_binding` stores that
user's ID. When the agent runs, the request is executed in that user's context
(`wp_set_current_user( $binding )` for the duration of the agent's turn, or the
MCP token is minted for that user).

### What it buys

1. **A capability floor via WordPress's own role system.** Mycelium's permission
   model has three layers, and WordPress capabilities are the base truth
   (Principle 5): the kernel Registrar emits a `permission_callback` of
   `current_user_can( $capability )` on every ability, and the Slot 5
   PermissionStore layers operator opt-in on top. A dedicated user with a chosen
   role means the agent **cannot exceed that role's capabilities no matter what
   its `allowed_abilities` say** — `allowed_abilities: [*]` resolves to the full
   registry, but every ability still re-checks `current_user_can()` against the
   bound user. The role is a hard ceiling under the agent's declared scope. This
   composes cleanly with Principle 5: the agent scope (allowed minus denied) is a
   *narrowing* layer; the WordPress role is the *floor that scope cannot lift*.

2. **Attribution via authorship.** Posts, media, revisions, and the
   `kl_documents` / `kl_activity` rows already carry `author_id`
   (`get_current_user_id()`). A bound user means everything an agent does is
   attributable to *that agent's user* in the standard WordPress audit surfaces
   (post author column, revision history, the activity log) with zero new
   plumbing — the existing author trail becomes a per-agent trail for free.

3. **Revocation and isolation are WordPress-native.** Disabling an agent is
   disabling (or deleting) its user. Locking an agent out of a capability is a
   role edit. No new ACL system; the operator manages agents with the user tools
   they already know.

### How it composes with the three permission layers

| Layer | Source | Role in the bound-user model |
|---|---|---|
| WordPress capability (base) | the bound user's role | hard ceiling — agent can never exceed it |
| Slot 5 PermissionStore (operator opt-in) | `mycelium_permissions` option | per-module read/write/delete the operator allows |
| Agent scope (this lane) | `allowed_abilities` − `denied_abilities` | the agent's *intended* surface, resolved vs the registry |

The three are **intersecting constraints**, deny-biased: an ability is
executable iff the bound user can do it AND the PermissionStore allows the
module/op AND the agent's resolved scope includes it. The bound user adds the
first column without changing the other two — additive, not a rewrite.

### What Arc 3 would enforce (if this model is chosen)

- At the start of an agent turn, switch the actor to `wp_user_binding` (or mint
  the MCP token for that user), so `current_user_can()` checks resolve against
  the agent's role.
- Gate each tool call by the agent's `resolved_scope` (already computed in this
  lane and stored in metadata) *in addition to* the existing cap + store checks.
- Apply `approval_policy` (auto / ask-on-write / ask-on-destructive / read-only)
  as the human-in-the-loop pause — orthogonal to identity, but the bound user's
  role determines what "write"/"destructive" can even reach.
- Enforce `budget` (max_turns / max_cost), the placeholder fields stored now.

## Alternatives (for completeness — not advocated)

- **No binding (status quo).** The agent acts as the authenticated request user.
  Simplest; attribution is to the human/token, not the agent; the agent scope is
  the only agent-specific constraint. Capability floor is whatever the request
  user has.
- **One shared "agent" service user for all agents.** Single user, role-floored,
  but attribution collapses (every agent looks the same in the author trail) and
  isolation is lost (revoking one agent's access means editing the shared role).
- **Virtual identity (no WP user).** Store the agent's capability set as data and
  enforce it purely in Arc 3 without a backing user. Keeps the user table clean,
  but forgoes the free authorship trail and re-implements a capability floor that
  WordPress already provides — friction against Principle 5 (WP capability as base
  truth).

## Risks and open questions (for J)

1. **User-table growth / multisite.** A user per agent per site (or network
   user?) — on multisite, is the binding a network user or a per-site user? The
   PermissionStore is already multisite-aware (network option); the binding model
   needs the same decision. `wp_user_binding` is a bare int today, topology-blind.
2. **Role authoring burden.** The capability-floor benefit only materializes if
   each agent's user has a *correctly scoped role*. Shipping the 5 bundled agents
   with sensible roles means authoring 5 roles (or reusing core roles:
   Diagnostician → a read-only role, Publisher → `editor`, etc.). Mismatched role
   vs `allowed_abilities` is a footgun (an agent that "should" reach an ability
   its role forbids fails silently at `current_user_can()`).
3. **Token/identity surface.** Switching the current user mid-request, or minting
   per-agent MCP tokens, is security-sensitive and must not weaken the adapter's
   OAuth boundary (Principle 3 — the adapter projects the registry inside its own
   security boundary). Any binding mechanism is an Arc 3 design that the adapter
   security review must cover.
4. **Bundled agents have no binding today.** The 5 seeded agents ship with
   `wp_user_binding` absent (the field is optional and unset). If the model is
   adopted, seeding would need to create-or-find the 5 users on activation — an
   activation-seam change with multisite implications (per the existing
   `wp_initialize_site` seed path).
5. **Attribution honesty.** A bound user makes the activity log read "agent-X did
   this," which is good for audit but must not obscure *which human* directed the
   agent. The session/boundary tables (`kl_sessions`, `kl_boundary`) already
   capture the connecting principal; the binding model should keep the human
   directive traceable alongside the agent attribution.

## Summary

The dedicated-WP-user-per-agent model composes cleanly with the existing
three-layer permission architecture (it adds a capability floor as an
intersecting constraint, never a replacement — consistent with Principle 5) and
gives per-agent attribution and WordPress-native revocation for free. Its costs
are user-table/multisite topology decisions, role-authoring discipline, and an
Arc 3 identity-switch mechanism that the adapter security boundary must vet. The
`wp_user_binding` field exists in the Stage 6 contract as an optional, inert
placeholder so this choice can be made later without a contract change. No choice
is made here.
