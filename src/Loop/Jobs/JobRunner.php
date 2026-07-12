<?php
/**
 * Loop\Jobs — JobRunner: the scheduled autonomous run (Stage 7c).
 *
 * The WP-Cron surface of the TurnEngine. On a job's fire it loads the agent, runs
 * the engine under a STRICTER, non-interactive posture, and delivers the result.
 * It COMPOSES the engine — it never reaches around the gates; the agent's scope,
 * the approval gate, and the registry execute path are exactly what an interactive
 * run uses, with one binding difference:
 *
 * ── The Hermes non-interactive posture (binding) ──────────────────────────────
 * A scheduled run has NO HUMAN to answer a pause. So the runner wraps the real
 * PolicyApprovalGate in a NonInteractiveApprovalGate: any DEFER becomes a DENY
 * (deny-and-record), never an indefinite pause. A job whose agent policy would
 * pause a write simply does not perform that write and records why on its
 * transcript. Reads still flow; a remembered ALLOW (pre-approved out of band by an
 * operator via mycelium/approvals-grant) still allows — that is the ONLY way a job performs
 * a write its policy would otherwise pause. This is the brief's "DEFER =
 * deny-and-record, never an indefinite pause."
 *
 * An autonomous run also requires an existing, positive `wp_user_binding`. The
 * runner switches to that user only while TurnEngine executes and always restores
 * the ambient user before delivery. Missing, malformed, zero, or deleted bindings
 * fail closed before the provider is contacted.
 *
 * ── Delivery ──────────────────────────────────────────────────────────────────
 * The result is handed to the JobDelivery for the job's configured target. The
 * Knowledge Layer delivery is always available; the others (email / crm-note /
 * webhook) are guarded seams that report a gap when their dependency is absent —
 * never a fatal. The delivery outcome is recorded; a failed delivery does not undo
 * a completed run.
 *
 * ── Scheduling ────────────────────────────────────────────────────────────────
 * ONE shared cron hook (`mycelium_run_agent_jobs`) fires on each registered
 * interval and runs every enabled job whose interval matches. WP-Cron is
 * interval-based; the runner registers one recurring event per distinct interval a
 * job uses, so adding a daily job and an hourly job schedules two events, each
 * running only the jobs at that cadence. No new tables, no bespoke scheduler.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop\Jobs
 */

namespace WickedEvolutions\Mycelium\Loop\Jobs;

use WickedEvolutions\Mycelium\Loop\TurnEngine;
use WickedEvolutions\Mycelium\Loop\TurnContext;
use WickedEvolutions\Mycelium\Loop\TurnResult;
use WickedEvolutions\Mycelium\Loop\ProviderSeam;
use WickedEvolutions\Mycelium\Loop\WpAiClientProvider;
use WickedEvolutions\Mycelium\Loop\PolicyApprovalGate;
use WickedEvolutions\Mycelium\Loop\NonInteractiveApprovalGate;
use WickedEvolutions\AbilitiesForAI\Knowledge\Agent;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;

defined( 'ABSPATH' ) || exit;

final class JobRunner {

	/** The shared cron hook that fires the per-interval job sweep. */
	const CRON_HOOK = 'mycelium_run_agent_jobs';

	/** @var ProviderSeam|null Injected provider (tests pass a FakeProvider). */
	private $provider;

	/** @var JobDelivery[] Injected/extra deliveries, keyed by target(). */
	private $deliveries = array();

	/** @var JobExecutionGuard Per-job concurrency lease. */
	private $execution_guard;

	/**
	 * @param ProviderSeam|null $provider   The model provider (default: the live
	 *                                      WpAiClientProvider). Tests inject a fake.
	 * @param JobDelivery[]     $deliveries Optional extra/override deliveries.
	 */
	public function __construct( $provider = null, array $deliveries = array() ) {
		$this->provider = $provider instanceof ProviderSeam ? $provider : null;
		$this->execution_guard = new JobExecutionGuard();
		foreach ( $deliveries as $d ) {
			if ( $d instanceof JobDelivery ) {
				$this->deliveries[ $d->target() ] = $d;
			}
		}
	}

	// ── WP-Cron wiring ─────────────────────────────────────────────────────────

	/**
	 * Register the cron hook callback. Called once at boot (the loader hooks this).
	 *
	 * @return void
	 */
	public function register() {
		if ( function_exists( 'add_action' ) ) {
			add_action( self::CRON_HOOK, array( $this, 'run_due_jobs' ) );
		}
	}

