<?php
/**
 * Canonical names for Mycelium's native WordPress abilities.
 *
 * WordPress ability names contain exactly one slash (`namespace/name`). Early
 * Mycelium development builds used a three-segment shape such as
 * `mycelium/skills/create`, which WordPress rejects. This helper keeps stored
 * pre-release agent scopes and permission overrides readable while the live
 * registry uses valid names such as `mycelium/skills-create`.
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

final class AbilityName {

	/** @var string[] Native control-plane groups carried in the ability name. */
	const NATIVE_GROUPS = array( 'abilities', 'agents', 'approvals', 'chat', 'jobs', 'settings', 'skills' );

	/**
	 * Convert a pre-release three-segment native name to its WordPress-valid form.
	 *
	 * A legacy native-group wildcard is represented internally as
	 * `mycelium/<group>-*`. It cannot become `<group>/*`, because that ordinary
	 * category wildcard also reaches non-native abilities registered in the same
	 * category.
	 *
	 * @param string $name Ability name or scope pattern.
	 * @return string
	 */
	public static function canonical( $name ) {
		$name = (string) $name;
		if ( preg_match( '#^mycelium/(' . implode( '|', self::NATIVE_GROUPS ) . ')/\*$#', $name, $matches ) ) {
			return 'mycelium/' . $matches[1] . '-*';
		}
		if ( ! preg_match( '#^mycelium/(' . implode( '|', self::NATIVE_GROUPS ) . ')/([a-z0-9-]+)$#', $name, $matches ) ) {
			return $name;
		}
		return 'mycelium/' . $matches[1] . '-' . $matches[2];
	}

	/**
	 * Return the slug prefix encoded by a canonical native wildcard pattern.
	 *
	 * Accepts either the stored legacy spelling (`mycelium/settings/*`) or its
	 * internal canonical spelling (`mycelium/settings-*`). An empty return value
	 * means the pattern is not a native wildcard.
	 *
	 * @param string $pattern Ability scope pattern.
	 * @return string
	 */
	public static function native_wildcard_prefix( $pattern ) {
		$pattern = self::canonical( $pattern );
		if ( ! preg_match( '#^mycelium/(' . implode( '|', self::NATIVE_GROUPS ) . ')-\*$#', $pattern ) ) {
			return '';
		}
		return substr( $pattern, 0, -1 );
	}

	/**
	 * Return the pre-release spelling for a canonical native name.
	 *
	 * Used only when reading existing stored permission overrides. New writes use
	 * canonical names.
	 *
	 * @param string $name Canonical or legacy ability name.
	 * @return string
	 */
	public static function legacy( $name ) {
		$name = self::canonical( $name );
		if ( preg_match( '#^mycelium/(' . implode( '|', self::NATIVE_GROUPS ) . ')-\*$#', $name, $matches ) ) {
			return 'mycelium/' . $matches[1] . '/*';
		}
		if ( ! preg_match( '#^mycelium/(' . implode( '|', self::NATIVE_GROUPS ) . ')-([a-z0-9-]+)$#', $name, $matches ) ) {
			return $name;
		}
		return 'mycelium/' . $matches[1] . '/' . $matches[2];
	}
}
