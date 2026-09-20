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

	/** The dashboard shares the top-level slug so Mycelium opens its overview. */
	public const SUBPAGE_DASHBOARD = 'mycelium';

	/** Submenu slug: the existing abilities explorer and permissions renderer. */
	public const SUBPAGE_ABILITIES = 'mycelium-abilities';

	/** Submenu slug: an explicit shortcut into the existing permissions view. */
	public const SUBPAGE_PERMISSIONS = 'mycelium-permissions';

	/** Submenu slug: an explicit shortcut into the existing MCP safety view. */
	public const SUBPAGE_MCP_DATA_PROTECTION = 'mycelium-mcp-data-protection';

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
		add_filter( 'parent_file', array( self::class, 'knowledge_menu_parent' ) );
		add_filter( 'submenu_file', array( self::class, 'knowledge_menu_shortcut' ) );
		add_filter( 'admin_body_class', array( self::class, 'admin_body_class' ) );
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
		// The shortcut uses the same native Safety renderer, so it also needs
		// the adapter's assets during enqueueing, before that renderer runs.
		if ( self::SUBPAGE_MCP_DATA_PROTECTION === ( $_GET['page'] ?? '' ) && self::adapter_is_available() ) {
			$adapter = self::ADAPTER_PAGE_CLASS;
			$adapter::enqueue_assets( self::SUBPAGE_ADAPTER );
		}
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
			array( self::class, 'render_default_landing' ),
			'dashicons-networking',
			80
		);
		if ( is_string( $top_level_hook ) ) {
			NoticeIsolation::record_owned_screen( self::PAGE_SLUG, $top_level_hook );
			// The Knowledge bundle intentionally owns its own asset enqueue gate.
			// Route the shell root to that existing page before headers are emitted
			// instead of duplicating its asset registration on a second hook.
			add_action( 'load-' . $top_level_hook, array( self::class, 'maybe_redirect_default_dashboard' ) );
		}

		// These shortcuts deliberately reuse their existing renderers. They do not
		// introduce a second data path for the same governed screen.
		$dashboard_hook = add_submenu_page(
			self::PAGE_SLUG,
			__( 'Dashboard', 'mycelium' ),
			__( 'Dashboard', 'mycelium' ),
			$capability,
			self::SUBPAGE_DASHBOARD,
			array( self::class, 'render_default_landing' )
		);
		if ( is_string( $dashboard_hook ) ) {
			NoticeIsolation::record_owned_screen( self::SUBPAGE_DASHBOARD, $dashboard_hook );
			add_action( 'load-' . $dashboard_hook, array( self::class, 'maybe_redirect_default_dashboard' ) );
		}

		$abilities_hook = add_submenu_page(
			self::PAGE_SLUG,
			__( 'Abilities', 'mycelium' ),
			__( 'Abilities', 'mycelium' ),
			$capability,
			self::SUBPAGE_ABILITIES,
			array( self::class, 'render_abilities_dashboard' )
		);
		if ( is_string( $abilities_hook ) ) {
			NoticeIsolation::record_owned_screen( self::SUBPAGE_ABILITIES, $abilities_hook );
		}

		$permissions_hook = add_submenu_page(
			self::PAGE_SLUG,
			__( 'Permissions', 'mycelium' ),
			__( 'Permissions', 'mycelium' ),
			$capability,
			self::SUBPAGE_PERMISSIONS,
			array( self::class, 'render_permissions_dashboard' )
		);
		if ( is_string( $permissions_hook ) ) {
			NoticeIsolation::record_owned_screen( self::SUBPAGE_PERMISSIONS, $permissions_hook );
		}

		if ( self::adapter_is_available() ) {
			$data_protection_hook = add_submenu_page(
				self::PAGE_SLUG,
				__( 'MCP Data Protection', 'mycelium' ),
				__( 'MCP Data Protection', 'mycelium' ),
				$capability,
				self::SUBPAGE_MCP_DATA_PROTECTION,
				array( self::class, 'render_mcp_data_protection' )
			);
			if ( is_string( $data_protection_hook ) ) {
				NoticeIsolation::record_owned_screen( self::SUBPAGE_MCP_DATA_PROTECTION, $data_protection_hook );
			}
		}

		$adapter_hook = self::reparent_adapter( $capability );
		if ( null !== $adapter_hook ) {
			NoticeIsolation::record_owned_screen( self::SUBPAGE_ADAPTER, $adapter_hook );
			add_action( 'load-' . $adapter_hook, array( self::class, 'maybe_redirect_adapter_default' ) );
		}

		// Register the existing Knowledge URL as a hidden admin page. Registering
		// under Mycelium and then removing it makes WordPress resolve a different
		// hook on direct requests, rejecting otherwise authorized administrators.
		$knowledge_hook = add_submenu_page(
			'',
			__( 'Knowledge Layer', 'mycelium' ),
			__( 'Knowledge Layer', 'mycelium' ),
			$capability,
			self::SUBPAGE_KNOWLEDGE,
			array( self::class, 'render_knowledge_mount' )
		);
		if ( is_string( $knowledge_hook ) ) {
			NoticeIsolation::record_owned_screen( self::SUBPAGE_KNOWLEDGE, $knowledge_hook );
			add_action( 'load-' . $knowledge_hook, static function (): void {
				$GLOBALS['title'] = __( 'Mycelium', 'mycelium' );
			} );
		}
		if ( function_exists( 'remove_submenu_page' ) ) {
			remove_submenu_page( '', self::SUBPAGE_KNOWLEDGE );
		}
	}

	/** Keep the hidden Knowledge application inside the Mycelium menu. */
	public static function knowledge_menu_parent( $parent_file ) {
		return NoticeIsolation::is_owned_screen() && self::SUBPAGE_KNOWLEDGE === ( $_GET['page'] ?? '' )
			? self::PAGE_SLUG
			: $parent_file;
	}

	/** Only Dashboard has a WordPress shortcut within the Knowledge application. */
	public static function knowledge_menu_shortcut( $submenu_file ) {
		if ( ! NoticeIsolation::is_owned_screen() ) {
			return $submenu_file;
		}
		$page = $_GET['page'] ?? '';
		if ( self::SUBPAGE_KNOWLEDGE === $page ) {
			return 'overview' === self::current_area() ? self::SUBPAGE_DASHBOARD : self::SUBPAGE_KNOWLEDGE;
		}
		if ( self::PAGE_SLUG === $page && 'abilities' === self::current_area() ) {
			return 'permissions' === ( $_GET['abilities_view'] ?? '' ) ? self::SUBPAGE_PERMISSIONS : self::SUBPAGE_ABILITIES;
		}
		if ( self::SUBPAGE_ADAPTER === $page ) {
			if ( 'settings' === self::current_area() ) {
				return self::SUBPAGE_KNOWLEDGE;
			}
			if ( 'abilities' === self::current_area() ) {
				return 'safety' === ( $_GET['tab'] ?? '' ) ? self::SUBPAGE_MCP_DATA_PROTECTION : self::SUBPAGE_ABILITIES;
			}
		}
		return $submenu_file;
	}

	/** Remove WordPress content gutters only on a resolved, owned screen. */
	public static function admin_body_class( string $classes ): string {
		return NoticeIsolation::is_owned_screen() ? $classes . ' mycelium-admin-screen' : $classes;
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
			__( 'AI Connections', 'mycelium' ),
			__( 'AI Connections', 'mycelium' ),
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
		self::render_ability_surface();
	}

	/** Render the established permissions view without introducing a new writer. */
	public static function render_permissions_dashboard(): void {
		self::render_ability_surface( 'permissions' );
	}

	/**
	 * The root slug used to be the Ability Explorer. Keep those bookmarked
	 * `mycelium_area=abilities` destinations working while making an unqualified
	 * Mycelium click land on Dashboard.
	 */
	public static function render_default_landing(): void {
		// The explorer has long emitted this view key on the root slug. Keep a
		// direct permission bookmark valid even when it predates the shell area.
		$requested_view = isset( $_GET['abilities_view'] ) ? sanitize_key( wp_unslash( (string) $_GET['abilities_view'] ) ) : '';
		if ( 'abilities' === self::current_area() || in_array( $requested_view, array( 'explorer', 'permissions' ), true ) || ( self::$sibling_guard && ! self::$sibling_guard->should_register() ) ) {
			self::render_ability_surface();
			return;
		}
		self::render_knowledge_mount();
	}

	/**
	 * Route an unqualified cockpit root request through the established Knowledge
	 * page, where its SPA bundle is already capability-gated and enqueued.
	 *
	 * This runs from the WordPress screen load hook, before admin output. Direct
	 * legacy root ability and permissions requests remain on their existing
	 * native renderer.
	 */
	public static function maybe_redirect_default_dashboard(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation state.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only legacy view selection.
		$view = isset( $_GET['abilities_view'] ) ? sanitize_key( wp_unslash( (string) $_GET['abilities_view'] ) ) : '';
		if ( self::SUBPAGE_DASHBOARD !== $page || '' !== $view || 'abilities' === self::current_area() || ( self::$sibling_guard && ! self::$sibling_guard->should_register() ) || headers_sent() ) {
			return;
		}

		wp_safe_redirect( self::area_url( 'overview' ) );
		exit;
	}

	/**
	 * The re-parented adapter keeps its legacy slug, but the visible AI
	 * Connections shortcut starts at its existing Bridges (clients) tab.
	 */
	public static function maybe_redirect_adapter_default(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation state.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only adapter tab selection.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : '';
		if ( self::SUBPAGE_ADAPTER !== $page || '' !== $tab || headers_sent() ) {
			return;
		}

		wp_safe_redirect( self::area_url( 'connections' ) );
		exit;
	}

	/** Render a native ability surface while retaining its existing query contract. */
	private static function render_ability_surface( ?string $view = null ): void {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}
		$previous_view = $_GET['abilities_view'] ?? null;
		if ( null !== $view ) {
			$_GET['abilities_view'] = $view;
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
		if ( null === $previous_view ) {
			unset( $_GET['abilities_view'] );
		} else {
			$_GET['abilities_view'] = $previous_view;
		}
	}

	/** Route the shortcut through the adapter's unchanged safety renderer. */
	public static function render_mcp_data_protection(): void {
		if ( ! self::adapter_is_available() ) {
			return;
		}
		$previous_page = $_GET['page'] ?? null;
		$previous_tab = $_GET['tab'] ?? null;
		$_GET['page'] = self::SUBPAGE_ADAPTER;
		$_GET['tab']  = 'safety';
		$adapter      = self::ADAPTER_PAGE_CLASS;
		$adapter::render_page();
		if ( null === $previous_page ) {
			unset( $_GET['page'] );
		} else {
			$_GET['page'] = $previous_page;
		}
		if ( null === $previous_tab ) {
			unset( $_GET['tab'] );
		} else {
			$_GET['tab'] = $previous_tab;
		}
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
		$default_dashboard = self::SUBPAGE_DASHBOARD === ( isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '' )
			? ' data-mycelium-default-dashboard="true"'
			: '';
		echo '<div id="abilities-kl-app"' . $settings_links . $default_dashboard . '>';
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
		echo '<a class="mycelium-shell-brand" href="' . esc_url( self::area_url( 'overview' ) ) . '"><span class="dashicons dashicons-networking" aria-hidden="true"></span>' . esc_html__( 'Mycelium', 'mycelium' ) . '</a>';
		echo '<nav class="mycelium-shell-primary" aria-label="' . esc_attr__( 'Mycelium work areas', 'mycelium' ) . '">';
		foreach ( self::primary_navigation() as $area => $label ) {
			$current = self::current_area() === $area ? ' aria-current="page"' : '';
			echo '<a data-mycelium-area="' . esc_attr( $area ) . '" href="' . esc_url( self::area_url( $area ) ) . '"' . $current . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		echo '<div class="mycelium-shell-utilities">';
		$current = self::current_area() === 'settings' ? ' aria-current="page"' : '';
		echo '<a data-mycelium-area="settings" href="' . esc_url( self::area_url( 'settings' ) ) . '" title="' . esc_attr__( 'Settings', 'mycelium' ) . '" aria-label="' . esc_attr__( 'Settings', 'mycelium' ) . '"' . $current . '><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span></a>';
		echo '<button class="mycelium-shell-chat-status" type="button" disabled aria-label="' . esc_attr__( 'Chat is planned', 'mycelium' ) . '">' . esc_html__( 'Chat planned', 'mycelium' ) . '</button>';
		echo '<button class="mycelium-shell-theme-toggle" type="button" data-mycelium-theme-toggle title="' . esc_attr__( 'Switch appearance', 'mycelium' ) . '" aria-label="' . esc_attr__( 'Switch appearance', 'mycelium' ) . '"><span class="dashicons dashicons-lightbulb" aria-hidden="true"></span></button>';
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
			'overview'   => __( 'Dashboard', 'mycelium' ),
			'knowledge'  => __( 'Knowledge', 'mycelium' ),
			'abilities'  => __( 'Abilities', 'mycelium' ),
		);
		if ( self::adapter_is_available() ) {
			$navigation['connections'] = __( 'AI Connections', 'mycelium' );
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
			case 'connections-activity':
				return add_query_arg( array( 'page' => self::SUBPAGE_ADAPTER, 'tab' => 'bridges', 'connections_view' => 'activity', self::AREA_QUERY => 'connections' ), $base );
			case 'connections-diagnostics':
				return add_query_arg( array( 'page' => self::SUBPAGE_ADAPTER, 'tab' => 'bridges', 'connections_view' => 'diagnostics', self::AREA_QUERY => 'connections' ), $base );
			case 'activity':
				return add_query_arg( array( 'page' => self::SUBPAGE_KNOWLEDGE, self::AREA_QUERY => 'activity' ), $base ) . '#/sessions';
			case 'settings':
				return add_query_arg( array( 'page' => self::SUBPAGE_KNOWLEDGE, self::AREA_QUERY => 'settings' ), $base ) . '#/settings';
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
		if ( self::PAGE_SLUG === $page && in_array( $_GET['abilities_view'] ?? '', array( 'explorer', 'permissions' ), true ) ) {
			return 'abilities';
		}
		if ( self::SUBPAGE_ADAPTER === $page ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection.
			$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : '';
			// The existing adapter's Safety tab is MCP data protection, which is
			// an Abilities concern. Only Connected Bridges maps to Connections;
			// Settings is selected explicitly by its preserved license URL above.
			return 'bridges' === $tab ? 'connections' : 'abilities';
		}

		if ( self::SUBPAGE_KNOWLEDGE === $page ) {
			return 'knowledge';
		}
		if ( in_array( $page, array( self::SUBPAGE_ABILITIES, self::SUBPAGE_PERMISSIONS, self::SUBPAGE_MCP_DATA_PROTECTION ), true ) ) {
			return 'abilities';
		}

		return self::SUBPAGE_DASHBOARD === $page ? 'overview' : 'abilities';
	}

	/**
	 * @return string[] Ordered submenu slugs the shell houses.
	 */
	public static function subpage_slugs(): array {
		return array(
			self::SUBPAGE_DASHBOARD,
			self::SUBPAGE_ABILITIES,
			self::SUBPAGE_PERMISSIONS,
			self::SUBPAGE_MCP_DATA_PROTECTION,
			self::SUBPAGE_KNOWLEDGE,
			self::SUBPAGE_ADAPTER,
		);
	}
}
