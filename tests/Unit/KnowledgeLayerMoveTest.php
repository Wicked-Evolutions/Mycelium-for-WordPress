<?php
/**
 * Unit Tests — Knowledge Layer subsystem move (Stage 5 — Arc 2).
 *
 * Boots the moved Knowledge Layer through the kernel — the namespaced
 * WickedEvolutions\AbilitiesForAI\Core\Registrar compat shim
 * (includes/compat-knowledge.php), the knowledge module manifest
 * (includes/modules-knowledge.php), and the moved knowledge ability files
 * (includes/abilities/knowledge-*-abilities.php via knowledge-loader.php) — and
 * asserts the move invariants in PHP:
 *
 *   - the knowledge manifest is an always-active core surface (detection null),
 *     owning exactly the declared `knowledge` category (DATA, not a guess), with
 *     the byte-faithful alpha label/description;
 *   - the permission posture preserves the alpha: knowledge is NOT a read-only
 *     module (it has create/update/delete abilities), so PermissionStore defaults
 *     it to { read, write, delete:false } — byte-identical to the alpha
 *     permission_defaults knowledge entry;
 *   - the namespaced Registrar compat shim registers under the `knowledge`
 *     category through the one kernel Registrar, namespaces compiled/replaces;
	 *   - the moved ability files register the 27 alpha knowledge slugs plus C7's
	 *     read-only memory-discovery addition under the `knowledge` category in
	 *     Phase 2 (gated on Schema::tables_exist());
 *   - the kl_activity/kl_boundary TableSink implements the Stage 1 Sink interface
 *     (the issue #6 seam closing — a sink, not a second listener).
 *
 * Mirrors the Stage 2.x move-test discipline: a focused move-verification suite
 * over the kernel-emitted registry, not a port of the alpha's KL unit tests. The
 * full 27-slug contract is verified by the scoped fixture diff
 * (dump-knowledge.php vs the knowledge-scoped subset of afa-abilities.json), the
 * emitted-schema shapes by the blocking schema gate, and the table/REST surface
 * by check_kl_tables.py.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Core\ModuleRegistry;
use WickedEvolutions\Mycelium\Core\PermissionStore;
use WickedEvolutions\Mycelium\Core\SiblingGuard;
use WickedEvolutions\Mycelium\Observability\Sink;
use WickedEvolutions\Mycelium\Observability\TableSink;

require_once dirname( __DIR__, 2 ) . '/includes/compat.php';

final class KnowledgeLayerMoveTest extends TestCase {

	/** The 27 byte-faithful knowledge slugs (the afa-abilities.json knowledge category). */
	private const KNOWLEDGE_SLUGS = array(
		'knowledge/add-observation', 'knowledge/assign-tags', 'knowledge/boot',
		'knowledge/create', 'knowledge/create-tag', 'knowledge/delete',
		'knowledge/delete-session', 'knowledge/delete-tag', 'knowledge/fork',
		'knowledge/get', 'knowledge/get-revisions', 'knowledge/get-session',
		'knowledge/get-tag', 'knowledge/list', 'knowledge/list-observations',
		'knowledge/list-sessions', 'knowledge/list-tags', 'knowledge/log-session',
		'knowledge/resolve-observation', 'knowledge/resource-site-identity',
		'knowledge/resource-site-state', 'knowledge/restore-revision',
		'knowledge/search', 'knowledge/unassign-tags', 'knowledge/update',
		'knowledge/update-session', 'knowledge/update-tag',
	);

	/** Post-move Mycelium additions to the knowledge category. */
	private const MYCELIUM_KNOWLEDGE_ADDITIONS = array(
		'knowledge/discover-memory',
	);

	private static $captured_module_actions = array();

	public static function setUpBeforeClass(): void {
		global $_wp_test_action_callbacks;
		if ( ! defined( 'MYCELIUM_PATH' ) ) {
			define( 'MYCELIUM_PATH', dirname( __DIR__, 2 ) . '/' );
		}
		$_wp_test_action_callbacks = array();
		require MYCELIUM_PATH . 'includes/modules-knowledge.php';
		self::$captured_module_actions = $_wp_test_action_callbacks['mycelium_register_modules'] ?? array();
	}

	protected function setUp(): void {
		global $_wp_options_store;
		$_wp_options_store = array();
		$GLOBALS['_wp_test_is_multisite'] = false;
		unset(
			$GLOBALS['_wp_test_fail_add_option'],
			$GLOBALS['_wp_test_fail_update_option'],
			$GLOBALS['_wp_test_fail_add_site_option'],
			$GLOBALS['_wp_test_throw_get_option']
		);
	}

	private function fresh_registry(): ModuleRegistry {
		global $_wp_test_action_callbacks;
		$_wp_test_action_callbacks = array(
			'mycelium_register_modules' => self::$captured_module_actions,
		);
		$registry = new ModuleRegistry();
		do_action( 'mycelium_register_modules', $registry );
		return $registry;
	}

	// ── manifest shape ────────────────────────────────────────────────────────

	public function test_knowledge_module_registered(): void {
		$registry = $this->fresh_registry();
		$this->assertNotNull( $registry->get( 'knowledge' ), 'The knowledge module must be registered.' );
	}

	public function test_knowledge_is_always_active_core_surface(): void {
		$registry = $this->fresh_registry();
		$module   = $registry->get( 'knowledge' );
		$this->assertNull( $module->detection(), 'Knowledge is an always-active core surface (detection null).' );
		$this->assertTrue( $module->is_active(), 'A null-detection module is always active.' );
		$this->assertSame( 'core', $module->product_type() );
		$this->assertSame( 'manage_options', $module->capability() );
	}

	public function test_knowledge_owns_declared_category_data(): void {
		$registry = $this->fresh_registry();
		$this->assertSame( array( 'knowledge' ), $registry->get( 'knowledge' )->categories(),
			'Knowledge must own exactly the declared `knowledge` category (DATA, not a guess).' );
	}

	public function test_knowledge_category_label_byte_faithful(): void {
		$registry = $this->fresh_registry();
		$args     = $registry->get( 'knowledge' )->category_args();
		$this->assertSame( 'Knowledge', $args['knowledge']['label'] );
		$this->assertSame(
			'Domain knowledge docs that help AI understand WordPress concepts, modules, and best practices. Read-only, free tier.',
			$args['knowledge']['description']
		);
	}

	public function test_knowledge_category_registers_in_phase_one(): void {
		global $_wp_registered_ability_categories;
		$_wp_registered_ability_categories = array();
		$registry = $this->fresh_registry();
		$registry->register_categories();
		$this->assertArrayHasKey( 'knowledge', $_wp_registered_ability_categories,
			'The knowledge category must register in Phase 1 (always-active core surface).' );
	}

	// ── permission posture (preserve the alpha) ────────────────────────────────

	public function test_knowledge_permission_posture_is_read_write_no_delete(): void {
		// Alpha permission_defaults: knowledge => { read:true, write:true, delete:false }.
		// It is NOT read-only (it has create/update/delete abilities), so the store's
		// non-read-only default applies — byte-identical to the alpha.
		$store = new PermissionStore( $this->fresh_registry() );
		$perms = $store->module_permissions( 'knowledge' );
		$this->assertTrue( (bool) $perms['read'], 'knowledge read default ON.' );
		$this->assertTrue( (bool) $perms['write'], 'knowledge write default ON (it has create/update abilities).' );
		$this->assertFalse( (bool) $perms['delete'], 'knowledge delete default OFF (the alpha hardened default).' );
	}

	public function test_knowledge_is_not_a_read_only_module(): void {
		$this->assertNotContains( 'knowledge', PermissionStore::READ_ONLY_MODULES,
			'knowledge must NOT be in READ_ONLY_MODULES — it owns write/delete abilities.' );
	}

	// ── the namespaced Registrar compat shim ───────────────────────────────────

	public function test_namespaced_registrar_shim_exists(): void {
		$this->assertTrue(
			class_exists( '\WickedEvolutions\AbilitiesForAI\Core\Registrar' ),
			'The namespaced Registrar compat shim (includes/compat-knowledge.php) must be loaded by compat.php.'
		);
	}

	public function test_namespaced_registrar_registers_under_knowledge_category(): void {
		global $_wp_registered_abilities;
		$_wp_registered_abilities = array();

		$cls = '\WickedEvolutions\AbilitiesForAI\Core\Registrar';
		$reg = new $cls( 'knowledge', 'manage_options' );
		$reg->read( 'knowledge/list', array(
			'label'       => 'List',
			'description' => 'T',
			'callback'    => static function () {
				return array();
			},
		) );
		$this->assertSame( 'knowledge', $_wp_registered_abilities['knowledge/list']['category'],
			'The namespaced shim must register under the knowledge category (defaults to the module slug).' );
	}

	public function test_namespaced_registrar_namespaces_compiled_and_replaces(): void {
		global $_wp_registered_abilities;
		$_wp_registered_abilities = array();

		$cls = '\WickedEvolutions\AbilitiesForAI\Core\Registrar';
		$reg = new $cls( 'knowledge', 'manage_options' );
		$reg->read( 'knowledge/boot', array(
			'label'       => 'Boot',
			'description' => 'T',
			'compiled'    => false,
			'replaces'    => 'admin.php?page=abilities-for-ai-knowledge',
			'callback'    => static function () {
				return array();
			},
		) );
		$meta = $_wp_registered_abilities['knowledge/boot']['meta'];
		$this->assertArrayHasKey( 'wicked_evolutions', $meta, 'compiled/replaces must be namespaced (#7 F1).' );
		$this->assertArrayHasKey( 'compiled', $meta['wicked_evolutions'] );
		$this->assertArrayHasKey( 'replaces', $meta['wicked_evolutions'] );
		$this->assertArrayNotHasKey( 'compiled', $meta, 'compiled must NOT be a top-level meta key.' );
		$this->assertArrayNotHasKey( 'replaces', $meta, 'replaces must NOT be a top-level meta key.' );
	}

	// ── the moved ability files register the 27 slugs plus C7 additions ─────────

	public function test_moved_files_register_the_knowledge_slugs_and_c7_additions(): void {
		global $_wp_registered_abilities, $wpdb;
		$_wp_registered_abilities = array();

		// $wpdb stub so Schema::tables_exist() is true (the post-migration steady
		// state the contract captures) — the CRUD + tag files register.
		$wpdb = new class() {
			public $prefix = 'wp_';
			public function prepare( $q, ...$a ) {
				foreach ( $a as $x ) {
					$q = preg_replace( '/%s/', (string) $x, $q, 1 );
				}
				return $q;
			}
			public function get_var( $q ) {
				return preg_match( '/LIKE\s+(\S+)$/', (string) $q, $m ) ? $m[1] : null;
			}
		};

		$this->load_knowledge_ability_actions();
		do_action( 'wp_abilities_api_init' );

		$registered = array_keys( $_wp_registered_abilities );
		$knowledge  = array_values( array_filter( $registered, static function ( $s ) {
			return strpos( $s, 'knowledge/' ) === 0;
		} ) );
		sort( $knowledge );

		$expected = array_merge( self::KNOWLEDGE_SLUGS, self::MYCELIUM_KNOWLEDGE_ADDITIONS );
		sort( $expected );
		$this->assertSame( $expected, $knowledge,
			'The moved files must register the 27 byte-faithful knowledge slugs plus explicit Mycelium knowledge additions.' );

		// Every one under the `knowledge` category.
			foreach ( $expected as $slug ) {
				$this->assertSame( 'knowledge', $_wp_registered_abilities[ $slug ]['category'],
					"Slug {$slug} must register under the knowledge category." );
			}
			$this->assertTrue( (bool) $_wp_registered_abilities['knowledge/discover-memory']['meta']['annotations']['readonly'] );
			$this->assertSame( array( 'type' => 'object' ), $_wp_registered_abilities['knowledge/discover-memory']['input_schema'],
				'No-arg C7 discovery ability must omit an empty properties map so JSON emits properties as an object nowhere.' );
			foreach ( array( 'knowledge/update', 'knowledge/delete', 'knowledge/restore-revision' ) as $slug ) {
				$schema = $_wp_registered_abilities[ $slug ]['input_schema'];
				$this->assertContains( 'expected_version', $schema['required'], "{$slug} must require a caller-held version." );
				$this->assertSame( 1, $schema['properties']['expected_version']['minimum'] );
			}

			$missing_versions = array(
				'knowledge/update'           => array( 'id' => 1, 'title' => 'Stale' ),
				'knowledge/delete'           => array( 'id' => 1 ),
				'knowledge/restore-revision' => array( 'document_id' => 1, 'version' => 1 ),
			);
			foreach ( $missing_versions as $slug => $input ) {
				$result = wp_get_ability( $slug )->execute( $input );
				$this->assertInstanceOf( WP_Error::class, $result );
				$this->assertSame( 'missing_expected_version', $result->get_error_code() );
				$this->assertSame( 428, $result->get_error_data()['status'] );
			}
		}

	public function test_memory_discovery_ability_returns_read_only_annotations(): void {
		global $_wp_registered_abilities, $wpdb;
		$_wp_registered_abilities = array();

		$wpdb = new class() {
			public $prefix = 'wp_';
			public function prepare( $q, ...$a ) {
				foreach ( $a as $x ) {
					$q = preg_replace( '/%s/', (string) $x, $q, 1 );
				}
				return $q;
			}
			public function get_var( $q ) {
				return preg_match( '/LIKE\s+(\S+)$/', (string) $q, $m ) ? $m[1] : null;
			}
		};

		$this->load_knowledge_ability_actions();
		do_action( 'wp_abilities_api_init' );

		$out     = wp_get_ability( 'knowledge/discover-memory' )->execute();
		$classes = array_column( $out['classes'], null, 'class' );

		$this->assertTrue( $out['read_only'] );
		$this->assertSame( 'canonical', $classes['site_state']['authority_tier'] );
		$this->assertContains( 'agent_inferred', $out['source_types'] );
		$this->assertSame( array( 'kl_observations' ), $classes['observations']['backing'] );
	}

	// ── the TableSink closes the issue #6 seam ──────────────────────────────────

	private function load_knowledge_ability_actions(): void {
		require_once MYCELIUM_PATH . 'src/AbilitiesForAI/Knowledge/Schema.php';
		require MYCELIUM_PATH . 'includes/abilities/knowledge-abilities.php';
		require MYCELIUM_PATH . 'includes/abilities/knowledge-layer-abilities.php';
		require MYCELIUM_PATH . 'includes/abilities/knowledge-tag-abilities.php';
	}

	public function test_table_sink_implements_the_kernel_sink_interface(): void {
		require_once MYCELIUM_PATH . 'src/AbilitiesForAI/Knowledge/BoundaryEventLogger.php';
		$sink = new TableSink();
		$this->assertInstanceOf( Sink::class, $sink,
			'TableSink must implement the Stage 1 Observability\Sink seam (a sink, not a second listener).' );
	}
}
