<?php
/**
 * /oauth/authorize endpoint — Phase 3.
 *
 * Pre-WP route handler intercepted at init priority 0 by AuthorizationServer.
 * GET handles the initial OAuth request and approved return delivery.
 * POST handles consent forms and first-party Continue or Cancel decisions.
 *
 * Locked-spec compliance:
 *   - Appendix H.3.6: validate client_id + redirect_uri BEFORE the login
 *     redirect. An attacker hitting /oauth/authorize with a malformed
 *     client_id gets a 400 HTML error, NOT a redirect to wp-login.
 *   - Appendix H.3.5: state is required, ≤256 chars, round-tripped opaquely.
 *   - Appendix H.3.4 + sub-issue scope: sensitive scopes always show
 *     consent; auto-approve only when (recognized client_id + unchanged
 *     non-sensitive scopes + within consent_max_silent_days).
 *   - Appendix H.4.5: scope set re-validated server-side on POST against
 *     the rendered nonce; role switcher constrained server-side to roles
 *     the current user actually holds.
 *
 * Output rules (all responses):
 *   - Cache-Control: no-store
 *   - X-Frame-Options: DENY (consent screen is server-rendered, no JS, no iframes)
 *   - No CORS — consent is operator-facing, never cross-origin
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter\Auth\OAuth\Endpoints
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth\Endpoints;

use function WickedEvolutions\McpAdapter\Auth\OAuth\oauth_client_ip;
use function WickedEvolutions\McpAdapter\Auth\OAuth\oauth_log_boundary;
use WickedEvolutions\McpAdapter\Auth\OAuth\AuthorizationCodeStore;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\AuthorizeRequestValidator;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\AuthorizeValidationResult;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\ConsentDecision;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\ConsentDecisionEvaluator;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\ConsentScreenRenderer;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\ConsentReturn;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\ConsentReturnScreen;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\LastConsentLookup;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\PolicyStore;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\PriorGrantLookup;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\RenderedScopeNonce;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\RoleSelector;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\SilentAuthorizationRole;
use WickedEvolutions\McpAdapter\Auth\OAuth\DiscoveryEndpoints;
use WickedEvolutions\McpAdapter\Auth\OAuth\McpResourcePath;

/**
 * Top-level dispatcher for /oauth/authorize. Pre-WP — exits with `never`.
 */
final class AuthorizeEndpoint {

	/** Lifetime of an issued authorization code (seconds). */
	private const CODE_TTL = 600;

