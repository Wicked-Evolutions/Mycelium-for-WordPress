<?php
/**
 * Shared Helper Functions
 *
 * Pagination, sanitization, and shared utilities used across all modules.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package Abilities_For_AI
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * FLAGGED DIVERGENCE (issue #15 F1 — reconcile reporting reads to the one store)
 * ─────────────────────────────────────────────────────────────────────────────
 * This file is moved BYTE-FAITHFULLY from Abilities for AI v1.9.5 except for the
 * two permission-READ functions below (abilities_for_ai_get_permissions() and
 * abilities_for_ai_ability_enabled()). In the alpha these read — and lazily
 * persist defaults to — the legacy `abilities_for_ai_permissions` option. In
 * Mycelium that option is a STALE parallel store: the sole EXECUTION gate is the
 * one Core\PermissionStore (`mycelium_permissions`), and after any store save the
 * legacy option diverges from enforced state. The moved status/diagnostic
 * abilities (status-abilities.php:74,103, diagnostic-abilities.php) REPORT through
 * these reads, so they would surface stale permission state to the Arc 3 operator
 * dashboard.
 *
 * REASON for the divergence: report the ENFORCED state, not a stale parallel one.
 * SHAPE: when the one store is wired (mycelium_permission_store() exists — the
 * live plugin), these reads delegate module-permission resolution to it (the
 * store keys on the same module/operational slug with the same {read,write,delete}
 * shape, so the delegation is shape-preserving). When the store is ABSENT (the
 * unit-stub context, where these pure helpers are tested in isolation), the
 * byte-faithful legacy-option path is unchanged — so the ported HelpersTest stays
 * green and the functions remain pure-testable. No legacy-option WRITES are added;
 * the lazy default-persist only runs on the fallback path it always did.
 * ─────────────────────────────────────────────────────────────────────────────
 */

defined( 'ABSPATH' ) || exit;

/**
 * Paginate results with standard parameters.
 *
 * @param array $input          Input with optional 'page' and 'per_page'.
 * @param int   $default_per_page Default items per page.
 * @return array [ 'page' => int, 'per_page' => int, 'offset' => int ]
 */
function wp_abilities_pagination( $input, $default_per_page = 20 ) {
	$page     = max( 1, intval( $input['page'] ?? 1 ) );
	$per_page = min( 100, max( 1, intval( $input['per_page'] ?? $default_per_page ) ) );
	$offset   = ( $page - 1 ) * $per_page;

	return array(
		'page'     => $page,
		'per_page' => $per_page,
		'offset'   => $offset,
	);
}

/**
 * Standard pagination input schema properties.
 *
 * @deprecated Use abilities_for_ai_schema_pagination() from schemas.php instead.
 *             This function is retained as a backwards-compatible alias and will
 *             be removed in a future version.
 * @return array Schema properties for page and per_page.
 */
function wp_abilities_pagination_schema() {
	return abilities_for_ai_schema_pagination();
}

/**
 * Format a standard error response.
 *
 * @param string $code    Error code.
 * @param string $message Error message.
 * @param array  $data    Optional error data.
 * @return WP_Error
 */
function wp_abilities_error( $code, $message, $data = array() ) {
	return new WP_Error( $code, $message, $data );
}

/**
 * Resolve a user across WordPress.
 *
 * @param string|int $identifier Email address or WordPress user ID.
 * @return array Basic user info.
 */
if ( ! function_exists( 'wp_abilities_resolve_user' ) ) {
	function wp_abilities_resolve_user( $identifier ) {
		$result = array();

		if ( is_numeric( $identifier ) ) {
			$user = get_userdata( (int) $identifier );
			$email = $user ? $user->user_email : null;
			$result['wp_user_id'] = (int) $identifier;
			$result['wp_user'] = $user ? $user->display_name : null;
		} else {
			$email = sanitize_email( $identifier );
			$user = get_user_by( 'email', $email );
			$result['wp_user_id'] = $user ? $user->ID : null;
			$result['wp_user'] = $user ? $user->display_name : null;
		}

		if ( $email ) {
			$result['email'] = $email;
		}

		return $result;
	}
}

