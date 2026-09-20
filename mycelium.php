<?php
/**
 * Plugin Name: Mycelium
 * Plugin URI:  https://github.com/Wicked-Evolutions/mycelium
 * Description: Mycelium by Wicked Evolutions is the AI Operation Layer for WordPress: the second-generation consolidation of Abilities for AI, Abilities for Fluent Plugins, and Abilities MCP Adapter into one product. It exposes WordPress operations to AI clients through the WordPress Abilities API and the Model Context Protocol.
 * Version: 0.2.0-dev.10
 * Author: Wicked Evolutions
 * Author URI: https://wickedevolutions.com
 * Copyright: Copyright (C) 2026 Wicked Evolutions
 * Requires PHP: 8.2
 * Requires at least: 6.9
 * Network: true
 *
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

/*
 * ─────────────────────────────────────────────────────────────────────────────
 * BOOT ORDER CONTRACT (the merged-plugin boot order, encoded as file structure)
 * ─────────────────────────────────────────────────────────────────────────────
 *   1. constants
 *   2. autoloader (Composer PSR-4 + spl fallback)
 *   3. compat shims (empty seam for now)
 *   4. host services
 *   5. module / category registration   (wp_abilities_api_categories_init)
 *   6. abilities                        (wp_abilities_api_init)
 *   7. seam markers: Knowledge Layer boot, MCP subsystem early boot, admin shell
 *   8. activation / deactivation hooks
 *   9. updater / license seam (stub — real product ID wires at release, Slot 3)
 *
 * Each numbered section below maps 1:1 to a step. Stages after Stage 1 fill the
 * seams; the order itself is the contract and must not be reshuffled.
 * ─────────────────────────────────────────────────────────────────────────────
 */

// ── 1. Constants ─────────────────────────────────────────────────────────────
// Guarded with ! defined() — the WordPress updater can re-include this file
// mid-request; redefining a constant would emit a notice.
if ( ! defined( 'MYCELIUM_VERSION' ) ) {
	define( 'MYCELIUM_VERSION', '0.2.0-dev.10' );
}
if ( ! defined( 'MYCELIUM_PATH' ) ) {
	define( 'MYCELIUM_PATH', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'MYCELIUM_URL' ) ) {
	define( 'MYCELIUM_URL', plugin_dir_url( __FILE__ ) );
}

// ── 2. Autoloader (Composer PSR-4, with graceful spl fallback) ───────────────
// CI release ZIPs always include vendor/; the fallback is for dev clones that
// have not run `composer install`. Same proven pattern as the alpha plugins.
$mycelium_autoloader = MYCELIUM_PATH . 'vendor/autoload.php';
if ( file_exists( $mycelium_autoloader ) ) {
	require_once $mycelium_autoloader;
} else {
	spl_autoload_register(
		static function ( $class ) {
			// Three PSR-4 prefixes, all rooted under src/ (mirrors composer.json):
			//   WickedEvolutions\Mycelium\      -> src/
			//   WickedEvolutions\McpAdapter\    -> src/McpAdapter/  (Stage 3 — the
			//     Abilities MCP Adapter subsystem moved with its namespace
			//     preserved byte-identically; only the PSR-4 base dir differs).
			//   WickedEvolutions\AbilitiesForAI\ -> src/AbilitiesForAI/ (Stage 5 —
			//     the Knowledge Layer subsystem moved with its
			//     WickedEvolutions\AbilitiesForAI\Knowledge namespace preserved
			//     byte-identically; only the PSR-4 base dir differs).
			$prefixes = array(
				'WickedEvolutions\\Mycelium\\'      => 'src/',
				'WickedEvolutions\\McpAdapter\\'    => 'src/McpAdapter/',
				'WickedEvolutions\\AbilitiesForAI\\' => 'src/AbilitiesForAI/',
			);
			foreach ( $prefixes as $prefix => $base_dir ) {
				if ( strpos( $class, $prefix ) !== 0 ) {
					continue;
				}
				$relative = substr( $class, strlen( $prefix ) );
				$file     = MYCELIUM_PATH . $base_dir . str_replace( '\\', '/', $relative ) . '.php';
				if ( file_exists( $file ) ) {
					require_once $file;
				}
				return;
			}
		}
	);
}

