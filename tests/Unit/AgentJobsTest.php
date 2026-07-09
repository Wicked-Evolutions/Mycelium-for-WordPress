<?php
/**
 * Unit Tests — Stage 7c: agent jobs (scheduled autonomous runs) (issue #23).
 *
 * The verification matrix the brief mandates for the jobs surface, exercised
 * against the REAL JobRunner + AgentJob + the REAL Document model over an
 * in-memory kl_documents $wpdb double (round-tripped, not faked):
 *
 *   - job lifecycle: create -> stored -> run-now -> delivered to the Knowledge
 *     Layer -> disable -> not run on a sweep;
 *   - the non-interactive posture PROOF (the Hermes lesson): a job whose agent
 *     policy would DEFER a write is DENIED-and-recorded, NEVER paused — the run
 *     does NOT end PAUSED, the write does NOT execute, the outcome completes;
 *   - a remembered ALLOW (pre-approved out of band) lets the job perform the write
 *     (the only way a non-interactive write proceeds);
 *   - the delivery SEAM: the Knowledge Layer delivery always lands; a webhook
 *     delivery routes through wp_remote_post; an absent Fluent dependency reports
 *     a gap, never a fatal;
 *   - the WP-Cron schedule sync registers one event per enabled-job interval and a
 *     disabled job is skipped on a sweep.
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
use WickedEvolutions\Mycelium\Loop\NonInteractiveApprovalGate;
use WickedEvolutions\Mycelium\Loop\PolicyApprovalGate;
use WickedEvolutions\Mycelium\Loop\Jobs\AgentJob;
use WickedEvolutions\Mycelium\Loop\Jobs\JobRunner;
use WickedEvolutions\Mycelium\Loop\Jobs\KnowledgeDelivery;
use WickedEvolutions\Mycelium\Loop\Jobs\SeamDelivery;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;
use WickedEvolutions\AbilitiesForAI\Knowledge\Agent;

class AgentJobsTest extends TestCase {

	/** @var MemorySink */
	private $sink;

	protected function setUp(): void {
		global $_wp_registered_abilities, $_wp_test_action_callbacks;
		$_wp_registered_abilities  = array();
		$_wp_test_action_callbacks = array();
		unset( $GLOBALS['wpdb'], $GLOBALS['_test_current_user_id'], $GLOBALS['wp_test_cron'], $GLOBALS['wp_test_http'], $GLOBALS['wp_test_http_response'] );

		// A default model so the engine's model resolution succeeds (Stage A1 hard-
		// errors when neither a per-agent nor a global default model is set).
		\WickedEvolutions\Mycelium\Settings\ModelSettings::set_default_model( 'test/model' );

		$this->sink = new MemorySink();
		( new ActivityListener( $this->sink ) )->register();
	}

	// ── the non-interactive posture: DEFER -> DENY (the Hermes lesson) ────────────

	public function test_non_interactive_gate_converts_defer_to_deny() {
		$gate  = new NonInteractiveApprovalGate( new PolicyApprovalGate() );
		$agent = array( 'name' => 'a', 'approval_policy' => 'ask-on-write' );

		// A read still flows.
		$this->assertSame(
			NonInteractiveApprovalGate::ALLOW,
			$gate->decide( new ToolCall( 'content/get' ), $this->annot( 'read' ), $agent )
		);
		// A write that would DEFER interactively is DENIED non-interactively.
		$decision = $gate->decide( new ToolCall( 'content/update' ), $this->annot( 'write' ), $agent );
		$this->assertSame( NonInteractiveApprovalGate::DENY, $decision, 'a DEFER must become a DENY — no human to pause for.' );
		$this->assertSame( 'non_interactive_denied', $gate->last_reason()['reason'] );
	}

	public function test_non_interactive_gate_never_returns_defer_under_any_policy() {
		// The binding property: across EVERY policy x op, the non-interactive gate
		// NEVER returns DEFER. A scheduled run cannot pause.
		foreach ( array( 'auto', 'ask-on-write', 'ask-on-destructive', 'read-only' ) as $policy ) {
			$gate  = new NonInteractiveApprovalGate( new PolicyApprovalGate() );
			$agent = array( 'name' => 'a', 'approval_policy' => $policy );
			foreach ( array( 'read', 'write', 'delete' ) as $op ) {
				$decision = $gate->decide( new ToolCall( 'cat/' . $op ), $this->annot( $op ), $agent );
				$this->assertNotSame( NonInteractiveApprovalGate::DEFER, $decision, "policy={$policy} op={$op} must never DEFER" );
			}
		}
	}

	public function test_job_with_a_deferring_write_denies_and_records_never_pauses() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->register_write( 'content/update', 'content' );

		// A stored agent + a job for it; the agent policy would DEFER a write.
		$this->store_agent( 'editor', array( 'content/*' ), 'ask-on-write' );
		$job = AgentJob::create( array(
			'agent_slug' => 'editor',
			'objective'  => 'Tidy post 9',
			'interval'   => 'daily',
			'target'     => 'knowledge',
		) );
		$this->assertFalse( is_wp_error( $job ) );

		// The model wants to write; the job runs non-interactively => the write is
		// denied-and-recorded, the run does NOT pause, it completes.
		$provider = new FakeProvider( array(
			new ProviderResult( 'Editing.', array( new ToolCall( 'content/update', array( 'id' => 9 ) ) ) ),
			new ProviderResult( 'Could not write; recorded.' ),
		) );
		$runner = new JobRunner( $provider );
		$record = $runner->run_job( $this->job_meta( (int) $job->id ) );

		$this->assertNotSame( TurnResult::PAUSED, $record['outcome'], 'a job must never pause.' );
		$this->assertSame( TurnResult::COMPLETED, $record['outcome'] );
		$this->assertCount( 0, $this->sink->activity(), 'the deferred write did not execute in the job.' );
	}

	public function test_job_performs_a_write_only_with_a_remembered_allow() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->register_write( 'content/update', 'content' );
		$this->store_agent( 'editor', array( 'content/*' ), 'ask-on-write' );

		// Operator pre-approves the write OUT of band — a remembered allow.
		( new GrantStore() )->grant( 'editor', 'content/update', GrantStore::ALLOW );

		$job = AgentJob::create( array( 'agent_slug' => 'editor', 'objective' => 'Tidy post 9' ) );
		$provider = new FakeProvider( array(
			new ProviderResult( 'Editing.', array( new ToolCall( 'content/update', array( 'id' => 9 ) ) ) ),
			new ProviderResult( 'Done.' ),
		) );
		$record = ( new JobRunner( $provider ) )->run_job( $this->job_meta( (int) $job->id ) );

		$this->assertSame( TurnResult::COMPLETED, $record['outcome'] );
		$this->assertCount( 1, $this->sink->activity(), 'a pre-approved write runs in the job.' );
	}

	// ── lifecycle + delivery to the Knowledge Layer ───────────────────────────────

	public function test_run_now_delivers_to_the_knowledge_layer() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		$this->store_agent( 'diag', array( 'diagnostic/*' ), 'auto' );

		$job = AgentJob::create( array(
			'agent_slug' => 'diag',
			'objective'  => 'Summarize site health',
			'target'     => 'knowledge',
		) );
		$provider = new FakeProvider( array(
			new ProviderResult( 'Checking.', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
			new ProviderResult( 'All green.' ),
		) );
		$record = ( new JobRunner( $provider ) )->run_job( $this->job_meta( (int) $job->id ) );

		$this->assertSame( TurnResult::COMPLETED, $record['outcome'] );
		$this->assertSame( KnowledgeDelivery::TARGET, $record['delivery']['target'] );
		$this->assertIsInt( $record['delivery']['document_id'] );

		// The job-result document is stored and readable.
		$doc = Document::find( (int) $record['delivery']['document_id'] );
		$this->assertSame( KnowledgeDelivery::DOC_TYPE, $doc->doc_type );
		$this->assertStringContainsString( 'All green.', (string) $doc->content );
	}

	public function test_job_run_forwards_the_declared_max_tool_calls_budget() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		$this->store_agent( 'diag', array( 'diagnostic/*' ), 'auto' );

		$job = AgentJob::create( array(
			'agent_slug'     => 'diag',
			'objective'      => 'Use a bounded number of tools',
			'max_tool_calls' => 2,
		) );
		$this->assertSame( 2, $this->job_meta( (int) $job->id )['budget']['max_tool_calls'] );

		$provider = new FakeProvider( array(
			new ProviderResult( 'again', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
			new ProviderResult( 'again', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
			new ProviderResult( 'again', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
		) );
		$record = ( new JobRunner( $provider ) )->run_job( $this->job_meta( (int) $job->id ) );

		$this->assertSame( TurnResult::MAX_TOOL_CALLS, $record['outcome'] );
	}

	public function test_disabled_job_is_skipped_on_a_cron_sweep() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		$this->store_agent( 'diag', array( 'diagnostic/*' ), 'auto' );

		AgentJob::create( array( 'agent_slug' => 'diag', 'objective' => 'enabled run', 'interval' => 'daily', 'enabled' => true ) );
		AgentJob::create( array( 'agent_slug' => 'diag', 'objective' => 'disabled run', 'interval' => 'daily', 'enabled' => false ) );

		$provider = new FakeProvider( array( new ProviderResult( 'done' ) ) );
		$records  = ( new JobRunner( $provider ) )->run_due_jobs( 'daily' );

		$this->assertCount( 1, $records, 'only the enabled daily job ran.' );
	}

	// ── delivery seam: webhook + absent-dependency gap ────────────────────────────

	public function test_webhook_delivery_posts_via_the_http_api() {
		// A public IP-literal host: no DNS, fully hermetic, and passes the SSRF guard.
		$result   = new TurnResult( array( 'outcome' => 'completed', 'final_text' => 'hi', 'session_id' => 's1' ) );
		$delivery = new SeamDelivery( SeamDelivery::TARGET_WEBHOOK );
		$out      = $delivery->deliver(
			array( 'agent_slug' => 'a', 'objective' => 'o', 'delivery' => array( 'options' => array( 'url' => 'https://93.184.216.34/hook' ) ) ),
			$result
		);
		$this->assertSame( SeamDelivery::TARGET_WEBHOOK, $out['target'] );
		$this->assertSame( 200, $out['response_code'] );
		$this->assertCount( 1, $GLOBALS['wp_test_http'] );
	}

	// ── F2: SSRF guard on the webhook target (issue #24) ───────────────────────────

	/**
	 * Positive control (FAILS on pre-fix code): a loopback target is BLOCKED with a
	 * typed error BEFORE any POST. Pre-fix, wp_http_validate_url() accepted the
	 * format and wp_remote_post() would have been called against 127.0.0.1.
	 *
	 * @dataProvider blocked_hosts
	 */
	public function test_webhook_to_a_private_or_loopback_host_is_blocked_with_no_post( $url, $label ) {
		$result   = new TurnResult( array( 'outcome' => 'completed', 'session_id' => 's1' ) );
		$delivery = new SeamDelivery( SeamDelivery::TARGET_WEBHOOK );
		$out      = $delivery->deliver(
			array( 'agent_slug' => 'a', 'objective' => 'o', 'delivery' => array( 'options' => array( 'url' => $url ) ) ),
			$result
		);
		$this->assertTrue( is_wp_error( $out ), "$label must be a typed error, not a fatal." );
		$this->assertSame( 'mycelium_job_delivery_blocked_target', $out->get_error_code(), $label );
		// The binding assertion: NO request was ever made to the blocked host.
		$this->assertEmpty( $GLOBALS['wp_test_http'] ?? array(), "no POST may reach $label." );
	}

	public static function blocked_hosts(): array {
		return array(
			'loopback IPv4'        => array( 'http://127.0.0.1/hook', '127.0.0.1' ),
			'loopback IPv6'        => array( 'http://[::1]/hook', '::1' ),
			'private 10/8'         => array( 'http://10.0.0.5/hook', '10.0.0.5' ),
			'private 172.16/12'    => array( 'http://172.16.4.4/hook', '172.16.4.4' ),
			'private 192.168/16'   => array( 'http://192.168.1.10/hook', '192.168.1.10' ),
			'link-local metadata'  => array( 'http://169.254.169.254/latest/meta-data/', '169.254.169.254' ),
		);
	}

	/**
	 * A hostname that RESOLVES to a private address is blocked (DNS-rebinding /
	 * split-horizon defence) — resolution is exercised through the protected seam,
	 * so no real DNS is touched. No POST is made.
	 */
	public function test_webhook_hostname_resolving_to_private_ip_is_blocked() {
		$result   = new TurnResult( array( 'outcome' => 'completed', 'session_id' => 's1' ) );
		// A SeamDelivery whose host-resolution returns a private address.
		$delivery = new class( SeamDelivery::TARGET_WEBHOOK ) extends SeamDelivery {
			protected function resolve_host_ips( $host ) {
				return array( '10.1.2.3' );
			}
		};
		$out = $delivery->deliver(
			array( 'agent_slug' => 'a', 'objective' => 'o', 'delivery' => array( 'options' => array( 'url' => 'https://internal.example/hook' ) ) ),
			$result
		);
		$this->assertTrue( is_wp_error( $out ) );
		$this->assertSame( 'mycelium_job_delivery_blocked_target', $out->get_error_code() );
		$this->assertEmpty( $GLOBALS['wp_test_http'] ?? array(), 'no POST may reach a host that resolves private.' );
	}

	/**
	 * A hostname that resolves only to PUBLIC addresses proceeds to the POST —
	 * the guard blocks internal targets, not the legitimate public ones.
	 */
	public function test_webhook_hostname_resolving_to_public_ip_proceeds() {
		$result   = new TurnResult( array( 'outcome' => 'completed', 'final_text' => 'hi', 'session_id' => 's1' ) );
		$delivery = new class( SeamDelivery::TARGET_WEBHOOK ) extends SeamDelivery {
			protected function resolve_host_ips( $host ) {
				return array( '93.184.216.34' );
			}
		};
		$out = $delivery->deliver(
			array( 'agent_slug' => 'a', 'objective' => 'o', 'delivery' => array( 'options' => array( 'url' => 'https://hooks.example.com/x' ) ) ),
			$result
		);
		$this->assertFalse( is_wp_error( $out ), 'a public target proceeds.' );
		$this->assertSame( 200, $out['response_code'] );
		$this->assertCount( 1, $GLOBALS['wp_test_http'], 'the public target was POSTed exactly once.' );
	}

	public function test_email_delivery_needs_a_recipient() {
		$result   = new TurnResult( array( 'outcome' => 'completed', 'session_id' => 's1' ) );
		$delivery = new SeamDelivery( SeamDelivery::TARGET_EMAIL );
		$out      = $delivery->deliver( array( 'delivery' => array( 'options' => array() ) ), $result );
		$this->assertTrue( is_wp_error( $out ), 'a missing recipient is a typed error, not a fatal.' );
	}

	public function test_absent_fluent_dependency_reports_a_gap_not_a_fatal() {
		// FluentCrmApi() is NOT stubbed => crm-note is unavailable; deliver() returns
		// a typed error rather than fatalling.
		$result   = new TurnResult( array( 'outcome' => 'completed', 'session_id' => 's1' ) );
		$delivery = new SeamDelivery( SeamDelivery::TARGET_CRM_NOTE );
		$this->assertFalse( $delivery->available() );
		$out = $delivery->deliver( array(), $result );
		$this->assertTrue( is_wp_error( $out ) );
		$this->assertSame( 'mycelium_job_delivery_dependency_absent', $out->get_error_code() );
	}

	// ── schedule sync ─────────────────────────────────────────────────────────────

	public function test_sync_schedule_registers_one_event_per_enabled_interval() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->store_agent( 'diag', array( 'diagnostic/*' ), 'auto' );

		AgentJob::create( array( 'agent_slug' => 'diag', 'objective' => 'a', 'interval' => 'daily' ) );
		AgentJob::create( array( 'agent_slug' => 'diag', 'objective' => 'b', 'interval' => 'hourly' ) );
		AgentJob::create( array( 'agent_slug' => 'diag', 'objective' => 'c', 'interval' => 'daily' ) ); // same interval — one event.

		( new JobRunner() )->sync_schedule();

		$this->assertNotFalse( wp_next_scheduled( JobRunner::CRON_HOOK, array( 'daily' ) ) );
		$this->assertNotFalse( wp_next_scheduled( JobRunner::CRON_HOOK, array( 'hourly' ) ) );
		$this->assertCount( 2, $GLOBALS['wp_test_cron'], 'one event per distinct interval (two), not per job (three).' );
	}

	// ── shared helpers ────────────────────────────────────────────────────────────

	private function annot( $op ) {
		return array( 'readonly' => 'read' === $op, 'destructive' => 'delete' === $op, 'idempotent' => true, 'permission' => $op );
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

	/** Store an agent document so JobRunner::load_agent() can find it by slug. */
	private function store_agent( $slug, array $allowed, $policy ) {
		$data = Agent::import(
			"---\nname: {$slug}\nrole: r\nallowed_abilities: [" . implode( ', ', $allowed ) . "]\napproval_policy: {$policy}\n---\nrole prose",
			array_keys( wp_get_abilities() ),
			array( 'slug' => $slug )
		);
		return Document::create( $data );
	}

	/** Load a job's metadata array (as the cron path would) for run_job(). */
	private function job_meta( $id ) {
		$doc          = AgentJob::find( (int) $id );
		$meta         = (array) $doc->metadata;
		$meta['id']   = (int) $doc->id;
		$meta['slug'] = (string) $doc->slug;
		return $meta;
	}

	/**
	 * An in-memory kl_documents $wpdb double — same contract as ApprovalBudget7bTest:
	 * the Document model round-trips real create/find/list/update/archive.
	 */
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
