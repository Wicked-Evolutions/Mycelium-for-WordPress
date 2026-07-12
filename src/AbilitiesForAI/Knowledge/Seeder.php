<?php
/**
 * Knowledge Layer — Seeder.
 *
 * Seeds starter documents on plugin activation and handles
 * migration from v0.0.1 (filesystem .md files → database).
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\AbilitiesForAI\Knowledge
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * FLAGGED DIVERGENCE (Stage 5 — Knowledge Layer subsystem move)
 * ─────────────────────────────────────────────────────────────────────────────
 * Moved byte-faithful from Abilities for AI v1.9.5 EXCEPT the two plugin-root
 * path references below (load_seed_content() + migrate_v001()), which read
 * \MYCELIUM_PATH instead of ABILITIES_FOR_AI_PATH — the consolidated plugin root.
 * Same divergence class as includes/abilities/knowledge-abilities.php's .md
 * fallback: ABILITIES_FOR_AI_PATH is NOT defined in Mycelium (the
 * ABILITIES_FOR_AI_* constants are the SiblingGuard's standalone-detection
 * signals; defining one would self-deadlock). REASON it is load-bearing here:
 * referencing an undefined constant is a FATAL Error in PHP 8, so Seeder::seed()
 * (run on the activation seam + wp_initialize_site) would crash without this fix.
 * The seed-content/ (skills) + knowledge/ (.md) source dirs moved with the
 * subsystem, so the reconciled paths resolve. Surfaced by the Stage 5 same-root
 * scan for ABILITIES_FOR_AI_PATH in the moved files; pulled into this lane's fix.
 * ─────────────────────────────────────────────────────────────────────────────
 */

namespace WickedEvolutions\AbilitiesForAI\Knowledge;

defined( 'ABSPATH' ) || exit;

class Seeder {

	/**
	 * Run the full seed sequence.
	 *
	 * Safe to call multiple times — checks for existing slugs before inserting.
	 */
	public static function seed() {
		self::seed_boot();
		self::seed_agents();
		self::seed_skills();
		self::seed_knowledge();
		self::seed_courses();
		self::seed_config();
		self::seed_templates();
		self::seed_tags();
		self::migrate_v001();
	}

	/**
	 * Seed a single document if it doesn't already exist.
	 *
	 * @param array $data Document data (must include doc_type and slug).
	 * @return object|null Created document or null if already exists.
	 */
	private static function seed_doc( $data ) {
		$existing = Document::find_by_slug( $data['doc_type'], $data['slug'] );
		if ( $existing ) {
			return null;
		}

		$data = array_merge( $data, array(
			'source' => 'plugin',
			'locked' => true,
			'status' => 'seed',
		) );

		$result = Document::create( $data );
		return is_wp_error( $result ) ? null : $result;
	}

	/**
	 * Seed the boot sequence document.
	 */
	private static function seed_boot() {
		self::seed_doc( array(
			'doc_type' => 'boot',
			'slug'     => 'startup',
			'title'    => 'Boot Sequence',
			'excerpt'  => 'Startup sequence for AI connecting to this site.',
			'content'  => self::boot_content(),
			'metadata' => array(
				'steps' => array(
					'check_sessions',
					'read_essence',
					'read_site_identity',
					'read_site_state',
					'check_agents',
					'check_capabilities',
				),
			),
		) );
	}