// ── 3. Compat shims (empty seam) ─────────────────────────────────────────────
// Legacy class/function aliases for the three consolidated plugins land here so
// the 1,498 existing abilities re-register without touching their module files.
// Empty for Stage 1 — the merged module files arrive in later stages.
$mycelium_compat = MYCELIUM_PATH . 'includes/compat.php';
if ( file_exists( $mycelium_compat ) ) {
	require_once $mycelium_compat;
}

// Core ability-library module manifests (Stage 2.1). Declares one Module per
// in-scope category (categories as manifest DATA) on mycelium_register_modules,
// so the module registry registers them in Phase 1. Required before the shared
// registry is first built below (it fires mycelium_register_modules on init).
$mycelium_modules = MYCELIUM_PATH . 'includes/modules.php';
if ( file_exists( $mycelium_modules ) ) {
	require_once $mycelium_modules;
}

// Abilities for Fluent Plugins suite module manifests (Stage 2.2). Declares one
// Module per Fluent category (13 product modules + the cross-module `fluent`
// category) on mycelium_register_modules, each detected by its Fluent product
// version constant (the cross-module category by the "any product active" rule).
$mycelium_fluent_modules = MYCELIUM_PATH . 'includes/modules-fluent.php';
if ( file_exists( $mycelium_fluent_modules ) ) {
	require_once $mycelium_fluent_modules;
}

// Third-party vendor suite module manifests (Stage 2.3). Declares one Module per
// vendor suite category (astra, spectra, presto-player, surecart), each detected
// by the symbol its alpha suite loader actually checks (ASTRA_THEME_VERSION /
// UAGB_Loader / PrestoPlayer\Plugin / SURECART_PLUGIN_FILE — two constants, two
// classes), so the registry registers each detected suite's category in Phase 1.
$mycelium_suite_modules = MYCELIUM_PATH . 'includes/modules-suites.php';
if ( file_exists( $mycelium_suite_modules ) ) {
	require_once $mycelium_suite_modules;
}

// Provider capability overlay (Stage A2 / B2 backend — ledger Slot 23 seam).
// Registers the tool-capable OpenRouter provider ahead of the vendor adapter's
// init-5 registration; fully guarded, no-op when the AI Client or the adapter
// is absent. Overlay fills gaps, metadata wins.
$mycelium_provider_overlay = MYCELIUM_PATH . 'includes/provider-overlay.php';
if ( file_exists( $mycelium_provider_overlay ) ) {
	require_once $mycelium_provider_overlay;
}

// Knowledge Layer module manifest (Stage 5 — Arc 2). Declares the one `knowledge`
// Module (always-active core surface, detection null) on mycelium_register_modules
// so the registry registers its category in Phase 1. The byte-faithful Knowledge
// Layer ability files register their abilities in Phase 2 through the namespaced
// WickedEvolutions\AbilitiesForAI\Core\Registrar compat shim (includes/compat-
// knowledge.php, required by includes/compat.php below).
$mycelium_knowledge_modules = MYCELIUM_PATH . 'includes/modules-knowledge.php';
if ( file_exists( $mycelium_knowledge_modules ) ) {
	require_once $mycelium_knowledge_modules;
}

// Skills + Agents module manifests (Stage 6 — issue #17). Declares the two NEW
// Mycelium-native `skills` + `agents` Modules (always-active core surfaces,
// detection null) on mycelium_register_modules so the registry registers their
// categories in Phase 1. Their management ability files register their abilities
// in Phase 2 through the kernel Core\Registrar (the loader is required below).
// These two manifests are what the Slot 5 PermissionStore derives its two new
// known-modules from — a new module cannot ship ungated because it cannot ship
// without a manifest (the Slot 6 machinery proving itself on new surface).
$mycelium_skills_agents_modules = MYCELIUM_PATH . 'includes/modules-skills-agents.php';
if ( file_exists( $mycelium_skills_agents_modules ) ) {
	require_once $mycelium_skills_agents_modules;
}

