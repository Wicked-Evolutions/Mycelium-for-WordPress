<?php
/**
 * Unit Tests — third-party vendor suites move (Stage 2.3).
 *
 * Boots the moved Astra / Spectra / Presto Player / SureCart suites through the
 * kernel — the Abilities_For_AI_Registrar compat adapter (already proven by the
 * Stage 2.1 core-library move), the suite module manifests
 * (includes/modules-suites.php), and the suite loader — and asserts the move
 * invariants in PHP:
 *
 *   - the suite manifests carry the correct detection per suite: CONSTANT for
 *     astra (ASTRA_THEME_VERSION) and surecart (SURECART_PLUGIN_FILE), CLASS for
 *     spectra (UAGB_Loader) and presto-player (PrestoPlayer\Plugin) — the
 *     class-vs-constant shape preserved per what each alpha loader checks;
 *   - the category slug each suite owns is declared DATA equal to the suite slug
 *     (never a string-concatenation guess), byte-faithful to the alpha
 *     ability-categories.php registration;
 *   - detection-guard semantics: with no suite symbol present, every suite
 *     category is guard_skipped in Phase 1 (not registered); with a symbol
 *     present (one constant suite + one class suite, in separate processes), the
 *     suite is detected and its category registers;
 *   - the compat adapter defaults the category to the suite slug and applies the
 *     Abilities for AI per-operation tier rule (read => free, write/delete => pro)
 *     for the byte-faithful suite ability files (which carry no tier key);
 *   - the category label/description are byte-faithful to the alpha.
 *
 * Mirrors the Stage 2.2 FluentSuiteMoveTest discipline: a focused move-
 * verification suite over the kernel-emitted registry, not a port of the alpha's
 * vendor-coupled suite tests (which need live Astra/Spectra/Presto/SureCart
 * classes). The full 185-slug contract is verified by the scoped fixture diff
 * (dump-suites.php vs the suite-scoped subset of afa-abilities.json), and the
 * full emitted-schema shapes by the blocking allowlisted schema gate.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Core\ModuleRegistry;

require_once dirname( __DIR__, 2 ) . '/includes/compat.php';

final class SuitesMoveTest extends TestCase {

	/** suite slug => [ detection type, detection name ] — what each alpha loader checks. */
	private const SUITE_DETECTION = array(
		'astra'         => array( 'constant', 'ASTRA_THEME_VERSION' ),
		'spectra'       => array( 'class', 'UAGB_Loader' ),
		'presto-player' => array( 'class', 'PrestoPlayer\\Plugin' ),
		'surecart'      => array( 'constant', 'SURECART_PLUGIN_FILE' ),
	);

	/** suite slug => byte-faithful category label (alpha ability-categories.php). */
	private const SUITE_LABELS = array(
		'astra'         => 'Astra',
		'spectra'       => 'Spectra',
		'presto-player' => 'Presto Player',
		'surecart'      => 'SureCart',
	);

	private static $captured_module_actions = array();

	public static function setUpBeforeClass(): void {
		global $_wp_test_action_callbacks;

		if ( ! defined( 'MYCELIUM_PATH' ) ) {
			define( 'MYCELIUM_PATH', dirname( __DIR__, 2 ) . '/' );
		}

		// Capture the suite manifest registration handler on a clean queue. Bare
		// `require` (re-includable), so this capture is independent of whether a
		// sibling test class loaded modules-suites.php first — a require_once here
		// would no-op if an earlier-alphabetical test (e.g. SkillsAgentsModulesTest,
		// which spans all manifests) already triggered the one-time load, leaving
		// this capture empty. Matches the KnowledgeLayerMoveTest bare-require form.
		$_wp_test_action_callbacks = array();
		require MYCELIUM_PATH . 'includes/modules-suites.php';
		self::$captured_module_actions = $_wp_test_action_callbacks['mycelium_register_modules'] ?? array();
	}

	/** Build a fresh registry with the suite manifests registered. */
	private function fresh_registry(): ModuleRegistry {
		global $_wp_test_action_callbacks;
		$_wp_test_action_callbacks = array(
			'mycelium_register_modules' => self::$captured_module_actions,
		);
		$registry = new ModuleRegistry();
		do_action( 'mycelium_register_modules', $registry );
		return $registry;
	}

	/**
	 * Precondition: the suite detection symbols must be ABSENT in the unit
	 * environment (the guard_skipped tests depend on it). The two constants must
	 * be undefined and the two classes must not exist.
	 */
	protected function setUp(): void {
		$this->assertFalse( defined( 'ASTRA_THEME_VERSION' ), 'Test precondition: ASTRA_THEME_VERSION must be undefined.' );
		$this->assertFalse( defined( 'SURECART_PLUGIN_FILE' ), 'Test precondition: SURECART_PLUGIN_FILE must be undefined.' );
		$this->assertFalse( class_exists( 'UAGB_Loader' ), 'Test precondition: UAGB_Loader must not exist.' );
		$this->assertFalse( class_exists( 'PrestoPlayer\\Plugin' ), 'Test precondition: PrestoPlayer\\Plugin must not exist.' );
	}

	// ── manifest detection shape (class vs constant, per suite) ──────────────

	public function test_all_suites_registered_in_manifest(): void {
		$registry = $this->fresh_registry();
		foreach ( array_keys( self::SUITE_DETECTION ) as $slug ) {
			$this->assertNotNull( $registry->get( $slug ), "Suite '{$slug}' must be registered." );
		}
	}

	public function test_suites_carry_correct_detection_type_and_name(): void {
		$registry = $this->fresh_registry();
		foreach ( self::SUITE_DETECTION as $slug => $expected ) {
			[ $type, $name ] = $expected;
			$detection       = $registry->get( $slug )->detection();
			$this->assertSame( $type, $detection['type'], "Suite '{$slug}' must detect by {$type}." );
			$this->assertSame( $name, $detection['name'], "Suite '{$slug}' must detect by symbol {$name}." );
		}
	}

	public function test_suite_category_slug_is_declared_data_equal_to_suite_slug(): void {
		$registry = $this->fresh_registry();
		foreach ( array_keys( self::SUITE_DETECTION ) as $slug ) {
			$cats = $registry->get( $slug )->categories();
			$this->assertSame( array( $slug ), $cats,
				"Suite '{$slug}' must own exactly the declared category '{$slug}'." );
		}
	}

	public function test_category_labels_are_byte_faithful_to_alpha(): void {
		$registry = $this->fresh_registry();
		foreach ( self::SUITE_LABELS as $slug => $label ) {
			$args = $registry->get( $slug )->category_args();
			$this->assertSame( $label, $args[ $slug ]['label'], "Suite '{$slug}' category label must be byte-faithful." );
			$this->assertNotEmpty( $args[ $slug ]['description'], "Suite '{$slug}' category description must be present." );
		}
	}

	public function test_astra_product_type_is_theme(): void {
		// Astra is a WordPress THEME (detected by a theme constant); the others are plugins.
		$registry = $this->fresh_registry();
		$this->assertSame( 'theme', $registry->get( 'astra' )->product_type() );
		$this->assertSame( 'plugin', $registry->get( 'spectra' )->product_type() );
		$this->assertSame( 'plugin', $registry->get( 'presto-player' )->product_type() );
		$this->assertSame( 'plugin', $registry->get( 'surecart' )->product_type() );
	}

	// ── detection-guard semantics (the binding acceptance) ───────────────────

	public function test_absent_symbol_means_suite_not_detected(): void {
		// Every suite detection symbol is absent in the unit environment, so every
		// suite must resolve as NOT detected — the guard_skipped path.
		$registry = $this->fresh_registry();
		foreach ( array_keys( self::SUITE_DETECTION ) as $slug ) {
			$this->assertFalse( $registry->is_detected( $slug ),
				"Suite '{$slug}' must be undetected when its symbol is absent." );
		}
	}

	public function test_undetected_suites_register_no_categories(): void {
		// Phase 1: with no suite symbol present, NO suite category registers
		// (guard_skipped) — abilities referencing them never silently drop because
		// they never load either.
		global $_wp_registered_ability_categories;
		$_wp_registered_ability_categories = array();

		$registry = $this->fresh_registry();
		$registry->register_categories();

		foreach ( array_keys( self::SUITE_DETECTION ) as $slug ) {
			$this->assertArrayNotHasKey( $slug, $_wp_registered_ability_categories,
				"Category '{$slug}' must NOT register when its suite is undetected." );
		}
	}

	/**
	 * Prove the DETECTED path for a CONSTANT suite (astra). Separate process so
	 * the define() does not leak into the other tests' "all symbols absent"
	 * precondition (PHP constants cannot be undefined).
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_present_constant_suite_detected_and_category_registers(): void {
		if ( ! defined( 'MYCELIUM_PATH' ) ) {
			define( 'MYCELIUM_PATH', dirname( __DIR__, 2 ) . '/' );
		}
		if ( ! defined( 'ASTRA_THEME_VERSION' ) ) {
			define( 'ASTRA_THEME_VERSION', '4.6.0' );
		}
		require_once MYCELIUM_PATH . 'includes/modules-suites.php';
		global $_wp_test_action_callbacks, $_wp_registered_ability_categories;
		$_wp_registered_ability_categories = array();

		$registry = new ModuleRegistry();
		do_action( 'mycelium_register_modules', $registry );

		$this->assertTrue( $registry->is_detected( 'astra' ),
			'astra must be detected when ASTRA_THEME_VERSION is defined.' );

		$registry->register_categories();
		$this->assertArrayHasKey( 'astra', $_wp_registered_ability_categories,
			'astra category must register when the theme constant is present.' );
		// A still-absent suite stays guard_skipped.
		$this->assertArrayNotHasKey( 'surecart', $_wp_registered_ability_categories,
			'surecart must stay guard_skipped while SURECART_PLUGIN_FILE is absent.' );
	}

	/**
	 * Prove the DETECTED path for a CLASS suite (spectra). Separate process so the
	 * eval'd class does not leak into the other tests' "class absent" precondition.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_present_class_suite_detected_and_category_registers(): void {
		if ( ! defined( 'MYCELIUM_PATH' ) ) {
			define( 'MYCELIUM_PATH', dirname( __DIR__, 2 ) . '/' );
		}
		// Make the Spectra detection class exist (the alpha detects spectra by
		// class_exists( 'UAGB_Loader' ), not a constant).
		if ( ! class_exists( 'UAGB_Loader' ) ) {
			eval( 'class UAGB_Loader {}' );
		}
		require_once MYCELIUM_PATH . 'includes/modules-suites.php';
		global $_wp_test_action_callbacks, $_wp_registered_ability_categories;
		$_wp_registered_ability_categories = array();

		$registry = new ModuleRegistry();
		do_action( 'mycelium_register_modules', $registry );

		$this->assertTrue( $registry->is_detected( 'spectra' ),
			'spectra must be detected when UAGB_Loader exists.' );

		$registry->register_categories();
		$this->assertArrayHasKey( 'spectra', $_wp_registered_ability_categories,
			'spectra category must register when UAGB_Loader exists.' );
		$this->assertArrayNotHasKey( 'astra', $_wp_registered_ability_categories,
			'astra must stay guard_skipped while ASTRA_THEME_VERSION is absent.' );
	}

	// ── compat adapter: category defaulting + AFA per-operation tier ─────────

	public function test_adapter_defaults_category_to_suite_slug(): void {
		global $_wp_registered_abilities;
		$_wp_registered_abilities = array();

		$reg = new Abilities_For_AI_Registrar( 'surecart', 'manage_options' );
		$reg->read( 'surecart/list-products', array(
			'label'       => 'List Products',
			'description' => 'T',
			'callback'    => static function () {
				return array();
			},
		) );

		$this->assertSame( 'surecart', $_wp_registered_abilities['surecart/list-products']['category'] );
	}

	public function test_adapter_applies_afa_per_operation_tier(): void {
		// The Abilities for AI rule: read => free, write/delete => pro. The
		// byte-faithful suite files carry no tier key; the adapter (Stage 2.1)
		// applies the per-operation default through the kernel Registrar.
		global $_wp_registered_abilities;
		$_wp_registered_abilities = array();

		$reg = new Abilities_For_AI_Registrar( 'astra', 'edit_posts' );
		$reg->read( 'astra/get-settings', array(
			'label' => 'Get', 'description' => 'T',
			'callback' => static function () { return array(); },
		) );
		$reg->write( 'astra/update-settings', array(
			'label' => 'Set', 'description' => 'T',
			'callback' => static function () {},
		) );
		$reg->delete( 'astra/delete-custom-layout', array(
			'label' => 'Del', 'description' => 'T',
			'callback' => static function () {},
		) );

		$this->assertSame( 'free', $_wp_registered_abilities['astra/get-settings']['meta']['tier'],
			'read must default to free (AFA rule).' );
		$this->assertSame( 'pro', $_wp_registered_abilities['astra/update-settings']['meta']['tier'],
			'write must default to pro (AFA rule).' );
		$this->assertSame( 'pro', $_wp_registered_abilities['astra/delete-custom-layout']['meta']['tier'],
			'delete must default to pro (AFA rule).' );
	}
}