/**
 * Validate that a post exists and the current user can edit it.
 */
function abilities_for_ai_require_editable_post( $post_id, $capability = 'edit_post' ) {
    $post = get_post( absint( $post_id ) );
    if ( ! $post ) {
        return wp_abilities_error( 'not_found', 'Post not found.' );
    }
    if ( ! current_user_can( $capability, $post->ID ) ) {
        return wp_abilities_error( 'rest_forbidden', 'You do not have permission to perform this action on this post.' );
    }
    return $post;
}

/**
 * Safely convert any value to a JSON-serializable form.
 *
 * Handles serialized PHP objects from get_post_meta(), maybe_unserialize(),
 * wp_get_nav_menu_items(), and other WordPress functions that can return
 * non-scalar, non-array types that crash wp_json_encode().
 *
 * @param mixed $value The value to sanitize.
 * @return mixed Plain array, scalar, or null.
 */
function abilities_for_ai_safe_value( $value ) {
	if ( is_null( $value ) ) return null;
	if ( is_scalar( $value ) ) return $value;
	if ( is_object( $value ) && method_exists( $value, 'toArray' ) ) {
		$value = $value->toArray();
	}
	if ( is_object( $value ) ) {
		$value = (array) $value;
	}
	if ( ! is_array( $value ) ) return null;
	return array_map( 'abilities_for_ai_safe_value', $value );
}

// ============================================================
// Menu helpers (absorbed from menu-abilities v1.0.0)
// ============================================================

/**
 * Build a hierarchical tree from a flat list of menu items.
 *
 * @param array $items Flat array of WP_Post menu item objects.
 * @return array Nested tree with 'children' arrays.
 */
function menu_abilities_build_tree( $items ) {
	$by_id = array();
	$tree  = array();

	foreach ( $items as $item ) {
		$by_id[ $item->ID ] = array(
			'id'          => (int) $item->ID,
			'title'       => $item->title,
			'url'         => $item->url,
			'type'        => $item->type,
			'object'      => $item->object,
			'object_id'   => (int) $item->object_id,
			'parent'      => (int) $item->menu_item_parent,
			'position'    => (int) $item->menu_order,
			'classes'     => array_filter( (array) $item->classes ),
			'target'      => $item->target,
			'attr_title'  => $item->attr_title,
			'description' => $item->description,
			'children'    => array(),
		);
	}

	foreach ( $by_id as $id => &$entry ) {
		$parent_id = $entry['parent'];
		if ( $parent_id && isset( $by_id[ $parent_id ] ) ) {
			$by_id[ $parent_id ]['children'][] = &$entry;
		} else {
			$tree[] = &$entry;
		}
	}
	unset( $entry );

	return $tree;
}

/**
 * Format a single menu item for API output.
 *
 * @param WP_Post $item Menu item post object.
 * @return array Formatted item data.
 */
function menu_abilities_format_item( $item ) {
	return array(
		'id'          => (int) $item->ID,
		'title'       => $item->title,
		'url'         => $item->url,
		'type'        => $item->type,
		'object'      => $item->object,
		'object_id'   => (int) $item->object_id,
		'parent'      => (int) $item->menu_item_parent,
		'position'    => (int) $item->menu_order,
		'classes'     => array_filter( (array) $item->classes ),
		'target'      => $item->target,
		'attr_title'  => $item->attr_title,
		'description' => $item->description,
	);
}

/**
 * Get all menu location assignments.
 *
 * @return array Associative array of location slug => menu_id.
 */
function menu_abilities_get_location_assignments() {
	return get_nav_menu_locations();
}

// ============================================================
// Permission Toggles
// ============================================================

/**
 * Default permission settings per module.
 *
 * Read = ON, Write = ON, Delete = OFF by default.
 * Modules with only read abilities omit write/delete keys.
 * Blocks and cache have delete ON (flush is safe).
 *
 * @return array Module permission defaults.
 */