// The ability-library loader function (the moved Abilities for AI core library:
// support helpers + the 24 byte-faithful ability files). Invoked after the
// sibling guard boots (step 4b) so its should_register() gating is authoritative.
$mycelium_abilities_loader = MYCELIUM_PATH . 'includes/abilities-loader.php';
if ( file_exists( $mycelium_abilities_loader ) ) {
	require_once $mycelium_abilities_loader;
}

// The Abilities for Fluent Plugins suite loader (Stage 2.2): the ported support
// infrastructure (the 55 fluent_abilities_*() compat globals) + the byte-faithful
// Fluent module ability files, with the special-case routing table moved
// verbatim. Invoked after the sibling guard boots (step 4c) so its
// should_register() gating is authoritative; each module entry file is guarded
// by its Fluent product detection constant.
$mycelium_fluent_loader = MYCELIUM_PATH . 'includes/abilities/fluent/loader.php';
if ( file_exists( $mycelium_fluent_loader ) ) {
	require_once $mycelium_fluent_loader;
}

// The third-party vendor suites loader (Stage 2.3): the byte-faithful Astra,
// Spectra, Presto Player, and SureCart ability files, each behind its own vendor
// detection symbol. Invoked after the sibling guard boots (step 4e) to schedule
// plugin integrations after plugins_loaded and Astra after after_setup_theme.
$mycelium_suites_loader = MYCELIUM_PATH . 'includes/abilities/suites/loader.php';
if ( file_exists( $mycelium_suites_loader ) ) {
	require_once $mycelium_suites_loader;
}

// The Abilities MCP Adapter subsystem boot wiring (Stage 3 — the security
// boundary). Defines mycelium_boot_mcp_adapter_subsystem(): the byte-faithful
// AuthorizationServer early boot (DB migration, OAuth route interception, bearer
// auth), the default-server config + MCP server construction (built strictly
// after registry population on the synthetic mcp_adapter_init), the 7 settings/*
// abilities, admin pages, and cron wiring. The 108 moved src/McpAdapter/** classes
// keep their WickedEvolutions\McpAdapter\ namespace; this glue file replaces the
// standalone plugin-root boot. Invoked at the step-7 subsystem seam (after the
// sibling guard boots) so its should_register() + setting gating is authoritative.
$mycelium_mcp_adapter = MYCELIUM_PATH . 'includes/mcp-adapter.php';
if ( file_exists( $mycelium_mcp_adapter ) ) {
	require_once $mycelium_mcp_adapter;
}

// The Knowledge Layer subsystem boot wiring (Stage 5 — Arc 2, operational memory).
// Defines mycelium_boot_knowledge_layer(): the byte-faithful Schema migration
// (existing-data-safe, plugins_loaded:5 + activation + new-subsite), the moved
// knowledge ability files (Phase 2 through the namespaced Registrar compat shim),
// the abilities-kl/v1 REST controllers, the kl_activity/kl_boundary table sink
// swapped into the Stage 1 ActivityListener seam (issue #6 closing), and the SPA
// asset enqueue on the cockpit Knowledge page. The 19 moved
// src/AbilitiesForAI/Knowledge/** classes keep their WickedEvolutions\AbilitiesForAI
// namespace; this glue file replaces the standalone plugin's inline Knowledge boot.
// Invoked at the step-7 Knowledge Layer seam (after the sibling guard boots) so its
// should_register() gating is authoritative.
$mycelium_knowledge = MYCELIUM_PATH . 'includes/knowledge.php';
if ( file_exists( $mycelium_knowledge ) ) {
	require_once $mycelium_knowledge;
}

// The Skills + Agents + Approvals management ability-file loader (Stage 6 —
// issue #17; extended Stage 7b — issue #21). Defines
// mycelium_load_skills_agents_abilities(): the Mycelium-native ability files
// (skills-abilities.php + agents-abilities.php + approvals-abilities.php) register
// their abilities in Phase 2 through the kernel Core\Registrar. Invoked after the
// sibling guard boots (step 4f below) so its should_register() gating is
// authoritative. Categories are owned by includes/modules-skills-agents.php
// (Phase 1).
$mycelium_skills_agents_loader = MYCELIUM_PATH . 'includes/abilities/skills-agents-loader.php';
if ( file_exists( $mycelium_skills_agents_loader ) ) {
	require_once $mycelium_skills_agents_loader;
}

