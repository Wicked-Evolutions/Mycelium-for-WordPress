<?php
/**
 * Scoped notice isolation for the explicit Mycelium administration surfaces.
 *
 * WordPress renders global notice hooks after `in_admin_header`. On the three
 * Mycelium pages, remove those global callbacks at that seam and render
 * first-party feedback inside the owning page instead. This intentionally does
 * not touch notice hooks on any other admin screen.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Admin
 */

declare( strict_types=1 );

namespace WickedEvolutions\Mycelium\Admin;

use WickedEvolutions\Mycelium\Core\SiblingGuard;

final class NoticeIsolation {

	/** @var array<int,array{message:string,type:string}> First-party request notices. */
	private static array $notices = array();

	/**
	 * The guard booted by the plugin before compatibility constants are loaded.
	 *
	 * Its decision is deliberately not re-evaluated here: a new guard after a
	 * Mycelium compatibility constant exists could report a false sibling.
	 */
	private static ?SiblingGuard $sibling_guard = null;

	/**
	 * Actual plugin-page hook suffixes registered by the cockpit this request.
	 *
	 * @var array<string,array<string,array<string,true>>>
	 */
	private static array $owned_screen_hooks = array();

	/**
	 * Register the last safe point before WordPress renders global notices.
	 */
	public static function register( ?SiblingGuard $sibling_guard = null ): void {
		self::$sibling_guard = $sibling_guard;
		add_action( 'in_admin_header', array( self::class, 'suppress_unrelated_notices' ), PHP_INT_MAX );
	}

	/**
	 * Start recording the actual menu hooks for the current admin context.
	 */
	public static function begin_screen_registration(): void {
		self::$owned_screen_hooks[ self::admin_context() ] = array();
	}

	/**
	 * Record an actual hook suffix returned by WordPress menu registration.
	 *
	 * @param string $page_slug Exact registered plugin page slug.
	 * @param string $hook_name Hook suffix returned by add_menu_page() or add_submenu_page().
	 */
	public static function record_owned_screen( string $page_slug, string $hook_name ): void {
		if ( '' === $page_slug || '' === $hook_name ) {
			return;
		}

		// WP_Screen appends the admin-context suffix to its id; menu hooks do not.
		$context   = self::admin_context();
		$screen_id = $hook_name . ( 'network' === $context ? '-network' : '' );
		self::$owned_screen_hooks[ $context ][ $page_slug ][ $screen_id ] = true;
	}

	/**
	 * Whether the current request is one of the explicitly owned Mycelium pages.
	 *
	 * Both the exact, unslashed page slug and the actual current screen hook must
	 * match a menu registration made by CockpitShell in this admin context.
	 * Query values alone are not an ownership boundary: WordPress resolves plugin
	 * pages by their registered hook suffixes, and other plugins may use similar
	 * slugs.
	 */
	public static function is_owned_screen(): bool {
		if ( ! isset( $_GET['page'] ) || ! is_string( $_GET['page'] ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen identification.
		$page = wp_unslash( $_GET['page'] );
		if ( ! is_string( $page ) || ! isset( self::$owned_screen_hooks[ self::admin_context() ][ $page ] ) ) {
			return false;
		}

		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}

		$screen = get_current_screen();
		if ( ! is_object( $screen ) || ! isset( $screen->id ) || ! is_string( $screen->id ) ) {
			return false;
		}

		return isset( self::$owned_screen_hooks[ self::admin_context() ][ $page ][ $screen->id ] );
	}

	/**
	 * Remove global, third-party notice callbacks only when this request belongs
	 * to the cockpit. Called from `in_admin_header`, before WordPress invokes
	 * all_admin_notices and the context-specific notice hook.
	 */
	public static function suppress_unrelated_notices(): void {
		if ( ! self::is_owned_screen() ) {
			return;
		}

		remove_all_actions( 'all_admin_notices' );

		if ( is_network_admin() ) {
			remove_all_actions( 'network_admin_notices' );
			return;
		}

		if ( function_exists( 'is_user_admin' ) && is_user_admin() ) {
			remove_all_actions( 'user_admin_notices' );
			return;
		}

		remove_all_actions( 'admin_notices' );
	}

	/**
	 * Queue an escaped, first-party notice for this request's controlled region.
	 *
	 * @param string $message Plain-text feedback.
	 * @param string $type    WordPress notice type: error, warning, success, or info.
	 */
	public static function add_notice( string $message, string $type = 'info' ): void {
		$allowed_types = array( 'error', 'warning', 'success', 'info' );
		self::$notices[] = array(
			'message' => substr( $message, 0, 2000 ),
			'type'    => in_array( $type, $allowed_types, true ) ? $type : 'info',
		);
	}

	/**
	 * Render first-party feedback in the page-owned accessible notice region.
	 *
	 * The callback supports existing WordPress settings feedback (notably the
	 * MCP adapter license result) without restoring global notice output.
	 *
	 * @param callable|null $render_existing_feedback Existing owned renderer.
	 */
	public static function render_owned_notice_region( ?callable $render_existing_feedback = null ): void {
		ob_start();
		if ( null !== $render_existing_feedback ) {
			$render_existing_feedback();
		}
		$existing_feedback = (string) ob_get_clean();

		$notices = self::$notices;
		self::$notices = array();

		$row_alert = get_option( 'abilities_oauth_row_alert', '' );
		if ( is_string( $row_alert ) && '' !== $row_alert ) {
			$notices[] = array(
				'message' => sprintf( __( 'OAuth table row count alert: %s', 'mycelium' ), substr( $row_alert, 0, 2000 ) ),
				'type'    => 'warning',
			);
		}

		if ( null !== self::$sibling_guard ) {
			$sibling_notice = self::$sibling_guard->notice_text();
			if ( null !== $sibling_notice ) {
				$notices[] = array(
					'message' => $sibling_notice,
					'type'    => 'warning',
				);
			}
		}

		if ( array() === $notices && '' === $existing_feedback ) {
			return;
		}

		echo '<div class="mycelium-admin-notices" role="status" aria-live="polite" aria-label="'
			. esc_html__( 'Mycelium notices', 'mycelium' ) . '">';
		foreach ( $notices as $notice ) {
			echo '<div class="notice notice-' . esc_html( $notice['type'] ) . ' inline"><p>'
				. esc_html( $notice['message'] ) . '</p></div>';
		}
		echo self::inline_existing_feedback( $existing_feedback );
		echo '</div>';
	}

	/**
	 * Mark trusted WordPress settings feedback as inline so wp-admin/common.js
	 * keeps it inside the owned region after the page has rendered.
	 */
	private static function inline_existing_feedback( string $existing_feedback ): string {
		if ( '' === $existing_feedback || ! class_exists( '\\WP_HTML_Tag_Processor' ) ) {
			return $existing_feedback;
		}

		$processor = new \WP_HTML_Tag_Processor( $existing_feedback );
		while ( $processor->next_tag( array( 'class_name' => 'notice' ) ) ) {
			$processor->add_class( 'inline' );
		}

		return $processor->get_updated_html();
	}

	/**
	 * @return string `site` or `network`, matching the menu registration context.
	 */
	private static function admin_context(): string {
		return is_network_admin() ? 'network' : 'site';
	}
}
