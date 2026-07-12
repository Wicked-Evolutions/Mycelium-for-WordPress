<?php
/**
 * Loop\Jobs — AgentJob: a scheduled autonomous run, stored as a document (Stage 7c).
 *
 * An agent job is a stored definition that binds an agent to an objective and a
 * schedule, so the agent runs unattended on WP-Cron and delivers its result to a
 * configured destination. Stored under doc_type `agent-job` over the existing
 * kl_documents table — same family as skill / agent / transcript / approval-grant,
 * NO new tables (PRINCIPLES elegant-minimal).
 *
 * ── The agent-job shape (frozen contract) ─────────────────────────────────────
 *   agent_slug   the stored agent that runs (its scope + policy still apply)
 *   objective    the objective the engine pursues each fire
 *   schedule     { interval: string }  — a WP-Cron recurrence name (hourly,
 *                twicedaily, daily, weekly). A cron EXPRESSION is normalized to a
 *                registered interval by the runner; WP-Cron is interval-based, so
 *                the stored schedule is an interval (the brief's "WP-Cron
 *                expression / interval" — the interval is the WP-native unit).
 *   delivery     { target: string, options: object } — where the result lands
 *                (knowledge | email | crm-note | webhook); knowledge is the default
 *                and always available.
	 *   budget       { max_turns?: int, max_cost?: int, max_tool_calls?: int,
	 *                max_wall_seconds?: int|float } — optional per-job override of
	 *                the agent's budget (clamped by CostBudgetMeter the same way).
 *   enabled      bool — a disabled job is stored + scheduled-aware but does not run.
 *
 * Every field is a plain scalar/array that round-trips through the Document
 * metadata JSON column. Persistence is gated exactly like the sibling stores:
 * without the Document service / $wpdb, available() is false and the CRUD methods
 * return null / WP_Error rather than fatalling.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop\Jobs
 */

namespace WickedEvolutions\Mycelium\Loop\Jobs;

use WickedEvolutions\AbilitiesForAI\Knowledge\Document;

defined( 'ABSPATH' ) || exit;

final class AgentJob {

	const DOC_TYPE = 'agent-job';

	/** Recurrence names WP-Cron registers by default + the ones core adds. */
	const INTERVALS = array( 'hourly', 'twicedaily', 'daily', 'weekly' );

	/** Valid delivery targets (knowledge always available; the rest are seams). */
	const TARGETS = array( 'knowledge', 'email', 'crm-note', 'webhook' );

	/** @var array|\WP_Error|null Request-local active-job cache. */
	private static $all_cache = null;

	/** @var string|null Cache only within one active database/table scope. */
	private static $all_cache_scope = null;

