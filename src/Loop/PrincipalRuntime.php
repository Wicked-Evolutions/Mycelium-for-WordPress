<?php
/**
 * Request-local principal context for passive activity logging.
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

final class PrincipalRuntime {

	/** @var RunPrincipals[] */
	private static $stack = array();

	public static function enter( RunPrincipals $principals ) {
		self::$stack[] = $principals;
	}

	public static function leave() {
		array_pop( self::$stack );
	}

	/** @return RunPrincipals|null */
	public static function current() {
		$current = end( self::$stack );
		return $current instanceof RunPrincipals ? $current : null;
	}

	/** Test/request cleanup safety. */
	public static function reset() {
		self::$stack = array();
	}
}
