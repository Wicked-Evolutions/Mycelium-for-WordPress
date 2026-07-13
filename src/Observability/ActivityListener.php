<?php
/**
 * Passive observability listener — the kernel observability service.
 *
 * Ports the proven passive-listener pattern from Abilities for AI
 * (includes/activity-logger.php + includes/boundary-logger.php, exploration
 * #119 — shipped) as a kernel service. It listens, captures, and hands a plain
 * event array to an injected Sink. Zero per-ability code changes: the listeners
 * sit on the hooks WordPress core (and the MCP Adapter boundary) already fire.
 *
 * Three hooks, all preserved exactly (they are extension contracts):
 *   - wp_before_execute_ability  ( string $ability_name, $input )
 *       Core fires this with the ability NAME STRING, not an instance — so the
 *       category is resolved by a registry lookup on the name, not from the
 *       hook payload.
 *   - wp_after_execute_ability   ( string $ability_name, $input, $result )
 *       Captures status / error code / duration / the signal fields.
 *   - mcp_adapter_boundary_event ( string $event_name, array $tags, ?float $duration_ms )
 *       The MCP Adapter fires this AFTER sanitizing tags to a metadata-only
 *       allowlist. The MCP execution path runs the SAME $ability->execute()
 *       core dispatches (resolved fact from #119: no bypass), so MCP-path
 *       ability executions are already captured by the before/after hooks; this
 *       boundary hook adds the transport-layer events (auth denials, rate
 *       limits) that have no ability execution of their own.
 *
 * F1 binding (issue #7): `compiled` and `replaces` are read from the namespaced
 * meta path — meta['wicked_evolutions']['compiled'|'replaces'] — the location
 * the Mycelium Registrar emits. Never the top-level meta keys the alpha engine
 * used.
 *
 * Scope discipline (issue #6): listeners + the Sink interface, nothing more. No
 * tables, no REST, no UI. The kl_activity table sink arrives with the Knowledge
 * Layer move (Arc 2) and plugs into the same Sink without touching this class.
 *
 * @package WickedEvolutions\Mycelium\Observability
 */

namespace WickedEvolutions\Mycelium\Observability;

use WickedEvolutions\Mycelium\Loop\PrincipalRuntime;

defined( 'ABSPATH' ) || exit;

class ActivityListener {

	/** @var Sink Where captured events go (NullSink by default). */
	private $sink;

	/**
	 * @var array<string,float> Execution start timestamps, keyed by ability name.
	 * The most recent start for a name wins — which matches the most recent
	 * after-hook call (safe for nested/recursive calls).
	 */
	private $timers = array();

	/**
	 * @param Sink|null $sink Injected sink. Defaults to NullSink (discard).
	 */
	public function __construct( $sink = null ) {
		$this->sink = $sink instanceof Sink ? $sink : new NullSink();
	}

	/**
	 * Wire the three listeners onto their hooks.
	 *
	 * Idempotent in practice (WordPress dedupes identical closure registrations
	 * by identity only — call once on boot).
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_before_execute_ability', array( $this, 'on_before_execute' ), 10, 2 );
		add_action( 'wp_after_execute_ability', array( $this, 'on_after_execute' ), 10, 3 );
		add_action( 'mcp_adapter_boundary_event', array( $this, 'on_boundary_event' ), 10, 3 );
	}

	/**
	 * Capture the execution start time before an ability runs.
	 *
	 * @param string $ability_name
	 * @param mixed  $input
	 * @return void
	 */
	public function on_before_execute( $ability_name, $input = null ) {
		$this->timers[ $ability_name ] = microtime( true );
	}

