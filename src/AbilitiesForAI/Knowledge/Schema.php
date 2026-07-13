<?php
/**
 * Knowledge Layer — Database Schema.
 *
 * Creates and migrates the 9 Knowledge Layer tables via dbDelta().
 * Follows Fluent plugin patterns: kl_ prefix, bigint unsigned IDs,
 * varchar status fields, JSON metadata columns, utf8mb4.
 *
 * Schema design: Influencentricity OS vault → SCHEMA — Database Design v0.1.1
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\AbilitiesForAI\Knowledge
 */

namespace WickedEvolutions\AbilitiesForAI\Knowledge;

defined( 'ABSPATH' ) || exit;

class Schema {

	/**
	 * Current schema version. Bump this when tables change.
	 */
	const VERSION = '0.8.0';

	/**
	 * Option key for stored schema version.
	 */
	const VERSION_KEY = 'kl_schema_version';

	/**
	 * Option key for the last successful schema integrity check.
	 */
	private const HEALTH_CHECK_KEY = 'kl_schema_health';

	/**
	 * Re-verify the live schema at most once per day.
	 */
	private const HEALTH_CHECK_INTERVAL = 86400;

	/**
	 * Table suffixes that must exist before the schema can be marked current.
	 */
	private const TABLE_SUFFIXES = array(
		'kl_documents',
		'kl_sessions',
		'kl_observations',
		'kl_meta',
		'kl_revisions',
		'kl_tags',
		'kl_activity',
		'kl_boundary',
		'kl_taggables',
	);

	/**
	 * Create or update all Knowledge Layer tables.
	 *
	 * Safe to call multiple times — dbDelta() and the FULLTEXT migration are
	 * idempotent. The version is persisted only after every table and the exact
	 * FULLTEXT index have been verified against the live database.
	 *
	 * @return bool True when the complete schema is present and marked current.
	 */
	public static function up() {
		if ( ! self::apply_schema() ) {
			return false;
		}

		if ( ! self::persist_version() ) {
			return false;
		}

		if ( ! Seeder::seed_tags() ) {
			return false;
		}
		self::mark_schema_healthy();
		return true;
	}

	/**
	 * Check if schema needs migration and run it.
	 *
	 * @return bool True when the schema is current, false when migration failed.
	 */
	public static function maybe_migrate() {
		$current = get_option( self::VERSION_KEY, '0' );
		$verified = false;
		if ( version_compare( $current, self::VERSION, '<' ) ) {
			if ( ! self::apply_schema() ) {
				return false;
			}

			try {
				self::run_migrations( $current );
			} catch ( \Throwable $e ) {
				return false;
			}

			if ( ! self::persist_version() ) {
				return false;
			}

			$verified = true;
		} elseif ( self::health_check_due() ) {
			if ( ! self::schema_is_complete() && ! self::apply_schema() ) {
				return false;
			}

			$verified = true;
		}

		// Safety net: ensure seed tags exist even if the version-gated migration
		// was skipped (e.g., version was bumped before tags table was created).
		// Run it after migration or the periodic integrity check, avoiding a table
		// probe on every healthy request. seed_tags() is idempotent.
		if ( $verified && self::tables_exist() ) {
			try {
				if ( ! Seeder::seed_tags() ) {
					return false;
				}
			} catch ( \Throwable $e ) {
				return false;
			}
			self::mark_schema_healthy();
		}

		return true;
	}

	/**
	 * Determine whether the periodic live-schema integrity check is due.
	 *
	 * @return bool
	 */
	private static function health_check_due() {
		$health = get_option( self::HEALTH_CHECK_KEY, array() );
		if ( ! is_array( $health ) || self::VERSION !== ( $health['version'] ?? null ) ) {
			return true;
		}
		if ( empty( $health['autoloaded'] ) ) {
			$health['autoloaded'] = 1;
			try {
				update_option( self::HEALTH_CHECK_KEY, $health, true );
			} catch ( \Throwable $e ) {
				return true;
			}
		}

		$checked_at = isset( $health['checked_at'] ) ? (int) $health['checked_at'] : 0;
		$now        = time();

		return $checked_at <= 0
			|| $checked_at > $now
			|| ( $now - $checked_at ) >= self::HEALTH_CHECK_INTERVAL;
	}

