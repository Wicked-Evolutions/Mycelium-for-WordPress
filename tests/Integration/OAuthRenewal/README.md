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

The forthcoming bridge recovery slice extends the Node driver with two fresh
processes, a shared temporary test-only credential store, and a token proxy
that drops one response after the server commits rotation. It must assert
generation-safe persistence, restart recovery, and family safety through the
bridge's public configuration surface. No Keychain, configured site, external
provider, or real credential is used. Diagnostics must contain only assertion
names, counters, and hashed correlation values.

Requirements: Docker Desktop/Compose, the pinned images (or network access to
pull them), a local plugin ZIP, and a local bridge checkout. The bridge runs as
a read-only Docker mount on the disposable compose network, so this is not part
of ordinary bridge `npm test` and CI must check out both repositories.
