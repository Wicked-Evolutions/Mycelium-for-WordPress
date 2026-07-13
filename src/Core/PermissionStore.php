<?php
/**
 * Permission store — the ONE permission source of truth (ledger Slot 5).
 *
 * Mycelium gates 1,459 registry abilities (the core library, the Abilities for
 * Fluent Plugins suite, and the four third-party vendor suites) through a single
 * stored option, replacing the three product-specific permission layers the alpha
 * plugins each carried:
 *   - Abilities for AI's `abilities_for_ai_permissions` (module → {read,write,
 *     delete} + per-ability `_overrides`) — the HARDENED model this store adopts
 *     (admin-post save isolation, the pure `patch_permissions()` function, the
 *     schema-free explorer — the #153 / #169 lessons).
 *   - Abilities for Fluent Plugins' `fluent_abilities_enabled_modules` + custom
 *     caps — folded in as wrappers (see includes/abilities/fluent/_shared/
 *     security.php: `fluent_abilities_user_can()` / `fluent_abilities_module_*`
 *     now consult THIS store).
 *   - The Abilities MCP Adapter's PermissionManager — NOT folded in: the adapter's
 *     12 control-plane abilities (the `mcp-adapter` category) stay inside the
 *     adapter's own security boundary (PRINCIPLES.md Principle 3 — the adapter
 *     projects the registry, it is not a registry module). They are not gated by
 *     this store.
 *
 * ── The $source_map lesson (Evidence Map) ────────────────────────────────────
 * The alpha Abilities for AI dashboard had a `$source_map` that RECOGNISED Fluent
 * and adapter categories for display, but `abilities_for_ai_permission_defaults()`
 * only covered Abilities for AI's own modules + the four suites — Fluent and
 * adapter categories were NEVER in permission_defaults, so any gate over them fell
 * through. Mycelium closes this exactly: the known-module set is DERIVED from the
 * live Core\ModuleRegistry (manifests are the one source), so every module the
 * registry knows — core, all 13 Fluent + the cross-module rule, the four vendor
 * suites — is in the defaults and is gated. A module cannot ship ungated because
 * it cannot ship without a manifest.
 *
 * ── Class G retired (the sanitizer) ──────────────────────────────────────────
 * `patch_permissions()` is an INTENTIONAL PATCH: only modules submitted in a save
 * are rewritten; modules absent from the POST are preserved byte-identically. It
 * NEVER infers unchecked-from-absent across the full module set on a filtered POST
 * (the #153 bug class: a filtered Explorer save silently disabling every module
 * not visible in the current filter). The merge is against the full KNOWN-module
 * set so a filtered save's submitted modules rebuild cleanly, and unrelated
 * modules are untouched.
 *
 * Principle 5 (PRINCIPLES.md): WordPress capability stays the BASE truth. This
 * store is the operator opt-in LAYER on top — the Registrar still emits a
 * `permission_callback` of `current_user_can( $capability )`; this store's gate is
 * an ADDITIONAL execute-time check, never a replacement for the WP cap.
 *
 * @package WickedEvolutions\Mycelium\Core
 */

namespace WickedEvolutions\Mycelium\Core;

use WickedEvolutions\Mycelium\Loop\ScopeMatcher;
use WickedEvolutions\Mycelium\Loop\AbilityName;

defined( 'ABSPATH' ) || exit;

class PermissionStore {

	/** Option key for the single permission store (single-site + multisite). */
	const OPTION = 'mycelium_permissions';

	/** Admin-post action for the permissions save form. */
	const SAVE_ACTION = 'mycelium_save_permissions';

	/** Form field name the permissions UI posts under. */
	const FIELD = 'mycelium_permissions';

	/**
	 * Modules whose registry surfaces are read-only — only `read` is meaningful.
	 *
	 * Byte-faithful to the alpha Abilities for AI permission_defaults shape, which
	 * stored `{ read: true }` (no write/delete keys) for these. Every other module
	 * gets the full {read,write,delete} default. A module not listed here defaults
	 * to read+write+(delete OFF); listing one here narrows it to read-only.
	 *
	 * This is a small CLASSIFICATION OVERLAY, not a parallel module map — the
	 * module SET still comes from the registry. If a read-only module ever grows
	 * write/delete abilities, removing it here is the one-line change.
	 *
	 * @var string[]
	 */
	const READ_ONLY_MODULES = array( 'site-health', 'rest', 'diagnostic', 'editorial' );

	/** @var ModuleRegistry The live registry — the one source of the module set. */
	private $registry;

