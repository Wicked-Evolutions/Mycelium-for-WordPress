# Development reconciliation — 3 October 2026

This review records the final disposition of recovered source sets for
[issue #103](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/103).
It is a source, history, and focused-test review. It does not certify a live
WordPress, MCP, OAuth/provider, package, or founder-acceptance result.

## Baseline and workspace result

`main` is clean at `fb391ed5dc9808211a55a1d40c646e1cccbf4cb6`; no plugin
runtime files changed during reconciliation. The former skills workspace was
reconciled in place after all 85 original files matched preserved evidence: 83
already matched main and two older guidance files were superseded. The recovery
workspace was already clean and fast-forwarded to main. Both directories remain
clean continuation/reference homes. A source-free stale design-workspace
registration was pruned after 107 directories and 150 dependency symlinks were
accounted for; it contained no regular files.

The earlier Prototype Mycelium design workspace was retired on 25 September.
The Understand-Anything graph experiment is discontinued; its 18 non-product
generated files were removed after archival matching. The package source
commit, branch, and founder test ZIP remain retained evidence.

## Recovered source disposition

| Set | Disposition | Current evidence |
| --- | --- | --- |
| W06 runtime defects (`3b2c7e6`) | Resolved or superseded. | Atomic meta-dispatch budgeting and per-job leases are in [`TurnEngine`](../../src/Loop/TurnEngine.php) and [`JobExecutionGuard`](../../src/Loop/Jobs/JobExecutionGuard.php), with focused tests. Complete runtime-document reads and conversation compaction have later implementations. |
| W10 Knowledge REST/admin (`c2a0f3b`) | Resolved or superseded. | Current collection, pagination, sorting, stale-response, revision, and authorization contracts replace the archived patch. [`DocumentsController`](../../src/AbilitiesForAI/Knowledge/REST/DocumentsController.php) keeps the capability gate before the handler read. |
| W11 security/MCP session proposal (`bd0442d`) | Resolved or deliberately superseded. | Lock/write truthfulness and disabled-target scope guards have current successors. The archived mandatory session-token rule became an optional verified extension under [#43](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/pull/43); do not restore the old requirement. |
| W08 composite audit (`1e2c562`) | Resolved or superseded. | Its W06, W10, and W11 concerns map to the successors above. Its remaining security and package observations map to the specific successors below. It is provenance, not a branch to merge. |

This is semantic reconciliation, not byte-for-byte patch equivalence. Retain
the archives for provenance. The review found no remaining active source lane
among these four sets.

### W08 successor mapping

- OAuth nonce one-use, storage/admission, and refresh atomicity are in
  [`RenderedScopeNonce`](../../src/McpAdapter/Auth/OAuth/Consent/RenderedScopeNonce.php),
  [`ClientRegistry`](../../src/McpAdapter/Auth/OAuth/ClientRegistry.php),
  [`TokenStore`](../../src/McpAdapter/Auth/OAuth/TokenStore.php), and
  [`RateLimiter`](../../src/McpAdapter/Auth/OAuth/RateLimiter.php), with adapter
  contract tests. [#43](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/pull/43)
  and [#58](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/pull/58)
  are the relevant merged security history.
- Canonical deny-wins permissions and native-only wildcard matching are covered
  by [`PermissionStore`](../../src/Core/PermissionStore.php),
  [`AbilityName`](../../src/Loop/AbilityName.php),
  [`ScopeMatcher`](../../src/Loop/ScopeMatcher.php), and their unit tests.
  The archive's category wildcard would widen scope; later work in
  [#43](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/pull/43),
  [#54](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/pull/54),
  [#89](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/pull/89),
  and [#92](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/pull/92)
  is the safer successor.
- Filesystem operations use canonical denied paths, WordPress capability and
  modification boundaries, symlink controls, and blocked PHP deletion in
  [`filesystem-abilities.php`](../../includes/abilities/filesystem-abilities.php).
  Authored role operations retain their ceiling in
  [`user-abilities.php`](../../includes/abilities/user-abilities.php), covered
  by [`AuthoredAbilitySecurityTest`](../../tests/Unit/AuthoredAbilitySecurityTest.php).
- Fluent secret redaction and SSRF controls use the shared
  [`CompoundSecretPolicy`](../../src/McpAdapter/Infrastructure/Redaction/CompoundSecretPolicy.php),
  [`DnsResolutionPolicy`](../../src/Security/DnsResolutionPolicy.php), and
  [`GlobalIpAddress`](../../src/Security/GlobalIpAddress.php), with
  [`FluentSecretRedactionTest`](../../tests/Unit/FluentSecretRedactionTest.php)
  and [`SafeFetchSecurityTest`](../../tests/Unit/SafeFetchSecurityTest.php).
- Package and CI successors are
  [`build-plugin-zip.sh`](../../bin/build-plugin-zip.sh),
  [`verify-plugin-zip.sh`](../../bin/verify-plugin-zip.sh),
  [`wordpress-package-smoke.sh`](../../bin/wordpress-package-smoke.sh), and
  [`release-readiness.yml`](../../.github/workflows/release-readiness.yml).
  Their history includes [#43](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/pull/43),
  [#56](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/pull/56),
  and [#66](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/pull/66).
  Definitions were inspected only; no package or CI run is claimed.

## Focused verification

At baseline `fb391ed`, PHP 8.5 focused unit filters passed: **306 tests, 1,554
assertions**. They covered `TurnEngineTest`, `Issue49RuntimeReadsTest`,
`JobExecutionGuardTest`, Knowledge REST/admin/publish contracts,
`AuthoredAbilitySecurityTest`, `FluentSecretRedactionTest`, `PermissionStoreTest`,
`AbilityNameTest`, and `SafeFetchSecurityTest`.

Focused adapter filters passed: **96 tests, 254 assertions**. They covered
session management and HTTP contracts, execute-ability scope enforcement, OAuth
storage failure, rendered-scope nonces, and atomic rate/counter storage.

The fresh PHP 8.5.0 commands were:

```sh
vendor/bin/phpunit --testsuite Unit --filter 'TurnEngineTest|Issue49RuntimeReadsTest|JobExecutionGuardTest|KnowledgeDocumentsRestContractTest|KnowledgeAdminContractsTest|KnowledgePublishAuthorizationTest|AuthoredAbilitySecurityTest|FluentSecretRedactionTest|PermissionStoreTest|AbilityNameTest|SafeFetchSecurityTest' --do-not-cache-result --cache-directory /private/tmp/mycelium-reconciliation-phpunit-cache
vendor/bin/phpunit -c phpunit-adapter.xml.dist --filter 'SessionManagerTest|HttpSessionContractTest|ExecuteAbilityScopeEnforcementTest|OAuthStorageFailureTest|RenderedScopeNonceTest|RateLimiterAtomicTest|CounterStoreTest' --do-not-cache-result --cache-directory /private/tmp/mycelium-reconciliation-adapter-cache
pnpm --dir kl-admin test
git diff --check
```

Relative-link validation passed for the ten changed or new Markdown files.

`pnpm --dir kl-admin test` passed **77 tests, zero failures/skips** in the
equipped main checkout. The same attempt in the task checkout first reported
19 passing tests and two module-load failures because its local `pinia`/
`node_modules` setup was incomplete. No dependencies were installed for this
documentation review.

Relevant current source and test evidence includes:

- [`TurnEngine.php`](../../src/Loop/TurnEngine.php),
  [`CostBudgetMeter.php`](../../src/Loop/CostBudgetMeter.php), and
  [`TurnEngineTest.php`](../../tests/Unit/TurnEngineTest.php) for batching,
  budget and compaction behavior.
- [`Document.php`](../../src/AbilitiesForAI/Knowledge/Document.php) and
  [`Issue49RuntimeReadsTest.php`](../../tests/Unit/Issue49RuntimeReadsTest.php)
  for complete and fail-closed runtime reads.
- [`KnowledgeDocumentsRestContractTest.php`](../../tests/Unit/KnowledgeDocumentsRestContractTest.php),
  [`KnowledgeAdminContractsTest.php`](../../tests/Unit/KnowledgeAdminContractsTest.php),
  and [`pagination.test.js`](../../kl-admin/tests/pagination.test.js) for the
  Knowledge collection surface.
- [`SessionManagerTest.php`](../../tests/Adapter/Unit/Transport/Infrastructure/SessionManagerTest.php)
  and [`ExecuteAbilityScopeEnforcementTest.php`](../../tests/Adapter/Unit/Abilities/ExecuteAbilityScopeEnforcementTest.php)
  for adapter/session scope evidence.

The full Unit and adapter suites, contracts/red-green checks, asset build and
asset verification, package smoke, live OAuth/provider tests, and founder
acceptance were not rerun. No package, release, merge, deployment, or
publication authority is implied.

## Studio and role evidence

Studio remains linked to clean main; it was not relinked in this pass. Its HTTP
response reports PHP 8.2.33 while its WP-CLI reports PHP 8.4.25. This confirms
two interpreters, not a compatibility result. The old design fixture containers
`mycelium-design-web-1` and `mycelium-design-db-1` stopped after a timeout
(exit 137); their containers and volumes are retained. Restoration and data
integrity have not been tested. Studio's database remains running.

Native tool definitions exposed the reviewer, implementer, and explorer target
mappings as `gpt-6-astra`/high, `gpt-5.6-terra`/high, and
`gpt-5.6-luna`/medium. The invoked native role names were
`mycelium_wp_adversarial_reviewer`, `mycelium_wp_implementer`, and
`mycelium_wp_repository_explorer`; their outputs were reviewed. Their canonical
role IDs are, respectively,
`mycelium-wordpress.ai-role.independent-adversarial-reviewer`,
`mycelium-wordpress.ai-role.scoped-implementer`, and
`mycelium-wordpress.ai-role.repository-runtime-explorer`. Repository TOML
targets match those exposed native definitions. The explorer target differs
from the current AGENTS preference for GPT-6 Luna; the fixed role interface was
used without a silent override. One temporary implementer capacity retry
recovered without role substitution. An actual executing model was not
independently measured, and no model-configuration change occurred here.

## Review outcome

Principal evidence and diff review passed. Independent alignment, semantic
archive, and final documentation review found no unresolved blocking findings
and supports retiring the four archive lanes while retaining their provenance;
the separate abilities origins/OAuth investigation remains paused. The
documented verification limits remain. A merge requires J's separate
authority.