	/**
	 * Seed the 5 bundled agent modes (Stage 6 — issue #17).
	 *
	 * The five proven modes (Diagnostician, Publisher, Designer, Maintainer,
	 * Operator — the dev2 knowledge/boot set) ship as the bundled starter library
	 * in the convergent Agent format: AGENT.md files in seed-content/agents/ with
	 * the frozen Agent frontmatter (role, allowed/denied_abilities, assigned_skills,
	 * approval_policy, surfaces, provenance). Each is parsed through
	 * Agent::import(), which derives the resolved scope against the live registry
	 * and stores it in metadata. provenance is `bundled`.
	 *
	 * DIVERGENCE FROM THE ALPHA SHAPE (flagged, issue #17): the alpha seeded agents
	 * with an ad-hoc metadata shape (lanes / permission_level / course_requirement
	 * / behavioral_rules). Stage 6 authors the convergent Agent contract, so the
	 * bundled modes are re-expressed in the new shape. The five SLUGS and the
	 * provenance/locked/seed posture are preserved; the metadata shape is the new
	 * frozen contract. course_requirement (introduction-course gating) is NOT a
	 * field in the Agent contract — it is course/unlock state that the
	 * Introduction Course document already owns (its `unlocks_agents` list), so it
	 * is not duplicated onto the agent.
	 */
	private static function seed_agents() {
		$known = self::registry_ability_slugs();
		// Stage 7c adds `concierge` — the frontend visitor-agent SHAPE (a tiny
		// read-only scope, surfaces: [frontend], read-only policy). The shape +
		// safety assertions ship; the anonymous public-widget/REST wiring is a
		// separate security-review-requiring lane (NOT seeded behaviour here).
		$slugs = array( 'diagnostician', 'publisher', 'designer', 'maintainer', 'operator', 'concierge' );

		foreach ( $slugs as $slug ) {
			$raw = self::load_seed_content( 'agents/' . $slug . '.md' );
			if ( '' === $raw ) {
				continue;
			}
			// Import in the convergent Agent format; provenance forced to bundled.
			// Live category resolver (issue #35) so a bundled agent's stored
			// resolved_scope resolves `category/*` wildcards by registered category
			// (the natives + any category-that-differs-from-its-prefix), matching
			// what the engine resolves at run time.
			$data = \WickedEvolutions\AbilitiesForAI\Knowledge\Agent::import(
				$raw,
				$known,
				array( 'slug' => $slug, 'provenance' => 'bundled' ),
				\WickedEvolutions\Mycelium\Loop\ScopeMatcher::live_category_resolver()
			);
			self::seed_doc( $data );
		}
	}

