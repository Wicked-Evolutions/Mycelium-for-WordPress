<?php
/**
 * Safety tab — migrated from SafetySettingsPage.
 *
 * Preserves every section, every form action, and every boundary log emission
 * from the legacy options-general.php?page=mcp-adapter-safety page:
 *
 *   1. Master toggle (off requires inner checkbox confirmation).
 *   2. Redaction keyword list — Bucket 1 read-only, Bucket 2 default-removal
 *      requires confirmation, Bucket 3 plain remove, custom-add input,
 *      restore defaults.
 *   3. Per-ability exemptions (Bucket 3 left, Bucket 2 right with confirm).
 *   4. Trusted proxy — Cloudflare preset / custom CIDR allowlist.
 *
 * All inline style="…" attributes from the legacy page have been lifted into
 * named CSS classes in assets/admin.css per Appendix B of the OAuth design
 * doc. The master-toggle warning panel still uses a tiny inline <script> to
 * show/hide the warning when the checkbox flips — that is behaviour, not
 * presentation, and is identical to the legacy implementation.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Admin\Tabs;

use WickedEvolutions\Mycelium\Admin\Pagination;

use WickedEvolutions\McpAdapter\Admin\AdapterAdminPage;
use WickedEvolutions\McpAdapter\Infrastructure\Observability\BoundaryEventEmitter;
use WickedEvolutions\McpAdapter\Settings\SafetySettingsRepository as Repo;

/**
 * Safety tab renderer + form handler (action-multiplexer).
 */
final class SafetyTab {

	/** Nonce action shared by every safety form on the tab. */
	public const NONCE_FORM = 'mcp_adapter_safety_save';

	/** @var array<string,string> Sanitized values retained after a validation failure. */
	private static array $draft = array();

	/** Explicit mutation outcome; never inferred from localized display text. */
	private static string $outcome = 'rejected';

	/**
	 * Process the multiplexed Safety form submission.
	 *
	 * Mirrors SafetySettingsPage::handle_save() exactly so existing audit
	 * trails and operator behaviour are preserved.
	 */
	public static function handle_save(): void {
		if ( ! isset( $_POST['mcp_safety_action'] ) ) {
			return;
		}
		// These are site options; the outer shell's network capability must not
		// accidentally grant a Network Admin authority over them.
		if ( is_network_admin() || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage safety settings.', 'mcp-adapter' ) );
		}
		$nonce = isset( $_POST['mcp_safety_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['mcp_safety_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_FORM ) ) {
			wp_die( esc_html__( 'The safety settings request could not be verified.', 'mcp-adapter' ) );
		}

		$action = sanitize_key( wp_unslash( $_POST['mcp_safety_action'] ) );
		$notice = '';
		self::$outcome = 'rejected';

		switch ( $action ) {
			case 'master_toggle':
				$notice = self::handle_master_toggle();
				break;
			case 'add_keyword':
				$notice = self::handle_add_keyword();
				break;
			case 'remove_custom_keyword':
				$notice = self::handle_remove_custom_keyword();
				break;
			case 'remove_default_keyword':
				$notice = self::handle_remove_default_keyword();
				break;
			case 'restore_defaults':
				$notice = self::handle_restore_defaults();
				break;
			case 'set_exemption':
				$notice = self::handle_set_exemption();
				break;
			case 'unset_exemption':
				$notice = self::handle_unset_exemption();
				break;
			case 'trusted_proxy':
				$notice = self::handle_trusted_proxy();
				break;
		}

		if ( 'rejected' === self::$outcome && function_exists( 'set_transient' ) ) {
			set_transient( self::draft_key(), self::safe_draft(), 300 );
		}
		$args = array( 'safety_result' => self::$outcome, 'msg' => rawurlencode( $notice ) );
		if ( in_array( $action, array( 'set_exemption', 'unset_exemption' ), true ) || ( isset( $_GET['mcp_protection_view'] ) && 'exceptions' === $_GET['mcp_protection_view'] ) ) {
			$args['mcp_protection_view'] = 'exceptions';
		}
		// Preserve the shell destination for all Network PRG outcomes.
		if ( isset( $_POST['mcp_section'] ) && 'network' === sanitize_key( wp_unslash( (string) $_POST['mcp_section'] ) ) ) {
			$args['mcp_section'] = 'network';
			$args['mycelium_area'] = 'settings';
		}
		wp_safe_redirect( AdapterAdminPage::tab_url( AdapterAdminPage::TAB_SAFETY, $args ) );
		exit;
	}

