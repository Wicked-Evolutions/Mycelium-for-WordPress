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
 *   webhook   — a DNS-pinned HTTP POST of the result envelope via
 *               wp_safe_remote_post() (WordPress core HTTP API). Guard:
 *               function_exists('wp_safe_remote_post'), the cURL transport needed
 *               for CURLOPT_RESOLVE, and a non-empty public target URL. This one is
 *               fully wired (core HTTP, no vendor).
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

/*
 * Not `final`: `resolve_host_ips()` is a deliberately-overridable protected seam
 * (the SSRF guard's DNS step), so a host — or a test — can supply resolution
 * without touching the guard logic. The class composes by design (the JobRunner
 * registers JobDelivery implementations); the SSRF guard stays one place.
 */
class SeamDelivery implements JobDelivery {

	const TARGET_EMAIL    = 'email';
	const TARGET_CRM_NOTE = 'crm-note';
	const TARGET_WEBHOOK  = 'webhook';

	/** Maximum response bytes retained for status-only webhook delivery. */
	private const WEBHOOK_RESPONSE_LIMIT_BYTES = 1024;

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
				return function_exists( 'wp_safe_remote_post' );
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

		$prepared = $this->prepare_pinned_webhook( $url );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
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
		$this->register_pinned_webhook_hooks( $prepared );
		try {
			$response = wp_safe_remote_post(
				$prepared['url'],
				array(
					'timeout'             => 15,
					'redirection'         => 0,
					'reject_unsafe_urls'  => true,
					'limit_response_size' => self::WEBHOOK_RESPONSE_LIMIT_BYTES,
					'headers'             => array( 'Content-Type' => 'application/json' ),
					'body'                => wp_json_encode( $payload ),
				)
			);
			if ( ! $prepared['hook_state']->transport_forced || ! $prepared['hook_state']->pin_applied ) {
				$response = new \WP_Error( 'http_request_failed', 'Secure webhook delivery did not use the pinned Requests cURL transport.' );
			}
		} catch ( \Throwable $error ) {
			$response = new \WP_Error( 'http_request_failed', 'Secure webhook transport failed: ' . $error->getMessage() );
		} finally {
			$this->unregister_pinned_webhook_hooks( $prepared );
		}
		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'mycelium_job_delivery_http_failed',
				'The webhook request failed: ' . $response->get_error_message(),
				array(
					'url'        => $url,
					'cause_code' => $response->get_error_code(),
				)
			);
		}
		$code = function_exists( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $response ) : 0;
		if ( $code < 200 || $code >= 300 ) {
			return new \WP_Error(
				'mycelium_job_delivery_http_failed',
				'The webhook endpoint returned an unsuccessful HTTP status.',
				array(
					'url'    => $url,
					'status' => $code,
				)
			);
		}
		return array(
			'target'        => self::TARGET_WEBHOOK,
			'url'           => $url,
			'response_code' => $code,
		);
	}

	/**
	 * Validate and DNS-pin a webhook target for one WordPress HTTP API request.
	 *
	 * Steps, conservative throughout (a blocked outcome wins):
	 *   1. Parse the host from the URL. A URL with no parseable host is blocked.
	 *   2. An IP-LITERAL host is checked directly against the non-public ranges.
	 *   3. A HOSTNAME is resolved (A + AAAA records); EVERY resolved address must be
	 *      public. A host that resolves to nothing — or to even one private address —
	 *      is blocked (a DNS-rebinding / split-horizon target cannot slip through).
	 *
	 * Classification uses the shared explicit global-routability policy, including
	 * CGNAT, multicast, documentation, benchmarking, transition, and IPv6 local
	 * ranges that PHP's FILTER_FLAG_NO_RES_RANGE does not cover consistently.
	 *
	 * @param string $url The webhook target url.
	 * @return array|\WP_Error Prepared request hooks or a fail-closed error.
	 */
	protected function prepare_pinned_webhook( $url ) {
		if (
			! function_exists( 'curl_init' )
			|| ! function_exists( 'curl_setopt' )
			|| ! defined( 'CURLOPT_RESOLVE' )
			|| ! defined( 'CURLOPT_FOLLOWLOCATION' )
			|| ! defined( 'CURLOPT_PROXY' )
			|| ! defined( 'CURLOPT_NOPROXY' )
		) {
			return $this->blocked_target_error( $url, 'secure DNS pinning and proxy suppression require the WordPress cURL transport' );
		}
		if ( $this->request_uses_proxy( $url ) ) {
			return $this->blocked_target_error( $url, 'the configured HTTP proxy would resolve the target outside the pinned transport' );
		}

		$parsed = wp_parse_url( (string) $url );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) || ! in_array( $parsed['scheme'] ?? '', array( 'http', 'https' ), true ) ) {
			return $this->blocked_target_error( $url, 'the url has no resolvable HTTP host' );
		}
		if ( ! $this->curl_transport_is_available( 'https' === $parsed['scheme'] ) ) {
			return $this->blocked_target_error( $url, 'the Requests cURL transport is unavailable or lacks the required capability' );
		}
		$host = (string) $parsed['host'];

		// An IPv6 literal arrives bracketed in a URL host ([::1]) — unwrap it.
		$candidate = ( '[' === substr( $host, 0, 1 ) && ']' === substr( $host, -1 ) )
			? substr( $host, 1, -1 )
			: $host;

		// An IP-literal host: check it directly, no DNS.
		if ( false !== filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
			$ips = array( $candidate );
		} else {
			$ips = $this->resolve_host_ips( $host );
		}

		if ( empty( $ips ) ) {
			return $this->blocked_target_error( $url, 'the host did not resolve to any address' );
		}
		foreach ( $ips as $ip ) {
			if ( ! $this->is_public_ip( $ip ) ) {
				return $this->blocked_target_error( $url, 'the host resolves to a non-public IP address (' . $ip . ')' );
			}
		}

		$port          = isset( $parsed['port'] ) ? (int) $parsed['port'] : ( 'https' === $parsed['scheme'] ? 443 : 80 );
		$resolved_ip   = (string) reset( $ips );
		$curl_ip       = false !== strpos( $resolved_ip, ':' ) ? '[' . $resolved_ip . ']' : $resolved_ip;
		$resolve_entry = $candidate . ':' . $port . ':' . $curl_ip;
		$request_url   = (string) $url;

		$args_filter = static function ( $args, $filtered_url ) use ( $request_url ) {
			if ( $filtered_url !== $request_url ) {
				return $args;
			}
			$args['reject_unsafe_urls']  = true;
			$args['redirection']         = 0;
			$args['limit_response_size'] = self::WEBHOOK_RESPONSE_LIMIT_BYTES;
			return $args;
		};

		$hook_state = (object) array(
			'transport_forced' => false,
			'pin_applied'      => false,
		);
		$requests_action = static function ( &$requests_url, &$headers, &$data, &$type, &$options ) use ( $request_url, $hook_state ) {
			if ( (string) $requests_url !== $request_url ) {
				return;
			}
			$options['transport']         = \WpOrg\Requests\Transport\Curl::class;
			$hook_state->transport_forced = true;
		};

		$curl_action = static function ( $handle, $request_args, $curl_url ) use ( $request_url, $resolve_entry, $hook_state ) {
			if ( $curl_url !== $request_url ) {
				return;
			}
			$pinned       = curl_setopt( $handle, CURLOPT_RESOLVE, array( $resolve_entry ) );
			$no_redirect  = curl_setopt( $handle, CURLOPT_FOLLOWLOCATION, false );
			$no_proxy     = curl_setopt( $handle, CURLOPT_PROXY, '' );
			$bypass_proxy = curl_setopt( $handle, CURLOPT_NOPROXY, '*' );
			if ( ! $pinned || ! $no_redirect || ! $no_proxy || ! $bypass_proxy ) {
				throw new \RuntimeException( 'The cURL transport could not apply the required DNS pin and direct-connection controls.' );
			}
			$hook_state->pin_applied = true;
		};

		return array(
			'args_filter'     => $args_filter,
			'requests_action' => $requests_action,
			'curl_action'     => $curl_action,
			'hook_state'      => $hook_state,
			'resolve'         => $resolve_entry,
			'url'             => $request_url,
		);
	}

	/**
	 * Install the request-scoped WordPress HTTP hooks for a prepared webhook.
	 *
	 * @param array $prepared Prepared webhook data.
	 * @return void
	 */
	protected function register_pinned_webhook_hooks( array $prepared ) {
		add_filter( 'http_request_args', $prepared['args_filter'], PHP_INT_MAX, 2 );
		add_action( 'requests-requests.before_request', $prepared['requests_action'], PHP_INT_MAX, 5 );
		add_action( 'http_api_curl', $prepared['curl_action'], PHP_INT_MAX, 3 );
	}

	/**
	 * Remove the exact request-scoped hooks installed for a prepared webhook.
	 *
	 * @param array $prepared Prepared webhook data.
	 * @return void
	 */
	protected function unregister_pinned_webhook_hooks( array $prepared ) {
		remove_filter( 'http_request_args', $prepared['args_filter'], PHP_INT_MAX );
		remove_action( 'requests-requests.before_request', $prepared['requests_action'], PHP_INT_MAX );
		remove_action( 'http_api_curl', $prepared['curl_action'], PHP_INT_MAX );
	}

	/**
	 * Confirm that Requests can construct the required cURL transport.
	 *
	 * @param bool $needs_ssl Whether the target requires SSL support.
	 * @return bool
	 */
	protected function curl_transport_is_available( $needs_ssl ) {
		if (
			! class_exists( '\\WpOrg\\Requests\\Transport\\Curl' )
			|| ( ! class_exists( '\\WpOrg\\Requests\\Capability' ) && ! interface_exists( '\\WpOrg\\Requests\\Capability' ) )
		) {
			return false;
		}
		return true === \WpOrg\Requests\Transport\Curl::test(
			array( \WpOrg\Requests\Capability::SSL => (bool) $needs_ssl )
		);
	}

	/**
	 * Whether WordPress would send this URL through its configured HTTP proxy.
	 *
	 * Proxied requests are blocked because the proxy may perform a fresh DNS lookup,
	 * bypassing CURLOPT_RESOLVE on the WordPress host.
	 *
	 * @param string $url Webhook URL.
	 * @return bool
	 */
	protected function request_uses_proxy( $url ) {
		if ( ! class_exists( '\\WP_HTTP_Proxy' ) ) {
			return false;
		}
		$proxy = new \WP_HTTP_Proxy();
		return $proxy->is_enabled() && $proxy->send_through_proxy( (string) $url );
	}

	/**
	 * Build the public error returned when a webhook cannot be pinned safely.
	 *
	 * @param string $url    Webhook URL.
	 * @param string $reason Blocking reason.
	 * @return \WP_Error
	 */
	private function blocked_target_error( $url, $reason ) {
		return new \WP_Error(
			'mycelium_job_delivery_blocked_target',
			sprintf(
				/* translators: %s: the reason the host was blocked. */
				'The webhook target was blocked before any request: %s. Delivery requires a public address and a DNS-pinned direct cURL transport.',
				$reason
			),
			array( 'url' => (string) $url )
		);
	}

	/**
	 * Whether an IP literal is in the PUBLIC (routable) range — i.e. NOT private,
	 * NOT reserved (which includes loopback and link-local). Works for IPv4 and IPv6.
	 *
	 * @param string $ip
	 * @return bool
	 */
	private function is_public_ip( $ip ) {
		return \WickedEvolutions\Mycelium\Security\GlobalIpAddress::is_global( $ip );
	}

	/**
	 * Resolve a hostname to its IPv4 + IPv6 addresses. A seam: overridable in tests
	 * so the SSRF guard is exercised without real DNS. Returns an empty array when
	 * the host does not resolve (the caller treats that as a block).
	 *
	 * @param string $host
	 * @return string[] Resolved IP literals.
	 */
	protected function resolve_host_ips( $host ) {
		$ips = array();
		if ( function_exists( 'gethostbynamel' ) ) {
			$v4 = gethostbynamel( $host );
			if ( is_array( $v4 ) ) {
				$ips = array_merge( $ips, $v4 );
			}
		}
		if ( function_exists( 'dns_get_record' ) ) {
			$v6 = @dns_get_record( $host, DNS_AAAA );
			if ( is_array( $v6 ) ) {
				foreach ( $v6 as $rec ) {
					if ( ! empty( $rec['ipv6'] ) ) {
						$ips[] = (string) $rec['ipv6'];
					}
				}
			}
		}
		return array_values( array_unique( $ips ) );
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
