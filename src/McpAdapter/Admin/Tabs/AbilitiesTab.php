<?php
/**
 * Abilities tab — migrated from AbilitySettingsPage.
 *
 * Preserves every setting and action from the legacy
 * options-general.php?page=mcp-adapter-abilities page:
 *
 *   - Per-ability enable/disable checkbox grouped by permission level
 *     (read / write / delete), saved through PermissionManager.
 *   - License sub-tab: activate / deactivate / remove via the
 *     Abilities_MCP_Adapter_License_Manager.
 *
 * Sub-tabs are rendered as a second-level <h2 class="nav-tab-wrapper"> bar
 * inside the consolidated page, so the Settings → Abilities MCP Adapter →
 * Abilities tab still lets the operator switch between "Abilities" and
 * "License" without leaving the new menu entry.
 *
 * ── DECLARED DIVERGENCE FROM THE ALPHA (issue #13 F1) ────────────────────────
 * This is the ONE adapter-subsystem file that is intentionally NOT byte-identical
 * to abilities-mcp-adapter/src/Admin/Tabs/AbilitiesTab.php. The alpha loaded
 * \Abilities_MCP_Adapter_License_Manager unconditionally; Mycelium defers the
 * license seam (ledger Slot 3) and defines that class NOWHERE, so the four alpha
 * references to it (the two handle_license_actions() activate/deactivate branches
 * and the two render_license_subtab() status/PRODUCT_ID reads) are a latent fatal
 * reachable via Settings → adapter → Abilities → License sub-tab. The disposition
 * (issue #13: "guard, don't restore") wraps each reference in class_exists() and,
 * when the class is absent, renders a deferred-license notice instead of fataling.
 * The license wiring arrives at release per Slot 3; until then the License sub-tab
 * is informational. Every other moved adapter file stays byte-identical.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Admin\Tabs;

use WickedEvolutions\McpAdapter\Admin\AdapterAdminPage;
use WickedEvolutions\McpAdapter\Admin\PermissionManager;
use WickedEvolutions\Mycelium\Admin\AbilityExplorer;

/**
 * Abilities tab renderer + form handlers.
 */
final class AbilitiesTab {

	/** Sub-tab ids inside the Abilities tab. */
	public const SUBTAB_ABILITIES = 'abilities';
	public const SUBTAB_LICENSE   = 'license';
	/** Explicit, filtered-safe MCP execution-policy editor. */
	public const SUBTAB_MCP_ACCESS = 'mcp-access';
	public const ACCESS_NONCE_ACTION = 'mcp_adapter_patch_access';
	public const ACCESS_NONCE_FIELD  = 'mcp_adapter_access_nonce';
	public const ACCESS_CHANGES_FIELD = 'mcp_adapter_access_changes';
	/** Browser-generated token binding a successful PRG acknowledgement to one draft. */
	public const ACCESS_TRANSACTION_FIELD = 'mcp_adapter_access_transaction';

	/** Nonce action for the per-ability save form. */
	public const NONCE_ACTION = 'mcp_adapter_save_abilities';

	/** Nonce action for license activate/deactivate. */
	public const LICENSE_NONCE_ACTION = 'mcp_adapter_license_nonce';

	/**
	 * Fully-qualified license-manager class name (deferred — ledger Slot 3).
	 *
	 * The class is defined nowhere in Mycelium today; the license seam wires in
	 * at release. Every license action/render path guards on this with
	 * {@see self::license_manager_available()} so the deferred state degrades to
	 * a notice instead of a fatal (issue #13 F1).
	 */
	private const LICENSE_MANAGER_CLASS = '\\Abilities_MCP_Adapter_License_Manager';

	/**
	 * Whether the deferred license-manager class is present on this host.
	 *
	 * @return bool True once the license seam is wired (release); false today.
	 */
	private static function license_manager_available(): bool {
		return class_exists( self::LICENSE_MANAGER_CLASS );
	}

