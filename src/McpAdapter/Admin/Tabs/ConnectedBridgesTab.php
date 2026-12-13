<?php
/**
 * Connected Bridges admin tab — Phase 3.
 *
 * Lists OAuth-registered bridges, their authorized user, granted scopes,
 * last use / expiry, and last interactive consent age (Appendix H.2.4).
 * Shows the H.2.6 Authorization-header diagnostic. Renders a recent OAuth
 * audit slice so the operator can verify activity at a glance.
 *
 * Revoke uses {@see ClientRegistry::revoke()} which already does the
 * cascade-revoke transaction Phase 1 shipped — propagation is zero-delay
 * because token lookups (per H.1.2 / H.2.7) bypass the object cache.
 *
 * The diagnostic seam (`mcp_adapter_bridges_authorization_header_status`)
 * shipped in Phase 2 is preserved unchanged — Phase 3 just provides a
 * data source via {@see AuthHeaderProbe}.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Admin\Tabs;

// oauth_log_boundary lives in the global namespace (src/Auth/OAuth/helpers.php).
use WickedEvolutions\McpAdapter\Admin\AdapterAdminPage;
use WickedEvolutions\McpAdapter\Admin\Bridges\BoundaryAuditBuffer;
use WickedEvolutions\McpAdapter\Admin\Bridges\BridgeRowProjector;
use WickedEvolutions\McpAdapter\Auth\OAuth\ClientRegistry;
use WickedEvolutions\McpAdapter\Auth\OAuth\OAuthStorageException;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\ConsentCallbackAllowance;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\LastConsentLookup;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\PolicyStore;
use WickedEvolutions\McpAdapter\Auth\OAuth\ScopeRegistry;

/**
 * Renders the Connected Bridges tab and handles its form actions.
 */
final class ConnectedBridgesTab {

	/** Same-request feedback for the small policy form; no credentials or values are retained. */
	private static string $policy_notice = '';

	/** Same-request feedback for the callback control. */
	private static string $callback_notice = '';

	/** Filter hook reserved for the H.2.6 Authorization-header diagnostic. */
	public const DIAGNOSTIC_FILTER = 'mcp_adapter_bridges_authorization_header_status';

	/** POST field marking a bridges-tab action submission. */
	public const ACTION_FIELD = 'mcp_bridges_action';

	/** Nonce action / field. */
	public const NONCE_ACTION = 'mcp_bridges_action';
	public const NONCE_FIELD  = 'mcp_bridges_nonce';

	/** Action values. */
	public const ACTION_REVOKE = 'revoke';
	public const ACTION_SAVE_POLICY = 'save_renewal_policy';
	public const ACTION_SAVE_CALLBACK = 'save_consent_callback_allowance';
	public const ACTION_REMOVE_CALLBACK = 'remove_consent_callback_allowance';

	private const CALLBACK_NONCE = 'mcp_bridges_callback_nonce';

	/**
	 * Render the tab body.
	 */
	public static function render(): void {
		// Operator may have just performed a revoke — surface the result.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flash query arg
		$flash = isset( $_GET['mcp_bridges_flash'] ) ? sanitize_key( wp_unslash( (string) $_GET['mcp_bridges_flash'] ) ) : '';
		if ( '' !== $flash ) {
			self::render_flash( $flash );
		}

		$clients = ClientRegistry::list_active( 100, 0 );
		$view = isset( $_GET['connections_view'] ) ? sanitize_key( wp_unslash( (string) $_GET['connections_view'] ) ) : 'clients';
		if ( ! in_array( $view, array( 'clients', 'activity', 'diagnostics' ), true ) ) {
			$view = 'clients';
		}
		$headings = array( 'clients' => __( 'AI Connections', 'mcp-adapter' ), 'activity' => __( 'Connection activity', 'mcp-adapter' ), 'diagnostics' => __( 'Diagnostics', 'mcp-adapter' ) );
		$subtitles = array( 'clients' => __( 'See the registered AI clients and the limited authorization evidence available for each.', 'mcp-adapter' ), 'activity' => __( 'Recent retained OAuth boundary events. This is not a complete audit history.', 'mcp-adapter' ), 'diagnostics' => __( 'Passive observations of how MCP authorization reaches this site.', 'mcp-adapter' ) );
		echo '<header class="wp-mcp-adapter-page-heading"><h1>' . esc_html( $headings[ $view ] ?? $headings['clients'] ) . '</h1><p>' . esc_html( $subtitles[ $view ] ?? $subtitles['clients'] ) . '</p></header>';
		if ( 'clients' === $view ) {
			self::render_renewal_policy();
		}

		if ( 'clients' === $view && empty( $clients ) ) {
			?>
			<p><?php esc_html_e( 'No registered clients are currently active.', 'mcp-adapter' ); ?></p>

			<div class="wp-mcp-adapter-empty-state">
				<p class="wp-mcp-adapter-empty-state-title"><?php esc_html_e( 'No bridges yet', 'mcp-adapter' ); ?></p>
				<p>
					<?php esc_html_e( 'A registration is not proof that authorization completed. When a client has a non-revoked latest token, this page shows only a limited summary of it.', 'mcp-adapter' ); ?>
				</p>
			</div>
			<?php
		} elseif ( 'clients' === $view ) {
			$selected_id = isset( $_GET['mcp_client'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['mcp_client'] ) ) : '';
			$selected_client = null;
			if ( '' !== $selected_id ) {
				foreach ( $clients as $client ) {
					if ( hash_equals( (string) $client->client_id, $selected_id ) ) {
						$selected_client = $client;
						break;
					}
				}
			}
			echo '<div class="wp-mcp-connection-layout' . ( null !== $selected_client ? ' has-inspector' : '' ) . '">';
			self::render_table( $clients );
			if ( null !== $selected_client ) {
				self::render_client_inspector( $selected_client );
			}
			echo '</div>';
		}

		if ( 'activity' === $view ) {
			self::render_audit_slice();
		} elseif ( 'diagnostics' === $view ) {
			self::render_authorization_header_diagnostic();
		}
	}

