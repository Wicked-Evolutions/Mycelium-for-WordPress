<?php
/**
 * Plugin Name: Mycelium
 * Plugin URI:  https://github.com/Wicked-Evolutions/mycelium
 * Description: Mycelium by Wicked Evolutions is the AI Operation Layer for WordPress: the second-generation consolidation of Abilities for AI, Abilities for Fluent Plugins, and Abilities MCP Adapter into one product. It exposes WordPress operations to AI clients through the WordPress Abilities API and the Model Context Protocol.
 * Version: 0.1.0
 * Author: Wicked Evolutions
 * Author URI: https://wickedevolutions.com
 * Copyright: Copyright (C) 2026 Wicked Evolutions
 * Requires PHP: 8.2
 * Requires at least: 6.9
 * Network: true
 *
 * License: TBD — Slot 4 (license header) deferred per the ratified Stage 1 ledger.
 *          The official GPL-2.0-or-later header line wires in at release, with the
 *          LICENSE file, once Slot 4 is ratified. Do not assume a license is set.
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
	define( 'MYCELIUM_VERSION', '0.1.0' );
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
			$prefix = 'WickedEvolutions\\Mycelium\\';
			if ( strpos( $class, $prefix ) !== 0 ) {
				return;
			}
			$relative = substr( $class, strlen( $prefix ) );
			$file     = MYCELIUM_PATH . 'src/' . str_replace( '\\', '/', $relative ) . '.php';
			if ( file_exists( $file ) ) {
				require_once $file;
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

// ── 4. Host services ─────────────────────────────────────────────────────────
// Permission store (Slot 5) and license manager arrive as injected gate
// callables in later stages. Seam reserved; nothing to boot yet.

// ── 5. Module / category registration (wp_abilities_api_categories_init) ─────
// Categories MUST register before the abilities that reference them. The merged
// category manifest (category derivation as DATA, not string manipulation)
// hooks here in a later stage.
add_action(
	'wp_abilities_api_categories_init',
	static function () {
		/**
		 * Fires when Mycelium registers its ability categories.
		 *
		 * Seam: the merged category manifest hooks here in a later stage.
		 */
		do_action( 'mycelium_register_categories' );
	}
);

// ── 6. Abilities (wp_abilities_api_init) ─────────────────────────────────────
add_action(
	'wp_abilities_api_init',
	static function () {
		/**
		 * Fires when Mycelium registers its abilities.
		 *
		 * Seam: the merged ability modules hook here in a later stage, each
		 * driving a Core\Registrar instance.
		 */
		do_action( 'mycelium_register_abilities' );
	}
);

// ── 7. Subsystem seams (Knowledge Layer, MCP early boot, admin shell) ────────
// Knowledge Layer boot seam — schema migration + read/write abilities (later stage).
// MCP subsystem early boot seam — the Abilities MCP Adapter projection layer
// boots early (before ability registration completes) in a later stage.
// Admin shell seam — the consolidated admin dashboard mounts here under is_admin().
if ( is_admin() ) {
	/**
	 * Fires when Mycelium boots its admin shell.
	 *
	 * Seam: the consolidated admin dashboard mounts here in a later stage.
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
		// Seam: per-site permission defaults + Knowledge Layer table creation
		// land here in later stages.
		wp_cache_flush();
	}
);

register_deactivation_hook(
	__FILE__,
	static function () {
		wp_cache_flush();
	}
);

// ── 9. Updater / license seam (stub) ─────────────────────────────────────────
// The plugin updater + license manager wire in at release. The real product ID
// (Slot 3) and license key callback are deferred — this is a structural seam so
// the boot order is stable before those land. No updater is instantiated yet.
