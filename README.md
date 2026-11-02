# Mycelium for WordPress

Mycelium for WordPress is the AI Operation Layer for WordPress. It makes a WordPress site's registered abilities available to AI clients through the WordPress Abilities API and Model Context Protocol (MCP). It is the site-side half of the Mycelium pairing.

Use it with **Mycelium Abilities MCP for WordPress**, the local bridge that an AI client runs. Mycelium governs what the site exposes; the bridge connects an AI client to that governed surface.

Mycelium is a new product in private development and is being prepared for a wider public launch; repository and release access are currently limited.

## What it enables

Use Mycelium to:

- understand a site through its registered content, media, taxonomy, revision, health, cache, and REST abilities;
- prepare and manage authorized content and site changes, including users, plugins, themes, settings, cron, rewrites, and filesystems;
- work with supported Fluent and vendor integrations when their plugin or theme is installed and active; and
- maintain reusable Knowledge documents, agents, and skills.

The available abilities always depend on the site's configuration, the connected user's WordPress capabilities, and Mycelium's permission and OAuth scope controls. Mycelium-managed agent runs can also apply approvals, consent, scopes, budgets, transcripts, and jobs to governed execution.

## The paired setup

| Product | Runs where | Role |
| --- | --- | --- |
| **Mycelium for WordPress** | Your WordPress site | Registers abilities, applies WordPress capabilities and Mycelium governance, and provides the OAuth/MCP site surface. |
| **Mycelium Abilities MCP for WordPress** | Your AI client's computer | Connects the AI client to one or more WordPress sites and routes calls to their available abilities. |

The bridge does not add permissions. Ordinary direct MCP calls are governed by WordPress capabilities, Mycelium permissions, and OAuth scopes. Mycelium-managed agent runs can apply additional agent scope, approval, and consent controls.

## Requirements

- WordPress 6.9 or later
- PHP 8.2 or later

## Install and connect

1. Download the verified Mycelium release ZIP from this repository's [Releases](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/releases) page. Do not use GitHub's **Code → Download ZIP** source archive as a plugin installation package.
2. In WordPress, go to **Plugins → Add New → Upload Plugin**, upload the ZIP, activate it, and confirm that the installed version is the expected release.
3. In **WP Admin → Mycelium**, review the exposed abilities and set the permissions and data-protection posture for the site.
4. Install and configure [Mycelium Abilities MCP for WordPress](https://github.com/Wicked-Evolutions/abilities-mcp) in the AI client environment. Use a dedicated WordPress user with only the capabilities needed for the work.
5. Connect through the OAuth consent flow when using OAuth. In **WP Admin → Mycelium → AI Connections → Authorization policy**, choose the site's access-token lifetime, automatic renewal window, and any fixed reauthorization deadline.

The displayed policy belongs to this WordPress site. Set the access-token lifetime, automatic renewal window, and optional fixed reauthorization deadline for the site's needs. Existing issued credentials retain their own expiry information; a policy change affects credentials issued or renewed after the change. Access-token expiry alone does not require a browser authorization while a valid renewal path remains.

## Moving from older standalone plugins

Mycelium replaces the earlier standalone products where a site is moving to the paired Mycelium setup. Do not activate those standalone siblings alongside Mycelium: Mycelium intentionally pauses its own registrations while they are active. The full backup, migration, verification, and rollback procedure is in [MIGRATION.md](MIGRATION.md).

## Development and verification

The repository keeps compatibility contracts in `contracts/`; see [the contract guide](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/blob/main/contracts/README.md) for the contract fixtures and targeted extraction checks. For a development checkout, the usual checks are:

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

Use the package commands only from a clean, commit-attributable source checkout. They create and verify a plugin ZIP; they do not publish it.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