// ── 4. Host services ─────────────────────────────────────────────────────────
// The license manager arrives as an injected gate callable at release (Slot 3).
// The permission store (Slot 5) is wired below as the ONE permission source of
// truth — its `is_ability_enabled()` is the real implementation of the kernel
// Registrar's injected permission gate.
//
if ( ! function_exists( 'mycelium_license_is_active' ) ) {
	/**
	 * Report the commercial-license state without coupling runtime code to a
	 * retired product's license manager. It remains false until the release
	 * integration supplies the status through this filter.
	 *
	 * @return bool
	 */
	function mycelium_license_is_active() {
		return (bool) apply_filters( 'mycelium_license_is_active', false );
	}
}

// The central module registry IS a host service — manifests register into it
// (later stages add the merged module set), and it drives the two-phase
// WordPress Abilities API registration below. A single shared instance is the
// source of detection/enabled state for the cockpit + permission store.
if ( ! function_exists( 'mycelium_module_registry' ) ) {
	/**
	 * The shared Core\ModuleRegistry instance.
	 *
	 * Later stages register their Module manifests here on
	 * `mycelium_register_modules`. The registry resolves detection at runtime
	 * and drives category + ability registration in the two phases below.
	 *
	 * @return \WickedEvolutions\Mycelium\Core\ModuleRegistry
	 */
	function mycelium_module_registry() {
		static $registry = null;
		if ( null === $registry ) {
			$registry = new \WickedEvolutions\Mycelium\Core\ModuleRegistry();

			/**
			 * Fires once, when the shared module registry is first built.
			 *
			 * Manifest-owning code registers its Module instances on this action:
			 *   add_action( 'mycelium_register_modules', function ( $registry ) {
			 *       $registry->register( new Module( 'crm', array( ... ) ) );
			 *   } );
			 *
			 * @param \WickedEvolutions\Mycelium\Core\ModuleRegistry $registry
			 */
			do_action( 'mycelium_register_modules', $registry );
		}
		return $registry;
	}
}

// ── 4-0. Permission store (Slot 5) — the ONE permission source of truth ──────
// Gates the 1,459 registry abilities (core library + Abilities for Fluent Plugins
// suite + the four vendor suites). Its known-module set is DERIVED from the shared
// registry (manifests are the one source — the $source_map lesson: Fluent/adapter
// categories were never in the alpha's permission_defaults and so were ungated;
// deriving from the registry closes exactly that). The Abilities MCP Adapter's 12
// control-plane abilities stay inside the adapter's own PermissionManager boundary
// (PRINCIPLES.md Principle 3) and are NOT gated here.
//
// Principle 5: WordPress capability is the BASE truth — the Registrar still emits
// `current_user_can( $capability )` as the permission_callback; this store layers
// operator opt-in on top via the injected execute-time gate.
if ( ! function_exists( 'mycelium_permission_store' ) ) {
	/**
	 * The shared Core\PermissionStore instance.
	 *
	 * @return \WickedEvolutions\Mycelium\Core\PermissionStore
	 */
	function mycelium_permission_store() {
		static $store = null;
		if ( null === $store ) {
			$store = new \WickedEvolutions\Mycelium\Core\PermissionStore( mycelium_module_registry() );
		}
		return $store;
	}
}

if ( ! function_exists( 'mycelium_permission_gate' ) ) {
	/**
	 * The injected permission-gate callable the compat adapters hand to the kernel
	 * Core\Registrar. Signature matches Registrar's `permission_gate`:
	 *   ( string $ability_name, string $module, string $op_type ): bool
	 *
	 * A thin delegate to the one store so the Registrar stays decoupled from the
	 * store class (unit tests inject their own fakes through the same seam).
	 *
	 * @return callable
	 */
	function mycelium_permission_gate() {
		return static function ( $ability_name, $module, $op_type ) {
			return mycelium_permission_store()->is_ability_enabled( $ability_name, $module, $op_type );
		};
	}
}

