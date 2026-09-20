<?php
/**
 * Registered-ability explorer and deliberately narrow site-permission editor.
 *
 * This is an admin projection of the live WordPress ability registry. It does
 * not create a second ability catalog or a second permission model: module
 * manifests identify the editable modules and PermissionStore remains the only
 * site-permission writer. MCP access and OAuth/agent scopes are intentionally
 * reported as independent downstream gates.
 *
 * @package WickedEvolutions\Mycelium\Admin
 */

declare( strict_types=1 );

namespace WickedEvolutions\Mycelium\Admin;

use InvalidArgumentException;
use WickedEvolutions\Mycelium\Core\ModuleRegistry;
use WickedEvolutions\Mycelium\Core\PermissionStore;
use WickedEvolutions\Mycelium\Loop\AbilityName;

final class AbilityExplorer {

	public const SAVE_ACTION = 'mycelium_save_permission_changes';
	public const NONCE_ACTION = 'mycelium_save_permission_changes';
	public const NONCE_FIELD = 'mycelium_permission_nonce';
	public const CHANGES_FIELD = 'mycelium_permission_changes';

	private ModuleRegistry $registry;
	private PermissionStore $store;

	public function __construct( ModuleRegistry $registry, PermissionStore $store ) {
		$this->registry = $registry;
		$this->store    = $store;
	}

	/** Register the purpose-specific site and Network Admin save handlers. */
	public static function register(): void {
		add_action( 'admin_post_' . self::SAVE_ACTION, array( self::class, 'handle_save' ) );
		// Network Admin submits through network/edit.php, which dispatches this
		// standard hook. There is no network/admin-post.php endpoint.
		add_action( 'network_admin_edit_' . self::SAVE_ACTION, array( self::class, 'handle_save' ) );
	}

	/** Load only the existing shared services; no parallel registry/store exists. */
	public static function from_runtime(): self {
		return new self( mycelium_module_registry(), mycelium_permission_store() );
	}

	/** Render safely if a partial test/bootstrap has not provided the core services. */
	public static function render_runtime(): void {
		if ( ! function_exists( 'mycelium_module_registry' ) || ! function_exists( 'mycelium_permission_store' ) ) {
			echo '<p class="notice notice-error inline">' . esc_html__( 'Ability services are unavailable in this request.', 'mycelium' ) . '</p>';
			return;
		}
		self::from_runtime()->render();
	}

	/** Enqueue the scoped native asset only on the shell's owned screens. */
	public static function enqueue_assets(): void {
		if ( ! defined( 'MYCELIUM_URL' ) ) {
			return;
		}
		wp_enqueue_style( 'mycelium-ability-explorer', MYCELIUM_URL . 'src/Admin/assets/ability-explorer.css', array( 'mycelium-admin-shell' ), MYCELIUM_VERSION );
		wp_enqueue_script( 'mycelium-ability-explorer', MYCELIUM_URL . 'src/Admin/assets/ability-explorer.js', array(), MYCELIUM_VERSION, true );
	}

	/**
	 * Mutation entry point. Deliberately returns a result rather than emitting so
	 * the handler and focused tests use identical validation and persistence.
	 *
	 * @param mixed $raw_changes JSON string from the native form.
	 * @param bool  $nonce_valid Result of WordPress nonce verification.
	 * @param bool  $may_mutate  Result of matching-context capability verification.
	 * @return array{ok:bool,code:string,message:string,state?:array}
	 */
	public function save( $raw_changes, bool $nonce_valid, bool $may_mutate ): array {
		if ( ! $nonce_valid ) {
			return $this->failure( 'invalid_nonce', __( 'The permission change could not be verified. No settings were changed.', 'mycelium' ) );
		}
		if ( ! $may_mutate ) {
			return $this->failure( 'forbidden', __( 'You do not have permission to change this site’s ability settings in this admin context.', 'mycelium' ) );
		}

		try {
			$changes = $this->decode_changes( $raw_changes );
			// Read the exact database revision immediately before constructing the
			// replacement payload. The complete flags come from this same token, not
			// from filtered HTML, the option cache, or a previously rendered page.
			$snapshot = $this->store->conditional_snapshot();
			if ( empty( $snapshot['ok'] ) || ! isset( $snapshot['state'] ) || ! is_array( $snapshot['state'] ) ) {
				return $this->failure( 'read_failed', __( 'Current permission settings could not be read safely. No settings were changed.', 'mycelium' ) );
			}
			$current = $snapshot['state'];
			$resolved = $this->complete_current_state( $current );
			$input    = $this->complete_patch_input( $changes, $current, $resolved );
			$patched  = $this->store->patch_permissions( $current, $input );
			$patched  = $this->retain_explicit_blocks( $patched, $resolved, $changes );
		} catch ( InvalidArgumentException $exception ) {
			return $this->failure( 'invalid_payload', $exception->getMessage() );
		} catch ( \Throwable $exception ) {
			return $this->failure( 'read_failed', __( 'Current permission settings could not be read. No settings were changed.', 'mycelium' ) );
		}

		$result = $this->store->conditional_update_option( $snapshot, $patched );
		if ( empty( $result['ok'] ) ) {
			if ( 'conflict' === ( $result['code'] ?? '' ) ) {
				return $this->failure( 'conflict', __( 'Permission settings changed elsewhere before your draft could be saved. Review the current settings, then resubmit your pending edits.', 'mycelium' ) );
			}
			if ( 'post_write_observer_failed' === ( $result['code'] ?? '' ) ) {
				return $this->failure( 'post_write_observer_failed', __( 'Permission settings were written, but a post-save observer failed. Refresh before making another change.', 'mycelium' ) );
			}
			return $this->failure( 'save_failed', __( 'Permission settings could not be saved. Your pending edits remain unchanged in this browser.', 'mycelium' ) );
		}

		// Read a second exact database revision after the conditional success. A
		// success response never claims that an unobserved persistence result is
		// active, including when the successful operation was an exact-state no-op.
		$readback_snapshot = $this->store->conditional_snapshot();
		if ( empty( $readback_snapshot['ok'] ) || ! isset( $readback_snapshot['state'] ) || ! is_array( $readback_snapshot['state'] ) ) {
			return $this->failure( 'readback_failed', __( 'Permission settings were written but could not be read back safely. Refresh before making another change.', 'mycelium' ) );
		}
		// PermissionStore normalizes legacy boolean representations during its
		// write. Compare the same complete, normalized state on each side so an
		// untouched legacy '1'/'0' does not turn a confirmed save into a false
		// failure, while a genuinely different stored value still fails closed.
		try {
			$expected_readback = $this->complete_current_state( $patched );
			$actual_readback   = $this->complete_current_state( $readback_snapshot['state'] );
		} catch ( InvalidArgumentException $exception ) {
			return $this->failure( 'readback_failed', __( 'Permission settings were written but could not be read back safely. Refresh before making another change.', 'mycelium' ) );
		}
		if ( $actual_readback !== $expected_readback ) {
			return $this->failure( 'readback_failed', __( 'Permission settings were written but could not be read back safely. Refresh before making another change.', 'mycelium' ) );
		}
		foreach ( $input as $module => $operations ) {
			if ( '_overrides' === $module ) {
				continue;
			}
			if ( ! isset( $actual_readback[ $module ] ) || $actual_readback[ $module ] !== $operations ) {
				return $this->failure( 'readback_failed', __( 'Permission settings were written but could not be read back safely. Refresh before making another change.', 'mycelium' ) );
			}
		}

		return array(
			'ok'      => true,
			'code'    => 'saved',
			'message' => __( 'Permission settings saved and read back.', 'mycelium' ),
			'state'   => $actual_readback,
		);
	}