function abilities_for_ai_permission_defaults() {
	return array(
		'content'    => array( 'read' => true, 'write' => true, 'delete' => false ),
		'taxonomies' => array( 'read' => true, 'write' => true, 'delete' => false ),
		'plugins'    => array( 'read' => true, 'write' => true, 'delete' => false ),
		'media'      => array( 'read' => true, 'write' => true, 'delete' => false ),
		'users'      => array( 'read' => true, 'write' => true, 'delete' => false ),
		'comments'   => array( 'read' => true, 'write' => true, 'delete' => false ),
		'menus'      => array( 'read' => true, 'write' => true, 'delete' => false ),
		'blocks'     => array( 'read' => true, 'write' => true, 'delete' => false ),
		'patterns'   => array( 'read' => true, 'write' => true, 'delete' => false ),
		'meta'       => array( 'read' => true, 'write' => true, 'delete' => false ),
		'settings'   => array( 'read' => true, 'write' => true, 'delete' => false ),
		'site-health' => array( 'read' => true ),
		'cache'      => array( 'read' => true, 'write' => true, 'delete' => false ),
		'cron'       => array( 'read' => true, 'write' => true, 'delete' => false ),
		'themes'     => array( 'read' => true, 'write' => true, 'delete' => false ),
		'rest'       => array( 'read' => true ),
		'rewrite'    => array( 'read' => true, 'write' => true, 'delete' => false ),
		'filesystem' => array( 'read' => true, 'write' => true, 'delete' => false ),
		'revisions'  => array( 'read' => true, 'write' => true, 'delete' => false ),
		'multisite'  => array( 'read' => true, 'write' => true, 'delete' => false ),
		'knowledge'  => array( 'read' => true, 'write' => true, 'delete' => false ),
		'diagnostic' => array( 'read' => true ),
		'editorial'  => array( 'read' => true ),
		'astra'          => array( 'read' => true, 'write' => true, 'delete' => false ),
		'presto-player'  => array( 'read' => true, 'write' => true, 'delete' => false ),
		'spectra'        => array( 'read' => true, 'write' => true, 'delete' => false ),
		'surecart'       => array( 'read' => true, 'write' => true, 'delete' => false ),
	);
}

/**
 * Map of valid ability-name prefixes to their module slug.
 *
 * Built from registered module defaults — adding a module to
 * abilities_for_ai_permission_defaults() automatically registers its prefix
 * for the sanitizer, ability counter, and enabled-count summary in
 * permissions.php. Eliminates the prior bug class where three hardcoded
 * prefix→module maps in that file drifted independently from defaults().
 *
 * Convention: prefix === module slug. The first segment of every ability
 * name (the part before `/`) matches the module identifier under which the
 * ability's permissions are stored. If a future module breaks this 1:1
 * convention, this helper is the place to encode the explicit mapping.
 *
 * @return array Identity map of module slugs (`['content' => 'content', ...]`).
 */
function abilities_for_ai_module_prefix_map() {
	$modules = array_keys( abilities_for_ai_permission_defaults() );
	return array_combine( $modules, $modules );
}

/**
 * Human-readable labels for each module.
 *
 * @return array Module slug => label.
 */
function abilities_for_ai_module_labels() {
	return array(
		'content'    => 'Content',
		'taxonomies' => 'Taxonomies',
		'plugins'    => 'Plugins',
		'media'      => 'Media',
		'users'      => 'Users',
		'comments'   => 'Comments',
		'menus'      => 'Menus',
		'blocks'     => 'Block Editor',
		'patterns'   => 'Block Patterns',
		'meta'       => 'Meta Fields',
		'settings'   => 'Settings',
		'site-health' => 'Site Health',
		'cache'      => 'Cache / Transients',
		'cron'       => 'Cron / Scheduling',
		'themes'     => 'Themes',
		'rest'       => 'REST Discovery',
		'rewrite'    => 'Rewrite Rules',
		'filesystem' => 'Filesystem',
		'revisions'  => 'Revisions',
		'multisite'  => 'Multisite',
		'knowledge'  => 'Knowledge Layer',
		'diagnostic' => 'Diagnostics',
		'editorial'  => 'Editorial',
		'astra'          => 'Astra Theme',
		'presto-player'  => 'Presto Player',
		'spectra'        => 'Spectra',
		'surecart'       => 'SureCart',
	);
}

