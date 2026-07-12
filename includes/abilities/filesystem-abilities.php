<?php
/**
 * Filesystem Abilities
 *
 * Read and write files within the WordPress installation directory.
 * Uses native PHP filesystem functions (not WP_Filesystem) — on CageFS/CloudLinux
 * environments PHP runs as the file owner, making the transport layer unnecessary.
 *
 * Security: extension whitelist, ABSPATH containment, traversal and symlink rejection.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package Abilities_For_AI
 */

defined( 'ABSPATH' ) || exit;

// ============================================================
// Security Helpers
// ============================================================

/**
 * Check whether a normalized path is inside a normalized directory boundary.
 *
 * @param string $path      Path to test.
 * @param string $directory Root directory.
 * @return bool True when the path is the directory itself or one of its children.
 */
function wp_abilities_filesystem_path_is_within( $path, $directory ) {
	$path      = rtrim( wp_normalize_path( $path ), '/' );
	$directory = rtrim( wp_normalize_path( $directory ), '/' );

	return $path === $directory || strpos( $path, $directory . '/' ) === 0;
}

/**
 * Reject a caller-visible or canonical path to a sensitive file.
 *
 * @param string $path Path whose basename and extension should be checked.
 * @return true|WP_Error True when allowed, WP_Error when denied.
 */
function wp_abilities_filesystem_check_denied_path( $path ) {
	$basename          = strtolower( basename( $path ) );
	$denied_files      = array( 'wp-config.php', '.htaccess', '.htpasswd', '.env', '.user.ini', 'php.ini' );
	$denied_extensions = array( 'sql', 'pem', 'key', 'crt' );
	$denied_patterns   = array( 'debug.log', 'error_log', 'error.log' );

	if ( in_array( $basename, $denied_files, true ) ) {
		return wp_abilities_error( 'rest_forbidden', "Access to '{$basename}' is denied. This file contains sensitive configuration data." );
	}

	$ext = strtolower( pathinfo( $basename, PATHINFO_EXTENSION ) );
	if ( in_array( $ext, $denied_extensions, true ) ) {
		return wp_abilities_error( 'rest_forbidden', "Access to .{$ext} files is denied. These files may contain sensitive data." );
	}

	if ( in_array( $basename, $denied_patterns, true ) ) {
		return wp_abilities_error( 'rest_forbidden', "Access to '{$basename}' is denied. Log files may contain sensitive information." );
	}

	return true;
}

/**
 * Validate that a path is safe — within ABSPATH, no traversal.
 *
 * @param string $relative_path Relative path from ABSPATH.
 * @param bool   $must_exist    Whether the target must already exist.
 * @return string|WP_Error Absolute path on success, WP_Error on failure.
 */
