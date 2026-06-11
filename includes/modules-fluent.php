<?php
/**
 * Abilities for Fluent Plugins module manifests (Stage 2.2).
 *
 * Registers one Module manifest per Fluent ability category moved from Abilities
 * for Fluent Plugins v1.2.0. Each manifest carries DATA only: the owned category
 * slug, the byte-faithful wp_register_ability_category() args (label +
 * description from the alpha includes/ability-categories.php), per-module
 * detection by the Fluent version CONSTANT (the alpha's stable signal — plugin
 * load order is not guaranteed and autoloaders vary, so class_exists() is
 * unreliable at detection time; see abilities-for-fluent-plugins.php:106), the
 * default WordPress capability, and tier 'pro' (the alpha all-pro policy).
 *
 * Detection constants are the alpha's conditional module map verbatim
 * (abilities-for-fluent-plugins.php:108-122), confirmed against the live plugin
 * source. When a module's constant is absent on the host, the Core\ModuleRegistry
 * skips its category cleanly in Phase 1 (the `guard_skipped` semantics) and its
 * ability files never load (the verbatim routing table in includes/abilities/
 * fluent/loader.php guards each require on `defined( $constant )`), so abilities
 * referencing an unregistered category are never silently dropped.
 *
 * The cross-module `fluent` category is special: in the alpha it loads when ANY
 * Fluent product is active (abilities-for-fluent-plugins.php:255-262). Its
 * manifest uses a CALLABLE detection that returns true when any of the 13
 * product constants is defined — the manifest's own detection shape extended to
 * carry the alpha's "any module active" rule as DATA, not derived in the loader.
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

use WickedEvolutions\Mycelium\Core\Module;
use WickedEvolutions\Mycelium\Core\ModuleRegistry;

if ( ! function_exists( 'mycelium_fluent_product_constants' ) ) {
	/**
	 * The 13 Fluent product detection constants, keyed by module slug.
	 *
	 * Verbatim from the alpha conditional module map
	 * (abilities-for-fluent-plugins.php:108-122). This is the single source of
	 * truth for both per-module detection and the cross-module "any active"
	 * rule below.
	 *
	 * @return array<string,string> module slug => version constant name.
	 */
	function mycelium_fluent_product_constants() {
		return array(
			'crm'       => 'FLUENTCRM_PLUGIN_VERSION',
			'community' => 'FLUENT_COMMUNITY_PLUGIN_VERSION',
			'forms'     => 'FLUENTFORM_VERSION',
			'support'   => 'FLUENT_SUPPORT_VERSION',
			'boards'    => 'FLUENT_BOARDS_PLUGIN_VERSION',
			'booking'   => 'FLUENT_BOOKING_VERSION',
			'smtp'      => 'FLUENTMAIL_PLUGIN_VERSION',
			'auth'      => 'FLUENT_AUTH_VERSION',
			'snippets'  => 'FLUENT_SNIPPETS_PLUGIN_VERSION',
			'messaging' => 'FLUENT_MESSAGING_CHAT_VERSION',
			'cart'      => 'FLUENTCART_VERSION',
			'affiliate' => 'FLUENT_AFFILIATE_VERSION',
			'player'    => 'FLUENT_PLAYER_VERSION',
		);
	}
}

if ( ! function_exists( 'mycelium_fluent_any_product_active' ) ) {
	/**
	 * True when ANY of the 13 Fluent product constants is defined.
	 *
	 * The cross-module `fluent` category's detection rule, preserved from the
	 * alpha (abilities-for-fluent-plugins.php:255-262: cross-module abilities
	 * load if ANY Fluent product is active).
	 *
	 * @return bool
	 */
	function mycelium_fluent_any_product_active() {
		foreach ( mycelium_fluent_product_constants() as $constant ) {
			if ( defined( $constant ) ) {
				return true;
			}
		}
		return false;
	}
}