	/**
	 * Record the execution result after an ability completes.
	 *
	 * @param string $ability_name
	 * @param mixed  $input
	 * @param mixed  $result
	 * @return void
	 */
	public function on_after_execute( $ability_name, $input = null, $result = null ) {
		$start = $this->timers[ $ability_name ] ?? microtime( true );
		unset( $this->timers[ $ability_name ] );

		$duration_ms = (int) round( ( microtime( true ) - $start ) * 1000 );

		$status     = 'success';
		$error_code = null;
		if ( is_wp_error( $result ) ) {
			$status     = 'error';
			$error_code = $result->get_error_code();
		}

		$input_hash = null !== $input ? hash( 'xxh128', (string) wp_json_encode( $input ) ) : '';

		$we = $this->namespaced_meta( $ability_name );
		$principals = PrincipalRuntime::current();

		$this->sink->record_activity(
			array(
				'ability_name' => $ability_name,
				'category'     => $this->resolve_category( $ability_name ),
				'input_hash'   => $input_hash,
				'status'       => $status,
				'error_code'   => $error_code,
				'duration_ms'  => $duration_ms,
				'user_id'      => $this->current_user_id(),
				'member_user_id' => $principals ? $principals->member_user_id() : 0,
				'ai_sender_user_id' => $principals ? $principals->ai_sender_user_id() : 0,
				'session_id'   => $this->session_id(),
				// F1: read from the namespaced bucket only.
				'compiled'     => array_key_exists( 'compiled', $we ) ? (bool) $we['compiled'] : null,
				'replaces'     => $we['replaces'] ?? null,
			)
		);
	}

	/**
	 * Record an MCP boundary event (transport-layer signal).
	 *
	 * @param string     $event_name  e.g. 'boundary.auth.denied'.
	 * @param array      $tags        Sanitized metadata-only tags.
	 * @param float|null $duration_ms Optional duration.
	 * @return void
	 */
	public function on_boundary_event( $event_name, $tags = array(), $duration_ms = null ) {
		$this->sink->record_boundary(
			array(
				'event_name'  => (string) $event_name,
				'tags'        => is_array( $tags ) ? $tags : array(),
				'duration_ms' => is_numeric( $duration_ms ) ? (float) $duration_ms : null,
			)
		);
	}

	/**
	 * Resolve an ability's category by registry lookup on its name.
	 *
	 * Core's execute hooks pass the NAME STRING, so the category comes from the
	 * registered ability (wp_get_ability), not from the hook payload. Falls back
	 * to the name's first path segment if the ability or core lookup is
	 * unavailable (mirrors the alpha logger's `explode('/', $name)[0]`).
	 *
	 * @param string $ability_name
	 * @return string
	 */
	private function resolve_category( $ability_name ) {
		if ( function_exists( 'wp_get_ability' ) ) {
			$ability = wp_get_ability( $ability_name );
			if ( $ability && method_exists( $ability, 'get_category' ) ) {
				$category = $ability->get_category();
				if ( is_string( $category ) && '' !== $category ) {
					return $category;
				}
			}
		}
		$parts = explode( '/', (string) $ability_name, 2 );
		return $parts[0] ?? '';
	}

	/**
	 * Read the ability's namespaced extension bucket: meta['wicked_evolutions'].
	 *
	 * Returns the bucket array (possibly empty). This is the ONLY place compiled
	 * / replaces are read from — never a top-level meta key (F1 binding).
	 *
	 * @param string $ability_name
	 * @return array
	 */
	private function namespaced_meta( $ability_name ) {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			return array();
		}
		$ability = wp_get_ability( $ability_name );
		if ( ! $ability || ! method_exists( $ability, 'get_meta' ) ) {
			return array();
		}
		$meta = $ability->get_meta();
		if ( ! is_array( $meta ) || ! isset( $meta['wicked_evolutions'] ) || ! is_array( $meta['wicked_evolutions'] ) ) {
			return array();
		}
		return $meta['wicked_evolutions'];
	}

	/**
	 * The current user id, or 0 when the function is unavailable.
	 *
	 * @return int
	 */
	private function current_user_id() {
		return function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	}

	/**
	 * The MCP session id from the request header, when present.
	 *
	 * @return string
	 */
	private function session_id() {
		if ( empty( $_SERVER['HTTP_MCP_SESSION_ID'] ) ) {
			return '';
		}
		$raw = $_SERVER['HTTP_MCP_SESSION_ID'];
		if ( function_exists( 'sanitize_text_field' ) && function_exists( 'wp_unslash' ) ) {
			return sanitize_text_field( wp_unslash( $raw ) );
		}
		return (string) $raw;
	}
}