	/**
	 * Handle the per-ability save form submission.
	 *
	 * Mirrors AbilitySettingsPage::handle_save() exactly so existing operator
	 * muscle memory (and the saved option payload) is preserved.
	 */
	public static function handle_save_abilities(): void {
		if ( ! isset( $_POST['mcp_adapter_abilities_nonce'] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mcp_adapter_abilities_nonce'] ) ), self::NONCE_ACTION ) ) {
			wp_die( esc_html__( 'Security check failed.', 'mcp-adapter' ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage ability settings.', 'mcp-adapter' ) );
		}

		$enabled_abilities = isset( $_POST['mcp_abilities_enabled'] ) && is_array( $_POST['mcp_abilities_enabled'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['mcp_abilities_enabled'] ) )
			: array();

		$abilities = wp_get_abilities();
		$settings  = array();

		foreach ( $abilities as $ability ) {
			if ( ! self::is_mcp_exposed( $ability ) ) {
				continue;
			}
			$name              = $ability->get_name();
			$settings[ $name ] = array(
				'enabled' => in_array( $name, $enabled_abilities, true ),
			);
		}

		$saved = PermissionManager::save_settings( $settings );

		wp_safe_redirect(
			AdapterAdminPage::tab_url( AdapterAdminPage::TAB_ABILITIES, array(
				'subtab'    => self::SUBTAB_ABILITIES,
				( $saved ? 'updated' : 'save_error' ) => '1',
			) )
		);
		exit;
	}

	/**
	 * Apply only the named MCP execution-policy changes. This intentionally
	 * differs from handle_save_abilities(): legacy whole-catalog POSTs retain
	 * their omission-means-blocked compatibility contract.
	 */
	public static function handle_patch_access(): void {
		$valid_nonce = isset( $_POST[ self::ACCESS_NONCE_FIELD ] )
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST[ self::ACCESS_NONCE_FIELD ] ) ), self::ACCESS_NONCE_ACTION );
		$can_edit = ! is_network_admin() && current_user_can( 'manage_options' );
		$raw = isset( $_POST[ self::ACCESS_CHANGES_FIELD ] ) ? wp_unslash( (string) $_POST[ self::ACCESS_CHANGES_FIELD ] ) : '';
		$transaction = isset( $_POST[ self::ACCESS_TRANSACTION_FIELD ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::ACCESS_TRANSACTION_FIELD ] ) ) : '';
		$result = self::patch_access( $raw, $valid_nonce, $can_edit );
		$args = array(
			'subtab' => self::SUBTAB_MCP_ACCESS,
			'mcp_access_result' => $result,
		);
		if ( 'saved' === $result && self::valid_access_transaction( $transaction ) ) {
			$ack = self::normalized_access_changes( $raw );
			if ( null !== $ack ) {
				$encoded = base64_encode( wp_json_encode( array( 'transaction' => $transaction, 'changes' => $ack ) ) );
				$args['mcp_access_ack'] = rawurlencode( $encoded );
				$args['mcp_access_ack_nonce'] = wp_create_nonce( 'mcp_adapter_access_ack_' . hash( 'sha256', $encoded ) );
			}
		}
		wp_safe_redirect( AdapterAdminPage::tab_url( AdapterAdminPage::TAB_ABILITIES, $args ) );
		exit;
	}

	/** @return string A whitelisted, operator-safe PRG result code. */
	public static function patch_access( string $raw, bool $valid_nonce, bool $can_edit ): string {
		if ( ! $valid_nonce ) {
			return 'invalid_nonce';
		}
		if ( ! $can_edit ) {
			return 'forbidden';
		}
		$changes = self::normalized_access_changes( $raw );
		if ( null === $changes || empty( $changes ) ) {
			return 'invalid_payload';
		}
		$catalog = array_flip( self::catalog_names() );
		foreach ( $changes as $name => $state ) {
			if ( ! isset( $catalog[ $name ] ) ) {
				return 'invalid_payload';
			}
		}
		$enabled_changes = array(); foreach ( $changes as $name => $state ) { $enabled_changes[ $name ] = 'allowed' === $state; }
		if ( ! PermissionManager::patch_enabled( $enabled_changes ) ) {
			return 'save_failed';
		}
		// A verified manager write rereads the complete option. Check only the
		// requested entries so unrelated concurrent settings remain preserved.
		foreach ( $enabled_changes as $name => $enabled ) {
			if ( PermissionManager::is_enabled( $name ) !== $enabled ) {
				return 'readback_failed';
			}
		}
		return 'saved';
	}

	/** @return array<string,string>|null Canonical, server-verifiable submitted snapshot. */
	private static function normalized_access_changes( string $raw ): ?array {
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) { return null; }
		$out = array();
		foreach ( $decoded as $name => $state ) {
			if ( ! is_string( $name ) || '' === $name || ! is_string( $state ) || ! in_array( $state, array( 'allowed', 'blocked' ), true ) ) { return null; }
			$out[ $name ] = $state;
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	/** A receipt is only meaningful for the opaque, client-created draft token. */
	private static function valid_access_transaction( string $transaction ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/', $transaction );
	}

	/**
	 * Handle license activate / deactivate / remove submissions.
	 *
	 * Behaviour identical to AbilitySettingsPage::handle_license_actions().
	 */
	public static function handle_license_actions(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Deferred license seam (Slot 3): the manager class is absent today, so a
		// stale activate/deactivate POST has nothing to act on — no-op cleanly
		// instead of fataling on the unguarded static call below (issue #13 F1).
		if ( ! self::license_manager_available() ) {
			return;
		}

		if ( isset( $_POST['mcp_adapter_license_activate'] ) ) {
			check_admin_referer( self::LICENSE_NONCE_ACTION );
			$key    = sanitize_text_field( wp_unslash( $_POST['mcp_adapter_license_key'] ?? '' ) );
			$result = \Abilities_MCP_Adapter_License_Manager::activate( $key );

			if ( is_wp_error( $result ) ) {
				add_settings_error( 'mcp_adapter_license', 'activation_failed', $result->get_error_message(), 'error' );
			} else {
				add_settings_error( 'mcp_adapter_license', 'activated', __( 'License activated successfully.', 'abilities-mcp-adapter' ), 'success' );
			}
			set_transient( 'settings_errors', get_settings_errors(), 30 );
			wp_safe_redirect(
				AdapterAdminPage::tab_url( AdapterAdminPage::TAB_ABILITIES, array(
					'subtab'           => self::SUBTAB_LICENSE,
					'settings-updated' => 'true',
				) )
			);
			exit;
		}

		if ( isset( $_POST['mcp_adapter_license_deactivate'] ) ) {
			check_admin_referer( self::LICENSE_NONCE_ACTION );
			\Abilities_MCP_Adapter_License_Manager::deactivate();
			add_settings_error( 'mcp_adapter_license', 'deactivated', __( 'License deactivated.', 'abilities-mcp-adapter' ), 'info' );
			set_transient( 'settings_errors', get_settings_errors(), 30 );
			wp_safe_redirect(
				AdapterAdminPage::tab_url( AdapterAdminPage::TAB_ABILITIES, array(
					'subtab'           => self::SUBTAB_LICENSE,
					'settings-updated' => 'true',
				) )
			);
			exit;
		}
	}

	/**
	 * Render the Abilities tab body.
	 */
	public static function render(): void {
		$active_subtab = self::active_subtab();
		if ( self::SUBTAB_LICENSE === $active_subtab ) {
			self::render_license_subtab();
		} elseif ( self::SUBTAB_MCP_ACCESS === $active_subtab ) {
			self::render_mcp_access();
		} else {
			// Retained legacy URL/form: omissions intentionally remain blocked.
			self::render_abilities_subtab();
		}
	}

	/**
	 * Resolve the active sub-tab from $_GET.
	 */
	public static function active_subtab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only sub-tab switch.
		$requested = isset( $_GET['subtab'] ) ? sanitize_key( wp_unslash( (string) $_GET['subtab'] ) ) : self::SUBTAB_MCP_ACCESS;
		// Old shared links used subtab=abilities. Keep their POST handler and
		// omission semantics, but project every GET onto the current safe editor.
		if ( self::SUBTAB_LICENSE === $requested ) { return self::SUBTAB_LICENSE; }
		return self::SUBTAB_MCP_ACCESS;
	}

	/** Render the single shared registry catalog as MCP execution policy. */
	private static function render_mcp_access(): void {
		$editable = ! is_network_admin() && current_user_can( 'manage_options' );
		$catalog = self::filtered_catalog();
		$result = isset( $_GET['mcp_access_result'] ) ? sanitize_key( wp_unslash( (string) $_GET['mcp_access_result'] ) ) : '';
		echo '<header class="wp-mcp-adapter-page-heading"><h1>' . esc_html__( 'MCP access', 'mcp-adapter' ) . '</h1><p>' . esc_html__( 'Allowed and Blocked describe the MCP execution policy. They do not hide registered abilities from discovery, and WordPress capabilities, site policy, approvals, and OAuth or agent scope can still deny execution.', 'mcp-adapter' ) . '</p></header>';
		if ( 'saved' === $result ) { echo '<div class="notice notice-success inline"><p>' . esc_html__( 'MCP access changes were saved and read back.', 'mcp-adapter' ) . '</p></div>'; }
		if ( isset( $_GET['save_error'] ) && '1' === $_GET['save_error'] ) { echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Ability settings could not be saved. The previous settings remain active.', 'mcp-adapter' ) . '</p></div>'; }
		if ( in_array( $result, array( 'invalid_nonce', 'forbidden', 'invalid_payload', 'save_failed', 'readback_failed' ), true ) ) { echo '<div class="notice notice-error inline"><p>' . esc_html__( 'MCP access changes were not confirmed.', 'mcp-adapter' ) . '</p></div>'; }
		if ( ! $editable ) { echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'MCP access is a site setting. It is read-only in Network Admin; switch to the site dashboard with manage_options to change it.', 'mcp-adapter' ) . '</p></div>'; }
		self::render_filters();
		$ack = self::verified_access_acknowledgement();
		echo '<form method="post" action="" class="wp-mcp-access-catalog" data-mcp-access-form data-mcp-access-scope="' . esc_attr( self::draft_scope() ) . '"' . ( $editable ? '' : ' data-mcp-access-readonly="true"' ) . ( null !== $ack ? ' data-mcp-access-ack="' . esc_attr( wp_json_encode( $ack ) ) . '"' : '' ) . '>';
		wp_nonce_field( self::ACCESS_NONCE_ACTION, self::ACCESS_NONCE_FIELD );
		echo '<input type="hidden" name="' . esc_attr( self::ACCESS_CHANGES_FIELD ) . '" value="">';
		echo '<input type="hidden" name="' . esc_attr( self::ACCESS_TRANSACTION_FIELD ) . '" value="">';
		echo '<p class="wp-mcp-adapter-hint">' . esc_html( sprintf( __( 'Page %1$d of %2$d (%3$d abilities)', 'mcp-adapter' ), $catalog['page'], $catalog['pages'], $catalog['total'] ) ) . '</p>';
		echo '<div class="wp-mcp-access-selection" data-mcp-access-selection hidden><strong data-mcp-access-selection-count>0 selected</strong><button type="button" class="button button-secondary" data-mcp-access-bulk="allowed">' . esc_html__( 'Allow MCP', 'mcp-adapter' ) . '</button><button type="button" class="button button-secondary" data-mcp-access-bulk="blocked">' . esc_html__( 'Block MCP', 'mcp-adapter' ) . '</button><button type="button" class="button-link" data-mcp-access-clear-selection>' . esc_html__( 'Clear selection', 'mcp-adapter' ) . '</button></div>';
		echo '<table class="widefat striped wp-mcp-adapter-table wp-mcp-access-table"><thead><tr><th class="wp-mcp-adapter-col-narrow"><label class="screen-reader-text" for="mcp-access-select-page">' . esc_html__( 'Select abilities on this page', 'mcp-adapter' ) . '</label><input id="mcp-access-select-page" type="checkbox" data-mcp-access-select-page' . ( $editable ? '' : ' disabled' ) . '></th><th>' . esc_html__( 'Ability', 'mcp-adapter' ) . '</th><th>' . esc_html__( 'Operation', 'mcp-adapter' ) . '</th><th>' . esc_html__( 'Site policy', 'mcp-adapter' ) . '</th><th>' . esc_html__( 'MCP access', 'mcp-adapter' ) . '</th></tr></thead><tbody>';
		foreach ( $catalog['items'] as $ability ) {
			$name = $ability['name']; $enabled = PermissionManager::is_enabled( $name );
			$control_label = sprintf( __( 'MCP access for %s', 'mcp-adapter' ), $ability['label'] );
			$operation = '' !== (string) $ability['operation'] ? ucfirst( (string) $ability['operation'] ) : __( 'Unclassified', 'mcp-adapter' );
			echo '<tr><td><input type="checkbox" data-mcp-access-select="' . esc_attr( $name ) . '" aria-label="' . esc_attr( sprintf( __( 'Select %s', 'mcp-adapter' ), $ability['label'] ) ) . '"' . ( $editable ? '' : ' disabled' ) . '></td><td><strong>' . esc_html( $ability['label'] ) . '</strong><br><code>' . esc_html( $name ) . '</code><details><summary>' . esc_html__( 'Inspect description and schemas', 'mcp-adapter' ) . '</summary><p>' . esc_html( $ability['description'] ) . '</p><p><strong>' . esc_html__( 'Input schema', 'mcp-adapter' ) . '</strong></p><pre>' . esc_html( wp_json_encode( $ability['input_schema'], JSON_PRETTY_PRINT ) ) . '</pre><p><strong>' . esc_html__( 'Output schema', 'mcp-adapter' ) . '</strong></p><pre>' . esc_html( wp_json_encode( $ability['output_schema'], JSON_PRETTY_PRINT ) ) . '</pre></details></td><td><span class="wp-mcp-adapter-badge">' . esc_html( $operation ) . '</span></td><td><span class="wp-mcp-adapter-hint">' . esc_html( $ability['managed'] ? __( 'Managed separately', 'mcp-adapter' ) : __( 'No Mycelium policy', 'mcp-adapter' ) ) . '</span></td><td><label class="screen-reader-text">' . esc_html( $control_label ) . '</label><select aria-label="' . esc_attr( $control_label ) . '" data-mcp-access-ability="' . esc_attr( $name ) . '" data-mcp-access-before="' . ( $enabled ? 'allowed' : 'blocked' ) . '"' . ( $editable ? '' : ' disabled' ) . '><option value="allowed"' . ( $enabled ? ' selected' : '' ) . '>' . esc_html__( 'Allowed', 'mcp-adapter' ) . '</option><option value="blocked"' . ( $enabled ? '' : ' selected' ) . '>' . esc_html__( 'Blocked', 'mcp-adapter' ) . '</option></select></td></tr>';
		}
		echo '</tbody></table>';
		self::render_pagination( $catalog );
		echo '<p class="wp-mcp-access-actions"><button type="button" class="button button-primary" data-mcp-access-review disabled>' . esc_html__( 'Review changes', 'mcp-adapter' ) . '</button> <span data-mcp-access-feedback role="status" aria-live="polite"></span></p><dialog class="wp-mcp-access-review" data-mcp-access-dialog><h2>' . esc_html__( 'Review MCP access changes', 'mcp-adapter' ) . '</h2><div data-mcp-access-review-list></div><p><button type="button" class="button" data-mcp-access-cancel>' . esc_html__( 'Cancel', 'mcp-adapter' ) . '</button> <button type="button" class="button button-link-delete" data-mcp-access-discard>' . esc_html__( 'Discard edits', 'mcp-adapter' ) . '</button> <button type="submit" class="button button-primary" data-mcp-access-save>' . esc_html__( 'Save changes', 'mcp-adapter' ) . '</button></p></dialog></form>';
	}

	/** @return array{transaction:string,changes:array<string,string>}|null Only a nonce-backed receipt may clear its matching draft. */
	private static function verified_access_acknowledgement(): ?array {
		if ( ! isset( $_GET['mcp_access_ack'], $_GET['mcp_access_ack_nonce'] ) ) { return null; }
		$encoded = rawurldecode( wp_unslash( (string) $_GET['mcp_access_ack'] ) );
		$nonce = sanitize_text_field( wp_unslash( (string) $_GET['mcp_access_ack_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'mcp_adapter_access_ack_' . hash( 'sha256', $encoded ) ) ) { return null; }
		$decoded = base64_decode( $encoded, true );
		if ( false === $decoded ) { return null; }
		$receipt = json_decode( $decoded, true );
		if ( ! is_array( $receipt ) || ! isset( $receipt['transaction'], $receipt['changes'] ) || ! is_string( $receipt['transaction'] ) || ! is_array( $receipt['changes'] ) || ! self::valid_access_transaction( $receipt['transaction'] ) ) { return null; }
		$changes = self::normalized_access_changes( wp_json_encode( $receipt['changes'] ) );
		return null === $changes ? null : array( 'transaction' => $receipt['transaction'], 'changes' => $changes );
	}

	/** @return array<int,array<string,mixed>> */
	private static function catalog(): array {
		if ( function_exists( 'mycelium_module_registry' ) && function_exists( 'mycelium_permission_store' ) ) {
			return AbilityExplorer::from_runtime()->catalog();
		}
		$out = array(); foreach ( function_exists( 'wp_get_abilities' ) ? wp_get_abilities() : array() as $name => $ability ) { $out[] = array( 'name' => $ability->get_name(), 'label' => $ability->get_name(), 'description' => $ability->get_description(), 'category' => $ability->get_category(), 'module' => '', 'operation' => '', 'managed' => false, 'input_schema' => array(), 'output_schema' => null ); } return $out;
	}

	/** @return array{items:array<int,array<string,mixed>>,total:int,page:int,pages:int} */
	private static function filtered_catalog(): array {
		$query = isset( $_GET['ability_query'] ) ? strtolower( trim( wp_unslash( (string) $_GET['ability_query'] ) ) ) : '';
		$module = isset( $_GET['ability_module'] ) ? sanitize_key( wp_unslash( (string) $_GET['ability_module'] ) ) : '';
		$operation = isset( $_GET['ability_operation'] ) ? sanitize_key( wp_unslash( (string) $_GET['ability_operation'] ) ) : '';
		$items = array_values( array_filter( self::catalog(), static function ( array $item ) use ( $query, $module, $operation ): bool {
			$haystack = strtolower( (string) $item['name'] . ' ' . (string) $item['label'] . ' ' . (string) $item['description'] );
			return ( '' === $query || false !== strpos( $haystack, $query ) ) && ( '' === $module || $module === sanitize_key( (string) ( $item['module'] ?: $item['category'] ) ) ) && ( '' === $operation || $operation === (string) $item['operation'] );
		} ) );
		$page = max( 1, isset( $_GET['ability_page'] ) ? (int) $_GET['ability_page'] : 1 ); $pages = max( 1, (int) ceil( count( $items ) / 20 ) ); $page = min( $page, $pages );
		return array( 'items' => array_slice( $items, ( $page - 1 ) * 20, 20 ), 'total' => count( $items ), 'page' => $page, 'pages' => $pages );
	}

	private static function render_filters(): void {
		$query = isset( $_GET['ability_query'] ) ? wp_unslash( (string) $_GET['ability_query'] ) : ''; $module = isset( $_GET['ability_module'] ) ? sanitize_key( wp_unslash( (string) $_GET['ability_module'] ) ) : ''; $operation = isset( $_GET['ability_operation'] ) ? sanitize_key( wp_unslash( (string) $_GET['ability_operation'] ) ) : '';
		$options = array(); foreach ( self::catalog() as $item ) { $key = sanitize_key( (string) ( $item['module'] ?: $item['category'] ) ); if ( '' !== $key ) { $options[ $key ] = (string) ( $item['module'] ?: $item['category'] ); } }
		echo '<form method="get" class="mycelium-ability-filters"><input type="hidden" name="page" value="mcp-adapter"><input type="hidden" name="tab" value="abilities"><input type="hidden" name="subtab" value="mcp-access"><label>' . esc_html__( 'Search', 'mcp-adapter' ) . ' <input type="search" name="ability_query" value="' . esc_attr( $query ) . '"></label><label>' . esc_html__( 'Module or category', 'mcp-adapter' ) . ' <select name="ability_module"><option value="">' . esc_html__( 'All', 'mcp-adapter' ) . '</option>';
		foreach ( $options as $key => $label ) { echo '<option value="' . esc_attr( $key ) . '"' . ( $module === $key ? ' selected' : '' ) . '>' . esc_html( $label ) . '</option>'; }
		echo '</select></label><label>' . esc_html__( 'Operation', 'mcp-adapter' ) . ' <select name="ability_operation"><option value="">' . esc_html__( 'All', 'mcp-adapter' ) . '</option>'; foreach ( array( 'read', 'write', 'delete' ) as $value ) { echo '<option value="' . esc_attr( $value ) . '"' . ( $operation === $value ? ' selected' : '' ) . '>' . esc_html( ucfirst( $value ) ) . '</option>'; } echo '</select></label> <button class="button" type="submit">' . esc_html__( 'Filter', 'mcp-adapter' ) . '</button></form>';
	}

	private static function render_pagination( array $catalog ): void {
		if ( $catalog['pages'] < 2 ) { return; }
		$base = array( 'page' => 'mcp-adapter', 'tab' => 'abilities', 'subtab' => 'mcp-access', 'ability_query' => isset( $_GET['ability_query'] ) ? wp_unslash( (string) $_GET['ability_query'] ) : '', 'ability_module' => isset( $_GET['ability_module'] ) ? sanitize_key( wp_unslash( (string) $_GET['ability_module'] ) ) : '', 'ability_operation' => isset( $_GET['ability_operation'] ) ? sanitize_key( wp_unslash( (string) $_GET['ability_operation'] ) ) : '' );
		echo '<p class="mycelium-ability-pagination">'; if ( $catalog['page'] > 1 ) { echo '<a href="' . esc_url( AdapterAdminPage::page_url( array_merge( $base, array( 'ability_page' => $catalog['page'] - 1 ) ) ) ) . '">' . esc_html__( 'Previous', 'mcp-adapter' ) . '</a> '; } if ( $catalog['page'] < $catalog['pages'] ) { echo '<a href="' . esc_url( AdapterAdminPage::page_url( array_merge( $base, array( 'ability_page' => $catalog['page'] + 1 ) ) ) ) . '">' . esc_html__( 'Next', 'mcp-adapter' ) . '</a>'; } echo '</p>';
	}
	/** @return string[] */
	private static function catalog_names(): array { return array_column( self::catalog(), 'name' ); }
	private static function draft_scope(): string {
		$context = is_network_admin() ? 'network-readonly' : 'site-' . (string) get_current_blog_id();
		return hash( 'sha256', (string) ( function_exists( 'home_url' ) ? home_url( '/' ) : '' ) . '|' . $context . '|' . (string) get_current_user_id() );
	}

	/**
	 * Render the per-ability checkbox grid.
	 */
	private static function render_abilities_subtab(): void {
		$abilities = wp_get_abilities();
		$grouped   = self::group_abilities_by_permission( $abilities );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Flash flag from PRG redirect.
		if ( isset( $_GET['updated'] ) && '1' === $_GET['updated'] ) :
			?>
			<div class="notice notice-success is-dismissible">
				<p><?php esc_html_e( 'Ability settings saved.', 'mcp-adapter' ); ?></p>
			</div>
			<?php
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Flash flag from PRG redirect.
		elseif ( isset( $_GET['save_error'] ) && '1' === $_GET['save_error'] ) :
			?>
			<div class="notice notice-error">
				<p><?php esc_html_e( 'Ability settings could not be saved. The previous settings remain active.', 'mcp-adapter' ); ?></p>
			</div>
			<?php
		endif;
		?>

		<p><?php esc_html_e( 'Control which abilities are exposed via the MCP protocol. Disabled abilities remain visible to AI clients but return a structured permission error when called.', 'mcp-adapter' ); ?></p>

		<form method="post" action="">
			<?php wp_nonce_field( self::NONCE_ACTION, 'mcp_adapter_abilities_nonce' ); ?>

			<?php foreach ( $grouped as $permission => $group_abilities ) : ?>
				<h2>
					<?php
					switch ( $permission ) {
						case PermissionManager::PERMISSION_READ:
							esc_html_e( 'Read Abilities', 'mcp-adapter' );
							break;
						case PermissionManager::PERMISSION_WRITE:
							esc_html_e( 'Write Abilities', 'mcp-adapter' );
							break;
						case PermissionManager::PERMISSION_DELETE:
							esc_html_e( 'Delete Abilities', 'mcp-adapter' );
							break;
					}
					?>
				</h2>
				<table class="widefat striped wp-mcp-adapter-table">
					<thead>
						<tr>
							<th class="wp-mcp-adapter-col-narrow"><?php esc_html_e( 'Enabled', 'mcp-adapter' ); ?></th>
							<th><?php esc_html_e( 'Ability', 'mcp-adapter' ); ?></th>
							<th><?php esc_html_e( 'Description', 'mcp-adapter' ); ?></th>
							<th><?php esc_html_e( 'Category', 'mcp-adapter' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $group_abilities as $ability ) : ?>
							<tr>
								<td>
									<input
										type="checkbox"
										name="mcp_abilities_enabled[]"
										value="<?php echo esc_attr( $ability->get_name() ); ?>"
										<?php checked( PermissionManager::is_enabled( $ability->get_name() ) ); ?>
									/>
								</td>
								<td><code><?php echo esc_html( $ability->get_name() ); ?></code></td>
								<td><?php echo esc_html( $ability->get_description() ); ?></td>
								<td><?php echo esc_html( $ability->get_category() ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endforeach; ?>

			<?php submit_button( __( 'Save Ability Settings', 'mcp-adapter' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Render the license sub-tab.
	 */
	private static function render_license_subtab(): void {
		echo '<h1>' . esc_html__( 'License', 'mcp-adapter' ) . '</h1>';
		// Deferred license seam (Slot 3): when the manager class is absent, render
		// an informational notice instead of the status card. The card reads
		// ::get_status() + ::PRODUCT_ID, both fatal without the class (issue #13 F1).
		if ( ! self::license_manager_available() ) {
			self::render_license_deferred_notice();
			return;
		}

		$status    = \Abilities_MCP_Adapter_License_Manager::get_status();
		$is_active = ! empty( $status['activated'] );
		$has_key   = ! empty( $status['key'] );

		?>
		<div class="wp-mcp-adapter-card wp-mcp-adapter-card--narrow">
			<h3 class="wp-mcp-adapter-card-title"><?php esc_html_e( 'Abilities MCP Adapter', 'mcp-adapter' ); ?></h3>

			<?php if ( $is_active ) : ?>
				<div class="wp-mcp-adapter-status">
					<span class="wp-mcp-adapter-status-dot wp-mcp-adapter-status-dot--ok"></span>
					<strong class="wp-mcp-adapter-status-label--ok"><?php esc_html_e( 'Active', 'abilities-mcp-adapter' ); ?></strong>
				</div>
				<form method="post">
					<?php wp_nonce_field( self::LICENSE_NONCE_ACTION ); ?>
					<div class="wp-mcp-adapter-inline-row">
						<input type="text" class="wp-mcp-adapter-input-grow" value="<?php echo esc_attr( $status['key'] ); ?>" disabled />
						<button type="submit" name="mcp_adapter_license_deactivate" class="button"><?php esc_html_e( 'Deactivate', 'abilities-mcp-adapter' ); ?></button>
					</div>
				</form>
				<p class="wp-mcp-adapter-hint">
					<span><?php
					echo esc_html(
						sprintf(
							/* translators: %s: product id */
							__( 'Product ID: %s', 'abilities-mcp-adapter' ),
							\Abilities_MCP_Adapter_License_Manager::PRODUCT_ID
						)
					);
					?></span>
					<?php if ( ! empty( $status['last_valid'] ) ) : ?>
						<span class="wp-mcp-adapter-hint-sep"><?php
						echo esc_html(
							sprintf(
								/* translators: %s: timestamp */
								__( 'Last validated: %s UTC', 'abilities-mcp-adapter' ),
								$status['last_valid']
							)
						);
						?></span>
					<?php endif; ?>
				</p>

			<?php elseif ( $has_key ) : ?>
				<div class="wp-mcp-adapter-status">
					<span class="wp-mcp-adapter-status-dot wp-mcp-adapter-status-dot--err"></span>
					<strong class="wp-mcp-adapter-status-label--err"><?php esc_html_e( 'Inactive', 'abilities-mcp-adapter' ); ?></strong>
				</div>
				<form method="post">
					<?php wp_nonce_field( self::LICENSE_NONCE_ACTION ); ?>
					<div class="wp-mcp-adapter-inline-row">
						<input type="text" class="wp-mcp-adapter-input-grow" value="<?php echo esc_attr( $status['key'] ); ?>" disabled />
						<button type="submit" name="mcp_adapter_license_deactivate" class="button"><?php esc_html_e( 'Remove', 'abilities-mcp-adapter' ); ?></button>
					</div>
				</form>
				<p class="wp-mcp-adapter-hint">
					<?php esc_html_e( 'License key stored but not active. Re-enter to activate.', 'abilities-mcp-adapter' ); ?>
				</p>

			<?php else : ?>
				<div class="wp-mcp-adapter-status">
					<span class="wp-mcp-adapter-status-dot wp-mcp-adapter-status-dot--warn"></span>
					<strong class="wp-mcp-adapter-status-label--warn"><?php esc_html_e( 'No License', 'abilities-mcp-adapter' ); ?></strong>
				</div>
				<form method="post">
					<?php wp_nonce_field( self::LICENSE_NONCE_ACTION ); ?>
					<div class="wp-mcp-adapter-inline-row">
						<input type="text" class="wp-mcp-adapter-input-grow" name="mcp_adapter_license_key" placeholder="<?php esc_attr_e( 'Enter your license key…', 'abilities-mcp-adapter' ); ?>" />
						<button type="submit" name="mcp_adapter_license_activate" class="button button-primary"><?php esc_html_e( 'Activate', 'abilities-mcp-adapter' ); ?></button>
					</div>
				</form>
				<p class="wp-mcp-adapter-hint">
					<?php esc_html_e( 'A license key is required for automatic updates.', 'abilities-mcp-adapter' ); ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the deferred-license notice (issue #13 F1).
	 *
	 * Shown in the License sub-tab while the license seam is deferred (Slot 3)
	 * and {@see self::LICENSE_MANAGER_CLASS} is undefined. Informational only —
	 * no form, nothing to submit.
	 */
	private static function render_license_deferred_notice(): void {
		?>
		<div class="wp-mcp-adapter-card wp-mcp-adapter-card--narrow">
			<h3 class="wp-mcp-adapter-card-title"><?php esc_html_e( 'Abilities MCP Adapter', 'mcp-adapter' ); ?></h3>
			<div class="notice notice-info inline">
				<p><?php esc_html_e( 'Licensing is not configured for this build. The license activation form will appear here when licensing is enabled in a future release.', 'mcp-adapter' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Group abilities by permission level (read/write/delete).
	 *
	 * @param \WP_Ability[] $abilities All registered abilities.
	 *
	 * @return array<string, \WP_Ability[]>
	 */
	private static function group_abilities_by_permission( array $abilities ): array {
		$grouped = array(
			PermissionManager::PERMISSION_READ   => array(),
			PermissionManager::PERMISSION_WRITE  => array(),
			PermissionManager::PERMISSION_DELETE => array(),
		);

		foreach ( $abilities as $ability ) {
			if ( ! self::is_mcp_exposed( $ability ) ) {
				continue;
			}
			$permission = PermissionManager::get_permission( $ability );
			if ( ! isset( $grouped[ $permission ] ) ) {
				$grouped[ $permission ] = array();
			}
			$grouped[ $permission ][] = $ability;
		}

		return array_filter( $grouped );
	}

	/**
	 * Whether an ability is MCP-exposed (show_in_rest or mcp.public).
	 */
	private static function is_mcp_exposed( \WP_Ability $ability ): bool {
		if ( method_exists( $ability, 'get_show_in_rest' ) ) {
			$show_in_rest = $ability->get_show_in_rest();
			if ( null !== $show_in_rest ) {
				return (bool) $show_in_rest;
			}
		}
		$meta = $ability->get_meta();
		return (bool) ( $meta['mcp']['public'] ?? false );
	}
}
