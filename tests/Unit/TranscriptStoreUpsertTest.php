<?php
/**
 * Unit Tests — Loop\TranscriptStore multi-run upsert (Stage A2 finding).
 *
 * The transcript slug is deliberately STABLE per engine session (one transcript
 * document per session; mycelium/chat-get-transcript reads by it) — but persist() called
 * Document::create unconditionally, and create rejects duplicate slugs. So the
 * SECOND run of a session (and every later one) silently dropped its transcript
 * (persist returned a WP_Error the caller discarded -> transcript_id null).
 * Found live on the A2 maiden-turn session (session 25: the completed turn
 * persisted nothing). persist() is now an upsert: same slug -> same document,
 * updated in place with a revision snapshot.
 *
 * The wpdb fake mirrors the ApprovalBudget7bTest kl-store fake (insert/update/
 * get_row incl. find_by_slug), which is what Document runs against in this lane.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Loop\TranscriptStore;

class TranscriptStoreUpsertTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}

	private function run_payload( $outcome, array $turns ) {
		return array(
			'session_id'   => 'ses_upsert_test_1',
			'agent_slug'   => 'upsert-probe',
			'objective'    => 'Prove multi-run persistence.',
			'outcome'      => $outcome,
			'turns'        => $turns,
			'final_text'   => 'done',
			'activity_ids' => array(),
		);
	}

	public function test_second_run_updates_the_same_transcript_document() {
		$store = new TranscriptStore();

		$first = $store->persist( $this->run_payload( 'error', array(
			array( 'turn' => 1, 'error_code' => 'prompt_client_error' ),
		) ) );
		$this->assertIsObject( $first, 'first run persists (create path).' );

		$second = $store->persist( $this->run_payload( 'completed', array(
			array( 'turn' => 1, 'text' => 'model text' ),
			array( 'turn' => 2, 'text' => 'answer' ),
		) ) );

		$this->assertIsObject( $second, 'second run persists instead of silently dropping (the A2 live defect).' );
		$this->assertSame( (int) $first->id, (int) $second->id, 'same stable-slug document is updated, not duplicated.' );

		$meta = is_string( $second->metadata ) ? json_decode( $second->metadata, true ) : (array) $second->metadata;
		$this->assertSame( 'completed', $meta['outcome'], 'the LATEST run outcome is what the document carries.' );
		$this->assertSame( 2, $meta['turn_count'], 'the latest run turns replace the prior run turns.' );
	}

	public function test_different_sessions_get_different_documents() {
		$store = new TranscriptStore();

		$a = $store->persist( $this->run_payload( 'completed', array( array( 'turn' => 1 ) ) ) );

		$other               = $this->run_payload( 'completed', array( array( 'turn' => 1 ) ) );
		$other['session_id'] = 'ses_upsert_test_2';
		$b                   = $store->persist( $other );

		$this->assertIsObject( $a );
		$this->assertIsObject( $b );
		$this->assertNotSame( (int) $a->id, (int) $b->id, 'distinct sessions keep distinct transcript documents.' );
	}

	public function test_member_and_ai_sender_principals_round_trip_in_metadata(): void {
		$payload = $this->run_payload( 'completed', array( array( 'turn' => 1 ) ) );
		$payload['principals'] = array(
			'member_user_id'    => 10,
			'ai_sender_user_id' => 99,
			'self_data_only'    => true,
		);

		$document = ( new TranscriptStore() )->persist( $payload );
		$meta = is_string( $document->metadata ) ? json_decode( $document->metadata, true ) : (array) $document->metadata;

		$this->assertSame( 10, $meta['principals']['member_user_id'] );
		$this->assertSame( 99, $meta['principals']['ai_sender_user_id'] );
		$this->assertTrue( $meta['principals']['self_data_only'] );
	}

	/**
	 * The kl-store wpdb fake (mirrors ApprovalBudget7bTest::kl_wpdb — insert,
	 * update-by-id, get_row for find(id) + find_by_slug).
	 */
	private function kl_wpdb() {
		return new class() {
			public $prefix    = 'wp_';
			public $insert_id = 0;
			public $rows      = array();
			private $next_id  = 100;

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
				if ( preg_match( "/WHERE id = '?(\\d+)'?/", $query, $m ) ) {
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
				return array();
			}

			public function get_var( $query ) {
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
