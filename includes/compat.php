<?php
/**
 * Backward-Compatible Aliases — compat seam.
 *
 * This is the single migration point for the three consolidated plugins
 * (Abilities for AI, Abilities for Fluent Plugins, Abilities MCP Adapter).
 * Legacy class and function aliases land here so the existing ability module
 * files re-register through Mycelium without modification.
 *
 * Provides (later stages):
 *   1. Legacy Registrar class aliases — e.g.
 *      class_alias( \WickedEvolutions\Mycelium\Core\Registrar::class, 'Abilities_For_AI_Registrar' );
 *   2. Procedural function aliases for any renamed helpers.
 *
 * Load order: after the autoloader, before any module files.
 * Empty for Stage 1 — the merged module files arrive in later stages.
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

// Seam: legacy class / function aliases land here in a later stage.