/**
 * Get resolved permissions for a module, merging saved values with defaults.
 *
 * @param string $module Module slug (e.g. 'meta', 'content').
 * @return array Associative array with 'read', 'write', 'delete' keys (booleans).
 */
function abilities_for_ai_get_permissions( $module ) {
	// FLAGGED DIVERGENCE (#15 F1): when the one Core\PermissionStore is wired,
	// report from it (the enforced state). Its module_permissions() returns the
	// same { read [, write, delete] } shape this function returns, keyed on the
	// same module/operational slug — so the reporting reads match enforcement.
	if ( function_exists( 'mycelium_permission_store' ) ) {
		return mycelium_permission_store()->module_permissions( $module );
	}

	static $perms = null;
	if ( $perms === null ) {
		$perms = get_option( 'abilities_for_ai_permissions', false );
		if ( $perms === false ) {
			$perms = abilities_for_ai_permission_defaults();
			update_option( 'abilities_for_ai_permissions', $perms, true );
		}
	}
	$defaults = abilities_for_ai_permission_defaults();
	$module_defaults = $defaults[ $module ] ?? array( 'read' => true );
	$module_saved    = $perms[ $module ] ?? array();

	return wp_parse_args( $module_saved, $module_defaults );
}

/**
 * Check if a specific ability is enabled, considering per-ability overrides.
 *
 * Resolution order:
 * 1. Per-ability override (if set) wins.
 * 2. Module-level permission is the fallback.
 *
 * @param string $ability_name Full ability name (e.g. 'content/search-replace').
 * @param string $module       Module slug.
 * @param string $op           Operation type: 'read', 'write', or 'delete'.
 * @return bool Whether the ability is permitted.
 */
function abilities_for_ai_ability_enabled( $ability_name, $module, $op ) {
	// FLAGGED DIVERGENCE (#15 F1): when the one Core\PermissionStore is wired,
	// answer from it (the enforced state — same override-then-module resolution
	// order this function implements). Keeps any in-callback enabled-check that
	// reaches this helper consistent with the kernel execution gate.
	if ( function_exists( 'mycelium_permission_store' ) ) {
		return mycelium_permission_store()->is_ability_enabled( $ability_name, $module, $op );
	}

	static $perms = null;
	if ( $perms === null ) {
		$perms = get_option( 'abilities_for_ai_permissions', false );
		if ( $perms === false ) {
			$perms = abilities_for_ai_permission_defaults();
			update_option( 'abilities_for_ai_permissions', $perms, true );
		}
	}

	$overrides = $perms['_overrides'] ?? array();

	// Per-ability override exists — use it.
	if ( isset( $overrides[ $ability_name ] ) ) {
		return ! empty( $overrides[ $ability_name ] );
	}

	// Fall back to module-level permission.
	$module_perms = abilities_for_ai_get_permissions( $module );
	return ! empty( $module_perms[ $op ] );
}

/**
 * Check if a specific operation type is allowed for a module.
 *
 * @param string $module Module slug.
 * @param string $op     Operation type: 'read', 'write', or 'delete'.
 * @return bool Whether the operation is permitted.
 */
function abilities_for_ai_can( $module, $op ) {
	$perms = abilities_for_ai_get_permissions( $module );
	return ! empty( $perms[ $op ] );
}

/**
 * Check whether an IP address is not globally reachable.
 *
 * The historical function name is retained for compatibility. Malformed and
 * unallocated addresses are treated as non-global so SSRF checks fail closed.
 *
 * @param mixed $ip Candidate IP literal.
 * @return bool
 */
function wp_abilities_is_private_ip( $ip ) {
	return ! \WickedEvolutions\Mycelium\Security\GlobalIpAddress::is_global( $ip );
}

/**
 * Alias for wp_abilities_is_private_ip().
 *
 * @param string $ip IP address to check.
 * @return bool True if the IP is private/internal.
 */
