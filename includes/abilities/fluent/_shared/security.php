<?php
/**
 * Security Layer — Capabilities & Module Toggles
 *
 * Layer 1: Module toggles (admin UI, stored in options)
 * Layer 2: Custom capabilities per module (read/write/delete/send)
 *
 * ── DECLARED DIVERGENCE FROM THE ALPHA (ledger Slot 5, issue #14) ────────────
 * This moved file is NO LONGER byte-identical to abilities-for-fluent-plugins/
 * includes/security.php. The Stage 2.2 loader anticipated exactly this (loader.php:
 * "the admin enabled-modules toggle is preserved in the moved security.php for the
 * runtime permission layer (Slot 5)"). Slot 5 unifies governance onto ONE store
 * (Core\PermissionStore, option `mycelium_permissions`), so Layer 1's module
 * toggle now reads from that one store instead of the standalone
 * `fluent_abilities_enabled_modules` option:
 *   - fluent_abilities_get_enabled_modules() consults the one store when the host
 *     service (mycelium_permission_store) is present; it falls back to the legacy
 *     option otherwise (standalone / unit contexts), so behaviour is unchanged off
 *     the merged plugin.
 * Layer 2 (current_user_can( "fluent_{module}_{level}" )) is UNTOUCHED — WordPress
 * capability stays the BASE truth (PRINCIPLES.md Principle 5); the store is the
 * opt-in layer on top, exactly as the kernel Registrar's injected gate.
 *
 * @package Fluent_Abilities
 */

defined( 'ABSPATH' ) || exit;

/**
 * Custom capabilities for each Fluent module.
 *
 * Pattern: fluent_{module}_{level}
 * Levels: read, write, delete, plus module-specific (e.g., send for CRM).
 *
 * @return array Module => array of capabilities.
 */
function fluent_abilities_get_caps() {
	return array(
		'crm' => array(
			'fluent_crm_read',
			'fluent_crm_write',
			'fluent_crm_delete',
			'fluent_crm_send',    // Campaign/sequence sending — highest risk.
		),
		'community' => array(
			'fluent_community_read',
			'fluent_community_write',
			'fluent_community_delete',
			'fluent_community_admin', // Space/course management.
		),
		'forms' => array(
			'fluent_forms_read',
			'fluent_forms_write',
			'fluent_forms_delete',
		),
		'support' => array(
			'fluent_support_read',
			'fluent_support_write',
			'fluent_support_delete',
		),
		'boards' => array(
			'fluent_boards_read',
			'fluent_boards_write',
			'fluent_boards_delete',
		),
		'booking' => array(
			'fluent_booking_read',
			'fluent_booking_write',
			'fluent_booking_delete',
			'fluent_booking_admin', // License/global settings/integration credentials.
		),
		'smtp' => array(
			'fluent_smtp_read',
			'fluent_smtp_write',
		),
		'auth' => array(
			'fluent_auth_read',
		),
		'snippets' => array(
			'fluent_snippets_read',
			'fluent_snippets_write',
			'fluent_snippets_delete',
		),
		'messaging' => array(
			'fluent_messaging_read',
			'fluent_messaging_write',
		),
		'cart' => array(
			'fluent_cart_read',
			'fluent_cart_write',
			'fluent_cart_delete',
		),
		'affiliate' => array(
			'fluent_affiliate_read',
			'fluent_affiliate_write',
			'fluent_affiliate_delete',
		),
		'player' => array(
			'fluent_player_read',
			'fluent_player_write',
			'fluent_player_delete',
		),
	);
}

/**
 * Register capabilities on plugin activation.
 *
 * Grants all caps to administrators. Other roles must be configured manually.
 */
function fluent_abilities_register_caps() {
	$admin_role = get_role( 'administrator' );
	if ( ! $admin_role ) {
		return;
	}

	$all_caps = fluent_abilities_get_caps();
	foreach ( $all_caps as $module_caps ) {
		foreach ( $module_caps as $cap ) {
			$admin_role->add_cap( $cap );
		}
	}
}

/**
 * Self-healing capability check.
 *
 * register_activation_hook does NOT fire for `wp plugin install --activate-network`
 * or when a new site is created on an existing multisite network. This runs once
 * per version bump (or on first load) to ensure caps are always registered.
 *
 * Hooked to 'init' in the main plugin file.
 */
function fluent_abilities_maybe_register_caps() {
	$stored_version = get_option( 'fluent_abilities_caps_version', '' );
	if ( $stored_version === FLUENT_ABILITIES_VERSION ) {
		return; // Already registered for this version.
	}

	fluent_abilities_register_caps();
	update_option( 'fluent_abilities_caps_version', FLUENT_ABILITIES_VERSION, true );
}