	/**
	 * Render the bridges table.
	 *
	 * @param object[] $clients
	 */
	private static function render_table( array $clients ): void {
		$silent_cap = PolicyStore::consent_max_silent_days();
		$now        = time();
		$revoke_url = AdapterAdminPage::tab_url( AdapterAdminPage::TAB_BRIDGES );
		$show_fingerprints = ! is_network_admin() && current_user_can( 'manage_options' );
		?>
		<table class="widefat striped wp-mcp-adapter-table wp-mcp-bridges-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Client', 'mcp-adapter' ); ?></th>
					<th><?php esc_html_e( 'Authorization', 'mcp-adapter' ); ?></th>
					<th><?php esc_html_e( 'Last used', 'mcp-adapter' ); ?></th>
					<th><?php esc_html_e( 'State', 'mcp-adapter' ); ?></th>
					<th class="wp-mcp-adapter-col-action"><?php esc_html_e( 'Action', 'mcp-adapter' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $clients as $client ) :
				$latest_token = self::latest_token_for( (string) $client->client_id );
				$last_consent = LastConsentLookup::timestamp_for( (string) $client->client_id, (int) ( $latest_token->user_id ?? 0 ) );
				$row          = BridgeRowProjector::project( $client, $latest_token, $last_consent, $now, $silent_cap );
				$user_login   = self::user_login( $row['user_id'] );
				?>
				<tr>
					<td>
						<a class="wp-mcp-adapter-inspect-link" data-mcp-inspect-client="<?php echo esc_attr( $row['client_id'] ); ?>" href="<?php echo esc_url( AdapterAdminPage::tab_url( AdapterAdminPage::TAB_BRIDGES, array( 'connections_view' => 'clients', 'mcp_client' => $row['client_id'] ) ) ); ?>"><strong><?php echo esc_html( '' !== $row['client_name'] ? $row['client_name'] : __( 'Unnamed client', 'mcp-adapter' ) ); ?></strong></a>
						<?php if ( '' !== $row['software'] ) : ?>
							<br><span class="wp-mcp-adapter-hint"><?php echo esc_html( $row['software'] ); ?></span>
						<?php endif; ?>
						<?php if ( $show_fingerprints ) : ?>
							<?php foreach ( array_keys( self::callback_bindings( $client ) ) as $binding ) : ?>
								<br><span class="screen-reader-text"><?php esc_html_e( 'Registration fingerprint', 'mcp-adapter' ); ?></span>
								<code><?php echo esc_html( ConsentCallbackAllowance::fingerprint( $binding ) ); ?></code>
							<?php endforeach; ?>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( $row['user_id'] > 0 ) : ?>
							<strong><?php echo esc_html( '' !== $user_login ? $user_login : '#' . $row['user_id'] ); ?></strong><br>
							<span class="wp-mcp-adapter-hint"><?php esc_html_e( 'Latest non-revoked token only', 'mcp-adapter' ); ?></span>
						<?php else : ?>
							<span class="wp-mcp-adapter-badge wp-mcp-adapter-badge--muted"><?php esc_html_e( 'Registered', 'mcp-adapter' ); ?></span><br><span class="wp-mcp-adapter-hint"><?php esc_html_e( 'No latest token summary', 'mcp-adapter' ); ?></span>
						<?php endif; ?>
						<details class="wp-mcp-bridges-scope-summary"><summary><?php esc_html_e( 'Requested / latest granted scopes', 'mcp-adapter' ); ?></summary><p><strong><?php esc_html_e( 'Requested:', 'mcp-adapter' ); ?></strong> <?php if ( empty( $row['requested_scopes'] ) ) : ?>&mdash;<?php else : foreach ( $row['requested_scopes'] as $scope ) : self::render_scope( $scope ); endforeach; endif; ?></p><p><strong><?php esc_html_e( 'Latest non-revoked token:', 'mcp-adapter' ); ?></strong> <?php if ( empty( $row['scopes'] ) ) : ?>&mdash;<?php else : foreach ( $row['scopes'] as $scope ) : self::render_scope( $scope ); endforeach; endif; ?></p></details>
					</td>
					<td><?php echo esc_html( self::format_datetime( $row['last_used_at'] ) ); ?></td>
					<td>
						<?php $state = $row['latest_token_state']; ?><span class="wp-mcp-adapter-badge wp-mcp-adapter-badge--<?php echo esc_attr( 'nonrevoked' === $state ? 'allowed' : ( 'expired' === $state ? 'warning' : 'muted' ) ); ?>"><?php echo esc_html( 'nonrevoked' === $state ? __( 'Latest token recorded', 'mcp-adapter' ) : ( 'expired' === $state ? __( 'Latest token expired', 'mcp-adapter' ) : __( 'Registered only', 'mcp-adapter' ) ) ); ?></span>
						<?php if ( $row['show_silent_warning'] ) : ?><br><span class="wp-mcp-bridges-warning"><?php esc_html_e( 'Interactive consent is due for reconfirmation soon.', 'mcp-adapter' ); ?></span><?php endif; ?>
						<?php if ( 'expired' === $state ) : ?><br><span class="wp-mcp-adapter-hint"><?php esc_html_e( 'A refresh grant may remain usable.', 'mcp-adapter' ); ?></span><?php endif; ?>
					</td>
					<td>
						<?php if ( is_network_admin() ) : ?>
							<span class="wp-mcp-adapter-hint"><?php esc_html_e( 'Read-only in Network Admin.', 'mcp-adapter' ); ?></span>
						<?php else : ?>
						<form method="post" action="<?php echo esc_url( $revoke_url ); ?>" class="wp-mcp-adapter-row-form">
							<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
							<input type="hidden" name="<?php echo esc_attr( self::ACTION_FIELD ); ?>" value="<?php echo esc_attr( self::ACTION_REVOKE ); ?>">
							<input type="hidden" name="client_id" value="<?php echo esc_attr( $row['client_id'] ); ?>">
							<button type="submit" class="button button-secondary wp-mcp-adapter-row-button"
							        onclick="return confirm('<?php echo esc_js( sprintf( __( 'Revoke %s? Its registration, access tokens, refresh tokens, and authorization codes will be invalidated immediately.', 'mcp-adapter' ), '' !== $row['client_name'] ? $row['client_name'] : $row['client_id'] ) ); ?>');">
								<?php esc_html_e( 'Revoke', 'mcp-adapter' ); ?>
							</button>
						</form>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="wp-mcp-adapter-hint wp-mcp-adapter-hint--spaced">
			<?php
			echo esc_html( sprintf(
				/* translators: %d = days */
				__( 'Bridges that have not interactively re-consented within %d days will be required to show the full consent screen on next authorize.', 'mcp-adapter' ),
				$silent_cap
			) );
			?>
		</p>
		<?php
	}

