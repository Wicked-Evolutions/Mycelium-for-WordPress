# Ability inventory and behavior verification

Use the emitted inventory to see what the registry declares. Use a disposable
execution test to see what a callback does with representative data.

## Reading the inventory

- `permission_operation` is the MCP permission class resolved by
  `PermissionManager::get_permission()`. A valid explicit permission comes
  before the annotation fallback. Abilities with neither a permission nor
  relevant flags default to read under that resolver.
- `readonly`, `destructive`, and `idempotent` report the registered flags.
  A null value means no flag was declared. A destructive callback can have
  write permission. A read-class dispatcher can run a permitted write target.
- `operation` is the existing contract comparison field. It normally matches
  `permission_operation`. The two MCP Adapter dispatchers carry a labeled
  `contract_operation` to preserve the frozen predecessor fixture. Use
  `permission_operation` for current inventory totals and analysis.

The [emission workflow](../../.github/workflows/ci.yml) verifies these fields
for core, Knowledge, Fluent in both FluentPlayer editions, vendor suites,
MCP Adapter, and Mycelium-native registrations. Its checks exercise the
permission fallback and intentional classification of a small number of
representative declarations. Mutation controls verify detection of wrong
permission, misleading flags, unlabeled historical values, and missing entries.
The inventory uses conditional registration harnesses and reflects the vendor
guards each harness enables.

## Checking behavior

The [package smoke](../../bin/wordpress-package-smoke.sh) runs the
[core effects fixture](../../tests/Integration/AbilityBehavior/core-effects.php)
on disposable WordPress and MariaDB. It executes the registered post read,
settings update, and post deletion callbacks. It samples stored fixture state,
repeats the read and update, and checks WordPress and Mycelium permissions.
It also runs one allowed write through the single MCP dispatcher and exercises
an allowed read and a rejected nested dispatcher through the batch callback.
Controlled writes, repeated increments, and deletion prove the state checker
can catch contradictions even when a callback reports success.

Run the emission steps from the workflow for inventory checks and
`bin/wordpress-package-smoke.sh /absolute/path/to/test-package.zip` for the
runtime checks. The runtime sample observes the seeded post and option. It
does not cover all routes, vendor callbacks, observability writes, filesystem
effects, or deferred work. The FluentCRM replacement and Fluent Boards promotion
are declaration checks here. Their callback coverage depends on the
vendor-boundary tests for those abilities.

For deeper coverage, follow the registered callback through its delegates,
hooks, and external services. Seed a disposable fixture and choose assertions
for the state the permission or annotation promises to protect. Check one
eligible call and at least one denial with input that would otherwise change
that state. For an idempotency claim, compare durable effects after repeating
the same input. Add a negative control that introduces the effect the test
should reject. Document the exercised data, branches, and unobserved effects.
