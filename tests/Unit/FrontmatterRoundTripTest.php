<?php
/**
 * Unit Tests — Frontmatter parse/serialize byte-fidelity round-trip (Stage 6).
 *
 * Round-trip is the Stage 6 acceptance for the convergent Skill/Agent format
 * (issue #17): parse a document into ( frontmatter, body ), serialize it back,
 * and get the SAME BYTES — including the 7 alpha seeded skills, which carry NO
 * frontmatter and must round-trip as pure markdown bodies (compatibility with
 * the seeded docs is binding).
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\AbilitiesForAI\Knowledge\Frontmatter;

class FrontmatterRoundTripTest extends TestCase {

	private function repo_root(): string {
		return dirname( __DIR__, 2 );
	}

	private function round_trip( string $raw ): string {
		$parsed = Frontmatter::parse( $raw );
		return Frontmatter::serialize( $parsed['frontmatter'], $parsed['body'] );
	}

	// ── The 7 seeded skills (body-only) round-trip byte-for-byte ──────────────

	public function test_all_seven_seeded_skills_round_trip_byte_faithful() {
		$dir   = $this->repo_root() . '/seed-content/skills';
		$files = glob( $dir . '/*.md' );
		$this->assertNotEmpty( $files, 'Seed-content skills must exist.' );
		$this->assertCount( 7, $files, 'There are 7 seeded skills.' );

		foreach ( $files as $file ) {
			$raw = file_get_contents( $file );
			$this->assertSame(
				$raw,
				$this->round_trip( $raw ),
				"Round-trip must be byte-faithful for " . basename( $file )
			);
		}
	}

	public function test_seeded_skill_parses_to_empty_frontmatter_and_full_body() {
		$raw    = file_get_contents( $this->repo_root() . '/seed-content/skills/health-check.md' );
		$parsed = Frontmatter::parse( $raw );
		$this->assertSame( array(), $parsed['frontmatter'], 'Body-only file has no frontmatter.' );
		$this->assertSame( $raw, $parsed['body'], 'Body is the whole document, verbatim.' );
	}

	// ── Frontmatter documents round-trip ──────────────────────────────────────

	public function test_full_frontmatter_skill_round_trips() {
		$raw = "---\n"
			. "name: deploy-theme\n"
			. "description: Deploy a child theme safely\n"
			. "when_to_use: When the operator asks to ship theme changes\n"
			. "required_abilities: [filesystem/write-file, themes/list]\n"
			. "required_permissions: [write]\n"
			. "provenance: bundled\n"
			. "version: 1.0.0\n"
			. "tags: [structure, deploy]\n"
			. "---\n"
			. "# Deploy Theme\n\nThe procedure in prose.\n";

		$this->assertSame( $raw, $this->round_trip( $raw ) );
	}

	public function test_flow_sequence_and_scalars_preserved() {
		$parsed = Frontmatter::parse( "---\nname: x\nrequired_abilities: [a/b, c/d]\nversion: 1.2.3\n---\nbody" );
		$this->assertSame( 'x', $parsed['frontmatter']['name'] );
		$this->assertSame( array( 'a/b', 'c/d' ), $parsed['frontmatter']['required_abilities'] );
		$this->assertSame( '1.2.3', $parsed['frontmatter']['version'] );
		$this->assertSame( 'body', $parsed['body'] );
	}

	public function test_comma_bearing_quoted_list_item_round_trips_fixpoint() {
		// Issue #18 F1: a free-text tag containing a comma. The serializer quotes
		// it to protect the `[a, b]` shape; the parser must split on the OUTER
		// comma only and read the quoted item whole. Proven as a fixpoint: the
		// serialized form, parsed and re-serialized, equals itself byte-for-byte.
		$fm = array(
			'name' => 'x',
			'tags' => array( 'one, two', 'three' ),
		);

		$serialized = Frontmatter::serialize( $fm, "body\n" );
		// The comma-bearing item is quoted; the plain one is not.
		$this->assertStringContainsString( '"one, two"', $serialized );
		$this->assertStringContainsString( 'tags: ["one, two", three]', $serialized );

		// Parse reads the list back as TWO items, not three corrupted fragments.
		$reparsed = Frontmatter::parse( $serialized );
		$this->assertSame(
			array( 'one, two', 'three' ),
			$reparsed['frontmatter']['tags'],
			'Quote-aware split must preserve the comma-bearing item as a single value.'
		);

		// Fixpoint: serialize(parse(serialize(fm))) === serialize(fm).
		$reserialized = Frontmatter::serialize( $reparsed['frontmatter'], $reparsed['body'] );
		$this->assertSame( $serialized, $reserialized, 'Round-trip is a fixpoint for comma-bearing quoted items.' );
	}

	public function test_single_quoted_comma_item_splits_correctly() {
		// A single-quoted item carrying a comma (the alternate quote the serializer
		// can emit when the value contains a double quote) splits on the outer comma.
		$parsed = Frontmatter::parse( "---\ntags: ['a, b', c]\n---\nbody" );
		$this->assertSame( array( 'a, b', 'c' ), $parsed['frontmatter']['tags'] );
	}

	public function test_typed_scalars_round_trip() {
		// pinned: true, use_count: 0 — bool + int survive the round-trip as types.
		$parsed = Frontmatter::parse( "---\npinned: true\nuse_count: 0\nnote: null\n---\nb" );
		$this->assertTrue( $parsed['frontmatter']['pinned'] );
		$this->assertSame( 0, $parsed['frontmatter']['use_count'] );
		$this->assertNull( $parsed['frontmatter']['note'] );

		$out = Frontmatter::serialize( $parsed['frontmatter'], $parsed['body'] );
		$this->assertSame( "---\npinned: true\nuse_count: 0\nnote: null\n---\nb", $out );
	}

	public function test_quoted_value_with_colon_round_trips() {
		// A description containing a colon must be quoted so it parses back whole.
		$fm  = array( 'description' => 'Health: a system diagnostic' );
		$out = Frontmatter::serialize( $fm, "body\n" );
		$re  = Frontmatter::parse( $out );
		$this->assertSame( 'Health: a system diagnostic', $re['frontmatter']['description'] );
	}

	public function test_empty_list_round_trips() {
		$out = Frontmatter::serialize( array( 'tags' => array() ), 'b' );
		$this->assertSame( "---\ntags: []\n---\nb", $out );
		$re = Frontmatter::parse( $out );
		$this->assertSame( array(), $re['frontmatter']['tags'] );
	}

	public function test_body_only_serialize_emits_no_fence() {
		$this->assertSame( "just a body\n", Frontmatter::serialize( array(), "just a body\n" ) );
	}

	public function test_block_sequence_is_parsed() {
		// A block-style sequence (`key:` then `- item` lines) is also supported.
		$parsed = Frontmatter::parse( "---\nsteps:\n  - one\n  - two\n---\nb" );
		$this->assertSame( array( 'one', 'two' ), $parsed['frontmatter']['steps'] );
	}

	public function test_crlf_opening_treated_as_frontmatter() {
		$parsed = Frontmatter::parse( "---\r\nname: x\r\n---\r\nbody" );
		$this->assertSame( 'x', $parsed['frontmatter']['name'] );
	}
}