	/**
	 * Dispatch by request method.
	 *
	 * @param string|null $path_prefix Path-style multisite prefix extracted by
	 *                                 the pre-WP interceptor (e.g. '/sub2');
	 *                                 null for single-site or subdomain-style
	 *                                 multisite. Threaded through self-post,
	 *                                 login-redirect, and resource-indicator
	 *                                 URLs so they match the URL the client
	 *                                 followed from discovery metadata.
	 */
	public static function dispatch( ?string $path_prefix = null ): never {
		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) );
		match ( $method ) {
			'GET'  => self::handle_get( $_GET, $path_prefix ),
			'POST' => self::handle_post( $_POST, $path_prefix ),
			default => self::reject_method(),
		};
	}

	/** Reject any non-GET / non-POST method per OAuth 2.1. */
	private static function reject_method(): never {
		status_header( 405 );
		header( 'Allow: GET, POST' );
		header( 'Cache-Control: no-store' );
		exit;
	}

	// ─── GET /oauth/authorize ────────────────────────────────────────────────────

	/**
	 * GET handler — validates per H.3.6, then dispatches to login redirect,
	 * auto-approve, or consent screen.
	 *
	 * @param array       $params      Raw query string.
	 * @param string|null $path_prefix Path-style multisite prefix; see dispatch().
	 */
	public static function handle_get( array $params, ?string $path_prefix = null ): never {
		if ( array_key_exists( ConsentReturn::SELECTOR_FIELD, $params ) ) {
			self::handle_return( $params, $path_prefix, true );
		}

		$resource_indicator = self::resource_indicator( $path_prefix );
		$validation         = AuthorizeRequestValidator::validate( $params, $resource_indicator );

		if ( $validation->is_pre_redirect_error() ) {
			\oauth_log_boundary( 'boundary.oauth_authorize_error', array(
				'ip'         => \oauth_client_ip(),
				'reason'     => 'pre_redirect_validation_failed',
				'error_code' => $validation->error_code,
			) );
			ConsentScreenRenderer::render_error(
				__( 'Authorization request invalid', 'mcp-adapter' ),
				$validation->error_description
			);
		}

		if ( $validation->is_redirectable_error() ) {
			\oauth_log_boundary( 'boundary.oauth_authorize_error', array(
				'client_id'  => (string) $validation->client->client_id,
				'reason'     => 'redirectable_validation_failed',
				'error_code' => $validation->error_code,
			) );
			self::redirect_with_error( $validation->redirect_uri, $validation->error_code, $validation->error_description, $validation->state );
		}

		// Validation passed. From here, the request can be redirected to wp-login safely
		// (the redirect_uri itself is now known good — H.3.6 line 7 reached).
		if ( ! is_user_logged_in() ) {
			self::redirect_to_login( $path_prefix );
		}

		$user_id = (int) get_current_user_id();
		$now     = time();

		$prior_grant       = PriorGrantLookup::grant_for( (string) $validation->client->client_id, $user_id );
		$prior_scopes      = $prior_grant['scopes'] ?? array();
		$last_interactive  = LastConsentLookup::timestamp_for( (string) $validation->client->client_id, $user_id );
		$silent_cap_days   = PolicyStore::consent_max_silent_days();

		$decision = ConsentDecisionEvaluator::evaluate(
			$validation->requested_scopes,
			$prior_scopes,
			$last_interactive,
			$now,
			$silent_cap_days
		);

		if ( $decision->is_auto_approve() ) {
			$prior_role = SilentAuthorizationRole::resolve( $prior_grant, RoleSelector::roles_for_user_id( $user_id ) );
			$deadline_evidence = PriorGrantLookup::deadline_evidence_for_silent( (string) $validation->client->client_id, $user_id );
			if ( null !== $prior_role && null !== $deadline_evidence ) {
				self::mint_code_and_redirect( $validation, $decision, $user_id, /* interactive */ false, null, $prior_role, $deadline_evidence['deadline'] );
			}

			// A legacy/empty role or a role the user no longer holds cannot prove
			// the prior capability downgrade. Require a fresh interactive choice.
			$decision = new ConsentDecision(
				ConsentDecision::RENDER_FULL,
				$decision->requested,
				$decision->previously,
				$decision->newly_added,
				$decision->sensitive,
				'selected_role_reconfirmation_required'
			);
		}

		// Render full or incremental consent.
		self::render_consent( $validation, $decision, $user_id, $last_interactive, $path_prefix );
	}

	/**
	 * Issue a code, log the appropriate boundary event, and 302 to redirect_uri.
	 *
	 * @param bool $interactive True when interactive consent has reached successful code issuance.
	 */
	private static function mint_code_and_redirect(
		AuthorizeValidationResult $validation,
		ConsentDecision $decision,
		int $user_id,
		bool $interactive,
		?array $effective_scopes = null,
		string $selected_role = '',
		?string $authorization_expires_at = null
	): never {
		$client_id = (string) $validation->client->client_id;
		$scopes    = $effective_scopes ?? $decision->requested;
		$scope_str = implode( ' ', $scopes );

		$plaintext_code = bin2hex( random_bytes( 32 ) );
		$stored         = AuthorizationCodeStore::store(
			hash( 'sha256', $plaintext_code ),
			$client_id,
			$user_id,
			$validation->redirect_uri,
			$scope_str,
			$validation->resource,
			$validation->code_challenge,
			self::CODE_TTL,
			$selected_role,
			$authorization_expires_at
		);

		// M-9: do not redirect with a code the bridge can't redeem. The store
		// already emitted boundary.oauth_code_insert_failed; we surface a
		// server_error to the bridge instead of leaving it to fail at /token
		// with invalid_grant and no log correlation.
		if ( false === $stored ) {
			self::redirect_with_error(
				$validation->redirect_uri,
				'server_error',
				'The authorization server failed to store the authorization code.',
				$validation->state
			);
		}

		if ( $interactive ) {
			LastConsentLookup::record( $client_id, $user_id, time() );
			\oauth_log_boundary( 'boundary.oauth_authorization_granted', array(
				'client_id' => $client_id,
				'user_id'   => $user_id,
			) );
		} else {
			\oauth_log_boundary( 'boundary.oauth_authorization_auto_approved', array(
				'client_id' => $client_id,
				'user_id'   => $user_id,
			) );
		}

		self::redirect_with_code( $validation->redirect_uri, $plaintext_code, $validation->state );
	}

	/** Render full or incremental consent screen. */
	private static function render_consent(
		AuthorizeValidationResult $validation,
		ConsentDecision $decision,
		int $user_id,
		?int $last_interactive_unix,
		?string $path_prefix = null,
		?string $selected_role = null
	): never {
		$client = $validation->client;
		$user   = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : null;

		$user_login   = $user && isset( $user->user_login )   ? (string) $user->user_login   : (string) $user_id;
		$user_display = $user && isset( $user->display_name ) ? (string) $user->display_name : $user_login;

		$available_roles = RoleSelector::roles_for_user_id( $user_id );

		$action_url = self::self_url( $path_prefix );

		ConsentScreenRenderer::render( array(
			'client_id'                  => (string) $client->client_id,
			'client_name'                => (string) ( $client->client_name ?? '' ),
			'redirect_uri'               => $validation->redirect_uri,
			'scope'                      => implode( ' ', $decision->requested ),
			'state'                      => $validation->state,
			'code_challenge'             => $validation->code_challenge,
			'code_challenge_method'      => 'S256',
			'response_type'              => 'code',
			'resource'                   => $validation->resource,
			'user_id'                    => $user_id,
			'user_login'                 => $user_login,
			'user_display'               => $user_display,
			'available_roles'            => $available_roles,
			'selected_role'              => $selected_role ?? ( 1 === count( $available_roles ) ? (string) $available_roles[0] : null ),
			'decision'                   => $decision,
			'previously_granted_at_unix' => $last_interactive_unix,
			'action_url'                 => $action_url,
		) );
	}

	// ─── POST /oauth/authorize ───────────────────────────────────────────────────

	/**
	 * POST handler — operator submitted the consent form.
	 *
	 * Re-validates query parameters from the POST body (defense-in-depth: never
	 * trust that the GET-validated values survived an attacker-controlled DOM).
	 * Re-checks scope subset against the server-issued nonce (H.4.5).
	 * Re-checks role membership against the user's actual roles (H.4.5).
	 *
	 * @param array       $params      Raw $_POST.
	 * @param string|null $path_prefix Path-style multisite prefix; see dispatch().
	 */
	public static function handle_post( array $params, ?string $path_prefix = null ): never {
		if ( array_key_exists( ConsentReturn::SELECTOR_FIELD, $params ) ) {
			self::handle_return( $params, $path_prefix, false );
		}

		// Operator must be logged in to post the consent form.
		if ( ! is_user_logged_in() ) {
			self::redirect_to_login( $path_prefix );
		}

		$resource_indicator = self::resource_indicator( $path_prefix );
		$validation         = AuthorizeRequestValidator::validate( $params, $resource_indicator );

		if ( $validation->is_pre_redirect_error() ) {
			ConsentScreenRenderer::render_error(
				__( 'Authorization request invalid', 'mcp-adapter' ),
				$validation->error_description
			);
		}
		if ( $validation->is_redirectable_error() ) {
			// HTTPS forms never leave the site directly. A request that fails
			// validation before consent cannot authorize an off-site handoff.
			if ( null === ConsentScreenRenderer::loopback_callback_origin( $validation->redirect_uri ) ) {
				ConsentReturnScreen::render_status(
					__( 'Connection request changed', 'mcp-adapter' ),
					__( 'The submitted request is no longer valid. Start a new connection attempt in your app.', 'mcp-adapter' )
				);
			}
			self::redirect_with_error( $validation->redirect_uri, $validation->error_code, $validation->error_description, $validation->state );
		}

		$user_id = (int) get_current_user_id();
		$client  = $validation->client;
		$loopback = null !== ConsentScreenRenderer::loopback_callback_origin( $validation->redirect_uri );

		$decision_field = (string) ( $params[ ConsentScreenRenderer::DECISION_FIELD ] ?? '' );
		if ( ! in_array( $decision_field, array( ConsentScreenRenderer::DECISION_AUTHORIZE, ConsentScreenRenderer::DECISION_DENY ), true ) ) {
			ConsentScreenRenderer::render_error(
				__( 'Consent form invalid', 'mcp-adapter' ),
				__( 'No decision was submitted.', 'mcp-adapter' )
			);
		}

		// === H.4.5: redeem the rendered-scope nonce. ===
		$nonce_value = (string) ( $params[ ConsentScreenRenderer::NONCE_FIELD ] ?? '' );
		$payload     = RenderedScopeNonce::redeem( $nonce_value );
		if ( null === $payload ) {
			ConsentScreenRenderer::render_error(
				__( 'Consent form unavailable', 'mcp-adapter' ),
				__( 'This form may have expired or already been submitted. Start a new connection attempt in your client.', 'mcp-adapter' )
			);
		}

		// === H.4.5: scope set re-validation against the server-issued nonce. ===
		$submitted_scopes = self::submitted_scopes( $params );
		if ( ! RenderedScopeNonce::submitted_subset_is_valid(
			$payload,
			$user_id,
			(string) $client->client_id,
			$validation->redirect_uri,
			$validation->state,
			$submitted_scopes,
			$validation->code_challenge,
			(string) ( $params['code_challenge_method'] ?? '' ),
			$validation->resource,
			(string) ( $params['response_type'] ?? '' )
		) ) {
			\oauth_log_boundary( 'boundary.oauth_authorize_error', array(
				'client_id' => (string) $client->client_id,
				'user_id'   => $user_id,
				'reason'    => 'scope_subset_violation',
			) );
			ConsentScreenRenderer::render_error(
				__( 'Consent form tampering detected', 'mcp-adapter' ),
				__( 'The submitted permissions do not match what was rendered. Please restart the authorization flow.', 'mcp-adapter' )
			);
		}

		if ( ConsentScreenRenderer::DECISION_DENY === $decision_field ) {
			if ( ! $loopback ) {
				self::begin_return( $validation, $user_id, $decision_field, array(), '', null, $path_prefix );
			}
			\oauth_log_boundary( 'boundary.oauth_authorization_denied', array(
				'client_id' => (string) $client->client_id,
				'user_id'   => $user_id,
				'reason'    => 'operator_denied',
			) );
			self::redirect_with_error( $validation->redirect_uri, 'access_denied', 'The operator declined to grant access.', $validation->state );
		}

		// === H.4.5: role switcher must be a role the user currently holds. ===
		$submitted_role  = (string) ( $params[ ConsentScreenRenderer::ROLE_FIELD ] ?? '' );
		$available_roles = RoleSelector::roles_for_user_id( $user_id );
		if ( '' === $submitted_role || ! RoleSelector::user_holds_role( $user_id, $submitted_role ) ) {
			\oauth_log_boundary( 'boundary.oauth_authorize_error', array(
				'client_id' => (string) $client->client_id,
				'user_id'   => $user_id,
				'reason'    => 'role_escalation_attempt',
			) );
			ConsentScreenRenderer::render_error(
				__( 'Role selection invalid', 'mcp-adapter' ),
				__( 'You may only authorize the bridge as a role you already hold.', 'mcp-adapter' )
			);
		}

		if ( RenderedScopeNonce::requires_role_confirmation( $payload ) ) {
			$prior_scopes = PriorGrantLookup::scopes_for( (string) $client->client_id, $user_id );
			$confirmation = new ConsentDecision(
				ConsentDecision::RENDER_FULL,
				$submitted_scopes,
				array_values( array_intersect( $submitted_scopes, $prior_scopes ) ),
				array_values( array_diff( $submitted_scopes, $prior_scopes ) ),
				array(),
				'selected_role_confirmation'
			);
			self::render_consent( $validation, $confirmation, $user_id, LastConsentLookup::timestamp_for( (string) $client->client_id, $user_id ), $path_prefix, $submitted_role );
		}

		if ( ! RenderedScopeNonce::submitted_role_is_valid( $payload, $submitted_role ) ) {
			\oauth_log_boundary( 'boundary.oauth_authorize_error', array(
				'client_id' => (string) $client->client_id,
				'user_id'   => $user_id,
				'reason'    => 'bound_role_mismatch',
			) );
			ConsentScreenRenderer::render_error(
				__( 'Consent form tampering detected', 'mcp-adapter' ),
				__( 'The submitted role does not match the confirmed role. Please restart the authorization flow.', 'mcp-adapter' )
			);
		}

		$deadline = PolicyStore::new_authorization_deadline();
		if ( ! $loopback ) {
			self::begin_return( $validation, $user_id, $decision_field, $submitted_scopes, $submitted_role, $deadline, $path_prefix );
		}

		// All gates passed. Submitted scope set may be narrower than rendered.
		// We mint with *the submitted set*, not the originally-requested set.
		// We also persist the *submitted role* (#88): only minted on this
		// interactive-consent path, so the operator's deliberate role choice
		// rides the auth-code → token chain to bearer-auth time.
		// Silent authorization preserves the latest proven selected role; this
		// branch handles only a role that was bound into the final consent nonce.
		$decision = new ConsentDecision(
			ConsentDecision::RENDER_FULL,
			$validation->requested_scopes,
			$submitted_scopes,
			array(),
			array(),
			''
		);
		self::mint_code_and_redirect(
			$validation,
			$decision,
			$user_id,
			/* interactive */ true,
			$submitted_scopes,
			$submitted_role,
			$deadline
		);
	}


	/** Seal the validated consent for a separate, first-party handoff. */
	private static function begin_return(
		AuthorizeValidationResult $validation,
		int $user_id,
		string $decision,
		array $scopes,
		string $role,
		?string $deadline,
		?string $path_prefix
	): never {
		$origin = ConsentScreenRenderer::callback_origin( $validation->redirect_uri );
		$registered_at = $validation->client->registered_at ?? null;
		if ( null === $origin || ! str_starts_with( $origin, 'https://' ) || ! is_string( $registered_at ) || '' === $registered_at ) {
			self::return_unavailable();
		}

		$payload = array(
			'request' => array(
				'client_id'             => (string) $validation->client->client_id,
				'redirect_uri'          => $validation->redirect_uri,
				'scope'                 => implode( ' ', $validation->requested_scopes ),
				'state'                 => $validation->state,
				'code_challenge'        => $validation->code_challenge,
				'code_challenge_method' => 'S256',
				'resource'              => $validation->resource,
				'response_type'         => 'code',
			),
			'registered_at' => $registered_at,
			'registration_uris' => (string) $validation->client->redirect_uris,
			'decision'      => $decision,
			'scopes'        => $scopes,
			'role'          => $role,
			'deadline'      => $deadline,
		);

		$action_url = self::return_path( $path_prefix );
		$selector = ConsentReturn::issue(
			ConsentReturn::INTENT,
			$payload,
			$user_id,
			DiscoveryEndpoints::issuer( $path_prefix ),
			$validation->resource
		);

		if ( null === $selector ) {
			self::return_unavailable();
		}

		ConsentReturnScreen::render_intent( $origin, $action_url, $selector, ConsentScreenRenderer::DECISION_DENY === $decision );
	}

	/** Consume a first-party POST intent or the resulting fresh GET delivery. */
	private static function handle_return( array $params, ?string $path_prefix, bool $delivery ): never {
		header( 'Referrer-Policy: no-referrer' );
		$selector = $params[ ConsentReturn::SELECTOR_FIELD ] ?? null;
		$action   = $params[ ConsentReturn::ACTION_FIELD ] ?? null;
		if ( ! ConsentReturn::is_first_party_navigation( $_SERVER, $delivery ? 'GET' : 'POST' )
			|| ! is_string( $selector )
			|| count( $params ) !== ( $delivery ? 1 : 2 )
			|| ( ! $delivery && ! in_array( $action, array( ConsentReturn::ACTION_CONTINUE, ConsentReturn::ACTION_CANCEL ), true ) )
			|| ! is_user_logged_in() ) {
			self::return_unavailable();
		}

		$user_id = (int) get_current_user_id();
		$issuer  = DiscoveryEndpoints::issuer( $path_prefix );
		$resource = self::resource_indicator( $path_prefix );
		$phase   = $delivery ? ConsentReturn::DELIVERY : ConsentReturn::INTENT;
		$payload = ConsentReturn::redeem( $phase, $selector, $user_id, $issuer, $resource );
		if ( null === $payload || $payload['expires_at'] <= time() ) {
			self::return_unavailable();
		}

		if ( ! $delivery ) {
			if ( ConsentReturn::ACTION_CANCEL === $action ) {
				ConsentReturnScreen::render_status(
					__( 'Connection cancelled', 'mcp-adapter' ),
					__( 'No new access was granted. You can close this page.', 'mcp-adapter' ),
					200
				);
			}

			$path = self::return_path( $path_prefix );
			$delivery_selector = ConsentReturn::issue( ConsentReturn::DELIVERY, $payload, $user_id, $issuer, $resource );
			if ( null === $delivery_selector ) {
				self::return_unavailable();
			}
			ConsentReturnScreen::render_delivery( $path . '?' . ConsentReturn::SELECTOR_FIELD . '=' . $delivery_selector );
		}

		self::deliver_return( $payload, $user_id, $resource );
	}

	/** Recheck the sealed snapshot against current authority before returning to the client. */
	private static function deliver_return( array $payload, int $user_id, string $resource ): never {
		$validation = AuthorizeRequestValidator::validate( $payload['request'], $resource );
		if ( ! $validation->is_ok()
			|| ! hash_equals( $payload['request']['client_id'], (string) $validation->client->client_id )
			|| ! hash_equals( $payload['registered_at'], (string) ( $validation->client->registered_at ?? '' ) )
			|| ! hash_equals( $payload['registration_uris'], (string) $validation->client->redirect_uris )
			|| ! hash_equals( $payload['request']['redirect_uri'], $validation->redirect_uri )
			|| $payload['expires_at'] <= time() ) {
			self::return_unavailable();
		}

		$client_id = (string) $validation->client->client_id;
		if ( ConsentScreenRenderer::DECISION_DENY === $payload['decision'] ) {
			\oauth_log_boundary( 'boundary.oauth_authorization_denied', array(
				'client_id' => $client_id,
				'user_id'   => $user_id,
				'reason'    => 'operator_denied',
			) );
			self::redirect_with_error( $validation->redirect_uri, 'access_denied', 'The operator declined to grant access.', $validation->state );
		}

		if ( ConsentScreenRenderer::DECISION_AUTHORIZE !== $payload['decision']
			|| ! RoleSelector::user_holds_role( $user_id, $payload['role'] )
			|| array_diff( $payload['scopes'], $validation->requested_scopes ) ) {
			self::return_unavailable();
		}

		$deadline = $payload['deadline'];
		$current_deadline = PolicyStore::new_authorization_deadline();
		if ( null !== $current_deadline && ( null === $deadline || $current_deadline < $deadline ) ) {
			$deadline = $current_deadline;
		}
		if ( ( null !== $deadline && $deadline <= gmdate( 'Y-m-d H:i:s' ) ) || $payload['expires_at'] <= time() ) {
			self::return_unavailable();
		}

		$decision = new ConsentDecision( ConsentDecision::RENDER_FULL, $validation->requested_scopes, $payload['scopes'], array(), array(), '' );
		self::mint_code_and_redirect( $validation, $decision, $user_id, true, $payload['scopes'], $payload['role'], $deadline );
	}

	/** Keep handoff navigation on the current origin and retain the path-style subsite. */
	private static function return_path( ?string $path_prefix ): string {
		$path = parse_url( self::self_url( $path_prefix ), PHP_URL_PATH );
		if ( ! is_string( $path ) || ! str_starts_with( $path, '/' ) || str_starts_with( $path, '//' )
			|| str_contains( $path, '\\' ) || preg_match( '/[\x00-\x20\x7f]/', $path ) ) {
			self::return_unavailable();
		}
		return $path;
	}

	private static function return_unavailable(): never {
		ConsentReturnScreen::render_status(
			__( 'Connection could not continue', 'mcp-adapter' ),
			__( 'This step may have expired, already been used, or been blocked by the browser. Start a new connection attempt in your app.', 'mcp-adapter' )
		);
	}

	/**
	 * Extract the submitted scope[] checkbox values, deduplicated, all strings.
	 *
	 * @param array $params $_POST
	 * @return string[]
	 */
	private static function submitted_scopes( array $params ): array {
		$raw = $params[ ConsentScreenRenderer::SCOPE_FIELD ] ?? array();
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $value ) {
			if ( is_string( $value ) && '' !== $value ) {
				$out[] = $value;
			}
		}
		return array_values( array_unique( $out ) );
	}

	// ─── Redirect helpers ────────────────────────────────────────────────────────

	/** Redirect to wp-login.php with `redirect_to` set back to this exact authorize URL (H.3.6 same-origin note). */
	private static function redirect_to_login( ?string $path_prefix = null ): never {
		$self = self::self_url( $path_prefix ) . ( isset( $_SERVER['QUERY_STRING'] ) && '' !== (string) $_SERVER['QUERY_STRING']
			? '?' . (string) $_SERVER['QUERY_STRING']
			: '' );
		$login_url = function_exists( 'wp_login_url' )
			? wp_login_url( $self )
			: ( DiscoveryEndpoints::issuer( $path_prefix ) . '/wp-login.php?redirect_to=' . rawurlencode( $self ) );

		status_header( 302 );
		header( 'Location: ' . $login_url );
		header( 'Cache-Control: no-store' );
		exit;
	}

	/**
	 * Redirect with `code` + `state` to a known-good redirect_uri.
	 * Uses raw header() — wp_redirect adds defaults that don't suit a 302
	 * back to a loopback bridge.
	 */
	private static function redirect_with_code( string $redirect_uri, string $code, string $state ): never {
		$separator = ( str_contains( $redirect_uri, '?' ) ) ? '&' : '?';
		$location  = $redirect_uri
			. $separator . 'code=' . rawurlencode( $code )
			. '&state=' . rawurlencode( $state );

		status_header( 302 );
		header( 'Location: ' . $location );
		header( 'Cache-Control: no-store' );
		exit;
	}

	/**
	 * Redirect with `error=...&error_description=...&state=...` to a known-good redirect_uri.
	 * Per OAuth 2.1 §10.7, only used when redirect_uri itself has been validated.
	 */
	private static function redirect_with_error( string $redirect_uri, string $error_code, string $description, string $state ): never {
		$separator = ( str_contains( $redirect_uri, '?' ) ) ? '&' : '?';
		$location  = $redirect_uri
			. $separator . 'error=' . rawurlencode( $error_code )
			. '&error_description=' . rawurlencode( $description )
			. ( '' !== $state ? '&state=' . rawurlencode( $state ) : '' );

		status_header( 302 );
		header( 'Location: ' . $location );
		header( 'Cache-Control: no-store' );
		exit;
	}

	/**
	 * The canonical /oauth/authorize URL on this site, for self-posting + redirect_to.
	 *
	 * Path-style multisite: when the request arrived at /<prefix>/oauth/authorize,
	 * the self-post URL must include the same prefix so the consent form posts
	 * back to the same subsite-scoped URL the client followed from discovery.
	 */
	private static function self_url( ?string $path_prefix = null ): string {
		return DiscoveryEndpoints::issuer( $path_prefix ) . '/oauth/authorize';
	}

	/**
	 * This site's resource indicator URL (mirrors AuthorizationServer::authenticate_bearer's binding).
	 *
	 * Path-style multisite: rest_url() runs pre-WP and may not yet have resolved
	 * the subsite from the request path, so it can return the network-root URL
	 * even when the request is for a path-style subsite. When a prefix is
	 * supplied, build the resource URL explicitly via DiscoveryEndpoints so it
	 * matches what the subsite's discovery metadata advertised.
	 */
	private static function resource_indicator( ?string $path_prefix = null ): string {
		if ( null !== $path_prefix && '' !== $path_prefix ) {
			return DiscoveryEndpoints::resource_url( $path_prefix );
		}
		return function_exists( 'rest_url' )
			? rest_url( McpResourcePath::PATH )
			: DiscoveryEndpoints::resource_url();
	}
}
