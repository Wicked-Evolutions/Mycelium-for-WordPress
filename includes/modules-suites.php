<?php
/**
 * Third-party vendor suite module manifests (Stage 2.3).
 *
 * Registers one Module manifest per third-party vendor suite moved from
 * Abilities for AI v1.9.5 includes/suites/{astra,spectra,presto-player,surecart}.
 * Each manifest carries DATA only: the owned category slug, the byte-faithful
 * wp_register_ability_category() args (label + description from the alpha
 * includes/ability-categories.php:150-179), per-suite detection by the symbol the
 * alpha suite loader ACTUALLY checks, the default WordPress capability, and the
 * tier.
 *
 * Detection per suite is VERBATIM from each alpha loader.php (and matches the
 * guard the alpha ability-categories.php wraps each category registration in):
 *   - astra         -> defined( 'ASTRA_THEME_VERSION' )      (CONSTANT)
 *   - spectra       -> class_exists( 'UAGB_Loader' )         (CLASS)
 *   - presto-player -> class_exists( 'PrestoPlayer\Plugin' ) (CLASS)
 *   - surecart      -> defined( 'SURECART_PLUGIN_FILE' )     (CONSTANT)
 * Two detect by constant, two by class — preserved per suite, not normalized.
 * The kernel Module supports both detection types; the Fluent-suite lesson
 * (prefer constants) is followed where the vendor exposes one (astra, surecart),
 * and class detection is used where the alpha loader itself uses it (spectra,
 * presto-player — those vendors are detected by class in the shipped source).
 *
 * When a suite's detection symbol is absent on the host, the Core\ModuleRegistry
 * skips its category cleanly in Phase 1 (the `guard_skipped` semantics) and the
 * suite loader (includes/abilities/suites/loader.php) never requires its ability
 * files (each require is behind the same `defined()`/`class_exists()` guard), so
 * abilities referencing an unregistered category are never silently dropped.
 *
 * product_type: 'theme' for astra (Astra is a WordPress theme — the vendor signal
 * is a theme constant), 'plugin' for spectra/presto-player/surecart.
 *
 * Tier: the Abilities for AI per-operation tier rule (read => free,
 * write/delete => pro) is applied per-ability by the Abilities_For_AI_Registrar
 * compat adapter at registration time (the alpha behaviour), exactly as the
 * Stage 2.1 core library. The manifest's module-level `tier` is the kernel
 * default ('free'); the adapter sets the real per-ability tier. The shipped
 * suite ability files carry no `tier` key, so the operation-derived default is
 * what the contract fixture (afa-abilities.json) records.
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
		 * The category slug equals the module/operational slug for every suite
		 * (the alpha Abilities_For_AI_Registrar defaults category to the module
		 * slug, and these suites never override it) — declared as DATA here, never
		 * derived in the kernel. The category label/description are byte-faithful
		 * to the alpha includes/ability-categories.php strings.
		 */
		$suites = array(
			'astra' => array(
				'label'        => 'Astra',
				'vendor'       => 'Brainstorm Force',
				'product_type' => 'theme',
				'detection'    => array(
					'type' => 'constant',
					'name' => 'ASTRA_THEME_VERSION',
				),
				'capability'   => 'edit_posts',
				'cat_label'    => 'Astra',
				'cat_desc'     => 'Theme configuration abilities for Astra — design tokens, layouts, headers, footers, and Pro modules. This is an independent integration and is not affiliated with or endorsed by Brainstorm Force.',
			),
			'spectra' => array(
				'label'        => 'Spectra',
				'vendor'       => 'Brainstorm Force',
				'product_type' => 'plugin',
				'detection'    => array(
					'type' => 'class',
					'name' => 'UAGB_Loader',
				),
				'capability'   => 'edit_posts',
				'cat_label'    => 'Spectra',
				'cat_desc'     => 'Block operation abilities for Spectra — parse, inspect, validate, insert, and manage Spectra blocks in page content. This is an independent integration and is not affiliated with or endorsed by Brainstorm Force.',
			),
			'presto-player' => array(
				'label'        => 'Presto Player',
				'vendor'       => 'Starter Starter LLC',
				'product_type' => 'plugin',
				'detection'    => array(
					'type' => 'class',
					'name' => 'PrestoPlayer\\Plugin',
				),
				'capability'   => 'manage_options',
				'cat_label'    => 'Presto Player',
				'cat_desc'     => 'Video and media player abilities for Presto Player — videos, presets, analytics, and player configuration. This is an independent integration and is not affiliated with or endorsed by Starter Starter LLC.',
			),
			'surecart' => array(
				'label'        => 'SureCart',
				'vendor'       => 'SureCart Inc',
				'product_type' => 'plugin',
				'detection'    => array(
					'type' => 'constant',
					'name' => 'SURECART_PLUGIN_FILE',
				),
				'capability'   => 'manage_options',
				'cat_label'    => 'SureCart',
				'cat_desc'     => 'E-commerce abilities for SureCart — products, orders, customers, subscriptions, and store management. This is an independent integration and is not affiliated with or endorsed by SureCart Inc.',
			),
		);

		foreach ( $suites as $slug => $s ) {
			$registry->register(
				new Module(
					$slug,
					array(
						'label'         => $s['label'],
						'vendor'        => $s['vendor'],
						'ecosystem'     => 'third-party',
						'product_type'  => $s['product_type'],
						'detection'     => $s['detection'],
						'capability'    => $s['capability'],
						'tier'          => 'free',
						'categories'    => array( $slug ),
						'category_args' => array(
							$slug => array(
								'label'       => $s['cat_label'],
								'description' => $s['cat_desc'],
							),
						),
					)
				)
			);
		}
	}
);