// ── 4a. Passive observability (activity + boundary listeners) ────────────────
// A kernel service: listeners on core's wp_before/after_execute_ability and the
// MCP Adapter's mcp_adapter_boundary_event, handing captured events to a
// pluggable Sink. Stage 1 defaults to the NullSink (discard) — no tables, no
// REST, no UI. The kl_activity table sink arrives with the Knowledge Layer move
// (Arc 2) and swaps in here via the filter WITHOUT touching the listeners.
add_action(
	'plugins_loaded',
	static function () {
		/**
		 * The observability sink. Default NullSink discards events; Arc 2 returns
		 * the kl_activity table sink. Must implement Observability\Sink.
		 *
		 * @param \WickedEvolutions\Mycelium\Observability\Sink $sink
		 */
		$sink = apply_filters(
			'mycelium_observability_sink',
			new \WickedEvolutions\Mycelium\Observability\NullSink()
		);

		( new \WickedEvolutions\Mycelium\Observability\ActivityListener( $sink ) )->register();
	},
	5
);

// ── 4b. Active-sibling guard (light coexistence) ─────────────────────────────
// Mycelium consolidates three standalone plugins; users uninstall the old ones.
// If any is still active, Mycelium must NOT register its abilities/categories —
// double-registration of the same ability name is a runtime registry collision.
// The guard short-circuits cleanly (no-op, never partial) and queues a
// persistent admin notice naming the plugin(s) to deactivate. Booted once here
// so should_register() is available to gate both registration phases below.
$mycelium_sibling_guard = new \WickedEvolutions\Mycelium\Core\SiblingGuard();
$mycelium_sibling_guard->boot();

// ── 4c. Core ability-library load (Stage 2.1) ────────────────────────────────
// Loads the moved Abilities for AI core library through the compat seam: the
// support helpers (compat globals) always, the 24 byte-faithful ability files
// only when the sibling guard permits (a still-active consolidated sibling owns
// the registry this request). Each ability file adds its own
// wp_abilities_api_init action at include time, so abilities register in Phase 2
// after the module registry's categories register in Phase 1 — the two-phase
// discipline, with categories declared as manifest data (includes/modules.php).
if ( function_exists( 'mycelium_load_core_ability_library' ) ) {
	mycelium_load_core_ability_library( $mycelium_sibling_guard );
}

// ── 4d. Fluent suite load (Stage 2.2) ────────────────────────────────────────
// Loads the moved Abilities for Fluent Plugins suite: the support helpers
// (compat globals) always, the byte-faithful module ability files only when the
// sibling guard permits AND the module's Fluent product constant is defined.
// Each module entry file adds its own wp_abilities_api_init action (or its
// sub-files register inside the parent's callback), so abilities register in
// Phase 2 after the Fluent module categories register in Phase 1
// (includes/modules-fluent.php).
if ( function_exists( 'mycelium_load_fluent_suite' ) ) {
	mycelium_load_fluent_suite( $mycelium_sibling_guard );

	// Re-scan after every plugin has loaded. A Fluent product may define its
	// detection constant after Mycelium's plugin file runs; require_once keeps
	// this repeat idempotent while closing the category-without-abilities split.
	mycelium_schedule_fluent_suite_rescan( $mycelium_sibling_guard );
}

// ── 4e. Third-party vendor suites load (Stage 2.3) ───────────────────────────
// Schedules the moved suites at the point their dependency is authoritative:
// Spectra, Presto Player, and SureCart on plugins_loaded:20; Astra on
// after_setup_theme:20. The Astra/Spectra/SureCart ability files then add their
// own wp_abilities_api_init actions; Presto retains its direct-include callback
// on that hook. One-shot guards prevent duplicate scheduling or registration.
if ( function_exists( 'mycelium_load_vendor_suites' ) ) {
	mycelium_load_vendor_suites( $mycelium_sibling_guard );
}