function wp_abilities_filesystem_validate_path( $relative_path, $must_exist = true ) {
	if ( empty( $relative_path ) || ! is_string( $relative_path ) ) {
		return wp_abilities_error( 'ability_invalid_input', 'Path is required and must be a string.' );
	}

	if ( preg_match( '#(^|[/\\\\])\.\.([/\\\\]|$)#', $relative_path ) ) {
		return wp_abilities_error( 'ability_invalid_input', 'Path traversal (../) is not allowed.' );
	}

	$deny_check = wp_abilities_filesystem_check_denied_path( $relative_path );
	if ( is_wp_error( $deny_check ) ) {
		return $deny_check;
	}

	$normalized    = wp_normalize_path( ABSPATH . ltrim( $relative_path, '/' ) );
	$resolved_root = realpath( ABSPATH );
	$root          = wp_normalize_path( false !== $resolved_root ? $resolved_root : ABSPATH );

	if ( $must_exist ) {
		$resolved = realpath( $normalized );
		if ( $resolved === false ) {
			return wp_abilities_error( 'not_found', 'Path does not exist.' );
		}
		$resolved = wp_normalize_path( $resolved );
		if ( ! wp_abilities_filesystem_path_is_within( $resolved, $root ) ) {
			return wp_abilities_error( 'ability_invalid_input', 'Path resolves outside the WordPress installation.' );
		}
		$deny_check = wp_abilities_filesystem_check_denied_path( $resolved );
		if ( is_wp_error( $deny_check ) ) {
			return $deny_check;
		}
		return $resolved;
	}

	// Never follow a caller-controlled link during a write. Besides escaping
	// ABSPATH, a benign-looking .txt link could target executable PHP.
	if ( is_link( $normalized ) ) {
		return wp_abilities_error( 'rest_forbidden', 'Writing through symbolic links is not allowed.' );
	}

	if ( file_exists( $normalized ) ) {
		$resolved = realpath( $normalized );
		if ( false === $resolved ) {
			return wp_abilities_error( 'ability_invalid_input', 'Could not resolve the target path.' );
		}
		$resolved = wp_normalize_path( $resolved );
		if ( ! wp_abilities_filesystem_path_is_within( $resolved, $root ) ) {
			return wp_abilities_error( 'ability_invalid_input', 'Target resolves outside the WordPress installation.' );
		}
		$deny_check = wp_abilities_filesystem_check_denied_path( $resolved );
		if ( is_wp_error( $deny_check ) ) {
			return $deny_check;
		}
		return $resolved;
	}

	$parent          = dirname( $normalized );
	$resolved_parent = realpath( $parent );
	if ( $resolved_parent === false ) {
		return wp_abilities_error( 'parent_not_found', 'Parent directory does not exist.' );
	}
	$resolved_parent = wp_normalize_path( $resolved_parent );
	if ( ! wp_abilities_filesystem_path_is_within( $resolved_parent, $root ) ) {
		return wp_abilities_error( 'ability_invalid_input', 'Target directory resolves outside the WordPress installation.' );
	}

	return $resolved_parent . '/' . basename( $normalized );
}

/**
 * Check whether a file extension is allowed for write operations.
 *
 * @param string $path      File path to check.
 * @param bool   $allow_php Whether deletion of an existing .php file is allowed.
 * @return true|WP_Error True if allowed, WP_Error if blocked.
 */
function wp_abilities_filesystem_check_extension( $path, $allow_php = false ) {
	$allowed = array( 'css', 'js', 'json', 'md', 'txt', 'html' );
	if ( $allow_php ) {
		$allowed[] = 'php';
	}
	$blocked  = array( 'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phar', 'phps', 'phtml', 'htaccess', 'sh', 'exe', 'bat' );
	$ext      = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );

	if ( in_array( $ext, $blocked, true ) && ! ( $allow_php && 'php' === $ext ) ) {
		return wp_abilities_error( 'ability_invalid_input', "Writing to .{$ext} files is not allowed." );
	}
	if ( ! in_array( $ext, $allowed, true ) ) {
		return wp_abilities_error( 'ability_invalid_input', "Extension .{$ext} is not in the allowed list: " . implode( ', ', $allowed ) );
	}

	return true;
}

/**
 * Resolve the additional capability required for a filesystem target.
 *
 * Generic writes require update_core. Targets under plugin or theme roots also
 * require the corresponding editor capability so delegated administrators
 * cannot use this ability to cross WordPress capability boundaries.
 *
 * @param string $path Canonical absolute path.
 * @return string|null Additional capability, or null for other core paths.
 */
function wp_abilities_filesystem_target_capability( $path ) {
	$path = wp_normalize_path( $path );

	$plugin_roots = array();
	if ( defined( 'WP_PLUGIN_DIR' ) ) {
		$plugin_roots[] = WP_PLUGIN_DIR;
	}
	if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
		$plugin_roots[] = WPMU_PLUGIN_DIR;
	}
	if ( defined( 'WP_CONTENT_DIR' ) ) {
		$plugin_roots[] = WP_CONTENT_DIR . '/plugins';
		$plugin_roots[] = WP_CONTENT_DIR . '/mu-plugins';
	} else {
		$plugin_roots[] = ABSPATH . 'wp-content/plugins';
		$plugin_roots[] = ABSPATH . 'wp-content/mu-plugins';
	}

	foreach ( array_unique( $plugin_roots ) as $root ) {
		$resolved_root = realpath( $root );
		$root          = false !== $resolved_root ? $resolved_root : $root;
		if ( wp_abilities_filesystem_path_is_within( $path, $root ) ) {
			return 'edit_plugins';
		}
	}

	$theme_root = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/themes' : ABSPATH . 'wp-content/themes';
	$resolved_theme_root = realpath( $theme_root );
	$theme_root          = false !== $resolved_theme_root ? $resolved_theme_root : $theme_root;
	if ( wp_abilities_filesystem_path_is_within( $path, $theme_root ) ) {
		return 'edit_themes';
	}

	return null;
}

