<?php
/**
 * Cockpit shell v1 — the one admin menu that houses every Mycelium surface.
 *
 * Stage 4 (ledger Slot, issue #14): information architecture only. The shell
 * registers ONE top-level "Mycelium" menu and re-parents the three moved
 * surfaces under it as submenus:
 *
 *   1. Abilities & Permissions — the abilities/permissions dashboard mount
 *      point (the AFA-style governance surface). Placeholder shell here; the
 *      dashboard UI itself is Arc 3, not this stage.
 *   2. Knowledge Layer — an SPA mount-point placeholder (`<div id=...>`). No
 *      product UI; the SPA build mounts here in a later stage.
 *   3. MCP Adapter — the existing {@see AdapterAdminPage} consolidated tab
 *      shell, re-parented as a submenu. Its top-level slug `mcp-adapter` is
 *      PRESERVED (it becomes the submenu slug), so existing bookmarks resolve.
 *
 * IA only, zero new product UI (PLAN: product UI design is Arc 3). The shell is
 * purely additive in the kernel — it touches no adapter code. It hooks
 * `admin_menu` at a LATER priority than the adapter's own top-level
 * registration, then removes the adapter's standalone top-level menu and re-adds
 * it as a submenu of `mycelium` (the standard WordPress re-parenting idiom). The
 * adapter renders through its own unchanged {@see AdapterAdminPage::render_page}.
 *
 * Legacy slug redirects are owned by {@see LegacyMenuRedirector}.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Admin
 */

declare( strict_types=1 );

namespace WickedEvolutions\Mycelium\Admin;

use WickedEvolutions\Mycelium\Core\SiblingGuard;

/**
 * The consolidated Mycelium admin shell (information architecture v1).
 */
final class CockpitShell {

	/** Top-level menu slug — the cockpit root. */
	public const PAGE_SLUG = 'mycelium';

	/** Submenu slug: the abilities/permissions dashboard mount point. */
	public const SUBPAGE_ABILITIES = 'mycelium';

	/** Submenu slug: the Knowledge Layer SPA mount point. */
	public const SUBPAGE_KNOWLEDGE = 'mycelium-knowledge';

	/**
	 * Submenu slug: the Abilities MCP Adapter surface. PRESERVED from the
	 * adapter's own top-level slug so legacy bookmarks to `?page=mcp-adapter`
	 * keep resolving — the adapter becomes a submenu under this same slug.
	 */
	public const SUBPAGE_ADAPTER = 'mcp-adapter';

	/**
	 * The adapter page class, referenced as a string so the shell does not hard
	 * depend on the adapter subsystem being present (it is gated by the sibling
	 * guard + connection-layer setting). Re-parenting is skipped when absent.
	 */
	private const ADAPTER_PAGE_CLASS = '\WickedEvolutions\McpAdapter\Admin\AdapterAdminPage';

	/**
	 * Register the shell. Mounted on the `mycelium_boot_admin` seam under
	 * `is_admin()`.
	 *
	 * @param SiblingGuard|null $sibling_guard The already-booted plugin guard.
	 */
	public static function register( ?SiblingGuard $sibling_guard = null ): void {
		// Priority 11: after the adapter's own top-level `add_menu_page` (default
		// priority 10) so the re-parent can remove + re-add it as a submenu.
		add_action( 'admin_menu', array( self::class, 'add_menu' ), 11 );
		add_action( 'network_admin_menu', array( self::class, 'add_menu' ), 11 );
		NoticeIsolation::register( $sibling_guard );
	}

	/**
	 * The required capability for the current admin context.
	 */
	private static function capability(): string {
		return function_exists( 'is_network_admin' ) && is_network_admin()
			? 'manage_network_options'
			: 'manage_options';
	}

	/**
	 * Register the top-level menu + the three submenus, and re-parent the adapter.
	 */
	public static function add_menu(): void {
		$capability = self::capability();
		NoticeIsolation::begin_screen_registration();

		$top_level_hook = add_menu_page(
			__( 'Mycelium', 'mycelium' ),
			__( 'Mycelium', 'mycelium' ),
			$capability,
			self::PAGE_SLUG,
			array( self::class, 'render_abilities_dashboard' ),
			'dashicons-networking',
			80
		);
		if ( is_string( $top_level_hook ) ) {
			NoticeIsolation::record_owned_screen( self::PAGE_SLUG, $top_level_hook );
		}

		// Submenu 1 — Abilities & Permissions (the default submenu shares the
		// parent slug so the top-level click lands here).
		$abilities_hook = add_submenu_page(
			self::PAGE_SLUG,
			__( 'Abilities & Permissions', 'mycelium' ),
			__( 'Abilities & Permissions', 'mycelium' ),
			$capability,
			self::SUBPAGE_ABILITIES,
			array( self::class, 'render_abilities_dashboard' )
		);
		if ( is_string( $abilities_hook ) ) {
			NoticeIsolation::record_owned_screen( self::SUBPAGE_ABILITIES, $abilities_hook );
		}

		// Submenu 2 — Knowledge Layer SPA mount point.
		$knowledge_hook = add_submenu_page(
			self::PAGE_SLUG,
			__( 'Knowledge Layer', 'mycelium' ),
			__( 'Knowledge Layer', 'mycelium' ),
			$capability,
			self::SUBPAGE_KNOWLEDGE,
			array( self::class, 'render_knowledge_mount' )
		);
		if ( is_string( $knowledge_hook ) ) {
			NoticeIsolation::record_owned_screen( self::SUBPAGE_KNOWLEDGE, $knowledge_hook );
		}

		$adapter_hook = self::reparent_adapter( $capability );
		if ( null !== $adapter_hook ) {
			NoticeIsolation::record_owned_screen( self::SUBPAGE_ADAPTER, $adapter_hook );
		}
	}

