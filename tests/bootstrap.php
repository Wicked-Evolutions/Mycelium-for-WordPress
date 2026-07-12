<?php
/**
 * PHPUnit Bootstrap — Mycelium
 *
 * Two modes:
 *  1. Unit tests (no WP_TESTS_DIR) — loads stubs only. Fast, no database.
 *  2. Integration tests (WP_TESTS_DIR set) — loads the WordPress test suite.
 *
 * To run integration tests locally:
 *   export WP_TESTS_DIR=/tmp/wordpress-tests-lib
 *   bin/install-wp-tests.sh mycelium_test root '' localhost latest
 *   vendor/bin/phpunit --testsuite Integration
 *
 * @package WickedEvolutions\Mycelium
 */

define( 'MYCELIUM_TESTS', true );

$vendor_autoload = dirname( __DIR__ ) . '/vendor/autoload.php';
if ( file_exists( $vendor_autoload ) ) {
	require_once $vendor_autoload;
} else {
	// Dev clone without composer install — register the manual PSR-4 autoloader.
	spl_autoload_register(
		static function ( $class ) {
			$prefix = 'WickedEvolutions\\Mycelium\\';
			if ( strpos( $class, $prefix ) !== 0 ) {
				return;
			}
			$relative = substr( $class, strlen( $prefix ) );
			$file     = dirname( __DIR__ ) . '/src/' . str_replace( '\\', '/', $relative ) . '.php';
			if ( file_exists( $file ) ) {
				require_once $file;
			}
		}
	);
}

$wp_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( $wp_tests_dir ) {
	// ── Integration mode: full WordPress environment ──────────────────────────
	if ( ! file_exists( $wp_tests_dir . '/includes/functions.php' ) ) {
		echo "ERROR: WP_TESTS_DIR ($wp_tests_dir) does not contain the WordPress test suite.\n";
		echo "Run: bin/install-wp-tests.sh\n";
		exit( 1 );
	}

	require_once $wp_tests_dir . '/includes/functions.php';

	tests_add_filter(
		'muplugins_loaded',
		static function () {
			require_once dirname( __DIR__ ) . '/mycelium.php';
		}
	);

	require_once $wp_tests_dir . '/includes/bootstrap.php';

} else {
	// ── Unit mode: stubs only, no WordPress ───────────────────────────────────
	require_once __DIR__ . '/stubs/requests-stubs.php';
	require_once __DIR__ . '/stubs/wordpress-stubs.php';
	require_once __DIR__ . '/stubs/ai-client-stubs.php';
}
