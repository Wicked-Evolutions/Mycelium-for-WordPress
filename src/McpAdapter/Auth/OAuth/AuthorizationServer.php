<?php
/**
 * OAuth 2.1 Authorization Server — top-level coordinator.
 *
 * Registers:
 * - DB schema migration (four kl_oauth_* tables, InnoDB)
 * - Pre-WP discovery route interception (init priority 0)
 * - REST endpoints (register, token, revoke)
 * - Bearer token validation (determine_current_user priority 20)
 * - OAuthHostAllowlist build at plugins_loaded
 *
 * Global helper functions defined here (in this file's namespace) to avoid
 * polluting plugin's primary namespace:
 *   \oauth_client_ip()              — trusted-proxy-aware client IP
 *   \oauth_is_https()               — scheme detection (H.2.5)
 *   \oauth_read_auth_header()       — Authorization header recovery (H.2.6)
 *   \oauth_log_boundary()           — metadata-only boundary event (H.4.3)
 *   \oauth_is_mcp_resource_request() — bearer-auth gate (C-1, H.1.2)
 *   \token_error()                  — RFC 6749 §5.2 error response (H.3.7)
 *   \token_success()                — RFC 6749 §5.1 success response (H.3.7)
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter\Auth\OAuth
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth;

use WickedEvolutions\McpAdapter\Admin\Bridges\AuthHeaderProbe;
use WickedEvolutions\McpAdapter\Admin\Bridges\BoundaryAuditBuffer;
use WickedEvolutions\McpAdapter\Auth\OAuth\Endpoints\AuthorizeEndpoint;
use WickedEvolutions\McpAdapter\Auth\OAuth\Endpoints\RegisterEndpoint;
use WickedEvolutions\McpAdapter\Auth\OAuth\Endpoints\TokenEndpoint;
use WickedEvolutions\McpAdapter\Auth\OAuth\Endpoints\RevokeEndpoint;

/**
 * Boot and coordinate the OAuth 2.1 authorization server.
 */
final class AuthorizationServer {

	/** REST namespace shared with the MCP adapter. */
	private const REST_NS = 'mcp';

	private static bool $booted = false;

	/** Verified OAuth storage readiness for this request. */
	private static ?bool $schema_ready = null;

	/** Storage outage captured during determine_current_user for REST auth. */
	private static ?\WP_Error $bearer_storage_error = null;

	/** Register all WordPress hooks. Called once from the main plugin file. */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		// Load global-namespace OAuth helper functions (oauth_client_ip, token_error, etc.).
		require_once __DIR__ . '/helpers.php';

		// Build host allowlist at plugins_loaded (multisite blogs table available).
		add_action( 'plugins_loaded', [ OAuthHostAllowlist::class, 'build' ], 5 );

		// DB schema migration.
		add_action( 'plugins_loaded', [ self::class, 'maybe_run_migration' ], 10 );

		// Pre-WP route interception for .well-known and /oauth/authorize.
		add_action( 'init', [ self::class, 'intercept_pre_wp_routes' ], 0 );

		// REST routes for DCR, token, revoke.
		add_action( 'rest_api_init', [ self::class, 'register_rest_routes' ] );

		// Bearer token authentication (priority 20 — after WP core's auth).
		add_filter( 'determine_current_user', [ self::class, 'authenticate_bearer' ], 20 );
		// Run after core REST auth callbacks, which may be what first triggers
		// determine_current_user and captures a bearer storage outage.
		add_filter( 'rest_authentication_errors', [ self::class, 'rest_authentication_error' ], 1000 );

		// #88: downgrade effective caps to the operator-selected role for the
		// OAuth-bound user when the request carries a token issued from
		// interactive consent. Filter is registered unconditionally — it
		// fast-paths to pass-through when the request is not OAuth or when
		// no role downgrade was selected.
		add_filter( 'user_has_cap', [ SelectedRoleEnforcer::class, 'apply' ], 10, 4 );

		// Reset OAuthRequestContext at the start of every WP-bootstrapped request,
		// REST or otherwise (M-2). Priority 0 fires before any other init handler
		// could read the singleton. The duplicate rest_api_init wiring is kept so
		// that requests reaching REST routing still get a clean context even on
		// init handlers that ran before reset.
		add_action( 'init', [ OAuthRequestContext::class, 'reset' ], 0 );
		add_action( 'rest_api_init', [ OAuthRequestContext::class, 'reset' ], 1 );

		// Phase 3: capture OAuth boundary events for the Connected Bridges audit slice.
		BoundaryAuditBuffer::register();

