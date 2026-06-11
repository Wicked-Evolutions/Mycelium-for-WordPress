<?php
/**
 * Loop\Jobs — SeamDelivery: the guarded non-Knowledge delivery targets (Stage 7c).
 *
 * The SEAM the brief asks for: deliver a job result to a FluentSMTP email, a
 * FluentCRM contact note, or an external webhook — WITHOUT hard-depending on
 * Fluent (or any HTTP target) being present. Each target guards on the dependency
 * it needs (class/function existence) and reports a typed gap when absent, so an
 * unconfigured/absent target NEVER fatals a run — the run already completed and
 * its transcript persisted; delivery is a best-effort downstream step.
 *
 * ── Dependency guards (FLAGGED — these are seams, not finished integrations) ──
 *   email     — sent via wp_mail() (WordPress core; FluentSMTP, when active,
 *               transparently routes wp_mail through its mailer — no Fluent API is
 *               called directly, so there is no Fluent dependency to guard beyond
 *               wp_mail() existing). Guard: function_exists('wp_mail').
 *   crm-note  — a FluentCRM contact note. Guard: the FluentCRM API entry
 *               (function_exists('FluentCrmApi') AND the contact subscriber API is
 *               reachable). When FluentCRM is absent the target reports the gap.
 *               The exact note-write call is left as a documented seam (FLAGGED):
 *               wiring it touches FluentCRM's contact/subscriber model, which is
 *               its own integration lane — 7c proves the guard + the gap report,
 *               not the live note write.
 *   webhook   — an HTTP POST of the result envelope via wp_remote_post() (WordPress
 *               core HTTP API). Guard: function_exists('wp_remote_post') AND a
 *               non-empty target url. This one is fully wired (core HTTP, no vendor).
 *
 * The JobRunner instantiates one SeamDelivery per non-knowledge target and selects
 * it by target(); a host can register additional JobDelivery implementations for
 * other destinations (Telegram, Slack, etc.) without touching this class.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop\Jobs
 */

namespace WickedEvolutions\Mycelium\Loop\Jobs;

use WickedEvolutions\Mycelium\Loop\TurnResult;

defined( 'ABSPATH' ) || exit;

final class SeamDelivery implements JobDelivery {

	const TARGET_EMAIL    = 'email';
	const TARGET_CRM_NOTE = 'crm-note';
	const TARGET_WEBHOOK  = 'webhook';

	/** @var string The target this instance handles. */
	private $target;

	/**
	 * @param string $target One of TARGET_EMAIL | TARGET_CRM_NOTE | TARGET_WEBHOOK.
	 */
	public function __construct( $target ) {
		$this->target = (string) $target;
	}

	/** @return string */
	public function target() {
		return $this->target;
	}

	/**
	 * Whether the dependency this target needs is present on the host.
	 *
	 * @return bool
	 */
	public function available() {
		switch ( $this->target ) {
			case self::TARGET_EMAIL:
				return function_exists( 'wp_mail' );
			case self::TARGET_CRM_NOTE:
				// FluentCRM's public API entry. Guarded — absent on non-Fluent sites.
				return function_exists( 'FluentCrmApi' );
			case self::TARGET_WEBHOOK:
				return function_exists( 'wp_remote_post' );
			default:
				return false;
		}
	}

	/**
	 * Deliver the result to the configured seam target.
	 *
	 * @param array      $job
	 * @param TurnResult $result
	 * @return array|\WP_Error
	 */
	public function deliver( array $job, TurnResult $result ) {
		if ( ! $this->available() ) {
			return new \WP_Error(
				'mycelium_job_delivery_dependency_absent',
				sprintf(
					/* translators: %s: delivery target. */
					'The "%s" delivery target is not available on this site (its dependency is not active).',
					$this->target
				),
				array( 'target' => $this->target )
			);
		}

		$options = is_array( $job['delivery']['options'] ?? null ) ? $job['delivery']['options'] : array();

		switch ( $this->target ) {
			case self::TARGET_EMAIL:
				return $this->deliver_email( $job, $result, $options );
			case self::TARGET_WEBHOOK:
				return $this->deliver_webhook( $job, $result, $options );
			case self::TARGET_CRM_NOTE:
				return $this->deliver_crm_note( $job, $result, $options );
			default:
				return new \WP_Error( 'mycelium_job_delivery_unknown_target', 'Unknown delivery target.' );
		}
	}

