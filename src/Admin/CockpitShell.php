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
	private const ADAPTER_PAGE_CLASS = 'WickedEvolutions\McpAdapter\Admin\AdapterAdminPage';

	/** Style handle for the small shared administration shell stylesheet. */
	private const STYLE_HANDLE = 'mycelium-admin-shell';

	/** Script handle for the saved shell-theme initializer. */
	private const SCRIPT_HANDLE = 'mycelium-admin-shell';

	/** Query key used only to keep the server-rendered primary navigation active. */
	private const AREA_QUERY = 'mycelium_area';

	/** Original boot decision, captured before compatibility constants exist. */
	private static ?SiblingGuard $sibling_guard = null;

	/**
	 * Register the shell. Mounted on the `mycelium_boot_admin` seam under
	 * `is_admin()`.
	 *
	 * @param SiblingGuard|null $sibling_guard The already-booted plugin guard.
	 */
	public static function register( ?SiblingGuard $sibling_guard = null ): void {
		self::$sibling_guard = $sibling_guard;
		AbilityExplorer::register();
		// Priority 11: after the adapter's own top-level `add_menu_page` (default
		// priority 10) so the re-parent can remove + re-add it as a submenu.
		add_action( 'admin_menu', array( self::class, 'add_menu' ), 11 );
		add_action( 'network_admin_menu', array( self::class, 'add_menu' ), 11 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
		NoticeIsolation::register( $sibling_guard );
	}

	/**
	 * Load shell-only presentation on a registered Mycelium screen.
	 *
	 * @param string $hook_suffix Current WordPress admin hook suffix.
	 */
	public static function enqueue_assets( $hook_suffix ): void {
		if ( ! is_string( $hook_suffix ) || ! NoticeIsolation::is_owned_screen() || ! defined( 'MYCELIUM_URL' ) ) {
			return;
		}

		wp_enqueue_style(
			self::STYLE_HANDLE,
			MYCELIUM_URL . 'src/Admin/assets/cockpit-shell.css',
			array(),
			defined( 'MYCELIUM_VERSION' ) ? MYCELIUM_VERSION : false
		);
		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			MYCELIUM_URL . 'src/Admin/assets/cockpit-shell.js',
			array(),
			defined( 'MYCELIUM_VERSION' ) ? MYCELIUM_VERSION : false,
			false
		);
		AbilityExplorer::enqueue_assets();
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
		if ( ! self::adapter_is_available() ) {
			return null;
		}

		$adapter = self::ADAPTER_PAGE_CLASS;

		// Drop the adapter's standalone top-level menu (idempotent if absent).
		if ( function_exists( 'remove_menu_page' ) ) {
			remove_menu_page( self::SUBPAGE_ADAPTER );
		}

		// add_menu_page() also registers render_page() on this old top-level
		// hook. Removing the menu entry alone leaves that callback live. The
		// Adapter registers its callback using AdapterAdminPage::class (without
		// a leading slash), so use that exact class-string identity here.
		remove_action(
			'toplevel_page_' . self::SUBPAGE_ADAPTER,
			array( $adapter, 'render_page' )
		);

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
	 * Whether this request has an active adapter projection and its handlers.
	 *
	 * Source classes are deliberately autoloadable even while the connection
	 * layer is disabled, so class existence alone is not availability evidence.
	 */
	public static function adapter_is_available(): bool {
		if ( null !== self::$sibling_guard && ! self::$sibling_guard->should_register() ) {
			return false;
		}
		// The adapter source may be autoloadable even when its boot gate stood the
		// connection layer down. A class being present is not permission to expose
		// its settings forms: only the subsystem's enabled predicate proves that
		// their handlers were registered for this request.
		if ( ! function_exists( 'mycelium_mcp_adapter_enabled' ) || ! mycelium_mcp_adapter_enabled() ) {
			return false;
		}

		return class_exists( self::ADAPTER_PAGE_CLASS );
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
		self::render_shell_start();
		NoticeIsolation::render_owned_notice_region();
		// Preserve established mount IDs while replacing their placeholder content
		// with the native explorer. The companion stays hidden until it has a
		// governed chat implementation; this is not a dummy composer.
		echo '<div id="mycelium-abilities-app" class="mycelium-mount" data-surface="abilities-permissions">';
		AbilityExplorer::render_runtime();
		echo '</div>';
		echo '<div id="mycelium-chat-app" class="mycelium-mount" data-surface="cockpit-chat" hidden></div>';
		self::render_shell_end();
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
		self::render_shell_start();
		NoticeIsolation::render_owned_notice_region();
		echo '<div id="mycelium-knowledge-app" class="mycelium-mount" data-surface="knowledge-layer">';
		// The moved Vue SPA mounts onto #abilities-kl-app (its built bundle's
		// hard-coded mount target). Kept as the alpha id so the byte-identical
		// bundle mounts without a rebuild.
		$settings_links = '';
		if ( self::adapter_is_available() ) {
			$settings_links = ' data-mycelium-settings-network-url="' . esc_attr( self::area_url( 'settings-network' ) ) . '" data-mycelium-settings-license-url="' . esc_attr( self::area_url( 'settings-license' ) ) . '"';
		}
		echo '<div id="abilities-kl-app"' . $settings_links . '>';
		echo '<p>' . esc_html__( 'The Knowledge Layer interface mounts here.', 'mycelium' ) . '</p>';
		echo '</div>';
		echo '</div>';
		self::render_shell_end();
	}

	/**
	 * Open the shared Mycelium shell. AdapterAdminPage uses this same renderer so
	 * PHP and Vue-administered surfaces have one primary navigation.
	 */
	public static function render_shell_start(): void {
		echo '<div class="wrap mycelium-admin-shell" data-chat-mode="hidden" data-theme="dark">';
		echo '<header class="mycelium-shell-header">';
		echo '<a class="mycelium-shell-brand" href="' . esc_url( self::area_url( 'overview' ) ) . '">' . esc_html__( 'Mycelium', 'mycelium' ) . '</a>';
		echo '<nav class="mycelium-shell-primary" aria-label="' . esc_attr__( 'Mycelium work areas', 'mycelium' ) . '">';
		foreach ( self::primary_navigation() as $area => $label ) {
			$current = self::current_area() === $area ? ' aria-current="page"' : '';
			echo '<a data-mycelium-area="' . esc_attr( $area ) . '" href="' . esc_url( self::area_url( $area ) ) . '"' . $current . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		echo '<div class="mycelium-shell-utilities">';
		$current = self::current_area() === 'settings' ? ' aria-current="page"' : '';
		echo '<a data-mycelium-area="settings" href="' . esc_url( self::area_url( 'settings' ) ) . '"' . $current . '>' . esc_html__( 'Settings', 'mycelium' ) . '</a>';
		echo '<span class="mycelium-shell-chat-status" role="status">' . esc_html__( 'Chat planned', 'mycelium' ) . '</span>';
		echo '</div></header>';
		echo '<div class="mycelium-shell-workspace" data-chat-mode="hidden"><main class="mycelium-shell-center">';
	}

	/** Close the shared shell opened by render_shell_start(). */
	public static function render_shell_end(): void {
		echo '</main>';
		// This remains hidden in production. The Chat phase owns state changes
		// between the pinned, floating, compact and hidden layout modes.
		echo '<aside id="mycelium-chat-companion" class="mycelium-chat-companion" aria-label="' . esc_attr__( 'Chat', 'mycelium' ) . '" hidden>';
		echo '<p>' . esc_html__( 'Chat is planned and is not available in this build.', 'mycelium' ) . '</p>';
		echo '</aside></div></div>';
	}

	/** @return array<string,string> Ordered labels for the shared primary navigation. */
	private static function primary_navigation(): array {
		$navigation = array(
			'overview'   => __( 'Overview', 'mycelium' ),
			'knowledge'  => __( 'Knowledge', 'mycelium' ),
			'abilities'  => __( 'Abilities', 'mycelium' ),
		);
		if ( self::adapter_is_available() ) {
			$navigation['connections'] = __( 'Connections', 'mycelium' );
		}
		$navigation['activity'] = __( 'Activity', 'mycelium' );

		return $navigation;
	}

	/**
	 * Build an existing, capability-gated destination for a shell area.
	 *
	 * The query key controls only the shell's active visual state. Hash routes
	 * remain client-side Knowledge routes, preserving deep links and history
	 * without changing REST, permission, or adapter form contracts.
	 */
	private static function area_url( string $area ): string {
		$base = function_exists( 'is_network_admin' ) && is_network_admin()
			? network_admin_url( 'admin.php' )
			: admin_url( 'admin.php' );

		switch ( $area ) {
			case 'overview':
				return add_query_arg( array( 'page' => self::SUBPAGE_KNOWLEDGE, self::AREA_QUERY => 'overview' ), $base ) . '#/dashboard';
			case 'knowledge':
				return add_query_arg( array( 'page' => self::SUBPAGE_KNOWLEDGE, self::AREA_QUERY => 'knowledge' ), $base ) . '#/documents';
			case 'connections':
				return add_query_arg( array( 'page' => self::SUBPAGE_ADAPTER, 'tab' => 'bridges', self::AREA_QUERY => 'connections' ), $base );
			case 'activity':
				return add_query_arg( array( 'page' => self::SUBPAGE_KNOWLEDGE, self::AREA_QUERY => 'activity' ), $base ) . '#/activity';
			case 'settings':
				return add_query_arg( array( 'page' => self::SUBPAGE_KNOWLEDGE, self::AREA_QUERY => 'settings' ), $base ) . '#/diagnostics';
			case 'settings-network':
				return add_query_arg( array( 'page' => self::SUBPAGE_ADAPTER, 'tab' => 'safety', 'mcp_section' => 'network', self::AREA_QUERY => 'settings' ), $base );
			case 'settings-license':
				return add_query_arg( array( 'page' => self::SUBPAGE_ADAPTER, 'tab' => 'abilities', 'subtab' => 'license', self::AREA_QUERY => 'settings' ), $base );
			case 'abilities':
			default:
				return add_query_arg( array( 'page' => self::SUBPAGE_ABILITIES, self::AREA_QUERY => 'abilities' ), $base );
		}
	}

	/** Resolve the active primary area from a whitelisted shell query value. */
	private static function current_area(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation state.
		$area = isset( $_GET[ self::AREA_QUERY ] ) ? sanitize_key( wp_unslash( (string) $_GET[ self::AREA_QUERY ] ) ) : '';
		if ( array_key_exists( $area, self::primary_navigation() ) || 'settings' === $area ) {
			return $area;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page selection.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		if ( self::SUBPAGE_ADAPTER === $page ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection.
			$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : '';
			// The existing adapter's Safety tab is MCP data protection, which is
			// an Abilities concern. Only Connected Bridges maps to Connections;
			// Settings is selected explicitly by its preserved license URL above.
			return 'bridges' === $tab ? 'connections' : 'abilities';
		}

		return self::SUBPAGE_KNOWLEDGE === $page ? 'knowledge' : 'abilities';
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
