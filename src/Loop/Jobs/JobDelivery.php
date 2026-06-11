<?php
/**
 * Loop\Jobs — JobDelivery interface (Stage 7c).
 *
 * The seam a JobRunner hands a finished run's result to. 7c ships ONE always-
 * available implementation (KnowledgeDelivery — the result lands as a Knowledge
 * Layer document, same kl_documents family, no hard dependency) and the SEAM for
 * the others (FluentSMTP email / FluentCRM note / webhook), each guarded by
 * class/function existence so Mycelium never hard-depends on Fluent being active.
 *
 * A delivery takes the job definition (so it knows the configured target + any
 * target options) and the TurnResult (the finished run), and returns a typed
 * record of what it did — or a WP_Error when the configured target is unavailable
 * on this host (e.g. a fluent-crm target on a site without FluentCRM). A delivery
 * MUST NOT fatal on an absent dependency: it reports the gap, the run still
 * completed, and the JobRunner records the delivery outcome on the transcript.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop\Jobs
 */

namespace WickedEvolutions\Mycelium\Loop\Jobs;

use WickedEvolutions\Mycelium\Loop\TurnResult;

defined( 'ABSPATH' ) || exit;

interface JobDelivery {

	/**
	 * The target identifier this delivery handles (e.g. `knowledge`, `email`,
	 * `crm-note`, `webhook`). The JobRunner selects a delivery by matching the
	 * job's `delivery.target` against this.
	 *
	 * @return string
	 */
	public function target();

	/**
	 * Whether this delivery can run on the current host (its dependency is present).
	 *
	 * The Knowledge Layer delivery is always available; a Fluent/webhook delivery
	 * guards on the dependency it needs (class/function existence) so an absent
	 * dependency is reported, never fatal.
	 *
	 * @return bool
	 */
	public function available();

	/**
	 * Deliver a finished run's result to the configured target.
	 *
	 * @param array      $job    The agent-job definition metadata
	 *                           ({ agent_slug, objective, delivery: { target, ... } }).
	 * @param TurnResult $result The finished run.
	 * @return array|\WP_Error A record of the delivery ({ target, ref, ... }) or a
	 *                         typed error when the target is unavailable on this host.
	 */
	public function deliver( array $job, TurnResult $result );
}
