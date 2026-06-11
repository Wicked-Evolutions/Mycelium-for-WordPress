<?php
/**
 * Unit Tests — Core\Module + Core\ModuleRegistry (Stage 1.3).
 *
 * Covers the manifest model, runtime detection resolution (constant present /
 * absent, the preferred constant signal + the class fallback), the
 * enabled/detected state surface, and the two-phase discipline: category
 * registration on the categories hook with per-module detection guards, the
 * guarded-category skip behavior matching the harness `guard_skipped`
 * semantics, and category-before-ability timing.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Core\Module;
use WickedEvolutions\Mycelium\Core\ModuleRegistry;

class ModuleRegistryTest extends TestCase {

	protected function setUp(): void {
		global $_wp_registered_ability_categories, $_wp_registered_abilities;
		$_wp_registered_ability_categories = array();
		$_wp_registered_abilities          = array();
	}

	// ── Module manifest ─────────────────────────────────────────────────────────

	public function test_manifest_carries_declared_fields() {
		$m = new Module( 'crm', array(
			'label'        => 'FluentCRM',
			'vendor'       => 'WPManageNinja',
			'ecosystem'    => 'fluent',
			'product_type' => 'plugin',
			'detection'    => 'FLUENTCRM_PLUGIN_VERSION',
			'categories'   => array( 'fluent-crm' ),
			'capability'   => 'manage_options',
			'tier'         => 'pro',
		) );

		$this->assertSame( 'crm', $m->slug() );
		$this->assertSame( 'FluentCRM', $m->label() );
		$this->assertSame( 'WPManageNinja', $m->source()['vendor'] );
		$this->assertSame( 'fluent', $m->source()['ecosystem'] );
		$this->assertSame( 'plugin', $m->product_type() );
		$this->assertSame( array( 'fluent-crm' ), $m->categories() );
		$this->assertSame( 'pro', $m->tier() );
	}

	public function test_manifest_defaults() {
		$m = new Module( 'content' );

		$this->assertSame( 'content', $m->label() );
		$this->assertSame( 'plugin', $m->product_type() );
		$this->assertNull( $m->detection() );
		$this->assertSame( array(), $m->categories() );
		$this->assertSame( 'manage_options', $m->capability() );
		$this->assertSame( 'free', $m->tier() );
	}

	public function test_bare_string_detection_is_normalized_to_constant() {
		$m = new Module( 'crm', array( 'detection' => 'FLUENTCRM_PLUGIN_VERSION' ) );
		$this->assertSame(
			array( 'type' => 'constant', 'name' => 'FLUENTCRM_PLUGIN_VERSION' ),
			$m->detection()
		);
	}

	// ── detection resolution: constant present / absent ─────────────────────────

	public function test_constant_detection_active_when_defined() {
		if ( ! defined( 'MYC_TEST_DETECT_PRESENT' ) ) {
			define( 'MYC_TEST_DETECT_PRESENT', '1.0.0' );
		}
		$m = new Module( 'present', array( 'detection' => 'MYC_TEST_DETECT_PRESENT' ) );
		$this->assertTrue( $m->is_active() );
	}

	public function test_constant_detection_inactive_when_absent() {
		$m = new Module( 'absent', array( 'detection' => 'MYC_TEST_DETECT_NEVER_DEFINED' ) );
		$this->assertFalse( $m->is_active() );
	}

	public function test_null_detection_is_always_active() {
		$m = new Module( 'core', array( 'detection' => null ) );
		$this->assertTrue( $m->is_active() );
	}

	public function test_class_detection_resolves_via_class_exists() {
		$present = new Module( 'p', array( 'detection' => array( 'type' => 'class', 'name' => 'stdClass' ) ) );
		$absent  = new Module( 'a', array( 'detection' => array( 'type' => 'class', 'name' => 'Myc_No_Such_Class_X' ) ) );
		$this->assertTrue( $present->is_active() );
		$this->assertFalse( $absent->is_active() );
	}

	public function test_callable_detection_resolves_via_predicate() {
		// Callable detection (Stage 2.2 — the Fluent cross-module "any product
		// active" rule). The predicate's bool return is the detection result.
		$active   = new Module( 'on', array( 'detection' => array(
			'type'     => 'callable',
			'callback' => static function () {
				return true;
			},
		) ) );
		$inactive = new Module( 'off', array( 'detection' => array(
			'type'     => 'callable',
			'callback' => static function () {
				return false;
			},
		) ) );
		$this->assertTrue( $active->is_active() );
		$this->assertFalse( $inactive->is_active() );
		$this->assertSame( 'callable', $active->detection()['type'] );
	}

	public function test_callable_detection_without_callable_is_inactive() {
		// A malformed callable detection (no usable callback) resolves inactive,
		// never fatal — defensive, like the other detection types.
		$m = new Module( 'bad', array( 'detection' => array(
			'type'     => 'callable',
			'callback' => 'this_is_not_a_callable_function_name',
		) ) );
		$this->assertFalse( $m->is_active() );
	}

	// ── registry state surface ──────────────────────────────────────────────────

	public function test_register_and_get() {
		$reg = new ModuleRegistry();
		$reg->register( new Module( 'content', array( 'detection' => null ) ) );

		$this->assertInstanceOf( Module::class, $reg->get( 'content' ) );
		$this->assertNull( $reg->get( 'nope' ) );
		$this->assertArrayHasKey( 'content', $reg->all() );
	}

	public function test_detected_filters_by_detection() {
		if ( ! defined( 'MYC_TEST_MOD_ON' ) ) {
			define( 'MYC_TEST_MOD_ON', '1' );
		}
		$reg = new ModuleRegistry();
		$reg->register( new Module( 'core',    array( 'detection' => null ) ) );
		$reg->register( new Module( 'on',      array( 'detection' => 'MYC_TEST_MOD_ON' ) ) );
		$reg->register( new Module( 'off',     array( 'detection' => 'MYC_TEST_MOD_OFF_UNDEFINED' ) ) );

		$detected = $reg->detected();
		$this->assertArrayHasKey( 'core', $detected );
		$this->assertArrayHasKey( 'on', $detected );
		$this->assertArrayNotHasKey( 'off', $detected );

		$this->assertTrue( $reg->is_detected( 'core' ) );
		$this->assertFalse( $reg->is_detected( 'off' ) );
		$this->assertFalse( $reg->is_detected( 'unregistered' ) );
	}

	// ── Phase 1: category registration with per-module detection guards ─────────

	public function test_register_categories_registers_detected_module_categories() {
		$reg = new ModuleRegistry();
		$reg->register( new Module( 'content', array(
			'detection'     => null,
			'categories'    => array( 'content', 'media' ),
			'category_args' => array(
				'content' => array( 'label' => 'Content Management' ),
				'media'   => array( 'label' => 'Media Management' ),
			),
		) ) );

		$reg->register_categories();

		$cats = wp_get_ability_categories();
		$this->assertArrayHasKey( 'content', $cats );
		$this->assertArrayHasKey( 'media', $cats );
		$this->assertSame( 'Content Management', $cats['content']['label'] );
	}

	public function test_undetected_module_category_is_skipped_not_registered() {
		// Matches the harness guard_skipped semantics: a guarded category whose
		// guard is absent is skipped, not missing — no registration, no error.
		$reg = new ModuleRegistry();
		$reg->register( new Module( 'astra', array(
			'product_type' => 'theme',
			'detection'    => 'ASTRA_THEME_VERSION_NOT_DEFINED',
			'categories'   => array( 'astra' ),
		) ) );

		$reg->register_categories();

		$this->assertArrayNotHasKey( 'astra', wp_get_ability_categories() );
	}

	public function test_shared_category_slug_registers_once() {
		if ( ! defined( 'MYC_TEST_SHARED_A' ) ) {
			define( 'MYC_TEST_SHARED_A', '1' );
		}
		if ( ! defined( 'MYC_TEST_SHARED_B' ) ) {
			define( 'MYC_TEST_SHARED_B', '1' );
		}
		$reg = new ModuleRegistry();
		$reg->register( new Module( 'a', array( 'detection' => 'MYC_TEST_SHARED_A', 'categories' => array( 'shared' ) ) ) );
		$reg->register( new Module( 'b', array( 'detection' => 'MYC_TEST_SHARED_B', 'categories' => array( 'shared' ) ) ) );

		$reg->register_categories();

		// active_category_slugs collapses duplicates; only one 'shared' emitted.
		$this->assertSame( array( 'shared' ), $reg->active_category_slugs() );
		$this->assertCount( 1, wp_get_ability_categories() );
	}

	public function test_active_category_slugs_reflects_detection() {
		if ( ! defined( 'MYC_TEST_ACT_ON' ) ) {
			define( 'MYC_TEST_ACT_ON', '1' );
		}
		$reg = new ModuleRegistry();
		$reg->register( new Module( 'on',  array( 'detection' => 'MYC_TEST_ACT_ON', 'categories' => array( 'cat-on' ) ) ) );
		$reg->register( new Module( 'off', array( 'detection' => 'MYC_TEST_ACT_OFF_UNDEFINED', 'categories' => array( 'cat-off' ) ) ) );

		$this->assertSame( array( 'cat-on' ), $reg->active_category_slugs() );
	}

	// ── Phase ordering: categories before abilities ─────────────────────────────

	public function test_category_before_ability_timing() {
		// The registry exposes register_categories() for the categories hook.
		// Categories must be registered before any ability that references them —
		// here we assert the category exists in the registry the moment an
		// ability in that category would register (Phase 1 completed first).
		$reg = new ModuleRegistry();
		$reg->register( new Module( 'cron', array(
			'detection'  => null,
			'categories' => array( 'cron' ),
		) ) );

		// Phase 1.
		$reg->register_categories();
		$this->assertArrayHasKey( 'cron', wp_get_ability_categories() );

		// Phase 2 — an ability in the 'cron' category can now register safely,
		// because its category slug is already present (no silent drop).
		$registrar = new \WickedEvolutions\Mycelium\Core\Registrar( 'cron', 'cron' );
		$registrar->read( 'cron/list-events', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
		) );

		$ability  = wp_get_abilities()['cron/list-events'];
		$category = $ability['category'];
		$this->assertArrayHasKey( $category, wp_get_ability_categories() );
	}
}