	/**
	 * Render the Safety tab body.
	 */
	public static function render(): void {
		if ( is_network_admin() || ! current_user_can( 'manage_options' ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'MCP data protection is a site setting and is read-only in this Network Admin context.', 'mcp-adapter' ) . '</p></div>';
			return;
		}
		$draft = function_exists( 'get_transient' ) ? get_transient( self::draft_key() ) : false;
		self::$draft = is_array( $draft ) ? $draft : array();
		if ( ! empty( self::$draft ) && function_exists( 'delete_transient' ) ) { delete_transient( self::draft_key() ); }
		$network_section = isset( $_GET['mcp_section'] ) && 'network' === sanitize_key( wp_unslash( (string) $_GET['mcp_section'] ) );
		$protection_view = isset( $_GET['mcp_protection_view'] ) ? sanitize_key( wp_unslash( (string) $_GET['mcp_protection_view'] ) ) : 'rules';
		if ( ! in_array( $protection_view, array( 'rules', 'exceptions' ), true ) ) { $protection_view = 'rules'; }
		if ( ! $network_section ) { echo '<header class="wp-mcp-adapter-page-heading"><h1>' . esc_html__( 'MCP Data Protection', 'mcp-adapter' ) . '</h1><p>' . esc_html__( 'Control how MCP response filtering protects secrets, contact information, and payment identifiers.', 'mcp-adapter' ) . '</p></header>'; }
		?>

		<?php
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Flash flag from PRG redirect.
		if ( ( isset( $_GET['safety_result'] ) && in_array( $_GET['safety_result'], array( 'saved', 'unchanged' ), true ) ) || ( isset( $_GET['updated'] ) && '1' === $_GET['updated'] ) ) :
			?>
			<div class="notice notice-success is-dismissible">
				<p><?php
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Flash flag from PRG redirect.
				echo esc_html( isset( $_GET['msg'] ) ? rawurldecode( wp_unslash( (string) $_GET['msg'] ) ) : __( 'Settings saved.', 'mcp-adapter' ) );
				?></p>
			</div>
			<?php
		endif;
		if ( isset( $_GET['safety_result'] ) && 'rejected' === $_GET['safety_result'] ) :
			?><div class="notice notice-error"><p><?php echo esc_html( isset( $_GET['msg'] ) ? rawurldecode( wp_unslash( (string) $_GET['msg'] ) ) : __( 'Settings were not changed.', 'mcp-adapter' ) ); ?></p></div><?php
		endif;
		// Settings → Network intentionally exposes only the advanced proxy
		// controls; the full safety URL remains the data-protection surface.
		if ( $network_section ) {
			echo '<header class="wp-mcp-adapter-page-heading"><h1>' . esc_html__( 'Network', 'mcp-adapter' ) . '</h1><p>' . esc_html__( 'Tell Mycelium which hosting proxy may supply the client IP used by MCP rate limits.', 'mcp-adapter' ) . '</p></header>';
			self::render_trusted_proxy_section();
			echo '<details class="wp-mcp-network-license"><summary>' . esc_html__( 'Product & license information', 'mcp-adapter' ) . '</summary><p>' . esc_html__( 'License status is informational and deferred for this build.', 'mcp-adapter' ) . '</p></details>';
			return;
		}
		self::render_master_toggle_section();
		$rules_url = AdapterAdminPage::tab_url( AdapterAdminPage::TAB_SAFETY, array( 'mcp_protection_view' => 'rules' ) );
		$exceptions_url = AdapterAdminPage::tab_url( AdapterAdminPage::TAB_SAFETY, array( 'mcp_protection_view' => 'exceptions' ) );
		echo '<nav class="wp-mcp-adapter-internal-tabs" aria-label="' . esc_attr( __( 'Data protection sections', 'mcp-adapter' ) ) . '"><a href="' . esc_url( $rules_url ) . '"' . ( 'rules' === $protection_view ? ' aria-current="page"' : '' ) . '>' . esc_html__( 'Filtering rules', 'mcp-adapter' ) . '</a><a href="' . esc_url( $exceptions_url ) . '"' . ( 'exceptions' === $protection_view ? ' aria-current="page"' : '' ) . '>' . esc_html__( 'Ability exceptions', 'mcp-adapter' ) . '</a></nav>';
		if ( 'exceptions' === $protection_view ) {
			self::render_exemptions_section();
			return;
		}
		self::render_keyword_list_section();
	}

	// ---------------------------------------------------------------------
	// Section renderers
	// ---------------------------------------------------------------------

	private static function render_master_toggle_section(): void {
		$enabled = Repo::is_master_enabled();
		?>
		<form method="post" action="" class="wp-mcp-adapter-card wp-mcp-protection-summary">
			<?php wp_nonce_field( self::NONCE_FORM, 'mcp_safety_nonce' ); ?>
			<input type="hidden" name="mcp_safety_action" value="master_toggle" />

			<div class="wp-mcp-setting-row wp-mcp-secrets-row"><div><strong><?php esc_html_e( 'Secrets are always filtered', 'mcp-adapter' ); ?></strong><p class="wp-mcp-adapter-hint"><?php esc_html_e( 'Passwords, API keys and tokens', 'mcp-adapter' ); ?></p></div><span class="wp-mcp-adapter-badge"><?php esc_html_e( 'Always on', 'mcp-adapter' ); ?></span></div>
			<details class="wp-mcp-secrets-details"><summary><?php esc_html_e( 'View protected secret fields', 'mcp-adapter' ); ?></summary><p class="wp-mcp-adapter-hint"><?php esc_html_e( 'Secrets cannot be removed or exempted.', 'mcp-adapter' ); ?></p><div class="wp-mcp-adapter-secrets-list"><?php echo esc_html( implode( ', ', Repo::bucket1_default_keywords() ) ); ?></div></details>
			<div class="wp-mcp-setting-row wp-mcp-contact-row"><div><h3><?php esc_html_e( 'Contact & payment filtering', 'mcp-adapter' ); ?></h3><p class="wp-mcp-adapter-hint"><?php esc_html_e( 'One setting for both configurable groups', 'mcp-adapter' ); ?></p></div><label class="wp-mcp-switch"><input type="checkbox" name="mcp_master_enabled" value="1" <?php checked( $enabled ); ?> id="mcp-master-toggle" aria-label="<?php esc_attr_e( 'Filter contact and payment fields', 'mcp-adapter' ); ?>" /><span id="mcp-master-state" data-on="<?php esc_attr_e( 'On', 'mcp-adapter' ); ?>" data-off="<?php esc_attr_e( 'Off', 'mcp-adapter' ); ?>"><?php echo esc_html( $enabled ? __( 'On', 'mcp-adapter' ) : __( 'Off', 'mcp-adapter' ) ); ?></span></label></div>

			<div id="mcp-master-warning" class="wp-mcp-adapter-warning <?php echo $enabled ? 'wp-mcp-adapter-is-hidden' : ''; ?>">
				<p class="wp-mcp-adapter-warning-title">⚠️ <?php esc_html_e( 'Disabling personal-data and payment-identifier filtering', 'mcp-adapter' ); ?></p>
				<p>
					<?php esc_html_e( 'When this is off, AI clients connected to your site will receive the full contents of every ability response — including email addresses, phone numbers, postal addresses, IP addresses, payment-related identifiers, and other personal data attached to your users and customers.', 'mcp-adapter' ); ?>
				</p>
				<p>
					<em><?php esc_html_e( 'Note: Authentication credentials, password hashes, API keys, and session tokens remain filtered regardless of this setting.', 'mcp-adapter' ); ?></em>
				</p>
				<p>
					<?php esc_html_e( 'If you handle personal data, payment data, or operate in a regulated industry, disabling personal-data filtering may put you out of compliance with GDPR, PCI-DSS, HIPAA, or similar laws.', 'mcp-adapter' ); ?>
				</p>
				<label class="wp-mcp-adapter-warning-confirm">
					<input type="checkbox" name="mcp_master_confirm" value="1" />
					<?php esc_html_e( 'I understand and accept the risk. Disable personal-data filtering.', 'mcp-adapter' ); ?>
				</label>
			</div>

			<p class="wp-mcp-adapter-submit-row" id="mcp-master-actions">
				<?php submit_button( __( 'Save response filtering', 'mcp-adapter' ), 'primary', 'submit', false ); ?>
			</p>
		</form>
		<script>
		(function(){
			var t = document.getElementById('mcp-master-toggle');
			var w = document.getElementById('mcp-master-warning');
			if (!t || !w) return;
			var initial = t.checked, actions = document.getElementById('mcp-master-actions'), state = document.getElementById('mcp-master-state');
			function sync(){
				if (actions) actions.hidden = t.checked === initial;
				if (state) state.textContent = state.getAttribute(t.checked ? 'data-on' : 'data-off');
				if (t.checked) { w.classList.add('wp-mcp-adapter-is-hidden'); }
				else { w.classList.remove('wp-mcp-adapter-is-hidden'); }
			}
			t.addEventListener('change', sync);
			sync();
		})();
		</script>
		<?php
	}

