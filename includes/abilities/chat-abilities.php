<?php
/**
 * Cockpit chat abilities (Stage 7c — issue #23).
 *
 * The server-side surface that drives the cockpit chat door (the admin operator
 * door to the TurnEngine). Chat sessions are managed THROUGH registered abilities
 * (Registry First — PRINCIPLES). Four slugs in the Mycelium-native `chat`
 * namespace:
 *
 *   mycelium/chat-start-session  write  — open a chat session bound to an agent
 *   mycelium/chat-send-turn      write  — run one turn for the session (interactive posture:
 *                                a DEFER pauses for real; resume by sending again
 *                                after approving)
 *   mycelium/chat-get-transcript read   — read the session + its accumulated transcript
 *   mycelium/chat-close-session  delete — close a session (no further turns)
 *
 * ── The approval answer REUSES mycelium/approvals-respond (NOT a new chat/respond) ─────
 * The brief offered "chat/respond-approval OR reuse mycelium/approvals-respond — judge,
 * don't duplicate." DECISION: REUSE mycelium/approvals-respond. A chat/respond-approval
 * would be a byte-identical duplicate of mycelium/approvals-respond (both write a remembered
 * allow/deny grant for an agent + ability, both operator-gated on manage_options),
 * doubling the frozen ability surface (PRINCIPLES 10) for zero gain. The cockpit
 * answers a paused chat turn by calling mycelium/approvals-respond with the agent_slug +
 * ability from the run's `pending` action, then calls mycelium/chat-send-turn again — the
 * remembered allow short-circuits the DEFER and the run resumes (the 7b
 * resumable-pause mechanism, unchanged). mycelium/chat-get-transcript surfaces the pending
 * action the admin must answer.
 *
 * The engine runs under THE ADMIN'S identity (the ability permission_callbacks
 * fire as the logged-in admin) and an INTERACTIVE approval posture — the opposite
 * of the JobRunner's non-interactive posture, chosen by the surface, never by
 * reaching around the gates. Provider-agnostic via the ProviderSeam (the AI Client
 * connectors: Anthropic / OpenAI / Google / OpenRouter / Ollama).
 *
 * IA + the abilities only — NO rich visual UI (that is J + Claude Design later).
 *
 * Frozen the day they ship (PRINCIPLES 10). Class A discipline, ZERO schema-gate
 * tolerance: every array property carries `items`. WordPress-native field names.
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

use WickedEvolutions\Mycelium\Core\Registrar;
use WickedEvolutions\Mycelium\Loop\Chat\ChatSession;

add_action(
	'wp_abilities_api_init',
	static function () {

		$args = array( 'capability' => 'manage_options' );
		if ( function_exists( 'mycelium_permission_gate' ) ) {
			$args['permission_gate'] = mycelium_permission_gate();
		}
		$reg = new Registrar( 'chat', 'chat', $args );

		// ── mycelium/chat-start-session ───────────────────────────────────────────────
		$reg->write(
			'mycelium/chat-start-session',
			array(
				'label'        => 'Start Chat Session',
				'description'  => 'Open a cockpit chat session bound to an agent. Returns the session id and the stable engine session the turns run against.',
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'agent_slug' ),
					'properties' => array(
						'agent_slug' => array( 'type' => 'string', 'description' => 'Slug of the stored agent to chat with.' ),
					),
				),
				'callback'     => static function ( $input ) {
					$input = is_array( $input ) ? $input : array();
					$doc   = ( new ChatSession() )->start( (string) ( $input['agent_slug'] ?? '' ) );
					if ( is_wp_error( $doc ) ) {
						return $doc;
					}
					return (array) $doc;
				},
			)
		);

		// ── mycelium/chat-send-turn ───────────────────────────────────────────────────
		$reg->write(
			'mycelium/chat-send-turn',
			array(
				'label'        => 'Send Chat Turn',
				'description'  => "Run one engine turn for a chat session against an objective, under the interactive approval posture (a deferred write pauses for the admin to approve). When the run pauses, the `pending` action is returned; answer it with mycelium/approvals-respond, then call this again to resume.",
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'session_id', 'objective' ),
					'properties' => array(
						'session_id' => array( 'type' => 'integer', 'description' => 'The chat-session document id.' ),
						'objective'  => array( 'type' => 'string', 'description' => 'The objective/message for this turn.' ),
					),
				),
				'callback'     => static function ( $input ) {
					$input = is_array( $input ) ? $input : array();
					return ( new ChatSession() )->send_turn(
						(int) ( $input['session_id'] ?? 0 ),
						(string) ( $input['objective'] ?? '' )
					);
				},
			)
		);

		// ── mycelium/chat-get-transcript ──────────────────────────────────────────────
		$reg->read(
			'mycelium/chat-get-transcript',
			array(
				'label'        => 'Get Chat Transcript',
				'description'  => 'Read a chat session and its accumulated transcript (turn-by-turn record, plus any pending approval action the admin must answer).',
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'session_id' ),
					'properties' => array(
						'session_id' => array( 'type' => 'integer', 'description' => 'The chat-session document id.' ),
					),
				),
				// ChatSession::get_transcript()'s return shape verbatim
				// (ChatSession.php get_transcript() docblock + return array). `pending`
				// mirrors TurnResult::$pending's documented shape; `transcript` is null
				// until a run has persisted one for this session.
				'output_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'session'    => array(
							'type'       => 'object',
							'properties' => array(
								'id'             => array( 'type' => 'integer', 'description' => 'The chat-session document ID.' ),
								'agent_slug'     => array( 'type' => 'string' ),
								'engine_session' => array( 'type' => 'string', 'description' => 'The stable TurnEngine session id turns run against.' ),
								'status'         => array( 'type' => 'string', 'enum' => array( 'open', 'paused', 'closed' ) ),
								'pending'        => array(
									'type'        => array( 'object', 'null' ),
									'description' => 'The action awaiting the admin\'s approval when status is paused, else null. Shape: { ability, args, call_id, turn, reason } (TurnResult::$pending) — args is free-form (the call\'s arguments, shape depends on the pending ability).',
								),
								'turn_count'     => array( 'type' => 'integer', 'description' => 'Turns recorded so far for this session.' ),
							),
						),
						'transcript' => array(
							'type'        => array( 'object', 'null' ),
							'description' => 'The engine-persisted transcript document for this session, or null if no run has persisted one yet.',
							'properties'  => array(
								'id'       => array( 'type' => array( 'integer', 'null' ) ),
								'content'  => array( 'type' => 'string' ),
								'metadata' => array( 'type' => 'object', 'description' => 'The transcript document\'s metadata (turn summaries + kl_activity linkage) — free-form.' ),
							),
						),
					),
				),
				'callback'     => static function ( $input ) {
					$input = is_array( $input ) ? $input : array();
					return ( new ChatSession() )->get_transcript( (int) ( $input['session_id'] ?? 0 ) );
				},
			)
		);

		// ── mycelium/chat-close-session ───────────────────────────────────────────────
		$reg->delete(
			'mycelium/chat-close-session',
			array(
				'label'        => 'Close Chat Session',
				'description'  => 'Close a chat session (status -> closed). No further turns can be sent.',
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'session_id' ),
					'properties' => array(
						'session_id' => array( 'type' => 'integer', 'description' => 'The chat-session document id to close.' ),
					),
				),
				'callback'     => static function ( $input ) {
					$input = is_array( $input ) ? $input : array();
					return ( new ChatSession() )->close( (int) ( $input['session_id'] ?? 0 ) );
				},
			)
		);
	}
);
