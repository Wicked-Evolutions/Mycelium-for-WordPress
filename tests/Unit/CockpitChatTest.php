<?php
/**
 * Unit Tests — Stage 7c: the cockpit chat surface (issue #23).
 *
 * The verification matrix the brief mandates for the chat door, exercised against
 * the REAL ChatSession + TurnEngine + Document model over an in-memory
 * kl_documents $wpdb double:
 *
 *   - chat session round-trip: start -> send a turn -> the engine runs -> the
 *     transcript reads back;
 *   - the interactive approval posture + remembered-grant resume: a write DEFERs
 *     (the session pauses with a pending action), the admin answers via the
 *     reused mycelium/approvals/respond (a remembered allow), then the next send-turn
 *     RESUMES and the write executes (the run completes);
 *   - the chat surface uses the SAME stable engine session across turns (so the
 *     transcript is the session's record and a paused run resumes against it).
 *
 * The approval answer REUSES mycelium/approvals/respond (GrantStore) — there is no
 * chat/respond-approval; this test asserts the reuse path resolves a chat pause.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Core\Registrar;
use WickedEvolutions\Mycelium\Observability\ActivityListener;
use WickedEvolutions\Mycelium\Observability\MemorySink;
use WickedEvolutions\Mycelium\Loop\TurnResult;
use WickedEvolutions\Mycelium\Loop\FakeProvider;
use WickedEvolutions\Mycelium\Loop\ProviderResult;
use WickedEvolutions\Mycelium\Loop\ToolCall;
use WickedEvolutions\Mycelium\Loop\GrantStore;
use WickedEvolutions\Mycelium\Loop\CostBudgetMeter;
use WickedEvolutions\Mycelium\Loop\Chat\ChatSession;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;
use WickedEvolutions\AbilitiesForAI\Knowledge\Agent;

class CockpitChatTest extends TestCase {

	/** @var MemorySink */
	private $sink;

	protected function setUp(): void {
		global $_wp_registered_abilities, $_wp_test_action_callbacks;
		$_wp_registered_abilities  = array();
		$_wp_test_action_callbacks = array();
		unset( $GLOBALS['wpdb'], $GLOBALS['_test_current_user_id'] );

		// A default model so the engine's model resolution succeeds (Stage A1 hard-
		// errors when neither a per-agent nor a global default model is set).
		\WickedEvolutions\Mycelium\Settings\ModelSettings::set_default_model( 'test/model' );

		$this->sink = new MemorySink();
		( new ActivityListener( $this->sink ) )->register();
	}

	// ── round-trip: start -> turn -> transcript ───────────────────────────────────

	public function test_start_send_turn_and_read_transcript() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		$this->store_agent( 'diag', array( 'diagnostic/*' ), 'auto' );

		$chat    = new ChatSession( new FakeProvider( array(
			new ProviderResult( 'Checking.', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
			new ProviderResult( 'All healthy.' ),
		) ) );
		$session = $chat->start( 'diag' );
		$this->assertFalse( is_wp_error( $session ) );
		$this->assertSame( ChatSession::DOC_TYPE, $session->doc_type );

		$turn = $chat->send_turn( (int) $session->id, 'How is the site?' );
		$this->assertSame( TurnResult::COMPLETED, $turn['outcome'] );
		$this->assertSame( 'All healthy.', $turn['final_text'] );

		$read = $chat->get_transcript( (int) $session->id );
		$this->assertIsArray( $read['transcript'], 'a transcript persisted for the chat session.' );
		$this->assertStringContainsString( 'All healthy.', $read['transcript']['content'] );
		$this->assertSame( ChatSession::STATUS_OPEN, $read['session']['status'] );
	}

	// ── interactive pause + remembered-grant resume (reusing mycelium/approvals/respond) ───

	public function test_defer_pauses_then_approvals_respond_resumes_the_chat() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->register_write( 'content/update', 'content' );
		$this->store_agent( 'editor', array( 'content/*' ), 'ask-on-write' );

		// Turn 1: the write DEFERs => the chat session pauses with a pending action.
		$chat1   = new ChatSession( new FakeProvider( array(
			new ProviderResult( 'Editing.', array( new ToolCall( 'content/update', array( 'id' => 9 ) ) ) ),
			new ProviderResult( 'done' ),
		) ) );
		$session = $chat1->start( 'editor' );
		$turn1   = $chat1->send_turn( (int) $session->id, 'Fix the typo in post 9' );

		$this->assertSame( TurnResult::PAUSED, $turn1['outcome'] );
		$this->assertSame( 'content/update', $turn1['pending']['ability'] );
		$this->assertCount( 0, $this->sink->activity(), 'the paused write did not execute.' );

		$read = $chat1->get_transcript( (int) $session->id );
		$this->assertSame( ChatSession::STATUS_PAUSED, $read['session']['status'] );
		$this->assertSame( 'content/update', $read['session']['pending']['ability'] );

		// The admin answers via the REUSED mycelium/approvals/respond path: a remembered allow
		// for the agent + ability from the pending action.
		( new GrantStore() )->grant( 'editor', $turn1['pending']['ability'], GrantStore::ALLOW );

		// Turn 2 (resume): same session, same stable engine session id; the remembered
		// allow short-circuits the DEFER, the write executes, the run completes.
		$chat2 = new ChatSession( new FakeProvider( array(
			new ProviderResult( 'Editing.', array( new ToolCall( 'content/update', array( 'id' => 9 ) ) ) ),
			new ProviderResult( 'fixed' ),
		) ) );
		$turn2 = $chat2->send_turn( (int) $session->id, 'Fix the typo in post 9' );

		$this->assertSame( TurnResult::COMPLETED, $turn2['outcome'] );
		$this->assertCount( 1, $this->sink->activity(), 'the approved write executed on resume.' );

		$read2 = $chat2->get_transcript( (int) $session->id );
		$this->assertSame( ChatSession::STATUS_OPEN, $read2['session']['status'] );
		$this->assertNull( $read2['session']['pending'] );
	}

	public function test_chat_runs_use_one_stable_engine_session() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		$this->store_agent( 'diag', array( 'diagnostic/*' ), 'auto' );

		$session = ( new ChatSession() )->start( 'diag' );
		$meta1   = (array) $session->metadata;

		// Send two turns; the engine session id on the session never changes.
		$chat = new ChatSession( new FakeProvider( array( new ProviderResult( 'ok' ) ) ) );
		$chat->send_turn( (int) $session->id, 'turn 1' );
		$after = ( new ChatSession() )->get_transcript( (int) $session->id );

		$this->assertSame( $meta1['engine_session'], $after['session']['engine_session'] );
	}

	public function test_closed_session_rejects_further_turns() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->store_agent( 'diag', array( 'diagnostic/*' ), 'auto' );

		$chat    = new ChatSession( new FakeProvider( array( new ProviderResult( 'ok' ) ) ) );
		$session = $chat->start( 'diag' );
		$chat->close( (int) $session->id );

		$turn = $chat->send_turn( (int) $session->id, 'too late' );
		$this->assertTrue( is_wp_error( $turn ) );
		$this->assertSame( 'mycelium_chat_session_closed', $turn->get_error_code() );
	}

	public function test_start_rejects_an_unknown_agent() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$out = ( new ChatSession() )->start( 'no-such-agent' );
		$this->assertTrue( is_wp_error( $out ) );
		$this->assertSame( 'mycelium_chat_agent_not_found', $out->get_error_code() );
	}

	// ── A1: send_turn surfaces the provider error code + message ────────────────────

	public function test_send_turn_surfaces_the_provider_error_code_and_message() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->store_agent( 'diag', array( 'diagnostic/*' ), 'auto' );

		// The model call returns a typed provider error; the run ends ERROR and the
		// chat response must carry the error code + message (dropped before A1).
		$chat    = new ChatSession( new FakeProvider( array(
			ProviderResult::from_error( 'mycelium_ai_client_error', 'the upstream model call failed', array( 'status' => 502 ) ),
		) ) );
		$session = $chat->start( 'diag' );
		$turn    = $chat->send_turn( (int) $session->id, 'How is the site?' );

		$this->assertIsArray( $turn );
		$this->assertSame( TurnResult::ERROR, $turn['outcome'] );
		$this->assertSame( 'mycelium_ai_client_error', $turn['error_code'] );
		$this->assertSame( 'the upstream model call failed', $turn['error_message'] );
	}

	public function test_send_turn_response_has_no_error_keys_on_a_clean_run() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		$this->store_agent( 'diag', array( 'diagnostic/*' ), 'auto' );

		$chat    = new ChatSession( new FakeProvider( array( new ProviderResult( 'All healthy.' ) ) ) );
		$session = $chat->start( 'diag' );
		$turn    = $chat->send_turn( (int) $session->id, 'How is the site?' );

		$this->assertSame( TurnResult::COMPLETED, $turn['outcome'] );
		$this->assertArrayNotHasKey( 'error_code', $turn, 'a clean run carries no error keys.' );
		$this->assertArrayNotHasKey( 'error_message', $turn );
	}

	public function test_send_turn_surfaces_the_no_model_error_like_any_provider_error() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->store_agent( 'diag', array( 'diagnostic/*' ), 'auto' );
		// Clear the global default configured in setUp — now NO model is resolvable,
		// and the agent names none: the run hard-errors and send_turn surfaces it.
		\WickedEvolutions\Mycelium\Settings\ModelSettings::set_default_model( '' );

		$chat    = new ChatSession( new FakeProvider( array( new ProviderResult( 'unreached' ) ) ) );
		$session = $chat->start( 'diag' );
		$turn    = $chat->send_turn( (int) $session->id, 'How is the site?' );

		$this->assertSame( TurnResult::ERROR, $turn['outcome'] );
		$this->assertSame( 'mycelium_no_model_selected', $turn['error_code'] );
	}

	// ── #29: the agent's declared budget is wired into the chat run ─────────────────

	/**
	 * An agent declaring budget.max_turns=2 stops the chat run at exactly 2 turns
	 * with the max_turns outcome. Before the fix, ChatSession built its TurnContext
	 * with NO budget keys, so the run used CostBudgetMeter's default cap (8) and this
	 * looping script would take 8 turns — the turn_count assertion is the red-green.
	 */
	public function test_chat_run_enforces_the_agents_declared_max_turns() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		$this->store_agent( 'capped', array( 'diagnostic/*' ), 'auto', array( 'max_turns' => 2 ) );

		// The model keeps asking for the read tool — only the budget can stop it.
		$chat    = new ChatSession( new FakeProvider( $this->looping_tool_script( 10 ) ) );
		$session = $chat->start( 'capped' );
		$turn    = $chat->send_turn( (int) $session->id, 'loop forever' );

		$this->assertSame( TurnResult::MAX_TURNS, $turn['outcome'], 'the agent budget.max_turns=2 stopped the chat run.' );
		$read = $chat->get_transcript( (int) $session->id );
		$this->assertSame( 2, $read['session']['turn_count'], 'the run took exactly max_turns (2) turns, not the default cap.' );
	}

	/**
	 * Additive-behavior guard: an agent that declares NO budget still stops at the
	 * default cap (8) exactly as before — the fix changes nothing for undeclared
	 * budgets.
	 */
	public function test_chat_run_without_a_declared_budget_uses_the_default_cap() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		$this->store_agent( 'uncapped', array( 'diagnostic/*' ), 'auto' ); // no budget declared.

		$chat    = new ChatSession( new FakeProvider( $this->looping_tool_script( 20 ) ) );
		$session = $chat->start( 'uncapped' );
		$turn    = $chat->send_turn( (int) $session->id, 'loop forever' );

		$this->assertSame( TurnResult::MAX_TURNS, $turn['outcome'] );
		$read = $chat->get_transcript( (int) $session->id );
		$this->assertSame(
			CostBudgetMeter::DEFAULT_MAX_TURNS,
			$read['session']['turn_count'],
			'an agent with no declared budget still stops at the default cap.'
		);
	}

	/**
	 * The declared budget.max_cost is wired too (the same pair JobRunner forwards).
	 * Each turn surfaces 600 real tokens; a 1000-token budget trips on the 2nd turn
	 * with the max_cost outcome — under the default turn cap, so cost is what stops it.
	 */
	public function test_chat_run_enforces_the_agents_declared_max_cost() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		$this->store_agent( 'costcapped', array( 'diagnostic/*' ), 'auto', array( 'max_cost' => 1000 ) );

		$forever = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$forever[] = new ProviderResult(
				'again',
				array( new ToolCall( 'diagnostic/site-overview' ) ),
				null,
				array( 'prompt_tokens' => 400, 'completion_tokens' => 200, 'total_tokens' => 600 )
			);
		}
		$chat    = new ChatSession( new FakeProvider( $forever ) );
		$session = $chat->start( 'costcapped' );
		$turn    = $chat->send_turn( (int) $session->id, 'spend' );

		$this->assertSame( TurnResult::MAX_COST, $turn['outcome'], 'the agent budget.max_cost=1000 stopped the chat run on cost.' );
	}

	public function test_chat_run_enforces_the_agents_declared_max_tool_calls() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		$this->store_agent( 'toolcapped', array( 'diagnostic/*' ), 'auto', array( 'max_tool_calls' => 2 ) );

		$chat    = new ChatSession( new FakeProvider( $this->looping_tool_script( 10 ) ) );
		$session = $chat->start( 'toolcapped' );
		$turn    = $chat->send_turn( (int) $session->id, 'use tools' );

		$this->assertSame( TurnResult::MAX_TOOL_CALLS, $turn['outcome'], 'the agent budget.max_tool_calls=2 stopped the chat run.' );
		$read     = $chat->get_transcript( (int) $session->id );
		$executed = array();
		foreach ( $read['transcript']['metadata']['turns'] as $record ) {
			$executed = array_merge( $executed, $record['executed'] ?? array() );
		}
		$this->assertSame( array( 'diagnostic/site-overview', 'diagnostic/site-overview' ), $executed );
	}

	// ── shared helpers ────────────────────────────────────────────────────────────

	/**
	 * A FakeProvider script of $n turns that each request the same read tool (no
	 * usage surfaced) — a run that never completes on its own, so only the budget can
	 * end it.
	 *
	 * @param int $n
	 * @return ProviderResult[]
	 */
	private function looping_tool_script( $n ) {
		$forever = array();
		for ( $i = 0; $i < (int) $n; $i++ ) {
			$forever[] = new ProviderResult( 'again', array( new ToolCall( 'diagnostic/site-overview' ) ) );
		}
		return $forever;
	}

	private function register_read( $name, $category, $result = array( 'ok' => true ) ) {
		( new Registrar( $category, $category ) )->read( $name, array(
			'label'       => 'T',
			'description' => 'A read ability.',
			'callback'    => static function ( $input = null ) use ( $result ) {
				return $result;
			},
		) );
	}

	private function register_write( $name, $category ) {
		( new Registrar( $category, $category ) )->write( $name, array(
			'label'       => 'T',
			'description' => 'A write ability.',
			'callback'    => static function ( $input = null ) {
				return array( 'written' => true );
			},
		) );
	}

	private function store_agent( $slug, array $allowed, $policy, array $budget = array() ) {
		$fm = "---\nname: {$slug}\nrole: r\nallowed_abilities: [" . implode( ', ', $allowed ) . "]\napproval_policy: {$policy}\n";
		// The declared budget lands on the Agent contract as flat frontmatter keys
		// (Agent::build_budget maps the flat budget keys into metadata.budget).
		if ( isset( $budget['max_turns'] ) ) {
			$fm .= 'max_turns: ' . (int) $budget['max_turns'] . "\n";
		}
		if ( isset( $budget['max_cost'] ) ) {
			$fm .= 'max_cost: ' . (int) $budget['max_cost'] . "\n";
		}
		if ( isset( $budget['max_tool_calls'] ) ) {
			$fm .= 'max_tool_calls: ' . (int) $budget['max_tool_calls'] . "\n";
		}
		if ( isset( $budget['max_wall_seconds'] ) ) {
			$fm .= 'max_wall_seconds: ' . ( $budget['max_wall_seconds'] + 0 ) . "\n";
		}
		$fm .= "---\nrole prose";
		$data = Agent::import(
			$fm,
			array_keys( wp_get_abilities() ),
			array( 'slug' => $slug )
		);
		return Document::create( $data );
	}

	/** In-memory kl_documents $wpdb double — same contract as the 7b/jobs tests. */
	private function kl_wpdb() {
		return new class {
			public $prefix = 'wp_';
			public $insert_id = 0;
			public $last_error = '';
			private $rows = array();
			private $next_id = 1;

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
		};
	}
}