	/**
	 * Ensure a recurring WP-Cron event exists for each interval an enabled job uses.
	 * Idempotent: a interval already scheduled is left alone.
	 *
	 * @return void|\WP_Error
	 */
	public function sync_schedule() {
		if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_event' ) ) {
			return;
		}
		$jobs = AgentJob::all();
		if ( is_wp_error( $jobs ) ) {
			return $jobs;
		}
		$intervals = array();
		foreach ( $jobs as $job ) {
			if ( ! empty( $job['enabled'] ) ) {
				$intervals[ (string) ( $job['schedule']['interval'] ?? 'daily' ) ] = true;
			}
		}
		foreach ( array_keys( $intervals ) as $interval ) {
			if ( ! wp_next_scheduled( self::CRON_HOOK, array( $interval ) ) ) {
				wp_schedule_event( time(), $interval, self::CRON_HOOK, array( $interval ) );
			}
		}
	}

	/**
	 * The cron callback: run every enabled job at the fired interval.
	 *
	 * @param string $interval The interval this event fires on (hourly/daily/...).
	 * @return array[]|\WP_Error One delivery/outcome record per job run, or an unreadable-store error.
	 */
	public function run_due_jobs( $interval = '' ) {
		$interval = (string) $interval;
		$records  = array();
		$jobs     = AgentJob::all();
		if ( is_wp_error( $jobs ) ) {
			return $jobs;
		}
		foreach ( $jobs as $job ) {
			if ( empty( $job['enabled'] ) ) {
				continue;
			}
			if ( '' !== $interval && (string) ( $job['schedule']['interval'] ?? '' ) !== $interval ) {
				continue;
			}
			$records[] = $this->run_job( $job );
		}
		return $records;
	}

	// ── Run one job (the engine composition) ─────────────────────────────────────

	/**
	 * Run a single job's agent under the non-interactive posture and deliver.
	 *
	 * @param array $job The agent-job metadata (from AgentJob::all() / find()).
	 * @return array { job_slug, outcome, delivery } — a record of what happened.
	 */
	public function run_job( array $job ) {
		$lease = $this->execution_guard->acquire( $job );
		if ( null === $lease ) {
			return array(
				'job_slug' => (string) ( $job['slug'] ?? '' ),
				'outcome'  => 'already_running',
				'delivery' => null,
			);
		}

		try {
			return $this->run_locked_job( $job );
		} finally {
			$this->execution_guard->release( $lease );
		}
	}

	/**
	 * Execute and deliver one job after its per-job lease has been acquired.
	 *
	 * @param array $job
	 * @return array
	 */
	private function run_locked_job( array $job ) {
		$agent = $this->load_agent( (string) ( $job['agent_slug'] ?? '' ) );
		if ( null === $agent ) {
			return array(
				'job_slug' => (string) ( $job['slug'] ?? '' ),
				'outcome'  => 'agent_not_found',
				'delivery' => null,
			);
		}

		$execution_user_id = $this->execution_user_id( $agent );
		if ( null === $execution_user_id ) {
			return array(
				'job_slug' => (string) ( $job['slug'] ?? '' ),
				'outcome'  => 'invalid_user_binding',
				'delivery' => null,
			);
		}

		$provider = $this->provider( $agent );
		$budget   = is_array( $job['budget'] ?? null ) ? $job['budget'] : array();

		// The non-interactive posture: wrap the real policy gate so a DEFER becomes a
		// DENY (no human to pause for). Remembered grants + preconditions still apply
		// (they live inside the wrapped PolicyApprovalGate).
		$gate = new NonInteractiveApprovalGate( new PolicyApprovalGate() );

		$ctx = new TurnContext( $provider, array(
			'approval_gate'    => $gate,
			'run_surface'      => 'admin',
			'max_turns'        => $budget['max_turns'] ?? null,
			'max_cost'         => $budget['max_cost'] ?? null,
			'max_tool_calls'   => $budget['max_tool_calls'] ?? null,
			'max_wall_seconds' => $budget['max_wall_seconds'] ?? null,
			'session_key'      => 'job:' . (string) ( $job['slug'] ?? $agent['name'] ?? '' ),
		) );

		$previous_user_id = (int) get_current_user_id();
		try {
			wp_set_current_user( $execution_user_id );
			if ( $execution_user_id !== (int) get_current_user_id() ) {
				return array(
					'job_slug' => (string) ( $job['slug'] ?? '' ),
					'outcome'  => 'invalid_user_binding',
					'delivery' => null,
				);
			}
			$result = ( new TurnEngine() )->run( $agent, (string) ( $job['objective'] ?? '' ), $ctx );
		} finally {
			wp_set_current_user( $previous_user_id );
		}

		$delivery = $this->deliver( $job, $result );

		return array(
			'job_slug' => (string) ( $job['slug'] ?? '' ),
			'outcome'  => (string) $result->outcome,
			'delivery' => $delivery,
		);
	}

	/**
	 * Deliver a finished run to the job's configured target.
	 *
	 * @param array      $job
	 * @param TurnResult $result
	 * @return array|\WP_Error
	 */
	public function deliver( array $job, TurnResult $result ) {
		$target   = (string) ( $job['delivery']['target'] ?? 'knowledge' );
		$delivery = $this->delivery_for( $target );
		if ( ! $delivery instanceof JobDelivery ) {
			return new \WP_Error( 'mycelium_job_delivery_unknown', 'No delivery is registered for target: ' . $target );
		}
		return $delivery->deliver( $job, $result );
	}

	// ── helpers ──────────────────────────────────────────────────────────────────

	/**
	 * Load a stored agent's metadata array by slug, ready for TurnEngine::run().
	 *
	 * @param string $agent_slug
	 * @return array|null
	 */
	private function load_agent( $agent_slug ) {
		if ( '' === (string) $agent_slug || ! class_exists( Document::class ) || ! isset( $GLOBALS['wpdb'] ) ) {
			return null;
		}
		$doc = Document::find_by_slug( Agent::DOC_TYPE, (string) $agent_slug );
		if ( ! $doc || ! isset( $doc->metadata ) || ! is_array( $doc->metadata ) ) {
			return null;
		}
		return $doc->metadata;
	}

	/**
	 * Resolve the existing WordPress user that owns an autonomous run.
	 *
	 * Scheduled jobs never inherit the cron request's ambient user. The stored
	 * binding must retain the Agent contract's integer shape, be positive, and
	 * still resolve to that exact user before the provider can be contacted.
	 *
	 * @param array $agent Stored agent metadata.
	 * @return int|null
	 */
	private function execution_user_id( array $agent ) {
		if ( ! array_key_exists( 'wp_user_binding', $agent )
			|| ! is_int( $agent['wp_user_binding'] )
			|| $agent['wp_user_binding'] <= 0
			|| ! function_exists( 'get_user_by' )
			|| ! function_exists( 'get_current_user_id' )
			|| ! function_exists( 'wp_set_current_user' ) ) {
			return null;
		}

		$user = get_user_by( 'id', $agent['wp_user_binding'] );
		if ( ! is_object( $user ) || ! isset( $user->ID ) || $agent['wp_user_binding'] !== (int) $user->ID ) {
			return null;
		}

		return $agent['wp_user_binding'];
	}

	/**
	 * The provider to run with — the injected one, or the live WP AI Client.
	 *
	 * @return ProviderSeam
	 */
	private function provider( $agent = null ) {
		if ( $this->provider instanceof ProviderSeam ) {
			return $this->provider;
		}
		// The live provider, wired with the site-level #28 fallback policy, any
		// per-agent override, and the catalog (opt-in, OFF by default — zero
		// behavior when unconfigured).
		return WpAiClientProvider::from_site_settings( 'wp-ai-client', is_array( $agent ) ? $agent : null );
	}

	/**
	 * Resolve the JobDelivery for a target: an injected/override first, then the
	 * built-in Knowledge delivery (default) or a guarded SeamDelivery.
	 *
	 * @param string $target
	 * @return JobDelivery|null
	 */
	private function delivery_for( $target ) {
		$target = (string) $target;
		if ( isset( $this->deliveries[ $target ] ) ) {
			return $this->deliveries[ $target ];
		}
		if ( KnowledgeDelivery::TARGET === $target ) {
			return new KnowledgeDelivery();
		}
		if ( in_array( $target, array( SeamDelivery::TARGET_EMAIL, SeamDelivery::TARGET_CRM_NOTE, SeamDelivery::TARGET_WEBHOOK ), true ) ) {
			return new SeamDelivery( $target );
		}
		return null;
	}
}
