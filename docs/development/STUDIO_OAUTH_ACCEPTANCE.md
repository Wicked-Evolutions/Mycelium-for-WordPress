# Studio OAuth acceptance procedure

This procedure is the local acceptance gate for the paired Mycelium and
Abilities MCP OAuth-renewal candidates. It complements the disposable Docker
integration harness. It does not install a release, replace an operator's
existing MCP connection, or authorize a merge.

The reviewed acceptance candidates are Mycelium
`a8da3891ba344ac9dba0ba224b3595a4c4553200` and Abilities MCP
`65d1c1e58cacb7463eb0a09e324d79fbb0962450`. Record the exact package hash
when the server candidate is installed and the bridge entrypoint/lockfile
hashes when the bridge is pinned.

Fixture and disposable integration evidence are useful regressions, but they do
not exercise the real macOS Keychain, a real Studio browser consent, or the
actual loopback callback. Keep those live acceptance claims separate.

## Purpose and isolation

The Studio site is the primary local WordPress acceptance environment. It must
run the exact Mycelium candidate under review and a distinct `wordpress-dev`
MCP server must run the exact Abilities MCP candidate. The existing `wordpress`
server, its installed package, its site configuration and its credentials stay
untouched.

The development bridge configuration is a private, mode-0600, Studio-only
`wp-sites.json` outside either repository. Every development bridge process and
CLI command passes that configuration by its absolute path. The configuration
starts empty; `add-site` obtains a new OAuth client and Keychain credential
identity. Do not copy an OAuth block, Keychain reference, client identifier,
or token pair from the normal bridge configuration. The local HTTP exception is
limited to the Studio loopback origin and uses the bridge's explicit
`--allow-insecure` flag.

The candidate process must be provenance-bound before it starts: record its
commit, the tracked entrypoint and dependency-lock hashes, and the resolved
working directory. The candidate checkout must remain at that commit while it
is active. A source edit, dependency install, branch movement or a different
checkout invalidates the result until the server is restarted and the evidence
is repeated.

To test a newer candidate, first obtain its reviewed commit or verified package
and record the new provenance. Stop only the `wordpress-dev` process, replace
its separate pinned bridge copy and update only the `wordpress-dev` entry,
then restart that development connection and repeat the affected acceptance
checks. Do not change the installed normal bridge, its `wordpress` entry, or
its live site/credential configuration as part of a candidate update.

## Backup and switch gate

Before changing the Studio plugin link:

1. Record Studio's current URL, WordPress version, serving PHP version,
   database server/version, plugin-link target, and the current source commit.
2. Produce and verify a private backup set containing the WordPress files and
   every current prefixed database table. Record checksums, table/schema count,
   and restrictive permissions. A failed Studio export or a partial archive is
   not a backup. If Studio's export cannot dump its current database engine,
   use that engine's mature client with a consistent transaction, binary-safe
   data, routines, events and triggers. Restore the resulting dump into an
   isolated disposable database of the same engine/version family before
   switching the plugin, then remove that verification database. Do not
   hand-roll a SQL exporter or grant extra privileges to the Studio database
   user merely to test a backup.
3. Record the original symlink target in the private rollback manifest.
4. Ensure the candidate discovery fix is independently reviewed. Discovery
   must advertise the exact Studio origin, including its non-default port.

Only then replace the Studio plugin link or directory with the reviewed
Mycelium candidate. Studio serving PHP can restrict code to its site paths, so
the active candidate may need to be a clean packaged plugin directory inside
the Studio site rather than a symlink to a private checkout. Keep private
configuration, credentials, backups, manifests and logs outside the webroot.
Verify the active plugin source identity, HTTP health, database readiness and
the discovery document before starting OAuth.
If any check fails, stop the development bridge, restore the recorded symlink,
restart Studio, and verify the original HTTP and plugin identities. Use the
database backup only when restoration of the link is insufficient.

## OAuth acceptance sequence

