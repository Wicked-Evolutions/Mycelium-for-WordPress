<?php
/**
 * Focused coverage for the additive findings-from-modified-sessions filter.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\AbilitiesForAI\Knowledge\Observation;
use WickedEvolutions\AbilitiesForAI\Knowledge\Session;
use WickedEvolutions\AbilitiesForAI\Knowledge\REST\ObservationsController;

if ( ! class_exists( 'WP_REST_Controller' ) ) {
	class WP_REST_Controller {}
}

final class ObservationDocumentRelationshipTest extends TestCase {

	private $previous_wpdb;

	protected function setUp(): void {
		global $wpdb;
		$this->previous_wpdb = $wpdb ?? null;
		$wpdb = new ObservationRelationshipWpdbDouble();
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->previous_wpdb;
	}

	public function test_document_filter_matches_numeric_and_legacy_strings_before_count_and_page_limit(): void {
		global $wpdb;
		$wpdb->sessions = array(
			(object) array( 'session_id' => 'numeric-21', 'documents_modified' => '[21]' ),
			(object) array( 'session_id' => 'legacy-21', 'documents_modified' => '["21"]' ),
			(object) array( 'session_id' => 'substring-121', 'documents_modified' => '[121]' ),
		);
		$wpdb->observations = array(
			$this->observation( 1, 'numeric-21', 'open' ),
			$this->observation( 2, 'legacy-21', 'resolved' ),
			$this->observation( 3, 'substring-121', 'open' ),
		);

		$result = Observation::list_observations( array( 'document_id' => 21, 'status' => 'all', 'per_page' => 1, 'page' => 2 ) );

		$this->assertSame( 2, $result['total'] );
		$this->assertSame( array( 2 ), array_map( static fn( $row ) => (int) $row->id, $result['items'] ) );
		$this->assertCount( 2, $wpdb->queries );
		$this->assertStringContainsString( 'EXISTS (SELECT 1 FROM wp_kl_sessions AS related_sessions', $wpdb->queries[0] );
		$this->assertStringContainsString( "JSON_CONTAINS(related_sessions.documents_modified, '21')", $wpdb->queries[0] );
		$this->assertStringContainsString( "JSON_CONTAINS(related_sessions.documents_modified, JSON_QUOTE('21'))", $wpdb->queries[0] );
		$this->assertStringContainsString( 'LIMIT 1 OFFSET 1', $wpdb->queries[1] );
		$this->assertSame( 0, Observation::list_observations( array( 'document_id' => 66, 'status' => 'all' ) )['total'], 'An unrelated document has no findings.' );
		$this->assertSame( 2, Observation::list_observations()['total'], 'Omitting document_id retains the existing default-open collection.' );
	}

	public function test_combined_session_filter_narrows_and_invalid_or_overflow_document_ids_fail_closed(): void {
		global $wpdb;
		$wpdb->sessions = array( (object) array( 'session_id' => 'related', 'documents_modified' => '[21]' ) );
		$wpdb->observations = array( $this->observation( 1, 'related', 'open' ), $this->observation( 2, 'other', 'open' ) );

		$combined = Observation::list_observations( array( 'document_id' => '21', 'session_id' => 'related', 'status' => 'open' ) );
		$this->assertSame( 1, $combined['total'] );
		$this->assertSame( 0, Observation::list_observations( array( 'document_id' => 21, 'session_id' => 'other', 'status' => 'all' ) )['total'], 'The session AND document filters must not widen.' );
		$this->assertSame( 0, Observation::list_observations( array( 'document_id' => '00021', 'status' => 'all' ) )['total'] );
		$this->assertSame( 0, Observation::list_observations( array( 'document_id' => '999999999999999999999999999999', 'status' => 'all' ) )['total'] );
	}

	public function test_route_declares_positive_document_id_without_changing_admin_authority(): void {
		$params = ( new ObservationsController() )->get_collection_params();
		$this->assertSame( 'integer', $params['document_id']['type'] );
		$this->assertSame( 1, $params['document_id']['minimum'] );
		$this->assertSame( 'open', $params['status']['default'] );
	}

	private function observation( int $id, string $session_id, string $status ): object {
		return (object) array( 'id' => $id, 'session_id' => $session_id, 'status' => $status, 'created_at' => sprintf( '2026-09-%02d 00:00:00', $id ) );
	}
}

final class ObservationRelationshipWpdbDouble {
	public $prefix = 'wp_';
	public $sessions = array();
	public $observations = array();
	public $queries = array();

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) { $args = $args[0]; }
		$index = 0;
		return preg_replace_callback( '/%[dsif]|%i/', static function ( $match ) use ( &$index, $args ) {
			$value = $args[ $index++ ] ?? '';
			if ( '%i' === $match[0] ) { return (string) $value; }
			if ( '%d' === $match[0] ) { return (string) (int) $value; }
			return "'" . str_replace( "'", "''", (string) $value ) . "'";
		}, $query );
	}

	public function get_var( $query ) { $this->queries[] = $query; return count( $this->matching( $query ) ); }
	public function get_results( $query ) {
		$this->queries[] = $query;
		$rows = $this->matching( $query );
		if ( preg_match( '/LIMIT (\d+) OFFSET (\d+)/', $query, $matches ) ) { $rows = array_slice( $rows, (int) $matches[2], (int) $matches[1] ); }
		return array_map( static fn( $row ) => clone $row, $rows );
	}

	private function matching( string $query ): array {
		if ( false !== strpos( $query, '1=0' ) ) { return array(); }
		$document = null;
		if ( preg_match( "/JSON_CONTAINS\\(related_sessions.documents_modified, '(\\d+)'\\)/", $query, $matches ) ) { $document = (string) $matches[1]; }
		preg_match( "/session_id = '([^']+)'/", $query, $session_match );
		preg_match( "/status = '([^']+)'/", $query, $status_match );
		return array_values( array_filter( $this->observations, function ( $observation ) use ( $document, $session_match, $status_match ) {
			if ( isset( $session_match[1] ) && $observation->session_id !== $session_match[1] ) { return false; }
			if ( isset( $status_match[1] ) && $observation->status !== $status_match[1] ) { return false; }
			if ( null === $document ) { return true; }
			foreach ( $this->sessions as $session ) {
				if ( $session->session_id === $observation->session_id && in_array( $document, array_map( 'strval', json_decode( $session->documents_modified, true ) ?: array() ), true ) ) { return true; }
			}
			return false;
		} ) );
	}
}