/**
 * Enforce WordPress's complete filesystem-modification boundary.
 *
 * @param string $path       Canonical target path.
 * @param string $context    Context passed to wp_is_file_mod_allowed().
 * @param string $capability Base capability required for the operation.
 * @return true|WP_Error
 */
function wp_abilities_filesystem_require_modification_access( $path, $context, $capability = 'update_core' ) {
	if ( ! current_user_can( $capability ) ) {
		return wp_abilities_error( 'rest_forbidden', 'You do not have permission to modify WordPress installation files.' );
	}
	if ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( $context ) ) {
		return wp_abilities_error( 'rest_forbidden', 'WordPress has disabled file modifications for this operation.' );
	}
	if ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) {
		return wp_abilities_error( 'rest_forbidden', 'File modifications are disabled (DISALLOW_FILE_MODS is set in wp-config.php).' );
	}
	if ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) {
		return wp_abilities_error( 'rest_forbidden', 'File editing is disabled (DISALLOW_FILE_EDIT is set in wp-config.php).' );
	}

	$target_capability = wp_abilities_filesystem_target_capability( $path );
	if ( $target_capability && ! current_user_can( $target_capability ) ) {
		return wp_abilities_error( 'rest_forbidden', 'You do not have permission to modify files in this WordPress component.' );
	}

	return true;
}

// ============================================================
// Ability Registration
// ============================================================