1. Record the current Studio renewal policy. Before any authorization-code
   exchange, use the real **Mycelium → AI Connections → Clients → Authorization
   policy** form to set a valid short numeric access lifetime in seconds,
   preserving a refresh lifetime with the required headroom and no fixed
   deadline. This makes the initial access credential naturally become due
   during the acceptance run.
2. Create the separate `wordpress-dev` Codex MCP entry with explicit candidate
   command, working directory, `--config` file, and loopback-only
   `--allow-insecure` setting. Reparse the Codex configuration after the
   additive change and verify the original `wordpress` entry fingerprint has
   not changed.
3. Start only the development bridge and run `add-site` for the Studio origin.
   Before presenting consent, prove the same host execution context can create,
   metadata-read, and delete one uniquely named development-only Keychain probe.
   Follow its real browser authorization-code and PKCE flow with a real Studio
   login and consent action. Do not synthesize browser cookies or consent.
4. Confirm that discovery, dynamic registration, authorization, and token
   exchange use the Studio origin with its actual port. The registered callback
   is a separate ephemeral `127.0.0.1` loopback listener created by the bridge;
   it is not a Studio endpoint. Record only status, timestamps, site key,
   credential-identity fingerprint and non-secret endpoint origins; never
   record tokens, authorization codes, nonces, client secrets, browser URLs
   containing parameters, or private configuration. The consent response CSP
   must permit exactly the normalized registered callback origin in
   `form-action`; no wildcard, raw callback URI, query, state, or code belongs
   in the header. Confirm the real browser follows that redirect.
5. Reload Codex so it reads the new `wordpress-dev` entry. Prove a real tool
   call through that connection. A direct SDK or STDIO probe is useful bridge
   evidence, but is not proof that Codex loaded the connection.
6. Let the initial access credential become due naturally. Do not use
   `forceRefresh`, modify a due timestamp, or directly call the refresh route
   to claim ordinary renewal. Make a second genuine MCP call and prove it
   succeeds after one ordinary automatic renewal.
7. Restart the development bridge/Codex connection and make another genuine
   MCP call. This proves the isolated persisted credential pair can be read and
   used after restart. Restore the normal local policy afterwards and verify
   the development configuration and live configuration remain separate.

## Consent when an HTTPS callback redirects to another origin

Prefer registering the client's final HTTPS callback directly when the client
supports it. By default, the consent form's Content Security Policy (CSP)
allows the site and the exact origin of the registered callback. Some browsers
block the redirect after a form submission if the callback forwards the browser
to another origin.

