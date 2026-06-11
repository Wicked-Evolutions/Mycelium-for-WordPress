<?php
/**
 * Module registry — the central manifest store + two-phase registrar.
 *
 * Holds every Module manifest, resolves detection at runtime, exposes
 * enabled/detected state for the (later) cockpit and permission store, and
 * drives the two-phase WordPress Abilities API discipline that the merge plan
 * centers on:
 *
 *   Phase 1 — categories on wp_abilities_api_categories_init.
 *             Each module's categories register ONLY when the module is
 *             detected (per-module detection guard). WordPress core rejects
 *             wp_register_ability_category() outside this hook AND silently
 *             drops abilities whose category was never registered — so the
 *             guard runs at category time, before any ability references it.
 *
 *   Phase 2 — abilities on wp_abilities_api_init.
 *             Modules register their abilities (through Core\Registrar) only
 *             when detected. Categories are already in place from Phase 1.
 *
 * The two phases are separate hooks on purpose: categories MUST exist before
 * the abilities that reference them. This registry keeps the ordering byte-
 * faithful to the shipped plugins (the cure for LEARNINGS Class C — the
 * silent-drop of mis-timed or unregistered-category abilities).
 *
 * @package WickedEvolutions\Mycelium\Core
 */

namespace WickedEvolutions\Mycelium\Core;

defined( 'ABSPATH' ) || exit;

class ModuleRegistry {

	/** @var Module[] Registered manifests, keyed by slug. */
	private $modules = array();

	/**
	 * Register a module manifest.
	 *
	 * Last registration for a slug wins (idempotent re-registration is safe —
	 * the WordPress updater can re-include files mid-request).
	 *
	 * @param Module $module
	 * @return void
	 */
	public function register( Module $module ) {
		$this->modules[ $module->slug() ] = $module;
	}

	/**
	 * @param string $slug
	 * @return Module|null
	 */
	public function get( $slug ) {
		return $this->modules[ $slug ] ?? null;
	}

	/**
	 * @return Module[] All registered manifests (slug => Module).
	 */
	public function all() {
		return $this->modules;
	}

	/**
	 * Modules whose dependency is present on this host (detection resolved).
	 *
	 * "Detected" = the host has the plugin/theme/constant. The (later)
	 * permission store layers user opt-in on top; detection is the dependency
	 * signal, not the enablement decision.
	 *
	 * @return Module[] Detected manifests (slug => Module).
	 */
	public function detected() {
		return array_filter(
			$this->modules,
			static function ( Module $m ) {
				return $m->is_active();
			}
		);
	}

	/**
	 * @param string $slug
	 * @return bool True if the module is registered AND detected on this host.
	 */
	public function is_detected( $slug ) {
		$module = $this->get( $slug );
		return $module ? $module->is_active() : false;
	}

	/**
	 * The category slugs that WOULD register on this host (detected modules only).
	 *
	 * Mirrors what register_categories() emits — useful for the contracts
	 * candidate snapshot and for the cockpit. Order follows registration order;
	 * duplicates across modules are collapsed (first wins).
	 *
	 * @return string[]
	 */
	public function active_category_slugs() {
		$slugs = array();
		foreach ( $this->detected() as $module ) {
			foreach ( $module->categories() as $slug ) {
				if ( ! in_array( $slug, $slugs, true ) ) {
					$slugs[] = $slug;
				}
			}
		}
		return $slugs;
	}

	/**
	 * Phase 1 — register categories for every detected module.
	 *
	 * MUST be called on wp_abilities_api_categories_init. Each module's
	 * categories register only when the module is detected (the per-module
	 * detection guard). Undetected modules' categories are skipped cleanly — no
	 * registration, no error — which is the harness `guard_skipped` semantics:
	 * a guarded category absent from the host is skipped, not missing.
	 *
	 * A category slug shared by more than one detected module registers once
	 * (first module wins) — re-registering the same slug is avoided so we never
	 * emit a duplicate.
	 *
	 * @return void
	 */
	public function register_categories() {
		$registered = array();
		foreach ( $this->detected() as $module ) {
			foreach ( $module->categories() as $slug ) {
				if ( isset( $registered[ $slug ] ) ) {
					continue;
				}
				$registered[ $slug ] = true;

				$args               = $module->category_args();
				$category_args      = $args[ $slug ] ?? array();
				$category_args['label'] = $category_args['label'] ?? $slug;

				wp_register_ability_category( $slug, $category_args );
			}
		}
	}
}