	/** The actual WordPress handler; direct POSTs receive the same safeguards. */
	public static function handle_save(): void {
		$post  = is_array( $_POST ) ? wp_unslash( $_POST ) : array();
		$nonce = isset( $post[ self::NONCE_FIELD ] ) && is_string( $post[ self::NONCE_FIELD ] ) ? $post[ self::NONCE_FIELD ] : '';
		$result = self::from_runtime()->save(
			$post[ self::CHANGES_FIELD ] ?? '',
			function_exists( 'wp_verify_nonce' ) && (bool) wp_verify_nonce( $nonce, self::NONCE_ACTION ),
			self::can_mutate_context()
		);

		if ( ! empty( $post['mycelium_permission_async'] ) && function_exists( 'wp_send_json_success' ) ) {
			if ( $result['ok'] ) {
				wp_send_json_success( $result );
			}
			wp_send_json_error( $result, 400 );
		}

		$url = self::page_url( 'permissions' );
		$url = add_query_arg( array( 'permission_result' => $result['code'] ), $url );
		wp_safe_redirect( $url );
		exit;
	}

	/** A multisite network option is writable only through Network Admin. */
	public static function can_mutate_context(): bool {
		if ( is_multisite() ) {
			return is_network_admin() && current_user_can( 'manage_network_options' );
		}
		return ! is_network_admin() && current_user_can( 'manage_options' );
	}

	/** Render Explorer or Permissions inside CockpitShell's existing main region. */
	public function render(): void {
		$view = $this->requested_view();
		self::render_context_navigation( 'permissions' === $view ? 'permissions' : 'explorer' );

		if ( 'permissions' === $view ) {
			$this->render_permissions();
			return;
		}
		$this->render_explorer();
	}

	/** Render the one contextual row shared by native Mycelium surfaces. */
	public static function render_context_navigation( string $current ): void {
		$links = array();
		if ( in_array( $current, array( 'explorer', 'permissions', 'mcp-access', 'data-protection' ), true ) ) {
			$links = array(
				'explorer' => array( __( 'Explorer', 'mycelium' ), self::page_url( 'explorer' ) ),
				'permissions' => array( __( 'Permissions', 'mycelium' ), self::page_url( 'permissions' ) ),
			);
			if ( CockpitShell::adapter_is_available() ) {
				$links['data-protection'] = array( __( 'MCP Data Protection', 'mycelium' ), self::mcp_data_protection_url() );
			}
			// MCP access remains at its established adapter URL, but is a control
			// reached from Explorer rather than a fourth Abilities section.
			if ( 'mcp-access' === $current ) {
				$current = 'explorer';
			}
		} elseif ( in_array( $current, array( 'clients', 'activity', 'diagnostics' ), true ) ) {
			$links = array(
				'clients' => array( __( 'Clients', 'mycelium' ), self::adapter_url( array( 'tab' => 'bridges' ) ) ),
				'activity' => array( __( 'Connection activity', 'mycelium' ), self::adapter_url( array( 'tab' => 'bridges', 'connections_view' => 'activity' ) ) ),
				'diagnostics' => array( __( 'Diagnostics', 'mycelium' ), self::adapter_url( array( 'tab' => 'bridges', 'connections_view' => 'diagnostics' ) ) ),
			);
		} elseif ( in_array( $current, array( 'settings-general', 'settings-network', 'settings-agent-resources', 'settings-diagnostics', 'settings-all-records', 'settings-license' ), true ) ) {
			$links = array(
				'settings-general' => array( __( 'General', 'mycelium' ), self::knowledge_settings_url( '#/settings' ) ),
				'settings-agent-resources' => array( __( 'Agent resources', 'mycelium' ), self::knowledge_settings_url( '#/agent-resources' ) ),
				'settings-diagnostics' => array( __( 'Diagnostics', 'mycelium' ), self::knowledge_settings_url( '#/diagnostics' ) ),
				'settings-all-records' => array( __( 'All records', 'mycelium' ), self::knowledge_settings_url( '#/documents?record_scope=all' ) ),
			);
			if ( CockpitShell::adapter_is_available() ) {
				$links = array_slice( $links, 0, 1, true ) + array(
					'settings-network' => array( __( 'Network', 'mycelium' ), self::adapter_url( array( 'tab' => 'safety', 'mcp_section' => 'network', 'mycelium_area' => 'settings' ) ) ),
				) + array_slice( $links, 1, null, true );
				$links['settings-license'] = array( __( 'License', 'mycelium' ), self::adapter_url( array( 'tab' => 'abilities', 'subtab' => 'license', 'mycelium_area' => 'settings' ) ) );
			}
		}
		if ( empty( $links ) ) { return; }
		echo '<nav class="mycelium-ability-subnav" aria-label="' . esc_attr__( 'Section navigation', 'mycelium' ) . '">';
		foreach ( $links as $key => $link ) {
			echo '<a href="' . esc_url( $link[1] ) . '"' . ( $key === $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $link[0] ) . '</a>';
		}
		echo '</nav>';
	}