// ── 4f. Skills + Agents management abilities load (Stage 6) ───────────────────
// Loads the two NEW Mycelium-native ability files (skills/* + agents/*), guard
// permitting. Each self-hooks wp_abilities_api_init, so the abilities register in
// Phase 2 after their `skills` + `agents` categories register in Phase 1
// (includes/modules-skills-agents.php). These are the first genuinely-new product
// contracts (Registry First: skills/agents are managed through registered
// abilities, same as everything else).
if ( function_exists( 'mycelium_load_skills_agents_abilities' ) ) {
	mycelium_load_skills_agents_abilities( $mycelium_sibling_guard );
}

// ── 4b. Agent-job cron surface (Stage 7c — issue #23) ────────────────────────
// The JobRunner is the WP-Cron surface of the TurnEngine: it registers the shared
// `mycelium_run_agent_jobs` hook (fired per interval) and keeps a recurring event
// scheduled for each interval an enabled job uses. Guard-gated identically to the
// ability files — when a consolidated sibling owns the registry this request, the
// runner is not wired (clean no-op). The schedule sync runs on `init` (after the
// Knowledge Layer is available) so it reads the live job set, never at file scope.
if (
	$mycelium_sibling_guard->should_register()
	&& class_exists( \WickedEvolutions\Mycelium\Loop\Jobs\JobRunner::class )
) {
	$mycelium_job_runner = new \WickedEvolutions\Mycelium\Loop\Jobs\JobRunner();
	$mycelium_job_runner->register();
	if ( function_exists( 'add_action' ) ) {
		add_action(
			'init',
			static function () use ( $mycelium_job_runner ) {
				$mycelium_job_runner->sync_schedule();
			}
		);
	}
}

// ── 4c. Authenticated Fluent Messaging member bridge (issue #62) ─────────────
// The native vendor hook performs ID-only enqueueing; all identity/thread/agent
// discovery and model work happens in the crash-safe cron worker. Configuration
// is disabled by default and managed through registered settings abilities.
if (
	$mycelium_sibling_guard->should_register()
	&& class_exists( \WickedEvolutions\Mycelium\Loop\Chat\FluentMessagingBridge::class )
) {
	$mycelium_fluent_messaging_bridge = new \WickedEvolutions\Mycelium\Loop\Chat\FluentMessagingBridge();
	$mycelium_fluent_messaging_bridge->register();
}

// ── 5. Module / category registration (wp_abilities_api_categories_init) ─────
// Phase 1 of the two-phase discipline. Categories MUST register before the
// abilities that reference them (WordPress silently drops abilities whose
// category was never registered). The module registry registers each DETECTED
// module's categories with per-module detection guards — category slugs are
// manifest DATA, never derived from a module slug by string manipulation.
add_action(
	'wp_abilities_api_categories_init',
	static function () use ( $mycelium_sibling_guard ) {
		// Clean short-circuit: an active sibling means another plugin owns the
		// registry this request; registering here would collide.
		if ( ! $mycelium_sibling_guard->should_register() ) {
			return;
		}

		mycelium_module_registry()->register_categories();

		/**
		 * Fires after Mycelium registers its module categories.
		 *
		 * Seam: code that registers categories outside the manifest model (very
		 * rare — prefer a Module manifest) hooks here, still inside Phase 1.
		 */
		do_action( 'mycelium_register_categories' );
	}
);

