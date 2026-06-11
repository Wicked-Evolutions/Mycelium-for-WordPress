<?php
/**
 * License Manager seam stub (Stage 2.2 — Fluent suite move).
 *
 * FLAGGED STUBBED SEAM. The moved Fluent support file `tier-gate.php` defines
 * the `fluent_abilities_pro_gate()` compat global (1 of the 55 Fluent compat
 * globals — the contract surface), and that function references
 * `Fluent_Abilities_License_Manager::is_pro_active()` /
 * `::pro_required_error()`. The real license manager
 * (abilities-for-fluent-plugins `includes/license-manager.php`) is EXCLUDED from
 * this lane — it is the product's EDD/store license client (HTTP activation,
 * caching, transients) and belongs to the release/licensing stage (Slot 3),
 * not the suite move.
 *
 * Why this seam instead of moving the real manager:
 *   - The kernel `Core\Registrar` does NOT call `fluent_abilities_pro_gate()`.
 *     Tier gating is kernel-INJECTED (the `pro_gate` constructor callable,
 *     default passthrough until the license manager lands). The moved Fluent
 *     ability files register through the `Fluent_Abilities_Registrar` compat
 *     adapter, which is backed by the kernel Registrar — so the alpha's
 *     `fluent_abilities_pro_gate()` path is never on the live registration or
 *     execute path in Mycelium.
 *   - But `fluent_abilities_pro_gate()` must still be DEFINED (third-party code
 *     and the compat-globals contract depend on it), and `tier-gate.php`
 *     references this class. This seam keeps that reference resolvable WITHOUT
 *     pulling the excluded license client.
 *
 * Behaviour: `is_pro_active()` returns true (Mycelium's tiering is owned by the
 * injected kernel pro_gate, not this class — a stub that denied here would
 * misrepresent the kernel's actual gating). `pro_required_error()` returns the
 * same typed WP_Error shape the real manager returns, so any direct caller of
 * the compat global gets a faithful response shape.
 *
 * Replaced forward: when the real licensing stage lands, the genuine
 * `Fluent_Abilities_License_Manager` (or the kernel's license manager) defines
 * this class first and the `class_exists` guard makes this seam a no-op.
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Fluent_Abilities_License_Manager' ) ) {
	/**
	 * Minimal license-manager seam — defines only the surface `tier-gate.php`
	 * references. NOT the product license client (that is Slot 3 / release).
	 */
	class Fluent_Abilities_License_Manager {

		/**
		 * Mycelium owns tiering through the injected kernel pro_gate, not this
		 * class. Returns true so the alpha pro_gate (if ever called directly)
		 * does not erroneously deny on a Mycelium install.
		 *
		 * @return bool
		 */
		public static function is_pro_active() {
			return true;
		}

		/**
		 * Faithful typed error for any direct caller of the compat global.
		 *
		 * @param string $ability_name The ability slug (for the message).
		 * @return \WP_Error
		 */
		public static function pro_required_error( $ability_name ) {
			return new \WP_Error(
				'mycelium_pro_required',
				'A Pro license is required for this ability.',
				array(
					'status'  => 402,
					'ability' => $ability_name,
				)
			);
		}
	}
}
