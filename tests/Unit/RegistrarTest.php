<?php
/**
 * Unit Tests — Core\Registrar (the one registration engine).
 *
 * Merges and adapts the Registrar unit suites of Abilities for AI and Abilities
 * for Fluent Plugins to the single merged engine. Covers the compact DSL,
 * annotation auto-derivation, tier defaults + override, the injected
 * permission + pro/tier gates (behavior matrix), accept-and-cast input
 * handling, the Class A no-arg schema shape, ability_class passthrough,
 * category-as-data, and the namespaced meta block.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Core\Registrar;

class RegistrarTest extends TestCase {

	protected function setUp(): void {
		global $_wp_registered_abilities, $_wp_options_store;
		$_wp_registered_abilities = array();
		$_wp_options_store        = array();
		unset( $GLOBALS['_test_user_caps'] );
	}

	/** Convenience: a Registrar whose module slug == category slug. */
	private function reg( $module, $args = null ): Registrar {
		return new Registrar( $module, $module, $args );
	}

	// ── read() ────────────────────────────────────────────────────────────────

	public function test_read_registers_ability() {
		$reg = $this->reg( 'cron' );
		$reg->read( 'cron/list-events', array(
			'label'       => 'List Cron Events',
			'description' => 'Returns all scheduled cron events.',
			'callback'    => function () {
				return array();
			},
		) );

		$this->assertArrayHasKey( 'cron/list-events', wp_get_abilities() );
	}

	public function test_read_sets_readonly_annotation() {
		$reg = $this->reg( 'cron' );
		$reg->read( 'cron/list-events', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
		) );

		$annotations = wp_get_abilities()['cron/list-events']['meta']['annotations'];
		$this->assertTrue( $annotations['readonly'] );
		$this->assertFalse( $annotations['destructive'] );
		$this->assertSame( 'read', $annotations['permission'] );
		$this->assertTrue( $annotations['idempotent'] );
	}

	public function test_read_sets_free_tier() {
		$reg = $this->reg( 'cron' );
		$reg->read( 'cron/list-events', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
		) );

		$this->assertSame( 'free', wp_get_abilities()['cron/list-events']['meta']['tier'] );
	}

	public function test_read_sets_show_in_rest() {
		$reg = $this->reg( 'cron' );
		$reg->read( 'cron/list-events', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
		) );

		$this->assertTrue( wp_get_abilities()['cron/list-events']['meta']['show_in_rest'] );
	}

	public function test_read_sets_mcp_tool_projection() {
		$reg = $this->reg( 'cron' );
		$reg->read( 'cron/list-events', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
		) );

		$mcp = wp_get_abilities()['cron/list-events']['meta']['mcp'];
		$this->assertTrue( $mcp['public'] );
		$this->assertSame( 'tool', $mcp['type'] );
	}

	// ── category as manifest DATA ───────────────────────────────────────────────

	public function test_category_comes_from_constructor_data() {
		// The `cart` -> `fluent-cart` silent-drop class dies here: the category
		// is the declared slug, not a string-derived guess.
		$reg = new Registrar( 'cart', 'fluent-cart' );
		$reg->read( 'fluent-cart/list-orders', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
		) );

		$this->assertSame( 'fluent-cart', wp_get_abilities()['fluent-cart/list-orders']['category'] );
	}

	public function test_per_ability_category_override_wins() {
		$reg = $this->reg( 'content' );
		$reg->read( 'content/list-posts', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
			'category' => 'posts',
		) );

		$this->assertSame( 'posts', wp_get_abilities()['content/list-posts']['category'] );
	}

	// ── write() ─────────────────────────────────────────────────────────────────

	public function test_write_sets_pro_tier_by_default() {
		$reg = $this->reg( 'content' );
		$reg->write( 'content/create-post', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
		) );

		$this->assertSame( 'pro', wp_get_abilities()['content/create-post']['meta']['tier'] );
	}

	public function test_write_sets_write_annotation() {
		$reg = $this->reg( 'content' );
		$reg->write( 'content/create-post', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
		) );

		$annotations = wp_get_abilities()['content/create-post']['meta']['annotations'];
		$this->assertFalse( $annotations['readonly'] );
		$this->assertFalse( $annotations['destructive'] );
		$this->assertSame( 'write', $annotations['permission'] );
	}

	public function test_explicit_tier_override_honored_on_read() {
		// A read ability can be promoted to pro via explicit 'tier'.
		$reg = $this->reg( 'content' );
		$reg->read( 'content/premium-report', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
			'tier'  => 'pro',
		) );

		$this->assertSame( 'pro', wp_get_abilities()['content/premium-report']['meta']['tier'] );
	}

	public function test_explicit_tier_override_honored_on_write() {
		// A write ability can be forced to free via explicit 'tier'.
		$reg = $this->reg( 'content' );
		$reg->write( 'content/free-write', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
			'tier'  => 'free',
		) );

		$this->assertSame( 'free', wp_get_abilities()['content/free-write']['meta']['tier'] );
	}

	// ── delete() ────────────────────────────────────────────────────────────────

	public function test_delete_sets_destructive_annotation() {
		$reg = $this->reg( 'media' );
		$reg->delete( 'media/delete-file', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
		) );

		$annotations = wp_get_abilities()['media/delete-file']['meta']['annotations'];
		$this->assertTrue( $annotations['destructive'] );
		$this->assertSame( 'delete', $annotations['permission'] );
	}

	// ── annotation overrides ────────────────────────────────────────────────────

	public function test_annotation_override_idempotent_false() {
		$reg = $this->reg( 'content' );
		$reg->write( 'content/create-post', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
			'annotations' => array( 'idempotent' => false ),
		) );

		$this->assertFalse( wp_get_abilities()['content/create-post']['meta']['annotations']['idempotent'] );
	}

	// ── output_schema gating ─────────────────────────────────────────────────────

	public function test_output_schema_included_when_provided() {
		$reg = $this->reg( 'cron' );
		$reg->read( 'cron/list-events', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
			'output_schema' => array( 'type' => 'object' ),
		) );

		$this->assertArrayHasKey( 'output_schema', wp_get_abilities()['cron/list-events'] );
	}

	public function test_output_schema_omitted_when_not_provided() {
		$reg = $this->reg( 'cron' );
		$reg->read( 'cron/list-events', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
		) );

		$this->assertArrayNotHasKey( 'output_schema', wp_get_abilities()['cron/list-events'] );
	}

	// ── Class A retired: no-arg schema omits properties ──────────────────────────

	public function test_no_arg_ability_default_schema_omits_properties() {
		$reg = $this->reg( 'cron' );
		$reg->read( 'cron/list-events', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
		) );

		$input_schema = wp_get_abilities()['cron/list-events']['input_schema'];
		$this->assertSame( 'object', $input_schema['type'] );
		$this->assertArrayNotHasKey( 'properties', $input_schema );
	}

	public function test_no_arg_default_schema_serializes_as_bare_object() {
		// The default no-arg schema must serialize to exactly {"type":"object"}.
		$reg = $this->reg( 'crm' );
		$reg->read( 'crm/list-contacts', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
		) );

		$this->assertSame(
			'{"type":"object"}',
			json_encode( wp_get_abilities()['crm/list-contacts']['input_schema'] )
		);
	}

	// ── namespaced meta extension (Principle 7) ──────────────────────────────────

	public function test_compiled_and_replaces_namespaced_under_wicked_evolutions() {
		$reg = $this->reg( 'diagnostic' );
		$reg->read( 'diagnostic/site-overview', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
			'compiled' => true,
			'replaces' => 'users.php',
		) );

		$meta = wp_get_abilities()['diagnostic/site-overview']['meta'];
		// Never redefined as top-level official-ish meta keys; namespaced bucket.
		$this->assertArrayHasKey( 'wicked_evolutions', $meta );
		$this->assertArrayNotHasKey( 'compiled', $meta );
		$this->assertArrayNotHasKey( 'replaces', $meta );
		$this->assertTrue( $meta['wicked_evolutions']['compiled'] );
		$this->assertIsBool( $meta['wicked_evolutions']['compiled'] );
		$this->assertSame( 'users.php', $meta['wicked_evolutions']['replaces'] );
	}

	public function test_compiled_false_is_persisted() {
		$reg = $this->reg( 'users', array( 'capability' => 'list_users' ) );
		$reg->read( 'users/list', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
			'compiled' => false,
		) );

		$meta = wp_get_abilities()['users/list']['meta'];
		$this->assertFalse( $meta['wicked_evolutions']['compiled'] );
	}

	public function test_replaces_null_is_persisted() {
		$reg = $this->reg( 'editorial' );
		$reg->read( 'editorial/site-voice', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
			'replaces' => null,
		) );

		$meta = wp_get_abilities()['editorial/site-voice']['meta'];
		$this->assertArrayHasKey( 'wicked_evolutions', $meta );
		$this->assertArrayHasKey( 'replaces', $meta['wicked_evolutions'] );
		$this->assertNull( $meta['wicked_evolutions']['replaces'] );
	}

	public function test_namespaced_bucket_absent_when_no_extension_keys() {
		$reg = $this->reg( 'cron' );
		$reg->read( 'cron/list-events', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
		) );

		$this->assertArrayNotHasKey( 'wicked_evolutions', wp_get_abilities()['cron/list-events']['meta'] );
	}

	// ── ability_class passthrough ────────────────────────────────────────────────

	public function test_ability_class_passthrough() {
		$reg = $this->reg( 'multisite' );
		$reg->read( 'multisite/list-sites', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
			'ability_class' => 'WE_Multisite_Ability',
		) );

		$this->assertSame(
			'WE_Multisite_Ability',
			wp_get_abilities()['multisite/list-sites']['ability_class']
		);
	}

	public function test_ability_class_absent_when_not_provided() {
		$reg = $this->reg( 'cron' );
		$reg->read( 'cron/list-events', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
		) );

		$this->assertArrayNotHasKey( 'ability_class', wp_get_abilities()['cron/list-events'] );
	}

	// ── accept-and-cast input handling ───────────────────────────────────────────

	public function test_stdclass_input_is_cast_to_array() {
		$received = null;
		$reg      = $this->reg( 'content' );
		$reg->read( 'content/echo', array(
			'label' => 'T', 'description' => 'T',
			'input_schema' => array( 'type' => 'object' ),
			'callback'     => function ( $input ) use ( &$received ) {
				$received = $input;
				return $input;
			},
		) );

		$obj      = new stdClass();
		$obj->foo = 'bar';
		$cb       = wp_get_abilities()['content/echo']['execute_callback'];
		$cb( $obj );

		$this->assertIsArray( $received );
		$this->assertSame( array( 'foo' => 'bar' ), $received );
	}

	public function test_no_arg_callback_invoked_without_input() {
		// A callback declared as function() (zero args) must not fatal when core
		// invokes it with no input for a no-input_schema ability.
		$called = false;
		$reg    = $this->reg( 'cron' );
		$reg->read( 'cron/run', array(
			'label' => 'T', 'description' => 'T',
			'callback' => function () use ( &$called ) {
				$called = true;
				return 'ok';
			},
		) );

		$cb     = wp_get_abilities()['cron/run']['execute_callback'];
		$result = $cb();
		$this->assertTrue( $called );
		$this->assertSame( 'ok', $result );
	}

	// ── permission gate behavior matrix (injected) ───────────────────────────────

	public function test_permission_gate_allows_when_gate_returns_true() {
		$ran = false;
		$reg = new Registrar( 'cron', 'cron', array(
			'permission_gate' => function ( $name, $module, $op ) {
				return true;
			},
		) );
		$reg->read( 'cron/list-events', array(
			'label' => 'T', 'description' => 'T',
			'callback' => function () use ( &$ran ) {
				$ran = true;
				return 'data';
			},
		) );

		$result = ( wp_get_abilities()['cron/list-events']['execute_callback'] )();
		$this->assertTrue( $ran );
		$this->assertSame( 'data', $result );
	}

	public function test_permission_gate_denies_with_typed_error_when_gate_returns_false() {
		$ran = false;
		$reg = new Registrar( 'cron', 'cron', array(
			'permission_gate' => function ( $name, $module, $op ) {
				return false;
			},
		) );
		$reg->read( 'cron/list-events', array(
			'label' => 'T', 'description' => 'T',
			'callback' => function () use ( &$ran ) {
				$ran = true;
			},
		) );

		$result = ( wp_get_abilities()['cron/list-events']['execute_callback'] )();
		$this->assertFalse( $ran, 'Denied gate must short-circuit the original callback.' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'mycelium_ability_disabled', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( 'read', $result->get_error_data()['operation'] );
	}

	public function test_permission_gate_passes_through_its_own_wp_error() {
		$reg = new Registrar( 'cron', 'cron', array(
			'permission_gate' => function ( $name, $module, $op ) {
				return new WP_Error( 'custom_denied', 'Custom denial', array( 'status' => 401 ) );
			},
		) );
		$reg->read( 'cron/list-events', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
		) );

		$result = ( wp_get_abilities()['cron/list-events']['execute_callback'] )();
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'custom_denied', $result->get_error_code() );
		$this->assertSame( 401, $result->get_error_data()['status'] );
	}

	// ── tier (pro) gate behavior matrix (injected) ───────────────────────────────

	public function test_pro_unlicensed_returns_typed_error() {
		// pro + unlicensed -> typed error (the injected license gate denies).
		$reg = new Registrar( 'content', 'content', array(
			'pro_gate' => function ( $name, $callback ) {
				// Unlicensed: replace the callback with a typed pro-required error.
				return function ( $input = null ) use ( $name ) {
					return new WP_Error(
						'mycelium_pro_required',
						'Pro license required.',
						array( 'status' => 402, 'ability' => $name )
					);
				};
			},
		) );
		$reg->write( 'content/create-post', array(
			'label' => 'T', 'description' => 'T',
			'callback' => function () {
				return 'should-not-run';
			},
		) );

		$result = ( wp_get_abilities()['content/create-post']['execute_callback'] )( array() );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'mycelium_pro_required', $result->get_error_code() );
		$this->assertSame( 402, $result->get_error_data()['status'] );
	}

	public function test_pro_licensed_runs_callback() {
		// pro + licensed -> the injected gate is a passthrough; callback runs.
		$ran = false;
		$reg = new Registrar( 'content', 'content', array(
			'pro_gate' => function ( $name, $callback ) {
				return $callback; // licensed: passthrough
			},
		) );
		$reg->write( 'content/create-post', array(
			'label' => 'T', 'description' => 'T',
			'callback' => function () use ( &$ran ) {
				$ran = true;
				return array( 'id' => 1 );
			},
		) );

		$result = ( wp_get_abilities()['content/create-post']['execute_callback'] )( array() );
		$this->assertTrue( $ran );
		$this->assertSame( array( 'id' => 1 ), $result );
	}

	public function test_free_ability_skips_pro_gate() {
		// free tier -> the pro gate is never consulted (would throw if it were).
		$reg = new Registrar( 'cron', 'cron', array(
			'pro_gate' => function ( $name, $callback ) {
				throw new \RuntimeException( 'pro gate must not run for free abilities' );
			},
		) );
		$reg->read( 'cron/list-events', array(
			'label' => 'T', 'description' => 'T',
			'callback' => function () {
				return 'ok';
			},
		) );

		$this->assertSame( 'ok', ( wp_get_abilities()['cron/list-events']['execute_callback'] )() );
	}

	// ── permission_callback (WP capability layer) ────────────────────────────────

	public function test_permission_callback_uses_module_capability() {
		$GLOBALS['_test_user_caps'] = array( 'manage_options' );
		$reg = $this->reg( 'cron', array( 'capability' => 'manage_options' ) );
		$reg->read( 'cron/list-events', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
		) );

		$pc = wp_get_abilities()['cron/list-events']['permission_callback'];
		$this->assertTrue( $pc() );
	}

	public function test_permission_callback_denies_without_capability() {
		$GLOBALS['_test_user_caps'] = array( 'read' ); // not manage_options
		$reg = $this->reg( 'cron', array( 'capability' => 'manage_options' ) );
		$reg->read( 'cron/list-events', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
		) );

		$pc = wp_get_abilities()['cron/list-events']['permission_callback'];
		$this->assertFalse( $pc() );
	}

	public function test_per_ability_capability_override() {
		$GLOBALS['_test_user_caps'] = array( 'edit_posts' );
		$reg = $this->reg( 'content', array( 'capability' => 'manage_options' ) );
		$reg->read( 'content/list-posts', array(
			'label' => 'T', 'description' => 'T', 'callback' => function () {},
			'capability' => 'edit_posts',
		) );

		$pc = wp_get_abilities()['content/list-posts']['permission_callback'];
		$this->assertTrue( $pc() );
	}

	// ── callback guard (issue #9 F2) ─────────────────────────────────────────────

	public function test_missing_callback_returns_typed_error_and_registers_nothing() {
		// A registration omitting 'callback' must not silently register a null
		// callable (a runtime fatal waiting to happen). The guard returns a typed
		// WP_Error at registration time and registers nothing.
		$reg    = $this->reg( 'cron' );
		$result = $reg->read( 'cron/no-callback', array(
			'label'       => 'T',
			'description' => 'T',
			// no 'callback' key.
		) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'mycelium_missing_callback', $result->get_error_code() );
		$this->assertSame( 500, $result->get_error_data()['status'] );
		$this->assertSame( 'cron/no-callback', $result->get_error_data()['ability'] );
		$this->assertArrayNotHasKey( 'cron/no-callback', wp_get_abilities() );
	}

	public function test_non_callable_callback_returns_typed_error() {
		// A non-callable 'callback' (e.g. a string that is not a function name)
		// is rejected the same way — never passed through to wp_register_ability.
		$reg    = $this->reg( 'cron' );
		$result = $reg->write( 'cron/bad-callback', array(
			'label'       => 'T',
			'description' => 'T',
			'callback'    => 'this_is_not_a_callable_function_name',
		) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'mycelium_missing_callback', $result->get_error_code() );
		$this->assertArrayNotHasKey( 'cron/bad-callback', wp_get_abilities() );
	}

	public function test_present_callback_registers_normally() {
		// Green path: a callable callback registers as before (guard is invisible
		// to every current ability — none omit the callback).
		$reg    = $this->reg( 'cron' );
		$result = $reg->read( 'cron/list-events', array(
			'label'       => 'T',
			'description' => 'T',
			'callback'    => function () {
				return array();
			},
		) );

		$this->assertNull( $result, 'A successful registration returns no error.' );
		$this->assertArrayHasKey( 'cron/list-events', wp_get_abilities() );
	}
}