	/**
	 * Re-parent the Abilities MCP Adapter page under the cockpit.
	 *
	 * The adapter registers its own top-level menu (slug `mcp-adapter`) at the
	 * default `admin_menu` priority. We run later (priority 11), drop that
	 * standalone top-level entry, and re-add the SAME slug as a submenu of
	 * `mycelium`, rendering through the adapter's own unchanged render callback.
	 * The slug is preserved so `?page=mcp-adapter` bookmarks resolve unchanged.
	 *
	 * Skipped (no-op) when the adapter subsystem is not loaded — the cockpit
	 * still houses the abilities + knowledge surfaces.
	 *
	 * @param string $capability Required capability for the current context.
	 */
	private static function reparent_adapter( string $capability ): ?string {
		$adapter = self::ADAPTER_PAGE_CLASS;
		if ( ! class_exists( $adapter ) ) {
			return null;
		}

		// Drop the adapter's standalone top-level menu (idempotent if absent).
		if ( function_exists( 'remove_menu_page' ) ) {
			remove_menu_page( self::SUBPAGE_ADAPTER );
		}

		$hook = add_submenu_page(
			self::PAGE_SLUG,
			__( 'MCP Adapter', 'mycelium' ),
			__( 'MCP Adapter', 'mycelium' ),
			$capability,
			self::SUBPAGE_ADAPTER,
			array( $adapter, 'render_page' )
		);

		return is_string( $hook ) ? $hook : null;
	}

	/**
	 * Render the Abilities & Permissions surface.
	 *
	 * IA placeholder: a heading + a mount point for the governance dashboard, plus
	 * the Stage 7c cockpit-chat mount slot. The dashboard + chat UIs are J + Claude
	 * Design later — this stage only establishes the shell slots. The chat slot
	 * carries `data-surface="cockpit-chat"` so the later visual build mounts there;
	 * it is driven server-side by the chat/* abilities (mycelium/chat-start-session,
	 * mycelium/chat-send-turn, mycelium/chat-get-transcript, mycelium/chat-close-session), which run the
	 * TurnEngine under the admin's identity + the interactive approval posture.
	 */
	public static function render_abilities_dashboard(): void {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}
		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Abilities &amp; Permissions', 'mycelium' ) . '</h1>';
		NoticeIsolation::render_owned_notice_region();
		echo '<div id="mycelium-abilities-app" class="mycelium-mount" data-surface="abilities-permissions">';
		echo '<p>' . esc_html__( 'The abilities and permissions dashboard mounts here.', 'mycelium' ) . '</p>';
		echo '</div>';
		// Stage 7c — the cockpit chat door (IA slot only; the visual UI is later).
		echo '<div id="mycelium-chat-app" class="mycelium-mount" data-surface="cockpit-chat">';
		echo '<p>' . esc_html__( 'The cockpit chat surface mounts here (driven by the chat/* abilities).', 'mycelium' ) . '</p>';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Render the Knowledge Layer SPA mount point.
	 *
	 * Stage 5 (Arc 2): the moved Knowledge Layer Vue SPA now mounts here. The
	 * built bundle (admin/kl/js/app.js) hard-mounts to `#abilities-kl-app` (the
	 * alpha's mount id), so the cockpit wrapper carries that id INSIDE its
	 * `#mycelium-knowledge-app` cockpit-surface div — assets only, no UI redesign
	 * and no bundle rebuild. The asset enqueue is owned by
	 * mycelium_enqueue_knowledge_spa() (includes/knowledge.php), gated to this page.
	 * The inner placeholder `<p>` stays as a no-JS fallback the SPA replaces on mount.
	 */
	public static function render_knowledge_mount(): void {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}
		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Knowledge Layer', 'mycelium' ) . '</h1>';
		NoticeIsolation::render_owned_notice_region();
		echo '<div id="mycelium-knowledge-app" class="mycelium-mount" data-surface="knowledge-layer">';
		// The moved Vue SPA mounts onto #abilities-kl-app (its built bundle's
		// hard-coded mount target). Kept as the alpha id so the byte-identical
		// bundle mounts without a rebuild.
		echo '<div id="abilities-kl-app">';
		echo '<p>' . esc_html__( 'The Knowledge Layer interface mounts here.', 'mycelium' ) . '</p>';
		echo '</div>';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * @return string[] Ordered submenu slugs the shell houses.
	 */
	public static function subpage_slugs(): array {
		return array(
			self::SUBPAGE_ABILITIES,
			self::SUBPAGE_KNOWLEDGE,
			self::SUBPAGE_ADAPTER,
		);
	}
}
