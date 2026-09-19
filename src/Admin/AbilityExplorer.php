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
				$links['mcp-access']       = array( __( 'MCP access', 'mycelium' ), self::mcp_access_url() );
				$links['data-protection'] = array( __( 'Data protection', 'mycelium' ), self::mcp_data_protection_url() );
			}
		} elseif ( in_array( $current, array( 'clients', 'activity', 'diagnostics' ), true ) ) {
			$links = array(
				'clients' => array( __( 'Clients', 'mycelium' ), self::adapter_url( array( 'tab' => 'bridges' ) ) ),
				'activity' => array( __( 'Connection activity', 'mycelium' ), self::adapter_url( array( 'tab' => 'bridges', 'connections_view' => 'activity' ) ) ),
				'diagnostics' => array( __( 'Diagnostics', 'mycelium' ), self::adapter_url( array( 'tab' => 'bridges', 'connections_view' => 'diagnostics' ) ) ),
			);
		} elseif ( in_array( $current, array( 'network', 'license' ), true ) ) {
			$admin_base = is_network_admin() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
			$links = array(
				'settings-diagnostics' => array( __( 'Diagnostics', 'mycelium' ), add_query_arg( array( 'page' => 'mycelium-knowledge', 'mycelium_area' => 'settings' ), $admin_base ) . '#/diagnostics' ),
			);
			if ( CockpitShell::adapter_is_available() ) {
				$links['network'] = array( __( 'Network', 'mycelium' ), self::adapter_url( array( 'tab' => 'safety', 'mcp_section' => 'network', 'mycelium_area' => 'settings' ) ) );
				$links['license'] = array( __( 'License', 'mycelium' ), self::adapter_url( array( 'tab' => 'abilities', 'subtab' => 'license', 'mycelium_area' => 'settings' ) ) );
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
		echo '<h1>' . esc_html__( 'Ability explorer', 'mycelium' ) . '</h1>';
		echo '<p class="mycelium-ability-intro">' . esc_html__( 'Inspect abilities published by this site. Publication, site permission, MCP execution access, and OAuth or agent scope are separate checks.', 'mycelium' ) . '</p>';
		if ( CockpitShell::adapter_is_available() ) {
			echo '<p><a class="button" href="' . esc_url( self::mcp_access_url() ) . '">' . esc_html__( 'Manage MCP access', 'mycelium' ) . '</a></p>';
		}
		$this->render_filters();
		$this->render_catalog_table( $filtered['items'], false );
		$this->render_pagination( $filtered );
	}

	private function render_permissions(): void {
		$catalog = $this->filtered_catalog();
		$resolved = $this->store->resolved();
		$editable = self::can_mutate_context();
		echo '<h1>' . esc_html__( 'Site ability permissions', 'mycelium' ) . '</h1>';
		echo '<p class="mycelium-ability-intro">' . esc_html__( 'These settings only narrow the WordPress capability required by each ability. They do not publish an ability, grant a WordPress capability, or guarantee MCP/OAuth/agent execution.', 'mycelium' ) . '</p>';
		$this->render_save_result();
		if ( ! $editable ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This context is read-only. On multisite, manage these network-scoped settings from Network Admin with the required network capability.', 'mycelium' ) . '</p></div>';
		}
		$this->render_filters();
		echo '<form class="mycelium-permission-form" method="post" action="' . esc_url( self::admin_post_url() ) . '" data-mycelium-permission-form data-mycelium-draft-scope="' . esc_attr( self::draft_scope() ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE_ACTION ) . '">';
		if ( function_exists( 'wp_nonce_field' ) ) {
			wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		}
		echo '<input type="hidden" name="' . esc_attr( self::CHANGES_FIELD ) . '" value="">';
		echo '<input type="hidden" name="mycelium_permission_async" value="1">';
		$this->render_module_controls( $resolved, $editable );
		$this->render_catalog_table( $catalog['items'], true, $resolved, $editable );
		$this->render_pagination( $catalog );
		echo '<p class="mycelium-permission-js-note">' . esc_html__( 'JavaScript is required to review and submit the explicit changes safely. Search, filters, and pages preserve an unsaved draft in this browser.', 'mycelium' ) . '</p>';
		echo '<p><button class="button button-secondary" type="button" data-mycelium-review disabled>' . esc_html__( 'Review changes', 'mycelium' ) . '</button> <span data-mycelium-feedback role="status" aria-live="polite"></span></p>';
		echo '<dialog class="mycelium-permission-review" data-mycelium-review-dialog><h2>' . esc_html__( 'Review permission changes', 'mycelium' ) . '</h2><div data-mycelium-review-list></div><p><button class="button" type="button" data-mycelium-cancel-review>' . esc_html__( 'Cancel', 'mycelium' ) . '</button> <button class="button button-link-delete" type="button" data-mycelium-discard>' . esc_html__( 'Discard edits', 'mycelium' ) . '</button> <button class="button button-primary" type="submit" data-mycelium-save>' . esc_html__( 'Save changes', 'mycelium' ) . '</button></p></dialog>';
		echo '</form>';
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
		echo '<section class="mycelium-module-permissions"><h2>' . esc_html__( 'Module rules', 'mycelium' ) . '</h2>';
		foreach ( $this->registry->detected() as $slug => $module ) {
			$operations = $resolved[ $slug ] ?? array();
			echo '<fieldset><legend>' . esc_html( $module->label() ) . ' <code>' . esc_html( $slug ) . '</code></legend>';
			foreach ( array( 'read' => __( 'Read', 'mycelium' ), 'write' => __( 'Write', 'mycelium' ), 'delete' => __( 'Delete', 'mycelium' ) ) as $operation => $label ) {
				if ( ! array_key_exists( $operation, $operations ) ) {
					continue;
				}
				echo '<label><input type="checkbox" data-mycelium-module="' . esc_attr( $slug ) . '" data-mycelium-operation="' . esc_attr( $operation ) . '" data-mycelium-before="' . ( ! empty( $operations[ $operation ] ) ? '1' : '0' ) . '"' . ( ! empty( $operations[ $operation ] ) ? ' checked' : '' ) . ( $editable ? '' : ' disabled' ) . '> ' . esc_html( $label ) . '</label> ';
			}
			echo '</fieldset>';
		}
		echo '</section>';
	}

	private function render_catalog_table( array $items, bool $permissions, array $resolved = array(), bool $editable = false ): void {
		echo '<table class="widefat striped mycelium-ability-table"><thead><tr>';
		if ( $permissions ) { echo '<th>' . esc_html__( 'Site override', 'mycelium' ) . '</th>'; }
		echo '<th>' . esc_html__( 'Ability', 'mycelium' ) . '</th><th>' . esc_html__( 'Module / operation', 'mycelium' ) . '</th><th>' . esc_html__( 'Governance status', 'mycelium' ) . '</th></tr></thead><tbody>';
		if ( empty( $items ) ) {
			echo '<tr><td colspan="' . ( $permissions ? '4' : '3' ) . '">' . esc_html__( 'No published abilities match these filters.', 'mycelium' ) . '</td></tr>';
		}
		foreach ( $items as $ability ) {
			$managed = ! empty( $ability['managed'] );
			$blocked = $managed && isset( $resolved['_overrides'][ $ability['name'] ] ) && false === $resolved['_overrides'][ $ability['name'] ];
			echo '<tr>';
			if ( $permissions ) {
				if ( $managed ) {
					echo '<td><label class="screen-reader-text" for="override-' . esc_attr( $ability['name'] ) . '">' . esc_html__( 'Site override', 'mycelium' ) . '</label><select id="override-' . esc_attr( $ability['name'] ) . '" data-mycelium-ability="' . esc_attr( $ability['name'] ) . '" data-mycelium-module="' . esc_attr( $ability['module'] ) . '" data-mycelium-before="' . ( $blocked ? 'block' : 'inherit' ) . '"' . ( $editable ? '' : ' disabled' ) . '><option value="inherit"' . ( $blocked ? '' : ' selected' ) . '>' . esc_html__( 'Inherit', 'mycelium' ) . '</option><option value="block"' . ( $blocked ? ' selected' : '' ) . '>' . esc_html__( 'Blocked', 'mycelium' ) . '</option></select></td>';
				} else {
					echo '<td>' . esc_html__( 'Read-only', 'mycelium' ) . '</td>';
				}
			}
			echo '<td><strong>' . esc_html( $ability['label'] ) . '</strong><br><code>' . esc_html( $ability['name'] ) . '</code><p>' . esc_html( $ability['description'] ) . '</p>';
			echo '<details><summary>' . esc_html__( 'Schemas', 'mycelium' ) . '</summary><p><strong>' . esc_html__( 'Input', 'mycelium' ) . '</strong></p><pre>' . esc_html( wp_json_encode( $ability['input_schema'], JSON_PRETTY_PRINT ) ) . '</pre><p><strong>' . esc_html__( 'Output', 'mycelium' ) . '</strong></p><pre>' . esc_html( wp_json_encode( $ability['output_schema'], JSON_PRETTY_PRINT ) ) . '</pre></details></td>';
			if ( $managed ) {
				echo '<td>' . esc_html( $ability['module_label'] ) . '<br><code>' . esc_html( $ability['module'] ) . '</code> · ' . esc_html( ucfirst( (string) $ability['operation'] ) ) . '</td>';
				$site = $this->store->is_ability_enabled( $ability['name'], $ability['module'], $ability['operation'] ) ? __( 'Narrowing allows', 'mycelium' ) : __( 'Blocked by site permission', 'mycelium' );
				echo '<td><span class="mycelium-status-published">' . esc_html__( 'Registry: published', 'mycelium' ) . '</span><br><span>' . esc_html__( 'Site permission:', 'mycelium' ) . ' ' . esc_html( $site ) . '</span><br><span>' . esc_html__( 'MCP execution access: separately managed', 'mycelium' ) . '</span><br><span>' . esc_html__( 'OAuth / agent scope: additional restriction', 'mycelium' ) . '</span></td></tr>';
			} else {
				echo '<td>' . esc_html( $ability['module_label'] ) . '<br><code>' . esc_html( $ability['category'] ) . '</code></td>';
				echo '<td><span class="mycelium-status-published">' . esc_html__( 'Registry: published', 'mycelium' ) . '</span><br><span>' . esc_html__( 'Site permission: outside Mycelium site-policy (read-only)', 'mycelium' ) . '</span><br><span>' . esc_html__( 'MCP execution access: separately managed', 'mycelium' ) . '</span><br><span>' . esc_html__( 'OAuth / agent scope: additional restriction', 'mycelium' ) . '</span></td></tr>';
			}
		}
		echo '</tbody></table>';
	}

	/** @return array{items:array,total:int,page:int,pages:int} */
	private function filtered_catalog(): array {
		$query = isset( $_GET['ability_query'] ) && is_string( $_GET['ability_query'] ) ? strtolower( trim( wp_unslash( $_GET['ability_query'] ) ) ) : '';
		$module = isset( $_GET['ability_module'] ) && is_string( $_GET['ability_module'] ) ? sanitize_key( wp_unslash( $_GET['ability_module'] ) ) : '';
		$operation = isset( $_GET['ability_operation'] ) && is_string( $_GET['ability_operation'] ) ? sanitize_key( wp_unslash( $_GET['ability_operation'] ) ) : '';
		$items = array_values( array_filter( $this->catalog(), static function ( array $ability ) use ( $query, $module, $operation ): bool {
			return ( '' === $query || false !== strpos( strtolower( $ability['name'] . ' ' . $ability['label'] . ' ' . $ability['description'] ), $query ) )
				&& ( '' === $module || $module === $ability['module'] )
				&& ( '' === $operation || $operation === $ability['operation'] );
		} ) );
		$page = isset( $_GET['ability_page'] ) ? max( 1, (int) $_GET['ability_page'] ) : 1;
		$per_page = 20;
		$pages = max( 1, (int) ceil( count( $items ) / $per_page ) );
		$page = min( $page, $pages );
		return array( 'items' => array_slice( $items, ( $page - 1 ) * $per_page, $per_page ), 'total' => count( $items ), 'page' => $page, 'pages' => $pages );
	}

	private function render_filters(): void {
		$module = isset( $_GET['ability_module'] ) ? sanitize_key( wp_unslash( (string) $_GET['ability_module'] ) ) : '';
		$operation = isset( $_GET['ability_operation'] ) ? sanitize_key( wp_unslash( (string) $_GET['ability_operation'] ) ) : '';
		echo '<form class="mycelium-ability-filters" method="get"><input type="hidden" name="page" value="mycelium"><input type="hidden" name="mycelium_area" value="abilities"><input type="hidden" name="abilities_view" value="' . esc_attr( $this->requested_view() ) . '">';
		echo '<label>' . esc_html__( 'Search', 'mycelium' ) . ' <input type="search" name="ability_query" value="' . esc_attr( isset( $_GET['ability_query'] ) ? wp_unslash( (string) $_GET['ability_query'] ) : '' ) . '"></label>';
		echo '<label>' . esc_html__( 'Module', 'mycelium' ) . ' <select name="ability_module"><option value="">' . esc_html__( 'All modules', 'mycelium' ) . '</option>';
		foreach ( $this->registry->detected() as $slug => $manifest ) { echo '<option value="' . esc_attr( $slug ) . '"' . ( $module === $slug ? ' selected' : '' ) . '>' . esc_html( $manifest->label() ) . '</option>'; }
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
	private function query_filters(): array { return array_filter( array( 'ability_query' => isset( $_GET['ability_query'] ) ? wp_unslash( (string) $_GET['ability_query'] ) : '', 'ability_module' => isset( $_GET['ability_module'] ) ? sanitize_key( wp_unslash( (string) $_GET['ability_module'] ) ) : '', 'ability_operation' => isset( $_GET['ability_operation'] ) ? sanitize_key( wp_unslash( (string) $_GET['ability_operation'] ) ) : '' ) ); }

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