	/**
	 * The live registry's ability slugs, for scope/required-ability resolution.
	 *
	 * Guarded on wp_get_abilities() existing (it may not at activation time, when
	 * abilities have not registered yet) — an empty set means the bundled agents'
	 * scopes resolve to empty at seed time and are re-derivable later. The stored
	 * allowed/denied patterns are the source of truth; the resolved_scope cache is
	 * advisory.
	 *
	 * @return string[]
	 */
	private static function registry_ability_slugs() {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}
		$abilities = wp_get_abilities();
		return is_array( $abilities ) ? array_keys( $abilities ) : array();
	}

	/**
	 * Seed starter skill/protocol documents.
	 *
	 * Content is loaded from seed-content/skills/*.md files to preserve
	 * full prototype fidelity. Metadata (steps, versions) matches the
	 * prototype protocols exactly.
	 */
	private static function seed_skills() {
		$skills = array(
			array(
				'slug'     => 'initial-read',
				'title'    => 'Initial Read Protocol',
				'excerpt'  => 'First contact sequence — introduces the product, runs first diagnostics, builds site ESSENCE.',
				'metadata' => array(
					'lane'    => 'system',
					'course'  => 'introduction',
					'version' => '0.3.0',
					'steps'   => array(
						'connection_check',
						'product_intro',
						'first_choice',
						'introduction_course',
						'story_read',
						'essence_synthesis',
					),
					'pacing' => true,
				),
			),
			array(
				'slug'     => 'health-check',
				'title'    => 'Health Check Protocol',
				'excerpt'  => 'System lane diagnostic — environment, plugins, cron, cache, security basics.',
				'metadata' => array(
					'lane'    => 'system',
					'course'  => 'introduction',
					'version' => '0.1.0',
					'steps'   => array( 'site_health_info', 'plugins_check', 'cron_check', 'cache_check' ),
					'pacing'  => true,
				),
			),
			array(
				'slug'     => 'content-structure',
				'title'    => 'Content Structure Protocol',
				'excerpt'  => 'Content lane diagnostic — content types, taxonomies, page hierarchy, commerce.',
				'metadata' => array(
					'lane'    => 'content',
					'course'  => 'introduction',
					'version' => '0.2.0',
					'steps'   => array( 'content_types', 'taxonomies', 'page_hierarchy', 'commerce' ),
					'pacing'  => true,
				),
			),
			array(
				'slug'     => 'theme-and-design',
				'title'    => 'Theme and Design Protocol',
				'excerpt'  => 'Structure lane diagnostic — active theme, modifications, menus, patterns.',
				'metadata' => array(
					'lane'    => 'structure',
					'course'  => 'introduction',
					'version' => '0.1.0',
					'steps'   => array( 'active_theme', 'theme_modifications', 'menu_structure', 'patterns' ),
					'pacing'  => true,
				),
			),
			array(
				'slug'     => 'end-session',
				'title'    => 'End Session Protocol',
				'excerpt'  => 'Session continuity — gather summary, update site state, write session log, verify, present.',
				'metadata' => array(
					'lane'    => 'system',
					'version' => '1.0.0',
					'steps'   => array(
						'gather_session_summary',
						'update_site_state',
						'write_session_log',
						'verify_knowledge_files',
						'present_summary',
					),
					'pacing'  => false,
				),
			),
			array(
				'slug'     => 'plugin-audit',
				'title'    => 'Plugin Audit Protocol',
				'excerpt'  => 'Deep plugin analysis — active/inactive, update status, redundancy, recommendations.',
				'metadata' => array(
					'lane'    => 'system',
					'version' => '0.1.0',
					'steps'   => array( 'list_plugins', 'check_updates', 'identify_redundancy', 'recommend' ),
					'pacing'  => true,
				),
			),
			array(
				'slug'     => 'scheduled-tasks',
				'title'    => 'Scheduled Tasks Protocol',
				'excerpt'  => 'Cron health analysis — list events, identify owners, flag anomalies.',
				'metadata' => array(
					'lane'    => 'system',
					'version' => '0.1.0',
					'steps'   => array( 'list_events', 'identify_owners', 'flag_anomalies' ),
					'pacing'  => true,
				),
			),
		);

		foreach ( $skills as $skill ) {
			$skill['content']  = self::load_seed_content( 'skills/' . $skill['slug'] . '.md' );
			$skill['doc_type'] = 'skill';
			self::seed_doc( $skill );
		}
	}

	/**
	 * Load seed content from a file in the seed-content/ directory.
	 *
	 * @param string $relative_path Path relative to seed-content/ (e.g. 'skills/initial-read.md').
	 * @return string File contents, or empty string if not found.
	 */
	private static function load_seed_content( $relative_path ) {
		// FLAGGED DIVERGENCE (#16): \MYCELIUM_PATH (see the file header) — the
		// seed-content/ dir moved with the subsystem.
		$file = \MYCELIUM_PATH . 'seed-content/' . $relative_path;
		if ( ! file_exists( $file ) ) {
			return '';
		}
		return file_get_contents( $file );
	}

	/**
	 * Seed starter knowledge documents.
	 */
	private static function seed_knowledge() {
		self::seed_doc( array(
			'doc_type' => 'knowledge',
			'slug'     => 'getting-started',
			'title'    => 'Getting Started with Abilities for AI',
			'excerpt'  => 'Onboarding guide for AI connecting to a WordPress site through Abilities for AI.',
			'content'  => self::getting_started_content(),
			'metadata' => array(),
		) );
	}

	/**
	 * Seed the Introduction Course.
	 */
	private static function seed_courses() {
		self::seed_doc( array(
			'doc_type' => 'course',
			'slug'     => 'introduction',
			'title'    => 'Introduction Course',
			'excerpt'  => 'Progressive learning path through initial diagnostics. Unlocks agent modes on completion.',
			'content'  => "# Introduction Course\n\nThe Introduction Course walks through the core diagnostic protocols to build a foundational understanding of the site.\n\n## Protocols (in order)\n1. Health Check — understand the system\n2. Content Structure — understand the content\n3. Theme and Design — understand the structure\n4. Story Read — understand the voice and purpose\n5. ESSENCE Synthesis — compile everything into the First Encounter Brief\n\n## Completion Criteria\n- All 5 protocols completed\n- ESSENCE document created and confirmed by human\n\n## Unlocks\nOn completion, the following agent modes become available:\n- Publisher\n- Designer\n- Maintainer\n- Operator",
			'metadata' => array(
				'level'               => 'introduction',
				'protocols'           => array( 'health-check', 'content-structure', 'theme-and-design', 'story-read', 'essence-synthesis' ),
				'completion_criteria' => array( 'health_check_done', 'content_mapped', 'theme_analyzed', 'story_read', 'essence_confirmed' ),
				'unlocks_agents'      => array( 'publisher', 'designer', 'maintainer', 'operator' ),
			),
		) );
	}

	/**
	 * Seed config documents.
	 */
	private static function seed_config() {
		// Diagnostic Lanes.
		self::seed_doc( array(
			'doc_type' => 'config',
			'slug'     => 'diagnostic-lanes',
			'title'    => 'Diagnostic Lanes',
			'excerpt'  => 'Defines the 5 core and 5 advanced diagnostic lanes.',
			'content'  => "# Diagnostic Lanes\n\n## Core Lanes\n- **Content** — Posts, pages, media, taxonomies, commerce\n- **Structure** — Themes, templates, patterns, blocks, navigation\n- **System** — Health, plugins, cron, cache, environment\n- **Creative** — Voice, brand, design patterns, visual identity\n- **Ecosystem** — Integrations, APIs, external services, CRM\n\n## Advanced Lanes\n- **Security** — Vulnerability scanning, hardening, access control\n- **Migration** — Site moves, content import/export, platform changes\n- **Performance** — Speed, caching, database optimization, CDN\n- **Scaling** — Multisite, load handling, infrastructure growth\n- **Accessibility** — WCAG compliance, screen reader support, keyboard nav",
			'metadata' => array(
				'core_lanes'     => array( 'content', 'structure', 'system', 'creative', 'ecosystem' ),
				'advanced_lanes' => array( 'security', 'migration', 'performance', 'scaling', 'accessibility' ),
			),
		) );

		// Pacing Rule.
		self::seed_doc( array(
			'doc_type' => 'config',
			'slug'     => 'pacing-rule',
			'title'    => 'Pacing Rule',
			'excerpt'  => 'Core behavioral rule: never chain ability calls without human choosing next step.',
			'content'  => "# Pacing Rule\n\nThe Pacing Rule is the most important behavioral constraint in the Knowledge Layer.\n\n## Rule\n**Never chain ability calls without the human choosing the next step.**\n\n## Why\n- Humans learn by choosing, not by watching\n- Each step should be a conscious decision\n- AI should present options, not execute sequences\n- Progressive disclosure prevents overwhelm\n\n## Exceptions\n- End Session Protocol (runs as a sequence for continuity)\n- Boot sequence checks (read-only orientation)\n\n## Enforcement\nAll protocol metadata includes `pacing: true/false`. Agents check this before executing steps.",
			'metadata' => array(
				'rule'       => 'never_chain_without_human_choice',
				'exceptions' => array( 'end-session', 'boot-checks' ),
			),
		) );
	}

	/**
	 * Seed template documents.
	 */
	private static function seed_templates() {
		self::seed_doc( array(
			'doc_type' => 'template',
			'slug'     => 'first-encounter-brief',
			'title'    => 'First Encounter Brief Template',
			'excerpt'  => 'Template for ESSENCE synthesis — the site identity document built through conversation.',
			'content'  => "# First Encounter Brief\n\n> Template for ESSENCE synthesis. Sections are filled through diagnostic protocols.\n\n## Identity\n- **Site name:**\n- **URL:**\n- **Owner/Brand:**\n- **Mission:**\n- **Primary audience:**\n\n## Technical Profile\n- **WordPress version:**\n- **Theme:**\n- **Key plugins:**\n- **Hosting environment:**\n\n## Content Architecture\n- **Post types:**\n- **Taxonomies:**\n- **Page hierarchy:**\n- **Commerce:**\n\n## Voice & Brand\n- **Tone:**\n- **Style:**\n- **Key themes:**\n\n## Observations\n- Key findings from diagnostics\n\n## Recommended Next Steps\n- Suggested actions based on analysis",
			'metadata' => array(
				'diagnostic_sources' => array( 'health-check', 'content-structure', 'theme-and-design', 'story-read' ),
				'output_doc_type'    => 'essence',
			),
		) );
	}

	/**
	 * Seed default tags into kl_tags.
	 *
	 * 14 tags across 4 groups: lane, function, product, tier.
	 * Only inserts if no tags exist yet (fresh install or migration).
	 * Tags are editable (locked=0) with source='plugin'.
	 *
	 * @return bool Whether the existing or newly inserted seed set is durable.
	 */
	public static function seed_tags() {
		global $wpdb;

		$table = $wpdb->prefix . 'kl_tags';

		// Skip if tags already exist.
		$wpdb->last_error = '';
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		if ( '' !== (string) $wpdb->last_error ) {
			return false;
		}
		if ( $count > 0 ) {
			return true;
		}

		$now = current_time( 'mysql', true );

		$tags = array(
			// Lane tags.
			array( 'title' => 'System',    'slug' => 'system',    'description' => 'System lane — health, plugins, cron, cache, environment.',    'color' => '#3b82f6' ),
			array( 'title' => 'Content',   'slug' => 'content',   'description' => 'Content lane — posts, pages, media, taxonomies.',              'color' => '#10b981' ),
			array( 'title' => 'Structure', 'slug' => 'structure', 'description' => 'Structure lane — themes, templates, patterns, blocks.',        'color' => '#8b5cf6' ),
			array( 'title' => 'Creative',  'slug' => 'creative',  'description' => 'Creative lane — voice, brand, design patterns.',               'color' => '#f59e0b' ),
			array( 'title' => 'Ecosystem', 'slug' => 'ecosystem', 'description' => 'Ecosystem lane — integrations, APIs, external services, CRM.', 'color' => '#ec4899' ),
			// Function tags.
			array( 'title' => 'Diagnostic',  'slug' => 'diagnostic',  'description' => 'Diagnostic function — analysis and observation.',    'color' => '#06b6d4' ),
			array( 'title' => 'Onboarding',  'slug' => 'onboarding',  'description' => 'Onboarding function — first-contact sequences.',     'color' => '#84cc16' ),
			array( 'title' => 'Continuity',  'slug' => 'continuity',  'description' => 'Continuity function — session persistence.',          'color' => '#6366f1' ),
			array( 'title' => 'Security',    'slug' => 'security',    'description' => 'Security function — hardening and access control.',   'color' => '#ef4444' ),
			array( 'title' => 'Testing',     'slug' => 'testing',     'description' => 'Testing function — verification and QA.',             'color' => '#14b8a6' ),
			// Product tags.
			array( 'title' => 'Abilities for AI',             'slug' => 'abilities-for-ai',             'description' => 'Related to the Abilities for AI product.',             'color' => '#7c3aed' ),
			array( 'title' => 'Abilities for Fluent Plugins', 'slug' => 'abilities-for-fluent-plugins', 'description' => 'Related to the Abilities for Fluent Plugins product.', 'color' => '#2563eb' ),
			// Tier tags.
			array( 'title' => 'Free', 'slug' => 'free', 'description' => 'Free tier content or feature.', 'color' => '#22c55e' ),
			array( 'title' => 'Pro',  'slug' => 'pro',  'description' => 'Pro tier content or feature.',  'color' => '#eab308' ),
		);

		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return false;
		}

		foreach ( $tags as $tag ) {
			$inserted = $wpdb->insert( $table, array(
				'title'       => $tag['title'],
				'slug'        => $tag['slug'],
				'description' => $tag['description'],
				'color'       => $tag['color'],
				'created_at'  => $now,
				'updated_at'  => $now,
			) );
			if ( false === $inserted ) {
				$wpdb->query( 'ROLLBACK' );
				return false;
			}
		}

		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			return false;
		}

		return true;
	}

	/**
	 * Update existing seed documents with fresh content from seed files.
	 *
	 * Only updates documents where source = 'plugin' and locked = 1.
	 * This is called during schema migrations to refresh protocol content
	 * without losing user forks or custom documents.
	 */
	public static function update_seeds() {
		global $wpdb;
		$table = $wpdb->prefix . 'kl_documents';

		// Get all plugin-seeded skill documents.
		$seeds = $wpdb->get_results(
			"SELECT id, doc_type, slug FROM {$table} WHERE source = 'plugin' AND locked = 1 AND doc_type = 'skill'"
		);

		if ( empty( $seeds ) ) {
			return;
		}

		foreach ( $seeds as $seed ) {
			$file_content = self::load_seed_content( 'skills/' . $seed->slug . '.md' );
			if ( empty( $file_content ) ) {
				continue;
			}

			// Direct DB update — bypasses Document::update() lock check.
			// This is intentional: plugin seeds are system-managed content.
			$wpdb->update(
				$table,
				array(
					'content'    => $file_content,
					'updated_at' => current_time( 'mysql', true ),
				),
				array( 'id' => $seed->id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
		}
	}

	/**
	 * Migrate v0.0.1 filesystem knowledge docs into the database.
	 *
	 * Reads .md files from the plugin's knowledge/ directory and inserts
	 * them as knowledge documents if they don't already exist.
	 */
	private static function migrate_v001() {
		// FLAGGED DIVERGENCE (#16): \MYCELIUM_PATH (see the file header) — the
		// knowledge/ .md seed dir moved with the subsystem.
		$knowledge_dir = \MYCELIUM_PATH . 'knowledge/';
		if ( ! is_dir( $knowledge_dir ) ) {
			return;
		}

		$files = glob( $knowledge_dir . '*.md' );
		if ( empty( $files ) ) {
			return;
		}

		foreach ( $files as $file ) {
			$slug = basename( $file, '.md' );

			// Skip if already in database.
			if ( Document::find_by_slug( 'knowledge', $slug ) ) {
				continue;
			}

			$contents = file_get_contents( $file );
			if ( false === $contents ) {
				continue;
			}

			// Extract H1 as title.
			$title = $slug;
			if ( preg_match( '/^#\s+(.+)$/m', $contents, $matches ) ) {
				$title = trim( $matches[1] );
			}

			// Extract first blockquote as excerpt.
			$excerpt = "Knowledge doc: {$slug}";
			if ( preg_match( '/^>\s+(.+)$/m', $contents, $matches ) ) {
				$excerpt = trim( $matches[1] );
			}

			self::seed_doc( array(
				'doc_type' => 'knowledge',
				'slug'     => $slug,
				'title'    => $title,
				'excerpt'  => $excerpt,
				'content'  => $contents,
				'metadata' => array( 'migrated_from' => 'v0.0.1' ),
			) );
		}
	}

	/**
	 * Boot sequence content.
	 */
	private static function boot_content() {
		return "# Boot Sequence\n\nThis is the startup sequence for AI connecting to this WordPress site.\n\n## Steps\n\n1. **Check Sessions** — Are there previous sessions? If no → Bootstrap (first visit). If yes → Returning.\n2. **Read ESSENCE** — If it exists, load the site identity synthesis\n3. **Read Site Identity** — Technical facts from previous diagnostics\n4. **Read Site State** — Current state from last session end\n5. **Check Agents** — Which agent modes are available based on completed courses\n6. **Check Capabilities** — What abilities are available on this site\n\n## First Visit (Bootstrap)\nIf no previous sessions exist, skip steps 2-4 and begin the Initial Read Protocol.\n\n## Returning Visit\nLoad previous state and present: what happened last time, what's pending, suggested next steps.";
	}

	/**
	 * Getting started knowledge content.
	 */
	private static function getting_started_content() {
		return "# Getting Started with Abilities for AI\n\n> Your guide to understanding how AI works with this WordPress site.\n\n## What is Abilities for AI?\n\nAbilities for AI gives any AI assistant structured access to your WordPress site through the WordPress Abilities API. Instead of giving AI raw database access, every operation goes through a defined ability with permissions, validation, and safety checks.\n\n## How It Works\n\n1. **Abilities** — Individual tools the AI can use (list content, check health, create posts, etc.)\n2. **Knowledge** — Domain understanding that helps AI make sense of what it sees\n3. **Skills** — Step-by-step procedures (protocols) that guide AI through common tasks\n4. **Agents** — Operational modes that bundle capabilities for specific roles (Publisher, Designer, Maintainer, etc.)\n\n## The Onboarding Process\n\nWhen AI first connects to your site:\n1. It runs the **Boot Sequence** to orient itself\n2. It introduces itself and Abilities for AI\n3. You choose: guided tour (Introduction Course) or go directly to a specific task\n4. The Introduction Course walks through diagnostics that build a **First Encounter Brief** — a comprehensive understanding of your site\n\n## The Pacing Rule\n\nThe most important rule: **AI never chains actions without you choosing the next step.** You're always in control. AI presents options, you decide.\n\n## What Grows Over Time\n\nEvery session builds knowledge:\n- **ESSENCE** — Your site's identity, refined through conversation\n- **Observations** — Things AI notices that might need attention\n- **Session History** — What happened, what's next\n- **Skills & Agents** — New procedures and modes can be added as your site grows";
	}
}
