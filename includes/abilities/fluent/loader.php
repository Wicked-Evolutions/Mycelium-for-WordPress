<?php
/**
 * Abilities for Fluent Plugins suite loader (Stage 2.2).
 *
 * Loads the moved Fluent suite through the kernel: first the ported support
 * infrastructure (the 55 fluent_abilities_*() compat globals + the
 * Fluent_Abilities_Registrar adapter, already loaded via includes/compat.php),
 * then the per-module ability entry files — each guarded by its Fluent product
 * detection CONSTANT — followed by the special-case routing for the modules
 * whose entry file does NOT chain-load all of its own sub-files.
 *
 * The special-case routing table is moved VERBATIM from the alpha conditional
 * module loader (abilities-for-fluent-plugins.php:147-253). A glob/scandir
 * refactor is explicitly LATER — the Evidence Map warns that moving the module
 * files without these if-blocks silently drops abilities (the entry file's
 * internal __DIR__ require chains cover most sub-files, but cart/affiliate/
 * booking/crm/community/messaging have routing that lives in the MAIN plugin
 * file, not the entry file). Each `require_once` resolves relative to the moved
 * file location, so the byte-faithful module directories register unchanged.
 *
 * Detection model: the alpha gated module loading on BOTH the admin enabled-
 * modules toggle (Security Layer 1) AND `defined( $constant )`. In Mycelium the
 * Core\ModuleRegistry detection (the Fluent constant, declared as manifest data
 * in includes/modules-fluent.php) is the dependency signal that load-gates here;
 * the admin enabled-modules toggle is preserved in the moved security.php for
 * the runtime permission layer (Slot 5) and is NOT a load gate in the kernel.
 * This keeps the verbatim `defined( $constant )` guard as the single load gate.
 *
 * Sibling-guard gating: the moved files self-register on wp_abilities_api_init
 * (the module entry files add the action; the boards/player sub-files register
 * inside their parent's callback). To keep the active-sibling guard
 * authoritative, the loader REQUIRES the ability files only when
 * should_register() is true — a clean no-op when a consolidated sibling owns the
 * registry this request, never a partial registration. The support
 * infrastructure loads unconditionally (it defines functions only).
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'mycelium_load_fluent_suite' ) ) {
	/**
	 * Load the Fluent support infrastructure and (guard permitting) the moved
	 * Fluent module ability files.
	 *
	 * @param \WickedEvolutions\Mycelium\Core\SiblingGuard $guard The active-sibling guard.
	 * @return void
	 */
	function mycelium_load_fluent_suite( $guard ) {
		// The moved Fluent suite root. The module ability directories live under
		// `<root>/includes/<module>/` so the alpha layout is preserved verbatim:
		// most module files require their sub-files via __DIR__ (location-
		// independent), but boards/abilities.php builds its sub-file path from
		// FLUENT_ABILITIES_PATH . 'includes/boards/' — defining
		// FLUENT_ABILITIES_PATH = this root makes that byte-faithful line resolve
		// into the moved tree without editing the shipped boards file.
		$fluent_root = MYCELIUM_PATH . 'includes/abilities/fluent/';
		$modules_dir = $fluent_root . 'includes/';
		$shared_dir  = $fluent_root . '_shared/';

		// ── Sibling-guard short-circuit FIRST ────────────────────────────────
		// Consult the guard BEFORE defining any Fluent compat constant. The
		// FLUENT_ABILITIES_VERSION compat constant defined below shares its name
		// with the standalone Abilities for Fluent Plugins sibling-detection
		// signal — so the guard MUST snapshot its decision (it does, on first
		// call) before Mycelium defines that constant, or Mycelium would detect
		// itself as a sibling and refuse to register. Calling should_register()
		// here (before the define) takes that snapshot. When a real sibling is
		// active this is a clean no-op — nothing loads, no compat constant is
		// defined, never a partial registration. The support infrastructure is
		// NOT loaded in that case either (a still-active sibling owns the
		// fluent_abilities_* globals this request).
		if ( ! $guard->should_register() ) {
			return;
		}

		// ── Alpha plugin compat constants (FLAGGED compat shim) ──────────────
		// Three moved files reference the alpha plugin constants:
		//   - boards/abilities.php  -> FLUENT_ABILITIES_PATH (sub-file path base)
		//   - _shared/security.php  -> FLUENT_ABILITIES_VERSION (caps-version key)
		//   - cross-module/abilities.php -> FLUENT_ABILITIES_VERSION (output field)
		// They are byte-faithful, so the constants are defined here (guarded) for
		// the moved tree, AFTER the guard snapshot above. FLUENT_ABILITIES_PATH
		// points at the Fluent suite root so `FLUENT_ABILITIES_PATH .
		// 'includes/<module>/'` lands in the moved tree; FLUENT_ABILITIES_VERSION
		// mirrors the alpha v1.2.0 the suite moved from.
		if ( ! defined( 'FLUENT_ABILITIES_PATH' ) ) {
			define( 'FLUENT_ABILITIES_PATH', $fluent_root );
		}
		if ( ! defined( 'FLUENT_ABILITIES_VERSION' ) ) {
			define( 'FLUENT_ABILITIES_VERSION', '1.2.0' );
		}

		// ── Support infrastructure (compat globals) — loaded when registering ─
		// The 55 fluent_abilities_*() globals: helpers (resolve_user, to_array,
		// unwrap_paginator, normalize_collection, error, pagination, …), schema
		// builders (fluent_abilities_schema_*), security (user_can,
		// register_caps, get_enabled_modules, validate_url, …), and the
		// fluent_abilities_pro_gate() tier-gate global. They register nothing on
		// their own. The license-manager seam (FLAGGED STUB) is loaded first so
		// tier-gate.php's Fluent_Abilities_License_Manager reference resolves
		// WITHOUT the excluded real license client.
		require_once $shared_dir . 'license-manager-seam.php';
		require_once $shared_dir . 'helpers.php';
		require_once $shared_dir . 'schemas.php';
		require_once $shared_dir . 'security.php';
		require_once $shared_dir . 'tier-gate.php';

		// The alpha conditional module map (abilities-for-fluent-plugins.php:108-
		// 122), verbatim. module slug => detection constant.
		$modules = array(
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

		$loaded_modules = array();

		foreach ( $modules as $module => $constant ) {
			// Dependency check: only load if the Fluent plugin is active.
			if ( ! defined( $constant ) ) {
				continue;
			}

			// Issue #60 keeps its identity/security helpers local to Messaging and
			// loads them before either registration file consumes them.
			if ( 'messaging' === $module ) {
				$messaging_support_file = $modules_dir . 'messaging/support.php';
				if ( file_exists( $messaging_support_file ) ) {
					require_once $messaging_support_file;
				}
			}

			$module_file = $modules_dir . "{$module}/abilities.php";
			if ( file_exists( $module_file ) ) {
				require_once $module_file;
				$loaded_modules[] = $module;

				// Load write abilities when cart module is active.
				if ( 'cart' === $module ) {
					$cart_write_file = $modules_dir . 'cart/write-abilities.php';
					if ( file_exists( $cart_write_file ) ) {
						require_once $cart_write_file;
					}
				}

				// Load affiliate sub-modules when affiliate module is active.
				if ( 'affiliate' === $module ) {
					foreach ( array( 'payout-abilities', 'report-abilities', 'settings-abilities', 'portal-abilities' ) as $sub ) {
						$sub_file = $modules_dir . "affiliate/{$sub}.php";
						if ( file_exists( $sub_file ) ) {
							require_once $sub_file;
						}
					}
				}

				// Load booking sub-modules when booking module is active.
				if ( 'booking' === $module ) {
					foreach ( array( 'abilities-bookings', 'abilities-availability' ) as $sub ) {
						$sub_file = $modules_dir . "booking/{$sub}.php";
						if ( file_exists( $sub_file ) ) {
							require_once $sub_file;
						}
					}

					// Load extended Bookings ability sub-files (Phase B Bookings Registrar — v2.0.0).
					foreach ( array(
						'abilities-booking-meta',
						'abilities-calendar-integrations',
						'abilities-calendar-meta',
						'abilities-coupons',
						'abilities-event-config',
						'abilities-event-location',
						'abilities-global-settings',
						'abilities-import',
						'abilities-license',
						'abilities-multi-host',
						'abilities-orders',
						'abilities-permissions',
						'abilities-reports',
						'abilities-reschedule',
						'abilities-slots',
						'abilities-team',
						'abilities-webhooks',
						'abilities-zoom-twilio',
					) as $sub ) {
						$sub_file = $modules_dir . "booking/{$sub}.php";
						if ( file_exists( $sub_file ) ) {
							require_once $sub_file;
						}
					}
				}

				// Load cohort analysis abilities when CRM module is active.
				if ( 'crm' === $module ) {
					$cohort_file = $modules_dir . 'crm/cohort-abilities.php';
					if ( file_exists( $cohort_file ) ) {
						require_once $cohort_file;
					}
					$automation_file = $modules_dir . 'crm/automation-abilities.php';
					if ( file_exists( $automation_file ) ) {
						require_once $automation_file;
					}
					$advanced_query_file = $modules_dir . 'crm/advanced-query-abilities.php';
					if ( file_exists( $advanced_query_file ) ) {
						require_once $advanced_query_file;
					}

					// Load extended CRM ability sub-files (Phase B CRM Registrar — v2.0.0).
					foreach ( array(
						'extended-campaigns',
						'extended-funnels',
						'extended-misc-medium',
						'extended-misc-small',
						'extended-pro-companies',
						'extended-pro-marketing',
						'extended-pro-settings-and-commerce',
						'extended-reports',
						'extended-settings',
						'extended-subscribers',
						'extended-templates-and-patterns',
					) as $sub ) {
						$sub_file = $modules_dir . "crm/{$sub}.php";
						if ( file_exists( $sub_file ) ) {
							require_once $sub_file;
						}
					}
				}

				// Load v2 ability sub-file when Community module is active (Phase B Community Registrar — v2.0.0).
				if ( 'community' === $module ) {
					$community_v2_file = $modules_dir . 'community/abilities-v2.php';
					if ( file_exists( $community_v2_file ) ) {
						require_once $community_v2_file;
					}
				}

				// Load v2 ability sub-file when Messaging module is active (Phase B Community Registrar — v2.0.0).
				if ( 'messaging' === $module ) {
					$messaging_v2_file = $modules_dir . 'messaging/abilities-v2.php';
					if ( file_exists( $messaging_v2_file ) ) {
						require_once $messaging_v2_file;
					}
				}
			}
		}

		// Cross-module abilities load if ANY Fluent product is active.
		if ( ! empty( $loaded_modules ) ) {
			$cross_module_file = $modules_dir . 'cross-module/abilities.php';
			if ( file_exists( $cross_module_file ) ) {
				require_once $cross_module_file;
				$loaded_modules[] = 'cross-module';
			}
		}
	}
}

if ( ! function_exists( 'mycelium_schedule_fluent_suite_rescan' ) ) {
	/**
	 * Re-scan after plugins_loaded so late-defined Fluent constants are honored.
	 *
	 * @param \WickedEvolutions\Mycelium\Core\SiblingGuard $guard The active-sibling guard.
	 * @return void
	 */
	function mycelium_schedule_fluent_suite_rescan( $guard ) {
		add_action(
			'plugins_loaded',
			static function () use ( $guard ) {
				mycelium_load_fluent_suite( $guard );
			},
			20
		);
	}
}