	/** Render the selected registered-client record without ever exposing credentials. */
	private static function render_client_inspector( object $client ): void {
		$now = time();
		$token = self::latest_token_for( (string) $client->client_id );
		$refresh = self::latest_refresh_for( (string) $client->client_id );
		$row = BridgeRowProjector::project( $client, $token, LastConsentLookup::timestamp_for( (string) $client->client_id, (int) ( $token->user_id ?? 0 ) ), $now, PolicyStore::consent_max_silent_days() );
		$close_url = AdapterAdminPage::tab_url( AdapterAdminPage::TAB_BRIDGES, array( 'connections_view' => 'clients' ) );
		$redirects = json_decode( (string) ( $client->redirect_uris ?? '' ), true );
		$redirects = is_array( $redirects ) ? $redirects : array();
		?>
		<aside class="wp-mcp-client-inspector" data-mcp-client-inspector tabindex="-1" aria-label="<?php esc_attr_e( 'Client inspector', 'mcp-adapter' ); ?>">
			<header><div><span class="wp-mcp-adapter-kicker"><?php esc_html_e( 'Registered client', 'mcp-adapter' ); ?></span><h2><?php echo esc_html( '' !== $row['client_name'] ? $row['client_name'] : __( 'Unnamed client', 'mcp-adapter' ) ); ?></h2></div><a class="button-link" href="<?php echo esc_url( $close_url ); ?>" data-mcp-inspector-close aria-label="<?php esc_attr_e( 'Close client inspector', 'mcp-adapter' ); ?>">&times;</a></header>
			<p class="wp-mcp-adapter-hint"><?php esc_html_e( 'Registration and the latest non-revoked token are distinct records. This does not enumerate every historic grant.', 'mcp-adapter' ); ?></p>
			<dl class="wp-mcp-client-metadata">
				<dt><?php esc_html_e( 'Client ID', 'mcp-adapter' ); ?></dt><dd><code><?php echo esc_html( $row['client_id'] ); ?></code></dd>
				<dt><?php esc_html_e( 'Software', 'mcp-adapter' ); ?></dt><dd><?php echo esc_html( '' !== $row['software'] ? $row['software'] : '—' ); ?></dd>
				<dt><?php esc_html_e( 'Registered', 'mcp-adapter' ); ?></dt><dd><?php echo esc_html( self::format_datetime( $row['registered_at'] ) ); ?></dd>
				<dt><?php esc_html_e( 'Registered network', 'mcp-adapter' ); ?></dt><dd><code><?php echo esc_html( (string) ( $client->registered_ip ?? '—' ) ); ?></code></dd>
				<dt><?php esc_html_e( 'Latest token user', 'mcp-adapter' ); ?></dt><dd><?php echo esc_html( $row['user_id'] > 0 ? ( self::user_login( $row['user_id'] ) ?: '#' . $row['user_id'] ) : __( 'No latest token', 'mcp-adapter' ) ); ?></dd>
				<dt><?php esc_html_e( 'Last used / expiry', 'mcp-adapter' ); ?></dt><dd><?php echo esc_html( self::format_datetime( $row['last_used_at'] ) . ' / ' . self::format_datetime( $row['expires_at'] ) ); ?></dd>
				<dt><?php esc_html_e( 'Refresh credential expiry', 'mcp-adapter' ); ?></dt><dd><?php echo esc_html( self::format_datetime( $refresh->expires_at ?? null ) ); ?></dd>
				<dt><?php esc_html_e( 'Fixed authorization deadline', 'mcp-adapter' ); ?></dt><dd><?php echo esc_html( self::format_datetime( $refresh->authorization_expires_at ?? ( $token->authorization_expires_at ?? null ) ) ); ?></dd>
				<dt><?php esc_html_e( 'Server-recorded renewal', 'mcp-adapter' ); ?></dt><dd><?php echo esc_html( ! empty( $refresh->last_successful_renewal_at ) ? sprintf( __( 'Server recorded a token renewal %s', 'mcp-adapter' ), self::format_datetime( (string) $refresh->last_successful_renewal_at ) ) : __( 'Not yet verified', 'mcp-adapter' ) ); ?></dd>
				<dt><?php esc_html_e( 'Last consent', 'mcp-adapter' ); ?></dt><dd><?php echo esc_html( null === $row['last_consent_days'] ? __( 'No recorded interactive consent', 'mcp-adapter' ) : sprintf( _n( '%d day ago', '%d days ago', (int) $row['last_consent_days'], 'mcp-adapter' ), (int) $row['last_consent_days'] ) ); ?></dd>
			</dl>
			<?php if ( $row['show_silent_warning'] ) : ?><p class="wp-mcp-bridges-warning"><?php esc_html_e( 'Interactive consent is due for reconfirmation soon.', 'mcp-adapter' ); ?></p><?php endif; ?>
			<?php if ( 'expired' === $row['latest_token_state'] ) : ?><p class="wp-mcp-bridges-warning"><?php esc_html_e( 'Latest access token is expired. This summary cannot determine whether a refresh grant remains usable.', 'mcp-adapter' ); ?></p><?php endif; ?>
			<h3><?php esc_html_e( 'Redirect URIs', 'mcp-adapter' ); ?></h3>
			<?php if ( empty( $redirects ) ) : ?><p class="wp-mcp-adapter-hint">&mdash;</p><?php else : ?><ul class="wp-mcp-client-uri-list"><?php foreach ( $redirects as $uri ) : ?><li><code><?php echo esc_html( is_string( $uri ) ? $uri : '' ); ?></code></li><?php endforeach; ?></ul><?php endif; ?>
			<?php self::render_callback_allowance( $client ); ?>
			<h3><?php esc_html_e( 'Requested scopes', 'mcp-adapter' ); ?></h3><div class="wp-mcp-client-scopes"><?php if ( empty( $row['requested_scopes'] ) ) : ?>&mdash;<?php else : foreach ( $row['requested_scopes'] as $scope ) : self::render_scope( $scope ); endforeach; endif; ?></div>
			<h3><?php esc_html_e( 'Latest granted scopes', 'mcp-adapter' ); ?></h3><p class="wp-mcp-adapter-hint"><?php esc_html_e( 'Shown from one latest non-revoked token only; it is not a complete grant inventory.', 'mcp-adapter' ); ?></p><div class="wp-mcp-client-scopes"><?php if ( empty( $row['scopes'] ) ) : ?>&mdash;<?php else : foreach ( $row['scopes'] as $scope ) : self::render_scope( $scope ); endforeach; endif; ?></div>
			<p class="wp-mcp-adapter-hint"><?php esc_html_e( 'Scopes never bypass MCP access, Mycelium policy, approvals, or WordPress permissions.', 'mcp-adapter' ); ?></p>
			<?php if ( ! is_network_admin() ) : ?><form method="post" action="<?php echo esc_url( AdapterAdminPage::tab_url( AdapterAdminPage::TAB_BRIDGES ) ); ?>" class="wp-mcp-client-revoke"><?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?><input type="hidden" name="<?php echo esc_attr( self::ACTION_FIELD ); ?>" value="<?php echo esc_attr( self::ACTION_REVOKE ); ?>"><input type="hidden" name="client_id" value="<?php echo esc_attr( $row['client_id'] ); ?>"><button type="submit" class="button button-secondary" onclick="return confirm('<?php echo esc_js( __( 'Revoke this client? Its registration, access tokens, refresh tokens, and authorization codes will be invalidated immediately.', 'mcp-adapter' ) ); ?>');"><?php esc_html_e( 'Revoke client', 'mcp-adapter' ); ?></button></form><?php endif; ?>
		</aside>
		<?php
	}

	/**
	 * Return supported callbacks from a registry row, keyed by their exact site-bound digest.
	 *
	 * @return array<string,string> Full binding digest => registered callback origin.
	 */
	private static function callback_bindings( object $client ): array {
		$redirects = json_decode( (string) ( $client->redirect_uris ?? '' ), true );
		$bindings = array();
		foreach ( is_array( $redirects ) && array_is_list( $redirects ) ? $redirects : array() as $uri ) {
			if ( ! is_string( $uri ) ) {
				continue;
			}
			$binding = ConsentCallbackAllowance::binding( (string) $client->client_id, $uri );
			if ( null !== $binding ) {
				$bindings[ $binding ] = ConsentCallbackAllowance::eligible_callback_origin( $uri );
			}
		}

		return $bindings;
	}