add_action( 'wp_abilities_api_init', function() {
	$reg = new Abilities_For_AI_Registrar( 'filesystem', 'manage_options' );

	// ===== FILESYSTEM — READ =====

	$reg->read( 'filesystem/list-directory', array(
		'label'       => 'List Directory',
		'compiled'    => false,
		'replaces'    => null,
		'description' => 'List files and folders in a directory within the WordPress installation.',
		'input_schema' => array(
			'type'       => 'object',
			'properties' => array(
				'path' => array( 'type' => 'string', 'description' => 'Relative path from ABSPATH (default: root)' ),
			),
		),
		'output_schema' => abilities_for_ai_schema_item_output( array(
			'path'  => array( 'type' => 'string' ),
			'total' => array( 'type' => 'integer' ),
			'items' => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
		) ),
		'callback' => function( $params ) {
			$path = $params['path'] ?? '';
			if ( empty( $path ) ) {
				$path = '.';
			}
			$abs = wp_abilities_filesystem_validate_path( $path, true );
			if ( is_wp_error( $abs ) ) {
				return $abs;
			}
			if ( ! is_dir( $abs ) ) {
				return wp_abilities_error( 'ability_invalid_input', 'Path is not a directory.' );
			}
			$entries = @scandir( $abs );
			if ( $entries === false ) {
				return wp_abilities_error( 'ability_invalid_input', 'Could not read directory.' );
			}
			$items = array();
			foreach ( $entries as $entry ) {
				if ( $entry === '.' || $entry === '..' ) {
					continue;
				}
				$full    = $abs . '/' . $entry;
				$stat    = @stat( $full );
				$items[] = array(
					'name'        => $entry,
					'type'        => is_dir( $full ) ? 'folder' : 'file',
					'size'        => $stat ? $stat['size'] : 0,
					'modified'    => $stat ? date( 'Y-m-d H:i:s', $stat['mtime'] ) : null,
					'permissions' => $stat ? decoct( $stat['mode'] & 0777 ) : null,
				);
			}
			return array(
				'path'  => $path,
				'items' => $items,
				'total' => count( $items ),
			);
		},
	) );

	$reg->read( 'filesystem/read-file', array(
		'label'       => 'Read File',
		'compiled'    => false,
		'replaces'    => null,
		'description' => 'Read the content of a file within the WordPress installation. Limited to 1MB.',
		'input_schema' => array(
			'type'       => 'object',
			'required'   => array( 'path' ),
			'properties' => array(
				'path' => array( 'type' => 'string', 'description' => 'Relative path from ABSPATH' ),
			),
		),
		'output_schema' => abilities_for_ai_schema_item_output( array(
			'content'  => array( 'type' => 'string' ),
			'encoding' => array( 'type' => 'string' ),
			'metadata' => array( 'type' => 'object' ),
		) ),
		'callback' => function( $params ) {
			$abs = wp_abilities_filesystem_validate_path( $params['path'] ?? '', true );
			if ( is_wp_error( $abs ) ) {
				return $abs;
			}
			if ( ! is_file( $abs ) ) {
				return wp_abilities_error( 'ability_invalid_input', 'Path is not a file.' );
			}
			$size = filesize( $abs );
			if ( $size > MB_IN_BYTES ) {
				return wp_abilities_error( 'ability_invalid_input', 'File exceeds 1MB limit (' . size_format( $size ) . ').' );
			}
			$content = @file_get_contents( $abs );
			if ( $content === false ) {
				return wp_abilities_error( 'ability_invalid_input', 'Could not read file.' );
			}
			return array(
				'content'  => $content,
				'encoding' => 'utf-8',
				'metadata' => array(
					'size'     => $size,
					'modified' => date( 'Y-m-d H:i:s', filemtime( $abs ) ),
				),
			);
		},
	) );

	// ===== FILESYSTEM — WRITE =====

	$reg->write( 'filesystem/write-file', array(
		'capability'  => 'update_core',
		'label'       => 'Write File',
		'compiled'    => false,
		'replaces'    => null,
		'description' => 'Write or append non-executable text content to a file within the WordPress installation. Allowed extensions: css, js, json, md, txt, html.',
		'input_schema' => array(
			'type'       => 'object',
			'required'   => array( 'path', 'content' ),
			'properties' => array(
				'path'    => array( 'type' => 'string', 'description' => 'Relative path from ABSPATH' ),
				'content' => array( 'type' => 'string', 'description' => 'The file content to write' ),
				'append'  => array( 'type' => 'boolean', 'description' => 'Append instead of overwrite (default: false)' ),
			),
		),
		'output_schema' => abilities_for_ai_schema_success_output( array(
			'bytes_written' => array( 'type' => 'integer' ),
			'path'          => array( 'type' => 'string' ),
			'mode'          => array( 'type' => 'string' ),
		) ),
		'annotations' => array( 'destructive' => true, 'idempotent' => false ),
		'callback' => function( $params ) {
			$path    = $params['path'] ?? '';
			$content = $params['content'] ?? '';
			$append  = ! empty( $params['append'] );
			if ( false !== strpos( $content, '<?' ) ) {
				return wp_abilities_error( 'ability_invalid_input', 'Executable PHP tags are not allowed in file content.' );
			}

			$ext_check = wp_abilities_filesystem_check_extension( $path );
			if ( is_wp_error( $ext_check ) ) {
				return $ext_check;
			}

			$abs = wp_abilities_filesystem_validate_path( $path, false );
			if ( is_wp_error( $abs ) ) {
				return $abs;
			}
			$access = wp_abilities_filesystem_require_modification_access( $abs, 'mycelium_filesystem_write_file' );
			if ( is_wp_error( $access ) ) {
				return $access;
			}

			// Re-check the canonical destination so an alias cannot disguise an
			// executable extension.
			$ext_check = wp_abilities_filesystem_check_extension( $abs );
			if ( is_wp_error( $ext_check ) ) {
				return $ext_check;
			}

			$flags  = $append ? FILE_APPEND : 0;
			$result = @file_put_contents( $abs, $content, $flags );
			if ( $result === false ) {
				return wp_abilities_error( 'ability_invalid_input', 'Could not write to file. Check permissions.' );
			}

			return array(
				'success'       => true,
				'bytes_written' => $result,
				'path'          => $path,
				'mode'          => $append ? 'append' : 'overwrite',
			);
		},
	) );

	$reg->write( 'theme/update-asset', array(
		'capability'  => 'edit_themes',
		'label'       => 'Update Theme Asset',
		'compiled'    => false,
		'replaces'    => null,
		'description' => "Write a file to the active theme's assets/ directory. Restricted to css, js, json, md extensions. Asset type is auto-detected from the filename extension if not provided.",
		'input_schema' => array(
			'type'       => 'object',
			'required'   => array( 'filename', 'content' ),
			'properties' => array(
				'asset_type' => array( 'type' => 'string', 'description' => 'Asset type: css, js, json, or md. Optional — auto-detected from filename extension if omitted.' ),
				'filename'   => array( 'type' => 'string', 'description' => 'Filename (e.g., custom.css)' ),
				'content'    => array( 'type' => 'string', 'description' => 'File content to write' ),
			),
		),
		'output_schema' => abilities_for_ai_schema_success_output( array(
			'theme' => array( 'type' => 'string' ),
			'path'  => array( 'type' => 'string' ),
		) ),
		'callback' => function( $params ) {
			$filename      = sanitize_file_name( $params['filename'] ?? '' );
			$content       = $params['content'] ?? '';
			$allowed_types = array( 'css', 'js', 'json', 'md' );
			$ext           = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );

			// Auto-detect asset_type from extension if not provided.
			$asset_type = sanitize_text_field( $params['asset_type'] ?? $ext );

			if ( ! in_array( $asset_type, $allowed_types, true ) ) {
				return wp_abilities_error( 'ability_invalid_input', 'Asset type must be: ' . implode( ', ', $allowed_types ) );
			}

			if ( $ext !== $asset_type ) {
				return wp_abilities_error( 'ability_invalid_input', "Filename extension .{$ext} does not match asset_type '{$asset_type}'." );
			}

			$theme_dir  = get_stylesheet_directory();
			$assets_dir = $theme_dir . '/assets/' . $asset_type;
			$access     = wp_abilities_filesystem_require_modification_access( $assets_dir . '/' . $filename, 'mycelium_theme_update_asset', 'edit_themes' );
			if ( is_wp_error( $access ) ) {
				return $access;
			}

			if ( ! is_dir( $assets_dir ) ) {
				if ( ! wp_mkdir_p( $assets_dir ) ) {
					return wp_abilities_error( 'ability_invalid_input', "Could not create directory: assets/{$asset_type}/" );
				}
			}

			$target     = $assets_dir . '/' . $filename;
			if ( is_link( $target ) ) {
				return wp_abilities_error( 'rest_forbidden', 'Writing through symbolic links is not allowed.' );
			}
			$resolved   = wp_normalize_path( realpath( dirname( $target ) ) . '/' . basename( $target ) );
			$resolved_theme = realpath( $theme_dir );
			$theme_norm     = wp_normalize_path( false !== $resolved_theme ? $resolved_theme : $theme_dir );
			if ( ! wp_abilities_filesystem_path_is_within( $resolved, $theme_norm ) ) {
				return wp_abilities_error( 'ability_invalid_input', 'Resolved path escapes the theme directory.' );
			}
			$access = wp_abilities_filesystem_require_modification_access( $resolved, 'mycelium_theme_update_asset', 'edit_themes' );
			if ( is_wp_error( $access ) ) {
				return $access;
			}

			$result = @file_put_contents( $target, $content );
			if ( $result === false ) {
				return wp_abilities_error( 'ability_invalid_input', 'Could not write theme asset. Check permissions.' );
			}

			return array(
				'success' => true,
				'theme'   => wp_get_theme()->get( 'Name' ),
				'path'    => "assets/{$asset_type}/{$filename}",
			);
		},
	) );

	$reg->write( 'filesystem/create-directory', array(
		'capability'  => 'update_core',
		'label'       => 'Create Directory',
		'compiled'    => false,
		'replaces'    => null,
		'description' => 'Create a directory within the WordPress installation. Creates parent directories recursively (like mkdir -p). Permissions set to 0755.',
		'tier'        => 'free',
		'input_schema' => array(
			'type'       => 'object',
			'required'   => array( 'path' ),
			'properties' => array(
				'path' => array( 'type' => 'string', 'description' => 'Relative path from ABSPATH' ),
			),
		),
		'output_schema' => abilities_for_ai_schema_success_output( array(
			'path'    => array( 'type' => 'string' ),
			'created' => array( 'type' => 'boolean' ),
		) ),
		'callback' => function( $params ) {
			$path = $params['path'] ?? '';
			if ( empty( $path ) || ! is_string( $path ) ) {
				return wp_abilities_error( 'ability_invalid_input', 'Path is required and must be a string.' );
			}

			if ( preg_match( '#(^|[/\\\\])\.\.([/\\\\]|$)#', $path ) ) {
				return wp_abilities_error( 'ability_invalid_input', 'Path traversal (../) is not allowed.' );
			}

			$normalized    = wp_normalize_path( ABSPATH . ltrim( $path, '/' ) );
			$resolved_root = realpath( ABSPATH );
			$abspath       = wp_normalize_path( false !== $resolved_root ? $resolved_root : ABSPATH );

			$probe = $normalized;
			while ( ! file_exists( $probe ) && dirname( $probe ) !== $probe ) {
				$probe = dirname( $probe );
			}
			$resolved_probe = realpath( $probe );
			if ( false === $resolved_probe || ! wp_abilities_filesystem_path_is_within( $resolved_probe, $abspath ) ) {
				return wp_abilities_error( 'ability_invalid_input', 'Path resolves outside the WordPress installation.' );
			}
			$suffix     = substr( $normalized, strlen( rtrim( $probe, '/' ) ) );
			$normalized = wp_normalize_path( rtrim( $resolved_probe, '/' ) . $suffix );
			$access     = wp_abilities_filesystem_require_modification_access( $normalized, 'mycelium_filesystem_create_directory' );
			if ( is_wp_error( $access ) ) {
				return $access;
			}

			if ( is_dir( $normalized ) ) {
				return array( 'success' => true, 'path' => $path, 'created' => false );
			}

			$result = wp_mkdir_p( $normalized );
			if ( ! $result ) {
				return wp_abilities_error( 'ability_invalid_input', 'Could not create directory. Check permissions.' );
			}

			return array( 'success' => true, 'path' => $path, 'created' => true );
		},
	) );

	$reg->write( 'filesystem/write-binary', array(
		'capability'  => 'update_core',
		'label'       => 'Write Binary File',
		'compiled'    => false,
		'replaces'    => null,
		'description' => 'Write base64-encoded binary content to a file within the WordPress installation. Active SVG content is not allowed.',
		'input_schema' => array(
			'type'       => 'object',
			'required'   => array( 'path', 'content' ),
			'properties' => array(
				'path'    => array( 'type' => 'string', 'description' => 'Relative path from ABSPATH' ),
				'content' => array( 'type' => 'string', 'description' => 'Base64-encoded binary content' ),
			),
		),
		'output_schema' => abilities_for_ai_schema_success_output( array(
			'bytes_written' => array( 'type' => 'integer' ),
			'path'          => array( 'type' => 'string' ),
		) ),
		'callback' => function( $params ) {
			$path    = $params['path'] ?? '';
			$content = $params['content'] ?? '';

			$allowed_binary = array( 'woff2', 'woff', 'ttf', 'otf', 'eot', 'ico', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'avif' );
			$ext            = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
			if ( ! in_array( $ext, $allowed_binary, true ) ) {
				return wp_abilities_error( 'ability_invalid_input', "Extension .{$ext} is not in the allowed binary list: " . implode( ', ', $allowed_binary ) );
			}

			$abs = wp_abilities_filesystem_validate_path( $path, false );
			if ( is_wp_error( $abs ) ) {
				return $abs;
			}
			$access = wp_abilities_filesystem_require_modification_access( $abs, 'mycelium_filesystem_write_binary' );
			if ( is_wp_error( $access ) ) {
				return $access;
			}

			$decoded = base64_decode( $content, true );
			if ( $decoded === false ) {
				return wp_abilities_error( 'ability_invalid_input', 'Content is not valid base64.' );
			}

			$result = @file_put_contents( $abs, $decoded );
			if ( $result === false ) {
				return wp_abilities_error( 'ability_invalid_input', 'Could not write to file. Check permissions.' );
			}

			return array(
				'success'       => true,
				'bytes_written' => $result,
				'path'          => $path,
			);
		},
	) );

	$reg->write( 'filesystem/fetch-remote', array(
		'capability'  => 'update_core',
		'label'       => 'Fetch Remote File',
		'compiled'    => false,
		'replaces'    => null,
		'description' => 'Download a non-PHP allowlisted asset from a remote URL and save it within the WordPress installation. Rejects private/internal IPs to prevent SSRF.',
		'input_schema' => array(
			'type'       => 'object',
			'required'   => array( 'url', 'path' ),
			'properties' => array(
				'url'       => array( 'type' => 'string', 'description' => 'Remote URL to download (must be http:// or https://)' ),
				'path'      => array( 'type' => 'string', 'description' => 'Relative destination path from ABSPATH' ),
				'overwrite' => array( 'type' => 'boolean', 'description' => 'Overwrite if file already exists (default: false)' ),
			),
		),
		'output_schema' => abilities_for_ai_schema_success_output( array(
			'path'          => array( 'type' => 'string' ),
			'bytes_written' => array( 'type' => 'integer' ),
			'content_type'  => array( 'type' => 'string' ),
		) ),
		'callback' => function( $params ) {
			$url       = $params['url'] ?? '';
			$path      = $params['path'] ?? '';
			$overwrite = ! empty( $params['overwrite'] );

			// --- Extension whitelist (text + binary) ---
			$allowed = array(
				'css', 'js', 'json', 'md', 'txt', 'html',
				'woff2', 'woff', 'ttf', 'otf', 'eot',
				'ico', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'avif',
			);
			$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
			$blocked = array( 'phtml', 'htaccess', 'sh', 'exe', 'bat' );
			if ( in_array( $ext, $blocked, true ) ) {
				return wp_abilities_error( 'ability_invalid_input', "Writing to .{$ext} files is not allowed." );
			}
			if ( ! in_array( $ext, $allowed, true ) ) {
				return wp_abilities_error( 'ability_invalid_input', "Extension .{$ext} is not in the allowed list: " . implode( ', ', $allowed ) );
			}

			// --- Path validation (ABSPATH containment, denylist, traversal) ---
			$abs = wp_abilities_filesystem_validate_path( $path, false );
			if ( is_wp_error( $abs ) ) {
				return $abs;
			}
			$access = wp_abilities_filesystem_require_modification_access( $abs, 'mycelium_filesystem_fetch_remote' );
			if ( is_wp_error( $access ) ) {
				return $access;
			}

			// --- Overwrite check ---
			if ( ! $overwrite && file_exists( $abs ) ) {
				return wp_abilities_error( 'ability_invalid_input', 'File already exists. Set overwrite to true to replace it.' );
			}

			// --- SSRF-guarded download (DNS pinning + reject_unsafe_urls on redirects) ---
			$response = wp_abilities_safe_remote_get( $url, array(
				'timeout'   => 30,
				'sslverify' => true,
			) );

			if ( is_wp_error( $response ) ) {
				$code = $response->get_error_code();
				if ( $code === 'rest_forbidden' || $code === 'ability_invalid_input' ) {
					return $response;
				}
				return wp_abilities_error( 'ability_invalid_input', 'Download failed: ' . $response->get_error_message() );
			}

			$status_code = (int) wp_remote_retrieve_response_code( $response );
			if ( $status_code < 200 || $status_code >= 300 ) {
				return wp_abilities_error( 'ability_invalid_input', "Download failed with HTTP {$status_code}." );
			}

			$body = wp_remote_retrieve_body( $response );
			if ( empty( $body ) ) {
				return wp_abilities_error( 'ability_invalid_input', 'Downloaded file is empty.' );
			}

			// Stage beside the destination so rename() is an atomic same-filesystem
			// replacement and a failed/partial write never damages the target.
			$tmp = @tempnam( dirname( $abs ), '.mycelium-fetch-' );
			if ( false === $tmp || ! wp_abilities_filesystem_path_is_within( $tmp, dirname( $abs ) ) ) {
				if ( is_string( $tmp ) ) {
					@unlink( $tmp );
				}
				return wp_abilities_error( 'ability_invalid_input', 'Could not create a temporary file for download.' );
			}

			$result = @file_put_contents( $tmp, $body );
			if ( false === $result || $result !== strlen( $body ) ) {
				@unlink( $tmp );
				return wp_abilities_error( 'ability_invalid_input', 'Could not write the complete download to a temporary file.' );
			}

			$existing_mode = @fileperms( $abs );
			@chmod( $tmp, false !== $existing_mode ? $existing_mode & 0777 : 0666 & ~umask() );

			$revalidated = wp_abilities_filesystem_validate_path( $path, false );
			if ( is_wp_error( $revalidated ) || $revalidated !== $abs || ( ! $overwrite && file_exists( $abs ) ) ) {
				@unlink( $tmp );
				return is_wp_error( $revalidated )
					? $revalidated
					: wp_abilities_error( 'ability_invalid_input', 'Destination changed while the download was in progress.' );
			}

			if ( ! @rename( $tmp, $abs ) ) {
				@unlink( $tmp );
				return wp_abilities_error( 'ability_invalid_input', 'Could not atomically replace the destination file.' );
			}

			$content_type = wp_remote_retrieve_header( $response, 'content-type' );

			return array(
				'success'       => true,
				'path'          => $path,
				'bytes_written' => $result,
				'content_type'  => $content_type ?: 'unknown',
			);
		},
	) );

	// ===== FILESYSTEM — DELETE =====

	$reg->delete( 'filesystem/delete-file', array(
		'capability'  => 'update_core',
		'label'       => 'Delete File',
		'compiled'    => false,
		'replaces'    => null,
		'description' => 'Delete a non-executable allowlisted file within the WordPress installation.',
		'input_schema' => array(
			'type'       => 'object',
			'required'   => array( 'path' ),
			'properties' => array(
				'path' => array(
					'type'        => 'string',
					'description' => 'Relative path from ABSPATH',
				),
			),
		),
		'output_schema' => abilities_for_ai_schema_success_output( array(
			'path'    => array( 'type' => 'string' ),
			'deleted' => array( 'type' => 'boolean' ),
		) ),
		'callback' => function( $params ) {
			$path = $params['path'] ?? '';

			$ext_check = wp_abilities_filesystem_check_extension( $path );
			if ( is_wp_error( $ext_check ) ) {
				return $ext_check;
			}

			$abs = wp_abilities_filesystem_validate_path( $path, true );
			if ( is_wp_error( $abs ) ) {
				return $abs;
			}
			$ext_check = wp_abilities_filesystem_check_extension( $abs );
			if ( is_wp_error( $ext_check ) ) {
				return $ext_check;
			}
			$access = wp_abilities_filesystem_require_modification_access( $abs, 'mycelium_filesystem_delete_file' );
			if ( is_wp_error( $access ) ) {
				return $access;
			}

			if ( ! is_file( $abs ) ) {
				return wp_abilities_error( 'ability_invalid_input', 'Path is not a file.' );
			}

			$result = @unlink( $abs );
			if ( ! $result ) {
				return wp_abilities_error( 'ability_invalid_input', 'Could not delete file. Check permissions.' );
			}

			return array( 'success' => true, 'path' => $path, 'deleted' => true );
		},
	) );
} );