	private static function render_keyword_list_section(): void {
		$rules = self::filtered_keyword_rules();
		?>

		<details class="wp-mcp-add-keyword" <?php echo '' !== self::draft_value( 'mcp_keyword' ) ? 'open' : ''; ?>><summary class="button"><?php esc_html_e( 'Add keyword', 'mcp-adapter' ); ?></summary>
		<form method="post" action="" class="wp-mcp-adapter-add-keyword-form">
			<?php wp_nonce_field( self::NONCE_FORM, 'mcp_safety_nonce' ); ?>
			<input type="hidden" name="mcp_safety_action" value="add_keyword" />
			<label for="mcp-custom-keyword"><?php esc_html_e( 'Keyword', 'mcp-adapter' ); ?></label>
			<input id="mcp-custom-keyword" type="text" name="mcp_keyword" class="wp-mcp-adapter-keyword-input" placeholder="e.g. gravity_forms_secret" value="<?php echo esc_attr( self::draft_value( 'mcp_keyword' ) ); ?>" required />
			<label for="mcp-custom-bucket"><?php esc_html_e( 'Protection group', 'mcp-adapter' ); ?></label>
			<select id="mcp-custom-bucket" name="mcp_bucket">
				<option value="3"<?php echo '3' === self::draft_value( 'mcp_bucket', '3' ) ? ' selected' : ''; ?>><?php esc_html_e( 'Contact information', 'mcp-adapter' ); ?></option>
				<option value="2"<?php echo '2' === self::draft_value( 'mcp_bucket', '3' ) ? ' selected' : ''; ?>><?php esc_html_e( 'Payment / regulated', 'mcp-adapter' ); ?></option>
			</select>
			<?php submit_button( __( 'Add', 'mcp-adapter' ), 'secondary', 'submit', false ); ?>
		</form>
		<p class="wp-mcp-adapter-hint wp-mcp-adapter-hint--spaced">
			<?php esc_html_e( 'Secrets remain permanently filtered. Custom keywords apply to contact or payment data.', 'mcp-adapter' ); ?>
		</p>

		</details>
		<form method="get" class="wp-mcp-adapter-add-keyword-form">
			<input type="hidden" name="page" value="mcp-adapter"><input type="hidden" name="tab" value="safety"><input type="hidden" name="mycelium_area" value="abilities"><input type="hidden" name="per_page" value="<?php echo (int) $rules['per_page']; ?>">
			<label><?php esc_html_e( 'Search rules', 'mcp-adapter' ); ?> <input type="search" name="mcp_rule_query" value="<?php echo esc_attr( $rules['query'] ); ?>"></label>
			<label><?php esc_html_e( 'Protection group', 'mcp-adapter' ); ?> <select name="mcp_rule_group"><option value=""><?php esc_html_e( 'All groups', 'mcp-adapter' ); ?></option><option value="2"<?php echo '2' === $rules['group'] ? ' selected' : ''; ?>><?php esc_html_e( 'Payment / regulated', 'mcp-adapter' ); ?></option><option value="3"<?php echo '3' === $rules['group'] ? ' selected' : ''; ?>><?php esc_html_e( 'Contact information', 'mcp-adapter' ); ?></option></select></label>
			<label><?php esc_html_e( 'Rule state', 'mcp-adapter' ); ?> <select name="mcp_rule_state"><option value=""><?php esc_html_e( 'All states', 'mcp-adapter' ); ?></option><option value="default"<?php echo 'default' === $rules['state'] ? ' selected' : ''; ?>><?php esc_html_e( 'Default', 'mcp-adapter' ); ?></option><option value="custom"<?php echo 'custom' === $rules['state'] ? ' selected' : ''; ?>><?php esc_html_e( 'Custom', 'mcp-adapter' ); ?></option><option value="removed"<?php echo 'removed' === $rules['state'] ? ' selected' : ''; ?>><?php esc_html_e( 'Removed', 'mcp-adapter' ); ?></option></select></label>
			<?php submit_button( __( 'Filter', 'mcp-adapter' ), 'secondary', 'submit', false ); ?>
		</form>
		<p class="wp-mcp-adapter-hint"><?php echo esc_html( sprintf( __( '%d matching rules; showing page %d of %d.', 'mcp-adapter' ), $rules['total'], $rules['page'], $rules['pages'] ) ); ?></p>
		<table class="widefat striped wp-mcp-adapter-table wp-mcp-adapter-rules-table"><thead><tr><th><?php esc_html_e( 'Keyword', 'mcp-adapter' ); ?></th><th><?php esc_html_e( 'State', 'mcp-adapter' ); ?></th><th><?php esc_html_e( 'Action', 'mcp-adapter' ); ?></th></tr></thead><tbody>
		<?php foreach ( $rules['items'] as $rule ) : ?><tr class="<?php echo 'removed' === $rule['state'] ? 'wp-mcp-adapter-removed-row' : ''; ?>"><td><code class="<?php echo 'removed' === $rule['state'] ? 'wp-mcp-adapter-removed-keyword' : ''; ?>"><?php echo esc_html( $rule['keyword'] ); ?></code><small><?php echo esc_html( Repo::BUCKET_PAYMENT === $rule['bucket'] ? __( 'Payment / regulated', 'mcp-adapter' ) : __( 'Contact information', 'mcp-adapter' ) ); ?> · <?php echo esc_html( 'custom' === $rule['state'] ? __( 'Custom', 'mcp-adapter' ) : __( 'Default', 'mcp-adapter' ) ); ?></small></td><td><span class="wp-mcp-adapter-badge <?php echo 'removed' === $rule['state'] ? 'wp-mcp-adapter-badge--warning' : 'wp-mcp-adapter-badge--allowed'; ?>"><?php echo esc_html( 'removed' === $rule['state'] ? __( 'Excluded', 'mcp-adapter' ) : __( 'Filtered', 'mcp-adapter' ) ); ?></span></td><td><?php self::render_keyword_rule_action( $rule ); ?></td></tr><?php endforeach; ?>
		<?php if ( empty( $rules['items'] ) ) : ?><tr><td colspan="3"><em><?php esc_html_e( 'No rules match this filter.', 'mcp-adapter' ); ?></em></td></tr><?php endif; ?>
		</tbody></table>
		<?php self::render_keyword_pagination( $rules ); ?>


		<form method="post" action="" class="wp-mcp-adapter-restore-form">
			<?php wp_nonce_field( self::NONCE_FORM, 'mcp_safety_nonce' ); ?>
			<input type="hidden" name="mcp_safety_action" value="restore_defaults" />
			<?php submit_button(
				__( 'Restore default redaction lists', 'mcp-adapter' ),
				'secondary',
				'submit',
				false,
				array( 'onclick' => "return confirm('Restore both Bucket 2 and Bucket 3 to factory defaults? Custom additions and removed defaults will be cleared.')" )
			); ?>
		</form>
		<?php
	}