	/**
	 * Email the result via wp_mail() (FluentSMTP routes this when active).
	 *
	 * @param array      $job
	 * @param TurnResult $result
	 * @param array      $options { to: string }
	 * @return array|\WP_Error
	 */
	private function deliver_email( array $job, TurnResult $result, array $options ) {
		$to = trim( (string) ( $options['to'] ?? '' ) );
		if ( '' === $to || ( function_exists( 'is_email' ) && ! is_email( $to ) ) ) {
			return new \WP_Error( 'mycelium_job_delivery_no_recipient', 'The email delivery target needs a valid `to` address in delivery.options.' );
		}
		$subject = $this->subject_for( $job, $result );
		$body    = $this->plain_summary( $job, $result );
		$sent    = wp_mail( $to, $subject, $body );
		return array(
			'target' => self::TARGET_EMAIL,
			'to'     => $to,
			'sent'   => (bool) $sent,
		);
	}

	/**
	 * POST the result envelope to a webhook url via the core HTTP API.
	 *
	 * @param array      $job
	 * @param TurnResult $result
	 * @param array      $options { url: string }
	 * @return array|\WP_Error
	 */
	private function deliver_webhook( array $job, TurnResult $result, array $options ) {
		$url = trim( (string) ( $options['url'] ?? '' ) );
		if ( '' === $url || ( function_exists( 'wp_http_validate_url' ) && ! wp_http_validate_url( $url ) ) ) {
			return new \WP_Error( 'mycelium_job_delivery_no_url', 'The webhook delivery target needs a valid `url` in delivery.options.' );
		}
		$payload  = array(
			'job_slug'   => (string) ( $job['slug'] ?? '' ),
			'agent_slug' => (string) ( $job['agent_slug'] ?? '' ),
			'objective'  => (string) ( $job['objective'] ?? '' ),
			'outcome'    => (string) $result->outcome,
			'final_text' => (string) $result->final_text,
			'session_id' => (string) $result->session_id,
			'executed'   => array_values( array_map( 'strval', $result->executed ) ),
		);
		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( $payload ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = function_exists( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $response ) : 0;
		return array(
			'target'        => self::TARGET_WEBHOOK,
			'url'           => $url,
			'response_code' => $code,
		);
	}

	/**
	 * FluentCRM contact note — SEAM (FLAGGED). The guard proves FluentCRM is present;
	 * the live note write touches FluentCRM's contact/subscriber model and is its own
	 * integration lane. 7c reports the seam is reachable (or the gap when not) rather
	 * than writing into FluentCRM's tables from here.
	 *
	 * @param array      $job
	 * @param TurnResult $result
	 * @param array      $options { contact_email?: string }
	 * @return array|\WP_Error
	 */
	private function deliver_crm_note( array $job, TurnResult $result, array $options ) {
		// available() already confirmed FluentCrmApi() exists. The note write itself
		// is a deliberately-unwired seam (see the class docblock): return a typed
		// "seam reachable, write not wired" record so the gap is visible, never a
		// silent success.
		return array(
			'target'  => self::TARGET_CRM_NOTE,
			'wired'   => false,
			'message' => 'FluentCRM is active; the contact-note write is a flagged delivery seam not wired in Stage 7c.',
		);
	}

	/**
	 * @param array      $job
	 * @param TurnResult $result
	 * @return string
	 */
	private function subject_for( array $job, TurnResult $result ) {
		$agent = (string) ( $job['agent_slug'] ?? 'agent' );
		return 'Mycelium job result: ' . $agent . ' (' . (string) $result->outcome . ')';
	}

	/**
	 * @param array      $job
	 * @param TurnResult $result
	 * @return string
	 */
	private function plain_summary( array $job, TurnResult $result ) {
		$lines   = array();
		$lines[] = 'Agent: ' . (string) ( $job['agent_slug'] ?? '' );
		$lines[] = 'Objective: ' . (string) ( $job['objective'] ?? '' );
		$lines[] = 'Outcome: ' . (string) $result->outcome;
		$lines[] = '';
		$lines[] = (string) $result->final_text;
		return implode( "\n", $lines );
	}
}
