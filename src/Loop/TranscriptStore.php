<?php
/**
 * Loop — TranscriptStore: a TurnEngine run persisted as a `transcript` document.
 *
 * Same pattern as skill/agent (issue #17): a doc_type over kl_documents, NO new
 * tables. A transcript records one engine run — its session id, the agent slug,
 * the objective, the per-turn summaries, the final answer/outcome, and linkage
 * ids into kl_activity (the activity rows the kernel listener captured for the
 * abilities the run executed). Round-trip-safe metadata: every field is a plain
 * scalar/array that survives the Document metadata JSON round-trip.
 *
 * The body is a human-readable rendering of the transcript (the objective + a
 * compact turn-by-turn log), so a transcript reads as a document in the cockpit
 * exactly as a skill or agent does.
 *
 * Persistence is OPTIONAL and gated: when the Knowledge Layer Document service is
 * not present (a host before the Arc 2 migration, or unit tests without a DB),
 * persist() is a no-op returning null. The engine never depends on persistence to
 * complete a run — a transcript that cannot be stored is reported in the result,
 * not fatal.
 *
 * Canonical vocabulary (agents-api, Stage C2): the WP_Agent_Conversation_Store.
 * "transcript" is already canonical (Transcript/Session); the DOC_TYPE VALUE
 * `'transcript'` is a stored + slug key (read by mycelium/chat-get-transcript), so
 * it is frozen — the mapping is note-only (NOTE — C2 Vocabulary Symbol Map).
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

use WickedEvolutions\AbilitiesForAI\Knowledge\Document;

defined( 'ABSPATH' ) || exit;

final class TranscriptStore implements TranscriptSink {

	const DOC_TYPE = 'transcript';

	/**
	 * Whether transcripts can be persisted on this host.
	 *
	 * @return bool
	 */
	public function available() {
		return class_exists( Document::class )
			&& isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] );
	}

	/**
	 * Persist a completed run as a transcript document.
	 *
	 * @param array $run {
	 *     @type string   session_id   The run's session id (also the slug stem).
	 *     @type string   agent_slug   The agent that ran.
	 *     @type string   objective    The run objective.
	 *     @type string   outcome      completed | max_turns | provider_unavailable |
	 *                                 error (plus the 7b budget reasons: max_cost).
	 *     @type array[]  turns        Per-turn summaries (from TurnTrace::turns()).
	 *     @type string   final_text   The final assistant text.
	 *     @type int[]    activity_ids kl_activity row ids linked to this run.
	 * }
	 * @return object|null The created Document row, or null when unavailable / on error.
	 */
	public function persist( array $run ) {
		if ( ! $this->available() ) {
			return null;
		}

		$session_id = (string) ( $run['session_id'] ?? '' );
		$agent_slug = (string) ( $run['agent_slug'] ?? '' );
		$objective  = (string) ( $run['objective'] ?? '' );
		$slug       = $this->slug_for( $session_id, $agent_slug );

		$metadata = array(
			'session_id'   => $session_id,
			'agent_slug'   => $agent_slug,
			'objective'    => $objective,
			'outcome'      => (string) ( $run['outcome'] ?? '' ),
			'turn_count'   => count( $run['turns'] ?? array() ),
			'turns'        => array_values( $run['turns'] ?? array() ),
			// Linkage ids into kl_activity (the inside-door rows the listener wrote
			// for the abilities this run executed). Bare ints — round-trip safe.
			'activity_ids' => array_values( array_map( 'intval', $run['activity_ids'] ?? array() ) ),
		);
		if ( isset( $run['principals'] ) && is_array( $run['principals'] ) ) {
			$metadata['principals'] = array(
				'member_user_id'    => (int) ( $run['principals']['member_user_id'] ?? 0 ),
				'ai_sender_user_id' => (int) ( $run['principals']['ai_sender_user_id'] ?? 0 ),
				'self_data_only'    => ! empty( $run['principals']['self_data_only'] ),
			);
		}

		$data = array(
			'doc_type' => self::DOC_TYPE,
			'slug'     => $slug,
			'title'    => $this->title_for( $agent_slug, $objective ),
			'excerpt'  => $this->excerpt_for( $objective ),
			'content'  => $this->render_body( $run ),
			'status'   => 'active',
			'source'   => 'ai',
			'metadata' => $metadata,
		);

		// UPSERT on the stable per-session slug. The slug is deliberately stable
		// (one transcript document per engine session — mycelium/chat-get-transcript reads
		// by it), but Document::create rejects duplicate slugs — so from the
		// SECOND run of a session onward, create failed and the run's transcript
		// was silently dropped (transcript_id: null). Found live on the A2 run:
		// session 25's completed maiden turn persisted nothing. A later run now
		// updates the same document (a revision snapshots the prior state).
		$existing = Document::find_by_slug( self::DOC_TYPE, $slug );
		if ( is_object( $existing ) && isset( $existing->id ) ) {
			$result = Document::update(
				(int) $existing->id,
				array(
					'title'          => $data['title'],
					'excerpt'        => $data['excerpt'],
					'content'        => $data['content'],
					'status'         => 'active',
					'metadata'       => $metadata,
					'change_summary' => 'Run persisted: ' . ( '' !== $metadata['outcome'] ? $metadata['outcome'] : 'unknown' ) . ' (' . $metadata['turn_count'] . ' turns)',
				)
			);
		} else {
			$result = Document::create( $data );
		}

		return ( is_object( $result ) && ! is_wp_error( $result ) ) ? $result : null;
	}

	/**
	 * Build a unique, stable slug for the run.
	 *
	 * @param string $session_id
	 * @param string $agent_slug
	 * @return string
	 */
	private function slug_for( $session_id, $agent_slug ) {
		$stem = 'transcript-' . ( '' !== $agent_slug ? $agent_slug . '-' : '' ) . $session_id;
		return function_exists( 'sanitize_title' ) ? sanitize_title( $stem ) : strtolower( $stem );
	}

	/**
	 * @param string $agent_slug
	 * @param string $objective
	 * @return string
	 */
	private function title_for( $agent_slug, $objective ) {
		$obj = $this->excerpt_for( $objective );
		$who = '' !== $agent_slug ? $agent_slug : 'agent';
		return trim( $who . ' — ' . $obj );
	}

	/**
	 * @param string $objective
	 * @return string
	 */
	private function excerpt_for( $objective ) {
		$objective = trim( (string) $objective );
		if ( strlen( $objective ) <= 120 ) {
			return $objective;
		}
		return rtrim( substr( $objective, 0, 117 ) ) . '…';
	}

	/**
	 * Render the human-readable transcript body.
	 *
	 * @param array $run
	 * @return string
	 */
	private function render_body( array $run ) {
		$lines   = array();
		$lines[] = '# Transcript';
		$lines[] = '';
		$lines[] = '- Agent: ' . (string) ( $run['agent_slug'] ?? '' );
		$lines[] = '- Objective: ' . (string) ( $run['objective'] ?? '' );
		$lines[] = '- Outcome: ' . (string) ( $run['outcome'] ?? '' );
		$lines[] = '';

		foreach ( (array) ( $run['turns'] ?? array() ) as $turn ) {
			$n         = (int) ( $turn['turn'] ?? 0 );
			$lines[]   = '## Turn ' . $n;
			$requested = implode( ', ', (array) ( $turn['requested'] ?? array() ) );
			$executed  = implode( ', ', (array) ( $turn['executed'] ?? array() ) );
			if ( '' !== ( $turn['text'] ?? '' ) ) {
				$lines[] = (string) $turn['text'];
			}
			if ( '' !== $requested ) {
				$lines[] = '- requested: ' . $requested;
			}
			if ( '' !== $executed ) {
				$lines[] = '- executed: ' . $executed;
			}
			foreach ( (array) ( $turn['denials'] ?? array() ) as $denial ) {
				$lines[] = '- denied: ' . (string) ( $denial['ability'] ?? '' )
					. ' (' . (string) ( $denial['reason'] ?? '' ) . ')';
			}
			$lines[] = '';
		}

		if ( '' !== ( $run['final_text'] ?? '' ) ) {
			$lines[] = '## Final';
			$lines[] = (string) $run['final_text'];
		}

		return implode( "\n", $lines ) . "\n";
	}
}
