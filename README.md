# Mycelium for WordPress

Mycelium for WordPress is the AI Operation Layer for WordPress. It makes a WordPress site's registered abilities available to AI clients through the WordPress Abilities API and Model Context Protocol (MCP).

Use it with **Mycelium Abilities MCP for WordPress**, the local bridge that connects your AI client to your site. Mycelium controls what the site exposes; the bridge makes those abilities available to your AI client.

Mycelium is a new product in private development and is being prepared for a public launch. Repository and release access are currently limited.

## What you can use it for

Use Mycelium to:

- **Understand your site:** inspect content, media, taxonomies, revisions, site health and configuration.
- **Work with content:** prepare and manage posts, pages, media and other supported content.
- **Manage WordPress:** inspect and make authorized changes to users, plugins, themes, settings, scheduled tasks and files.
- **Work across supported integrations:** use abilities for supported Fluent products and other plugins or themes when they are installed and active.
- **Maintain reusable knowledge:** work with documents, agents and skills that provide context for ongoing AI-assisted work.

Available abilities depend on the site's configuration, the connected user's WordPress capabilities, Mycelium permissions and OAuth scopes.

Mycelium-managed agent runs can apply additional controls, including approvals, consent, budgets, transcripts and jobs.

## Two parts of one solution

| Product | Runs where | What it does |
| --- | --- | --- |
| **Mycelium for WordPress** | Your WordPress site | Provides abilities, permissions, Knowledge and the site's OAuth/MCP interface. |
| **[Mycelium Abilities MCP for WordPress](https://github.com/Wicked-Evolutions/abilities-mcp)** | Your AI-client environment | Connects the AI client to one or more WordPress sites and routes calls to their available abilities. |

The bridge does not add permissions. Direct MCP calls remain subject to WordPress capabilities, Mycelium permissions and OAuth scopes. Mycelium-managed agent runs can apply additional agent scope, approval and consent controls.

## Requirements

- WordPress 6.9 or later
- PHP 8.2 or later

## Install and connect

1. Download the installable Mycelium ZIP from this repository's [Releases](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/releases) page. Use the attached plugin ZIP rather than GitHub's automatically generated source archive.
2. In WordPress, go to **Plugins → Add New → Upload Plugin**, upload the ZIP and activate it.
3. Open **Mycelium** in WordPress Admin. Review the available abilities, permissions and data-protection settings.
4. Follow the [Mycelium Abilities MCP for WordPress setup guide](https://github.com/Wicked-Evolutions/abilities-mcp) to connect your AI client. Use a WordPress account with the capabilities needed for your work.
5. Complete the OAuth consent flow. To configure authorization duration, go to **Mycelium → AI Connections → Authorization policy**.

### Choose how long access should last

The authorization policy belongs to your WordPress site. You can configure:

- The access-token lifetime.
- The automatic renewal window.
- An optional fixed deadline for fresh authorization.

Existing credentials retain their issued expiry information. Policy changes apply when credentials are issued or renewed.

Access-token expiry alone does not require another browser authorization while a valid automatic renewal path remains.

### Connect a client that forwards consent to another HTTPS origin

A site administrator can allow one additional HTTPS origin for eight minutes
when an OAuth client needs to forward the browser after consent. Prefer
registering the final callback directly when the client supports it.

1. Start the connection as the dedicated WordPress site member and pause on
   the initial consent page before submitting anything.
2. In a separate site administrator session, open **Mycelium → AI Connections
   → Clients**. Select the client's registration and match the **Registration
   fingerprint** under **Temporary consent callback** to the one on the
   consent page. Client display names can repeat.
3. Verify both origins and the client's forwarding behavior. Enter the exact
   WordPress login for consent and the additional bare HTTPS origin. For a
   Muse registration at `https://agent.meta.ai` that you have verified forwards
   to `https://muse.ai`, enter `https://muse.ai`. Confirm the match and select
   **Allow for 8 minutes**.
4. Reload only the initial unsubmitted consent page and verify that it shows
   the additional origin. Review the requested access and submit each consent
   form once. If a form was already submitted, start a fresh attempt and match
   its fingerprint before continuing.
5. Verify the connection with a tool call within the approved access. Select
   **Remove allowance** when finished. Removal or expiry applies to newly
   rendered consent pages. Issued credentials retain their normal lifetimes.

The allowance covers every path at the additional origin and can allow direct
form submission there. Browsers enforce this policy differently. Verify where
the registered callback sends authorization responses, including any later
redirects.

## Moving from older standalone plugins

If you previously installed Abilities for AI, Abilities for Fluent Plugins or Abilities MCP Adapter, follow the separate [migration guide](MIGRATION.md). It covers backup, switching, verification and rollback.

## Development and verification

Compatibility contracts are maintained in `contracts/`. See the [contract guide](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/main/contracts/README.md) for fixtures and targeted extraction checks.

For a development checkout, the usual checks are:

```sh
vendor/bin/phpunit --testsuite Unit
vendor/bin/phpunit -c phpunit-adapter.xml.dist

python3 contracts/bin/run-all.py
python3 contracts/tests/redgreen.py

pnpm --dir kl-admin test
pnpm --dir kl-admin notices:verify
pnpm --dir kl-admin verify:build

bin/build-plugin-zip.sh build/mycelium.zip
bin/verify-plugin-zip.sh build/mycelium.zip
bin/wordpress-package-smoke.sh build/mycelium.zip
```

Build packages from a clean, committed source checkout. These commands create and verify a plugin ZIP; publication is a separate step.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
