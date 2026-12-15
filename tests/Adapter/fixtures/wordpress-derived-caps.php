<?php
/**
 * WordPress-derived capability stubs for SelectedRoleEnforcerTest.
 *
 * @package WickedEvolutions\McpAdapter\Tests
 */

function wp_maybe_grant_install_languages_cap( array $caps ): array {
	if ( ! empty( $caps['update_core'] ) || ! empty( $caps['install_plugins'] ) || ! empty( $caps['install_themes'] ) ) {
		$caps['install_languages'] = true;
	}
	return $caps;
}

function wp_maybe_grant_resume_extensions_caps( array $caps ): array {
	if ( ! empty( $caps['activate_plugins'] ) ) {
		$caps['resume_plugins'] = true;
	}
	if ( ! empty( $caps['switch_themes'] ) ) {
		$caps['resume_themes'] = true;
	}
	return $caps;
}

function wp_maybe_grant_site_health_caps( array $caps, array $required, array $args, object $user ): array {
	// This fixture represents a regular site user, including in multisite.
	if ( ! empty( $caps['install_plugins'] ) && ! is_multisite() ) {
		$caps['view_site_health_checks'] = true;
	}
	return $caps;
}
