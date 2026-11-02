<?php
/**
 * Active-sibling guard — the one technical necessity of light coexistence.
 *
 * Per the light-coexistence posture, Mycelium is its own release; users
 * uninstall the three standalone plugins it consolidates. The single thing that
 * must never happen during the swap is a runtime registry collision: Mycelium
 * and an old standalone plugin both registering the same ability name. If a
 * sibling is still active, Mycelium cleanly does NOT register — a no-op, never a
 * fatal, never a partial registration — and queues a persistent admin notice
 * naming the plugin(s) to deactivate.
 *
 * Detection is by each sibling's guarded version constant — the stable signal
 * that survives plugin load order (the Abilities for Fluent Plugins lesson):
 *   - Abilities for AI            ABILITIES_FOR_AI_VERSION
 *   - Abilities for Fluent Plugins  FLUENT_ABILITIES_VERSION
 *   - Abilities MCP Adapter       ABILITIES_MCP_ADAPTER_VERSION
 *
 * This is deliberately a small class + notice, not a subsystem. Bridge
 * authentication flows are outside this guard; operators must verify abilities
 * and connections before uninstalling a standalone plugin.
 *
 * @package WickedEvolutions\Mycelium\Core
 */

namespace WickedEvolutions\Mycelium\Core;

defined( 'ABSPATH' ) || exit;

class SiblingGuard {

	/**
	 * Sibling plugins to detect, keyed by guarded version constant.
	 *
	 * Value is the product's full name (used verbatim in the admin notice).
	 *
	 * @var array<string,string>
	 */
	private const SIBLINGS = array(
		'ABILITIES_FOR_AI_VERSION'      => 'Abilities for AI',
		'FLUENT_ABILITIES_VERSION'      => 'Abilities for Fluent Plugins',
		'ABILITIES_MCP_ADAPTER_VERSION' => 'Abilities MCP Adapter',
	);

	/**
	 * The sibling decision, snapshotted once on first evaluation.
	 *
	 * The active-sibling decision is a per-request FACT, fixed at the moment the
	 * guard is first consulted (boot). It must NOT flip mid-request — and that
	 * matters concretely: the moved Abilities for Fluent Plugins suite defines a
	 * `FLUENT_ABILITIES_VERSION` COMPAT constant (the byte-faithful boards +
	 * security files reference it). That constant name is ALSO the standalone
	 * plugin's sibling-detection signal. Without snapshotting, Mycelium defining
	 * its own compat constant after boot would make the guard report a sibling
	 * that isn't there and refuse to register its own abilities — a self-deadlock.
	 * Snapshotting the decision once (before any Fluent compat constant is
	 * defined) makes the guard robust: a constant Mycelium itself defines later
	 * cannot retroactively flip the decision.
	 *
	 * @var string[]|null Null until first evaluated; then the frozen sibling list.
	 */
	private $sibling_snapshot = null;

	/**
	 * Names of the active sibling plugins detected on this host.
	 *
	 * Evaluated once (live `defined()` scan) and snapshotted; subsequent calls
	 * return the frozen result. Order follows the SIBLINGS declaration order —
	 * deterministic for the notice text and for tests.
	 *
	 * @return string[] Full product names of active siblings (empty if none).
	 */
	public function active_siblings() {
		if ( null === $this->sibling_snapshot ) {
			$active = array();
			foreach ( self::SIBLINGS as $constant => $name ) {
				if ( defined( $constant ) ) {
					$active[] = $name;
				}
			}
			$this->sibling_snapshot = $active;
		}
		return $this->sibling_snapshot;
	}

	/**
	 * Whether any consolidated sibling plugin is active.
	 *
	 * When true, Mycelium must short-circuit its ability + category registration
	 * to avoid a registry collision.
	 *
	 * @return bool
	 */
	public function has_active_sibling() {
		return array() !== $this->active_siblings();
	}

	/**
	 * The persistent admin notice text naming the plugin(s) to deactivate.
	 *
	 * Returns null when no sibling is active (nothing to warn about). The text
	 * names every active sibling so the operator knows exactly what to remove.
	 *
	 * @return string|null
	 */
	public function notice_text() {
		$siblings = $this->active_siblings();
		if ( array() === $siblings ) {
			return null;
		}

		$list = $this->join_names( $siblings );

		return sprintf(
			/* translators: %s: comma-separated list of active sibling plugin names. */
			'Mycelium has paused its ability registration because %s is still active. '
			. 'These plugins are now part of Mycelium, so running both would register the same '
			. 'abilities twice. Back up your site, deactivate the listed plugins, then verify '
			. "Mycelium's abilities and connections. If verification succeeds, uninstall the "
			. 'listed plugins. If verification fails, restore your previous setup or backup and '
			. 'investigate.',
			$list
		);
	}

	/**
	 * Wire the guard: when a sibling is active, queue the admin notice. Callers
	 * use should_register() to decide whether to run registration.
	 *
	 * Idempotent — safe to call once on boot. Does nothing destructive; only
	 * registers the admin_notices listener when there is a sibling to report.
	 *
	 * @return void
	 */
	public function boot() {
		if ( ! $this->has_active_sibling() ) {
			return;
		}

		add_action(
			'admin_notices',
			function () {
				$text = $this->notice_text();
				if ( null === $text ) {
					return;
				}
				printf(
					'<div class="notice notice-warning"><p><strong>%s</strong> %s</p></div>',
					esc_html( 'Mycelium' ),
					esc_html( $text )
				);
			}
		);
	}

	/**
	 * Whether Mycelium should register its abilities + categories on this host.
	 *
	 * False when any sibling is active (clean short-circuit). The boot file gates
	 * the two registration phases on this.
	 *
	 * @return bool
	 */
	public function should_register() {
		return ! $this->has_active_sibling();
	}

	/**
	 * Join names into a human list: "A", "A and B", "A, B, and C".
	 *
	 * @param string[] $names
	 * @return string
	 */
	private function join_names( array $names ) {
		$count = count( $names );
		if ( 1 === $count ) {
			return $names[0];
		}
		if ( 2 === $count ) {
			return $names[0] . ' and ' . $names[1];
		}
		$last = array_pop( $names );
		return implode( ', ', $names ) . ', and ' . $last;
	}
}
