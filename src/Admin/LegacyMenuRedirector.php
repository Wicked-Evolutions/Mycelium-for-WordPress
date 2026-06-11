<?php
/**
 * Legacy admin slug redirectors for the cockpit shell (Stage 4, issue #14).
 *
 * The cockpit consolidated the standalone plugins' top-level admin menus into
 * one "Mycelium" menu. Operators migrating from the standalone Abilities for AI
 * plugin have bookmarks / muscle-memory for its top-level slug; this redirector
 * 301s those legacy URLs to the matching cockpit surface so they keep resolving.
 *
 * IA only — slug → slug mapping, no UI. The Abilities MCP Adapter's own slug
 * (`mcp-adapter`) is PRESERVED by the shell (re-parented as a submenu under the
 * same slug), so it needs no redirect; its in-subsystem sub-page redirectors
 * ({@see \WickedEvolutions\McpAdapter\Admin\AbilitySettingsPage},
 * {@see \WickedEvolutions\McpAdapter\Admin\SafetySettingsPage}) are unchanged.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Admin
 */

declare( strict_types=1 );

namespace WickedEvolutions\Mycelium\Admin;

/**
 * 301 redirector from legacy standalone admin slugs to the cockpit.
 */
final class LegacyMenuRedirector {

	/**
	 * Legacy top-level slug → cockpit submenu slug.
	 *
	 * `abilities-for-ai` — the standalone Abilities for AI dashboard top-level
	 * slug; lands on the cockpit Abilities & Permissions surface.
	 */
	private const MAP = array(
		'abilities-for-ai' => CockpitShell::SUBPAGE_ABILITIES,
	);

	/**
	 * Hook the redirect on admin_init (single-site + network).
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'maybe_redirect' ) );
		add_action( 'network_admin_init', array( self::class, 'maybe_redirect' ) );
	}

	/**
	 * 301 the legacy slug to its cockpit destination when requested.
	 *
	 * Read-only check on $_GET['page'] — no nonce required.
	 */
	public static function maybe_redirect(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only URL match.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		if ( '' === $page || ! isset( self::MAP[ $page ] ) ) {
			return;
		}

		$dest = self::MAP[ $page ];
		$base = function_exists( 'is_network_admin' ) && is_network_admin()
			? network_admin_url( 'admin.php' )
			: admin_url( 'admin.php' );

		wp_safe_redirect( add_query_arg( array( 'page' => $dest ), $base ), 301 );
		exit;
	}

	/**
	 * @return array<string,string> The legacy → cockpit slug map (read-only view).
	 */
	public static function map(): array {
		return self::MAP;
	}
}
