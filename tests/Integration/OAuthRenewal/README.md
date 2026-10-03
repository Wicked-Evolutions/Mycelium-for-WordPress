# OAuth renewal integration harness

This retained Docker gate runs a packaged Mycelium candidate with a supplied
Abilities MCP checkout. It creates a temporary WordPress 6.9.4, PHP 8.2,
MariaDB 11.4, Apache, and Node 20 network, then destroys its containers,
volume, and generated credentials on exit.

Build a clean candidate first, then run:

```sh
bin/build-plugin-zip.sh build/mycelium.zip
tests/Integration/OAuthRenewal/run.sh "$PWD/build/mycelium.zip" /absolute/path/to/abilities-mcp
```

The default server contract is intentionally a **controlled-grant** test. It
uses a PKCE-bound code stored through `AuthorizationCodeStore`, then verifies
the public DCR, `/oauth/token`, metadata, refresh, and fixed-deadline
boundaries. It does not represent browser login or consent.

Set `OAUTH_RENEWAL_RUN_BRIDGE_FLOW=1` to add the headless HTTP consent route.
That flow uses the bridge's real `OAuthClient`, its real loopback callback,
WordPress login, and the server-rendered consent form. It follows the form with
a cookie jar because the consent page is deliberately JavaScript-free. This is
route and protocol coverage; it does not claim visual-browser rendering
coverage. The Node service shares Apache's network namespace and changes only
the disposable site's generated endpoints to `127.0.0.1`, because the bridge
correctly refuses non-loopback HTTP discovery even in local-development mode.

The bridge recovery gate starts two fresh Node processes with a shared,
temporary test-only credential store and a token proxy that drops the first
successful response only after the real server has committed its rotation. The
first process is stopped at that point, the concurrent process must fail closed
on the credential lock, and a fresh process must recover through the server's
grace window. It asserts generation-safe config publication, marker cleanup,
and exactly two requests to the real token endpoint. No Keychain, configured
site, external provider, or real credential is used. Diagnostics contain only
assertion names, result codes, counters, and hashed generation values.

Requirements: Docker Desktop/Compose, the pinned images (or network access to
pull them), a local plugin ZIP, and a local bridge checkout. The bridge runs as
a read-only Docker mount on the disposable compose network, so this is not part
of ordinary bridge `npm test` and CI must check out both repositories.

## Verified evidence

On 2026-10-03 the full gate passed against the clean Mycelium package
`/private/tmp/mycelium-oauth-ffe5a89.zip` (SHA-256
`7864dafd636b0972e96c84c38b41f633ffddc59809c9ff96e534bdd7fd991087`) and a
read-only archive of Abilities MCP commit
`446e2137a54a719a32c2c259e5fa39c6fd20aa64`. The run created and removed its
own WordPress 6.9.4/PHP 8.2/MariaDB 11.4 stack. It passed discovery, DCR,
controlled PKCE, policy metadata, direct one-shot replay, fixed-deadline
rejection, HTTP cookie login and consent, real loopback exchange, concurrent
credential-lock rejection, a dropped committed refresh response, forced first
process loss, and immediate fresh-process recovery. The harness derives its
fault-proxy path from discovery; it does not assume a route name.
