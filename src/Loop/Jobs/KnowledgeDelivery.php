<?php
/**
 * Loop\Jobs — KnowledgeDelivery: the always-available result destination (Stage 7c).
 *
 * The default delivery for an agent job: the finished run's result lands as a
 * Knowledge Layer document (doc_type `job-result`, same kl_documents family —
 * NO new tables). Always available wherever the Knowledge Layer is migrated; on a
 * host before the Arc 2 migration (no Document service / no $wpdb) it reports the
 * gap rather than fatalling (the run still completed; the transcript already
 * persisted independently).
 *
 * The document body is the run's final text plus a compact outcome summary, so a
 * job result reads in the cockpit exactly as any other Knowledge Layer document.
 * The metadata links back to the source agent, the objective, the session id, and
 * the transcript id — the audit trail a scheduled autonomous run owes.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop\Jobs
 */

namespace WickedEvolutions\Mycelium\Loop\Jobs;

use WickedEvolutions\Mycelium\Loop\TurnResult;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;

defined( 'ABSPATH' ) || exit;

final class KnowledgeDelivery implements JobDelivery {

	const TARGET   = 'knowledge';
	const DOC_TYPE = 'job-result';

	/** @return string */
	public function target() {
		return self::TARGET;
	}

	/**
	 * Available wherever the Knowledge Layer is present (the Document service +
	 * a usable $wpdb). Gated exactly like TranscriptStore / GrantStore.
	 *
	 * @return bool
	 */
	public function available() {
		return class_exists( Document::class )
			&& isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] );
	}

	/**
	 * Persist the run result as a `job-result` document.
	 *
	 * @param array      $job
	 * @param TurnResult $result
	 * @return array|\WP_Error
	 */
	public function deliver( array $job, TurnResult $result ) {
		if ( ! $this->available() ) {
			return new \WP_Error(
				'mycelium_job_delivery_unavailable',
				'The Knowledge Layer is not available on this site, so the job result could not be stored.'
			);
		}

		$agent_slug = (string) ( $job['agent_slug'] ?? '' );
		$objective  = (string) ( $job['objective'] ?? '' );
		$job_slug   = (string) ( $job['slug'] ?? $agent_slug );
		$session_id = (string) $result->session_id;
		$slug       = $this->slug_for( $job_slug, $session_id );

		$metadata = array(
			'job_slug'      => $job_slug,
			'agent_slug'    => $agent_slug,
			'objective'     => $objective,
			'outcome'       => (string) $result->outcome,
			'session_id'    => $session_id,
			'transcript_id' => null === $result->transcript_id ? 0 : (int) $result->transcript_id,
			'executed'      => array_values( array_map( 'strval', $result->executed ) ),
			'denial_count'  => count( $result->denials ),
		);

		$data = array(
			'doc_type' => self::DOC_TYPE,
			'slug'     => $slug,
			'title'    => $this->title_for( $agent_slug, $objective ),
			'excerpt'  => $this->excerpt_for( $result ),
			'content'  => $this->render_body( $job, $result ),
			'status'   => 'active',
			'source'   => 'ai',
			'metadata' => $metadata,
		);

		$doc = Document::create( $data );
		if ( $doc instanceof \WP_Error ) {
			return $doc;
		}
		if ( ! is_object( $doc ) ) {
			return new \WP_Error( 'mycelium_job_delivery_failed', 'The job result document could not be created.' );
		}

		return array(
			'target'      => self::TARGET,
			'document_id' => isset( $doc->id ) ? (int) $doc->id : null,
			'slug'        => $slug,
		);
	}

	/**
	 * @param string $job_slug
	 * @param string $session_id
	 * @return string
	 */
	private function slug_for( $job_slug, $session_id ) {
		$stem = 'job-result-' . ( '' !== $job_slug ? $job_slug . '-' : '' ) . $session_id;
		return function_exists( 'sanitize_title' ) ? sanitize_title( $stem ) : strtolower( $stem );
	}

	/**
	 * @param string $agent_slug
	 * @param string $objective
	 * @return string
	 */
	private function title_for( $agent_slug, $objective ) {
		$obj = trim( $objective );
		if ( strlen( $obj ) > 80 ) {
			$obj = rtrim( substr( $obj, 0, 77 ) ) . '…';
		}
		$who = '' !== $agent_slug ? $agent_slug : 'agent';
		return trim( $who . ' job — ' . $obj );
	}

	/**
	 * @param TurnResult $result
	 * @return string
	 */
	private function excerpt_for( TurnResult $result ) {
		$text = trim( (string) $result->final_text );
		if ( '' === $text ) {
			return 'Outcome: ' . (string) $result->outcome;
		}
		return strlen( $text ) <= 120 ? $text : rtrim( substr( $text, 0, 117 ) ) . '…';
	}

	/**
	 * @param array      $job
	 * @param TurnResult $result
	 * @return string
	 */
	private function render_body( array $job, TurnResult $result ) {
		$lines   = array();
		$lines[] = '# Job result';
		$lines[] = '';
		$lines[] = '- Agent: ' . (string) ( $job['agent_slug'] ?? '' );
		$lines[] = '- Objective: ' . (string) ( $job['objective'] ?? '' );
		$lines[] = '- Outcome: ' . (string) $result->outcome;
		$lines[] = '- Executed: ' . ( empty( $result->executed ) ? '(none)' : implode( ', ', $result->executed ) );
		if ( ! empty( $result->denials ) ) {
			$lines[] = '- Denials: ' . count( $result->denials );
		}
		$lines[] = '';
		if ( '' !== trim( (string) $result->final_text ) ) {
			$lines[] = '## Final';
			$lines[] = (string) $result->final_text;
		}
		return implode( "\n", $lines ) . "\n";
	}
}