	/** @return array<int,array<string,mixed>> Full live catalog, before presentation filters. */
	public function catalog(): array {
		$category_to_module = $this->store->category_to_module_map();
		$catalog = array();
		foreach ( function_exists( 'wp_get_abilities' ) ? wp_get_abilities() : array() as $key => $ability ) {
			$name = $this->ability_value( $ability, 'name', is_string( $key ) ? $key : '' );
			$category = $this->ability_value( $ability, 'category', '' );
			if ( ! is_string( $name ) || '' === $name ) {
				continue;
			}
			$annotations = $this->ability_value( $ability, 'annotations', array() );
			$operation = is_array( $annotations ) && isset( $annotations['permission'] ) ? $annotations['permission'] : '';
			$module = $category_to_module[ $category ] ?? null;
			$managed = is_string( $module )
				&& $this->registry->is_detected( $module )
				&& in_array( $operation, array( 'read', 'write', 'delete' ), true );
			$manifest = $managed ? $this->registry->get( $module ) : null;
			$catalog[] = array(
				'name'          => $name,
				'label'         => (string) $this->ability_value( $ability, 'label', $name ),
				'description'   => (string) $this->ability_value( $ability, 'description', '' ),
				'category'      => $category,
				'module'        => $managed ? $module : null,
				'module_label'  => $manifest ? $manifest->label() : __( 'Outside Mycelium site-policy', 'mycelium' ),
				'operation'     => $managed ? $operation : null,
				'managed'       => $managed,
				'input_schema'  => $this->ability_value( $ability, 'input_schema', array() ),
				'output_schema' => $this->ability_value( $ability, 'output_schema', null ),
			);
		}
		usort( $catalog, static fn( array $a, array $b ): int => strcasecmp( $a['label'], $b['label'] ) ?: strcmp( $a['name'], $b['name'] ) );
		return $catalog;
	}

	private function render_explorer(): void {
		$filtered = $this->filtered_catalog();
		echo '<div class="mycelium-ability-root">';
		echo '<div class="mycelium-ability-heading"><div><h1>' . esc_html__( 'Abilities', 'mycelium' ) . '</h1>';
		echo '<p class="mycelium-ability-intro">' . esc_html__( 'Inspect the live registry and its independent site and MCP controls.', 'mycelium' ) . '</p></div>';
		echo '<p class="mycelium-ability-heading-actions"><a class="button button-primary" href="' . esc_url( self::page_url( 'permissions' ) ) . '">' . esc_html__( 'Permissions', 'mycelium' ) . '</a>';
		if ( CockpitShell::adapter_is_available() ) {
			echo ' <a class="button" href="' . esc_url( self::mcp_access_url() ) . '">' . esc_html__( 'Manage MCP access', 'mycelium' ) . '</a>';
		}
		echo '</p>';
		echo '</div>';
		$this->render_filters();
		echo '<div class="mycelium-ability-workspace" data-mycelium-ability-workspace>';
		echo '<div class="mycelium-ability-list">';
		$this->render_catalog_table( $filtered['items'], false );
		$this->render_pagination( $filtered );
		echo '</div>';
		$this->render_inspectors( $filtered['items'], $this->store->resolved() );
		echo '</div></div>';
	}

	private function render_permissions(): void {
		$catalog = $this->filtered_catalog();
		$resolved = $this->store->resolved();
		$editable = self::can_mutate_context();
		echo '<div class="mycelium-ability-root">';
		echo '<div class="mycelium-ability-heading"><div><h1>' . esc_html__( 'Permissions', 'mycelium' ) . '</h1></div><a class="button" href="' . esc_url( self::page_url( 'explorer' ) ) . '">' . esc_html__( 'View abilities', 'mycelium' ) . '</a></div>';
		echo '<p class="mycelium-ability-intro">' . esc_html__( 'Set the boundaries for each module. Refine individual abilities.', 'mycelium' ) . '</p>';
		$this->render_save_result();
		if ( ! $editable ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This context is read-only. On multisite, manage these network-scoped settings from Network Admin with the required network capability.', 'mycelium' ) . '</p></div>';
		}
		$refinements_open = $this->has_catalog_filters() || isset( $_GET['ability_page'] ) || ( isset( $_GET['permission_panel'] ) && 'abilities' === $_GET['permission_panel'] );
		echo '<nav class="mycelium-ability-view-tabs" aria-label="' . esc_attr__( 'Permission views', 'mycelium' ) . '"><a href="' . esc_url( self::page_url( 'permissions' ) ) . '"' . ( ! $refinements_open ? ' aria-current="page"' : '' ) . '>' . esc_html__( 'Module defaults', 'mycelium' ) . '</a><a href="' . esc_url( add_query_arg( array( 'permission_panel' => 'abilities' ), self::page_url( 'permissions' ) ) ) . '"' . ( $refinements_open ? ' aria-current="page"' : '' ) . '>' . esc_html__( 'Ability refinements', 'mycelium' ) . '</a></nav>';
		if ( $refinements_open ) { $this->render_filters(); }

		echo '<form class="mycelium-permission-form" method="post" action="' . esc_url( self::admin_post_url() ) . '" data-mycelium-permission-form data-mycelium-draft-scope="' . esc_attr( self::draft_scope() ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE_ACTION ) . '">';
		if ( function_exists( 'wp_nonce_field' ) ) {
			wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		}
		echo '<input type="hidden" name="' . esc_attr( self::CHANGES_FIELD ) . '" value="">';
		echo '<input type="hidden" name="mycelium_permission_async" value="1">';
		if ( ! $refinements_open ) {
			$this->render_module_controls( $resolved, $editable );
		} else {
		echo '<details class="mycelium-ability-refinements"' . ( $refinements_open ? ' open' : '' ) . '><summary><span><strong>' . esc_html__( 'Ability refinements', 'mycelium' ) . '</strong><span class="mycelium-ability-refinement-count">' . esc_html( sprintf( __( '%d published abilities', 'mycelium' ), $catalog['total'] ) ) . '</span></span></summary><p>' . esc_html__( 'Block an individual managed ability or return it to its module default. Outside-policy entries remain read-only.', 'mycelium' ) . '</p>';
		echo '<div class="mycelium-ability-workspace" data-mycelium-ability-workspace><div class="mycelium-ability-list">';
		$this->render_catalog_table( $catalog['items'], true, $resolved, $editable );
		$this->render_pagination( $catalog );
		echo '</div>';
		$this->render_inspectors( $catalog['items'], $resolved );
		echo '</div></details>';
		}
		echo '<p class="mycelium-permission-js-note">' . esc_html__( 'Permissions narrow access and never bypass WordPress.', 'mycelium' );
		if ( CockpitShell::adapter_is_available() ) { echo ' <a href="' . esc_url( self::mcp_access_url() ) . '">' . esc_html__( 'Manage MCP access separately', 'mycelium' ) . '</a>'; }
		echo '</p>';
		echo '<noscript><p class="mycelium-permission-js-note">' . esc_html__( 'JavaScript is required to review and submit changes safely.', 'mycelium' ) . '</p></noscript>';
		echo '<p class="mycelium-permission-actions"><button class="button button-primary" type="button" data-mycelium-review disabled>' . esc_html__( 'Review changes', 'mycelium' ) . '</button> <span data-mycelium-feedback role="status" aria-live="polite"></span></p>';
		echo '<dialog class="mycelium-permission-review" data-mycelium-review-dialog><h2>' . esc_html__( 'Review permission changes', 'mycelium' ) . '</h2><div data-mycelium-review-list></div><p><button class="button" type="button" data-mycelium-cancel-review>' . esc_html__( 'Cancel', 'mycelium' ) . '</button> <button class="button button-link-delete" type="button" data-mycelium-discard>' . esc_html__( 'Discard edits', 'mycelium' ) . '</button> <button class="button button-primary" type="submit" data-mycelium-save>' . esc_html__( 'Save changes', 'mycelium' ) . '</button></p></dialog>';
		echo '</form></div>';
	}

