<?php
/**
 * Nonpersisting Fluent Forms entry exports with authenticated delivery.
 *
 * @package WickedEvolutions\Mycelium
 */

declare( strict_types=1 );

namespace WickedEvolutions\Mycelium\Integrations\FluentForms;

use FluentForm\App\Models\Form;
use FluentForm\App\Modules\Acl\Acl;
use WickedEvolutions\McpAdapter\Admin\PermissionManager;
use WickedEvolutions\McpAdapter\Auth\OAuth\McpResourcePath;
use WickedEvolutions\McpAdapter\Auth\OAuth\OAuthRequestContext;
use WickedEvolutions\McpAdapter\Auth\OAuth\OAuthScopeEnforcer;
use WickedEvolutions\McpAdapter\Auth\OAuth\SelectedRoleEnforcer;
use WickedEvolutions\McpAdapter\Auth\OAuth\TokenStore;

defined( 'ABSPATH' ) || exit;

final class EntryExport {
	public const ABILITY = 'fluent-forms/export-entries';
	public const ACTION  = 'mycelium_fluent_forms_entry_export';
	public const LIMIT   = 100;
	public const TTL     = 600;

	private const MAX_ROW_BYTES   = 65536;
	private const MAX_TOTAL_BYTES = 2097152;
	private const MAX_OUTPUT_BYTES = 3145728;
	private const MAX_URL_BYTES   = 4096;

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'serve' ) );
		// In WordPress 7.1, the REST controller calls this before coercing
		// values. An invalid optional filter must never become an empty one.
		add_filter( 'wp_ability_validate_input', array( self::class, 'validate_ability_input' ), 10, 3 );
	}

	public static function validate_ability_input( $valid, $input, string $ability ) {
		if ( true !== $valid || self::ABILITY !== $ability ) {
			return $valid;
		}
		$parsed = self::parse_filters( (array) $input );
		return is_wp_error( $parsed ) ? $parsed : $valid;
	}

	public static function issue( array $input ): array|\WP_Error {
		$filters = self::parse_filters( $input );
		if ( is_wp_error( $filters ) ) {
			return $filters;
		}
		try {
			$uid  = get_current_user_id();
			$site = get_current_blog_id();
			if ( ! self::authorized( $filters, $uid ) || get_current_blog_id() !== $site ) {
				return self::denied();
			}
			$endpoint = self::endpoint();
			$key      = self::key();
			if ( null === $endpoint || null === $key ) {
				return self::error( 'fluent_forms_export_unavailable', 'Private export delivery is unavailable on this site.', 503 );
			}
			$token_id = OAuthRequestContext::token_id();
			$binding  = null;
			if ( OAuthRequestContext::is_oauth_request() ) {
				$grant = null === $token_id ? null : self::live_grant( $token_id, $uid );
				if ( null === $grant
					|| $grant->client_id !== OAuthRequestContext::client_id()
					|| $grant->selected_role !== OAuthRequestContext::selected_role() ) {
					return self::denied();
				}
				$binding = self::grant_binding( $grant );
			}
			$rows = self::rows( $filters, false );
			$snapshot = self::snapshot( $rows );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}
			$expires = time() + self::TTL;
			$claims  = array(
				'v'       => 1,
				'user'    => $uid,
				'site'    => $site,
				'origin'  => hash( 'sha256', $endpoint ),
				'expires' => $expires,
				'filters' => $filters,
				'ids'     => array_map( 'intval', array_column( $rows, 'id' ) ),
				'digest'  => $snapshot,
				'token'   => $token_id,
				'grant'   => $binding,
			);
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$ticket = sodium_bin2base64(
				$nonce . sodium_crypto_secretbox( json_encode( $claims, JSON_THROW_ON_ERROR ), $nonce, $key ),
				SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING
			);
			$url = add_query_arg( array( 'action' => self::ACTION, 'ticket' => $ticket ), $endpoint );
			if ( strlen( $url ) > self::MAX_URL_BYTES ) {
				return self::error( 'fluent_forms_export_too_large', 'This selection exceeds the private link limit. Use a narrower filter.', 413 );
			}
			return array(
				'form_id'      => $filters['form_id'],
				'format'       => $filters['format'],
				'download_url' => $url,
				'expires_at'   => gmdate( 'Y-m-d H:i:s', $expires ),
				'count'        => count( $rows ),
			);
		} catch ( \Throwable $e ) {
			return self::error( 'fluent_forms_export_unavailable', 'The private export could not be prepared.', 503 );
		}
	}

	/**
	 * Reauthorize the download and render to memory. This is never an ability
	 * or a public callback and its returned bytes never enter the registry.
	 */
	public static function download( string $ticket ): array|\WP_Error {
		$restricted_context = false;
		try {
			$uid = get_current_user_id();
			if ( $uid < 1 || OAuthRequestContext::is_oauth_request()
				|| $uid !== wp_validate_auth_cookie( '', 'logged_in' ) ) {
				return self::denied();
			}
			$endpoint = self::endpoint();
			$key      = self::key();
			if ( null === $endpoint || ! self::on_endpoint_origin( $endpoint )
				|| null === $key || '' === $ticket || strlen( $ticket ) > self::MAX_URL_BYTES
				|| ! preg_match( '/^[A-Za-z0-9_-]+$/D', $ticket ) ) {
				return self::denied();
			}
			$raw = sodium_base642bin( $ticket, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
			$nonce_size = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
			if ( strlen( $raw ) <= $nonce_size + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
				return self::denied();
			}
			$plain = sodium_crypto_secretbox_open( substr( $raw, $nonce_size ), substr( $raw, 0, $nonce_size ), $key );
			$claims = false === $plain ? null : json_decode( $plain, true, 16, JSON_THROW_ON_ERROR );
			$now = time();
			if ( ! is_array( $claims ) || 1 !== ( $claims['v'] ?? null )
				|| $uid !== ( $claims['user'] ?? null ) || get_current_blog_id() !== ( $claims['site'] ?? null )
				|| hash( 'sha256', $endpoint ) !== ( $claims['origin'] ?? null )
				|| ! is_int( $claims['expires'] ?? null ) || $claims['expires'] <= $now || $claims['expires'] > $now + self::TTL
				|| ! is_array( $claims['filters'] ?? null ) || ! is_array( $claims['ids'] ?? null )
				|| ! is_string( $claims['digest'] ?? null ) ) {
				return self::denied();
			}
			$filters = self::parse_filters( $claims['filters'] );
			if ( is_wp_error( $filters ) || ( array() !== $claims['ids'] && null === self::ids( $claims['ids'] ) ) ) {
				return self::denied();
			}
			if ( null !== ( $claims['token'] ?? null ) ) {
				$token = $claims['token'];
				$grant = is_int( $token ) ? self::live_grant( $token, $uid ) : null;
				if ( null === $grant || self::grant_binding( $grant ) !== ( $claims['grant'] ?? null ) ) {
					return self::denied();
				}
				// Reapply the narrower consent context only while validating
				// and reading. WordPress identity is still the cookie user.
				OAuthRequestContext::set(
					$uid,
					array_filter( explode( ' ', $grant->scope ) ),
					$grant->resource,
					$grant->client_id,
					$token,
					$grant->selected_role
				);
				$restricted_context = true;
			}
			if ( ! self::authorized( $filters, $uid ) || get_current_blog_id() !== $claims['site'] || self::endpoint() !== $endpoint ) {
				return self::denied();
			}
			// Never add rows that became eligible after the ticket was issued.
			$filters['submission_ids'] = $claims['ids'];
			$rows = array() === $claims['ids'] ? array() : self::rows( $filters, true );
			$snapshot = self::snapshot( $rows );
			if ( is_wp_error( $snapshot ) || ! hash_equals( $claims['digest'], $snapshot ) ) {
				return self::error( 'fluent_forms_export_changed', 'The selected entries changed. Request a new export.', 409 );
			}
			return self::render( $rows, $filters );
		} catch ( \Throwable $e ) {
			return self::denied();
		} finally {
			if ( $restricted_context ) {
				OAuthRequestContext::reset();
			}
		}
	}

	public static function serve(): void {
		if ( headers_sent() || (int) ob_get_length() > 0 ) {
			exit;
		}
		nocache_headers();
		header( 'Cache-Control: no-store, private, max-age=0' );
		header( 'Vary: Cookie', false );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: no-referrer' );
		if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			header( 'Allow: GET' );
			wp_die( 'Private exports require a GET request.', '', array( 'response' => 405 ) );
		}
		$ticket = isset( $_GET['ticket'] ) && is_string( $_GET['ticket'] ) ? wp_unslash( $_GET['ticket'] ) : '';
		ob_start();
		try {
			$file = self::download( $ticket );
		} finally {
			$unexpected = ob_get_clean();
		}
		if ( headers_sent() ) {
			exit;
		}
		if ( '' !== $unexpected ) {
			wp_die( 'The private export response could not be prepared.', '', array( 'response' => 503 ) );
		}
		if ( is_wp_error( $file ) ) {
			wp_die( esc_html( $file->get_error_message() ), '', array( 'response' => $file->get_error_data()['status'] ) );
		}
		header( 'Content-Type: ' . $file['content_type'] );
		header( 'Content-Disposition: attachment; filename="' . $file['filename'] . '"' );
		echo $file['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generated CSV or JSON attachment.
		exit;
	}

	private static function authorized( array $filters, int $uid ): bool {
		if ( $uid < 1 || ! defined( 'FLUENTFORM_VERSION' ) || ! current_user_can( 'manage_options' )
			|| ! fluent_abilities_user_can( 'forms', 'read' ) || ! fluent_abilities_module_enabled( 'forms' )
			|| ! function_exists( 'mycelium_permission_gate' )
			|| true !== ( mycelium_permission_gate() )( self::ABILITY, 'forms', 'read' ) ) {
			return false;
		}
		$ability = wp_get_ability( self::ABILITY );
		if ( ! $ability instanceof \WP_Ability || true !== $ability->check_permissions( $filters )
			|| true !== ( $ability->get_meta()['mcp']['public'] ?? false )
			|| ! PermissionManager::is_enabled( self::ABILITY ) ) {
			return false;
		}
		if ( OAuthRequestContext::is_oauth_request() ) {
			if ( $uid !== OAuthRequestContext::user_id() || null !== OAuthScopeEnforcer::check( $ability ) ) {
				return false;
			}
			$role = OAuthRequestContext::selected_role();
			if ( '' !== $role ) {
				$user = wp_get_current_user();
				$caps = SelectedRoleEnforcer::role_capabilities( $role );
				if ( ! in_array( $role, $user->roles, true ) || empty( $caps['manage_options'] ) || empty( $caps['fluent_forms_read'] )
					|| false === has_filter( 'user_has_cap', array( SelectedRoleEnforcer::class, 'apply' ) ) ) {
					return false;
				}
			}
		}
		if ( ! is_callable( array( Acl::class, 'hasPermission' ) )
			|| ! is_callable( array( Form::class, 'find' ) )
			|| ! Acl::hasPermission( 'fluentform_entries_viewer', $filters['form_id'] ) ) {
			return false;
		}
		$form = Form::find( $filters['form_id'] );
		return is_object( $form ) && (int) $form->id === $filters['form_id'] && get_current_user_id() === $uid;
	}

	private static function live_grant( int $token, int $uid ): ?object {
		$row = TokenStore::lookup_active_access_grant( $token, $uid );
		return $row && hash_equals( rest_url( McpResourcePath::PATH ), $row->resource ) ? $row : null;
	}

	private static function grant_binding( object $grant ): string {
		return hash( 'sha256', json_encode( array( $grant->client_id, $grant->resource, $grant->selected_role, $grant->scope, $grant->created_at ), JSON_THROW_ON_ERROR ) );
	}

	private static function endpoint(): ?string {
		$url = admin_url( 'admin-post.php' );
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] )
			|| isset( $parts['query'] ) || isset( $parts['fragment'] )
			|| 'admin-post.php' !== basename( $parts['path'] ?? '' ) ) {
			return null;
		}
		if ( 'https' !== ( $parts['scheme'] ?? '' )
			&& ( 'http' !== ( $parts['scheme'] ?? '' ) || ! in_array( strtolower( $parts['host'] ), array( 'localhost', '127.0.0.1', '[::1]' ), true ) ) ) {
			return null;
		}
		return $url;
	}

	private static function on_endpoint_origin( string $endpoint ): bool {
		$parts = wp_parse_url( $endpoint );
		$host = $_SERVER['HTTP_HOST'] ?? null;
		if ( ! is_array( $parts ) || ! is_string( $host ) || empty( $parts['host'] ) ) {
			return false;
		}
		$scheme = is_ssl() ? 'https' : 'http';
		$actual = wp_parse_url( $scheme . '://' . $host );
		if ( ! is_array( $actual ) || empty( $actual['host'] ) || isset( $actual['path'] )
			|| isset( $actual['query'] ) || isset( $actual['fragment'] )
			|| isset( $actual['user'] ) || isset( $actual['pass'] ) ) {
			return false;
		}
		$default_port = 'https' === $scheme ? 443 : 80;
		return $scheme === $parts['scheme'] && strtolower( $actual['host'] ) === strtolower( $parts['host'] )
			&& ( $actual['port'] ?? $default_port ) === ( $parts['port'] ?? $default_port );
	}

	private static function key(): ?string {
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return null;
		}
		$auth_key  = defined( 'AUTH_KEY' ) ? AUTH_KEY : get_site_option( 'auth_key', '' );
		$auth_salt = defined( 'AUTH_SALT' ) ? AUTH_SALT : get_site_option( 'auth_salt', '' );
		// wp_salt() can initialize missing options. This read-only operation
		// requires secrets that WordPress has already configured.
		if ( ! is_string( $auth_key ) || ! is_string( $auth_salt ) || $auth_key === $auth_salt
			|| strlen( trim( $auth_key ) ) < 32 || strlen( trim( $auth_salt ) ) < 32 ) {
			return null;
		}
		return hash_hkdf( 'sha256', $auth_key . "\0" . $auth_salt, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'mycelium:fluent-forms:entry-export:v1' );
	}

	private static function positive_id( $value ): int {
		if ( ! is_int( $value ) && ( ! is_string( $value ) || ! preg_match( '/^[1-9][0-9]*$/D', $value ) ) ) {
			return 0;
		}
		return (int) filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
	}

	private static function ids( $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || ! $value || count( $value ) > self::LIMIT ) {
			return null;
		}
		$ids = array_map( array( self::class, 'positive_id' ), $value );
		return in_array( 0, $ids, true ) || count( array_unique( $ids ) ) !== count( $ids ) ? null : $ids;
	}

	private static function parse_filters( array $input ): array|\WP_Error {
		$known = array( 'form_id', 'format', 'date_from', 'date_to', 'status', 'submission_ids' );
		if ( array_diff( array_keys( $input ), $known ) ) {
			return self::error( 'ability_invalid_input', 'Use only declared entry export filters.', 400 );
		}
		$form = self::positive_id( $input['form_id'] ?? null );
		$format = $input['format'] ?? null;
		if ( in_array( $format, array( 'xls', 'pdf' ), true ) ) {
			return self::error( 'fluent_forms_export_format_unsupported', 'Private downloads support CSV and JSON.', 400 );
		}
		if ( ! $form || ! in_array( $format, array( 'csv', 'json' ), true ) ) {
			return self::error( 'ability_invalid_input', 'A positive form_id and csv or json format are required.', 400 );
		}
		$out = array( 'form_id' => $form, 'format' => $format );
		foreach ( array( 'date_from', 'date_to' ) as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$date = $input[ $key ];
			if ( ! is_string( $date ) || ! preg_match( '/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $parts )
				|| ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
				return self::error( 'ability_invalid_input', 'Use valid YYYY-MM-DD dates for entry filters.', 400 );
			}
			$out[ $key ] = $date;
		}
		if ( isset( $out['date_from'], $out['date_to'] ) && $out['date_from'] > $out['date_to'] ) {
			return self::error( 'ability_invalid_input', 'The start date must be on or before the end date.', 400 );
		}
		if ( array_key_exists( 'status', $input ) ) {
			if ( ! in_array( $input['status'], array( 'unread', 'read', 'spam', 'trashed' ), true ) ) {
				return self::error( 'ability_invalid_input', 'Use a supported entry status or omit the status filter.', 400 );
			}
			$out['status'] = $input['status'];
		}
		if ( array_key_exists( 'submission_ids', $input ) ) {
			$ids = self::ids( $input['submission_ids'] );
			if ( null === $ids ) {
				return self::error( 'ability_invalid_input', 'Select between 1 and 100 distinct positive submission IDs, or omit the filter.', 400 );
			}
			$out['submission_ids'] = $ids;
		}
		return $out;
	}

	private static function rows( array $filters, bool $include_body ): array {
		global $wpdb;
		$where = array( 'form_id = %d' );
		$params = array( $wpdb->prefix . 'fluentform_submissions', $filters['form_id'] );
		foreach ( array( 'status' => 'status = %s', 'date_from' => 'created_at >= %s', 'date_to' => 'created_at <= %s' ) as $key => $condition ) {
			if ( isset( $filters[ $key ] ) ) {
				$where[]  = $condition;
				$params[] = $filters[ $key ] . ( 'date_from' === $key ? ' 00:00:00' : ( 'date_to' === $key ? ' 23:59:59' : '' ) );
			}
		}
		if ( isset( $filters['submission_ids'] ) ) {
			$ids = $filters['submission_ids'];
			$where[] = 'id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$params = array_merge( $params, $ids );
		}
		$max_row = self::MAX_ROW_BYTES;
		$columns = "id, serial_number, status, created_at, updated_at, OCTET_LENGTH(response) AS response_bytes, CASE WHEN OCTET_LENGTH(response) <= {$max_row} THEN SHA2(response, 256) END AS response_digest";
		if ( $include_body ) {
			$columns .= ", CASE WHEN OCTET_LENGTH(response) <= {$max_row} THEN response END AS response";
		}
		$conditions = implode( ' AND ', $where );
		$params[] = self::LIMIT + 1;
		$suppressed = $wpdb->suppress_errors( true );
		try {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$columns} FROM %i WHERE {$conditions} ORDER BY id ASC LIMIT %d", $params ), ARRAY_A );
			if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
				throw new \RuntimeException( 'Export lookup failed.' );
			}
			return $rows;
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}

	private static function snapshot( array $rows ): string|\WP_Error {
		$records = array();
		$bytes = 0;
		foreach ( $rows as $item ) {
			$bytes += (int) $item['response_bytes'];
			if ( count( $rows ) > self::LIMIT || $bytes > self::MAX_TOTAL_BYTES
				|| ! is_string( $item['response_digest'] ) || ! preg_match( '/^[a-f0-9]{64}$/D', $item['response_digest'] ) ) {
				return self::error( 'fluent_forms_export_too_large', 'The export exceeds 100 entries or the private data size limit. Use a narrower filter.', 413 );
			}
			$records[] = array( (int) $item['id'], (int) $item['serial_number'], $item['status'], $item['created_at'], $item['updated_at'], $item['response_digest'] );
		}
		return hash( 'sha256', json_encode( $records, JSON_THROW_ON_ERROR ) );
	}

	private static function render( array $rows, array $filters ): array {
		$csv = 'csv' === $filters['format'];
		$stream = fopen( 'php://memory', 'w+' );
		if ( false === $stream ) {
			throw new \RuntimeException( 'Export output unavailable.' );
		}
		try {
			if ( $csv ) {
				self::write_csv( $stream, array( 'id', 'serial_number', 'status', 'created_at', 'response' ) );
			} else {
				self::write( $stream, '[' );
			}
			foreach ( $rows as $index => $row ) {
				// Decode at most one bounded record at a time.
				$response = json_decode( $row['response'], false, 64, JSON_THROW_ON_ERROR );
				$entry = array(
					'id'            => (int) $row['id'],
					'serial_number' => (int) $row['serial_number'],
					'status'        => $row['status'],
					'created_at'    => $row['created_at'],
					'response'      => $response,
				);
				if ( $csv ) {
					$entry['response'] = json_encode( $response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
					self::write_csv( $stream, array_map( array( self::class, 'csv_cell' ), $entry ) );
				} else {
					$json = json_encode( $entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
					self::write( $stream, ( 0 === $index ? '' : ',' ) . $json );
				}
				if ( ftell( $stream ) > self::MAX_OUTPUT_BYTES ) {
					throw new \RuntimeException( 'Export size limit exceeded.' );
				}
			}
			if ( ! $csv ) {
				self::write( $stream, ']' );
			}
			rewind( $stream );
			$body = stream_get_contents( $stream );
			if ( false === $body ) {
				throw new \RuntimeException( 'Export output unavailable.' );
			}
		} finally {
			fclose( $stream );
		}
		return array(
			'content_type' => $csv ? 'text/csv; charset=UTF-8' : 'application/json; charset=UTF-8',
			'filename'     => sprintf( 'form-%d-entries.%s', $filters['form_id'], $filters['format'] ),
			'body'         => $body,
		);
	}

	private static function write_csv( $stream, array $data ): void {
		if ( false === fputcsv( $stream, $data, ',', '"', '' ) ) {
			throw new \RuntimeException( 'Export output unavailable.' );
		}
	}

	private static function write( $stream, string $data ): void {
		if ( strlen( $data ) !== fwrite( $stream, $data ) ) {
			throw new \RuntimeException( 'Export output unavailable.' );
		}
	}

	private static function csv_cell( $value ): string {
		$value = (string) $value;
		// Prevent formula evaluation, including whitespace and full-width
		// characters recognized by spreadsheet applications.
		return 0 !== preg_match( '/^(?:[\\t\\r\\n]|[\\p{Z}\\x00-\\x20\\x{FEFF}]*[=+@\\-\\x{FF1D}\\x{FF0B}\\x{FF0D}\\x{FF20}])/u', $value )
			? "'" . $value
			: $value;
	}

	private static function denied(): \WP_Error {
		return self::error( 'fluent_forms_export_denied', 'This private export is unavailable. Sign in as the original user or request a new link.', 403 );
	}

	private static function error( string $code, string $message, int $status ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