	private static function render_callback_allowance( object $client ): void {
		if ( is_network_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$bindings = self::callback_bindings( $client );
		if ( empty( $bindings ) ) {
			return;
		}

		$client_id = (string) $client->client_id;
		$form_url = AdapterAdminPage::tab_url( AdapterAdminPage::TAB_BRIDGES, array( 'connections_view' => 'clients', 'mcp_client' => $client_id ) );
		?>
		<h3><?php esc_html_e( 'Temporary consent callback', 'mcp-adapter' ); ?></h3>
		<?php self::render_callback_notice(); ?>
		<p class="wp-mcp-adapter-hint"><?php esc_html_e( 'Match the registration fingerprint on the open consent page. An allowance applies to this exact callback and one WordPress account for eight minutes.', 'mcp-adapter' ); ?></p>
		<p class="wp-mcp-adapter-hint"><?php esc_html_e( 'Reload only the initial consent page before submitting anything. After any submission, including a role selection, start a fresh attempt and match the fingerprint again.', 'mcp-adapter' ); ?></p>
		<p class="wp-mcp-adapter-hint"><?php esc_html_e( 'Removal and expiry apply to newly rendered consent pages. Issued credentials keep their normal lifetimes.', 'mcp-adapter' ); ?></p>
		<?php foreach ( $bindings as $binding => $origin ) :
			$allowance = ConsentCallbackAllowance::active( $binding, $origin );
			$action = null === $allowance ? self::ACTION_SAVE_CALLBACK : self::ACTION_REMOVE_CALLBACK;
			$nonce_action = $action . '_' . $binding . ( null === $allowance ? '' : '_' . $allowance['id'] );
			?>
			<details class="wp-mcp-consent-callback-settings"<?php if ( 1 === count( $bindings ) || null !== $allowance ) : ?> open<?php endif; ?>>
				<summary>
					<?php esc_html_e( 'Registration fingerprint', 'mcp-adapter' ); ?>
					<code><?php echo esc_html( ConsentCallbackAllowance::fingerprint( $binding ) ); ?></code>
				</summary>
				<p class="wp-mcp-adapter-hint"><?php esc_html_e( 'Registered callback origin', 'mcp-adapter' ); ?> <code><?php echo esc_html( $origin ); ?></code></p>
				<form method="post" action="<?php echo esc_url( $form_url ); ?>">
					<?php wp_nonce_field( $nonce_action, self::CALLBACK_NONCE, false ); ?>
					<input type="hidden" name="<?php echo esc_attr( self::ACTION_FIELD ); ?>" value="<?php echo esc_attr( $action ); ?>">
					<input type="hidden" name="client_id" value="<?php echo esc_attr( $client_id ); ?>">
					<input type="hidden" name="callback_binding" value="<?php echo esc_attr( $binding ); ?>">
					<?php if ( null !== $allowance ) : ?>
						<input type="hidden" name="callback_allowance_id" value="<?php echo esc_attr( $allowance['id'] ); ?>">
						<p>
							<?php
							echo esc_html( sprintf(
								/* translators: 1: additional HTTPS origin, 2: date and time in the site timezone */
								__( 'Allows %1$s until %2$s (site time).', 'mcp-adapter' ),
								$allowance['origin'],
								wp_date( 'Y-m-d H:i:s', $allowance['expires_at'] )
							) );
							?>
						</p>
						<?php
						$can_view_login = ( $allowance['user_id'] === get_current_user_id() || current_user_can( 'list_users' ) )
							&& is_user_member_of_blog( $allowance['user_id'], get_current_blog_id() );
						$login = $can_view_login ? self::user_login( $allowance['user_id'] ) : '';
						if ( '' !== $login ) :
							?>
							<p><?php esc_html_e( 'WordPress login for consent', 'mcp-adapter' ); ?> <code><?php echo esc_html( $login ); ?></code></p>
						<?php endif; ?>
						<button type="submit" class="button button-secondary"><?php esc_html_e( 'Remove allowance', 'mcp-adapter' ); ?></button>
					<?php else : ?>
						<p class="wp-mcp-adapter-hint">
							<?php esc_html_e( 'The added origin permits every path there and can allow direct form submission. Browser enforcement varies. Verify both origins and confirm the registered callback forwards only to trusted destinations.', 'mcp-adapter' ); ?>
						</p>
						<p>
							<label class="wp-mcp-consent-callback-field">
								<?php esc_html_e( 'WordPress login for consent', 'mcp-adapter' ); ?>
								<input type="text" name="callback_login" class="regular-text" required autocomplete="off" autocapitalize="off" spellcheck="false">
							</label>
							<span class="wp-mcp-adapter-hint"><?php esc_html_e( 'Enter the exact login of the site member who will consent.', 'mcp-adapter' ); ?></span>
						</p>
						<p>
							<label class="wp-mcp-consent-callback-field">
								<?php esc_html_e( 'Additional HTTPS origin', 'mcp-adapter' ); ?>
								<input type="url" name="callback_origin" class="regular-text" required placeholder="https://app.example.com" autocomplete="off" spellcheck="false">
							</label>
							<span class="wp-mcp-adapter-hint"><?php esc_html_e( 'Enter the HTTPS scheme and hostname with an optional port.', 'mcp-adapter' ); ?></span>
						</p>
						<p><label><input type="checkbox" name="callback_confirmed" value="1" required> <?php esc_html_e( 'I verified both origins, trust the forwarding behavior, and matched this fingerprint to the consent page.', 'mcp-adapter' ); ?></label></p>
						<button type="submit" class="button button-secondary"><?php esc_html_e( 'Allow for 8 minutes', 'mcp-adapter' ); ?></button>
					<?php endif; ?>
				</form>
			</details>
		<?php endforeach; ?>
		<?php
	}

	/** Authorize and match the submitted digest against the current active registry row. */
	private static function handle_callback_action( string $action ): void {
		$client_id = self::posted_string( 'client_id', false );
		$binding   = self::posted_string( 'callback_binding', false );
		$nonce     = self::posted_string( self::CALLBACK_NONCE, false );
		$removing  = self::ACTION_REMOVE_CALLBACK === $action;
		$allowance_id = $removing ? self::posted_string( 'callback_allowance_id', false ) : '';
		self::$callback_notice = 'failed';

		if ( null === $client_id || '' === $client_id || null === $binding || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $binding )
			|| ( $removing && ( null === $allowance_id || 1 !== preg_match( '/\A[a-f0-9]{32}\z/', $allowance_id ) ) )
			|| null === $nonce || ! wp_verify_nonce( $nonce, $action . '_' . $binding . ( $removing ? '_' . $allowance_id : '' ) )
		) {
			return;
		}

		try {
			$client = ClientRegistry::find( $client_id );
		} catch ( OAuthStorageException ) {
			return;
		}
		if ( null === $client || ! hash_equals( (string) $client->client_id, $client_id ) ) {
			return;
		}
		$origin = self::callback_bindings( $client )[ $binding ] ?? null;
		if ( null === $origin ) {
			return;
		}

		if ( $removing ) {
			if ( ConsentCallbackAllowance::remove( $binding, $origin, $allowance_id ) ) {
				self::$callback_notice = 'removed';
			}
			return;
		}

		$extra_origin = self::posted_string( 'callback_origin', false );
		$login = self::posted_string( 'callback_login', false );
		if ( null === $extra_origin || null === $login || '' === $login || '1' !== self::posted_string( 'callback_confirmed', false ) ) {
			return;
		}

		$current_user = get_userdata( get_current_user_id() );
		$user = $current_user && hash_equals( (string) $current_user->user_login, $login )
			? $current_user
			: ( current_user_can( 'list_users' ) ? get_user_by( 'login', $login ) : false );

		if ( $user && hash_equals( (string) $user->user_login, $login )
			&& ConsentCallbackAllowance::save( $binding, $origin, $extra_origin, (int) $user->ID )
		) {
			self::$callback_notice = 'saved';
		}
	}