	private static function render_exemptions_section(): void {
		$abilities = self::list_public_abilities();
		$exempt_b3 = array_flip( Repo::get_exemptions( Repo::BUCKET_CONTACT ) );
		$exempt_b2 = array_flip( Repo::get_exemptions( Repo::BUCKET_PAYMENT ) );
		// Existing exceptions are the operating surface. Keep the full picker in
		// one searchable datalist instead of rendering every ability twice with
		// hundreds of immediate POST forms.
		echo '<h2>' . esc_html__( 'Ability exceptions', 'mcp-adapter' ) . '</h2><p>' . esc_html__( 'Exceptions affect field and pattern filtering for one ability; they do not grant MCP execution access or change WordPress, site-policy, approval, or OAuth scope checks.', 'mcp-adapter' ) . '</p>';
		foreach ( array( Repo::BUCKET_CONTACT => __( 'Contact data exceptions', 'mcp-adapter' ), Repo::BUCKET_PAYMENT => __( 'Payment and regulated data exceptions', 'mcp-adapter' ) ) as $bucket => $title ) {
			$existing = Repo::BUCKET_CONTACT === $bucket ? $exempt_b3 : $exempt_b2;
			echo '<section class="wp-mcp-adapter-exception-group"><h3>' . esc_html( $title ) . ' <span class="wp-mcp-adapter-hint">(' . esc_html( (string) count( $existing ) ) . ')</span></h3>';
			if ( empty( $existing ) ) { echo '<p class="wp-mcp-adapter-hint">' . esc_html__( 'No exceptions.', 'mcp-adapter' ) . '</p>'; }
			foreach ( array_keys( $existing ) as $name ) {
				echo '<form method="post" class="wp-mcp-adapter-inline-row"><code>' . esc_html( $name ) . '</code>'; wp_nonce_field( self::NONCE_FORM, 'mcp_safety_nonce' ); echo '<input type="hidden" name="mcp_safety_action" value="unset_exemption"><input type="hidden" name="mcp_ability" value="' . esc_attr( $name ) . '"><input type="hidden" name="mcp_bucket" value="' . esc_attr( (string) $bucket ) . '"><button type="submit" class="button-link-delete">' . esc_html__( 'Remove exception', 'mcp-adapter' ) . '</button></form>';
			}
			echo '<form method="post" class="wp-mcp-adapter-inline-row">'; wp_nonce_field( self::NONCE_FORM, 'mcp_safety_nonce' ); echo '<input type="hidden" name="mcp_safety_action" value="set_exemption"><input type="hidden" name="mcp_bucket" value="' . esc_attr( (string) $bucket ) . '"><label>' . esc_html__( 'Add exception', 'mcp-adapter' ) . ' <input name="mcp_ability" list="mcp-public-abilities" required></label>';
			if ( Repo::BUCKET_PAYMENT === $bucket ) { echo '<label class="wp-mcp-adapter-warning-confirm"><input type="checkbox" name="mcp_exempt_confirm" value="1" required> ' . esc_html__( 'I understand that adding the named ability weakens payment and regulated-data filtering for it.', 'mcp-adapter' ) . '</label>'; }
			echo '<button type="submit" class="button">' . esc_html__( 'Add', 'mcp-adapter' ) . '</button></form></section>';
		}
		echo '<datalist id="mcp-public-abilities">'; foreach ( $abilities as $name ) { echo '<option value="' . esc_attr( $name ) . '">'; } echo '</datalist>';
	}

	/** @return array{items:array<int,array{keyword:string,bucket:int,state:string}>,total:int,page:int,pages:int,per_page:int,query:string,group:string,state:string} */
	private static function filtered_keyword_rules(): array {
		$query = isset( $_GET['mcp_rule_query'] ) ? strtolower( trim( wp_unslash( (string) $_GET['mcp_rule_query'] ) ) ) : '';
		$group = isset( $_GET['mcp_rule_group'] ) ? sanitize_key( wp_unslash( (string) $_GET['mcp_rule_group'] ) ) : '3';
		$state = isset( $_GET['mcp_rule_state'] ) ? sanitize_key( wp_unslash( (string) $_GET['mcp_rule_state'] ) ) : '';
		$items = array();
		foreach ( array( Repo::BUCKET_PAYMENT, Repo::BUCKET_CONTACT ) as $bucket ) {
			$defaults = Repo::BUCKET_PAYMENT === $bucket ? Repo::bucket2_default_keywords() : Repo::bucket3_default_keywords();
			$removed = array_flip( Repo::get_removed_defaults( $bucket ) );
			foreach ( $defaults as $keyword ) { $items[] = array( 'keyword' => $keyword, 'bucket' => $bucket, 'state' => isset( $removed[ $keyword ] ) ? 'removed' : 'default' ); }
			foreach ( Repo::get_custom_keywords( $bucket ) as $keyword ) { $items[] = array( 'keyword' => $keyword, 'bucket' => $bucket, 'state' => 'custom' ); }
		}
		$items = array_values( array_filter( $items, static function ( array $item ) use ( $query, $group, $state ): bool {
			return ( '' === $query || false !== strpos( $item['keyword'], $query ) ) && ( '' === $group || (string) $item['bucket'] === $group ) && ( '' === $state || $item['state'] === $state );
		} ) );
		usort( $items, static fn( array $a, array $b ): int => $a['bucket'] <=> $b['bucket'] ?: strcmp( $a['keyword'], $b['keyword'] ) );
		$per_page = Pagination::page_size( $_GET['per_page'] ?? null );
		$total = count( $items ); $pages = max( 1, (int) ceil( $total / $per_page ) ); $page = max( 1, min( $pages, isset( $_GET['mcp_rule_page'] ) ? (int) $_GET['mcp_rule_page'] : 1 ) );
		return array( 'items' => array_slice( $items, ( $page - 1 ) * $per_page, $per_page ), 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $per_page, 'query' => $query, 'group' => $group, 'state' => $state );
	}

