<?php
/**
 * Disposable HTTP contract for the packaged Mycelium OAuth server.
 *
 * This is intentionally a controlled-grant test: it writes a PKCE-bound
 * authorization code through the server store, then crosses the public HTTP
 * DCR, token, MCP, rotation, and deadline boundaries. It does not claim to
 * exercise browser login or consent; headless-consent.js owns that coverage.
 */

use WickedEvolutions\McpAdapter\Auth\OAuth\AuthorizationCodeStore;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\PolicyStore;
use WickedEvolutions\McpAdapter\Auth\OAuth\McpResourcePath;
use WickedEvolutions\McpAdapter\Auth\OAuth\ScopeRegistry;

function oauth_integration_fail( string $message ): never {
	WP_CLI::error( $message );
}

function oauth_integration_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		oauth_integration_fail( $message );
	}
}

/** @return array<string,mixed> */
function oauth_integration_json( $response, string $operation ): array {
	if ( is_wp_error( $response ) ) {
		oauth_integration_fail( $operation . ' HTTP request failed.' );
	}
	$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $decoded ) ) {
		oauth_integration_fail( $operation . ' returned malformed JSON.' );
	}
	return $decoded;
}

/** @return array{client_id:string,redirect_uri:string,code_verifier:string,resource:string,scope:string,_code:string} */
function oauth_integration_issue_controlled_grant( array $metadata, ?string $deadline ): array {
	$redirect_uri = 'http://127.0.0.1:49152/oauth-renewal-callback';
	$scope        = 'abilities:read';
	$registration = wp_remote_post(
		(string) $metadata['registration_endpoint'],
		array(
			'timeout' => 20,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode(
				array(
					'client_name'                 => 'OAuth renewal integration',
					'redirect_uris'               => array( $redirect_uri ),
					'grant_types'                 => array( 'authorization_code', 'refresh_token' ),
					'response_types'              => array( 'code' ),
					'token_endpoint_auth_method' => 'none',
					'scope'                       => $scope,
				)
			),
		)
	);
	$body = oauth_integration_json( $registration, 'Dynamic registration' );
	oauth_integration_assert( 201 === wp_remote_retrieve_response_code( $registration ), 'Dynamic registration did not return 201.' );
	oauth_integration_assert( isset( $body['client_id'] ) && is_string( $body['client_id'] ), 'Dynamic registration omitted client_id.' );

	$code_verifier  = rtrim( strtr( base64_encode( random_bytes( 48 ) ), '+/', '-_' ), '=' );
	$code_challenge = AuthorizationCodeStore::compute_challenge( $code_verifier );
	$code           = bin2hex( random_bytes( 32 ) );
	$resource       = rest_url( McpResourcePath::PATH );
	$granted_scope  = implode( ' ', ScopeRegistry::expand( array( $scope ) ) );
	$stored         = AuthorizationCodeStore::store(
		hash( 'sha256', $code ), $body['client_id'], 1, $redirect_uri,
		$granted_scope, $resource, $code_challenge, 600, 'administrator', $deadline
	);
	oauth_integration_assert( $stored, 'Controlled grant setup could not persist a code.' );

	return array(
		'client_id'     => $body['client_id'],
		'redirect_uri'  => $redirect_uri,
		'code_verifier' => $code_verifier,
		'resource'      => $resource,
		'scope'         => $granted_scope,
		'_code'         => $code,
	);
}

/** @return array<string,mixed> */
function oauth_integration_exchange( array $metadata, array $grant ): array {
	$response = wp_remote_post(
		(string) $metadata['token_endpoint'],
		array(
			'timeout' => 20,
			'body'    => array(
				'grant_type'    => 'authorization_code',
				'code'          => $grant['_code'],
				'client_id'     => $grant['client_id'],
				'redirect_uri'  => $grant['redirect_uri'],
				'code_verifier' => $grant['code_verifier'],
			),
		)
	);
	$pair = oauth_integration_json( $response, 'Authorization-code exchange' );
	oauth_integration_assert( 200 === wp_remote_retrieve_response_code( $response ), 'Authorization-code exchange did not return 200.' );
	oauth_integration_assert( isset( $pair['access_token'], $pair['refresh_token'], $pair['refresh_token_timeout'] ), 'Token response omitted required renewal fields.' );
	oauth_integration_assert( 'Bearer' === ( $pair['token_type'] ?? null ), 'Token response omitted Bearer token_type.' );
	oauth_integration_assert( $grant['scope'] === ( $pair['scope'] ?? null ), 'Token response changed the granted scope.' );
	return $pair;
}

$discovery = wp_remote_get( 'http://mycelium.test/.well-known/oauth-authorization-server', array( 'timeout' => 20 ) );
$metadata  = oauth_integration_json( $discovery, 'Authorization-server discovery' );
oauth_integration_assert( 200 === wp_remote_retrieve_response_code( $discovery ), 'Authorization-server discovery did not return 200.' );
foreach ( array( 'authorization_endpoint', 'registration_endpoint', 'token_endpoint', 'revocation_endpoint' ) as $field ) {
	oauth_integration_assert( isset( $metadata[ $field ] ) && is_string( $metadata[ $field ] ), 'Discovery omitted ' . $field . '.' );
}

