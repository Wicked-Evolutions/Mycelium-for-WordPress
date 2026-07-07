<?php
/**
 * Unit Tests — Providers\ModelCatalog (Stage B2 backend).
 *
 * Proves the model-picker service:
 *   - Normalizes provider rows into capability entries: tool_capable derives from
 *     the functionDeclarations supported-option; a KNOWN text-only model comes back
 *     tool_capable=false WITH a reason; capability_source distinguishes the Slot-23
 *     overlay claim (openrouter) from a native-metadata claim.
 *   - Caches a successful read in a transient and serves it from cache; refresh()
 *     forces a re-fetch; an error read is NOT cached.
 *   - Degrades typed (empty entries + \WP_Error) when the source fails — never fatal.
 *
 * The raw-row SOURCE is injected, so the whole service is exercised without the AI
 * Client SDK present (the live registry adapter is a thin guarded shim).
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Providers\ModelCatalog;
use WickedEvolutions\Mycelium\Providers\ModelCatalogResult;

class ModelCatalogTest extends TestCase {

	protected function setUp(): void {
		global $_wp_transient_store;
		$_wp_transient_store = array();
	}

	/** The three-model fixture the normalization assertions read. */
	private function sample_rows() {
		return array(
			// OpenRouter, tool-capable → capability_source 'overlay', free by suffix.
			array(
				'provider_id'       => 'openrouter',
				'id'                => 'openai/gpt-oss-20b:free',
				'label'             => 'GPT OSS 20B (free)',
				'supported_options' => array( 'text', 'chat', 'functionDeclarations' ),
				'context_length'    => 8192,
			),
			// OpenRouter, TEXT-ONLY → tool_capable=false + reason (the B2 acceptance).
			array(
				'provider_id'       => 'openrouter',
				'id'                => 'some/text-only-model',
				'supported_options' => array( 'text', 'chat' ),
			),
			// Native provider, tool-capable → capability_source 'metadata', paid.
			array(
				'provider_id'       => 'openai',
				'id'                => 'gpt-4o',
				'supported_options' => array( 'text', 'chat', 'functionDeclarations' ),
				'context_length'    => 128000,
				'is_free'           => false,
			),
		);
	}

	// ── Normalization ───────────────────────────────────────────────────────────────

	public function test_tool_capable_derives_from_the_function_declarations_option() {
		$entries = ModelCatalog::normalize_rows( $this->sample_rows() );
		$this->assertCount( 3, $entries );

		$by_id = array();
		foreach ( $entries as $e ) {
			$by_id[ $e['id'] ] = $e;
		}

		$this->assertTrue( $by_id['openai/gpt-oss-20b:free']['tool_capable'] );
		$this->assertTrue( $by_id['gpt-4o']['tool_capable'] );
		$this->assertFalse( $by_id['some/text-only-model']['tool_capable'] );
	}

	public function test_text_only_model_is_flagged_unusable_with_a_reason() {
		$entries = ModelCatalog::normalize_rows( $this->sample_rows() );
		$text_only = null;
		foreach ( $entries as $e ) {
			if ( 'some/text-only-model' === $e['id'] ) {
				$text_only = $e;
			}
		}
		$this->assertNotNull( $text_only );
		$this->assertFalse( $text_only['tool_capable'] );
		$this->assertNotSame( '', $text_only['reason'], 'a text-only model carries a non-empty reason.' );
		$this->assertStringContainsStringIgnoringCase( 'tool', $text_only['reason'] );
	}

	public function test_tool_capable_model_has_no_reason() {
		$entries = ModelCatalog::normalize_rows( $this->sample_rows() );
		foreach ( $entries as $e ) {
			if ( $e['tool_capable'] ) {
				$this->assertSame( '', $e['reason'], 'a tool-capable model carries no reason.' );
			}
		}
	}

	public function test_capability_source_distinguishes_overlay_from_metadata() {
		$entries = ModelCatalog::normalize_rows( $this->sample_rows() );
		$by_id   = array();
		foreach ( $entries as $e ) {
			$by_id[ $e['id'] ] = $e;
		}
		// OpenRouter tool-capability comes from the Slot-23 overlay (vendor never emits it).
		$this->assertSame( 'overlay', $by_id['openai/gpt-oss-20b:free']['capability_source'] );
		// A native adapter's tool claim is metadata's.
		$this->assertSame( 'metadata', $by_id['gpt-4o']['capability_source'] );
		// A "no tools" verdict is always metadata's.
		$this->assertSame( 'metadata', $by_id['some/text-only-model']['capability_source'] );
	}

	public function test_is_free_derives_from_free_suffix_or_explicit_flag() {
		$entries = ModelCatalog::normalize_rows( $this->sample_rows() );
		$by_id   = array();
		foreach ( $entries as $e ) {
			$by_id[ $e['id'] ] = $e;
		}
		$this->assertTrue( $by_id['openai/gpt-oss-20b:free']['is_free'], ':free suffix => free.' );
		$this->assertFalse( $by_id['gpt-4o']['is_free'], 'explicit is_free=false honored.' );
		$this->assertFalse( $by_id['some/text-only-model']['is_free'], 'no :free suffix, no flag => paid.' );
	}

	public function test_context_length_and_label_fallback() {
		$entries = ModelCatalog::normalize_rows( $this->sample_rows() );
		$by_id   = array();
		foreach ( $entries as $e ) {
			$by_id[ $e['id'] ] = $e;
		}
		$this->assertSame( 8192, $by_id['openai/gpt-oss-20b:free']['context_length'] );
		$this->assertNull( $by_id['some/text-only-model']['context_length'], 'absent context_length => null.' );
		// The label falls back to the id when none is supplied.
		$this->assertSame( 'some/text-only-model', $by_id['some/text-only-model']['label'] );
	}

	public function test_rows_without_an_id_are_skipped() {
		$entries = ModelCatalog::normalize_rows(
			array(
				array( 'provider_id' => 'openrouter', 'supported_options' => array( 'text' ) ), // no id
				array( 'provider_id' => 'openrouter', 'id' => 'ok/model', 'supported_options' => array( 'text' ) ),
				'not-an-array',
			)
		);
		$this->assertCount( 1, $entries );
		$this->assertSame( 'ok/model', $entries[0]['id'] );
	}

	// ── Result lookups ──────────────────────────────────────────────────────────────

	public function test_result_lookups() {
		$result = ModelCatalogResult::ok( ModelCatalog::normalize_rows( $this->sample_rows() ) );

		$this->assertFalse( $result->is_error() );
		$this->assertCount( 3, $result->entries() );
		$this->assertCount( 2, $result->tool_capable_entries(), 'two of three are tool-capable.' );

		$this->assertSame( 'openrouter', $result->provider_for( 'openai/gpt-oss-20b:free' ) );
		$this->assertSame( '', $result->provider_for( 'unknown/model' ), 'unknown => empty provider.' );

		$this->assertTrue( $result->is_tool_capable( 'gpt-4o' ) );
		$this->assertFalse( $result->is_tool_capable( 'some/text-only-model' ) );
		$this->assertNull( $result->is_tool_capable( 'unknown/model' ), 'unknown tool-capability => null.' );

		$this->assertTrue( $result->is_free( 'openai/gpt-oss-20b:free' ) );
		$this->assertNull( $result->is_free( 'unknown/model' ) );
	}

	// ── Cache behavior ──────────────────────────────────────────────────────────────

	public function test_a_successful_read_is_cached_and_served_from_cache() {
		$calls  = 0;
		$source = function () use ( &$calls ) {
			$calls++;
			return $this->sample_rows();
		};
		$catalog = new ModelCatalog( $source );

		$first = $catalog->get();
		$this->assertFalse( $first->is_error() );
		$this->assertFalse( $first->from_cache(), 'first read is fresh.' );
		$this->assertSame( 1, $calls );

		$second = $catalog->get();
		$this->assertTrue( $second->from_cache(), 'second read is served from cache.' );
		$this->assertSame( 1, $calls, 'the source is not called again on a cache hit.' );
		$this->assertCount( 3, $second->entries() );
	}

	public function test_refresh_forces_a_refetch() {
		$calls  = 0;
		$source = function () use ( &$calls ) {
			$calls++;
			return $this->sample_rows();
		};
		$catalog = new ModelCatalog( $source );

		$catalog->get();
		$this->assertSame( 1, $calls );

		$refreshed = $catalog->refresh();
		$this->assertFalse( $refreshed->from_cache(), 'refresh returns a fresh read.' );
		$this->assertSame( 2, $calls, 'refresh re-invokes the source.' );
	}

	public function test_forget_clears_the_cache() {
		$calls  = 0;
		$source = function () use ( &$calls ) {
			$calls++;
			return $this->sample_rows();
		};
		$catalog = new ModelCatalog( $source );

		$catalog->get();
		$catalog->forget();
		$catalog->get();
		$this->assertSame( 2, $calls, 'a forgotten cache forces the next read to refetch.' );
	}

	// ── Degrade typed ───────────────────────────────────────────────────────────────

	public function test_a_failing_source_degrades_to_a_typed_error_result() {
		$source = function () {
			throw new \RuntimeException( 'registry absent' );
		};
		$catalog = new ModelCatalog( $source );

		$result = $catalog->get();
		$this->assertTrue( $result->is_error() );
		$this->assertSame( array(), $result->entries(), 'an error result carries no entries.' );
		$this->assertInstanceOf( \WP_Error::class, $result->error_object() );
		$this->assertSame( 'mycelium_model_catalog_unavailable', $result->error_object()->get_error_code() );
	}

	public function test_an_error_read_is_not_cached() {
		$mode   = 'fail';
		$source = function () use ( &$mode ) {
			if ( 'fail' === $mode ) {
				throw new \RuntimeException( 'transient outage' );
			}
			return $this->sample_rows();
		};
		$catalog = new ModelCatalog( $source );

		$this->assertTrue( $catalog->get()->is_error() );

		// The error was not pinned in the cache: once the source recovers, the next
		// read succeeds.
		$mode = 'ok';
		$recovered = $catalog->get();
		$this->assertFalse( $recovered->is_error() );
		$this->assertCount( 3, $recovered->entries() );
	}

	public function test_looks_free_helper() {
		$this->assertTrue( ModelCatalog::looks_free( 'openai/gpt-oss-120b:free' ) );
		$this->assertFalse( ModelCatalog::looks_free( 'openai/gpt-4o' ) );
		$this->assertFalse( ModelCatalog::looks_free( '' ) );
	}
}