// ── 6. Abilities (wp_abilities_api_init) ─────────────────────────────────────
// Phase 2 of the two-phase discipline. By this hook every detected module's
// categories are already registered (Phase 1 above), so abilities referencing
// them are never silently dropped. The shared module registry is passed to
// listeners so each module registers its abilities only when detected, each
// driving a Core\Registrar instance.
add_action(
	'wp_abilities_api_init',
	static function () use ( $mycelium_sibling_guard ) {
		// Same clean short-circuit as Phase 1 — never register abilities while a
		// consolidated sibling owns the registry.
		if ( ! $mycelium_sibling_guard->should_register() ) {
			return;
		}

		/**
		 * Fires when Mycelium registers its abilities.
		 *
		 * Seam: the merged ability modules hook here in a later stage. The shared
		 * registry is passed so a module can gate on its own detection:
		 *   add_action( 'mycelium_register_abilities', function ( $registry ) {
		 *       if ( ! $registry->is_detected( 'crm' ) ) { return; }
		 *       // ... drive a Core\Registrar for the crm module.
		 *   } );
		 *
		 * Canonical vocabulary (agents-api, Stage C2): the `mycelium_register_*` /
		 * `mycelium_boot_admin` hooks are plugin-bootstrap infrastructure — they have
		 * NO agents-api canonical target (agents-api's `wp_agents_api_init` is an
		 * agent-registration window; Mycelium registers agents via kl_documents
		 * storage, not a hook). They are unreleased (NOT in the frozen
		 * contracts/fixtures/hooks-and-options.json surface) but have nothing to mirror
		 * to, so they are held unchanged. The canonical loop-event hook
		 * (`agents_api_loop_event`) is ABSENT here — the typed lifecycle emitter is
		 * Stage C4. See NOTE — C2 Vocabulary Symbol Map (Mycelium → agents-api).
		 *
		 * @param \WickedEvolutions\Mycelium\Core\ModuleRegistry $registry
		 */
		do_action( 'mycelium_register_abilities', mycelium_module_registry() );
	}
);

// ── 7. Subsystem seams (Knowledge Layer, MCP early boot, admin shell) ────────
// Knowledge Layer boot (Stage 5 — Arc 2). Schema migration (existing-data-safe),
// the moved knowledge abilities + REST surface, the kl_activity/kl_boundary table
// sink into the Stage 1 ActivityListener seam, and the SPA enqueue on the cockpit
// Knowledge page. Gated by the sibling guard (no double migration / REST / sink
// when a standalone Abilities for AI is active). Booted here so the table sink
// filter is in place before the ActivityListener resolves it on plugins_loaded:5.
if ( function_exists( 'mycelium_boot_knowledge_layer' ) ) {
	mycelium_boot_knowledge_layer( $mycelium_sibling_guard );
}

// MCP subsystem early boot (Stage 3 — the security boundary). The Abilities MCP
// Adapter projection layer boots early and independently: AuthorizationServer's
// route interception (init priority 0), DB migration (plugins_loaded:10), and
// bearer auth (determine_current_user:20) are registered now, before ability
// registration completes; the MCP SERVER is built strictly after registry
// population (deferred to the synthetic mcp_adapter_init on rest_api_init:15).
// Gated by the sibling guard (no double OAuth interception / double migration
// when a standalone adapter is active) and the connection-layer setting (default
// ON). Boots here so the OAuth surface is up before any REST request is routed,
// while the registry-population ordering for the server is preserved.
if ( function_exists( 'mycelium_boot_mcp_adapter_subsystem' ) ) {
	mycelium_boot_mcp_adapter_subsystem( $mycelium_sibling_guard );
}

// Admin shell seam — the consolidated admin dashboard mounts here under is_admin().
if ( is_admin() ) {
	// Cockpit shell v1 (Stage 4, issue #14) — one "Mycelium" admin menu housing
	// the three moved surfaces (Abilities & Permissions, Knowledge Layer SPA
	// mount point, MCP Adapter) + legacy slug redirects. IA only; the adapter
	// page is re-parented as a submenu (its `mcp-adapter` slug preserved), so
	// this is purely additive and touches no adapter code.
	\WickedEvolutions\Mycelium\Admin\CockpitShell::register( $mycelium_sibling_guard );
	\WickedEvolutions\Mycelium\Admin\LegacyMenuRedirector::register();

	/**
	 * Fires when Mycelium boots its admin shell.
	 *
	 * Seam: downstream surfaces hook here to mount under the cockpit.
	 */
	do_action( 'mycelium_boot_admin' );
}