/**
 * Check if the current user has the required capability for a module action.
 *
 * Authenticated request → standard `current_user_can( "fluent_{$module}_{$level}" )`.
 *
 * Anonymous WP-CLI / stdio bridge invocation (user ID 0) → strict deny by default
 * for every level. The previous behavior (module-toggle-only authorization) let
 * destructive abilities run as soon as the module toggle was on, regardless of
 * level — see issue #19.
 *
 * One-release backwards-compatibility shim: setting environment variable
 * `FLUENT_ABILITIES_CLI_ALLOW_ANONYMOUS_READ=1` re-enables anonymous read-only
 * access (`level === 'read'`) for enabled modules. Write/delete/send/admin still
 * deny. This shim is a migration aid and will be removed in v1.2.0.
 *
 * @param string $module Module name (e.g., 'crm', 'community').
 * @param string $level  Permission level: 'read', 'write', 'delete', 'send', 'admin'.
 * @return bool
 */
function fluent_abilities_user_can( $module, $level = 'read' ) {
	$cap = "fluent_{$module}_{$level}";

	// Standard path: user is authenticated, check capability.
	if ( get_current_user_id() > 0 ) {
		return current_user_can( $cap );
	}

	// Anonymous CLI / stdio bridge: deny by default. The one-release env-var shim
	// allows read-only fallback for enabled modules; everything else denies.
	if ( fluent_abilities_is_anonymous_cli() ) {
		if ( 'read' === $level && '1' === getenv( 'FLUENT_ABILITIES_CLI_ALLOW_ANONYMOUS_READ' ) ) {
			return fluent_abilities_module_enabled( $module );
		}
		return false;
	}

	return false;
}

/**
 * Recursively redact credential fields before Fluent data crosses an ability boundary.
 *
 * @param mixed $value Value returned by a vendor integration.
 * @return mixed Redacted value with its container shape preserved.
 */
function fluent_abilities_redact_secret_fields( $value ) {
	if ( is_object( $value ) ) {
		$copy = clone $value;
		foreach ( get_object_vars( $copy ) as $key => $item ) {
			$copy->{$key} = fluent_abilities_is_secret_field( $key )
				? fluent_abilities_redacted_secret_value( $item )
				: fluent_abilities_redact_secret_fields( $item );
		}
		return $copy;
	}
	if ( ! is_array( $value ) ) {
		return $value;
	}

	$out = array();
	foreach ( $value as $key => $item ) {
		$out[ $key ] = is_string( $key ) && fluent_abilities_is_secret_field( $key )
			? fluent_abilities_redacted_secret_value( $item )
			: fluent_abilities_redact_secret_fields( $item );
	}
	return $out;
}

/**
 * @param string $field Field name from integration settings.
 * @return bool
 */
