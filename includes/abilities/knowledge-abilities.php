<?php
/**
 * Knowledge Abilities — Auto-loader for .md knowledge docs.
 *
 * Scans the plugin's knowledge/ directory for .md files and registers each
 * as a read-only, free-tier ability under the "knowledge" category.
 *
 * Adding a new knowledge doc is as simple as dropping a .md file in knowledge/.
 * File name becomes the ability slug: getting-started.md → knowledge/getting-started
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package Abilities_For_AI
 */

defined( 'ABSPATH' ) || exit;

/*
 * ─────────────────────────────────────────────────────────────────────────────
 * FLAGGED DIVERGENCE (Stage 5 — Knowledge Layer subsystem move)
 * ─────────────────────────────────────────────────────────────────────────────
 * Byte-faithful to Abilities for AI v1.9.5 EXCEPT two move-required changes, both
 * of the class the Stage 2.1 core library and Stage 3 adapter glue established:
 *
 *   1. The direct `wp_register_ability_category( 'knowledge', … )` call (the only
 *      core category the alpha registered HERE rather than in the central
 *      includes/ability-categories.php) is REMOVED. In Mycelium every category is
 *      manifest DATA registered in Phase 1 by Core\ModuleRegistry — the `knowledge`
 *      module manifest (includes/modules-knowledge.php) carries the byte-faithful
 *      label + description. Registering it here too would duplicate-register the
 *      category. The two-phase discipline is preserved (manifest registers the
 *      category on wp_abilities_api_categories_init before this file's abilities
 *      register on wp_abilities_api_init).
 *   2. The `.md` filesystem-fallback loader's plugin path (below) reads from
 *      MYCELIUM_PATH instead of ABILITIES_FOR_AI_PATH — the consolidated plugin
 *      root. ABILITIES_FOR_AI_PATH is NOT defined in Mycelium (the
 *      ABILITIES_FOR_AI_* constants are the SiblingGuard's standalone-detection
 *      signals; defining one would make Mycelium detect itself as a sibling and
 *      refuse to register). The knowledge/ seed docs moved with the subsystem.
 *
 * Everything else — slugs, schemas, meta, the fallback registration shape — is
 * unchanged.
 * ─────────────────────────────────────────────────────────────────────────────
 */

/**
 * Register knowledge abilities from .md files.
 *
 * v0.0.2+: If Knowledge Layer database tables exist, the CRUD abilities in
 * knowledge-layer-abilities.php handle everything. This filesystem loader
 * only runs as a fallback for sites that haven't upgraded yet.
 */
add_action( 'wp_abilities_api_init', function() {

	// v0.0.2+: database tables exist — CRUD abilities handle knowledge docs.
	if ( class_exists( '\WickedEvolutions\AbilitiesForAI\Knowledge\Schema' )
		&& \WickedEvolutions\AbilitiesForAI\Knowledge\Schema::tables_exist()
	) {
		return;
	}

	// Fallback: load from filesystem (v0.0.1 behavior).
	// FLAGGED DIVERGENCE (Stage 5): MYCELIUM_PATH, not ABILITIES_FOR_AI_PATH (see
	// the file header) — the knowledge/ seed docs moved with the subsystem.
	$knowledge_dir = MYCELIUM_PATH . 'knowledge/';

	if ( ! is_dir( $knowledge_dir ) ) {
		return;
	}

	$files = glob( $knowledge_dir . '*.md' );

	if ( empty( $files ) ) {
		return;
	}

	foreach ( $files as $file ) {
		$slug  = basename( $file, '.md' );
		$name  = 'knowledge/' . $slug;

		// Extract the first H1 heading as the label.
		$contents = file_get_contents( $file );
		$label    = $slug; // fallback
		if ( preg_match( '/^#\s+(.+)$/m', $contents, $matches ) ) {
			$label = trim( $matches[1] );
		}

		// Extract the first blockquote line as description.
		$description = "Knowledge doc: {$slug}";
		if ( preg_match( '/^>\s+(.+)$/m', $contents, $matches ) ) {
			$description = trim( $matches[1] );
		}

		// Capture $file in closure scope.
		$file_path = $file;

		wp_register_ability( $name, array(
			'label'            => $label,
			'compiled'    => false,
			'replaces'    => 'admin.php?page=abilities-for-ai-knowledge',
			'description'      => $description,
			'category'         => 'knowledge',
			'execute_callback' => static function() use ( $file_path, $slug ) {
				$content = file_get_contents( $file_path );
				if ( false === $content ) {
					return new \WP_Error(
						'knowledge_read_error',
						sprintf( 'Failed to read knowledge doc: %s', $slug ),
						array( 'status' => 500 )
					);
				}
				return array(
					'slug'    => $slug,
					'content' => $content,
				);
			},
			'permission_callback' => function() {
				return current_user_can( 'read' );
			},
			'output_schema' => array(
				'type'       => 'object',
				'properties' => array(
					'slug'    => array( 'type' => 'string', 'description' => 'Knowledge doc identifier' ),
					'content' => array( 'type' => 'string', 'description' => 'Full markdown content of the knowledge doc' ),
				),
			),
			'meta' => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true, 'type' => 'tool' ),
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
					'permission'  => 'read',
				),
				'tier' => 'free',
			),
		) );
	}

	// Log registration count.
	$count = count( $files );
	if ( $count > 0 ) {
		error_log( sprintf( 'Abilities for AI: Registered %d knowledge abilities (filesystem fallback)', $count ) );
	}
} );