function abilities_for_ai_is_private_ip( string $ip ): bool {
	return wp_abilities_is_private_ip( $ip );
}

/**
 * Validate a URL and prepare the SSRF-guarded HTTP arg filter used by
 * wp_abilities_safe_remote_get() and wp_abilities_safe_download_url().
 *
 * Returns either a callable to register on `http_request_args` and the validated
 * URL, or a WP_Error if the URL fails preflight (bad scheme, unresolvable host,
 * or host resolves into a private/internal range).
 *
 * @internal
 * @param string        $url           URL to fetch.
 * @param callable|null $resolver      Optional hostname resolver. Test-only seam.
 * @param callable|null $curl_setter   Optional curl_setopt replacement. Test-only seam.
 * @param callable|null $proxy_checker         Optional proxy detector. Test-only seam.
 * @param callable|null $curl_transport_tester Optional Requests cURL capability tester. Test-only seam.
 * @return array{args_filter: callable, curl_action: callable, requests_action: callable, hook_state: object, resolve: string, url: string}|WP_Error
 */
function wp_abilities_prepare_safe_fetch(
	string $url,
	?callable $resolver = null,
	?callable $curl_setter = null,
	?callable $proxy_checker = null,
	?callable $curl_transport_tester = null
) {
	if (
		! function_exists( 'curl_init' )
		|| ! function_exists( 'curl_setopt' )
		|| ! defined( 'CURLOPT_RESOLVE' )
		|| ! defined( 'CURLOPT_FOLLOWLOCATION' )
		|| ! defined( 'CURLOPT_PROXY' )
		|| ! defined( 'CURLOPT_NOPROXY' )
	) {
		return new WP_Error( 'http_request_failed', 'Secure remote fetch requires the cURL transport for DNS pinning.' );
	}

	$curl_setter   = $curl_setter ?? 'curl_setopt';
	$url           = esc_url_raw( $url );
	$parsed        = wp_parse_url( $url );
	if ( ! $parsed || ! in_array( $parsed['scheme'] ?? '', array( 'http', 'https' ), true ) ) {
		return new WP_Error( 'ability_invalid_input', 'Only http and https URLs are allowed.' );
	}

	$curl_transport_tester = $curl_transport_tester ?? static function ( bool $needs_ssl ): bool {
		if (
			! class_exists( '\\WpOrg\\Requests\\Transport\\Curl' )
			|| ( ! class_exists( '\\WpOrg\\Requests\\Capability' ) && ! interface_exists( '\\WpOrg\\Requests\\Capability' ) )
		) {
			return false;
		}
		$capabilities = array( \WpOrg\Requests\Capability::SSL => $needs_ssl );
		return true === \WpOrg\Requests\Transport\Curl::test( $capabilities );
	};
	if ( ! $curl_transport_tester( 'https' === $parsed['scheme'] ) ) {
		return new WP_Error( 'http_request_failed', 'Secure remote fetch requires a capable Requests cURL transport.' );
	}

	$proxy_checker = $proxy_checker ?? static function ( string $request_url ): bool {
		if ( ! class_exists( 'WP_HTTP_Proxy' ) ) {
			return false;
		}
		$proxy = new WP_HTTP_Proxy();
		return $proxy->is_enabled() && $proxy->send_through_proxy( $request_url );
	};
	if ( $proxy_checker( $url ) ) {
		return new WP_Error(
			'http_request_failed',
			'Secure remote fetch cannot use a configured HTTP proxy because it would bypass DNS pinning.'
		);
	}

	$host = $parsed['host'] ?? '';
	if ( '' === $host ) {
		return new WP_Error( 'ability_invalid_input', 'Could not parse hostname from URL.' );
	}

	$host_for_ip = \WickedEvolutions\Mycelium\Security\DnsResolutionPolicy::normalize_host( $host );
	$resolved    = \WickedEvolutions\Mycelium\Security\DnsResolutionPolicy::resolve_all( $host_for_ip, $resolver );
	if ( array() === $resolved ) {
		return new WP_Error( 'ability_invalid_input', 'Could not resolve hostname.' );
	}

	if ( ! \WickedEvolutions\Mycelium\Security\DnsResolutionPolicy::all_global( $resolved ) ) {
		return new WP_Error(
			'rest_forbidden',
			'URL resolves to a private/internal IP address. Requests to private networks are blocked to prevent SSRF.'
		);
	}
	$port          = isset( $parsed['port'] ) ? (int) $parsed['port'] : ( 'https' === $parsed['scheme'] ? 443 : 80 );
	$resolve_entry = \WickedEvolutions\Mycelium\Security\DnsResolutionPolicy::curl_resolve_entry( $host_for_ip, $port, reset( $resolved ) );

	$request_args_filter = static function ( $args, $request_url ) use ( $url ) {
		if ( $request_url !== $url ) {
			return $args;
		}
		$args['reject_unsafe_urls'] = true;
		$args['redirection']        = 0;
		return $args;
	};

	$hook_state = (object) array(
		'registered'       => false,
		'transport_forced' => false,
		'pin_applied'      => false,
	);

	$requests_action = static function ( &$request_url, &$headers, &$data, &$type, &$options ) use ( $url, $hook_state ) {
		if ( (string) $request_url !== $url ) {
			return;
		}
		$options['transport']         = \WpOrg\Requests\Transport\Curl::class;
		$hook_state->transport_forced = true;
	};

	$curl_action = static function ( $handle, $request_args, $request_url ) use ( $url, $resolve_entry, $curl_setter, $hook_state ) {
		if ( $request_url !== $url ) {
			return;
		}
		$options = array(
			CURLOPT_RESOLVE        => array( $resolve_entry ),
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_PROXY          => '',
			CURLOPT_NOPROXY        => '*',
		);
		foreach ( $options as $option => $value ) {
			if ( true !== $curl_setter( $handle, $option, $value ) ) {
				throw new RuntimeException( 'The cURL transport could not apply the required DNS pin and proxy protections.' );
			}
		}
		$hook_state->pin_applied = true;
	};

	return array(
		'args_filter'     => $request_args_filter,
		'curl_action'     => $curl_action,
		'requests_action' => $requests_action,
		'hook_state'      => $hook_state,
		'resolve'         => $resolve_entry,
		'url'             => $url,
	);
}

