<?php
/**
 * Unit Tests — issue #35: category wildcards resolve namespaced native abilities
 * across the C1 rename, at ALL THREE matcher call sites.
 *
 * The C1 rename moved native abilities under the Mycelium namespace (`agents/list` ->
 * `mycelium/agents-list`) while their REGISTERED category stayed `agents`. The
 * three independent copies of the wildcard matcher (Agent::resolve_scope,
 * GrantStore, PreconditionStore) tested `category/*` by SLUG PREFIX, so post-
 * rename `agents/*` no longer reached `mycelium/agents-*`. This suite is the
 * RED-GREEN proof of the fix (the shared ScopeMatcher + its category clause):
 *
 *   - every `*_resolves_native_*` / `*_across_rename` assertion FAILS on the
 *     pre-fix branch head (the category argument is ignored, matching is prefix-
 *     only, so `agents/*` resolves NONE of the renamed natives) and PASSES after
 *     the fix;
 *   - the vendor-unchanged cases are REGRESSION GUARDS: `fluent-crm/*` and
 *     `content/*` (category == first slug segment) resolve byte-identically with
 *     or without the category clause, on both branches;
 *   - the superset guard asserts a `<name>/*` wildcard never WIDENS beyond
 *     (category ∪ prefix): `agents/*` must not reach a `skills`-category native.
 *
 * This file deliberately references only the public contracts (Agent,
 * GrantStore, PreconditionStore) — NOT the new ScopeMatcher class — so it runs
 * and fails cleanly on the pre-fix head (where the extra category argument /
 * constructor argument is silently ignored by PHP).
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\AbilitiesForAI\Knowledge\Agent;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;
use WickedEvolutions\Mycelium\Loop\GrantStore;
use WickedEvolutions\Mycelium\Loop\PreconditionStore;

class WildcardAcrossRenameTest extends TestCase {

	protected function setUp(): void {
		global $_wp_registered_abilities;
		$_wp_registered_abilities = array();
		unset( $GLOBALS['wpdb'] );
	}

	protected function tearDown(): void {
		global $_wp_registered_abilities;
		$_wp_registered_abilities = array();
		unset( $GLOBALS['wpdb'] );
	}

	/**
	 * A slug→category map spanning the renamed natives (category != first slug
	 * segment), vendor slugs (category == first segment), and shipped slugs.
	 *
	 * @return array<string,string>
	 */
	private function categories(): array {
		return array(
			'mycelium/agents-list'                => 'agents',
			'mycelium/agents-get'                 => 'agents',
			'mycelium/agents-update'              => 'agents',
			'mycelium/agents-archive'             => 'agents',
			'mycelium/skills-list'                => 'skills',
			'mycelium/settings-get-models'        => 'settings',
			'mycelium/settings-set-default-model' => 'settings',
			'settings/update'                     => 'settings',
			'settings/delete'                     => 'settings',
			'fluent-crm/list-contacts'            => 'fluent-crm',
			'fluent-crm/add-contact'              => 'fluent-crm',
			'content/list-posts'                  => 'content',
			'content/create-post'                 => 'content',
		);
	}

	/** @return string[] */
	private function known(): array {
		return array_keys( $this->categories() );
	}

	// ── #1 Agent::resolve_scope ──────────────────────────────────────────────────

	public function test_resolve_scope_agents_wildcard_resolves_the_renamed_native() {
		// RED pre-fix: matching is prefix-only, so `agents/*` resolves nothing.
		$r = Agent::resolve_scope( array( 'agents/*' ), array(), $this->known(), $this->categories() );
		$this->assertContains( 'mycelium/agents-list', $r['resolved'], 'agents/* must resolve the renamed native by registered category.' );
		$this->assertContains( 'mycelium/agents-update', $r['resolved'] );
		$this->assertContains( 'mycelium/agents-archive', $r['resolved'] );
		$this->assertSame( array(), $r['unknown'], 'a category wildcard never flags unknown.' );
		// Superset guard: NEVER widen beyond (category ∪ prefix) into another category.
		$this->assertNotContains( 'mycelium/skills-list', $r['resolved'], 'agents/* must not widen into the skills category.' );
	}

	public function test_resolve_scope_pre_release_group_wildcard_resolves_native() {
		// Stored pre-release group wildcards normalize to the registered category
		// wildcard, preserving agent documents authored before the valid-name fix.
		$r = Agent::resolve_scope( array( 'mycelium/agents/*' ), array(), $this->known(), $this->categories() );
		$this->assertContains( 'mycelium/agents-list', $r['resolved'] );
		$this->assertContains( 'mycelium/agents-update', $r['resolved'] );
		$this->assertNotContains( 'mycelium/skills-list', $r['resolved'] );
	}

	public function test_resolve_scope_deny_wins_across_the_rename() {
		// Allow the whole agents category, deny one renamed native — deny wins, and
		// the deny is expressed as a native literal. Pre-fix the allow resolves
		// nothing (prefix-only), so there is nothing to deny.
		$r = Agent::resolve_scope(
			array( 'agents/*' ),
			array( 'mycelium/agents-archive' ),
			$this->known(),
			$this->categories()
		);
		$this->assertContains( 'mycelium/agents-list', $r['resolved'] );
		$this->assertNotContains( 'mycelium/agents-archive', $r['resolved'], 'deny wins over the category-wildcard allow.' );
		$this->assertSame( array( 'mycelium/agents-archive' ), $r['denied'] );
	}

	// ── #4 vendor / shipped UNCHANGED (regression guard, passes on both branches) ─

	public function test_vendor_and_shipped_wildcards_resolve_byte_identically() {
		// For a wildcard whose category == its first slug segment, the category
		// clause and the prefix clause select the SAME set, so supplying categories
		// changes nothing vs the degraded (prefix-only) resolution — proving the fix
		// does not perturb vendor / shipped surfaces.
		foreach ( array( 'fluent-crm/*', 'content/*' ) as $wildcard ) {
			$with_categories = Agent::resolve_scope( array( $wildcard ), array(), $this->known(), $this->categories() );
			$prefix_only     = Agent::resolve_scope( array( $wildcard ), array(), $this->known() ); // null categories => degraded
			$this->assertSame(
				$prefix_only['resolved'],
				$with_categories['resolved'],
				$wildcard . ' resolves byte-identically with or without the category clause.'
			);
		}

		// Pinned expected sets (byte-for-byte, sorted as resolve_scope returns them).
		$fluent = Agent::resolve_scope( array( 'fluent-crm/*' ), array(), $this->known(), $this->categories() );
		$this->assertSame( array( 'fluent-crm/add-contact', 'fluent-crm/list-contacts' ), $fluent['resolved'] );

		$content = Agent::resolve_scope( array( 'content/*' ), array(), $this->known(), $this->categories() );
		$this->assertSame( array( 'content/create-post', 'content/list-posts' ), $content['resolved'] );
	}

	// ── #2 GrantStore ─────────────────────────────────────────────────────────────

	public function test_grantstore_remembered_deny_on_category_blocks_native() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$grants          = new GrantStore( $this->categories() ); // injected category map.

		$grants->grant( 'agent-x', 'agents/*', GrantStore::DENY );
		// RED pre-fix: `agents/*` matched by prefix only => no match => null.
		$this->assertSame(
			GrantStore::DENY,
			$grants->decision_for( 'agent-x', 'mycelium/agents-update' ),
			'a remembered agents/* deny must block the renamed native.'
		);
	}

	public function test_grantstore_remembered_allow_on_category_permits_native() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$grants          = new GrantStore( $this->categories() );

		$grants->grant( 'agent-x', 'agents/*', GrantStore::ALLOW );
		$this->assertSame(
			GrantStore::ALLOW,
			$grants->decision_for( 'agent-x', 'mycelium/agents-list' ),
			'a remembered agents/* allow must permit the renamed native.'
		);
	}

	public function test_grantstore_legacy_native_wildcard_remains_native_only() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$grants          = new GrantStore( $this->categories() );

		$grants->grant( 'legacy-agent', 'mycelium/settings/*', GrantStore::ALLOW );
		$this->assertSame(
			GrantStore::ALLOW,
			$grants->decision_for( 'legacy-agent', 'mycelium/settings-set-default-model' )
		);
		$this->assertNull( $grants->decision_for( 'legacy-agent', 'settings/update' ) );
		$this->assertNull( $grants->decision_for( 'legacy-agent', 'settings/delete' ) );

		// A deliberately authored category wildcard remains broad.
		$grants->grant( 'category-agent', 'settings/*', GrantStore::ALLOW );
		$this->assertSame(
			GrantStore::ALLOW,
			$grants->decision_for( 'category-agent', 'mycelium/settings-get-models' )
		);
		$this->assertSame( GrantStore::ALLOW, $grants->decision_for( 'category-agent', 'settings/update' ) );
	}

	public function test_grantstore_deny_wins_over_allow_across_the_rename() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$grants          = new GrantStore( $this->categories() );

		$grants->grant( 'agent-x', 'agents/*', GrantStore::DENY );
		$grants->grant( 'agent-x', 'mycelium/agents-update', GrantStore::ALLOW ); // contradictory literal allow.
		$this->assertSame(
			GrantStore::DENY,
			$grants->decision_for( 'agent-x', 'mycelium/agents-update' ),
			'deny wins over a contradictory allow, both resolved across the rename.'
		);
	}

	public function test_grantstore_default_live_resolver_reads_the_registry() {
		// The PRODUCTION seam: no injected map — the default live resolver reads the
		// category off the registered ability. Proves the wiring the engine uses.
		global $_wp_registered_abilities;
		$_wp_registered_abilities['mycelium/agents-update'] = array(
			'label'    => 'Update Agent',
			'category' => 'agents',
		);
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$grants          = new GrantStore(); // default => live_category_resolver().

		$grants->grant( 'agent-x', 'agents/*', GrantStore::DENY );
		$this->assertSame(
			GrantStore::DENY,
			$grants->decision_for( 'agent-x', 'mycelium/agents-update' ),
			'the default live resolver resolves agents/* against the live registry.'
		);
	}

	// ── #3 PreconditionStore ──────────────────────────────────────────────────────

	public function test_preconditionstore_category_target_gates_native() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$pre             = new PreconditionStore( $this->categories() ); // injected category map.

		// A rule targeting the whole agents category, requiring a read first —
		// installed directly through the Document model the store reads (the same
		// precondition-rule doc_type + metadata shape install_example writes).
		Document::create( array(
			'doc_type' => PreconditionStore::DOC_TYPE,
			'slug'     => 'precond-agents-all-needs-agents-get',
			'title'    => 'agents/* requires mycelium/agents-get',
			'status'   => 'active',
			'source'   => 'operator',
			'metadata' => array(
				'target'       => 'agents/*',
				'prerequisite' => 'mycelium/agents-get',
				'scope'        => '',
			),
		) );

		// RED pre-fix: `agents/*` matched by prefix only => the rule never applies to
		// the native => requirement_for returns null.
		$req = $pre->requirement_for( 'agent-x', 'mycelium/agents-archive', array() );
		$this->assertIsArray( $req, 'agents/* target must gate the renamed native.' );
		$this->assertSame( 'agents/*', $req['target'] );
		$this->assertSame( 'mycelium/agents-get', $req['prerequisite'] );

		// Satisfied once the prerequisite has run this session.
		$this->assertNull(
			$pre->requirement_for( 'agent-x', 'mycelium/agents-archive', array( 'mycelium/agents-get' ) ),
			'the rule is satisfied once the prerequisite native ran.'
		);
	}

	public function test_preconditionstore_legacy_native_target_does_not_gate_same_category_non_natives() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$pre             = new PreconditionStore( $this->categories() );

		Document::create( array(
			'doc_type' => PreconditionStore::DOC_TYPE,
			'slug'     => 'precond-legacy-native-settings',
			'title'    => 'Legacy native settings wildcard',
			'status'   => 'active',
			'source'   => 'operator',
			'metadata' => array(
				'target'       => 'mycelium/settings/*',
				'prerequisite' => 'mycelium/settings-get-models',
				'scope'        => '',
			),
		) );

		$req = $pre->requirement_for( 'agent-x', 'mycelium/settings-set-default-model', array() );
		$this->assertIsArray( $req );
		$this->assertSame( 'mycelium/settings/*', $req['target'] );
		$this->assertNull( $pre->requirement_for( 'agent-x', 'settings/update', array() ) );
		$this->assertNull( $pre->requirement_for( 'agent-x', 'settings/delete', array() ) );
	}

	public function test_preconditionstore_legacy_native_prerequisite_is_not_met_by_same_category_non_native() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$pre             = new PreconditionStore( $this->categories() );

		Document::create( array(
			'doc_type' => PreconditionStore::DOC_TYPE,
			'slug'     => 'precond-generic-delete-needs-native-settings',
			'title'    => 'Generic delete requires a native settings action',
			'status'   => 'active',
			'source'   => 'operator',
			'metadata' => array(
				'target'       => 'settings/delete',
				'prerequisite' => 'mycelium/settings/*',
				'scope'        => '',
			),
		) );

		$req = $pre->requirement_for( 'agent-x', 'settings/delete', array( 'settings/update' ) );
		$this->assertIsArray( $req, 'A same-category generic ability must not satisfy the native prerequisite.' );
		$this->assertSame( 'mycelium/settings/*', $req['prerequisite'] );
		$this->assertNull(
			$pre->requirement_for( 'agent-x', 'settings/delete', array( 'mycelium/settings-get-models' ) )
		);
	}

	// ── in-memory kl_documents $wpdb double (Document CRUD backing the stores) ─────

	/**
	 * Faithful in-memory kl_documents $wpdb double — the SAME double the Stage 7b
	 * suite uses, so the grant / precondition stores round-trip through the real
	 * Document model (create/find/list/update/archive), not a fake.
	 */
	private function kl_wpdb() {
		return new class {
			public $prefix     = 'wp_';
			public $insert_id  = 0;
			public $last_error = '';
			private $rows      = array();
			private $next_id   = 1;

			public function prepare( $query, ...$args ) {
				if ( 1 === count( $args ) && is_array( $args[0] ) ) {
					$args = $args[0];
				}
				$i = 0;
				return preg_replace_callback( '/%[dsif]|%i/', function ( $m ) use ( &$i, $args ) {
					$v = $args[ $i ] ?? '';
					$i++;
					if ( '%d' === $m[0] ) {
						return (string) (int) $v;
					}
					return "'" . str_replace( "'", "''", (string) $v ) . "'";
				}, $query );
			}

			public function esc_like( $text ) {
				return $text;
			}

			public function insert( $table, $data ) {
				if ( false !== strpos( $table, 'kl_revisions' ) ) {
					$this->insert_id = $this->next_id++;
					return 1;
				}
				$id                = $this->next_id++;
				$data['id']        = $id;
				$this->rows[ $id ] = $data;
				$this->insert_id   = $id;
				return 1;
			}

			public function update( $table, $data, $where ) {
				if ( false !== strpos( $table, 'kl_revisions' ) ) {
					return 1;
				}
				$id = (int) ( $where['id'] ?? 0 );
				if ( ! isset( $this->rows[ $id ] ) ) {
					return false;
				}
				foreach ( $data as $k => $v ) {
					$this->rows[ $id ][ $k ] = $v;
				}
				return 1;
			}

			public function get_row( $query ) {
				if ( preg_match( "/WHERE id = '?(\d+)'?/", $query, $m ) ) {
					$id = (int) $m[1];
					return isset( $this->rows[ $id ] ) ? (object) $this->rows[ $id ] : null;
				}
				if ( preg_match( "/doc_type = '([^']*)' AND slug = '([^']*)'/", $query, $m ) ) {
					foreach ( $this->rows as $row ) {
						if ( ( $row['doc_type'] ?? '' ) === $m[1] && ( $row['slug'] ?? '' ) === $m[2] ) {
							return (object) $row;
						}
					}
				}
				return null;
			}

			public function get_results( $query ) {
				$doc_type = null;
				$status   = null;
				if ( preg_match( "/doc_type = '([^']*)'/", $query, $m ) ) {
					$doc_type = $m[1];
				}
				if ( preg_match( "/status = '([^']*)'/", $query, $m ) ) {
					$status = $m[1];
				}
				$out = array();
				foreach ( $this->rows as $row ) {
					if ( null !== $doc_type && ( $row['doc_type'] ?? '' ) !== $doc_type ) {
						continue;
					}
					if ( null !== $status && ( $row['status'] ?? '' ) !== $status ) {
						continue;
					}
					$out[] = (object) $row;
				}
				return $out;
			}

			public function get_var( $query ) {
				if ( 0 === strpos( ltrim( $query ), 'SELECT COUNT' ) ) {
					return count( $this->get_results( $query ) );
				}
				return 0;
			}

			public function get_col( $query ) {
				return array();
			}

			public function query( $query ) {
				return 1;
			}
		};
	}
}