If that forwarding behavior is required, use the built-in **Temporary consent
callback** control in **Mycelium → AI Connections → Clients**. A site
administrator can grant an eight-minute allowance for one extra HTTPS origin,
one exact registered callback and one existing WordPress site member. For the
procedure and trust considerations, see the [connection
guide](../../README.md#connect-a-client-that-forwards-consent-to-another-https-origin).

1. Use controlled distinct HTTPS origins for the registered callback, the
   additional origin and a downstream origin outside the allowance. Verify
   the default direct path and record browser enforcement for the forwarding
   paths. The authorization response must always go to the exact registered
   callback first.
2. Start a fresh authorization with PKCE S256. Match the registration
   fingerprint on consent and in Clients. Enter the exact dedicated site login
   and the verified additional bare origin. Use the existing administrator
   session in site admin. Verify that Network Admin and accounts without site
   settings authority cannot change the allowance.
3. Reload the initial, unsubmitted GET. Verify that consent shows the extra
   origin and the CSP contains only the site and the expected origin sources.
   Test a different client, callback and user separately. A role confirmation
   page comes from a POST. Use a fresh attempt after any submitted form.
4. Approve once with only the required grants. Confirm token exchange and a
   harmless read separately from browser navigation. Check denial in a
   separate fresh consent attempt and confirm that it issues no code. Confirm
   a submitted form cannot be replayed and verify write denial without
   invoking a mutating callback.
5. Remove the allowance and verify the default CSP on a newly rendered
   page. Repeat the check after natural expiry. Verify an issued credential
   remains governed by its grants and normal lifetime. Client-wide revocation
   invalidates the registration, tokens and outstanding codes. Use that
   separate action only with explicit authorization for the verified client.

Record browser, WordPress, PHP and plugin versions along with non-sensitive
status, origins and scope names. Keep callback queries, login names, codes,
nonces, challenges, state, tokens and raw request data out of evidence.

A later client-side connectivity failure occurred after a separate test had
completed OAuth and a scoped read. Outbound connectivity investigation is
deferred from this consent change.

## Evidence states

Keep the following claims distinct:

| Claim | Required evidence |
| --- | --- |
| Studio source installed | verified packaged source/manifest or symlink target, plus source commit |
| Bridge candidate selected | commit, entrypoint/lock hashes and process start command |
| OAuth browser flow | real login and consent, plus non-secret endpoint/status record |
| Bridge flow | explicit-config CLI or STDIO result |
| Codex connection | a tool call through the reloaded `wordpress-dev` server |
| Automatic renewal | naturally elapsed short access lifetime followed by successful ordinary MCP call |
| Restart recovery | fresh development bridge/Codex connection and successful MCP call |
| Existing live setup preserved | unchanged fingerprints for the existing Codex entry and normal bridge config |

The first Studio browser-and-bridge phase exercised a real read-only consent,
explicit-config bridge initialization, the read-only ability discovery call,
one natural automatic renewal after the short access lifetime became due, and
a new bridge process reading the renewed credential. That phase alone did not
prove that Codex desktop had loaded `wordpress-dev`; step 5 supplies the
separate desktop connection evidence.

## Current Studio acceptance evidence

The recorded local run installed the reviewed Mycelium package
`bcd087f42dc1e240b1f158e757de830f33c0ee3c75540c0cfc9bab65c7a5a4d7` from
server commit `a8da3891ba344ac9dba0ba224b3595a4c4553200`, with bridge commit
`65d1c1e58cacb7463eb0a09e324d79fbb0962450`. It used WordPress 7.1.2, native
PHP 8.2, and MariaDB 11.4.12 in Studio.

A real read-only consent completed its loopback callback and token exchange.
The isolated bridge initialized with 247 tools and its read-only
`mcp-adapter-discover-abilities` call returned 100 abilities. After the
300-second test access lifetime became due, an ordinary read-only call
automatically renewed the credential; the server recorded the renewal at
`2026-10-04 06:20:45 UTC`. A fresh bridge process then completed the same call,
and the real UI restored the normal `86400`-second access policy, `7776000`-
second refresh timeout, and no fixed deadline. Five failed development-only
registrations were transactionally revoked; the one functional isolated client
remains.

After the user restarted Codex, the reloaded `wordpress-dev` connection
successfully completed `mcp_adapter_get_started`: it identified Mycelium
Development Site at `http://localhost:8882`, WordPress 7.1.2, and 247 enabled
abilities. `mcp_adapter_discover_abilities` with `compact: true`,
`annotation: 'readonly'`, and `limit: 5` also succeeded, returning five of 121
read-only abilities from 247 total. `knowledge_boot` succeeded as a separate
read-only confirmation; it did not change onboarding scope or authorization.
No reauthorization was required. The development connection remained pinned to
Abilities MCP commit `65d1c1e58cacb7463eb0a09e324d79fbb0962450`, with
entrypoint SHA-256
`da3330d35cb946430d2b0b59fb641359eff12292125cbda4f959b01662ef7cd7` and
lockfile SHA-256
`67271bcabf083d292815e35908e9c35e0c960ce54d3a7b80e3fe465df609d7ba`.

This completes the local Studio acceptance gate. It does not merge, deploy, or
release either candidate, and it does not alter the normal `wordpress`
connection or its credentials.

Do not call an unexecuted step passing. Studio uses its current runtime
database, which must be observed at test time; repository-local generic Studio
instructions are not evidence of this site's database implementation.
