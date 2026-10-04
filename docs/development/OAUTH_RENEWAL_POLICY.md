# OAuth renewal and authorization-expiry policy

**Status:** Approved shared contract. The reviewed paired candidates passed real
Studio browser, bridge, natural-renewal, and restart acceptance; a desktop
Codex connection reload and tool call remain separate acceptance evidence. No
candidate is merged, live-deployed, or released.
**Scope:** Mycelium issue [#107](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/107), coordinated by [#106](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/106), with Abilities MCP issue [#120](https://github.com/Wicked-Evolutions/abilities-mcp/issues/120).
**Baseline:** `c8bb35cef6f4fe7e093dc0bfbede9aaa3a344756`.
**Implementation candidate:** Mycelium [PR #108](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/pull/108), server commit `a8da3891ba344ac9dba0ba224b3595a4c4553200`; Abilities MCP [PR #121](https://github.com/Wicked-Evolutions/abilities-mcp/pull/121), bridge commit `65d1c1e58cacb7463eb0a09e324d79fbb0962450`.
**Review and integration evidence:** Independent source reviews accepted the implemented contract. The retained [OAuth renewal integration harness](../../tests/Integration/OAuthRenewal/README.md) records final combined evidence; it does not authorize merge or deployment.

This document preserves the approved design contract and implementation boundary for the candidate above. It describes the shared server/client behavior that lets Mycelium state the policy and lets the bridge renew safely. It preserves the existing OAuth endpoints, fields, scopes, consent, role narrowing, replay protection, and redaction; it is not a security approval or release authorization.

The local [Studio OAuth acceptance procedure](STUDIO_OAUTH_ACCEPTANCE.md)
describes the isolated development setup and the distinction between bridge
evidence and a tool call through a reloaded Codex connection.

## Approved contract from the pre-implementation gate

The pre-implementation gate approved this direction before either repository changed OAuth persistence, token responses, discovery metadata, or the Connected Bridges UI:

1. Mycelium is authoritative for access-token life, refresh-token timeout, and any fixed authorization deadline.
2. The default policy is a 24-hour access credential, automatic renewal, and a 90-day refresh-token timeout after the latest successful exchange. It does **not** schedule routine human reauthorization.
3. A fixed deadline is optional. It is captured once at new authorization, survives every rotation, and caps every derived access and refresh expiry. Existing grants retain a `NULL` deadline: they are neither revived, extended, nor retrospectively shortened.
4. The bridge must consume the server's effective values and persist an accepted credential generation regardless of `sliding_renewal`. It cannot use a local default to extend server authority.

The terminology below follows the active work-in-progress [draft-ietf-oauth-refresh-token-expiration-03](https://datatracker.ietf.org/doc/html/draft-ietf-oauth-refresh-token-expiration-03), not a finalized RFC. The draft calls the refresh-token “use it before this time” value `refresh_token_timeout`, and the fixed user-authorization value `authorization_expires_in`. Those fields use seconds from the token response generation time. `refresh_token_timeout` cannot exceed `authorization_expires_in` when both are present.

## User-facing policy

| User-facing setting | Default | Meaning | Candidate behavior |
|---|---:|---|---|
| **Access credential lifetime** | 24 hours | How long a bearer access credential can make ordinary requests. | Existing server default. It should be renewed silently; it is not a request to log in every 24 hours. |
| **Renew automatically until** | 90 days without a successful renewal | The latest refresh credential expires if the client does not exchange it during this window. A successful exchange creates the next credential with a new window. | Existing rolling lifetime behavior, made explicit and returned authoritatively. |
| **Ask me to authorize again** | Never scheduled | Optional fixed deadline for the original authorization, with 7, 30, 90, or custom-day choices. | New behavior. A configured deadline applies only to a new authorization and is preserved through rotation. |

“No scheduled reauthorization” does not promise permanent access. A human reconnect is still required if the current refresh credential expires, is revoked, or an exchange fails. “Automatic renewal working” is a status earned only after an observed successful refresh exchange; successful login or an ordinary call is **not** that evidence.

The existing 24-hour MCP session inactivity setting and the consent-silence policy are separate. Neither must be presented as the OAuth token duration or as a reason for ordinary daily reauthorization.

## Operator workflow and local development

The current operator UI is **Mycelium → AI Connections → Clients →
Authorization policy**. Access lifetime and refresh-token timeout use numeric
seconds; the optional fixed authorization deadline uses days. The form supplies
common duration choices and accepts a valid custom value. The server owns the
effective values. Abilities MCP reads the values returned by the token endpoint
and cannot extend them locally.

For Studio development, create a separate `wordpress-dev` MCP connection with
a private Studio-only configuration and a new OAuth authorization. Keep the
normal `wordpress` connection, configuration, and Keychain identity intact. A
candidate is identified by its reviewed source commit and verified entrypoint
and lockfile hashes, not by its displayed package version.

To test a new bridge candidate, stop only `wordpress-dev`, create a fresh
immutable local copy from the reviewed commit, record its hashes, update only
the development connection, and restart it before retesting. To test a new
Mycelium candidate, take a recoverable Studio backup and change only the Studio
plugin candidate after server review. Promotion to the normal connection,
merge, package, and release each need separate authority and evidence.

## Shared token and discovery contract

No existing token response field, endpoint, route, scope, or discovery field changes meaning. The new fields are additive, use the exact draft names, and are ignored by older clients.

### Authorization-server metadata

The implementation candidate adds this field to the existing authorization-server metadata document:

```json
{
  "refresh_token_expiration_types_supported": ["authorization", "token_timeout"]
}
```

This says the server supports both semantics. It does not say that every grant currently has a fixed authorization deadline. It is intentionally added to the existing metadata document; it does not create a new namespace or versioned endpoint.

### Token endpoint success response

For every successful response containing a refresh token, the server returns the existing fields plus the finite values that apply to that issued credential:

```json
{
  "access_token": "<redacted>",
  "token_type": "Bearer",
  "refresh_token": "<redacted>",
  "expires_in": 86400,
  "scope": "…",
  "refresh_token_timeout": 2592000,
  "authorization_expires_in": 2592000
}
```

`authorization_expires_in` is omitted for the default unlimited-authorization posture. `refresh_token_timeout` is the actual remaining life of the issued refresh token, never an assumed 90-day value. In the example, the site default is 90 days but the 30-day fixed authorization deadline caps `refresh_token_timeout` to 2,592,000 seconds. If a fixed deadline is present, the server caps `expires_in` and `refresh_token_timeout` to its remaining time and returns `authorization_expires_in` from that same stable deadline. The access token must never outlive that authorization.

Every emitted duration is a positive finite JSON integer from `1` through `253402300799`, and its corresponding UTC expiry must not exceed `9999-12-31T23:59:59Z`. The server fails closed before emitting a value outside that shared contract; it does not truncate a larger effective lifetime into misleading metadata.

The 30-second replay-grace response returns the original credential pair. It first follows the original row's persisted `rotated_to_hash` to a current replacement refresh row and its associated access row, then verifies client/family binding, non-revocation, and the persisted access, refresh, and authorization-deadline timestamps. Its expiry metadata is serialized from those persisted timestamps **at replay response generation time**. It is never copied from an encrypted prior JSON response, never rebased from a relative TTL, never a new pair, and never an extension of the deadline. If the original target is expired, revoked, missing, malformed, or past its deadline, the exchange fails closed with the existing OAuth `invalid_grant` response. This adds target-validity checks only; it does not redesign the existing replay-grace claim, family-revocation, or retry behavior. A typed internal/audit reason may distinguish the expiry class but must not include credentials, token hashes, redirect URIs, or customer data in a public response.

### Exact server calculation

At initial authorization or token rotation, resolve effective durations from the server policy. Let `now` be the server UTC time and `D` be the nullable persisted fixed deadline.

```text
access_expires_at  = now + effective_access_ttl
refresh_expires_at = now + effective_refresh_token_timeout

if D is finite:
    access_expires_at  = min(access_expires_at, D)
    refresh_expires_at = min(refresh_expires_at, D)
```

The fixed-deadline cap is applied **after** the existing access-TTL floor/ceiling resolution. The response returns whole positive seconds remaining from those persisted timestamps. When `D` is finite, `authorization_expires_in` is the seconds remaining to `D`; when it is `NULL`, that field is omitted. A new pair must not be issued when the remaining fixed-deadline duration is non-positive, even if the ordinary access floor would otherwise produce a longer value.

The server continues to use the current `invalid_grant` outcome for expired, revoked, replayed, or otherwise invalid refresh credentials. This feature does not broaden errors exposed to clients.

## Policy storage, validation, and precedence

### Site-default configuration

The initial UI stores one small per-site WordPress option, `abilities_oauth_renewal_policy_v1`:

```php
[
    'access_ttl_seconds'             => 86400,
    'refresh_token_timeout_seconds'  => 7776000,
    'authorization_deadline_days'    => 0, // 0 means no scheduled deadline.
]
```

This is configuration only; it contains no client, user, scope, token, token hash, or credential value. Use the existing PHP Connected Bridges surface and normal WordPress option/multisite semantics. Do not introduce a Vue application, a new dependency, or an external coordination store.

For the first UI, accept access and refresh values as positive integer seconds; present presets in hours/days and a custom value. The concrete saved-setting ranges are: access **300–7,776,000 seconds** (5 minutes–90 days), refresh-token timeout **3,600–63,072,000 seconds** (1 hour–730 days), and fixed deadline `0` (never), `7`, `30`, `90`, or a custom whole number of **1–730 days**. A valid saved policy also requires `access_ttl_seconds <= refresh_token_timeout_seconds - 300`; the 300-second headroom lets an ordinary access renewal occur before the current refresh credential expires. The form rejects invalid submitted values and retains the previously valid option; a malformed persisted option falls back to the compiled default for that field. Server filters retain their existing compatibility behavior.

The settings form must use the existing admin page's capability and nonce conventions, a `sanitize_callback`, explicit posted fields, and output escaping. Network Admin remains read-only until a separately reviewed multisite policy is specified.

### Effective-value order

For ordinary duration values, precedence is **existing developer filter > validated site setting > compiled default**. A persisted fixed deadline is a separate final cap and can only narrow the result. For each issuance or rotation, calculate values in this order:

1. Start from the validated site option, or the defaults above when it is absent or malformed.
2. Pass the result through the existing `abilities_oauth_access_ttl` and `abilities_oauth_refresh_ttl` filters with their current context. Existing filter integrations remain supported.
3. Validate the effective filter result before time arithmetic: it must be a finite, positive JSON-safe integer no greater than `253402300799` seconds, and `now + value` must not exceed `9999-12-31T23:59:59Z` (the supported MySQL UTC timestamp maximum). Apply the existing access minimum/maximum filters using their current clamping semantics; validate both bound values and reject `min > max`. Do not add an incompatible refresh-TTL maximum or access-versus-refresh cap to a valid legacy filter output. A larger/unrepresentable effective filter result is a typed fail-closed configuration error, never a truncated response value.
4. Apply the nullable, persisted fixed authorization deadline as the final cap. It can only narrow the result. When that deadline is near, the client may warn that a human authorization is imminent, but the server still accepts a valid access token until its actual persisted expiry/deadline.
5. Persist the exact effective timestamps and derive the response from them.

The UI labels the displayed setting as a site default. If a developer filter can alter the effective value for a specific grant, the UI must say that the site default may be overridden; it must not claim that a local default is the actual value for every client. A valid saved option can fall back to its compiled default when corrupted; an invalid **effective filter result** is a typed, fail-closed configuration error, logged without secrets and returned to OAuth callers as the existing non-diagnostic server error. It is never silently replaced with a default.

Ordinary site-default duration changes affect only a newly issued or rotated pair. A fixed deadline option affects only authorizations created after it is enabled. Existing `NULL` deadline grants remain `NULL`, including after rotation; they are not converted to a finite deadline as a side effect of a settings save.

If the operator changes a policy after authorization but before the authorization code is exchanged, the code's already-captured fixed deadline remains authoritative. The ordinary access and refresh values are resolved at issuance using the then-effective setting/filter values, then capped by that captured deadline. A settings save can therefore affect the newly issued pair without moving the original authorization deadline.

### Fail-closed timestamp handling

`authorization_expires_at` is either database `NULL` or a valid UTC timestamp. It is not a stringly “unlimited” flag. Code consumption, refresh rotation/replay, and bearer validation must parse any non-`NULL` value before relying on the row. A malformed non-`NULL` deadline fails closed: no new pair is issued, a refresh returns the existing `invalid_grant` outcome, and bearer validation rejects the access token as invalid. It must never fall back to unlimited authorization.

Bearer validation checks both the existing access `expires_at` and the persisted authorization deadline, even though issuance caps the former. This defence-in-depth check covers schema/data corruption and guarantees that an access token cannot remain accepted merely because its individual expiry timestamp was calculated incorrectly. The check does not change scope, selected-role, resource, client, or revocation validation.

## Historical pre-implementation persistence proposal

The existing four OAuth tables remain the source of truth. This pre-implementation proposal specified nullable timestamps rather than a new grant table or a second persistence system; the implementation candidate follows that boundary.

| Table | Additive column | Purpose | Write rule |
|---|---|---|
| `kl_oauth_codes` | `authorization_expires_at DATETIME NULL` | Carries the selected fixed deadline from consent/authorization to the authorization-code exchange. | Set once when a new authorization code is stored; `NULL` for unlimited policy. |
| `kl_oauth_tokens` | `authorization_expires_at DATETIME NULL` | Makes the access token's authorization cap inspectable without exposing a secret. | Copy from the consumed code or refresh row; never widen it. |
| `kl_oauth_refresh_tokens` | `authorization_expires_at DATETIME NULL` | Persists the stable fixed deadline across the rotating refresh-token family. | Copy on every rotation; `NULL` stays `NULL`. |
| `kl_oauth_refresh_tokens` | `last_successful_renewal_at DATETIME NULL` | Allows the admin to distinguish initial authorization from a server-recorded successful token rotation. | `NULL` at initial issuance; write it on the new current refresh row **inside the winning rotation transaction before commit**. |

`expires_at` already holds each issued access/refresh credential's actual expiry and remains authoritative for `expires_in` and `refresh_token_timeout`. No plaintext token, sequence journal, or browser/client-local state is added to Mycelium. The schema version and schema verifier must be incremented together. Every site in a multisite network runs the existing per-blog readiness/migration gate for its own prefixed OAuth tables; migration failure must retain the current fail-closed OAuth endpoint behavior. A Network Admin view must not write a subsite's policy or infer that root-site readiness proves subsite readiness.

At the authorization decision, before the authorization code is stored, the consent/authorize path resolves the fixed deadline. It is anchored to that original authorization decision, not to the later code exchange. An interactive new authorization records the policy-selected deadline from that instant. A silent authorization that relies on existing consent is not a fresh authorization for this policy: it inherits the prior grant's deadline, including `NULL`, and cannot reset or create a deadline because an operator changed the current site default. Starting a new fixed deadline for the same client/user/scopes requires an explicit interactive authorization that makes that new authorization clear to the operator. The code exchange passes the captured value into `TokenStore::issue()`. Rotation reads it from the validated current refresh row before it creates the new pair. This preserves scope, resource, selected-role, family, replay, revocation, and capability-narrowing behavior; the deadline never gives authority that the original grant did not have.

The silent-deadline source is an extension of `PriorGrantLookup`, not a guessed search through old refresh families or a separate consent database. It is a separate deadline-evidence query so existing scope/role consent semantics remain unchanged. For the same `(client_id, user_id)` boundary used by the authorize decision, that query selects the single latest access-token row **before any revocation, expiry, or deadline validation**, using `created_at DESC, id DESC`. It includes `revoked`, `expires_at`, and `authorization_expires_at`; it never searches backward for an older `NULL` row. The authorize path may auto-approve only if that selected evidence is non-revoked, currently unexpired, has a valid unexpired finite deadline or an explicit migrated `NULL`, and agrees with the existing silent scope/role decision. A newer expired finite row therefore forces interactive authorization even if an older valid `NULL` row exists. A missing row because a family was pruned, malformed timestamps, a missing migrated column, or a corrupt/non-deterministic result also forces interactive authorization. This is intentionally fail-closed: cleanup or ambiguity causes an operator-visible authorization instead of an inferred unlimited grant. No additional consent-record deadline field is needed in Phase A.

## Admin wording and diagnostics

Add a small **Authorization policy** section to `ConnectedBridgesTab`, near existing connection state. It describes settings before it offers controls:

- **Access credential lifetime:** “How long an access credential can make requests. It renews automatically when the bridge is able to use its refresh credential.”
- **Renew automatically until:** “How long a refresh credential can be held without a successful renewal. Successful renewal starts the next window.”
- **Ask me to authorize again:** “A fixed limit on a new authorization. It is optional and does not change existing authorizations.”
- **Server-recorded renewal:** `Not yet verified` or `Server recorded a token renewal <time>`, based only on the current refresh row's `last_successful_renewal_at`, never on `last_used_at`, login, registration, a stale access expiry, or a browser session. This proves server rotation committed; only the bridge can separately report that it received and persisted the response, so the server UI never calls this end-to-end “automatic renewal working.”

The table/inspector may show a current access expiry, refresh-token timeout expiry, and fixed authorization deadline as distinct labelled values. It must continue to say when a row is only the latest non-revoked token rather than a complete grant history. It must not display tokens, token hashes, replay blobs, full client configuration, or a fabricated diagnosis.

## Compatibility and client behavior

| Peer | Required behavior |
|---|---|
| Current Mycelium before this feature | No new fields or metadata. A bridge labels lifetime metadata as **not provided by this server**; it must not treat missing fields as “unlimited” or assume 90 days. |
| Mycelium with this feature + older bridge | The older bridge ignores additive JSON/metadata fields and retains existing endpoint behavior. It does not gain trustworthy duration status. |
| Mycelium with this feature + updated bridge | Bridge reads discovery support, consumes server response values on initial issue and every accepted refresh/replay response, persists them with the accepted credential generation, and labels renewal status only from observed result evidence. |
| Fixed-deadline grant | Client cannot extend it locally. Expiry/revocation/replay failures remain OAuth `invalid_grant` and require a new authorization where appropriate. |
| Legacy grant rows | Nullable deadline and renewal fields stay null. Rotation preserves the unlimited legacy deadline posture and does not revive revoked or expired rows. |

The draft allows a supporting authorization server to omit finite response fields only when it declares support in metadata. That rule does not let a bridge infer the meaning of a missing field from an older, non-supporting server. The bridge must keep those two cases distinct.

`sliding_renewal` remains a bridge-local historical setting. It is not an OAuth policy value, does not disable renewal, and must not be presented as a 90-day authorization cap. The updated bridge must persist accepted authoritative expiry metadata regardless of that setting.

For an accepted server expiry snapshot at `snapshot_time`, let `L` be the smaller finite remaining access life and `refresh_token_timeout`. When a legacy server does not provide `refresh_token_timeout`, `L` is the known remaining access life only. The bridge uses this adaptive early-renewal lead in seconds:

```text
lead = min(300, max(1, floor(L / 10)), max(0, L - 1))
```

The bridge freezes the accepted schedule once: `next_refresh_at = snapshot_time + L - lead`. Ordinary requests compare the current time with that persisted schedule; they do not recompute a shrinking fractional lead on every call. This prevents an every-request loop for short credentials without imposing a 30-second lead on a 10-second credential (`lead = 1`) or an impossible lead on a one-second credential (`lead = 0`). It preserves a five-minute lead for long-lived credentials and handles a valid legacy filter result where the refresh timeout is shorter than access life.

For a finite authorization deadline `D`, the bridge skips a near-deadline refresh only when it cannot extend currently usable access: the persisted access expiry is already at `D` (or later due to skew protection). It continues ordinary access until the actual persisted access expiry/deadline. If access expires before `D`, a refresh can still extend useful access up to `D`, so the bridge may refresh even when `D` is within the normal lead. It cannot treat a fixed deadline as a rolling refresh window.

## Common fixtures and test scenarios

The independent gate froze the shared JSON examples and fixture names. Both repositories cover the following common cases using credential-free values:

1. **Default initial issuance:** existing response plus `refresh_token_timeout: 7776000`; no `authorization_expires_in`; discovery lists both supported types.
2. **Default rotation:** a new pair has fresh finite timeout; scopes, selected role, resource, client binding, family replay protections, and access expiry remain valid.
3. **Short lifetimes:** effective access and refresh times are returned as actual positive seconds and the bridge silently renews before the short access expiry.
4. **Fixed 7/30/90/custom deadline:** code, access, and refresh records retain the same deadline anchored at the authorization decision; every rotation has a smaller `authorization_expires_in`; both credential expiries are capped by it.
5. **Silent versus explicit authorization:** a silent authorization inherits the old finite or `NULL` deadline; only clear interactive new authorization starts a new deadline.
6. **Newest silent evidence wins:** a newer expired finite row forces interactive authorization even when an older valid `NULL` row exists; the lookup never falls back to the older row.
7. **Deadline boundary:** no new pair at or after the persisted deadline, including where less than the ordinary access floor remains; the server returns `invalid_grant`; access validation fails closed.
8. **Replay grace:** retry returns the original pair, with remaining expiry values recalculated at replay response time; it never creates a new deadline or wider expiry. After grace, existing family revocation behavior remains.
9. **Revoked/expired legacy row:** no policy change revives it; `NULL` deadline remains legacy-unlimited only while the individual credential is otherwise valid.
10. **Policy input failure:** a missing/malformed persisted option falls back field-by-field to the compiled default; an invalid effective filter result fails closed with the typed server-side configuration error. Neither path permits negative/zero duration or public secret/error leakage, and the inspector clearly distinguishes saved default from a possible filter override.
11. **Older server response/metadata:** updated bridge records “not provided by this server,” does not claim unlimited duration, and remains operational through existing OAuth behavior.
12. **Snapshot scheduling:** bridge stores `next_refresh_at` from the accepted response snapshot and compares ordinary requests against that fixed time; a legacy metadata-missing response schedules from access life only.
13. **Concurrent/restart/config-change bridge paths:** covered in the paired bridge issue with the same server response fixtures; delayed responses cannot replace a newer accepted generation.
14. **Admin save and display:** capability and nonce failure reject the request; a valid save explains defaults/overrides; the UI never claims renewal working before a successful rotation.
15. **Malformed persisted deadline:** every non-`NULL` malformed deadline fails closed for code, refresh, replay, and bearer paths; it never becomes unlimited.
16. **Migration:** fresh, upgraded, partial-schema, per-blog multisite readiness, and failed migration tests prove the additive columns and fail-closed endpoint gate.

## Historical pre-implementation rationale, maintenance, and stop conditions

| Alternative | Why it was not selected for the approved contract |
|---|---|
| Keep hidden PHP filters only | Retains an operator-opaque policy and leaves the bridge unable to consume actual expiry values. |
| Let the bridge set or extend durations | Violates server authority and can mix local assumptions with a shorter server grant. |
| Treat every access expiry as a reauthorization prompt | Defeats refresh tokens and recreates the user’s daily interruption. |
| Store a separate grant/coordination database | Adds a second authority and operational dependency when nullable fields and existing options are sufficient. |
| Retroactively add finite deadlines to active grants | Shortens existing authorizations without consent and complicates migration/recovery. |
| Per-client or per-scope settings in the first UI | Adds policy complexity before the site-default use case is proven. |

The pre-implementation review identified maintenance costs in schema migration, policy validation, response/discovery compatibility, admin copy, test fixtures, and paired bridge/server integration evidence. Its stop conditions were rejection of the nullable-deadline model; unsafe schema migration; weakened older-client behavior; a status that required a secret/local bridge read; altered scope/role/consent/replay ordering; or a server response unable to truthfully provide the effective expiry.

## Historical implementation ownership plan

The approved plan assigned Mycelium changes to `AuthorizationServer`, `AuthorizationCodeStore`, consent/authorize handling, `TokenStore`, `TokenEndpoint`, `DiscoveryEndpoints`, `PolicyStore`, `ConnectedBridgesTab` and focused adapter/unit/contract tests. It assigned Abilities MCP local generation coordination, Keychain/config persistence, reload behavior, and client-side status. Neither lane may implement the other repository's policy or persist secrets in a new shared store.

The pre-implementation gate required independent acceptance of the schema/lifecycle contract, filter precedence, fixed-deadline enforcement, legacy treatment, response semantics, and the bridge/server division. The candidate then required focused repository tests and the combined disposable WordPress/real bridge evidence required by issue #106. This document does not authorize a merge, live settings change, staging installation, or release.
