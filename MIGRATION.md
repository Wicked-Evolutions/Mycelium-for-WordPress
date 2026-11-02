# Moving from the standalone plugins

Mycelium replaces the earlier standalone Abilities for AI, Abilities for Fluent Plugins, and Abilities MCP Adapter plugins. It is its own plugin release; do not upgrade a standalone plugin in place.

If any standalone sibling is still active when Mycelium runs, Mycelium pauses its own ability and category registration. This prevents duplicate ability names. The pause is a clean no-op, never a fatal or partial registration, and the Mycelium admin notice names the plugin or plugins to deactivate.

## Migration order

1. Take a full database and plugin-files backup. Keep a way to restore both before deleting any standalone plugin.
2. Activate Mycelium. While a standalone sibling remains active, Mycelium stays paused and the admin notice identifies it.
3. Deactivate the named standalone sibling or siblings, then make a fresh request. Verify that Mycelium has resumed registration and that the bridge connection you rely on still works.
4. Only after that verification, uninstall the named standalone plugins. If verification fails, restore the backup and keep the standalone installation in place while investigating.

Mycelium preserves the standalone Knowledge Layer and OAuth table contracts by design. A disposable migration test verified the exact combination of Abilities for AI 1.9.5, Abilities for Fluent Plugins 1.2.0, and Abilities MCP Adapter 1.4.9 switching to Mycelium 0.2.0. It kept the same original OAuth grant, performed ordinary renewal, retained Knowledge and OAuth data, verified uninstall after the switch, and proved backup rollback.

That is evidence for this tested combination, not a promise that every older installation or credential will survive. If a bridge connection does not work after the switch, investigate and restore the previous setup as needed. Repeat authorization only when the server shows the old grant is unusable.

The disposable migration gate follows the same order: it verifies the resumed Mycelium installation while inactive sibling files are still present, then uninstalls and verifies again, and finally proves the backup rollback. Its MCP checks require a valid JSON-RPC `initialize` result, not merely an HTTP 200. A non-OAuth tables-only run is explicitly partial: every OAuth checkpoint is reported as skipped, never as passed.

Warnings for four inherited duplicate tool names recurred in the old standalone baseline, guard, and rollback phases; none were observed in Mycelium-only phases. Direct comparison of duplicate registration attempts and REST route callback multiplicity was not completed. [Issue #120](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/120) remains open for that unmeasured verification follow-up. This does not change the backup, verification, and rollback procedure above.