/**
 * Execute one prepared safe-fetch request with strictly scoped HTTP hooks.
 *
 * @internal
 * @param array         $prepared Prepared transport data.
 * @param array         $args     WordPress HTTP request arguments.
 * @param callable|null $transport Optional transport. Test-only seam.
 * @return array|WP_Error
 */
function wp_abilities_execute_prepared_safe_fetch( array $prepared, array $args, ?callable $transport = null ) {
	$transport = $transport ?? 'wp_safe_remote_get';
	$priority  = PHP_INT_MAX;

	add_filter( 'http_request_args', $prepared['args_filter'], $priority, 2 );
	add_action( 'requests-requests.before_request', $prepared['requests_action'], $priority, 5 );
	add_action( 'http_api_curl', $prepared['curl_action'], $priority, 3 );
	$prepared['hook_state']->registered = true;
	try {
		$response = $transport( $prepared['url'], $args );
		if ( ! $prepared['hook_state']->transport_forced || ! $prepared['hook_state']->pin_applied ) {
			return new WP_Error( 'http_request_failed', 'Secure remote fetch was not sent through the pinned Requests cURL transport.' );
		}
		return $response;
	} catch ( Throwable $error ) {
		return new WP_Error( 'http_request_failed', 'Secure remote fetch transport failed: ' . $error->getMessage() );
	} finally {
		remove_filter( 'http_request_args', $prepared['args_filter'], $priority );
		remove_action( 'requests-requests.before_request', $prepared['requests_action'], $priority );
		remove_action( 'http_api_curl', $prepared['curl_action'], $priority );
		$prepared['hook_state']->registered = false;
	}
}