function fluent_abilities_is_secret_field( $field ) {
	$normalized = preg_replace( '/([A-Z]+)([A-Z][a-z])/', '$1_$2', (string) $field );
	$normalized = preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', (string) $normalized );
	$normalized = strtolower( (string) preg_replace( '/[^a-zA-Z0-9]+/', '_', (string) $normalized ) );
	$normalized = trim( $normalized, '_' );
	$compact    = str_replace( '_', '', $normalized );
	$tokens     = array_values( array_filter( explode( '_', trim( $normalized, '_' ) ), 'strlen' ) );

	if ( array() === $tokens ) {
		return false;
	}

	$has = static function ( $token ) use ( $tokens ) {
		return in_array( $token, $tokens, true );
	};

	// Explicit secret markers win even when another token resembles metadata.
	if ( array_intersect( $tokens, array( 'secret', 'bearer' ) ) ) {
		return true;
	}

	// Status and configuration metadata describe credentials without containing them.
	$metadata_phrases = array(
		'auth_provider',
		'auth_enabled',
		'authentication_required',
		'credentials_configured',
		'token_present',
		'password_enabled',
	);
	foreach ( $metadata_phrases as $phrase ) {
		if ( $normalized === $phrase || str_ends_with( $normalized, '_' . $phrase ) ) {
			return false;
		}
	}

	// Public verification material and descriptive authentication metadata are not credentials.
	if ( $has( 'public' ) && $has( 'key' ) ) {
		return false;
	}
	if ( array_intersect( $tokens, array( 'auth', 'authentication', 'authorization' ) )
		&& array_intersect( $tokens, array( 'endpoint', 'url', 'uri', 'status', 'type', 'scheme', 'method' ) ) ) {
		return false;
	}
	if ( array_intersect( $tokens, array( 'credential', 'credentials' ) )
		&& array_intersect( $tokens, array( 'endpoint', 'url', 'uri', 'status', 'type', 'id', 'identifier', 'name', 'label', 'description' ) ) ) {
		return false;
	}
	if ( $has( 'token' ) && array_intersect( $tokens, array( 'endpoint', 'url', 'uri', 'type', 'status', 'expires', 'expiry', 'lifetime', 'scope' ) ) ) {
		return false;
	}
	if ( array_intersect( $tokens, array( 'password', 'passwd' ) )
		&& array_intersect( $tokens, array( 'policy', 'requirements', 'minimum', 'length' ) ) ) {
		return false;
	}

	// Separator-free integration keys still carry recognizable credential phrases.
	$compact_secret_patterns = array(
		'authorizationheader',
		'clientsecretkey',
		'credentialvalue',
		'accesstoken',
		'refreshtoken',
		'clientsecret',
		'consumerkey',
		'bearertoken',
		'accesskey',
		'basicauth',
		'apikey',
	);
	foreach ( $compact_secret_patterns as $pattern ) {
		if ( str_contains( $compact, $pattern ) ) {
			return true;
		}
	}

	if ( array_intersect( $tokens, array( 'password', 'passwd', 'auth', 'authentication', 'authorization', 'credential', 'credentials' ) ) ) {
		return true;
	}

	if ( $has( 'token' ) ) {
		// A token identifier or display label is metadata; token values are credentials.
		return ! array_intersect( $tokens, array( 'id', 'identifier', 'label', 'name', 'description' ) );
	}

	if ( $has( 'key' ) ) {
		$credential_families = array( 'api', 'access', 'consumer', 'client', 'private', 'signing', 'webhook', 'license', 'credential' );
		if ( array_intersect( $tokens, $credential_families ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Preserve the natural unconfigured state while masking configured credentials.
 *
 * @param mixed $value Credential value.
 * @return mixed
 */
function fluent_abilities_redacted_secret_value( $value ) {
	return '' === $value || null === $value || false === $value || array() === $value
		? $value
		: '[REDACTED]';
}

/**
 * True when the current request is an anonymous WP-CLI / stdio bridge invocation
 * — i.e. running under WP-CLI with no resolved WordPress user.
 *
 * @return bool
 */
function fluent_abilities_is_anonymous_cli() {
	return 0 === get_current_user_id() && defined( 'WP_CLI' ) && WP_CLI;
}

/**
 * Check if a specific module is enabled via admin toggles (Security Layer 1).
 *
 * Unlike the file-load check in the main plugin (which prevents ability registration),
 * this function is called at runtime inside execute_callback to enforce toggles
 * for cross-module abilities that query multiple modules' data.
 *
 * @param string $module Module slug (e.g., 'crm', 'community').
 * @return bool True if the module is enabled.
 */
function fluent_abilities_module_enabled( $module ) {
	$enabled = fluent_abilities_get_enabled_modules();
	return in_array( $module, $enabled, true );
}

/**
 * Get the list of enabled modules, respecting multisite.
 *
 * ── Slot 5 unification ───────────────────────────────────────────────────────
 * When the merged plugin's one permission store is present
 * (mycelium_permission_store), the enabled-module set is DERIVED from that store:
 * a Fluent module is "enabled" when its module-level `read` permission is on. This
 * is the single source of truth — the standalone `fluent_abilities_enabled_modules`
 * option is no longer the toggle home on the merged plugin. Off the merged plugin
 * (standalone / unit contexts where the host service is absent) the legacy option
 * is read verbatim, so behaviour is unchanged.
 *
 * The store keys the cross-module category by its operational slug `fluent-cross`;
 * this function returns the Fluent PRODUCT module slugs (crm, community, …) that
 * callers compare against — the cross-module slug is intentionally not in the
 * returned product list.
 *
 * @return array Array of enabled module slugs.
 */
function fluent_abilities_get_enabled_modules() {
	// One-store path (merged plugin): a module is enabled when its `read` is on.
	if ( function_exists( 'mycelium_permission_store' ) ) {
		$store    = mycelium_permission_store();
		$products = array_keys( fluent_abilities_get_caps() ); // the 13 product slugs.
		$enabled  = array();
		foreach ( $products as $slug ) {
			if ( $store->can( $slug, 'read' ) ) {
				$enabled[] = $slug;
			}
		}
		return $enabled;
	}

	// Legacy path (standalone / unit): the original enabled-modules option.
	if ( is_multisite() ) {
		$enabled = get_site_option( 'fluent_abilities_enabled_modules', array() );
	} else {
		$enabled = get_option( 'fluent_abilities_enabled_modules', array() );
	}

	return is_array( $enabled ) ? $enabled : array();
}

/**
 * Validate a URL for safe server-side fetching (SSRF protection).
 *
 * Blocks private/reserved IP ranges, localhost, link-local, and non-HTTP schemes.
 * Resolves hostname to IP before validation to prevent DNS rebinding.
 *
 * @param string $url The URL to validate.
 * @return string|WP_Error Sanitized URL on success, WP_Error on failure.
 */
function fluent_abilities_validate_url( $url ) {
	$url = esc_url_raw( $url );
	if ( empty( $url ) ) {
		return new WP_Error( 'ability_invalid_input', 'Invalid or empty URL' );
	}

	// Restrict to http/https schemes.
	$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
	if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
		return new WP_Error( 'ability_invalid_input', 'Only http and https URLs are allowed' );
	}

	// Resolve hostname to IP.
	$host = wp_parse_url( $url, PHP_URL_HOST );
	if ( empty( $host ) ) {
		return new WP_Error( 'ability_invalid_input', 'URL has no host' );
	}

	$ip = gethostbyname( $host );
	if ( $ip === $host ) {
		return new WP_Error( 'ability_invalid_input', 'Could not resolve hostname' );
	}

	// Block private and reserved IP ranges.
	$blocked = array(
		'10.',                          // 10.0.0.0/8
		'172.16.', '172.17.', '172.18.', '172.19.',
		'172.20.', '172.21.', '172.22.', '172.23.',
		'172.24.', '172.25.', '172.26.', '172.27.',
		'172.28.', '172.29.', '172.30.', '172.31.', // 172.16.0.0/12
		'192.168.',                     // 192.168.0.0/16
		'127.',                         // 127.0.0.0/8 (loopback)
		'169.254.',                     // link-local
		'0.',                           // 0.0.0.0/8
	);

	foreach ( $blocked as $prefix ) {
		if ( strpos( $ip, $prefix ) === 0 ) {
			return new WP_Error( 'ability_invalid_input', 'URLs pointing to private or reserved IP ranges are not allowed' );
		}
	}

	// Also check for IPv6 loopback (unlikely from gethostbyname but defensive).
	if ( $ip === '::1' ) {
		return new WP_Error( 'ability_invalid_input', 'URLs pointing to localhost are not allowed' );
	}

	return $url;
}

/**
 * Get all available modules with their detection status.
 *
 * @return array Module info with name, class, detected, enabled.
 */
function fluent_abilities_get_module_status() {
	$modules = array(
		'crm'        => array( 'label' => 'FluentCRM',        'constant' => 'FLUENTCRM_PLUGIN_VERSION' ),
		'community'  => array( 'label' => 'Fluent Community',  'constant' => 'FLUENT_COMMUNITY_PLUGIN_VERSION' ),
		'forms'      => array( 'label' => 'Fluent Forms',      'constant' => 'FLUENTFORM_VERSION' ),
		'support'    => array( 'label' => 'Fluent Support',    'constant' => 'FLUENT_SUPPORT_VERSION' ),
		'boards'     => array( 'label' => 'Fluent Boards',     'constant' => 'FLUENT_BOARDS_PLUGIN_VERSION' ),
		'booking'    => array( 'label' => 'FluentBooking',     'constant' => 'FLUENT_BOOKING_VERSION' ),
		'smtp'       => array( 'label' => 'FluentSMTP',        'constant' => 'FLUENTMAIL_PLUGIN_VERSION' ),
		'auth'       => array( 'label' => 'FluentAuth',        'constant' => 'FLUENT_AUTH_VERSION' ),
		'snippets'   => array( 'label' => 'Fluent Snippets',   'constant' => 'FLUENT_SNIPPETS_PLUGIN_VERSION' ),
		'messaging'  => array( 'label' => 'Fluent Messaging',  'constant' => 'FLUENT_MESSAGING_CHAT_VERSION' ),
		'cart'       => array( 'label' => 'FluentCart',        'constant' => 'FLUENTCART_VERSION' ),
		'affiliate'  => array( 'label' => 'FluentAffiliate',  'constant' => 'FLUENT_AFFILIATE_VERSION' ),
		'player'     => array( 'label' => 'FluentPlayer',     'constant' => 'FLUENT_PLAYER_VERSION' ),
		'fluent'     => array( 'label' => 'Fluent (Cross-Module)', 'constant' => 'FLUENT_ABILITIES_VERSION' ),
	);

	$enabled = fluent_abilities_get_enabled_modules();

	$status = array();
	foreach ( $modules as $key => $info ) {
		$status[ $key ] = array(
			'label'    => $info['label'],
			'detected' => defined( $info['constant'] ),
			'enabled'  => in_array( $key, $enabled, true ),
		);
	}

	return $status;
}