// ── 8. Activation / deactivation hooks ───────────────────────────────────────
register_activation_hook(
	__FILE__,
	static function ( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			update_site_option( 'mycelium_version', MYCELIUM_VERSION );
		} else {
			update_option( 'mycelium_version', MYCELIUM_VERSION );
		}
		// Stage 3: the Abilities MCP Adapter's OAuth cleanup cron must be scheduled
		// on the Mycelium plugin-root file (this hook), NOT the moved subsystem glue
		// file — WordPress activation hooks key on the main plugin file. The
		// standalone scheduled it on its own plugin-root activation; the consolidated
		// equivalent lives here. (The init:25 OAuthCleanup::schedule in
		// includes/mcp-adapter.php also schedules it on every request, covering
		// updates — this activation call mirrors the standalone's first-activate
		// scheduling.) Guarded: the subsystem class only exists when its src moved.
		if ( class_exists( \WickedEvolutions\McpAdapter\Auth\OAuth\OAuthCleanup::class ) ) {
			\WickedEvolutions\McpAdapter\Auth\OAuth\OAuthCleanup::schedule();
		}

		// Stage 5: Knowledge Layer table creation + seed, byte-faithful to the
		// alpha activation block (minus the legacy abilities_for_ai_permissions
		// default-set — Mycelium's one permission store owns per-site defaults,
		// ledger Slot 5). Existing-data-safe: Schema::up() runs idempotent DDL,
		// verifies all tables + idx_fulltext, and only then writes kl_schema_version.
		// Seeder::seed() runs only after that succeeds and is itself idempotent.
		// On a network-wide activation, create per site (the alpha pattern).
		if ( class_exists( \WickedEvolutions\AbilitiesForAI\Knowledge\Schema::class ) ) {
			if ( is_multisite() && $network_wide ) {
				$mycelium_site_ids = function_exists( 'get_sites' )
					? get_sites( array( 'fields' => 'ids', 'number' => 0 ) )
					: array();
				foreach ( $mycelium_site_ids as $mycelium_site_id ) {
					switch_to_blog( (int) $mycelium_site_id );
					try {
						$mycelium_schema_ready = \WickedEvolutions\AbilitiesForAI\Knowledge\Schema::up();
						if ( $mycelium_schema_ready && class_exists( \WickedEvolutions\AbilitiesForAI\Knowledge\Seeder::class ) ) {
							\WickedEvolutions\AbilitiesForAI\Knowledge\Seeder::seed();
						}
					} finally {
						restore_current_blog();
					}
				}
			} else {
				$mycelium_schema_ready = \WickedEvolutions\AbilitiesForAI\Knowledge\Schema::up();
				if ( $mycelium_schema_ready && class_exists( \WickedEvolutions\AbilitiesForAI\Knowledge\Seeder::class ) ) {
					\WickedEvolutions\AbilitiesForAI\Knowledge\Seeder::seed();
				}
			}
		}

		wp_cache_flush();
	}
);

register_deactivation_hook(
	__FILE__,
	static function () {
		// Stage 3: byte-faithful to the standalone adapter deactivation — unschedule
		// the trusted-proxy Cloudflare-IP refresh and the OAuth cleanup cron so no
		// orphaned events survive deactivation. Guarded on the moved subsystem
		// classes existing.
		if ( class_exists( \WickedEvolutions\McpAdapter\RateLimit\TrustedProxyResolver::class )
			&& function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_unschedule_event' )
		) {
			$timestamp = wp_next_scheduled( \WickedEvolutions\McpAdapter\RateLimit\TrustedProxyResolver::CRON_HOOK );
			if ( $timestamp ) {
				wp_unschedule_event( $timestamp, \WickedEvolutions\McpAdapter\RateLimit\TrustedProxyResolver::CRON_HOOK );
			}
		}
		if ( class_exists( \WickedEvolutions\McpAdapter\Auth\OAuth\OAuthCleanup::class ) ) {
			\WickedEvolutions\McpAdapter\Auth\OAuth\OAuthCleanup::unschedule();
		}
		if ( class_exists( \WickedEvolutions\Mycelium\Loop\Chat\FluentMessagingBridge::class ) ) {
			\WickedEvolutions\Mycelium\Loop\Chat\FluentMessagingBridge::unschedule();
		}
		wp_cache_flush();
	}
);

// ── 9. Updater / license seam (stub) ─────────────────────────────────────────
// The plugin updater + license manager wire in at release. The real product ID
// (Slot 3) and license key callback are deferred — this is a structural seam so
// the boot order is stable before those land. No updater is instantiated yet.