	/** @var array|null Memoised resolved option (defaults-merged). */
	private $resolved = null;

	/** @var array|null Memoised defaults (derived from the registry once). */
	private $defaults = null;

	/** @var bool Whether the memoised option came from trusted storage. */
	private $storage_trusted = false;

	/** @var bool Whether option I/O failed during this request. */
	private $storage_faulted = false;

	/**
	 * @param ModuleRegistry $registry The shared registry (manifests = one source).
	 */
	public function __construct( ModuleRegistry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * Fresh-install default permissions for EVERY module in the registry.
	 *
	 * Light coexistence (no data shims): on a fresh install the defaults cover the
	 * full module set so nothing is silently ungated. Read = ON, Write = ON,
	 * Delete = OFF — the alpha Abilities for AI hardened default. Read-only modules
	 * (see READ_ONLY_MODULES) carry only `read`.
	 *
	 * Note: the cross-module Fluent manifest's operational slug is `fluent-cross`
	 * (so it does not collide with the `fluent` CATEGORY slug). Permissions key on
	 * the module/operational slug — the same slug the Registrar passes the gate —
	 * so `fluent-cross` is the stored key here.
	 *
	 * @return array module slug => { read:bool [, write:bool, delete:bool] }.
	 */
	public function default_permissions() {
		if ( null !== $this->defaults ) {
			return $this->defaults;
		}

		$defaults = array();
		foreach ( $this->registry->all() as $slug => $module ) {
			if ( in_array( $slug, self::READ_ONLY_MODULES, true ) ) {
				$defaults[ $slug ] = array( 'read' => true );
				continue;
			}
			$defaults[ $slug ] = array(
				'read'   => true,
				'write'  => true,
				'delete' => false,
			);
		}

		$this->defaults = $defaults;
		return $this->defaults;
	}

	/**
	 * The known-module set (slugs the store recognises) — derived from the registry.
	 *
	 * This is the merge target for the sanitizer and the iteration set for the UI.
	 * Deriving it from the registry is the $source_map fix: a module is known iff
	 * it has a manifest.
	 *
	 * @return string[]
	 */
	public function known_modules() {
		return array_keys( $this->default_permissions() );
	}

	/**
	 * Read the stored option, merged over defaults. Persists defaults on first read.
	 *
	 * @return array The resolved option (module perms + optional `_overrides`).
	 */
	public function resolved() {
		if ( null !== $this->resolved ) {
			return $this->resolved;
		}
		if ( $this->storage_faulted ) {
			$this->resolved = $this->deny_all_permissions();
			return $this->resolved;
		}

		$defaults = $this->default_permissions();
		$stored   = $this->get_option();
		if ( false === $stored ) {
			// add_option() is atomic: success proves this request created the store;
			// failure may be a race or a storage failure, so always verify by reread.
			$this->add_option( $defaults );
			$stored = $this->get_option();
		}

		$stored = $this->normalize_stored_permissions( $stored );
		if ( null === $stored ) {
			$this->storage_trusted = false;
			$this->resolved        = $this->deny_all_permissions();
			return $this->resolved;
		}
		$this->storage_trusted = true;

		// Merge each known module's stored perms over its defaults (a stored module
		// missing an op key falls back to the default for that op). Overrides have
		// already been canonicalized while reading storage.
		$resolved = array();
		foreach ( $defaults as $slug => $module_defaults ) {
			$module_saved      = ( isset( $stored[ $slug ] ) && is_array( $stored[ $slug ] ) ) ? $stored[ $slug ] : array();
			$resolved[ $slug ] = array_merge( $module_defaults, $module_saved );
		}
		if ( isset( $stored['_overrides'] ) && is_array( $stored['_overrides'] ) ) {
			$resolved['_overrides'] = $stored['_overrides'];
		}

		$this->resolved = $resolved;
		return $this->resolved;
	}

	/**
	 * Resolved permissions for one module (op => bool).
	 *
	 * @param string $module Module/operational slug.
	 * @return array { read:bool [, write:bool, delete:bool] }.
	 */
	public function module_permissions( $module ) {
		$resolved = $this->resolved();
		if ( ! $this->storage_trusted ) {
			return array( 'read' => false, 'write' => false, 'delete' => false );
		}

		return ( isset( $resolved[ $module ] ) && is_array( $resolved[ $module ] ) )
			? $resolved[ $module ]
			: array( 'read' => false, 'write' => false, 'delete' => false );
	}

	/**
	 * Module-level operation check: is `$op` allowed for `$module`?
	 *
	 * @param string $module Module/operational slug.
	 * @param string $op     'read' | 'write' | 'delete'.
	 * @return bool
	 */
	public function can( $module, $op ) {
		$perms = $this->module_permissions( $module );
		return ! empty( $perms[ $op ] );
	}

	/**
	 * The injected-gate check: is THIS ability enabled?
	 *
	 * Resolution order (the alpha Abilities for AI rule, preserved):
	 *   1. A per-ability override (`_overrides[ ability_name ]`) wins.
	 *   2. Otherwise the module-level permission for the operation.
	 *
	 * Shape matches the kernel Registrar's injected `permission_gate` callable:
	 * `( string $ability_name, string $module, string $op_type ): bool`. Wire it as
	 * `array( $store, 'is_ability_enabled' )` (or a closure delegating here).
	 *
	 * An unknown module (no manifest) is NOT silently allowed: it has no trusted
	 * defaults, so module_permissions() denies every operation.
	 *
	 * @param string $ability_name Full ability name (e.g. 'content/update-post').
	 * @param string $module       Module/operational slug.
	 * @param string $op           'read' | 'write' | 'delete'.
	 * @return bool
	 */
	public function is_ability_enabled( $ability_name, $module, $op ) {
		$resolved  = $this->resolved();
		if ( ! $this->storage_trusted ) {
			return false;
		}
		$overrides = ( isset( $resolved['_overrides'] ) && is_array( $resolved['_overrides'] ) ) ? $resolved['_overrides'] : array();

		$canonical = AbilityName::canonical( $ability_name );
		if ( array_key_exists( $canonical, $overrides ) ) {
			return ! empty( $overrides[ $canonical ] );
		}

		return $this->can( $module, $op );
	}

	/**
	 * Apply an INTENTIONAL PATCH to the stored option (Class G retired).
	 *
	 * Only modules present in `$input` are rewritten; modules absent from the POST
	 * are preserved verbatim from `$existing`. Per-ability overrides are scoped the
	 * same way — an override is only dropped/replaced when its owning module is in
	 * the submitted set. Pure function: no globals, no option reads — unit-testable
	 * against captured fixtures, exactly like the alpha
	 * `abilities_for_ai_patch_permissions()`.
	 *
	 * @param array $existing Previously stored option (or defaults on first save).
	 * @param array $input    Raw posted payload (self::FIELD contents).
	 * @return array Patched option ready for update_option().
	 */
	public function patch_permissions( array $existing, array $input ) {
		$defaults = $this->default_permissions();
		$patched  = $existing;

		// Which modules did the operator submit (visible in this filtered save)?
		$submitted = array();
		foreach ( $defaults as $module => $ops ) {
			if ( isset( $input[ $module ] ) && is_array( $input[ $module ] ) ) {
				$submitted[ $module ] = true;
			}
		}

		// Rebuild each submitted module from its defaults shape; a missing op key
		// in the POST means unchecked. Unsubmitted modules are untouched.
		foreach ( $submitted as $module => $_ ) {
			$patched[ $module ] = array();
			foreach ( $defaults[ $module ] as $op => $_default ) {
				$patched[ $module ][ $op ] = ! empty( $input[ $module ][ $op ] );
			}
		}

		// Per-ability overrides — scoped to the submitted modules. Prefer the
		// live registered ability category as the oracle (native Mycelium slugs use
		// the mycelium namespace: mycelium/skills-create has category `skills`, not
		// `mycelium`). Fall back to the legacy first segment only when no live
		// ability map is available.
		$category_to_module = $this->category_to_module_map();
		$ability_to_module  = $this->ability_to_module_map( $category_to_module );
		$existing_overrides = ( isset( $existing['_overrides'] ) && is_array( $existing['_overrides'] ) ) ? $existing['_overrides'] : array();
		$normalized_existing = $this->normalize_overrides( $existing_overrides );
		if ( null === $normalized_existing ) {
			// Never turn malformed, currently-untrusted storage into a valid grant.
			return $existing;
		}
		$existing_overrides = $normalized_existing;

		// Keep overrides whose module was NOT submitted; the operator made an
		// authoritative module-level decision for the submitted ones.
		$kept = array();
		foreach ( $existing_overrides as $ability_name => $enabled ) {
			$ability_name = AbilityName::canonical( (string) $ability_name );
			$module       = $this->module_for_ability( $ability_name, $category_to_module, $ability_to_module );
			if ( $module && isset( $submitted[ $module ] ) ) {
				continue;
			}
			// A stale pair of spellings must never make an ability more permissive.
			// Once collapsed, any explicit false wins deterministically.
			$kept[ $ability_name ] = array_key_exists( $ability_name, $kept )
				? ( $kept[ $ability_name ] && (bool) $enabled )
				: (bool) $enabled;
		}

		// Apply newly submitted overrides — only for submitted modules, and only a
		// genuine OFF deviation from the resulting module-level permission (an
		// override that agrees with the module is dead weight).
		$new = array();
		if ( isset( $input['_overrides'] ) && is_array( $input['_overrides'] ) ) {
			foreach ( $input['_overrides'] as $ability_name => $enabled ) {
				$ability_name = preg_replace( '/[^a-z0-9\-\/]/', '', (string) $ability_name );
				if ( '' === $ability_name ) {
					continue;
				}
				$ability_name = AbilityName::canonical( $ability_name );
				$module = $this->module_for_ability( $ability_name, $category_to_module, $ability_to_module );
				if ( ! $module || ! isset( $submitted[ $module ] ) ) {
					continue;
				}
				if ( ! empty( $enabled ) ) {
					continue; // Only OFF overrides are stored (the alpha rule).
				}

				$mp           = $patched[ $module ] ?? array();
				$module_allows = ! empty( $mp['read'] ) || ! empty( $mp['write'] ) || ! empty( $mp['delete'] );
				if ( $module_allows ) {
					$new[ $ability_name ] = false;
				}
			}
		}

		$merged = array_merge( $kept, $new );
		if ( ! empty( $merged ) ) {
			$patched['_overrides'] = $merged;
		} else {
			unset( $patched['_overrides'] );
		}

		return $patched;
	}

	/**
	 * Category-slug → module-slug map, derived from the live registry.
	 *
	 * Each manifest declares the category slugs it owns; the module/operational
	 * slug is the manifest key. Inverting gives category → module. This is the
	 * mapping the override sanitizer needs (an ability name's first segment is its
	 * category) and it is DERIVED, never a parallel hardcoded table.
	 *
	 * @return array<string,string> category slug => module slug.
	 */
	public function category_to_module_map() {
		$map = array();
		foreach ( $this->registry->all() as $slug => $module ) {
			foreach ( $module->categories() as $category ) {
				// First module wins for a shared category (matches register order).
				if ( ! isset( $map[ $category ] ) ) {
					$map[ $category ] = $slug;
				}
			}
		}
		return $map;
	}

	/**
	 * Ability-slug → module-slug map, derived from the live registered category.
	 *
	 * @param array $category_to_module category slug => module slug.
	 * @return array<string,string> ability slug => module slug.
	 */
	private function ability_to_module_map( array $category_to_module ) {
		$out = array();
		foreach ( ScopeMatcher::build_live_category_map() as $ability_slug => $category ) {
			if ( isset( $category_to_module[ $category ] ) ) {
				$out[ AbilityName::canonical( $ability_slug ) ] = $category_to_module[ $category ];
			}
		}
		return $out;
	}

	/**
	 * Resolve an ability override key to its owning module.
	 *
	 * @param string $ability_name
	 * @param array  $category_to_module category slug => module slug.
	 * @param array  $ability_to_module  ability slug => module slug.
	 * @return string|null
	 */
	private function module_for_ability( $ability_name, array $category_to_module, array $ability_to_module ) {
		$ability_name = AbilityName::canonical( $ability_name );
		if ( isset( $ability_to_module[ $ability_name ] ) ) {
			return $ability_to_module[ $ability_name ];
		}

		$parts = explode( '/', (string) $ability_name );
		if ( 'mycelium' === ( $parts[0] ?? '' ) && isset( $parts[1] ) ) {
			foreach ( $category_to_module as $category => $module ) {
				if ( $parts[1] === $category || 0 === strpos( $parts[1], $category . '-' ) ) {
					return $module;
				}
			}
		}
		return $category_to_module[ $parts[0] ] ?? null;
	}

	/**
	 * Invalidate memoised state (after a save). Test seam + post-save refresh.
	 *
	 * @return void
	 */
	public function flush_cache() {
		$this->resolved = null;
		$this->defaults = null;
		$this->storage_trusted = false;
	}

	/**
	 * Validate and normalize a persisted option without widening permissions.
	 *
	 * Partial module maps are retained for backward compatibility. Boolean-like
	 * values written by older WordPress forms are normalized. Override names are
	 * collapsed to canonical WordPress-valid spellings; when aliases conflict,
	 * explicit denial wins. Stale module keys remain valid for upgrades but are
	 * ignored during resolution; malformed module maps, operation values, and
	 * overrides make the store untrusted.
	 *
	 * @param mixed $stored Raw option value.
	 * @return array|null
	 */
	private function normalize_stored_permissions( $stored ) {
		if ( ! is_array( $stored ) ) {
			return null;
		}

		$normalized = array();
		foreach ( $stored as $slug => $permissions ) {
			if ( '_overrides' === $slug ) {
				if ( ! is_array( $permissions ) ) {
					return null;
				}
				$overrides = $this->normalize_overrides( $permissions );
				if ( null === $overrides ) {
					return null;
				}
				$normalized['_overrides'] = $overrides;
				continue;
			}

			if ( ! is_string( $slug ) || '' === $slug || ! is_array( $permissions ) ) {
				return null;
			}
			$normalized[ $slug ] = array();
			foreach ( $permissions as $operation => $enabled ) {
				$value = $this->normalize_boolean( $enabled );
				if ( ! in_array( $operation, array( 'read', 'write', 'delete' ), true ) || null === $value ) {
					return null;
				}
				$normalized[ $slug ][ $operation ] = $value;
			}
		}

		return $normalized;
	}

	/**
	 * Collapse compatibility aliases to their canonical stored key.
	 *
	 * Earlier pre-release stores may contain both `mycelium/group/action` and
	 * `mycelium/group-action`. A false value must survive any collision so stale
	 * data cannot accidentally widen an ability permission.
	 *
	 * @param array $overrides Raw override map.
	 * @return array|null Canonical map, or null for malformed data.
	 */
	private function normalize_overrides( array $overrides ) {
		$normalized = array();
		foreach ( $overrides as $ability_name => $enabled ) {
			$value = $this->normalize_boolean( $enabled );
			if ( ! is_string( $ability_name ) || '' === $ability_name || null === $value ) {
				return null;
			}

			$canonical = AbilityName::canonical( $ability_name );
			if ( '' === $canonical ) {
				return null;
			}
			$normalized[ $canonical ] = array_key_exists( $canonical, $normalized )
				? ( $normalized[ $canonical ] && $value )
				: $value;
		}

		return $normalized;
	}

	/** @param mixed $value @return bool|null */
	private function normalize_boolean( $value ) {
		if ( true === $value || false === $value ) {
			return $value;
		}
		if ( 1 === $value || '1' === $value ) {
			return true;
		}
		if ( 0 === $value || '0' === $value ) {
			return false;
		}
		return null;
	}

	/** @return array */
	private function deny_all_permissions() {
		$denied = array();
		foreach ( $this->default_permissions() as $slug => $permissions ) {
			$denied[ $slug ] = array_fill_keys( array_keys( $permissions ), false );
		}
		return $denied;
	}

	// ── Option I/O (multisite-aware) ─────────────────────────────────────────

	/**
	 * @return array|false The raw stored option, or false when never saved.
	 */
	private function get_option() {
		try {
			if ( is_multisite() ) {
				return get_site_option( self::OPTION, false );
			}
			return get_option( self::OPTION, false );
		} catch ( \Throwable $exception ) {
			$this->storage_faulted = true;
			return false;
		}
	}

	/**
	 * Atomically initialize the option on a genuine first install.
	 *
	 * @param array $value Default permissions.
	 * @return bool
	 */
	private function add_option( array $value ) {
		try {
			if ( is_multisite() ) {
				return (bool) add_site_option( self::OPTION, $value );
			}
			return (bool) add_option( self::OPTION, $value, '', true );
		} catch ( \Throwable $exception ) {
			$this->storage_faulted = true;
			return false;
		}
	}

	/**
	 * @param array $value
	 * @return bool Whether storage contains the submitted value after the write.
	 */
	public function update_option( array $value ) {
		$value = $this->normalize_stored_permissions( $value );
		if ( null === $value ) {
			$this->storage_faulted  = true;
			$this->storage_trusted  = false;
			$this->resolved         = null;
			return false;
		}

		try {
			if ( is_multisite() ) {
				update_site_option( self::OPTION, $value );
			} else {
				update_option( self::OPTION, $value, true );
			}
		} catch ( \Throwable $exception ) {
			$this->storage_faulted = true;
		}
		$this->resolved        = null; // re-resolve next read.
		$this->storage_trusted = false;
		$verified = ! $this->storage_faulted && $this->get_option() === $value;
		$this->storage_faulted = ! $verified;
		return $verified;
	}
}