	/**
	 * Record a successful live-schema integrity check.
	 *
	 * Keep this option autoloaded alongside the schema version: on a normal
	 * request without a persistent object cache, the due check then reuses core's
	 * alloptions load instead of adding a second option query. A failed write means
	 * the next request checks again; it does not make an otherwise valid schema fail.
	 */
	private static function mark_schema_healthy() {
		try {
			update_option(
				self::HEALTH_CHECK_KEY,
				array(
					'version'    => self::VERSION,
					'checked_at' => time(),
					'autoloaded' => 1,
				),
				true
			);
		} catch ( \Throwable $e ) {
			// The integrity check will be retried on the next request.
		}
	}

	/**
	 * Verify that every required table and the search index are present.
	 *
	 * @return bool
	 */
	private static function schema_is_complete() {
		try {
			return self::all_tables_exist()
				&& self::all_tables_use_innodb()
				&& self::fulltext_index_exists()
				&& self::revision_unique_index_exists()
				&& self::activity_principal_audit_schema_exists();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Apply and verify every database-level part of the schema.
	 *
	 * @return bool True only when all tables and the FULLTEXT index are present.
	 */
	private static function apply_schema() {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_charset_collate' ) ) {
			return false;
		}

		try {
			if ( ! function_exists( 'dbDelta' ) ) {
				require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			}
			if ( ! function_exists( 'dbDelta' ) ) {
				return false;
			}

			$sql    = self::get_sql( $wpdb->prefix, $wpdb->get_charset_collate() );
			$result = dbDelta( $sql );
			if ( false === $result || ( function_exists( 'is_wp_error' ) && is_wp_error( $result ) ) ) {
				return false;
			}

			if ( ! self::all_tables_exist() ) {
				return false;
			}

			return self::enforce_innodb_engines()
				&& self::add_fulltext_index()
				&& self::add_revision_unique_index()
				&& self::activity_principal_audit_schema_exists();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Persist the schema version and verify the write, treating an unchanged
	 * option as success when it already contains the current version.
	 *
	 * @return bool
	 */
	private static function persist_version() {
		try {
			update_option( self::VERSION_KEY, self::VERSION, true );
			return self::VERSION === get_option( self::VERSION_KEY, '0' );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Run version-specific migrations.
	 *
	 * @param string $from_version Previous schema version.
	 */
	private static function run_migrations( $from_version ) {
		// v0.2.0: Refresh seed document content from prototype files.
		if ( version_compare( $from_version, '0.2.7', '<' ) ) {
			Seeder::update_seeds();
		}

		// v0.3.1: Seed default tags for the tagging system.
		if ( version_compare( $from_version, '0.3.1', '<' ) ) {
			Seeder::seed_tags();
		}

		// v0.4.0: Add wp_post_id column (handled by dbDelta via get_sql).
		// No additional migration logic needed — dbDelta adds the column.

		// v0.6.0: Add 8 columns to kl_activity for richer operational signal (issue #123).
		// Handled by dbDelta via get_sql — no additional migration logic needed.
		// New columns: response_size_bytes, response_hash, input_size_bytes,
		// memory_delta_bytes, sql_query_count, caller_origin, is_compiled, replaced_surface.

		// v0.7.0: Add kl_boundary sister table for MCP boundary event logging (issue #132).
		// Handled by dbDelta via get_sql — no additional migration logic needed.

		// v0.7.1: Enforce one immutable snapshot per document version.
		// apply_schema() repairs duplicate rows and verifies the unique index.

		// v0.7.2: Require InnoDB for transactional Knowledge Layer writes.
		// apply_schema() converts and verifies every existing table.

		// v0.8.0: Add the member and AI-sender principals to kl_activity.
		// Handled by dbDelta via get_sql — no additional migration logic needed.
	}

	/**
	 * Convert every non-InnoDB table and verify each ALTER immediately.
	 *
	 * @return bool
	 */
	private static function enforce_innodb_engines() {
		global $wpdb;

		foreach ( self::TABLE_SUFFIXES as $suffix ) {
			$table  = $wpdb->prefix . $suffix;
			$engine = self::table_engine( $table );
			if ( null === $engine ) {
				return false;
			}
			if ( 'INNODB' === strtoupper( $engine ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix and a fixed suffix.
			if ( false === $wpdb->query( "ALTER TABLE `{$table}` ENGINE=InnoDB" ) ) {
				return false;
			}
			if ( 'INNODB' !== strtoupper( (string) self::table_engine( $table ) ) ) {
				return false;
			}
		}

		return self::all_tables_use_innodb();
	}

	/**
	 * Verify that every Knowledge Layer table uses InnoDB.
	 *
	 * @return bool
	 */
	private static function all_tables_use_innodb() {
		global $wpdb;

		foreach ( self::TABLE_SUFFIXES as $suffix ) {
			$engine = self::table_engine( $wpdb->prefix . $suffix );
			if ( null === $engine || 'INNODB' !== strtoupper( $engine ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Read a table's live storage engine.
	 *
	 * @param string $table Fully prefixed table name.
	 * @return string|null
	 */
	private static function table_engine( $table ) {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return null;
		}

		$engine = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				$table
			)
		);

		return is_string( $engine ) && '' !== $engine ? $engine : null;
	}

	/**
	 * Add and verify the revision document/version uniqueness constraint.
	 *
	 * Existing duplicate rows can predate this constraint. Keep the earliest
	 * snapshot deterministically before adding the index.
	 *
	 * @return bool
	 */
	private static function add_revision_unique_index() {
		global $wpdb;

		if ( self::revision_unique_index_exists() ) {
			return true;
		}

		$table = $wpdb->prefix . 'kl_revisions';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		$deduplicated = $wpdb->query(
			"DELETE duplicate_revision FROM `{$table}` duplicate_revision "
			. "INNER JOIN `{$table}` canonical_revision "
			. 'ON duplicate_revision.document_id = canonical_revision.document_id '
			. 'AND duplicate_revision.version = canonical_revision.version '
			. 'AND duplicate_revision.id > canonical_revision.id'
		);
		if ( false === $deduplicated ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		$created = $wpdb->query(
			"ALTER TABLE `{$table}` ADD UNIQUE INDEX idx_document_version_unique (document_id, version)"
		);
		if ( false === $created && ! self::revision_unique_index_exists() ) {
			return false;
		}

		return self::revision_unique_index_exists();
	}

	/**
	 * Verify the exact unique revision index definition.
	 *
	 * @return bool
	 */
	private static function revision_unique_index_exists() {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return false;
		}

		$table = $wpdb->prefix . 'kl_revisions';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		$rows = $wpdb->get_results( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'idx_document_version_unique'" );
		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return false;
		}

		$columns = array();
		foreach ( $rows as $row ) {
			$column     = is_object( $row ) ? ( $row->Column_name ?? null ) : ( $row['Column_name'] ?? null );
			$sequence   = is_object( $row ) ? ( $row->Seq_in_index ?? null ) : ( $row['Seq_in_index'] ?? null );
			$non_unique = is_object( $row ) ? ( $row->Non_unique ?? null ) : ( $row['Non_unique'] ?? null );

			if ( null === $column || null === $sequence || 0 !== (int) $non_unique ) {
				return false;
			}
			$columns[ (int) $sequence ] = strtolower( (string) $column );
		}

		ksort( $columns );
		return array( 'document_id', 'version' ) === array_values( $columns );
	}

	/**
	 * Add FULLTEXT index on title, content, excerpt for search.
	 *
	 * Runs as ALTER TABLE because dbDelta() does not support FULLTEXT indexes.
	 * Safe to call multiple times — checks for existing index first.
	 */
	private static function add_fulltext_index() {
		global $wpdb;

		if ( self::fulltext_index_exists() ) {
			return true;
		}

		$table = $wpdb->prefix . 'kl_documents';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		$result = $wpdb->query( "ALTER TABLE `{$table}` ADD FULLTEXT INDEX idx_fulltext (title, content, excerpt)" );
		if ( false === $result ) {
			return false;
		}

		return self::fulltext_index_exists();
	}

	/**
	 * Verify the FULLTEXT index name, type, and ordered columns.
	 *
	 * @return bool
	 */
	private static function fulltext_index_exists() {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return false;
		}

		$table = $wpdb->prefix . 'kl_documents';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		$rows = $wpdb->get_results( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'idx_fulltext'" );
		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return false;
		}

		$columns = array();
		foreach ( $rows as $row ) {
			$column = is_object( $row ) ? ( $row->Column_name ?? null ) : ( $row['Column_name'] ?? null );
			$sequence = is_object( $row ) ? ( $row->Seq_in_index ?? null ) : ( $row['Seq_in_index'] ?? null );
			$type = is_object( $row ) ? ( $row->Index_type ?? null ) : ( $row['Index_type'] ?? null );

			if ( null === $column || null === $sequence || 'FULLTEXT' !== strtoupper( (string) $type ) ) {
				return false;
			}
			$columns[ (int) $sequence ] = strtolower( (string) $column );
		}

		ksort( $columns );
		return array( 'title', 'content', 'excerpt' ) === array_values( $columns );
	}

	/**
	 * Verify the mandatory dual-principal audit columns and their lookup indexes.
	 *
	 * dbDelta() can return normally even when an individual ALTER was not applied.
	 * Never persist or health-mark schema 0.8.0 until the live activity table proves
	 * that both identities can be stored and queried.
	 *
	 * @return bool
	 */
	private static function activity_principal_audit_schema_exists() {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return false;
		}

		$table = $wpdb->prefix . 'kl_activity';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix and fixed suffix.
		$column_rows = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}` WHERE Field IN ('member_user_id', 'ai_sender_user_id')" );
		if ( ! is_array( $column_rows ) ) {
			return false;
		}

		$columns = array();
		foreach ( $column_rows as $row ) {
			$field = is_object( $row ) ? ( $row->Field ?? null ) : ( $row['Field'] ?? null );
			if ( null !== $field ) {
				$columns[] = strtolower( (string) $field );
			}
		}
		sort( $columns );
		if ( array( 'ai_sender_user_id', 'member_user_id' ) !== array_values( array_unique( $columns ) ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix and fixed index names.
		$index_rows = $wpdb->get_results( "SHOW INDEX FROM `{$table}` WHERE Key_name IN ('idx_member_user', 'idx_ai_sender_user')" );
		if ( ! is_array( $index_rows ) ) {
			return false;
		}

		$indexes = array();
		foreach ( $index_rows as $row ) {
			$key      = is_object( $row ) ? ( $row->Key_name ?? null ) : ( $row['Key_name'] ?? null );
			$column   = is_object( $row ) ? ( $row->Column_name ?? null ) : ( $row['Column_name'] ?? null );
			$sequence = is_object( $row ) ? ( $row->Seq_in_index ?? null ) : ( $row['Seq_in_index'] ?? null );
			if ( null === $key || null === $column || 1 !== (int) $sequence ) {
				return false;
			}
			$indexes[ strtolower( (string) $key ) ] = strtolower( (string) $column );
		}
		ksort( $indexes );

		return array(
			'idx_ai_sender_user' => 'ai_sender_user_id',
			'idx_member_user'    => 'member_user_id',
		) === $indexes;
	}

	/**
	 * Verify every table emitted by get_sql().
	 *
	 * @return bool
	 */
	private static function all_tables_exist() {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return false;
		}

		foreach ( self::TABLE_SUFFIXES as $suffix ) {
			$table = $wpdb->prefix . $suffix;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Check if the documents table exists.
	 *
	 * @return bool
	 */
	public static function tables_exist() {
		global $wpdb;
		$table = $wpdb->prefix . 'kl_documents';
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	/**
	 * Generate the full SQL for all 9 tables.
	 *
	 * @param string $prefix           WordPress table prefix.
	 * @param string $charset_collate  Charset/collation string.
	 * @return string Combined SQL for dbDelta().
	 */
	private static function get_sql( $prefix, $charset_collate ) {
		$tables = array();

		// 1. kl_documents — main table for all knowledge layer documents.
		$tables[] = "CREATE TABLE {$prefix}kl_documents (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			slug varchar(191) NOT NULL,
			doc_type varchar(50) NOT NULL,
			title varchar(255) NOT NULL DEFAULT '',
			content longtext NOT NULL,
			excerpt text NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'active',
			source varchar(20) NOT NULL DEFAULT 'ai',
			version int unsigned NOT NULL DEFAULT 1,
			locked tinyint(1) NOT NULL DEFAULT 0,
			metadata longtext DEFAULT NULL,
			author_id bigint(20) unsigned NOT NULL DEFAULT 0,
			parent_id bigint(20) unsigned DEFAULT NULL,
			wp_post_id bigint(20) unsigned DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY idx_type_slug (doc_type, slug),
			KEY idx_type_status (doc_type, status),
			KEY idx_source (source),
			KEY idx_parent (parent_id),
			KEY idx_updated (updated_at),
			KEY idx_wp_post (wp_post_id)
		) ENGINE=InnoDB {$charset_collate};";

		// 2. kl_sessions — append-only session log.
		$tables[] = "CREATE TABLE {$prefix}kl_sessions (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			session_id varchar(64) NOT NULL,
			agent_type varchar(50) NOT NULL DEFAULT '',
			model varchar(100) NOT NULL DEFAULT '',
			started_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			ended_at datetime DEFAULT NULL,
			summary text NOT NULL,
			protocols_run longtext DEFAULT NULL,
			documents_modified longtext DEFAULT NULL,
			findings longtext DEFAULT NULL,
			whats_next text DEFAULT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY idx_session_id (session_id),
			KEY idx_started (started_at),
			KEY idx_agent (agent_type),
			KEY idx_user (user_id)
		) ENGINE=InnoDB {$charset_collate};";

		// 3. kl_observations — append-only findings from diagnostics.
		$tables[] = "CREATE TABLE {$prefix}kl_observations (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			session_id varchar(64) NOT NULL DEFAULT '',
			category varchar(50) NOT NULL DEFAULT '',
			severity varchar(20) NOT NULL DEFAULT 'info',
			description text NOT NULL,
			source_diagnostic varchar(100) DEFAULT NULL,
			status varchar(20) NOT NULL DEFAULT 'open',
			resolved_at datetime DEFAULT NULL,
			resolved_by bigint(20) unsigned DEFAULT NULL,
			resolution_note text DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY idx_status (status),
			KEY idx_session (session_id),
			KEY idx_category (category, status),
			KEY idx_created (created_at)
		) ENGINE=InnoDB {$charset_collate};";

		// 4. kl_meta — polymorphic key-value extensibility (fcom_meta pattern).
		$tables[] = "CREATE TABLE {$prefix}kl_meta (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			object_type varchar(50) NOT NULL DEFAULT '',
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			meta_key varchar(191) NOT NULL DEFAULT '',
			meta_value longtext DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY idx_object (object_type, object_id),
			KEY idx_key (meta_key)
		) ENGINE=InnoDB {$charset_collate};";

		// 5. kl_revisions — document version history.
		$tables[] = "CREATE TABLE {$prefix}kl_revisions (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			document_id bigint(20) unsigned NOT NULL,
			version int unsigned NOT NULL DEFAULT 1,
			title varchar(255) NOT NULL DEFAULT '',
			content longtext NOT NULL,
			metadata longtext DEFAULT NULL,
			changed_by bigint(20) unsigned NOT NULL DEFAULT 0,
			change_summary varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY idx_document_version_unique (document_id, version),
			KEY idx_created (created_at)
		) ENGINE=InnoDB {$charset_collate};";

		// 6. kl_tags — flat tagging system for knowledge layer entities.
		$tables[] = "CREATE TABLE {$prefix}kl_tags (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			title varchar(191) NOT NULL,
			slug varchar(191) NOT NULL,
			description text DEFAULT NULL,
			color varchar(7) DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY idx_slug (slug),
			KEY idx_title (title)
		) ENGINE=InnoDB {$charset_collate};";

		// 7. kl_activity — automatic ability execution log.
		// v0.6.0 added 8 columns for richer operational signal (issue #123):
		// response/input size + hash, memory/SQL deltas, caller origin, compiled flag, replaced surface.
		$tables[] = "CREATE TABLE {$prefix}kl_activity (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			ability_name varchar(191) NOT NULL,
			category varchar(100) NOT NULL DEFAULT '',
			input_hash varchar(64) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'success',
			error_code varchar(100) DEFAULT NULL,
			duration_ms int unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			member_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			ai_sender_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			session_id varchar(64) NOT NULL DEFAULT '',
			response_size_bytes int unsigned NOT NULL DEFAULT 0,
			response_hash varchar(64) NOT NULL DEFAULT '',
			input_size_bytes int unsigned NOT NULL DEFAULT 0,
			memory_delta_bytes bigint NOT NULL DEFAULT 0,
			sql_query_count int unsigned NOT NULL DEFAULT 0,
			caller_origin varchar(32) NOT NULL DEFAULT '',
			is_compiled tinyint(1) NOT NULL DEFAULT 0,
			replaced_surface varchar(191) DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY idx_ability (ability_name),
			KEY idx_category (category),
			KEY idx_status (status),
			KEY idx_user (user_id),
			KEY idx_member_user (member_user_id),
			KEY idx_ai_sender_user (ai_sender_user_id),
			KEY idx_session (session_id),
			KEY idx_created (created_at),
			KEY idx_caller_origin (caller_origin),
			KEY idx_is_compiled (is_compiled),
			KEY idx_response_hash (response_hash)
		) ENGINE=InnoDB {$charset_collate};";

		// 9. kl_boundary — MCP adapter boundary event log (issue #132).
		// Sister table to kl_activity. Stores metadata-only events from the
		// MCP /mcp endpoint: session lifecycle, auth denials, transport errors,
		// rate-limit hits. Never stores request/response bodies — defense-in-depth
		// sanitization applied at write time on top of adapter-side sanitization.
		$tables[] = "CREATE TABLE {$prefix}kl_boundary (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event varchar(64) NOT NULL,
			severity varchar(16) NOT NULL DEFAULT 'info',
			ip_truncated varchar(45) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			session_id varchar(64) NOT NULL DEFAULT '',
			api_key_hash varchar(64) NOT NULL DEFAULT '',
			client_name varchar(128) NOT NULL DEFAULT '',
			user_agent varchar(255) NOT NULL DEFAULT '',
			method varchar(64) NOT NULL DEFAULT '',
			request_id varchar(64) NOT NULL DEFAULT '',
			transport varchar(16) NOT NULL DEFAULT 'HTTP',
			status_code smallint(5) unsigned NOT NULL DEFAULT 0,
			error_code varchar(64) NOT NULL DEFAULT '',
			detail_json text DEFAULT NULL,
			duration_ms int unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY idx_event (event, created_at),
			KEY idx_user (user_id, created_at),
			KEY idx_session (session_id),
			KEY idx_severity (severity, created_at),
			KEY idx_created (created_at),
			KEY idx_api_key (api_key_hash)
		) ENGINE=InnoDB {$charset_collate};";

		// 8. kl_taggables — polymorphic pivot for tag assignments.
		$tables[] = "CREATE TABLE {$prefix}kl_taggables (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			tag_id bigint(20) unsigned NOT NULL,
			taggable_id bigint(20) unsigned NOT NULL,
			taggable_type varchar(50) NOT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY idx_unique_tagging (tag_id, taggable_id, taggable_type),
			KEY idx_taggable (taggable_type, taggable_id),
			KEY idx_tag (tag_id)
		) ENGINE=InnoDB {$charset_collate};";

		return implode( "\n", $tables );
	}
}
