<?php
/**
 * Unit Tests — Abilities for Fluent Plugins suite move (Stage 2.2).
 *
 * Boots the moved Fluent suite through the kernel — the Fluent_Abilities_Registrar
 * compat adapter, the Fluent module manifests (includes/modules-fluent.php), and
 * the verbatim routing loader — and asserts the move invariants in PHP:
 *
 *   - the compat adapter maps the alpha 1-arg ctor ( $module ) -> kernel
 *     Registrar with category = fluent-{module} (or {module} when already
 *     fluent-prefixed), and forces tier 'pro' (the alpha all-pro policy);
 *   - per-ability `category` overrides still flow through;
 *   - detection-guard semantics: a module whose Fluent constant is ABSENT has
 *     its category guard_skipped in Phase 1 (not registered), and is detected
 *     when the constant is present;
 *   - the cross-module `fluent` category detects on the "any Fluent product
 *     active" rule (callable detection), not a single constant;
 *   - the two-phase discipline holds for the manifests (every registered Fluent
 *     category is the real declared slug, never a string-concatenation guess).
 *
 * This mirrors the Stage 2.1 CoreLibraryMoveTest discipline: a focused move-
 * verification suite over the kernel-emitted registry, not a verbatim port of
 * the alpha's 50+ vendor-coupled unit tests (those depend on the alpha bootstrap
 * and live Fluent vendor classes). The full 1,097-slug contract is verified by
 * the scoped fixture diff (extract-registry.py vs afp-abilities.json), and the
 * full emitted-schema shapes by the blocking allowlisted schema gate.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Core\ModuleRegistry;

require_once dirname( __DIR__, 2 ) . '/includes/compat.php';

final class FluentSuiteMoveTest extends TestCase {

	/** The 13 Fluent product detection constants, slug => constant. */
	private const FLUENT_CONSTANTS = array(
		'crm'       => 'FLUENTCRM_PLUGIN_VERSION',
		'community' => 'FLUENT_COMMUNITY_PLUGIN_VERSION',
		'forms'     => 'FLUENTFORM_VERSION',
		'support'   => 'FLUENT_SUPPORT_VERSION',
		'boards'    => 'FLUENT_BOARDS_PLUGIN_VERSION',
		'booking'   => 'FLUENT_BOOKING_VERSION',
		'smtp'      => 'FLUENTMAIL_PLUGIN_VERSION',
		'auth'      => 'FLUENT_AUTH_VERSION',
		'snippets'  => 'FLUENT_SNIPPETS_PLUGIN_VERSION',
		'messaging' => 'FLUENT_MESSAGING_CHAT_VERSION',
		'cart'      => 'FLUENTCART_VERSION',
		'affiliate' => 'FLUENT_AFFILIATE_VERSION',
		'player'    => 'FLUENT_PLAYER_VERSION',
	);

	/** slug => expected category slug (the byte-faithful registered slugs). */
	private const EXPECTED_CATEGORIES = array(
		'crm'       => 'fluent-crm',
		'community' => 'fluent-community',
		'forms'     => 'fluent-forms',
		'support'   => 'fluent-support',
		'boards'    => 'fluent-boards',
		'booking'   => 'fluent-booking',
		'smtp'      => 'fluent-smtp',
		'auth'      => 'fluent-auth',
		'snippets'  => 'fluent-snippets',
		'messaging' => 'fluent-messaging',
		'cart'      => 'fluent-cart',
		'affiliate' => 'fluent-affiliate',
		'player'    => 'fluent-player',
	);

	private static $captured_module_actions = array();

	public static function setUpBeforeClass(): void {
		global $_wp_test_action_callbacks;

		if ( ! defined( 'MYCELIUM_PATH' ) ) {
			define( 'MYCELIUM_PATH', dirname( __DIR__, 2 ) . '/' );
		}

		// Capture the Fluent manifest registration handler on a clean queue. Bare
		// `require` (re-includable) so the capture is independent of whether an
		// earlier-alphabetical test class loaded modules-fluent.php first (a
		// require_once would then no-op and leave this empty). Matches the
		// KnowledgeLayerMoveTest bare-require form.
		$_wp_test_action_callbacks = array();
		require MYCELIUM_PATH . 'includes/modules-fluent.php';
		self::$captured_module_actions = $_wp_test_action_callbacks['mycelium_register_modules'] ?? array();
	}

	/** Build a fresh registry with the Fluent manifests registered. */
	private function fresh_registry(): ModuleRegistry {
		global $_wp_test_action_callbacks;
		$_wp_test_action_callbacks = array(
			'mycelium_register_modules' => self::$captured_module_actions,
		);
		$registry = new ModuleRegistry();
		do_action( 'mycelium_register_modules', $registry );
		return $registry;
	}

	/** Undefine all Fluent constants is impossible in PHP; tests that need an
	 * "absent" constant rely on the constant NOT being defined in the unit
	 * environment (the stubs + bootstrap never define them). Assert that. */
	protected function setUp(): void {
		foreach ( self::FLUENT_CONSTANTS as $const ) {
			$this->assertFalse(
				defined( $const ),
				"Test precondition: {$const} must be undefined in the unit environment "
				. '(detection-guard tests depend on it being absent).'
			);
		}
	}

	// ── compat adapter: category defaulting + tier ───────────────────────────

	public function test_adapter_defaults_category_to_fluent_dash_module(): void {
		global $_wp_registered_abilities;
		$_wp_registered_abilities = array();

		$reg = new Fluent_Abilities_Registrar( 'crm' );
		$reg->read( 'fluent-crm/list-contacts', array(
			'label'       => 'List Contacts',
			'description' => 'T',
			'callback'    => static function () {
				return array();
			},
		) );

		$this->assertSame( 'fluent-crm', $_wp_registered_abilities['fluent-crm/list-contacts']['category'] );
	}

	public function test_adapter_cross_module_category_is_fluent(): void {
		// Module 'fluent' already starts with 'fluent' -> category stays 'fluent'.
		global $_wp_registered_abilities;
		$_wp_registered_abilities = array();

		$reg = new Fluent_Abilities_Registrar( 'fluent' );
		$reg->read( 'fluent/get-user-overview', array(
			'label'       => 'User Overview',
			'description' => 'T',
			'callback'    => static function () {
				return array();
			},
		) );

		$this->assertSame( 'fluent', $_wp_registered_abilities['fluent/get-user-overview']['category'] );
	}

	public function test_adapter_per_ability_category_override_flows_through(): void {
		global $_wp_registered_abilities;
		$_wp_registered_abilities = array();

		// boards files set explicit category on most abilities; the override wins.
		$reg = new Fluent_Abilities_Registrar( 'boards' );
		$reg->read( 'fluent-boards/list-labels', array(
			'label'       => 'List Labels',
			'description' => 'T',
			'category'    => 'fluent-boards',
			'callback'    => static function () {
				return array();
			},
		) );

		$this->assertSame( 'fluent-boards', $_wp_registered_abilities['fluent-boards/list-labels']['category'] );
	}

	public function test_adapter_forces_pro_tier_on_read(): void {
		// The alpha hardcoded meta tier 'pro' for every ability incl. reads. The
		// byte-faithful files carry no tier key; the adapter forces pro.
		global $_wp_registered_abilities;
		$_wp_registered_abilities = array();

		$reg = new Fluent_Abilities_Registrar( 'support' );
		$reg->read( 'fluent-support/list-tickets', array(
			'label'       => 'List Tickets',
			'description' => 'T',
			'callback'    => static function () {
				return array();
			},
		) );

		$this->assertSame( 'pro', $_wp_registered_abilities['fluent-support/list-tickets']['meta']['tier'] );
	}

	public function test_adapter_forces_pro_tier_on_write_and_delete(): void {
		global $_wp_registered_abilities;
		$_wp_registered_abilities = array();

		$reg = new Fluent_Abilities_Registrar( 'cart' );
		$reg->write( 'fluent-cart/update-order', array(
			'label'       => 'Update Order',
			'description' => 'T',
			'callback'    => static function () {},
		) );
		$reg->delete( 'fluent-cart/delete-coupon', array(
			'label'       => 'Delete Coupon',
			'description' => 'T',
			'callback'    => static function () {},
		) );

		$this->assertSame( 'pro', $_wp_registered_abilities['fluent-cart/update-order']['meta']['tier'] );
		$this->assertSame( 'pro', $_wp_registered_abilities['fluent-cart/delete-coupon']['meta']['tier'] );
	}

	// ── detection-guard semantics (the binding acceptance) ───────────────────

	public function test_all_fluent_modules_registered_in_manifest(): void {
		$registry = $this->fresh_registry();
		foreach ( array_keys( self::EXPECTED_CATEGORIES ) as $slug ) {
			$this->assertNotNull( $registry->get( $slug ), "Module '{$slug}' must be registered." );
		}
		// + the cross-module manifest.
		$this->assertNotNull( $registry->get( 'fluent-cross' ), 'Cross-module manifest must be registered.' );
	}

	public function test_modules_carry_correct_detection_constant(): void {
		$registry = $this->fresh_registry();
		foreach ( self::FLUENT_CONSTANTS as $slug => $const ) {
			$detection = $registry->get( $slug )->detection();
			$this->assertSame( 'constant', $detection['type'], "Module '{$slug}' must detect by constant." );
			$this->assertSame( $const, $detection['name'], "Module '{$slug}' must detect by {$const}." );
		}
	}

	public function test_module_category_slug_is_declared_data_not_concatenation(): void {
		$registry = $this->fresh_registry();
		foreach ( self::EXPECTED_CATEGORIES as $slug => $expected_category ) {
			$cats = $registry->get( $slug )->categories();
			$this->assertSame( array( $expected_category ), $cats,
				"Module '{$slug}' must own exactly the declared category '{$expected_category}'." );
		}
	}

	public function test_absent_constant_means_module_not_detected(): void {
		// Every Fluent constant is undefined in the unit environment, so every
		// Fluent module must resolve as NOT detected — the guard_skipped path.
		$registry = $this->fresh_registry();
		foreach ( array_keys( self::EXPECTED_CATEGORIES ) as $slug ) {
			$this->assertFalse( $registry->is_detected( $slug ),
				"Module '{$slug}' must be undetected when its Fluent constant is absent." );
		}
	}

	public function test_undetected_modules_register_no_categories(): void {
		// Phase 1: with all Fluent constants absent, NO Fluent category registers
		// (guard_skipped) — abilities referencing them are never silently dropped
		// because they never load either.
		global $_wp_registered_ability_categories;
		$_wp_registered_ability_categories = array();

		$registry = $this->fresh_registry();
		$registry->register_categories();

		foreach ( self::EXPECTED_CATEGORIES as $expected_category ) {
			$this->assertArrayNotHasKey( $expected_category, $_wp_registered_ability_categories,
				"Category '{$expected_category}' must NOT register when its module is undetected." );
		}
		$this->assertArrayNotHasKey( 'fluent', $_wp_registered_ability_categories,
			'Cross-module category must NOT register when no Fluent product is active.' );
	}

	/**
	 * Defines a Fluent constant to prove the detected path; runs in a SEPARATE
	 * PROCESS so the define() does not leak into the other tests' "all constants
	 * absent" precondition (PHP constants cannot be undefined).
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_present_constant_means_module_detected_and_category_registers(): void {
		if ( ! defined( 'MYCELIUM_PATH' ) ) {
			define( 'MYCELIUM_PATH', dirname( __DIR__, 2 ) . '/' );
		}
		// Define ONE Fluent constant to prove the detected path: the module
		// resolves detected and its category registers in Phase 1, while the
		// others stay guard_skipped.
		if ( ! defined( 'FLUENTCRM_PLUGIN_VERSION' ) ) {
			define( 'FLUENTCRM_PLUGIN_VERSION', '2.9.0' );
		}
		require_once MYCELIUM_PATH . 'includes/modules-fluent.php';
		global $_wp_test_action_callbacks, $_wp_registered_ability_categories;
		$_wp_registered_ability_categories = array();

		// Self-contained registry build (separate process: no captured state).
		$registry = new ModuleRegistry();
		do_action( 'mycelium_register_modules', $registry );

		$this->assertTrue( $registry->is_detected( 'crm' ), 'crm must be detected when FLUENTCRM_PLUGIN_VERSION is defined.' );

		$registry->register_categories();
		$this->assertArrayHasKey( 'fluent-crm', $_wp_registered_ability_categories,
			'fluent-crm category must register when crm is detected.' );
		// The cross-module category also activates (the "any product active" rule).
		$this->assertArrayHasKey( 'fluent', $_wp_registered_ability_categories,
			'Cross-module fluent category must register once any Fluent product is active.' );
		// A still-absent module stays guard_skipped.
		$this->assertArrayNotHasKey( 'fluent-boards', $_wp_registered_ability_categories,
			'fluent-boards must stay guard_skipped while its constant is absent.' );
	}

	public function test_cross_module_uses_callable_any_active_detection(): void {
		$registry  = $this->fresh_registry();
		$detection = $registry->get( 'fluent-cross' )->detection();
		$this->assertSame( 'callable', $detection['type'],
			'Cross-module detection must be the callable "any product active" rule, not a single constant.' );
		$this->assertTrue( is_callable( $detection['callback'] ) );
	}

	public function test_category_label_is_byte_faithful_to_alpha(): void {
		$registry = $this->fresh_registry();
		$args     = $registry->get( 'crm' )->category_args();
		$this->assertSame( 'FluentCRM', $args['fluent-crm']['label'] );
		$this->assertSame(
			'Contact management, email campaigns, automations, sequences, tags, lists, companies, smart links, and CRM analytics.',
			$args['fluent-crm']['description']
		);
	}
}