add_action(
	'mycelium_register_modules',
	/**
	 * @param ModuleRegistry $registry
	 */
	static function ( ModuleRegistry $registry ) {

		/*
		 * slug => [ category slug, label, capability, category label,
		 *           category description, detection constant ].
		 *
		 * The category label/description are byte-faithful to the alpha
		 * includes/ability-categories.php strings. The category slug is the real
		 * registered slug (fluent-{module}, or 'fluent' for cross-module) — never
		 * derived from the module slug by string concatenation in the kernel; it
		 * is declared DATA here. product_type is 'plugin' (vendor-guarded suites).
		 */
		$fluent_modules = array(
			'crm' => array(
				'category'   => 'fluent-crm',
				'label'      => 'FluentCRM',
				'capability' => 'manage_options',
				'cat_label'  => 'FluentCRM',
				'cat_desc'   => 'Contact management, email campaigns, automations, sequences, tags, lists, companies, smart links, and CRM analytics.',
				'constant'   => 'FLUENTCRM_PLUGIN_VERSION',
			),
			'community' => array(
				'category'   => 'fluent-community',
				'label'      => 'Fluent Community',
				'capability' => 'manage_options',
				'cat_label'  => 'Fluent Community',
				'cat_desc'   => 'Community feeds, spaces, members, courses, lessons, notifications, scheduled posts, media, reactions, and moderation.',
				'constant'   => 'FLUENT_COMMUNITY_PLUGIN_VERSION',
			),
			'forms' => array(
				'category'   => 'fluent-forms',
				'label'      => 'Fluent Forms',
				'capability' => 'manage_options',
				'cat_label'  => 'Fluent Forms',
				'cat_desc'   => 'Form management, submissions, fields, analytics, and reports.',
				'constant'   => 'FLUENTFORM_VERSION',
			),
			'support' => array(
				'category'   => 'fluent-support',
				'label'      => 'Fluent Support',
				'capability' => 'manage_options',
				'cat_label'  => 'Fluent Support',
				'cat_desc'   => 'Support tickets, replies, agents, customers, and service reports.',
				'constant'   => 'FLUENT_SUPPORT_VERSION',
			),
			'boards' => array(
				'category'   => 'fluent-boards',
				'label'      => 'Fluent Boards',
				'capability' => 'manage_options',
				'cat_label'  => 'Fluent Boards',
				'cat_desc'   => 'Project boards, tasks, stages, labels, and time tracking.',
				'constant'   => 'FLUENT_BOARDS_PLUGIN_VERSION',
			),
			'booking' => array(
				'category'   => 'fluent-booking',
				'label'      => 'FluentBooking',
				'capability' => 'manage_options',
				'cat_label'  => 'FluentBooking',
				'cat_desc'   => 'Calendars, bookings, availability, and scheduling.',
				'constant'   => 'FLUENT_BOOKING_VERSION',
			),
			'smtp' => array(
				'category'   => 'fluent-smtp',
				'label'      => 'FluentSMTP',
				'capability' => 'manage_options',
				'cat_label'  => 'FluentSMTP',
				'cat_desc'   => 'Email delivery settings, logs, and provider configuration.',
				'constant'   => 'FLUENTMAIL_PLUGIN_VERSION',
			),
			'auth' => array(
				'category'   => 'fluent-auth',
				'label'      => 'FluentAuth',
				'capability' => 'manage_options',
				'cat_label'  => 'FluentAuth',
				'cat_desc'   => 'Authentication security settings, login logs, and security statistics.',
				'constant'   => 'FLUENT_AUTH_VERSION',
			),
			'snippets' => array(
				'category'   => 'fluent-snippets',
				'label'      => 'Fluent Snippets',
				'capability' => 'manage_options',
				'cat_label'  => 'Fluent Snippets',
				'cat_desc'   => 'Code snippet management — create, read, update, delete, and toggle activation.',
				'constant'   => 'FLUENT_SNIPPETS_PLUGIN_VERSION',
			),
			'messaging' => array(
				'category'   => 'fluent-messaging',
				'label'      => 'Fluent Messaging',
				'capability' => 'manage_options',
				'cat_label'  => 'Fluent Messaging',
				'cat_desc'   => 'Direct messaging conversations, messages, and threads.',
				'constant'   => 'FLUENT_MESSAGING_CHAT_VERSION',
			),
			'cart' => array(
				'category'   => 'fluent-cart',
				'label'      => 'FluentCart',
				'capability' => 'manage_options',
				'cat_label'  => 'FluentCart',
				'cat_desc'   => 'Products, orders, customers, subscriptions, coupons, and cart analytics.',
				'constant'   => 'FLUENTCART_VERSION',
			),
			'affiliate' => array(
				'category'   => 'fluent-affiliate',
				'label'      => 'FluentAffiliate',
				'capability' => 'manage_options',
				'cat_label'  => 'FluentAffiliate',
				'cat_desc'   => 'Affiliate management, referrals, commissions, payouts, visits, customers, and affiliate portal.',
				'constant'   => 'FLUENT_AFFILIATE_VERSION',
			),
			'player' => array(
				'category'   => 'fluent-player',
				'label'      => 'FluentPlayer',
				'capability' => 'manage_options',
				'cat_label'  => 'FluentPlayer',
				'cat_desc'   => 'Media items, playlists, presets, settings, analytics, subtitles, email captures, and Bunny CDN / Mux integration for FluentPlayer + FluentPlayer Pro.',
				'constant'   => 'FLUENT_PLAYER_VERSION',
			),
		);

		foreach ( $fluent_modules as $slug => $m ) {
			$registry->register(
				new Module(
					$slug,
					array(
						'label'         => $m['label'],
						'vendor'        => 'WPManageNinja',
						'ecosystem'     => 'fluent',
						'product_type'  => 'plugin',
						'detection'     => array(
							'type' => 'constant',
							'name' => $m['constant'],
						),
						'capability'    => $m['capability'],
						'tier'          => 'pro',
						'categories'    => array( $m['category'] ),
						'category_args' => array(
							$m['category'] => array(
								'label'       => $m['cat_label'],
								'description' => $m['cat_desc'],
							),
						),
					)
				)
			);
		}

		/*
		 * Cross-module `fluent` category. Detection is the alpha's "any Fluent
		 * product active" rule, carried as a CALLABLE detection shape so the
		 * registry resolves it the same way it resolves constant/class detection.
		 * The module slug is 'fluent-cross' (operational identifier) so it does
		 * not collide with the category slug 'fluent'; the category it owns is
		 * 'fluent', byte-faithful to the alpha cross-module category.
		 */
		$registry->register(
			new Module(
				'fluent-cross',
				array(
					'label'         => 'Fluent (Cross-Module)',
					'vendor'        => 'WPManageNinja',
					'ecosystem'     => 'fluent',
					'product_type'  => 'plugin',
					'detection'     => array(
						'type'     => 'callable',
						'callback' => 'mycelium_fluent_any_product_active',
					),
					'capability'    => 'manage_options',
					'tier'          => 'pro',
					'categories'    => array( 'fluent' ),
					'category_args' => array(
						'fluent' => array(
							'label'       => 'Fluent (Cross-Module)',
							'description' => 'Cross-product abilities: unified user view, dashboard, engagement scoring, and multi-product operations.',
						),
					),
				)
			)
		);
	}
);