/**
 * Default maximum redirect hops for SSRF-guarded fetches.
 *
 * Mirrors the value used by WP core's wp_safe_remote_get() default redirect
 * count, which is 5. Generous enough for legitimate URL-shortener and
 * canonical-domain rewrite chains; tight enough to bound redirect-loop and
 * resource-exhaustion abuse.
 */
const WP_ABILITIES_SAFE_FETCH_MAX_REDIRECTS = 5;

/** Maximum body size accepted by SSRF-guarded remote fetches (10 MiB). */
const WP_ABILITIES_SAFE_FETCH_MAX_RESPONSE_BYTES = 10 * 1024 * 1024;

/**
 * Remove caller credentials before following a redirect to another origin.
 *
 * @internal
 */
function wp_abilities_strip_cross_origin_sensitive_headers( array $args, string $from_url, string $to_url ) {
	$from = wp_parse_url( $from_url );
	$to   = wp_parse_url( $to_url );
	if ( ! is_array( $from ) || ! is_array( $to ) ) {
		unset( $args['headers'] );
		return $args;
	}
	$from_port = isset( $from['port'] ) ? (int) $from['port'] : ( ( $from['scheme'] ?? '' ) === 'https' ? 443 : 80 );
	$to_port   = isset( $to['port'] ) ? (int) $to['port'] : ( ( $to['scheme'] ?? '' ) === 'https' ? 443 : 80 );
	$same_origin = strtolower( (string) ( $from['scheme'] ?? '' ) ) === strtolower( (string) ( $to['scheme'] ?? '' ) )
		&& strtolower( (string) ( $from['host'] ?? '' ) ) === strtolower( (string) ( $to['host'] ?? '' ) )
		&& $from_port === $to_port;
	if ( $same_origin ) {
		return $args;
	}
	// WordPress accepts associative arrays, numeric raw-header arrays, and raw
	// header strings. Drop the complete caller header/cookie set across origins;
	// selective parsing would leave representation-dependent credential bypasses.
	unset( $args['headers'], $args['cookies'] );
	return $args;
}

/**
 * Reject a safe-fetch response that declares or contains too many bytes.
 *
 * @internal
 * @param array $response       WordPress HTTP response.
 * @param int   $maximum_bytes Maximum accepted body size.
 * @return true|WP_Error
 */
function wp_abilities_validate_safe_fetch_response_size( array $response, int $maximum_bytes = WP_ABILITIES_SAFE_FETCH_MAX_RESPONSE_BYTES ) {
	$content_length = wp_remote_retrieve_header( $response, 'content-length' );
	if ( is_scalar( $content_length ) ) {
		$content_length = trim( (string) $content_length );
		if ( '' !== $content_length && ctype_digit( $content_length ) && (float) $content_length > $maximum_bytes ) {
			return new WP_Error(
				'http_response_too_large',
				sprintf( 'Remote response exceeds the maximum allowed size of %d bytes.', $maximum_bytes )
			);
		}
	}

	if ( strlen( wp_remote_retrieve_body( $response ) ) > $maximum_bytes ) {
		return new WP_Error(
			'http_response_too_large',
			sprintf( 'Remote response exceeds the maximum allowed size of %d bytes.', $maximum_bytes )
		);
	}

	return true;
}

/**
 * SSRF-guarded wp_safe_remote_get() with manual per-hop validation.
 *
 * On every hop (initial request and each Location redirect), runs
 * wp_abilities_prepare_safe_fetch() — re-resolving the host, rejecting
 * private/internal IPs (including 169.254/16 link-local and IPv6 ranges that
 * WP core's reject_unsafe_urls misses), and re-pinning CURLOPT_RESOLVE for the
 * resolved IP. Bails with `http_request_failed` if hops exceed
 * WP_ABILITIES_SAFE_FETCH_MAX_REDIRECTS or if a Location is missing/relative-
 * but-not-absolute-path.
 *
 * @param string $url  Remote URL (http or https).
 * @param array  $args Extra args forwarded to wp_safe_remote_get(). 'redirection' is
 *                     overridden to 0 internally; the helper uses
 *                     WP_ABILITIES_SAFE_FETCH_MAX_REDIRECTS for the cap.
 * @return array|WP_Error wp_safe_remote_get() response or WP_Error.
 */