		// Phase 3: provide a data source for the H.2.6 Authorization-header diagnostic.
		AuthHeaderProbe::register();
	}

	/** Run the DB migration when its version or verified schema is stale. */
	public static function maybe_run_migration(): bool {
		self::$schema_ready = false;
		$version_key = 'abilities_oauth_db_version';
		// 1.0.0: initial four-table schema.
		// 1.1.0: refresh replay blob columns (C-2).
		// 1.2.0: selected_role on codes / access tokens / refresh tokens (#88).
		$current = '1.3.0';

		try {
			$stored_version = get_option( $version_key );
		} catch ( \Throwable $e ) {
			return self::migration_failure( 'version_read' );
		}

		// The option is only a hint: an interrupted or externally damaged schema
		// must still be repaired even when a previous request stored this version.
		if ( $stored_version === $current ) {
			$schema_current = self::schema_is_current();
			if ( true === $schema_current ) {
				self::$schema_ready = true;
				return true;
			}
			if ( null === $schema_current ) {
				return self::migration_failure( 'verification' );
			}
		}

		if ( ! self::run_migration() ) {
			return self::migration_failure( 'migration' );
		}

		if ( true !== self::schema_is_current() ) {
			return self::migration_failure( 'verification' );
		}

		// Avoid treating update_option(false) as a failure when the current option
		// was already present and this request only repaired damaged schema.
		if ( $stored_version !== $current ) {
			try {
				if ( ! update_option( $version_key, $current ) ) {
					return self::migration_failure( 'version_write' );
				}
			} catch ( \Throwable $e ) {
				return self::migration_failure( 'version_write' );
			}
		}

		self::$schema_ready = true;
		return true;
	}

	/** Create or update the four kl_oauth_* tables via dbDelta(). Idempotent. */
	public static function run_migration(): bool {
		global $wpdb;

		try {
			// The namespaced function check is a narrow test seam; production loads
			// WordPress's global dbDelta implementation from upgrade.php.
			if ( ! function_exists( __NAMESPACE__ . '\\dbDelta' ) && ! function_exists( 'dbDelta' ) ) {
				require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			}
			if ( ! function_exists( __NAMESPACE__ . '\\dbDelta' ) && ! function_exists( 'dbDelta' ) ) {
				return false;
			}

			$charset = $wpdb->get_charset_collate();
			$p       = $wpdb->prefix;

			$queries = [ "CREATE TABLE `{$p}kl_oauth_clients` (
			id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			client_id        VARCHAR(128)    NOT NULL,
			client_name      VARCHAR(255)    NOT NULL DEFAULT '',
			redirect_uris    TEXT            NOT NULL,
			software_id      VARCHAR(128)    NOT NULL DEFAULT '',
			software_version VARCHAR(32)     NOT NULL DEFAULT '',
			scopes           TEXT            NOT NULL,
			registered_ip    VARCHAR(45)     NOT NULL DEFAULT '',
			registered_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			revoked_at       DATETIME                 DEFAULT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY client_id (client_id)
		) {$charset} ENGINE=InnoDB;",

		"CREATE TABLE `{$p}kl_oauth_codes` (
			id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			code_hash             VARCHAR(64)     NOT NULL,
			client_id             VARCHAR(128)    NOT NULL,
			user_id               BIGINT UNSIGNED NOT NULL,
			redirect_uri          VARCHAR(2048)   NOT NULL DEFAULT '',
			scope                 TEXT            NOT NULL,
			resource              VARCHAR(2048)   NOT NULL DEFAULT '',
			code_challenge        VARCHAR(128)    NOT NULL,
			code_challenge_method VARCHAR(8)      NOT NULL DEFAULT 'S256',
			selected_role         VARCHAR(64)     NOT NULL DEFAULT '',
			authorization_expires_at DATETIME              DEFAULT NULL,
			expires_at            DATETIME        NOT NULL,
			used                  TINYINT(1)      NOT NULL DEFAULT 0,
			created_at            DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY code_hash (code_hash),
			KEY client_id (client_id)
		) {$charset} ENGINE=InnoDB;",

		"CREATE TABLE `{$p}kl_oauth_tokens` (
			id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			token_hash    VARCHAR(64)     NOT NULL,
			client_id     VARCHAR(128)    NOT NULL,
			user_id       BIGINT UNSIGNED NOT NULL,
			scope         TEXT            NOT NULL,
			resource      VARCHAR(2048)   NOT NULL DEFAULT '',
			token_type    VARCHAR(16)     NOT NULL DEFAULT 'Bearer',
			selected_role VARCHAR(64)     NOT NULL DEFAULT '',
			authorization_expires_at DATETIME         DEFAULT NULL,
			expires_at    DATETIME        NOT NULL,
			revoked       TINYINT(1)      NOT NULL DEFAULT 0,
			last_used_at  DATETIME                 DEFAULT NULL,
			created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY token_hash (token_hash),
			KEY client_id (client_id)
		) {$charset} ENGINE=InnoDB;",

		"CREATE TABLE `{$p}kl_oauth_refresh_tokens` (
			id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			token_hash       VARCHAR(64)     NOT NULL,
			access_token_id  BIGINT UNSIGNED NOT NULL,
			client_id        VARCHAR(128)    NOT NULL,
			user_id          BIGINT UNSIGNED NOT NULL,
			scope            TEXT            NOT NULL,
			resource         VARCHAR(2048)   NOT NULL DEFAULT '',
			family_id        VARCHAR(64)     NOT NULL,
			selected_role    VARCHAR(64)     NOT NULL DEFAULT '',
			authorization_expires_at DATETIME          DEFAULT NULL,
			last_successful_renewal_at DATETIME         DEFAULT NULL,
			expires_at       DATETIME        NOT NULL,
			revoked          TINYINT(1)      NOT NULL DEFAULT 0,
			rotated_at       DATETIME                 DEFAULT NULL,
			rotated_to_hash  VARCHAR(64)              DEFAULT NULL,
			replay_blob      LONGBLOB                 DEFAULT NULL,
			replay_blob_iv   VARCHAR(32)              DEFAULT NULL,
			created_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY token_hash (token_hash),
			KEY client_id (client_id),
			KEY family_id_revoked (family_id, revoked)
		) {$charset} ENGINE=InnoDB;" ];

			foreach ( $queries as $query ) {
				$result = dbDelta( $query );
				if ( false === $result || self::wpdb_has_error() ) {
					return false;
				}
			}

			return self::repair_table_engines();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** Ensure existing OAuth tables use the transactional engine required by token rotation. */
	private static function repair_table_engines(): bool {
		global $wpdb;

		foreach ( array_keys( self::required_schema() ) as $table ) {
			try {
				$status_query = $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table );
				if ( ! is_string( $status_query ) ) {
					return false;
				}

				$status = $wpdb->get_row( $status_query );
				if ( self::wpdb_has_error() ) {
					return false;
				}
				if ( ! is_object( $status ) && ! is_array( $status ) ) {
					continue;
				}

				$engine = self::row_value( $status, 'Engine' );
				if ( is_string( $engine ) && 0 === strcasecmp( $engine, 'InnoDB' ) ) {
					continue;
				}

				$table_identifier = str_replace( '`', '``', $table );
				$result           = $wpdb->query( "ALTER TABLE `{$table_identifier}` ENGINE=InnoDB" );
				if ( false === $result || self::wpdb_has_error() ) {
					return false;
				}
			} catch ( \Throwable $e ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Verify every table, current schema column, and transactional engine.
	 *
	 * @return bool|null True when complete, false when incomplete, null on a query failure.
	 */
	private static function schema_is_current(): ?bool {
		global $wpdb;

		foreach ( self::required_schema() as $table => $requirements ) {
			try {
				$status_query = $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table );
				if ( ! is_string( $status_query ) ) {
					return null;
				}

				$status = $wpdb->get_row( $status_query );
				if ( self::wpdb_has_error() ) {
					return null;
				}
				if ( ! is_object( $status ) && ! is_array( $status ) ) {
					return false;
				}

				$engine = self::row_value( $status, 'Engine' );
				if ( ! is_string( $engine ) || 0 !== strcasecmp( $engine, 'InnoDB' ) ) {
					return false;
				}

				$table_identifier = str_replace( '`', '``', $table );
				$column_rows       = $wpdb->get_results( "SHOW FULL COLUMNS FROM `{$table_identifier}`" );
				if ( self::wpdb_has_error() ) {
					return null;
				}
				if ( ! is_array( $column_rows ) ) {
					return false;
				}

				$actual_columns = [];
				foreach ( $column_rows as $column_row ) {
					$field = self::row_value( $column_row, 'Field' );
					if ( is_string( $field ) ) {
						$actual_columns[ $field ] = $column_row;
					}
				}

				foreach ( $requirements['columns'] as $field => $column_requirement ) {
					if ( ! isset( $actual_columns[ $field ] )
						|| ! self::column_matches( $actual_columns[ $field ], $column_requirement ) ) {
						return false;
					}
				}

				$index_rows = $wpdb->get_results( "SHOW INDEX FROM `{$table_identifier}`" );
				if ( self::wpdb_has_error() ) {
					return null;
				}
				if ( ! is_array( $index_rows )
					|| ! self::indexes_match( $index_rows, $requirements['indexes'] ) ) {
					return false;
				}
			} catch ( \Throwable $e ) {
				return null;
			}
		}

		return true;
	}

	/** Current OAuth schema postconditions keyed by prefixed table name. */
	private static function required_schema(): array {
		global $wpdb;

		$p = $wpdb->prefix;
		$id = [
			'type'  => '/^bigint(?:\(\d+\))? unsigned$/',
			'null'  => 'NO',
			'extra' => 'auto_increment',
		];
		$bigint = [ 'type' => '/^bigint(?:\(\d+\))? unsigned$/', 'null' => 'NO' ];
		$datetime = [ 'type' => '/^datetime$/', 'null' => 'NO' ];
		$nullable_datetime = [ 'type' => '/^datetime$/', 'null' => 'YES', 'default' => null ];
		$text = [ 'type' => '/^text$/', 'null' => 'NO' ];
		$default_text = $text;
		$flag = [ 'type' => '/^tinyint(?:\(1\))?$/', 'null' => 'NO', 'default' => '0' ];
		$primary = [ 'unique' => true, 'columns' => [ 'id' ] ];

		return [
			"{$p}kl_oauth_clients" => [
				'columns' => [
					'id'               => $id,
					'client_id'        => [ 'type' => '/^varchar\(128\)$/', 'null' => 'NO' ],
					'client_name'      => [ 'type' => '/^varchar\(255\)$/', 'null' => 'NO', 'default' => '' ],
					'redirect_uris'    => $text,
					'software_id'      => [ 'type' => '/^varchar\(128\)$/', 'null' => 'NO', 'default' => '' ],
					'software_version' => [ 'type' => '/^varchar\(32\)$/', 'null' => 'NO', 'default' => '' ],
					'scopes'           => $default_text,
					'registered_ip'    => [ 'type' => '/^varchar\(45\)$/', 'null' => 'NO', 'default' => '' ],
					'registered_at'    => [ 'type' => '/^datetime$/', 'null' => 'NO', 'default' => 'CURRENT_TIMESTAMP' ],
					'revoked_at'       => $nullable_datetime,
				],
				'indexes' => [
					'PRIMARY'   => $primary,
					'client_id' => [ 'unique' => true, 'columns' => [ 'client_id' ] ],
				],
			],
			"{$p}kl_oauth_codes" => [
				'columns' => [
					'id'                    => $id,
					'code_hash'             => [ 'type' => '/^varchar\(64\)$/', 'null' => 'NO' ],
					'client_id'             => [ 'type' => '/^varchar\(128\)$/', 'null' => 'NO' ],
					'user_id'               => $bigint,
					'redirect_uri'          => [ 'type' => '/^varchar\(2048\)$/', 'null' => 'NO', 'default' => '' ],
					'scope'                 => $default_text,
					'resource'              => [ 'type' => '/^varchar\(2048\)$/', 'null' => 'NO', 'default' => '' ],
					'code_challenge'        => [ 'type' => '/^varchar\(128\)$/', 'null' => 'NO' ],
					'code_challenge_method' => [ 'type' => '/^varchar\(8\)$/', 'null' => 'NO', 'default' => 'S256' ],
					'selected_role'         => [ 'type' => '/^varchar\(64\)$/', 'null' => 'NO', 'default' => '' ],
					'authorization_expires_at' => $nullable_datetime,
					'expires_at'            => $datetime,
					'used'                  => $flag,
					'created_at'            => [ 'type' => '/^datetime$/', 'null' => 'NO', 'default' => 'CURRENT_TIMESTAMP' ],
				],
				'indexes' => [
					'PRIMARY'   => $primary,
					'code_hash' => [ 'unique' => true, 'columns' => [ 'code_hash' ] ],
					'client_id' => [ 'unique' => false, 'columns' => [ 'client_id' ] ],
				],
			],
			"{$p}kl_oauth_tokens" => [
				'columns' => [
					'id'            => $id,
					'token_hash'    => [ 'type' => '/^varchar\(64\)$/', 'null' => 'NO' ],
					'client_id'     => [ 'type' => '/^varchar\(128\)$/', 'null' => 'NO' ],
					'user_id'       => $bigint,
					'scope'         => $default_text,
					'resource'      => [ 'type' => '/^varchar\(2048\)$/', 'null' => 'NO', 'default' => '' ],
					'token_type'    => [ 'type' => '/^varchar\(16\)$/', 'null' => 'NO', 'default' => 'Bearer' ],
					'selected_role' => [ 'type' => '/^varchar\(64\)$/', 'null' => 'NO', 'default' => '' ],
					'authorization_expires_at' => $nullable_datetime,
					'expires_at'    => $datetime,
					'revoked'       => $flag,
					'last_used_at'  => $nullable_datetime,
					'created_at'    => [ 'type' => '/^datetime$/', 'null' => 'NO', 'default' => 'CURRENT_TIMESTAMP' ],
				],
				'indexes' => [
					'PRIMARY'    => $primary,
					'token_hash' => [ 'unique' => true, 'columns' => [ 'token_hash' ] ],
					'client_id'  => [ 'unique' => false, 'columns' => [ 'client_id' ] ],
				],
			],
			"{$p}kl_oauth_refresh_tokens" => [
				'columns' => [
					'id'              => $id,
					'token_hash'      => [ 'type' => '/^varchar\(64\)$/', 'null' => 'NO' ],
					'access_token_id' => $bigint,
					'client_id'       => [ 'type' => '/^varchar\(128\)$/', 'null' => 'NO' ],
					'user_id'         => $bigint,
					'scope'           => $default_text,
					'resource'        => [ 'type' => '/^varchar\(2048\)$/', 'null' => 'NO', 'default' => '' ],
					'family_id'       => [ 'type' => '/^varchar\(64\)$/', 'null' => 'NO' ],
					'selected_role'   => [ 'type' => '/^varchar\(64\)$/', 'null' => 'NO', 'default' => '' ],
					'authorization_expires_at' => $nullable_datetime,
					'last_successful_renewal_at' => $nullable_datetime,
					'expires_at'      => $datetime,
					'revoked'         => $flag,
					'rotated_at'      => $nullable_datetime,
					'rotated_to_hash' => [ 'type' => '/^varchar\(64\)$/', 'null' => 'YES', 'default' => null ],
					'replay_blob'     => [ 'type' => '/^longblob$/', 'null' => 'YES', 'default' => null ],
					'replay_blob_iv'  => [ 'type' => '/^varchar\(32\)$/', 'null' => 'YES', 'default' => null ],
					'created_at'      => [ 'type' => '/^datetime$/', 'null' => 'NO', 'default' => 'CURRENT_TIMESTAMP' ],
				],
				'indexes' => [
					'PRIMARY'           => $primary,
					'token_hash'        => [ 'unique' => true, 'columns' => [ 'token_hash' ] ],
					'client_id'         => [ 'unique' => false, 'columns' => [ 'client_id' ] ],
					'family_id_revoked' => [ 'unique' => false, 'columns' => [ 'family_id', 'revoked' ] ],
				],
			],
		];
	}

	/** Verify a SHOW FULL COLUMNS row against its type/null/default/extra contract. */
	private static function column_matches( mixed $row, array $requirement ): bool {
		$type = strtolower( trim( (string) self::row_value( $row, 'Type' ) ) );
		if ( 1 !== preg_match( $requirement['type'], $type )
			|| strtoupper( (string) self::row_value( $row, 'Null' ) ) !== $requirement['null'] ) {
			return false;
		}

		if ( isset( $requirement['extra'] )
			&& false === stripos( (string) self::row_value( $row, 'Extra' ), $requirement['extra'] ) ) {
			return false;
		}

		if ( array_key_exists( 'default', $requirement ) ) {
			$actual   = self::normalize_schema_default( self::row_value( $row, 'Default' ) );
			$expected = self::normalize_schema_default( $requirement['default'] );
			if ( $actual !== $expected ) {
				return false;
			}
		}

		return true;
	}

	/** Verify required named indexes, uniqueness, column order, and full-column coverage. */
	private static function indexes_match( array $rows, array $requirements ): bool {
		$actual = [];
		foreach ( $rows as $row ) {
			$name   = self::row_value( $row, 'Key_name' );
			$column = self::row_value( $row, 'Column_name' );
			$seq    = (int) self::row_value( $row, 'Seq_in_index' );
			if ( ! is_string( $name ) || ! is_string( $column ) || $seq < 1 ) {
				return false;
			}
			$actual[ $name ]['unique'] = 0 === (int) self::row_value( $row, 'Non_unique' );
			$actual[ $name ]['columns'][ $seq ] = $column;
			if ( null !== self::row_value( $row, 'Sub_part' ) ) {
				$actual[ $name ]['partial'] = true;
			}
		}

		foreach ( $requirements as $name => $requirement ) {
			if ( ! isset( $actual[ $name ] ) || ! empty( $actual[ $name ]['partial'] ) ) {
				return false;
			}
			ksort( $actual[ $name ]['columns'] );
			if ( $actual[ $name ]['unique'] !== $requirement['unique']
				|| array_values( $actual[ $name ]['columns'] ) !== $requirement['columns'] ) {
				return false;
			}
		}

		return true;
	}

	/** Normalize cross-MySQL/MariaDB representations of schema defaults. */
	private static function normalize_schema_default( mixed $value ): mixed {
		if ( ! is_string( $value ) ) {
			return $value;
		}
		$value = trim( $value );
		// MariaDB reports TEXT defaults as SQL literals (for example, "''"),
		// while VARCHAR defaults are returned as their unquoted value.
		if ( strlen( $value ) >= 2 && "'" === $value[0] && "'" === $value[ strlen( $value ) - 1 ] ) {
			$value = str_replace( "''", "'", substr( $value, 1, -1 ) );
		}
		$value = strtoupper( $value );
		return 'CURRENT_TIMESTAMP()' === $value ? 'CURRENT_TIMESTAMP' : $value;
	}

	/** Read a case-sensitive database metadata field from object or array rows. */
	private static function row_value( mixed $row, string $field ): mixed {
		if ( is_object( $row ) ) {
			return $row->{$field} ?? null;
		}

		return is_array( $row ) ? ( $row[ $field ] ?? null ) : null;
	}

	/** Whether the most recent wpdb operation reported an error. */
	private static function wpdb_has_error(): bool {
		global $wpdb;

		return isset( $wpdb->last_error ) && '' !== trim( (string) $wpdb->last_error );
	}

	/** Emit a metadata-only migration failure event when the helper is available. */
	private static function migration_failure( string $stage ): bool {
		try {
			if ( function_exists( 'oauth_log_boundary' ) ) {
				\oauth_log_boundary( 'boundary.oauth_migration_failed', [ 'stage' => $stage ] );
			}
		} catch ( \Throwable $e ) {
			// A diagnostic listener must not mask the retryable migration result.
		}

		return false;
	}

	/**
	 * Pre-WP init priority 0: intercept .well-known and /oauth/authorize.
	 *
	 * Why only these two endpoints — and not /oauth/{token,register,revoke}:
	 *   This interceptor handles routes that need to respond *before* WordPress
	 *   has booted (discovery metadata for clients that haven't authenticated
	 *   yet, and the authorize endpoint that itself drives login). The OAuth
	 *   token, register, and revoke endpoints are registered as REST routes
	 *   via register_rest_route() and dispatched after WP rewrite resolves the
	 *   subsite from the URL — so WordPress's own REST router handles
	 *   path-style multisite prefixes natively for those three endpoints. No
	 *   prefix extraction is needed for the REST-side endpoints because their
	 *   handlers run with the subsite already bootstrapped.
	 */
	public static function intercept_pre_wp_routes(): void {
		if ( false === self::$schema_ready && self::is_well_known_or_oauth_path() ) {
			self::render_schema_unavailable();
		}
		$host = $_SERVER['HTTP_HOST'] ?? '';
		if ( ! OAuthHostAllowlist::is_allowed( $host ) ) {
			// Unknown host — log and 404. Do not serve OAuth metadata.
			if ( self::is_well_known_or_oauth_path() ) {
				\oauth_log_boundary( 'boundary.oauth_host_rejected', [ 'ip' => \oauth_client_ip() ] );
				status_header( 404 );
				exit;
			}
			return;
		}

		$path = strtok( $_SERVER['REQUEST_URI'] ?? '', '?' );
		if ( ! is_string( $path ) ) {
			return;
		}

		// Path-style multisite discovery (M-5): the bridge probes paths like
		//   /.well-known/oauth-authorization-server/sub2
		//   /.well-known/openid-configuration/sub2
		//   /sub2/.well-known/openid-configuration
		// Extract any trailing segment after the .well-known keyword as the
		// path-prefix that identifies the subsite.
		if ( str_starts_with( $path, '/.well-known/oauth-protected-resource' ) ) {
			$prefix = self::extract_path_prefix( $path, '/.well-known/oauth-protected-resource' );
			DiscoveryEndpoints::serve_protected_resource( $prefix );
		} elseif ( str_starts_with( $path, '/.well-known/oauth-authorization-server' ) ) {
			$prefix = self::extract_path_prefix( $path, '/.well-known/oauth-authorization-server' );
			DiscoveryEndpoints::serve_authorization_server( $prefix );
		} elseif ( str_starts_with( $path, '/.well-known/openid-configuration' ) ) {
			$prefix = self::extract_path_prefix( $path, '/.well-known/openid-configuration' );
			DiscoveryEndpoints::serve_oidc_configuration( $prefix );
		} elseif ( str_ends_with( $path, '/oauth/authorize' ) ) {
			// Path-style multisite: discovery metadata for /sub2 advertises
			// https://example.com/sub2/oauth/authorize. Match any path ending
			// in /oauth/authorize and pass the leading prefix (or null for
			// root) into the authorize handler so self-post / login-redirect
			// / resource-indicator URLs match what discovery promised.
			try {
				AuthorizeEndpoint::dispatch( self::extract_authorize_path_prefix( $path ) );
			} catch ( OAuthStorageException $e ) {
				self::render_authorize_storage_failure( $e );
			}
		}
	}

	/** Render a non-redirecting server failure when authorize validation storage is unavailable. */
	private static function render_authorize_storage_failure( OAuthStorageException $error ): never {
		\oauth_log_boundary( 'boundary.oauth_authorize_storage_failed', [
			'operation' => $error->operation,
			'ip'        => \oauth_client_ip(),
		] );
		status_header( 503 );
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'Cache-Control: no-store, no-cache, max-age=0' );
		header( 'Retry-After: 30' );
		echo '<!doctype html><html><head><meta charset="utf-8"><title>Authorization unavailable</title></head>';
		echo '<body><h1>Authorization temporarily unavailable</h1><p>Please try again shortly.</p></body></html>';
		exit;
	}

	/** Fail closed when the verified OAuth schema is unavailable. */
	private static function render_schema_unavailable(): never {
		\oauth_log_boundary( 'boundary.oauth_schema_unavailable', [] );
		status_header( 503 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Cache-Control: no-store, no-cache, max-age=0' );
		header( 'Retry-After: 30' );
		echo 'OAuth storage is temporarily unavailable.';
		exit;
	}

	/**
	 * Extract the subsite path prefix appended after a known .well-known keyword.
	 *
	 * For path-style multisite, discovery clients append the subsite path:
	 *   /.well-known/oauth-authorization-server/sub2  → '/sub2'
	 *   /.well-known/oauth-authorization-server        → null  (root site)
	 *
	 * @param string $full_path    The full request path (no query string).
	 * @param string $known_prefix The matched .well-known prefix.
	 * @return string|null The trailing path segment, or null for root sites.
	 */
	public static function extract_path_prefix( string $full_path, string $known_prefix ): ?string {
		$tail = substr( $full_path, strlen( $known_prefix ) );
		// Trim trailing slashes; empty string means root site.
		$tail = rtrim( $tail, '/' );
		if ( $tail === '' ) {
			return null;
		}
		// Must start with '/' — guard against malformed input.
		if ( ! str_starts_with( $tail, '/' ) ) {
			return null;
		}
		return $tail;
	}

	/**
	 * Extract the subsite path prefix from an authorize-endpoint request path.
	 *
	 * Mirrors {@see extract_path_prefix()} but anchored at the suffix
	 * '/oauth/authorize' rather than a known leading prefix:
	 *   '/oauth/authorize'        → null     (root site)
	 *   '/sub2/oauth/authorize'   → '/sub2'  (path-style subsite)
	 *   '/team/blog/oauth/authorize' → '/team/blog'
	 *
	 * Caller must already have confirmed the path ends in '/oauth/authorize'
	 * (the interceptor uses str_ends_with as the guard before calling this).
	 *
	 * Prefix validation matches the discovery side: any non-empty leading
	 * segment that begins with '/' is accepted. Whether the prefix maps to
	 * an actual subsite is a downstream concern (WP resolves blog ID from
	 * host+path); this helper is a URL-construction aid only.
	 *
	 * @param string $full_path The full request path (no query string).
	 * @return string|null The leading path segment(s), or null for root sites.
	 */
	public static function extract_authorize_path_prefix( string $full_path ): ?string {
		$suffix = '/oauth/authorize';
		if ( ! str_ends_with( $full_path, $suffix ) ) {
			return null;
		}
		$head = substr( $full_path, 0, -strlen( $suffix ) );
		if ( $head === '' ) {
			return null;
		}
		if ( ! str_starts_with( $head, '/' ) ) {
			return null;
		}
		return $head;
	}

	public static function is_well_known_or_oauth_path(): bool {
		$uri = $_SERVER['REQUEST_URI'] ?? '';
		if ( ! is_string( $uri ) || $uri === '' ) {
			return false;
		}
		// strtok( '', '?' ) returns false on PHP 8.2+; guard with explicit string check above.
		$path = strtok( $uri, '?' );
		if ( ! is_string( $path ) ) {
			return false;
		}
		return str_starts_with( $path, '/.well-known/' )
			|| str_starts_with( $path, '/oauth/' )
			|| str_ends_with( $path, '/oauth/authorize' );
	}

	/** Register REST routes for DCR, token, revoke. */
	public static function register_rest_routes(): void {
		$ns = self::REST_NS;
		$gate = [ self::class, 'rest_host_allowlist_gate' ];

		register_rest_route( $ns, '/oauth/register', [
			[
				'methods'             => 'GET',
				'callback'            => [ RegisterEndpoint::class, 'handle_get' ],
				'permission_callback' => $gate,
			],
			[
				'methods'             => 'POST',
				'callback'            => [ RegisterEndpoint::class, 'handle_post' ],
				'permission_callback' => $gate,
			],
		] );

		register_rest_route( $ns, '/oauth/token', [
			[
				'methods'             => 'GET',
				'callback'            => [ TokenEndpoint::class, 'handle_get' ],
				'permission_callback' => $gate,
			],
			[
				'methods'             => 'POST',
				'callback'            => [ TokenEndpoint::class, 'handle_post' ],
				'permission_callback' => $gate,
			],
		] );

		register_rest_route( $ns, '/oauth/revoke', [
			[
				'methods'             => 'GET',
				'callback'            => [ RevokeEndpoint::class, 'handle_get' ],
				'permission_callback' => $gate,
			],
			[
				'methods'             => 'POST',
				'callback'            => [ RevokeEndpoint::class, 'handle_post' ],
				'permission_callback' => $gate,
			],
		] );
	}

	/**
	 * REST permission_callback that mirrors the pre-WP host check (M-6).
	 *
	 * Without this, /wp-json/mcp/oauth/{register,token,revoke} accepted requests
	 * from any host while /oauth/authorize and /.well-known/* were properly
	 * gated — a real defense bypass of the host allowlist control.
	 *
	 * Returns a WP_Error (404) on rejection to give the same response shape as
	 * the pre-WP path's `status_header(404); exit`. Logs the same boundary
	 * event so an unknown-host rejection is visible regardless of which entry
	 * point the request hit.
	 *
	 * @return true|\WP_Error
	 */
	public static function rest_host_allowlist_gate() {
		if ( false === self::$schema_ready ) {
			return new \WP_Error(
				'oauth_storage_unavailable',
				'OAuth storage is temporarily unavailable.',
				[ 'status' => 503 ]
			);
		}
		$host = $_SERVER['HTTP_HOST'] ?? '';
		if ( OAuthHostAllowlist::is_allowed( $host ) ) {
			return true;
		}
		\oauth_log_boundary( 'boundary.oauth_host_rejected', [ 'ip' => \oauth_client_ip() ] );
		return new \WP_Error(
			'rest_no_route',
			'No route was found matching the URL and request method.',
			[ 'status' => 404 ]
		);
	}

	/**
	 * Bearer token authentication hook (determine_current_user, priority 20).
	 *
	 * Bearer authentication is narrowed to requests targeting the MCP resource
	 * endpoint (C-1, H.1.2). On every other URI this filter is a no-op; the
	 * token never authenticates the user on /wp-json/wp/v2/* or any other REST
	 * route — those are not the resource the token was issued for.
	 *
	 * If no user is resolved yet, the request targets the MCP resource, and
	 * an OAuth Bearer token is present:
	 * - Validates token (not expired, not revoked, resource matches)
	 * - Sets OAuthRequestContext with user_id, scopes, resource, client_id, token_id
	 * - Returns user_id to WordPress
	 * - On failure: sets WWW-Authenticate header on the response (H.2.7)
	 *
	 * @param int|false $user_id Already-resolved user_id, or false/0.
	 * @return int|false
	 */
	public static function authenticate_bearer( int|false $user_id ): int|false {
		if ( $user_id ) {
			return $user_id; // Already authenticated by a higher-priority method.
		}
		if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
			return $user_id;
		}

		$auth_header = \oauth_read_auth_header();

		// Phase 3 (H.2.6): record header presence/absence for the diagnostic.
		// Only count requests that actually look like MCP traffic so the rolling
		// counter reflects bridge calls, not unrelated REST hits. The stale
		// `/wp-json/abilities-mcp-adapter/` namespace from a pre-rename branch
		// has no routes registered — matching it was silently dead (#53).
		$path = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
		if ( str_contains( $path, '/wp-json/mcp/' ) ) {
			AuthHeaderProbe::record( null !== $auth_header && '' !== $auth_header );
		}

		// C-1 / H.1.2: Bearer auth is scoped to the MCP resource endpoint.
		// `determine_current_user` fires on every REST request; without this gate
		// a token issued for the MCP resource would authenticate the bound user
		// on /wp-json/wp/v2/users, /wp-json/wp/v2/plugins, etc., where the H.1.3
		// scope enforcer never fires — silently granting full WP capabilities.
		// On any non-MCP-resource URI, bearer auth is a no-op.
		if ( ! \oauth_is_mcp_resource_request() ) {
			return $user_id;
		}
		if ( false === self::$schema_ready ) {
			self::$bearer_storage_error = new \WP_Error(
				'oauth_authentication_unavailable',
				'Authentication is temporarily unavailable.',
				[ 'status' => 503 ]
			);
			return $user_id;
		}

		if ( ! $auth_header || ! str_starts_with( $auth_header, 'Bearer ' ) ) {
			// C-3: RFC 6750 §3 — every 401 from the protected resource must carry a
			// WWW-Authenticate challenge so standards-compliant clients can discover
			// the protected-resource metadata URL. When no Authorization header is
			// present we can't attach an error/error_description (there's no token
			// to reject), so emit the bare realm+resource_metadata challenge only.
			// We're already past the oauth_is_mcp_resource_request() guard above.
			self::schedule_www_authenticate( '', '' );
			return $user_id;
		}

		// L-1: trim() the token so a misbehaving proxy that adds whitespace
		// (e.g. "Bearer  TOKEN" with two spaces) doesn't silently break auth.
		$bearer_token = trim( substr( $auth_header, 7 ) );
		if ( ! $bearer_token ) {
			return $user_id;
		}

		try {
			$row = TokenStore::lookup_access_token( $bearer_token );
		} catch ( OAuthStorageException $e ) {
			self::$bearer_storage_error = new \WP_Error(
				'oauth_authentication_unavailable',
				'Authentication is temporarily unavailable.',
				[ 'status' => 503 ]
			);
			\oauth_log_boundary( 'boundary.oauth_bearer_storage_failed', [
				'operation' => $e->operation,
				'ip'        => \oauth_client_ip(),
			] );
			return $user_id;
		}

		if ( ! $row ) {
			// Token not found — set WWW-Authenticate for discovery (H.2.7).
			// Do not differentiate "not found" from "expired" to the client.
			self::schedule_www_authenticate( 'invalid_token', 'The access token is invalid.' );
			\oauth_log_boundary( 'boundary.oauth_invalid_token', [ 'ip' => \oauth_client_ip(), 'reason' => 'not_found_or_expired' ] );
			return $user_id;
		}

		if ( $row->revoked ) {
			// H-1: identical error_description for revoked vs invalid/expired — no differential.
			self::schedule_www_authenticate( 'invalid_token', 'The access token is invalid.' );
			\oauth_log_boundary( 'boundary.oauth_invalid_token', [ 'client_id' => $row->client_id, 'reason' => 'revoked' ] );
			return $user_id;
		}

		// Timezone-safe expiry check (H.2.7).
		$expires = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $row->expires_at, new \DateTimeZone( 'UTC' ) );
		if ( $expires < new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) ) {
			// Expired — same response as not-found (H.2.7: no differential).
			self::schedule_www_authenticate( 'invalid_token', 'The access token is invalid.' );
			\oauth_log_boundary( 'boundary.oauth_invalid_token', [ 'client_id' => $row->client_id, 'reason' => 'not_found_or_expired' ] );
			return $user_id;
		}

		// A fixed authorization deadline is a second fail-closed bound on the
		// bearer, independent of the individual access-token expiry.
		if ( isset( $row->authorization_expires_at ) && null !== $row->authorization_expires_at ) {
			$deadline = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', (string) $row->authorization_expires_at, new \DateTimeZone( 'UTC' ) );
			$errors = \DateTimeImmutable::getLastErrors();
			if ( false === $deadline || ( is_array( $errors ) && ( 0 !== $errors['warning_count'] || 0 !== $errors['error_count'] ) ) || $deadline->format( 'Y-m-d H:i:s' ) !== (string) $row->authorization_expires_at || $deadline <= new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) ) {
				self::schedule_www_authenticate( 'invalid_token', 'The access token is invalid.' );
				\oauth_log_boundary( 'boundary.oauth_invalid_token', [ 'client_id' => $row->client_id, 'reason' => 'authorization_expired_or_invalid' ] );
				return $user_id;
			}
		}

		// Resource indicator validation (H.1.2) — token must be bound to this site's MCP endpoint.
		$current_resource = rest_url( McpResourcePath::PATH );
		if ( ! hash_equals( (string) $row->resource, $current_resource ) ) {
			self::schedule_www_authenticate( 'invalid_token', 'The access token is invalid.' );
			\oauth_log_boundary( 'boundary.oauth_invalid_token', [ 'client_id' => $row->client_id, 'reason' => 'resource_mismatch' ] );
			return $user_id;
		}

		// All checks passed — populate OAuthRequestContext (H.1.3).
		// selected_role (#88) carries the operator's consent-time role choice
		// through to SelectedRoleEnforcer's user_has_cap filter so the bound
		// user's effective caps are scoped to that role for the request.
		$scopes        = array_filter( explode( ' ', (string) $row->scope ) );
		$selected_role = isset( $row->selected_role ) ? (string) $row->selected_role : '';
		OAuthRequestContext::set(
			(int) $row->user_id,
			$scopes,
			(string) $row->resource,
			(string) $row->client_id,
			(int) $row->id,
			$selected_role
		);

		// Update last_used_at (fire-and-forget).
		TokenStore::touch( (string) $row->token_hash );

		\oauth_log_boundary( 'boundary.oauth_token_validated', [
			'client_id' => $row->client_id,
			'user_id'   => (int) $row->user_id,
		] );

		return (int) $row->user_id;
	}

	/** Translate a bearer lookup outage into WordPress's REST authentication error path. */
	public static function rest_authentication_error( mixed $result ): mixed {
		if ( null === self::$bearer_storage_error ) {
			return $result;
		}

		$error = self::$bearer_storage_error;
		self::$bearer_storage_error = null;
		return $error;
	}

	/**
	 * Schedule a WWW-Authenticate header for the next response.
	 *
	 * When $error_code is empty (C-3 bare challenge — no token presented),
	 * only realm and resource_metadata are emitted; RFC 6750 §3 forbids
	 * error/error_description on a bare challenge (they require a token attempt).
	 *
	 * Uses rest_post_dispatch to add the header after WP REST routing completes.
	 */
	private static function schedule_www_authenticate( string $error_code, string $description ): void {
		add_filter( 'rest_post_dispatch', static function ( $result ) use ( $error_code, $description ) {
			$issuer   = function_exists( 'home_url' ) ? home_url() : '';
			$meta_url = $issuer . '/.well-known/oauth-protected-resource';
			if ( $error_code === '' ) {
				// Bare challenge (C-3): no token was presented.
				header( sprintf(
					'WWW-Authenticate: Bearer realm="abilities-mcp", resource_metadata="%s"',
					esc_attr( $meta_url )
				) );
			} else {
				header( sprintf(
					'WWW-Authenticate: Bearer realm="abilities-mcp", resource_metadata="%s", error="%s", error_description="%s"',
					esc_attr( $meta_url ),
					esc_attr( $error_code ),
					esc_attr( $description )
				) );
			}
			return $result;
		}, 10 );
	}
}