	private static function render_callback_notice(): void {
		$notice = self::$callback_notice;
		self::$callback_notice = '';
		if ( '' === $notice ) {
			return;
		}

		$message = match ( $notice ) {
			'saved'   => __( 'Temporary callback allowance saved.', 'mcp-adapter' ),
			'removed' => __( 'Temporary callback allowance removed.', 'mcp-adapter' ),
			default   => __( 'Could not change the allowance. Verify the registration, login and origin, then try again.', 'mcp-adapter' ),
		};
		?>
		<p class="<?php echo esc_attr( 'failed' === $notice ? 'wp-mcp-bridges-warning' : 'wp-mcp-adapter-hint' ); ?>" role="status"><?php echo esc_html( $message ); ?></p>
		<?php
	}

	/** Render recent OAuth audit slice. */
	private static function render_audit_slice(): void {
		$entries = BoundaryAuditBuffer::read();
		?>
		<h2 class="wp-mcp-adapter-section-spaced"><?php esc_html_e( 'Recent connection activity', 'mcp-adapter' ); ?></h2>
		<?php if ( empty( $entries ) ) : ?>
			<p class="wp-mcp-adapter-hint"><?php esc_html_e( 'No OAuth events recorded yet.', 'mcp-adapter' ); ?></p>
			<?php return; ?>
		<?php endif; ?>
		<table class="widefat striped wp-mcp-adapter-table wp-mcp-bridges-audit">
			<thead>
				<tr>
					<th><?php esc_html_e( 'When', 'mcp-adapter' ); ?></th>
					<th><?php esc_html_e( 'Event', 'mcp-adapter' ); ?></th>
					<th><?php esc_html_e( 'Bridge', 'mcp-adapter' ); ?></th>
					<th><?php esc_html_e( 'User', 'mcp-adapter' ); ?></th>
					<th><?php esc_html_e( 'Detail', 'mcp-adapter' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( array_reverse( $entries ) as $entry ) : ?>
				<tr>
					<td><?php echo esc_html( self::format_datetime( gmdate( 'Y-m-d H:i:s', $entry['time'] ) ) ); ?></td>
					<td><?php echo esc_html( self::event_label( $entry['event'] ) ); ?> <details><summary><?php esc_html_e( 'Identifier', 'mcp-adapter' ); ?></summary><code><?php echo esc_html( $entry['event'] ); ?></code></details></td>
					<td>
						<?php
						echo '' !== $entry['client_id']
							? '<code>' . esc_html( substr( $entry['client_id'], 0, 8 ) ) . '…</code>'
							: '<span class="wp-mcp-adapter-hint">&mdash;</span>';
						?>
					</td>
					<td>
						<?php
						echo $entry['user_id'] > 0
							? '#' . esc_html( (string) $entry['user_id'] )
							: '<span class="wp-mcp-adapter-hint">&mdash;</span>';
						?>
					</td>
					<td>
						<?php if ( '' !== $entry['error_code'] ) : ?>
							<code><?php echo esc_html( $entry['error_code'] ); ?></code>
						<?php elseif ( '' !== $entry['reason'] ) : ?>
							<?php echo esc_html( $entry['reason'] ); ?>
						<?php else : ?>
							<span class="wp-mcp-adapter-hint">&mdash;</span>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="wp-mcp-adapter-hint">
			<?php
			echo esc_html( sprintf(
				/* translators: %d = number of entries */
				_n( 'Last %d retained event; this is a 25-event buffer, not complete history.', 'Last %d retained events; this is a 25-event buffer, not complete history.', count( $entries ), 'mcp-adapter' ),
				count( $entries )
			) );
			?>
		</p>
		<?php
	}

	/**
	 * Render the Authorization-header diagnostic card.
	 *
	 * Per H.2.6 the Connected Bridges tab must reserve a hook for this
	 * diagnostic. Phase 2 shipped the seam; Phase 3 ships a data source via
	 * {@see AuthHeaderProbe}, but the seam still works for any third-party
	 * listener that wants to override the value.
	 */
	private static function render_authorization_header_diagnostic(): void {
		$status = self::resolve_status();

		$dot_class   = 'wp-mcp-adapter-status-dot--' . $status['state'];
		$label_class = 'ok' === $status['state'] || 'warn' === $status['state']
			? 'wp-mcp-adapter-status-label--' . $status['state']
			: '';

		$state_labels = array(
			'ok'      => __( 'Detected', 'mcp-adapter' ),
			'warn'    => __( 'Missing', 'mcp-adapter' ),
			'unknown' => __( 'Unknown', 'mcp-adapter' ),
		);
		$state_label = $state_labels[ $status['state'] ] ?? $state_labels['unknown'];

		?>
		<div class="wp-mcp-adapter-card">
			<div class="wp-mcp-adapter-status">
				<span class="wp-mcp-adapter-status-dot <?php echo esc_attr( $dot_class ); ?>"></span>
				<strong class="<?php echo esc_attr( $label_class ); ?>">
					<?php echo esc_html( $state_label ); ?>
				</strong>
			</div>
			<p class="wp-mcp-adapter-hint">
				<?php esc_html_e( 'This is a passive observation of recent requests, not an on-demand connection test. ', 'mcp-adapter' ); ?>
				<?php echo esc_html( $status['message'] ); ?>
				<?php if ( ! empty( $status['docs_url'] ) ) : ?>
					&mdash;
					<a href="<?php echo esc_url( $status['docs_url'] ); ?>" target="_blank" rel="noreferrer noopener">
						<?php esc_html_e( 'Hosting setup guide', 'mcp-adapter' ); ?>
					</a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/**
	 * POST handler — revoke a bridge.
	 */
	public static function handle_action(): void {
		if ( is_network_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$action = self::posted_string( self::ACTION_FIELD, false );
		if ( in_array( $action, array( self::ACTION_SAVE_CALLBACK, self::ACTION_REMOVE_CALLBACK ), true ) ) {
			self::handle_callback_action( $action );
			return;
		}

		$action = sanitize_key( $action ?? '' );
		if ( '' === $action ) {
			return;
		}

		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( ! function_exists( 'wp_verify_nonce' ) || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}

		if ( self::ACTION_SAVE_POLICY === $action ) {
			self::save_renewal_policy();
			return;
		}

		if ( self::ACTION_REVOKE !== $action ) {
			return;
		}

		$client_id = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['client_id'] ) ) : '';
		if ( '' === $client_id ) {
			return;
		}

		try {
			// Do not turn an unknown or already-revoked target into a success claim.
			if ( null === ClientRegistry::find( $client_id ) ) {
				self::redirect_revoke_result( 'revoke_target_missing' );
				return;
			}
			ClientRegistry::revoke( $client_id );
			if ( null !== ClientRegistry::find( $client_id ) ) {
				self::redirect_revoke_result( 'revoke_failed' );
				return;
			}
		} catch ( OAuthStorageException $e ) {
			\oauth_log_boundary( 'boundary.oauth_token_revoke_failed', array(
				'client_id' => $client_id,
				'user_id'   => (int) get_current_user_id(),
				'operation' => $e->operation,
			) );
			self::redirect_revoke_result( 'revoke_failed' );
			return;
		}

		\oauth_log_boundary( 'boundary.oauth_token_revoked', array(
			'client_id' => $client_id,
			'user_id'   => (int) get_current_user_id(),
			'reason'    => 'admin_revoked',
		) );

		self::redirect_revoke_result( 'revoked' );
	}

	/** Render and save the site-default OAuth duration policy. */
	private static function render_renewal_policy(): void {
		$policy = PolicyStore::renewal_policy();
		if ( is_network_admin() ) {
			echo '<p class="wp-mcp-adapter-hint">' . esc_html__( 'Authorization policy is configured per site and is read-only in Network Admin.', 'mcp-adapter' ) . '</p>';
			return;
		}
		?>
		<form method="post" class="wp-mcp-adapter-card">
			<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
			<input type="hidden" name="<?php echo esc_attr( self::ACTION_FIELD ); ?>" value="<?php echo esc_attr( self::ACTION_SAVE_POLICY ); ?>">
			<h2><?php esc_html_e( 'Authorization policy', 'mcp-adapter' ); ?></h2>
			<p class="wp-mcp-adapter-hint"><?php esc_html_e( 'Set how long a newly issued or rotated access token works. This site-wide default does not change tokens already issued; open a connection to see its actual token expiry. Renewal and the optional reauthorization deadline are separate controls. A developer policy filter may impose a different effective lifetime.', 'mcp-adapter' ); ?></p>
			<?php self::render_policy_notice(); ?>
			<?php self::render_duration_input( 'access_ttl', $policy['access_ttl_seconds'], __( 'Access token lifetime', 'mcp-adapter' ), PolicyStore::MIN_ACCESS_TTL, PolicyStore::MAX_ACCESS_TTL ); ?>
			<p class="wp-mcp-adapter-hint"><?php esc_html_e( 'Choose hours or days for ordinary use. Choose Custom seconds only when you need an exact value. The supported range is 5 minutes to 90 days.', 'mcp-adapter' ); ?></p>
			<?php self::render_duration_input( 'refresh_token_timeout', $policy['refresh_token_timeout_seconds'], __( 'Renew automatically for', 'mcp-adapter' ), PolicyStore::MIN_REFRESH_TIMEOUT, PolicyStore::MAX_REFRESH_TIMEOUT ); ?>
			<p class="wp-mcp-adapter-hint"><?php esc_html_e( 'This is how long the refresh credential remains usable without a successful renewal. Keep it at least five minutes longer than the access token lifetime. For a 90-day access token, choose more than 90 days here.', 'mcp-adapter' ); ?></p>
			<p><label><?php esc_html_e( 'Ask me to authorize again after days (0 means never)', 'mcp-adapter' ); ?><br><input type="number" min="0" max="730" name="authorization_deadline_days" value="<?php echo esc_attr( (string) $policy['authorization_deadline_days'] ); ?>"></label><br><span class="wp-mcp-adapter-hint"><?php esc_html_e( 'This is an optional fixed deadline for a new authorization, not a rolling renewal window. Use 7, 30, 90, or another whole number from 1 to 730.', 'mcp-adapter' ); ?></span></p>
			<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save authorization policy', 'mcp-adapter' ); ?></button></p>
		</form>
		<?php
	}

	private static function save_renewal_policy(): void {
		$access_ttl = self::posted_duration_seconds( 'access_ttl', 'access_ttl_seconds', PolicyStore::MAX_ACCESS_TTL );
		$refresh_timeout = self::posted_duration_seconds( 'refresh_token_timeout', 'refresh_token_timeout_seconds', PolicyStore::MAX_REFRESH_TIMEOUT );
		$deadline_raw = self::posted_string( 'authorization_deadline_days' );
		if ( null === $access_ttl || null === $refresh_timeout || null === $deadline_raw || ! ctype_digit( $deadline_raw ) ) {
			self::$policy_notice = 'invalid';
			return;
		}
		$values = array(
			'access_ttl_seconds' => $access_ttl,
			'refresh_token_timeout_seconds' => $refresh_timeout,
			'authorization_deadline_days' => (int) $deadline_raw,
		);
		if (
			$values['access_ttl_seconds'] < PolicyStore::MIN_ACCESS_TTL || $values['access_ttl_seconds'] > PolicyStore::MAX_ACCESS_TTL ||
			$values['refresh_token_timeout_seconds'] < PolicyStore::MIN_REFRESH_TIMEOUT || $values['refresh_token_timeout_seconds'] > PolicyStore::MAX_REFRESH_TIMEOUT ||
			$values['authorization_deadline_days'] < 0 || $values['authorization_deadline_days'] > PolicyStore::MAX_DEADLINE_DAYS ||
			$values['access_ttl_seconds'] > $values['refresh_token_timeout_seconds'] - 300
		) {
			self::$policy_notice = 'invalid';
			return;
		}
		$prior = get_option( PolicyStore::OPTION_RENEWAL_POLICY, null );
		if ( $prior === $values || update_option( PolicyStore::OPTION_RENEWAL_POLICY, $values, false ) ) {
			self::$policy_notice = 'saved';
			return;
		}
		self::$policy_notice = 'storage_failure';
	}

	/** Render a human-scale duration control while retaining an exact-seconds option. */
	private static function render_duration_input( string $name, int $seconds, string $label, int $min_seconds, int $max_seconds ): void {
		$duration = self::duration_value_and_unit( $seconds );
		?>
		<p>
			<label for="<?php echo esc_attr( $name . '_value' ); ?>"><?php echo esc_html( $label ); ?></label><br>
			<input id="<?php echo esc_attr( $name . '_value' ); ?>" type="number" min="1" name="<?php echo esc_attr( $name . '_value' ); ?>" value="<?php echo esc_attr( (string) $duration['value'] ); ?>">
			<label class="screen-reader-text" for="<?php echo esc_attr( $name . '_unit' ); ?>"><?php echo esc_html( sprintf( __( '%s unit', 'mcp-adapter' ), $label ) ); ?></label>
			<select id="<?php echo esc_attr( $name . '_unit' ); ?>" name="<?php echo esc_attr( $name . '_unit' ); ?>">
				<option value="hours"<?php selected( 'hours', $duration['unit'] ); ?>><?php esc_html_e( 'hours', 'mcp-adapter' ); ?></option>
				<option value="days"<?php selected( 'days', $duration['unit'] ); ?>><?php esc_html_e( 'days', 'mcp-adapter' ); ?></option>
				<option value="seconds"<?php selected( 'seconds', $duration['unit'] ); ?>><?php esc_html_e( 'Custom seconds', 'mcp-adapter' ); ?></option>
			</select>
			<span class="wp-mcp-adapter-hint"><?php echo esc_html( sprintf( __( 'Allowed range: %1$s to %2$s.', 'mcp-adapter' ), self::human_duration( $min_seconds ), self::human_duration( $max_seconds ) ) ); ?></span>
		</p>
		<?php
	}

	/**
	 * Select the clearest exact representation of a stored duration.
	 *
	 * @return array{value:int,unit:string}
	 */
	private static function duration_value_and_unit( int $seconds ): array {
		if ( 0 === $seconds % DAY_IN_SECONDS ) {
			return array( 'value' => (int) ( $seconds / DAY_IN_SECONDS ), 'unit' => 'days' );
		}
		if ( 0 === $seconds % HOUR_IN_SECONDS ) {
			return array( 'value' => (int) ( $seconds / HOUR_IN_SECONDS ), 'unit' => 'hours' );
		}
		return array( 'value' => $seconds, 'unit' => 'seconds' );
	}

	/** Format the fixed policy bounds in the same human scale shown by the form. */
	private static function human_duration( int $seconds ): string {
		if ( 0 === $seconds % DAY_IN_SECONDS ) {
			$days = (int) ( $seconds / DAY_IN_SECONDS );
			return sprintf( _n( '%d day', '%d days', $days, 'mcp-adapter' ), $days );
		}
		if ( 0 === $seconds % HOUR_IN_SECONDS ) {
			$hours = (int) ( $seconds / HOUR_IN_SECONDS );
			return sprintf( _n( '%d hour', '%d hours', $hours, 'mcp-adapter' ), $hours );
		}
		$minutes = (int) ( $seconds / 60 );
		return sprintf( _n( '%d minute', '%d minutes', $minutes, 'mcp-adapter' ), $minutes );
	}

	/**
	 * Read a duration control, accepting the former raw-seconds POST fields for
	 * compatibility with existing integrations and saved browser form state.
	 */
	private static function posted_duration_seconds( string $name, string $legacy_field, int $max_seconds ): ?int {
		$value_field = $name . '_value';
		$unit_field = $name . '_unit';
		if ( isset( $_POST[ $value_field ], $_POST[ $unit_field ] ) ) {
			$value = self::posted_string( $value_field );
			$unit = self::posted_string( $unit_field );
			if ( null === $value || null === $unit ) {
				return null;
			}
			$unit = sanitize_key( $unit );
			if ( ! ctype_digit( $value ) || ! in_array( $unit, array( 'seconds', 'hours', 'days' ), true ) ) {
				return null;
			}
			$multiplier = 'days' === $unit ? DAY_IN_SECONDS : ( 'hours' === $unit ? HOUR_IN_SECONDS : 1 );
			return self::bounded_duration_seconds( $value, $multiplier, $max_seconds );
		}

		$legacy = self::posted_string( $legacy_field );
		if ( null === $legacy ) {
			return null;
		}
		return self::bounded_duration_seconds( $legacy, 1, $max_seconds );
	}

	/** Read one scalar POST field without coercing malformed array input. */
	private static function posted_string( string $field, bool $sanitize = true ): ?string {
		if ( ! isset( $_POST[ $field ] ) ) {
			return '';
		}
		$value = $_POST[ $field ];
		if ( ! is_string( $value ) ) {
			return null;
		}
		return $sanitize ? sanitize_text_field( wp_unslash( $value ) ) : wp_unslash( $value );
	}

	/** Convert a validated decimal duration only after it is proven to fit the policy limit. */
	private static function bounded_duration_seconds( string $value, int $multiplier, int $max_seconds ): ?int {
		if ( ! ctype_digit( $value ) ) {
			return null;
		}
		$value = ltrim( $value, '0' );
		if ( '' === $value ) {
			return null;
		}
		$limit = (string) intdiv( $max_seconds, $multiplier );
		if ( strlen( $value ) > strlen( $limit ) || ( strlen( $value ) === strlen( $limit ) && strcmp( $value, $limit ) > 0 ) ) {
			return null;
		}
		return (int) $value * $multiplier;
	}

	/** Render non-secret policy save feedback while retaining the saved values on failure. */
	private static function render_policy_notice(): void {
		if ( 'saved' === self::$policy_notice ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Authorization policy saved.', 'mcp-adapter' ) . '</p></div>';
		} elseif ( 'invalid' === self::$policy_notice ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The policy was not saved. Check each duration and keep the access lifetime at least five minutes shorter than the renewal window.', 'mcp-adapter' ) . '</p></div>';
		} elseif ( 'storage_failure' === self::$policy_notice ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The policy could not be saved. The previous values remain in effect.', 'mcp-adapter' ) . '</p></div>';
		}
	}

	// ─── Helpers ────────────────────────────────────────────────────────────────

	/** Most recent active token row for a client_id. */
	private static function latest_token_for( string $client_id ): ?object {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return null;
		}
		$table = $wpdb->prefix . 'kl_oauth_tokens';
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT user_id, scope, last_used_at, expires_at, revoked
				 FROM `{$table}` WHERE client_id = %s AND revoked = 0
				 ORDER BY created_at DESC LIMIT 1",
				$client_id
			)
		);
		return $row ?: null;
	}

	/** Latest non-revoked refresh metadata for a client, without credential material. */
	private static function latest_refresh_for( string $client_id ): ?object {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return null;
		}
		$table = $wpdb->prefix . 'kl_oauth_refresh_tokens';
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT expires_at, authorization_expires_at, last_successful_renewal_at
				 FROM `{$table}` WHERE client_id = %s AND revoked = 0
				 ORDER BY created_at DESC, id DESC LIMIT 1",
				$client_id
			)
		);
		return $row ?: null;
	}

	/** Resolve a user login by ID; returns empty string when unknown. */
	private static function user_login( int $user_id ): string {
		if ( $user_id <= 0 || ! function_exists( 'get_userdata' ) ) {
			return '';
		}
		$user = get_userdata( $user_id );
		return $user && isset( $user->user_login ) ? (string) $user->user_login : '';
	}

	/** Format a 'Y-m-d H:i:s' UTC datetime for the operator's local view. */
	private static function format_datetime( ?string $datetime ): string {
		if ( null === $datetime || '' === $datetime ) {
			return '—';
		}
		$timestamp = strtotime( $datetime . ' UTC' );
		if ( ! $timestamp ) {
			return $datetime;
		}
		if ( function_exists( 'wp_date' ) ) {
			$format = function_exists( 'get_option' ) ? get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ) : 'Y-m-d H:i';
			return (string) wp_date( $format, $timestamp );
		}
		return gmdate( 'Y-m-d H:i', $timestamp );
	}

	/**
	 * Resolve the diagnostic status from the reserved filter, with a fallback.
	 *
	 * @return array{state:string,message:string,docs_url:string}
	 */
	private static function resolve_status(): array {
		$default = array(
			'state'    => 'unknown',
			'message'  => __( 'Authorization-header detection has not reported yet. The diagnostic activates once a bridge has talked to this site.', 'mcp-adapter' ),
			'docs_url' => '',
		);

		$reported = function_exists( 'apply_filters' ) ? apply_filters( self::DIAGNOSTIC_FILTER, null ) : null;

		if ( ! is_array( $reported ) ) {
			return $default;
		}

		$state = isset( $reported['state'] ) && in_array( $reported['state'], array( 'ok', 'warn', 'unknown' ), true )
			? $reported['state']
			: 'unknown';

		$message = isset( $reported['message'] ) && is_string( $reported['message'] ) && '' !== $reported['message']
			? $reported['message']
			: $default['message'];

		$docs_url = isset( $reported['docs_url'] ) && is_string( $reported['docs_url'] )
			? $reported['docs_url']
			: '';

		return array(
			'state'    => $state,
			'message'  => $message,
			'docs_url' => $docs_url,
		);
	}

	/** Render an inline flash message after a revoke. */
	private static function render_flash( string $flash ): void {
		if ( 'revoke_target_missing' === $flash ) { ?><div class="notice notice-error"><p><?php esc_html_e( 'The selected client was not active, so no revocation was performed.', 'mcp-adapter' ); ?></p></div><?php return; }
		if ( 'revoke_failed' === $flash ) {
			?>
			<div class="notice notice-error">
				<p><?php esc_html_e( 'Bridge revocation could not be completed. Please try again and verify the bridge status.', 'mcp-adapter' ); ?></p>
			</div>
			<?php
			return;
		}
		if ( 'revoked' !== $flash ) {
			return;
		}
		?>
		<div class="notice notice-success">
			<p><?php esc_html_e( 'Bridge revoked. All its tokens have been invalidated.', 'mcp-adapter' ); ?></p>
		</div>
		<?php
	}

	private static function redirect_revoke_result( string $result ): void {
		if ( function_exists( 'wp_safe_redirect' ) ) {
			wp_safe_redirect( AdapterAdminPage::tab_url( AdapterAdminPage::TAB_BRIDGES, array( 'mcp_bridges_flash' => $result ) ) );
			exit;
		}
	}

	/** Human summaries deliberately do not imply scope hierarchy or grants. */
	private static function render_scope( string $scope ): void {
		echo '<span>' . esc_html( self::scope_label( $scope ) ) . ' <details><summary>' . esc_html__( 'Identifier', 'mcp-adapter' ) . '</summary><code>' . esc_html( $scope ) . '</code></details></span> ';
	}

	private static function scope_label( string $scope ): string {
		if ( 'openid' === $scope ) { return __( 'OpenID identity', 'mcp-adapter' ); }
		if ( 'profile' === $scope ) { return __( 'Basic profile', 'mcp-adapter' ); }
		if ( 'abilities:execute' === $scope ) { return __( 'Execute allowed abilities', 'mcp-adapter' ); }
		if ( ! in_array( $scope, ScopeRegistry::all_scopes(), true ) ) { return __( 'Unrecognized scope', 'mcp-adapter' ); }
		if ( isset( ScopeRegistry::UMBRELLA_IMPLICATIONS[ $scope ] ) ) {
			$operation = substr( $scope, strlen( 'abilities:' ) );
			$categories = array();
			foreach ( ScopeRegistry::UMBRELLA_IMPLICATIONS[ $scope ] as $implied_scope ) {
				$parts = explode( ':', $implied_scope );
				if ( isset( $parts[1] ) ) {
					$categories[] = ucwords( str_replace( array( '-', '_' ), ' ', $parts[1] ) );
				}
			}
			return sprintf( __( 'Selected routine %1$s categories: %2$s (all other abilities require explicit grants)', 'mcp-adapter' ), $operation, implode( ', ', array_values( array_unique( $categories ) ) ) );
		}
		$parts = explode( ':', $scope );
		$category = isset( $parts[1] ) ? ucwords( str_replace( array( '-', '_' ), ' ', $parts[1] ) ) : __( 'Ability', 'mcp-adapter' );
		$operation = $parts[2] ?? __( 'access', 'mcp-adapter' );
		if ( ScopeRegistry::is_sensitive( $scope ) ) {
			return sprintf( __( '%1$s %2$s abilities (sensitive: explicit grant required)', 'mcp-adapter' ), ucfirst( $operation ), $category );
		}
		if ( in_array( $parts[1] ?? '', ScopeRegistry::SUITE_CATEGORIES, true ) ) {
			return sprintf( __( '%1$s %2$s abilities (suite: explicit grant required)', 'mcp-adapter' ), ucfirst( $operation ), $category );
		}
		foreach ( ScopeRegistry::UMBRELLA_IMPLICATIONS as $umbrella => $implied ) {
			if ( in_array( $scope, $implied, true ) ) {
				return sprintf( __( '%1$s %2$s abilities (included by the %3$s umbrella)', 'mcp-adapter' ), ucfirst( $operation ), $category, $umbrella );
			}
		}
		return sprintf( __( '%1$s %2$s abilities (explicit grant required)', 'mcp-adapter' ), ucfirst( $operation ), $category );
	}

	private static function event_label( string $event ): string {
		$labels = array(
			'boundary.oauth_token_issued' => __( 'Access token issued', 'mcp-adapter' ),
			'boundary.oauth_token_refreshed' => __( 'Access token refreshed', 'mcp-adapter' ),
			'boundary.oauth_token_revoked' => __( 'Access token revoked', 'mcp-adapter' ),
			'boundary.oauth_authorization_granted' => __( 'Authorization granted', 'mcp-adapter' ),
			'boundary.oauth_authorization_auto_approved' => __( 'Authorization automatically approved', 'mcp-adapter' ),
			'boundary.oauth_authorization_denied' => __( 'Authorization denied', 'mcp-adapter' ),
			'boundary.oauth_authorize_error' => __( 'Authorization request failed', 'mcp-adapter' ),
			'boundary.oauth_invalid_token' => __( 'Invalid token rejected', 'mcp-adapter' ),
		);
		return $labels[ $event ] ?? __( 'Connection event', 'mcp-adapter' );
	}
}