	/** @param array{keyword:string,bucket:int,state:string} $rule */
	private static function render_keyword_rule_action( array $rule ): void {
		$action = 'custom' === $rule['state'] ? 'remove_custom_keyword' : ( 'removed' === $rule['state'] ? 'add_keyword' : 'remove_default_keyword' );
		$label = 'custom' === $rule['state'] ? __( 'Remove', 'mcp-adapter' ) : ( 'removed' === $rule['state'] ? __( 'Restore', 'mcp-adapter' ) : __( 'Exclude', 'mcp-adapter' ) );
		echo '<form method="post" class="wp-mcp-adapter-row-form">'; wp_nonce_field( self::NONCE_FORM, 'mcp_safety_nonce' ); echo '<input type="hidden" name="mcp_safety_action" value="' . esc_attr( $action ) . '"><input type="hidden" name="mcp_keyword" value="' . esc_attr( $rule['keyword'] ) . '"><input type="hidden" name="mcp_bucket" value="' . esc_attr( (string) $rule['bucket'] ) . '">';
		if ( 'default' === $rule['state'] && Repo::BUCKET_PAYMENT === $rule['bucket'] ) { echo '<label><input type="checkbox" name="mcp_default_confirm" value="1" required> ' . esc_html__( 'Confirm payment-filtering impact', 'mcp-adapter' ) . '</label> '; }
		echo '<button type="submit" class="button' . ( 'default' === $rule['state'] ? ' button-link-delete' : '' ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/** @param array{page:int,pages:int,per_page:int,query:string,group:string,state:string} $rules */
	private static function render_keyword_pagination( array $rules ): void {
		$args = array( 'mycelium_area' => 'abilities', 'mcp_rule_query' => $rules['query'], 'mcp_rule_group' => $rules['group'], 'mcp_rule_state' => $rules['state'] );
		Pagination::render( $rules, AdapterAdminPage::tab_url( AdapterAdminPage::TAB_SAFETY, $args ), 'mcp_rule_page' );
	}

	private static function render_trusted_proxy_section(): void {
		$enabled   = '1' === self::draft_value( 'mcp_proxy_enabled', Repo::is_trusted_proxy_enabled() ? '1' : '0' );
		$mode      = self::draft_value( 'mcp_proxy_mode', Repo::get_trusted_proxy_mode() );
		$allowlist = self::draft_value( 'mcp_proxy_allowlist', Repo::get_trusted_proxy_allowlist_raw() );
		?>
		<section class="wp-mcp-adapter-network-setting">
		<div class="wp-mcp-setting-heading"><h2><?php esc_html_e( 'Trusted proxy', 'mcp-adapter' ); ?></h2><span class="wp-mcp-adapter-badge"><?php echo esc_html( Repo::is_trusted_proxy_enabled() ? __( 'On', 'mcp-adapter' ) : __( 'Off', 'mcp-adapter' ) ); ?></span></div>
		<form method="post" action="" class="wp-mcp-adapter-card" data-mcp-network-form data-review-label="<?php esc_attr_e( 'Review changes', 'mcp-adapter' ); ?>">
			<?php wp_nonce_field( self::NONCE_FORM, 'mcp_safety_nonce' ); ?>
			<input type="hidden" name="mcp_safety_action" value="trusted_proxy" />
			<input type="hidden" name="mcp_section" value="network" />
			<div class="wp-mcp-setting-row">
				<div><h3><?php esc_html_e( 'Identify client IPs behind a proxy', 'mcp-adapter' ); ?></h3><p class="wp-mcp-adapter-hint"><?php esc_html_e( 'Use trusted forwarding headers for rate limiting.', 'mcp-adapter' ); ?></p></div>
				<label class="wp-mcp-switch"><input type="checkbox" name="mcp_proxy_enabled" value="1" aria-label="<?php esc_attr_e( 'Enable trusted proxy IP detection', 'mcp-adapter' ); ?>" <?php checked( $enabled ); ?> /><span data-mcp-network-state data-on="<?php esc_attr_e( 'On', 'mcp-adapter' ); ?>" data-off="<?php esc_attr_e( 'Off', 'mcp-adapter' ); ?>"><?php echo esc_html( $enabled ? __( 'On', 'mcp-adapter' ) : __( 'Off', 'mcp-adapter' ) ); ?></span></label>
			</div>
			<div class="wp-mcp-network-fields">
				<label for="mcp-proxy-mode"><?php esc_html_e( 'Trusted source', 'mcp-adapter' ); ?></label>
				<select id="mcp-proxy-mode" name="mcp_proxy_mode"><option value="cloudflare" <?php selected( $mode, Repo::PROXY_MODE_CLOUDFLARE ); ?>><?php esc_html_e( 'Cloudflare preset', 'mcp-adapter' ); ?></option><option value="custom" <?php selected( $mode, Repo::PROXY_MODE_CUSTOM ); ?>><?php esc_html_e( 'Custom IP / CIDR allowlist', 'mcp-adapter' ); ?></option></select>
				<p class="wp-mcp-adapter-hint" data-mcp-cloudflare-hint><?php esc_html_e( 'Trust CF-Connecting-IP only when the request comes from a Cloudflare edge IP.', 'mcp-adapter' ); ?></p>
				<div data-mcp-custom-proxy><label for="mcp-proxy-allowlist"><?php esc_html_e( 'Trusted IP addresses', 'mcp-adapter' ); ?></label><textarea id="mcp-proxy-allowlist" name="mcp_proxy_allowlist" rows="4" class="wp-mcp-adapter-allowlist-textarea" placeholder="10.0.0.0/8&#10;192.168.1.1"><?php echo esc_textarea( $allowlist ); ?></textarea><p class="wp-mcp-adapter-hint"><?php esc_html_e( 'One IP or CIDR range per line. Lines starting with # are ignored.', 'mcp-adapter' ); ?></p></div>
			</div>
			<div class="wp-mcp-form-actions"><button type="reset" class="button"><?php esc_html_e( 'Discard', 'mcp-adapter' ); ?></button><button type="submit" class="button button-primary" data-mcp-network-review><?php esc_html_e( 'Save Trusted Proxy Settings', 'mcp-adapter' ); ?></button></div>
			<dialog class="wp-mcp-network-review" data-mcp-network-dialog aria-labelledby="mcp-network-review-heading"><h2 id="mcp-network-review-heading"><?php esc_html_e( 'Review network changes', 'mcp-adapter' ); ?></h2><p><?php esc_html_e( 'Trusted proxy configuration affects how request limits identify clients. Only trust proxy addresses you control.', 'mcp-adapter' ); ?></p><dl><dt><?php esc_html_e( 'Proxy IP detection', 'mcp-adapter' ); ?></dt><dd data-mcp-review-enabled></dd><dt><?php esc_html_e( 'Trusted source', 'mcp-adapter' ); ?></dt><dd data-mcp-review-mode></dd></dl><pre data-mcp-review-allowlist></pre><div class="wp-mcp-form-actions"><button type="button" class="button" data-mcp-network-cancel><?php esc_html_e( 'Back to editing', 'mcp-adapter' ); ?></button><button type="submit" class="button button-primary" data-mcp-network-save><?php esc_html_e( 'Save settings', 'mcp-adapter' ); ?></button></div></dialog>
		</form>
		<div class="wp-mcp-network-note"><strong><?php esc_html_e( 'Advanced network configuration', 'mcp-adapter' ); ?></strong><p class="wp-mcp-adapter-hint"><?php esc_html_e( 'Only trust proxy addresses that you control. This setting affects how request limits identify clients.', 'mcp-adapter' ); ?></p></div>
		</section>
		<?php
	}

	// ---------------------------------------------------------------------
	// Action handlers — copied verbatim from SafetySettingsPage so audit
	// trails (boundary events) and validation rules match exactly.
	// ---------------------------------------------------------------------

	private static function handle_master_toggle(): string {
		$desired   = isset( $_POST['mcp_master_enabled'] ) && '1' === $_POST['mcp_master_enabled'];
		$confirmed = isset( $_POST['mcp_master_confirm'] ) && '1' === $_POST['mcp_master_confirm'];

		$current = Repo::is_master_enabled();
		if ( $desired === $current ) {
			self::$outcome = 'unchanged';
			return __( 'No change to master toggle.', 'mcp-adapter' );
		}

		if ( ! $desired && ! $confirmed ) {
			self::$outcome = 'rejected';
			return __( 'Disabling personal-data filtering requires confirming the warning checkbox.', 'mcp-adapter' );
		}

		Repo::set_master_enabled( $desired );
		if ( Repo::is_master_enabled() !== $desired ) {
			self::$outcome = 'rejected';
			return __( 'The requested filtering state could not be saved. Existing protection remains active.', 'mcp-adapter' );
		}
		self::$outcome = 'saved';

		BoundaryEventEmitter::emit(
			self::observability_handler(),
			'boundary.master_toggle.changed',
			array(
				'severity' => $desired ? 'info' : 'warn',
				'user_id'  => (int) get_current_user_id(),
				'reason'   => $desired ? 'enabled' : 'disabled',
			)
		);

		return $desired
			? __( 'Personal-data filtering enabled.', 'mcp-adapter' )
			: __( 'Personal-data filtering disabled. Bucket 1 secrets remain redacted regardless.', 'mcp-adapter' );
	}

	private static function handle_add_keyword(): string {
		$keyword = isset( $_POST['mcp_keyword'] ) ? (string) wp_unslash( $_POST['mcp_keyword'] ) : '';
		$bucket  = isset( $_POST['mcp_bucket'] ) ? (int) $_POST['mcp_bucket'] : 0;

		if ( Repo::BUCKET_PAYMENT !== $bucket && Repo::BUCKET_CONTACT !== $bucket ) {
			self::$outcome = 'rejected';
			return __( 'Bucket must be 2 or 3.', 'mcp-adapter' );
		}

		$result = Repo::add_custom_keyword( $bucket, $keyword );
		if ( is_wp_error( $result ) ) {
			self::$outcome = 'rejected';
			return $result->get_error_message();
		}
		if ( ! self::keyword_is_active( $bucket, $keyword ) ) {
			return self::write_not_confirmed( __( 'The keyword change could not be confirmed after saving.', 'mcp-adapter' ) );
		}
		self::$outcome = $result ? 'saved' : 'unchanged';
		if ( ! $result ) { return __( 'Keyword already present.', 'mcp-adapter' ); }

		BoundaryEventEmitter::emit(
			self::observability_handler(),
			'boundary.redaction_keywords.changed',
			array(
				'severity'  => 'info',
				'user_id'   => (int) get_current_user_id(),
				'reason'    => 'add_custom',
				'name'      => sanitize_key( $keyword ),
				'dimension' => 'bucket_' . $bucket,
			)
		);

		return $result
			? __( 'Keyword added.', 'mcp-adapter' )
			: __( 'Keyword already present.', 'mcp-adapter' );
	}

	private static function handle_remove_custom_keyword(): string {
		$keyword = isset( $_POST['mcp_keyword'] ) ? (string) wp_unslash( $_POST['mcp_keyword'] ) : '';
		$bucket  = isset( $_POST['mcp_bucket'] ) ? (int) $_POST['mcp_bucket'] : 0;

		$result = Repo::remove_custom_keyword( $bucket, $keyword );
		if ( is_wp_error( $result ) ) {
			self::$outcome = 'rejected';
			return $result->get_error_message();
		}
		if ( self::keyword_is_custom( $bucket, $keyword ) ) {
			return self::write_not_confirmed( __( 'The custom-keyword removal could not be confirmed after saving.', 'mcp-adapter' ) );
		}
		self::$outcome = $result ? 'saved' : 'unchanged';
		if ( ! $result ) { return __( 'Keyword was not in the custom list.', 'mcp-adapter' ); }

		BoundaryEventEmitter::emit(
			self::observability_handler(),
			'boundary.redaction_keywords.changed',
			array(
				'severity'  => 'info',
				'user_id'   => (int) get_current_user_id(),
				'reason'    => 'remove_custom',
				'name'      => sanitize_key( $keyword ),
				'dimension' => 'bucket_' . $bucket,
			)
		);

		return $result
			? __( 'Custom keyword removed.', 'mcp-adapter' )
			: __( 'Keyword was not in the custom list.', 'mcp-adapter' );
	}

	private static function handle_remove_default_keyword(): string {
		$keyword   = isset( $_POST['mcp_keyword'] ) ? (string) wp_unslash( $_POST['mcp_keyword'] ) : '';
		$bucket    = isset( $_POST['mcp_bucket'] ) ? (int) $_POST['mcp_bucket'] : 0;
		$confirmed = isset( $_POST['mcp_default_confirm'] ) && '1' === $_POST['mcp_default_confirm'];

		if ( Repo::BUCKET_PAYMENT === $bucket && ! $confirmed ) {
			self::$outcome = 'rejected';
			return __( 'Removing a Bucket 2 default keyword requires confirming the warning checkbox.', 'mcp-adapter' );
		}

		$result = Repo::remove_default_keyword( $bucket, $keyword );
		if ( is_wp_error( $result ) ) {
			self::$outcome = 'rejected';
			return $result->get_error_message();
		}
		if ( ! self::keyword_is_removed_default( $bucket, $keyword ) ) {
			return self::write_not_confirmed( __( 'The default-keyword removal could not be confirmed after saving.', 'mcp-adapter' ) );
		}
		self::$outcome = $result ? 'saved' : 'unchanged';
		if ( ! $result ) { return __( 'Keyword was already removed.', 'mcp-adapter' ); }

		BoundaryEventEmitter::emit(
			self::observability_handler(),
			'boundary.redaction_keywords.changed',
			array(
				'severity'  => Repo::BUCKET_PAYMENT === $bucket ? 'warn' : 'info',
				'user_id'   => (int) get_current_user_id(),
				'reason'    => 'remove_default',
				'name'      => sanitize_key( $keyword ),
				'dimension' => 'bucket_' . $bucket,
			)
		);

		return $result
			? __( 'Default keyword removed. Restore defaults to bring it back.', 'mcp-adapter' )
			: __( 'Keyword was already removed.', 'mcp-adapter' );
	}

	private static function handle_restore_defaults(): string {
		Repo::restore_defaults();
		if ( ! self::defaults_restored() ) {
			return self::write_not_confirmed( __( 'Default restoration was not confirmed. Some custom or removed-default settings may remain.', 'mcp-adapter' ) );
		}
		self::$outcome = 'saved';

		BoundaryEventEmitter::emit(
			self::observability_handler(),
			'boundary.redaction_keywords.changed',
			array(
				'severity' => 'info',
				'user_id'  => (int) get_current_user_id(),
				'reason'   => 'restore_defaults',
			)
		);

		return __( 'Redaction lists restored to defaults.', 'mcp-adapter' );
	}

	private static function handle_set_exemption(): string {
		$ability   = isset( $_POST['mcp_ability'] ) ? (string) wp_unslash( $_POST['mcp_ability'] ) : '';
		$bucket    = isset( $_POST['mcp_bucket'] ) ? (int) $_POST['mcp_bucket'] : 0;
		$confirmed = isset( $_POST['mcp_exempt_confirm'] ) && '1' === $_POST['mcp_exempt_confirm'];

		if ( Repo::BUCKET_PAYMENT === $bucket && ! $confirmed ) {
			self::$outcome = 'rejected';
			return __( 'Exempting an ability from Bucket 2 requires confirming the warning checkbox.', 'mcp-adapter' );
		}

		$result = Repo::add_exemption( $bucket, $ability );
		if ( is_wp_error( $result ) ) {
			self::$outcome = 'rejected';
			return $result->get_error_message();
		}
		if ( ! self::exemption_exists( $bucket, $ability ) ) {
			return self::write_not_confirmed( __( 'The exemption could not be confirmed after saving.', 'mcp-adapter' ) );
		}
		self::$outcome = $result ? 'saved' : 'unchanged';
		if ( ! $result ) { return __( 'Ability was already exempt.', 'mcp-adapter' ); }

		BoundaryEventEmitter::emit(
			self::observability_handler(),
			'boundary.ability_exemption.changed',
			array(
				'severity'  => Repo::BUCKET_PAYMENT === $bucket ? 'warn' : 'info',
				'user_id'   => (int) get_current_user_id(),
				'reason'    => 'add',
				'name'      => sanitize_text_field( $ability ),
				'dimension' => 'bucket_' . $bucket,
			)
		);

		return $result
			? __( 'Exemption added.', 'mcp-adapter' )
			: __( 'Ability was already exempt.', 'mcp-adapter' );
	}

	private static function handle_unset_exemption(): string {
		$ability = isset( $_POST['mcp_ability'] ) ? (string) wp_unslash( $_POST['mcp_ability'] ) : '';
		$bucket  = isset( $_POST['mcp_bucket'] ) ? (int) $_POST['mcp_bucket'] : 0;

		$result = Repo::remove_exemption( $bucket, $ability );
		if ( is_wp_error( $result ) ) {
			self::$outcome = 'rejected';
			return $result->get_error_message();
		}
		if ( self::exemption_exists( $bucket, $ability ) ) {
			return self::write_not_confirmed( __( 'The exemption removal could not be confirmed after saving.', 'mcp-adapter' ) );
		}
		self::$outcome = $result ? 'saved' : 'unchanged';
		if ( ! $result ) { return __( 'Ability was not exempt.', 'mcp-adapter' ); }

		BoundaryEventEmitter::emit(
			self::observability_handler(),
			'boundary.ability_exemption.changed',
			array(
				'severity'  => 'info',
				'user_id'   => (int) get_current_user_id(),
				'reason'    => 'remove',
				'name'      => sanitize_text_field( $ability ),
				'dimension' => 'bucket_' . $bucket,
			)
		);

		return $result
			? __( 'Exemption removed.', 'mcp-adapter' )
			: __( 'Ability was not exempt.', 'mcp-adapter' );
	}

	private static function handle_trusted_proxy(): string {
		$enabled   = isset( $_POST['mcp_proxy_enabled'] ) && '1' === $_POST['mcp_proxy_enabled'];
		$mode      = isset( $_POST['mcp_proxy_mode'] ) ? sanitize_key( wp_unslash( $_POST['mcp_proxy_mode'] ) ) : Repo::PROXY_MODE_CLOUDFLARE;
		$allowlist = isset( $_POST['mcp_proxy_allowlist'] ) ? (string) wp_unslash( $_POST['mcp_proxy_allowlist'] ) : '';
		if ( ! in_array( $mode, array( Repo::PROXY_MODE_CLOUDFLARE, Repo::PROXY_MODE_CUSTOM ), true ) ) {
			self::$outcome = 'rejected';
			return __( 'Choose a valid trusted-proxy mode.', 'mcp-adapter' );
		}
		$lines     = preg_split( "/\r?\n/", $allowlist ) ?: array();
		$clean     = array();
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line || str_starts_with( $line, '#' ) ) {
				continue;
			}
			if ( ! self::valid_ip_or_cidr( $line ) ) {
				self::$outcome = 'rejected';
				return __( 'Each trusted-proxy entry must be a valid IP address or CIDR range.', 'mcp-adapter' );
			}
			$clean[] = $line;
		}
		$allowlist = implode( "\n", $clean );

		Repo::set_trusted_proxy_enabled( $enabled );
		Repo::set_trusted_proxy_mode( $mode );
		Repo::set_trusted_proxy_allowlist_raw( $allowlist );
		if ( Repo::is_trusted_proxy_enabled() !== $enabled || Repo::get_trusted_proxy_mode() !== $mode || Repo::get_trusted_proxy_allowlist_raw() !== $allowlist ) {
			self::$outcome = 'rejected';
			return __( 'Trusted proxy settings could not be verified after saving.', 'mcp-adapter' );
		}
		self::$outcome = 'saved';

		return __( 'Trusted proxy settings saved.', 'mcp-adapter' );
	}

