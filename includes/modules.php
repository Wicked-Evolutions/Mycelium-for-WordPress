<?php
/**
 * Core WordPress ability-library module manifests (Stage 2.1).
 *
 * Registers one Module manifest per in-scope ability category moved from
 * Abilities for AI's core library. The manifest carries DATA only: the owned
 * category slug(s), the per-category wp_register_ability_category() args (label
 * + description, byte-faithful to the alpha includes/ability-categories.php),
 * the default WordPress capability, and the tier. Detection is null — these are
 * Mycelium's own always-active core surfaces, not vendor-guarded suites.
 *
 * The Core\ModuleRegistry resolves these on the two-phase WordPress Abilities
 * API hooks: Phase 1 registers the categories (wp_abilities_api_categories_init)
 * BEFORE Phase 2 registers the abilities (wp_abilities_api_init). Category slugs
 * are exactly the slugs declared here — never derived from a module slug by
 * string concatenation, which is the silent-drop class the registry retires.
 *
 * The moved ability files themselves register their abilities on
 * wp_abilities_api_init through the Abilities_For_AI_Registrar compat adapter
 * (see includes/abilities-loader.php). This file owns the CATEGORY side; the
 * ability side stays byte-faithful in the moved files.
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

use WickedEvolutions\Mycelium\Core\Module;
use WickedEvolutions\Mycelium\Core\ModuleRegistry;

add_action(
	'mycelium_register_modules',
	/**
	 * @param ModuleRegistry $registry
	 */
	static function ( ModuleRegistry $registry ) {

		/*
		 * slug => [ label, capability, category label, category description ].
		 * The category label/description are byte-faithful to the alpha
		 * includes/ability-categories.php strings. The capability mirrors the
		 * second constructor argument each moved file passes to
		 * Abilities_For_AI_Registrar( $module, $capability ). product_type is
		 * 'core' (Mycelium's own surfaces); detection is null (always active).
		 */
		$core_modules = array(
			'content' => array(
				'label'       => 'Content',
				'capability'  => 'edit_posts',
				'cat_label'   => 'Content Management',
				'cat_desc'    => 'Abilities for managing WordPress content including posts, pages, and custom post types.',
			),
			'taxonomies' => array(
				'label'       => 'Taxonomies',
				'capability'  => 'edit_posts',
				'cat_label'   => 'Taxonomy Management',
				'cat_desc'    => 'Abilities for managing WordPress taxonomies, categories, tags, and terms.',
			),
			'plugins' => array(
				'label'       => 'Plugins',
				'capability'  => 'activate_plugins',
				'cat_label'   => 'Plugin Management',
				'cat_desc'    => 'Abilities for managing WordPress plugins including installation, activation, and updates.',
			),
			'media' => array(
				'label'       => 'Media',
				'capability'  => 'upload_files',
				'cat_label'   => 'Media Management',
				'cat_desc'    => 'Abilities for managing WordPress media library including uploads, attachments, and files.',
			),
			'users' => array(
				'label'       => 'Users',
				'capability'  => 'list_users',
				'cat_label'   => 'User Management',
				'cat_desc'    => 'Abilities for managing WordPress users, roles, and permissions.',
			),
			'comments' => array(
				'label'       => 'Comments',
				'capability'  => 'moderate_comments',
				'cat_label'   => 'Comment Management',
				'cat_desc'    => 'Abilities for managing WordPress comments and discussions.',
			),
			'menus' => array(
				'label'       => 'Menus',
				'capability'  => 'edit_theme_options',
				'cat_label'   => 'Menu Management',
				'cat_desc'    => 'WordPress navigation menu management — menus, items, and location assignments.',
			),
			'blocks' => array(
				'label'       => 'Block Editor',
				'capability'  => 'edit_posts',
				'cat_label'   => 'Block Editor',
				'cat_desc'    => 'WordPress Gutenberg block parsing, serialization, and manipulation.',
			),
			'patterns' => array(
				'label'       => 'Block Patterns',
				'capability'  => 'edit_posts',
				'cat_label'   => 'Block Patterns',
				'cat_desc'    => 'WordPress block pattern registration and management.',
			),
			'meta' => array(
				'label'       => 'Meta Fields',
				'capability'  => 'edit_posts',
				'cat_label'   => 'Meta Fields',
				'cat_desc'    => 'Post, term, and user meta field management.',
			),
			'settings' => array(
				'label'       => 'Settings',
				'capability'  => 'manage_options',
				'cat_label'   => 'Settings',
				'cat_desc'    => 'WordPress core settings and options.',
			),
			'site-health' => array(
				'label'       => 'Site Health',
				'capability'  => 'view_site_health_checks',
				'cat_label'   => 'Site Health',
				'cat_desc'    => 'WordPress site health diagnostics and debug information.',
			),
			'cache' => array(
				'label'       => 'Cache / Transients',
				'capability'  => 'manage_options',
				'cat_label'   => 'Cache & Transients',
				'cat_desc'    => 'WordPress transient and object cache management.',
			),
			'cron' => array(
				'label'       => 'Cron / Scheduling',
				'capability'  => 'manage_options',
				'cat_label'   => 'Cron',
				'cat_desc'    => 'WordPress scheduled event and cron management.',
			),
			'themes' => array(
				'label'       => 'Themes',
				'capability'  => 'switch_themes',
				'cat_label'   => 'Themes',
				'cat_desc'    => 'WordPress theme listing, mods, and theme.json access.',
			),
			'rest' => array(
				'label'       => 'REST Discovery',
				'capability'  => 'manage_options',
				'cat_label'   => 'REST Discovery',
				'cat_desc'    => 'WordPress REST API namespace, route, and schema introspection.',
			),
			'rewrite' => array(
				'label'       => 'Rewrite Rules',
				'capability'  => 'manage_options',
				'cat_label'   => 'Rewrite Rules',
				'cat_desc'    => 'WordPress permalink structure and rewrite rule management.',
			),
			'filesystem' => array(
				'label'       => 'Filesystem',
				'capability'  => 'manage_options',
				'cat_label'   => 'Filesystem',
				'cat_desc'    => 'Read and write files within the WordPress installation directory.',
			),
			'revisions' => array(
				'label'       => 'Revisions',
				'capability'  => 'edit_posts',
				'cat_label'   => 'Revisions',
				'cat_desc'    => 'WordPress post revision listing, comparison, restoration, and cleanup.',
			),
			'multisite' => array(
				'label'       => 'Multisite',
				'capability'  => 'manage_network',
				'cat_label'   => 'Multisite',
				'cat_desc'    => 'WordPress multisite network site management and settings.',
			),
			'diagnostic' => array(
				'label'       => 'Diagnostics',
				'capability'  => 'manage_options',
				'cat_label'   => 'Diagnostics',
				'cat_desc'    => 'Compiled diagnostic scripts for single-call site assessment.',
			),
			'editorial' => array(
				'label'       => 'Editorial',
				'capability'  => 'manage_options',
				'cat_label'   => 'Editorial',
				'cat_desc'    => 'Content analysis and editorial intelligence scripts.',
			),
		);

		foreach ( $core_modules as $slug => $m ) {
			$registry->register(
				new Module(
					$slug,
					array(
						'label'         => $m['label'],
						'vendor'        => 'Wicked Evolutions',
						'ecosystem'     => 'wordpress-core',
						'product_type'  => 'core',
						'detection'     => null, // always-active core surface.
						'capability'    => $m['capability'],
						'tier'          => 'free',
						'categories'    => array( $slug ),
						'category_args' => array(
							$slug => array(
								'label'       => $m['cat_label'],
								'description' => $m['cat_desc'],
							),
						),
					)
				)
			);
		}
	}
);