	/** Render only whitelisted PRG feedback; mutation errors never masquerade as success. */
	private function render_save_result(): void {
		$result = isset( $_GET['permission_result'] ) ? sanitize_key( wp_unslash( (string) $_GET['permission_result'] ) ) : '';
		if ( 'saved' === $result ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Permission settings saved and read back.', 'mycelium' ) . '</p></div>';
			return;
		}
		if ( 'conflict' === $result ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Permission settings changed elsewhere before your draft could be saved. Review the current settings, then resubmit your pending edits.', 'mycelium' ) . '</p></div>';
			return;
		}
		if ( 'post_write_observer_failed' === $result ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Permission settings were written, but a post-save observer failed. Refresh before making another change.', 'mycelium' ) . '</p></div>';
			return;
		}
		if ( in_array( $result, array( 'invalid_nonce', 'forbidden', 'invalid_payload', 'read_failed', 'save_failed', 'readback_failed', 'post_write_observer_failed' ), true ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Permission settings were not confirmed. Your browser draft remains available when JavaScript is enabled.', 'mycelium' ) . '</p></div>';
		}
	}

	private function render_module_controls( array $resolved, bool $editable ): void {
		$counts = $this->module_operation_counts();
		echo '<section class="mycelium-module-permissions"><div><h2>' . esc_html__( 'Module defaults', 'mycelium' ) . '</h2><p>' . esc_html__( 'Changes apply to the available operations in each detected module.', 'mycelium' ) . '</p></div>';
		echo '<table><thead><tr><th>' . esc_html__( 'Module', 'mycelium' ) . '</th><th>' . esc_html__( 'Read', 'mycelium' ) . '</th><th>' . esc_html__( 'Write', 'mycelium' ) . '</th><th>' . esc_html__( 'Delete', 'mycelium' ) . '</th></tr></thead><tbody>';
		foreach ( $this->registry->detected() as $slug => $module ) {
			$operations = $resolved[ $slug ] ?? array();
			echo '<tr><th scope="row">' . esc_html( $module->label() ) . '<code>' . esc_html( $slug ) . '</code></th>';
			foreach ( array( 'read' => __( 'Read', 'mycelium' ), 'write' => __( 'Write', 'mycelium' ), 'delete' => __( 'Delete', 'mycelium' ) ) as $operation => $label ) {
				if ( ! array_key_exists( $operation, $operations ) ) {
					echo '<td><span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'Not applicable', 'mycelium' ) . '</span></td>';
					continue;
				}
				$count = $counts[ $slug ][ $operation ] ?? 0;
				echo '<td><label class="mycelium-ability-switch"><input type="checkbox" data-mycelium-module="' . esc_attr( $slug ) . '" data-mycelium-operation="' . esc_attr( $operation ) . '" data-mycelium-before="' . ( ! empty( $operations[ $operation ] ) ? '1' : '0' ) . '" aria-label="' . esc_attr( sprintf( __( '%1$s %2$s policy', 'mycelium' ), $module->label(), $label ) ) . '"' . ( ! empty( $operations[ $operation ] ) ? ' checked' : '' ) . ( $editable ? '' : ' disabled' ) . '><span class="mycelium-ability-switch-track" aria-hidden="true"></span><span class="mycelium-ability-switch-count">' . esc_html( sprintf( __( '%d abilities', 'mycelium' ), $count ) ) . '</span></label></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></section>';
	}

	private function render_catalog_table( array $items, bool $permissions, array $resolved = array(), bool $editable = false ): void {
		echo '<table class="widefat striped mycelium-ability-table"><thead><tr>';
		if ( $permissions ) { echo '<th>' . esc_html__( 'Refinement', 'mycelium' ) . '</th>'; }
		echo '<th>' . esc_html__( 'Ability', 'mycelium' ) . '</th><th>' . esc_html__( 'Operation', 'mycelium' ) . '</th><th>' . esc_html__( 'Site policy', 'mycelium' ) . '</th><th>' . esc_html__( 'MCP access', 'mycelium' ) . '</th></tr></thead><tbody>';
		if ( empty( $items ) ) {
			echo '<tr><td colspan="' . ( $permissions ? '5' : '4' ) . '">' . esc_html__( 'No published abilities match these filters.', 'mycelium' ) . '</td></tr>';
		}
		foreach ( $items as $index => $ability ) {
			$managed = ! empty( $ability['managed'] );
			$blocked = $managed && isset( $resolved['_overrides'][ $ability['name'] ] ) && false === $resolved['_overrides'][ $ability['name'] ];
			$inspector_id = 'mycelium-ability-inspector-' . (int) $index;
			$site = $this->site_access( $ability );
			$mcp = $this->mcp_access( $ability['name'] );
			echo '<tr>';
			if ( $permissions ) {
				if ( $managed ) {
					echo '<td><label class="screen-reader-text" for="override-' . esc_attr( $ability['name'] ) . '">' . esc_html__( 'Site override', 'mycelium' ) . '</label><select id="override-' . esc_attr( $ability['name'] ) . '" data-mycelium-ability="' . esc_attr( $ability['name'] ) . '" data-mycelium-module="' . esc_attr( $ability['module'] ) . '" data-mycelium-before="' . ( $blocked ? 'block' : 'inherit' ) . '"' . ( $editable ? '' : ' disabled' ) . '><option value="inherit"' . ( $blocked ? '' : ' selected' ) . '>' . esc_html__( 'Inherit', 'mycelium' ) . '</option><option value="block"' . ( $blocked ? ' selected' : '' ) . '>' . esc_html__( 'Blocked', 'mycelium' ) . '</option></select></td>';
				} else {
					echo '<td>' . esc_html__( 'Read-only', 'mycelium' ) . '</td>';
				}
			}
			echo '<td><button class="mycelium-ability-name" type="button" data-mycelium-inspect aria-controls="' . esc_attr( $inspector_id ) . '">' . esc_html( $ability['label'] ) . '</button><code>' . esc_html( $ability['name'] ) . '</code><span class="mycelium-ability-module">' . esc_html( $managed ? $ability['module_label'] : $ability['module_label'] ) . ' · ' . esc_html( $managed ? $ability['module'] : $ability['category'] ) . '</span></td>';
			if ( $managed ) {
				echo '<td><span class="mycelium-ability-operation mycelium-ability-operation-' . esc_attr( $ability['operation'] ) . '">' . esc_html( ucfirst( (string) $ability['operation'] ) ) . '</span></td>';
			} else {
				echo '<td><span class="mycelium-ability-operation">' . esc_html__( 'Unclassified', 'mycelium' ) . '</span></td>';
			}
			echo '<td><span class="mycelium-ability-state' . ( $site['blocked'] ? ' mycelium-ability-state-blocked' : '' ) . '">' . esc_html( $site['label'] ) . '</span></td>';
			echo '<td><span class="mycelium-ability-state' . ( true === $mcp['blocked'] ? ' mycelium-ability-state-blocked' : '' ) . '">' . esc_html( $mcp['label'] ) . '</span></td></tr>';
		}
		echo '</tbody></table>';
	}

	/** Render detailed schemas outside the compact list, as an in-place inspector. */
	private function render_inspectors( array $items, array $resolved ): void {
		echo '<aside class="mycelium-ability-inspector-region" aria-label="' . esc_attr__( 'Ability inspector', 'mycelium' ) . '">';
		foreach ( $items as $index => $ability ) {
			$site = $this->site_access( $ability );
			$mcp = $this->mcp_access( $ability['name'] );
			echo '<section id="mycelium-ability-inspector-' . (int) $index . '" class="mycelium-ability-inspector" data-mycelium-inspector hidden tabindex="-1">';
			echo '<div class="mycelium-ability-inspector-title"><div><h2>' . esc_html( $ability['label'] ) . '</h2><code>' . esc_html( $ability['name'] ) . '</code></div><button class="button-link" type="button" data-mycelium-inspector-close>' . esc_html__( 'Close', 'mycelium' ) . '</button></div>';
			echo '<p>' . esc_html( $ability['description'] ?: __( 'No description is registered for this ability.', 'mycelium' ) ) . '</p>';
			echo '<dl class="mycelium-ability-governance"><div><dt>' . esc_html__( 'Registry', 'mycelium' ) . '</dt><dd>' . esc_html__( 'Published', 'mycelium' ) . '</dd></div><div><dt>' . esc_html__( 'Site policy', 'mycelium' ) . '</dt><dd>' . esc_html( $site['label'] ) . '</dd></div><div><dt>' . esc_html__( 'MCP access', 'mycelium' ) . '</dt><dd>' . esc_html( $mcp['label'] ) . '</dd></div><div><dt>' . esc_html__( 'OAuth / agent scope', 'mycelium' ) . '</dt><dd>' . esc_html__( 'Additional restriction at execution', 'mycelium' ) . '</dd></div></dl>';
			echo '<p class="mycelium-ability-inspector-actions"><a href="' . esc_url( add_query_arg( array( 'ability_query' => $ability['name'] ), self::page_url( 'permissions' ) ) ) . '">' . esc_html__( 'Manage site policy', 'mycelium' ) . '</a>';
			if ( CockpitShell::adapter_is_available() ) {
				echo ' <a href="' . esc_url( add_query_arg( array( 'ability_query' => $ability['name'] ), self::mcp_access_url() ) ) . '">' . esc_html__( 'Manage MCP access', 'mycelium' ) . '</a>';
			}
			echo '</p><h3>' . esc_html__( 'Input schema', 'mycelium' ) . '</h3><pre>' . esc_html( wp_json_encode( $ability['input_schema'], JSON_PRETTY_PRINT ) ) . '</pre><h3>' . esc_html__( 'Output schema', 'mycelium' ) . '</h3><pre>' . esc_html( wp_json_encode( $ability['output_schema'], JSON_PRETTY_PRINT ) ) . '</pre></section>';
		}
		echo '</aside>';
	}

	/** @return array{items:array,total:int,page:int,pages:int} */
	private function filtered_catalog(): array {
		$filters = $this->catalog_filters();
		$items = array_values( array_filter( $this->catalog(), fn( array $ability ): bool => $this->matches_catalog_filters( $ability, $filters, true ) ) );
		$page = isset( $_GET['ability_page'] ) ? max( 1, (int) $_GET['ability_page'] ) : 1;
		$per_page = 20;
		$pages = max( 1, (int) ceil( count( $items ) / $per_page ) );
		$page = min( $page, $pages );
		return array( 'items' => array_slice( $items, ( $page - 1 ) * $per_page, $per_page ), 'total' => count( $items ), 'page' => $page, 'pages' => $pages );
	}

	private function render_filters(): void {
		$filters = $this->catalog_filters();
		$module = $filters['module'];
		$category = $filters['category'];
		$operation = $filters['operation'];
		$state = $filters['state'];
		$counts = $this->catalog_view_counts( $filters );
		echo '<nav class="mycelium-ability-view-tabs" aria-label="' . esc_attr__( 'Ability views', 'mycelium' ) . '">';
		foreach ( array( '' => __( 'All', 'mycelium' ), 'site-blocked' => __( 'Site blocked', 'mycelium' ), 'mcp-blocked' => __( 'MCP blocked', 'mycelium' ) ) as $value => $label ) {
			$current = $state === $value;
			echo '<a href="' . esc_url( $this->state_filter_url( $value ) ) . '"' . ( $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . ' <span class="mycelium-ability-view-count">' . esc_html( (string) $counts[ $value ] ) . '</span></a>';
		}
		echo '</nav>';
		echo '<form class="mycelium-ability-filters" method="get"><input type="hidden" name="page" value="mycelium"><input type="hidden" name="mycelium_area" value="abilities"><input type="hidden" name="abilities_view" value="' . esc_attr( $this->requested_view() ) . '">';
		if ( 'permissions' === $this->requested_view() ) { echo '<input type="hidden" name="permission_panel" value="abilities">'; }
		echo '<input type="hidden" name="ability_state" value="' . esc_attr( $state ) . '">';
		echo '<label>' . esc_html__( 'Search', 'mycelium' ) . ' <input type="search" name="ability_query" value="' . esc_attr( $filters['query'] ) . '"></label>';
		echo '<label>' . esc_html__( 'Module', 'mycelium' ) . ' <select name="ability_module"><option value="">' . esc_html__( 'All modules', 'mycelium' ) . '</option>';
		foreach ( $this->registry->detected() as $slug => $manifest ) { echo '<option value="' . esc_attr( $slug ) . '"' . ( $module === $slug ? ' selected' : '' ) . '>' . esc_html( $manifest->label() ) . '</option>'; }
		echo '</select></label><label>' . esc_html__( 'Category', 'mycelium' ) . ' <select name="ability_category"><option value="">' . esc_html__( 'All categories', 'mycelium' ) . '</option>';
		$categories = array_values( array_unique( array_filter( array_column( $this->catalog(), 'category' ) ) ) );
		sort( $categories, SORT_NATURAL | SORT_FLAG_CASE );
		foreach ( $categories as $value ) { echo '<option value="' . esc_attr( $value ) . '"' . ( $category === $value ? ' selected' : '' ) . '>' . esc_html( $value ) . '</option>'; }
		echo '</select></label><label>' . esc_html__( 'Operation', 'mycelium' ) . ' <select name="ability_operation"><option value="">' . esc_html__( 'All operations', 'mycelium' ) . '</option>';
		foreach ( array( 'read', 'write', 'delete' ) as $value ) { echo '<option value="' . esc_attr( $value ) . '"' . ( $operation === $value ? ' selected' : '' ) . '>' . esc_html( ucfirst( $value ) ) . '</option>'; }
		echo '</select></label> <button class="button" type="submit">' . esc_html__( 'Filter', 'mycelium' ) . '</button></form>';
	}

	private function render_pagination( array $result ): void {
		if ( $result['pages'] < 2 ) { return; }
		echo '<p class="mycelium-ability-pagination">' . sprintf( esc_html__( 'Page %1$d of %2$d (%3$d abilities)', 'mycelium' ), $result['page'], $result['pages'], $result['total'] );
		if ( $result['page'] > 1 ) { echo ' <a href="' . esc_url( $this->page_with( $result['page'] - 1 ) ) . '">' . esc_html__( 'Previous', 'mycelium' ) . '</a>'; }
		if ( $result['page'] < $result['pages'] ) { echo ' <a href="' . esc_url( $this->page_with( $result['page'] + 1 ) ) . '">' . esc_html__( 'Next', 'mycelium' ) . '</a>'; }
		echo '</p>';
	}

	private function page_with( int $page ): string { return add_query_arg( array_merge( $this->query_filters(), array( 'ability_page' => $page ) ), self::page_url( $this->requested_view() ) ); }
	private function requested_view(): string { return isset( $_GET['abilities_view'] ) && 'permissions' === sanitize_key( wp_unslash( (string) $_GET['abilities_view'] ) ) ? 'permissions' : 'explorer'; }
	private static function page_url( string $view ): string { return add_query_arg( array( 'page' => 'mycelium', 'mycelium_area' => 'abilities', 'abilities_view' => $view ), is_network_admin() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ); }
	private static function mcp_data_protection_url(): string { return add_query_arg( array( 'page' => 'mcp-adapter', 'tab' => 'safety', 'mycelium_area' => 'abilities' ), is_network_admin() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ); }
	private static function mcp_access_url(): string { return add_query_arg( array( 'page' => 'mcp-adapter', 'tab' => 'abilities', 'subtab' => 'mcp-access', 'mycelium_area' => 'abilities' ), is_network_admin() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ); }
	private static function knowledge_settings_url( string $fragment ): string { return add_query_arg( array( 'page' => 'mycelium-knowledge', 'mycelium_area' => 'settings' ), is_network_admin() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ) . $fragment; }
	private static function adapter_url( array $args ): string { return add_query_arg( array_merge( array( 'page' => 'mcp-adapter' ), $args ), is_network_admin() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ); }
	private static function admin_post_url(): string {
		if ( is_network_admin() ) {
			// network/edit.php dispatches its action from the query string before
			// reading POST fields, unlike admin-post.php on a single site.
			return add_query_arg( array( 'action' => self::SAVE_ACTION ), network_admin_url( 'edit.php' ) );
		}
		return admin_url( 'admin-post.php' );
	}

	/** Scope ephemeral drafts to the installation/network authority and operator. */
	private static function draft_scope(): string {
		$installation = is_multisite() && function_exists( 'network_home_url' )
			? (string) network_home_url( '/' )
			: ( function_exists( 'home_url' ) ? (string) home_url( '/' ) : '' );
		$scope = array(
			'installation' => $installation,
			'network'      => is_multisite() && function_exists( 'get_current_network_id' ) ? (int) get_current_network_id() : 0,
			'user'         => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
		);
		return hash( 'sha256', wp_json_encode( $scope ) );
	}
	/** @return array{query:string,module:string,category:string,operation:string,state:string} */
	private function catalog_filters(): array {
		$state = isset( $_GET['ability_state'] ) ? sanitize_key( wp_unslash( (string) $_GET['ability_state'] ) ) : '';
		return array(
			'query'     => isset( $_GET['ability_query'] ) ? trim( wp_unslash( (string) $_GET['ability_query'] ) ) : '',
			'module'    => isset( $_GET['ability_module'] ) ? sanitize_key( wp_unslash( (string) $_GET['ability_module'] ) ) : '',
			'category'  => isset( $_GET['ability_category'] ) ? sanitize_key( wp_unslash( (string) $_GET['ability_category'] ) ) : '',
			'operation' => isset( $_GET['ability_operation'] ) ? sanitize_key( wp_unslash( (string) $_GET['ability_operation'] ) ) : '',
			'state'     => in_array( $state, array( 'site-blocked', 'mcp-blocked' ), true ) ? $state : '',
		);
	}

	/** @param array{query:string,module:string,category:string,operation:string,state:string} $filters */
	private function matches_catalog_filters( array $ability, array $filters, bool $include_state ): bool {
		if ( '' !== $filters['query'] && false === strpos( strtolower( $ability['name'] . ' ' . $ability['label'] . ' ' . $ability['description'] ), strtolower( $filters['query'] ) ) ) { return false; }
		if ( '' !== $filters['module'] && $filters['module'] !== $ability['module'] ) { return false; }
		if ( '' !== $filters['category'] && $filters['category'] !== $ability['category'] ) { return false; }
		if ( '' !== $filters['operation'] && $filters['operation'] !== $ability['operation'] ) { return false; }
		if ( ! $include_state || '' === $filters['state'] ) { return true; }
		return 'site-blocked' === $filters['state']
			? $this->site_access( $ability )['blocked']
			: true === $this->mcp_access( $ability['name'] )['blocked'];
	}

	/** @param array{query:string,module:string,category:string,operation:string,state:string} $filters @return array<string,int> */
	private function catalog_view_counts( array $filters ): array {
		$filters['state'] = '';
		$counts = array( '' => 0, 'site-blocked' => 0, 'mcp-blocked' => 0 );
		foreach ( $this->catalog() as $ability ) {
			if ( ! $this->matches_catalog_filters( $ability, $filters, false ) ) { continue; }
			++$counts[''];
			if ( $this->site_access( $ability )['blocked'] ) { ++$counts['site-blocked']; }
			if ( true === $this->mcp_access( $ability['name'] )['blocked'] ) { ++$counts['mcp-blocked']; }
		}
		return $counts;
	}

	private function has_catalog_filters(): bool {
		$filters = $this->catalog_filters();
		return '' !== $filters['query'] || '' !== $filters['module'] || '' !== $filters['category'] || '' !== $filters['operation'] || '' !== $filters['state'];
	}

	private function state_filter_url( string $state ): string {
		$filters = $this->query_filters();
		if ( '' === $state ) { unset( $filters['ability_state'] ); } else { $filters['ability_state'] = $state; }
		if ( empty( $filters ) ) { return self::page_url( $this->requested_view() ); }
		return add_query_arg( $filters, self::page_url( $this->requested_view() ) );
	}

	private function query_filters(): array {
		$filters = $this->catalog_filters();
		return array_filter( array( 'permission_panel' => 'permissions' === $this->requested_view() ? 'abilities' : '', 'ability_query' => $filters['query'], 'ability_module' => $filters['module'], 'ability_category' => $filters['category'], 'ability_operation' => $filters['operation'], 'ability_state' => $filters['state'] ) );
	}

	/** @return array{label:string,blocked:bool} */
	private function site_access( array $ability ): array {
		if ( empty( $ability['managed'] ) ) { return array( 'label' => __( 'Outside policy', 'mycelium' ), 'blocked' => false ); }
		$enabled = $this->store->is_ability_enabled( $ability['name'], $ability['module'], $ability['operation'] );
		return array( 'label' => $enabled ? __( 'Allowed', 'mycelium' ) : __( 'Blocked', 'mycelium' ), 'blocked' => ! $enabled );
	}

	/** Return the MCP adapter's persisted gate only when that subsystem is active. @return array{label:string,blocked:?bool} */
	private function mcp_access( string $ability_name ): array {
		$class = '\\WickedEvolutions\\McpAdapter\\Admin\\PermissionManager';
		if ( ! CockpitShell::adapter_is_available() || ! class_exists( $class ) ) {
			return array( 'label' => __( 'Unavailable', 'mycelium' ), 'blocked' => null );
		}
		$enabled = $class::is_enabled( $ability_name );
		return array( 'label' => $enabled ? __( 'Allowed', 'mycelium' ) : __( 'Blocked', 'mycelium' ), 'blocked' => ! $enabled );
	}

	/** @return array<string,array<string,int>> Published managed abilities by operation. */
	private function module_operation_counts(): array {
		$counts = array();
		foreach ( $this->catalog() as $ability ) {
			if ( empty( $ability['managed'] ) ) { continue; }
			$module = (string) $ability['module']; $operation = (string) $ability['operation'];
			$counts[ $module ][ $operation ] = ( $counts[ $module ][ $operation ] ?? 0 ) + 1;
		}
		return $counts;
	}

	/** @return array{modules:array<string,array<string,string>>,overrides:array<string,string>} */
	private function decode_changes( $raw ): array {
		if ( ! is_string( $raw ) || '' === $raw ) { throw new InvalidArgumentException( __( 'No explicit permission changes were submitted.', 'mycelium' ) ); }
		$changes = json_decode( $raw, true );
		if ( ! is_array( $changes ) || array_diff( array_keys( $changes ), array( 'modules', 'overrides' ) ) ) { throw new InvalidArgumentException( __( 'The permission change payload is invalid.', 'mycelium' ) ); }
		$modules = $changes['modules'] ?? array(); $overrides = $changes['overrides'] ?? array();
		if ( ! is_array( $modules ) || ! is_array( $overrides ) || ( empty( $modules ) && empty( $overrides ) ) ) { throw new InvalidArgumentException( __( 'The permission change payload is invalid.', 'mycelium' ) ); }
		$known = array_flip( array_keys( $this->registry->detected() ) ); $catalog = array_column( $this->catalog(), null, 'name' );
		foreach ( $modules as $module => $operations ) {
			if ( ! is_string( $module ) || ! isset( $known[ $module ] ) || ! is_array( $operations ) || empty( $operations ) ) { throw new InvalidArgumentException( __( 'An unknown module or module change was submitted.', 'mycelium' ) ); }
			foreach ( $operations as $operation => $value ) { if ( ! in_array( $operation, array( 'read', 'write', 'delete' ), true ) || ! is_string( $value ) || ! in_array( $value, array( '0', '1' ), true ) ) { throw new InvalidArgumentException( __( 'A module permission value is invalid.', 'mycelium' ) ); } }
		}
		foreach ( $overrides as $ability => $value ) { if ( ! is_string( $ability ) || ! isset( $catalog[ $ability ] ) || empty( $catalog[ $ability ]['managed'] ) || ! is_string( $value ) || ! in_array( $value, array( 'block', 'inherit' ), true ) ) { throw new InvalidArgumentException( __( 'An ability override is invalid.', 'mycelium' ) ); } }
		return array( 'modules' => $modules, 'overrides' => $overrides );
	}

	/**
	 * Complete known module flags from the single current raw snapshot.
	 * PermissionStore validates again at write time; this local completion avoids
	 * taking a stale UI value or a second option read as the base for a module.
	 */
	private function complete_current_state( array $current ): array {
		$resolved = $this->store->default_permissions();
		foreach ( $current as $module => $operations ) {
			if ( '_overrides' === $module ) {
				if ( ! is_array( $operations ) ) {
					throw new InvalidArgumentException( __( 'Stored permission settings are invalid and cannot be safely changed here.', 'mycelium' ) );
				}
				$normalized = array();
				foreach ( $operations as $ability => $value ) {
					if ( ! is_string( $ability ) || '' === $ability || ! in_array( $value, array( true, false, 1, 0, '1', '0' ), true ) ) {
						throw new InvalidArgumentException( __( 'Stored permission settings are invalid and cannot be safely changed here.', 'mycelium' ) );
					}
					$ability = AbilityName::canonical( $ability );
					$enabled = in_array( $value, array( true, 1, '1' ), true );
					$normalized[ $ability ] = isset( $normalized[ $ability ] ) ? ( $normalized[ $ability ] && $enabled ) : $enabled;
				}
				$resolved['_overrides'] = $normalized;
				continue;
			}
			if ( ! is_string( $module ) || ! is_array( $operations ) ) {
				throw new InvalidArgumentException( __( 'Stored permission settings are invalid and cannot be safely changed here.', 'mycelium' ) );
			}
			if ( ! isset( $resolved[ $module ] ) ) {
				continue; // Preserve legacy/stale keys untouched; they are not editable.
			}
			foreach ( $operations as $operation => $value ) {
				if ( ! array_key_exists( $operation, $resolved[ $module ] ) || ! in_array( $value, array( true, false, 1, 0, '1', '0' ), true ) ) {
					throw new InvalidArgumentException( __( 'Stored permission settings are invalid and cannot be safely changed here.', 'mycelium' ) );
				}
				$resolved[ $module ][ $operation ] = in_array( $value, array( true, 1, '1' ), true );
			}
		}
		return $resolved;
	}

	private function complete_patch_input( array $changes, array $current, array $resolved ): array {
		$catalog = array_column( $this->catalog(), null, 'name' ); $affected = array();
		foreach ( $changes['modules'] as $module => $_ ) { $affected[ $module ] = true; }
		foreach ( $changes['overrides'] as $ability => $_ ) { $affected[ $catalog[ $ability ]['module'] ] = true; }
		$input = array();
		foreach ( array_keys( $affected ) as $module ) {
			if ( ! isset( $resolved[ $module ] ) || ! is_array( $resolved[ $module ] ) ) { throw new InvalidArgumentException( __( 'Current module permissions could not be read safely.', 'mycelium' ) ); }
			$input[ $module ] = $resolved[ $module ];
			foreach ( $changes['modules'][ $module ] ?? array() as $operation => $value ) { if ( ! array_key_exists( $operation, $input[ $module ] ) ) { throw new InvalidArgumentException( __( 'That operation is not available for this module.', 'mycelium' ) ); } $input[ $module ][ $operation ] = '1' === $value; }
		}
		$existing = isset( $resolved['_overrides'] ) && is_array( $resolved['_overrides'] ) ? $resolved['_overrides'] : array(); $overrides = array();
		foreach ( $existing as $ability => $value ) { if ( isset( $catalog[ $ability ] ) && isset( $affected[ $catalog[ $ability ]['module'] ] ) && false === $value ) { $overrides[ $ability ] = '0'; } }
		foreach ( $changes['overrides'] as $ability => $value ) { if ( 'block' === $value ) { $overrides[ $ability ] = '0'; } else { unset( $overrides[ $ability ] ); } }
		$input['_overrides'] = $overrides;
		return $input;
	}

	/**
	 * Preserve explicit denials that the core store correctly omits when all
	 * operations in a submitted module are off. This UI adapter only carries
	 * denials forward; it never recreates legacy true/allow overrides. Requested
	 * changes are validated against the managed live catalog before reaching here.
	 */
	private function retain_explicit_blocks( array $patched, array $resolved, array $changes ): array {
		$blocks = array();
		foreach ( $resolved['_overrides'] ?? array() as $ability => $enabled ) {
			if ( false === $enabled ) {
				$blocks[ AbilityName::canonical( (string) $ability ) ] = false;
			}
		}
		foreach ( $changes['overrides'] as $ability => $value ) {
			$ability = AbilityName::canonical( $ability );
			if ( 'inherit' === $value ) {
				unset( $blocks[ $ability ] );
			} else {
				$blocks[ $ability ] = false;
			}
		}

		$overrides = isset( $patched['_overrides'] ) && is_array( $patched['_overrides'] ) ? $patched['_overrides'] : array();
		foreach ( $blocks as $ability => $blocked ) {
			$overrides[ $ability ] = $blocked;
		}
		if ( empty( $overrides ) ) {
			unset( $patched['_overrides'] );
		} else {
			$patched['_overrides'] = $overrides;
		}
		return $patched;
	}

	private function ability_value( $ability, string $field, $default ) {
		$method = 'get_' . $field;
		if ( is_object( $ability ) && method_exists( $ability, $method ) ) { return $ability->$method(); }
		if ( is_object( $ability ) && 'annotations' === $field && method_exists( $ability, 'get_meta' ) ) { $meta = $ability->get_meta(); return is_array( $meta ) ? ( $meta['annotations'] ?? $default ) : $default; }
		if ( is_array( $ability ) ) { if ( 'annotations' === $field ) { return $ability['meta']['annotations'] ?? $default; } return $ability[ $field ] ?? $default; }
		return $default;
	}

	private function failure( string $code, string $message ): array { return array( 'ok' => false, 'code' => $code, 'message' => $message ); }
}