	/**
	 * Whether agent-job documents can be read/written on this host.
	 *
	 * @return bool
	 */
	public static function available() {
		return class_exists( Document::class )
			&& isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] );
	}

	/**
	 * Normalize raw input into the stored agent-job metadata shape (conservative
	 * defaults: knowledge delivery, daily interval, enabled true).
	 *
	 * @param array $input
	 * @return array The metadata array.
	 */
	public static function normalize( array $input ) {
		$interval = (string) ( $input['schedule']['interval'] ?? $input['interval'] ?? 'daily' );
		if ( ! in_array( $interval, self::INTERVALS, true ) ) {
			$interval = 'daily';
		}

		$target = (string) ( $input['delivery']['target'] ?? $input['target'] ?? 'knowledge' );
		if ( ! in_array( $target, self::TARGETS, true ) ) {
			$target = 'knowledge';
		}
		$options = is_array( $input['delivery']['options'] ?? null ) ? $input['delivery']['options'] : array();

		$budget = array();
		$src    = is_array( $input['budget'] ?? null ) ? $input['budget'] : $input;
		if ( isset( $src['max_turns'] ) && '' !== (string) $src['max_turns'] && null !== $src['max_turns'] ) {
			$budget['max_turns'] = (int) $src['max_turns'];
		}
		if ( isset( $src['max_cost'] ) && '' !== (string) $src['max_cost'] && null !== $src['max_cost'] ) {
			$budget['max_cost'] = (int) round( (float) $src['max_cost'] );
		}
		if ( isset( $src['max_tool_calls'] ) && '' !== (string) $src['max_tool_calls'] && null !== $src['max_tool_calls'] ) {
			$budget['max_tool_calls'] = (int) $src['max_tool_calls'];
		}
		if ( isset( $src['max_wall_seconds'] ) && '' !== (string) $src['max_wall_seconds'] && null !== $src['max_wall_seconds'] ) {
			$budget['max_wall_seconds'] = $src['max_wall_seconds'] + 0;
		}

		return array(
			'agent_slug' => (string) ( $input['agent_slug'] ?? '' ),
			'objective'  => (string) ( $input['objective'] ?? '' ),
			'schedule'   => array( 'interval' => $interval ),
			'delivery'   => array( 'target' => $target, 'options' => $options ),
			'budget'     => $budget,
			'enabled'    => isset( $input['enabled'] ) ? (bool) $input['enabled'] : true,
		);
	}

	/**
	 * Create a stored agent-job document.
	 *
	 * @param array $input Raw create input (agent_slug, objective, schedule, delivery, budget, enabled).
	 * @return object|\WP_Error The created document, or a typed error.
	 */
	public static function create( array $input ) {
		if ( ! self::available() ) {
			return new \WP_Error( 'mycelium_jobs_unavailable', 'Agent jobs are unavailable on this site (the Knowledge Layer is not migrated).' );
		}
		$meta = self::normalize( $input );
		if ( '' === $meta['agent_slug'] || '' === $meta['objective'] ) {
			return new \WP_Error( 'mycelium_job_invalid', 'An agent job needs both an agent_slug and an objective.' );
		}

		$slug = self::slug_for( $meta['agent_slug'], (string) ( $input['slug'] ?? '' ) );
		$data = array(
			'doc_type' => self::DOC_TYPE,
			'slug'     => $slug,
			'title'    => self::title_for( $meta ),
			'excerpt'  => self::excerpt_for( $meta ),
			'content'  => self::render_body( $meta ),
			'status'   => 'active',
			'source'   => 'operator',
			'metadata' => $meta,
		);
		$doc = Document::create( $data );
		if ( is_object( $doc ) && ! is_wp_error( $doc ) ) {
			self::invalidate_all_cache();
			return $doc;
		}
		return $doc instanceof \WP_Error ? $doc : new \WP_Error( 'mycelium_job_create_failed', 'The agent job could not be created.' );
	}

	/**
	 * Update a stored agent-job document (merges the contract fields).
	 *
	 * @param int   $id
	 * @param array $input
	 * @param int   $expected_version Version read by the caller.
	 * @return object|\WP_Error
	 */
	public static function update( $id, array $input, $expected_version ) {
		if ( ! self::available() ) {
			return new \WP_Error( 'mycelium_jobs_unavailable', 'Agent jobs are unavailable on this site.' );
		}
		$doc = Document::find( (int) $id );
		if ( ! $doc || self::DOC_TYPE !== ( $doc->doc_type ?? '' ) ) {
			return new \WP_Error( 'mycelium_job_not_found', 'Agent job not found.' );
		}
		$current = is_array( $doc->metadata ?? null ) ? $doc->metadata : array();
		// Re-normalize the merge of current + incoming so partial updates keep shape.
		$merged  = self::normalize( self::deep_merge( $current, $input ) );

		$update = array(
			'metadata'       => $merged,
			'title'          => self::title_for( $merged ),
			'excerpt'        => self::excerpt_for( $merged ),
			'content'        => self::render_body( $merged ),
			'change_summary' => 'Updated agent job definition.',
		);
		$res = Document::update( (int) $id, $update, false, (int) $expected_version );
		if ( is_object( $res ) && ! is_wp_error( $res ) ) {
			self::invalidate_all_cache();
			return $res;
		}
		return $res instanceof \WP_Error ? $res : new \WP_Error( 'mycelium_job_update_failed', 'The agent job could not be updated.' );
	}

	/**
	 * Soft-delete an agent-job document (status -> archived).
	 *
	 * @param int $id
	 * @param int $expected_version Version read by the caller.
	 * @return bool|\WP_Error
	 */
	public static function delete( $id, $expected_version ) {
		if ( ! self::available() ) {
			return new \WP_Error( 'mycelium_jobs_unavailable', 'Agent jobs are unavailable on this site.' );
		}
		$res = Document::archive( (int) $id, (int) $expected_version );
		if ( true === $res ) {
			self::invalidate_all_cache();
			return true;
		}
		return $res instanceof \WP_Error ? $res : false;
	}

	/**
	 * Find one job by id (doc_type enforced).
	 *
	 * @param int $id
	 * @return object|null
	 */
	public static function find( $id ) {
		if ( ! self::available() ) {
			return null;
		}
		$doc = Document::find( (int) $id );
		return ( $doc && self::DOC_TYPE === ( $doc->doc_type ?? '' ) ) ? $doc : null;
	}

	/**
	 * List active agent-job documents (decoded metadata included).
	 *
	 * @return array[]|\WP_Error [{ id, slug, agent_slug, objective, schedule, delivery, enabled }], or an unreadable-store error.
	 */
	public static function all() {
		if ( ! self::available() ) {
			return array();
		}
		$wpdb  = $GLOBALS['wpdb'];
		$scope = spl_object_id( $wpdb ) . ':' . Document::table();
		if ( self::$all_cache_scope === $scope && null !== self::$all_cache ) {
			return self::$all_cache;
		}

		$items = Document::read_runtime_documents( array(
			'doc_type' => self::DOC_TYPE,
			'status'   => 'active',
		) );
		if ( is_wp_error( $items ) ) {
			self::$all_cache_scope = $scope;
			return self::$all_cache = new \WP_Error(
				'mycelium_job_store_unreadable',
				'Agent jobs could not be read.',
				array( 'operation' => 'list_jobs' )
			);
		}

		$out = array();
		foreach ( $items as $doc ) {
			if ( ! isset( $doc->metadata ) || ! is_array( $doc->metadata ) ) {
				self::$all_cache_scope = $scope;
				return self::$all_cache = new \WP_Error( 'mycelium_job_store_unreadable', 'Agent jobs could not be read.', array( 'operation' => 'decode_job' ) );
			}
			$meta       = $doc->metadata;
			if ( '' === (string) ( $meta['agent_slug'] ?? '' ) || '' === (string) ( $meta['objective'] ?? '' ) ) {
				self::$all_cache_scope = $scope;
				return self::$all_cache = new \WP_Error( 'mycelium_job_store_unreadable', 'Agent jobs could not be read.', array( 'operation' => 'validate_job' ) );
			}
			$meta['id'] = (int) $doc->id;
			$meta['slug'] = (string) ( $doc->slug ?? '' );
			$out[]      = $meta;
		}
		self::$all_cache      = $out;
		self::$all_cache_scope = $scope;
		return $out;
	}

	/** @return void */
	private static function invalidate_all_cache() {
		self::$all_cache      = null;
		self::$all_cache_scope = null;
	}

	/**
	 * Recursively merge public job settings so a partial nested update does not erase
	 * sibling schedule, delivery, option, or budget values.
	 *
	 * @param array $current
	 * @param array $incoming
	 * @return array
	 */
	private static function deep_merge( array $current, array $incoming ) {
		foreach ( $incoming as $key => $value ) {
			if ( isset( $current[ $key ] )
				&& is_array( $current[ $key ] )
				&& is_array( $value )
				&& ! array_is_list( $current[ $key ] )
				&& ! array_is_list( $value ) ) {
				$current[ $key ] = self::deep_merge( $current[ $key ], $value );
			} else {
				$current[ $key ] = $value;
			}
		}
		return $current;
	}

	/**
	 * @param string $agent_slug
	 * @param string $explicit_slug
	 * @return string
	 */
	private static function slug_for( $agent_slug, $explicit_slug = '' ) {
		$stem = '' !== $explicit_slug
			? 'job-' . $explicit_slug
			// uniqid(more_entropy) + a counter guarantees a distinct slug even for
			// two creates in the same microsecond (microtime alone collided).
			: 'job-' . $agent_slug . '-' . substr( hash( 'xxh128', $agent_slug . uniqid( '', true ) . ( ++self::$seq ) ), 0, 10 );
		return function_exists( 'sanitize_title' ) ? sanitize_title( $stem ) : strtolower( $stem );
	}

	/** @var int Monotonic counter to disambiguate same-tick slug generation. */
	private static $seq = 0;

	/**
	 * @param array $meta
	 * @return string
	 */
	private static function title_for( array $meta ) {
		$obj = trim( (string) $meta['objective'] );
		if ( strlen( $obj ) > 70 ) {
			$obj = rtrim( substr( $obj, 0, 67 ) ) . '…';
		}
		return trim( (string) $meta['agent_slug'] . ' job — ' . $obj );
	}

	/**
	 * @param array $meta
	 * @return string
	 */
	private static function excerpt_for( array $meta ) {
		return sprintf(
			'%s, %s -> %s',
			(string) $meta['schedule']['interval'],
			$meta['enabled'] ? 'enabled' : 'disabled',
			(string) $meta['delivery']['target']
		);
	}

	/**
	 * @param array $meta
	 * @return string
	 */
	private static function render_body( array $meta ) {
		$lines   = array();
		$lines[] = '# Agent job';
		$lines[] = '';
		$lines[] = '- Agent: ' . (string) $meta['agent_slug'];
		$lines[] = '- Objective: ' . (string) $meta['objective'];
		$lines[] = '- Schedule: ' . (string) $meta['schedule']['interval'];
		$lines[] = '- Delivery: ' . (string) $meta['delivery']['target'];
		$lines[] = '- Enabled: ' . ( $meta['enabled'] ? 'yes' : 'no' );
		return implode( "\n", $lines ) . "\n";
	}
}