// Default policy: no fixed reauthorization date means the optional field is
// absent. This validates server metadata without claiming browser consent.
update_option( PolicyStore::OPTION_RENEWAL_POLICY, array(
	'access_ttl_seconds'            => 600,
	'refresh_token_timeout_seconds' => 7200,
	'authorization_deadline_days'   => 0,
) );
$unlimited_grant = oauth_integration_issue_controlled_grant( $metadata, null );
$unlimited_pair  = oauth_integration_exchange( $metadata, $unlimited_grant );
oauth_integration_assert( ! array_key_exists( 'authorization_expires_in', $unlimited_pair ), 'Unlimited authorization unexpectedly advertised a deadline.' );
oauth_integration_assert( 7200 === ( $unlimited_pair['refresh_token_timeout'] ?? null ), 'Refresh timeout metadata did not match the configured server policy.' );

// Fixed policy: use the same UTC deadline the interactive authorize endpoint
// would capture, then prove issue and rotation keep that fixed bound.
update_option( PolicyStore::OPTION_RENEWAL_POLICY, array(
	'access_ttl_seconds'            => 600,
	'refresh_token_timeout_seconds' => 7200,
	'authorization_deadline_days'   => 1,
) );
$deadline = PolicyStore::new_authorization_deadline();
oauth_integration_assert( is_string( $deadline ) && '' !== $deadline, 'Fixed authorization policy did not create a UTC deadline.' );
$finite_grant = oauth_integration_issue_controlled_grant( $metadata, $deadline );
$finite_pair  = oauth_integration_exchange( $metadata, $finite_grant );
oauth_integration_assert( isset( $finite_pair['authorization_expires_in'] ) && $finite_pair['authorization_expires_in'] > 0, 'Finite authorization did not advertise authorization_expires_in.' );
oauth_integration_assert( $finite_pair['authorization_expires_in'] <= DAY_IN_SECONDS, 'Finite authorization metadata exceeded its configured deadline.' );

$refresh = wp_remote_post(
	(string) $metadata['token_endpoint'],
	array( 'timeout' => 20, 'body' => array(
		'grant_type' => 'refresh_token', 'refresh_token' => $finite_pair['refresh_token'], 'client_id' => $finite_grant['client_id'],
	) )
);
$rotated_pair = oauth_integration_json( $refresh, 'Refresh-token rotation' );
oauth_integration_assert( 200 === wp_remote_retrieve_response_code( $refresh ), 'Refresh-token rotation did not return 200.' );
oauth_integration_assert( isset( $rotated_pair['authorization_expires_in'], $rotated_pair['refresh_token_timeout'] ), 'Rotation omitted finite renewal metadata.' );
oauth_integration_assert( $rotated_pair['authorization_expires_in'] <= $finite_pair['authorization_expires_in'], 'Rotation extended the fixed authorization deadline.' );

// The server may have committed a rotation even when the bridge loses its
// response. An immediate repeat of the old token must return that same pair
// once, inside the server's replay-grace window, rather than invalid_grant.
$replayed = wp_remote_post(
	(string) $metadata['token_endpoint'],
	array( 'timeout' => 20, 'body' => array(
		'grant_type' => 'refresh_token', 'refresh_token' => $finite_pair['refresh_token'], 'client_id' => $finite_grant['client_id'],
	) )
);
$replayed_pair = oauth_integration_json( $replayed, 'Committed-response replay' );
oauth_integration_assert( 200 === wp_remote_retrieve_response_code( $replayed ), 'Committed-response replay did not return 200.' );
oauth_integration_assert( $rotated_pair['access_token'] === ( $replayed_pair['access_token'] ?? null ), 'Committed-response replay did not return the original rotated access token.' );
oauth_integration_assert( $rotated_pair['refresh_token'] === ( $replayed_pair['refresh_token'] ?? null ), 'Committed-response replay did not return the original rotated refresh token.' );

// Advance only disposable database state to cross the server expiry guard
// immediately. No clock change, external request, or real credential is used.
global $wpdb;
$changed = $wpdb->update(
	$wpdb->prefix . 'kl_oauth_refresh_tokens',
	array( 'authorization_expires_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ),
	array( 'token_hash' => hash( 'sha256', $rotated_pair['refresh_token'] ) ),
	array( '%s' ), array( '%s' )
);
oauth_integration_assert( 1 === $changed, 'Could not prepare the disposable expired-deadline scenario.' );
$expired = wp_remote_post(
	(string) $metadata['token_endpoint'],
	array( 'timeout' => 20, 'body' => array(
		'grant_type' => 'refresh_token', 'refresh_token' => $rotated_pair['refresh_token'], 'client_id' => $finite_grant['client_id'],
	) )
);
$expired_body = oauth_integration_json( $expired, 'Expired-deadline refresh' );
oauth_integration_assert( 400 === wp_remote_retrieve_response_code( $expired ), 'Expired fixed authorization did not reject refresh.' );
oauth_integration_assert( 'invalid_grant' === ( $expired_body['error'] ?? null ), 'Expired fixed authorization returned the wrong OAuth error.' );

WP_CLI::success( 'OAuth server contract passed: DCR, controlled PKCE grant, renewal metadata, rotation, and fixed-deadline rejection.' );