function wp_abilities_safe_remote_get( string $url, array $args = array() ) {
    $hop_limit = WP_ABILITIES_SAFE_FETCH_MAX_REDIRECTS;
    unset( $args['redirection'] );
	// Fetch one byte beyond the ceiling so a chunked or dishonest response is
	// distinguishable from a valid response whose size is exactly the limit.
	$args['limit_response_size'] = WP_ABILITIES_SAFE_FETCH_MAX_RESPONSE_BYTES + 1;

    for ( $hop = 0; $hop <= $hop_limit; $hop++ ) {
        $prep = wp_abilities_prepare_safe_fetch( $url );
        if ( is_wp_error( $prep ) ) {
            return $prep;
        }

		$response = wp_abilities_execute_prepared_safe_fetch( $prep, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$size_check = wp_abilities_validate_safe_fetch_response_size( $response );
		if ( is_wp_error( $size_check ) ) {
			return $size_check;
		}

        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( $code < 300 || $code >= 400 ) {
            return $response;
        }

        $location = wp_remote_retrieve_header( $response, 'location' );
        if ( ! is_string( $location ) || $location === '' ) {
            // 3xx without a Location header — return as-is for the caller to handle.
            return $response;
        }

        // Resolve relative redirects against the prior URL. We only allow
        // absolute-path relatives (`Location: /foo`) — anything else (e.g.
        // `./foo`, bare `foo`) is rejected to avoid base-URL ambiguity bugs.
        if ( ! preg_match( '#^https?://#i', $location ) ) {
            if ( $location[0] !== '/' || ( isset( $location[1] ) && $location[1] === '/' ) ) {
                return new WP_Error(
                    'http_request_failed',
                    'Redirect target is not an absolute URL or absolute path; refusing to follow.'
                );
            }
            $base = wp_parse_url( $prep['url'] );
            if ( ! is_array( $base ) || empty( $base['scheme'] ) || empty( $base['host'] ) ) {
                return new WP_Error( 'http_request_failed', 'Could not resolve relative redirect.' );
            }
            $port_part = isset( $base['port'] ) ? ':' . $base['port'] : '';
            $location  = $base['scheme'] . '://' . $base['host'] . $port_part . $location;
        }

		$args = wp_abilities_strip_cross_origin_sensitive_headers( $args, $prep['url'], $location );

        $url = $location;
    }

    return new WP_Error(
        'http_request_failed',
        sprintf( 'Too many redirects (limit %d).', $hop_limit )
    );
}

/**
 * SSRF-guarded equivalent of download_url().
 *
 * Routes through wp_abilities_safe_remote_get() so every redirect hop receives
 * the same private-IP rejection + DNS pinning the initial request gets.
 * Returns a tmp file path on success — caller is responsible for unlinking it.
 *
 * @param string $url Remote URL (http or https).
 * @return string|WP_Error Tmp file path or WP_Error.
 */
function wp_abilities_safe_download_url( string $url ) {
    if ( ! function_exists( 'wp_tempnam' ) ) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }

    $response = wp_abilities_safe_remote_get( $url, array(
        'timeout'   => 300,
        'sslverify' => true,
    ) );

    if ( is_wp_error( $response ) ) {
        return $response;
    }

    $code = (int) wp_remote_retrieve_response_code( $response );
    if ( $code < 200 || $code >= 300 ) {
        return new WP_Error(
            'http_' . $code,
            'HTTP error ' . $code . ': ' . wp_remote_retrieve_response_message( $response )
        );
    }

    $tmpfname = wp_tempnam( $url );
    if ( ! $tmpfname ) {
        return new WP_Error( 'http_no_file', 'Could not create temporary file for download.' );
    }

    $body    = wp_remote_retrieve_body( $response );
    $written = @file_put_contents( $tmpfname, $body );
    if ( $written === false ) {
        @unlink( $tmpfname );
        return new WP_Error( 'http_write_failed', 'Could not write download to temporary file.' );
    }

    return $tmpfname;
}