	private static function valid_ip_or_cidr( string $value ): bool {
		$parts = explode( '/', $value, 2 );
		$ip = $parts[0];
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) { return false; }
		if ( 1 === count( $parts ) ) { return true; }
		if ( '' === $parts[1] || ! ctype_digit( $parts[1] ) ) { return false; }
		$max = false !== strpos( $ip, ':' ) ? 128 : 32;
		return (int) $parts[1] >= 0 && (int) $parts[1] <= $max;
	}

	private static function draft_key(): string { return 'mcp_safety_draft_' . (string) get_current_user_id(); }
	private static function draft_value( string $key, string $fallback = '' ): string { return self::$draft[ $key ] ?? $fallback; }
	/** @return array<string,string> */
	private static function safe_draft(): array {
		$out = array();
		// An unchecked checkbox is absent from POST, but still represents the
		// operator's explicit false choice for this form after validation fails.
		if ( isset( $_POST['mcp_safety_action'] ) && 'trusted_proxy' === $_POST['mcp_safety_action'] ) {
			$out['mcp_proxy_enabled'] = isset( $_POST['mcp_proxy_enabled'] ) && '1' === $_POST['mcp_proxy_enabled'] ? '1' : '0';
		}
		foreach ( array( 'mcp_keyword', 'mcp_bucket', 'mcp_proxy_enabled', 'mcp_proxy_mode', 'mcp_proxy_allowlist' ) as $key ) {
			if ( isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ) { $out[ $key ] = wp_unslash( $_POST[ $key ] ); }
		}
		return $out;
	}

	private static function write_not_confirmed( string $message ): string { self::$outcome = 'rejected'; return $message; }
	private static function normalized_keyword( string $value ): string { return substr( preg_replace( '/[^a-z0-9_\-\.]/', '', strtolower( trim( $value ) ) ) ?? '', 0, 64 ); }
	private static function normalized_ability( string $value ): string { return substr( preg_replace( '/[^a-zA-Z0-9_\-\/]/', '', trim( $value ) ) ?? '', 0, 191 ); }
	private static function keyword_is_active( int $bucket, string $keyword ): bool { return in_array( self::normalized_keyword( $keyword ), Repo::get_active_keywords( $bucket ), true ); }
	private static function keyword_is_custom( int $bucket, string $keyword ): bool { return in_array( self::normalized_keyword( $keyword ), Repo::get_custom_keywords( $bucket ), true ); }
	private static function keyword_is_removed_default( int $bucket, string $keyword ): bool { return in_array( self::normalized_keyword( $keyword ), Repo::get_removed_defaults( $bucket ), true ); }
	private static function exemption_exists( int $bucket, string $ability ): bool { return in_array( self::normalized_ability( $ability ), Repo::get_exemptions( $bucket ), true ); }
	private static function defaults_restored(): bool {
		return array() === Repo::get_custom_keywords( Repo::BUCKET_PAYMENT )
			&& array() === Repo::get_custom_keywords( Repo::BUCKET_CONTACT )
			&& array() === Repo::get_removed_defaults( Repo::BUCKET_PAYMENT )
			&& array() === Repo::get_removed_defaults( Repo::BUCKET_CONTACT );
	}

	/**
	 * MCP-public ability names, sorted, namespaced.
	 *
	 * @return string[]
	 */
	private static function list_public_abilities(): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}
		$abilities = wp_get_abilities();
		$names     = array();
		foreach ( $abilities as $ability ) {
			if ( ! self::is_mcp_public( $ability ) ) {
				continue;
			}
			$names[] = $ability->get_name();
		}
		sort( $names );
		return $names;
	}

	private static function is_mcp_public( \WP_Ability $ability ): bool {
		if ( method_exists( $ability, 'get_show_in_rest' ) ) {
			$show = $ability->get_show_in_rest();
			if ( null !== $show ) {
				return (bool) $show;
			}
		}
		$meta = $ability->get_meta();
		if ( isset( $meta['show_in_rest'] ) ) {
			return (bool) $meta['show_in_rest'];
		}
		return (bool) ( $meta['mcp']['public'] ?? false );
	}

	/**
	 * Same lookup hook the legacy SafetySettingsPage used: settings writes
	 * happen in admin context where the typed handler is not wired, so the
	 * BoundaryEventEmitter falls back to its action-hook path.
	 */
	private static function observability_handler(): ?\WickedEvolutions\McpAdapter\Infrastructure\Observability\Contracts\McpObservabilityHandlerInterface {
		return null;
	}
}
