<?php
/**
 * Loop — TranscriptSink interface (Stage 7a).
 *
 * The seam for where a completed run's transcript goes. 7a ships ONE
 * implementation — TranscriptStore (a `transcript` doc over kl_documents, no new
 * tables). The engine depends on this interface, not the concrete store, so 7c's
 * job runner / cockpit can persist or stream transcripts differently without
 * touching the engine, and tests can substitute a recording double.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

interface TranscriptSink {

	/**
	 * Whether transcripts can be persisted in this environment.
	 *
	 * @return bool
	 */
	public function available();

	/**
	 * Persist a completed run's transcript.
	 *
	 * @param array $run The run record (session_id, agent_slug, objective,
	 *                   outcome, turns, final_text, activity_ids).
	 * @return object|null The persisted record (with an `id`), or null when
	 *                     unavailable / not persisted.
	 */
	public function persist( array $run );
}
