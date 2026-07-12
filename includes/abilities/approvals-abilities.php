<?php
/**
 * Approvals management abilities (Stage 7b — issue #21).
 *
 * The operator surface for the approvals-with-memory gate (PolicyApprovalGate +
 * GrantStore). Remembered approval decisions are managed THROUGH registered
 * abilities (Registry First — PRINCIPLES). Four slugs in the Mycelium-native
 * `approvals` namespace:
 *
 *   mycelium/approvals-list    read   — list remembered approval grants (per agent, or all)
 *   mycelium/approvals-grant   write  — remember an allow/deny for an agent + ability pattern
 *   mycelium/approvals-respond delete — answer a pending/deferred action in EITHER direction
 *                              (allow it so the resumed run proceeds, or deny it so
 *                              future turns are blocked)
 *   mycelium/approvals-revoke  delete — forget a remembered decision (soft-delete the grant)
 *
 * ── F1 decision (issue #22): mycelium/approvals-respond stays UNIFIED ──────────────────
 * The 7b review flagged that `respond` is a bidirectional verb (it accepts both
 * `allow` and `deny`) registered at the destructive (`delete`) tier. The decision
 * for 7c is to KEEP IT UNIFIED rather than split it into respond-allow (write) /
 * respond-deny (delete):
 *   - Both directions are the SAME operator action — answering one pending pause —
 *     and both map to the same GrantStore::grant() call. A split would double the
 *     frozen ability surface (PRINCIPLES 10: every ability is a frozen contract)
 *     for zero capability gain.
 *   - Both are operator-gated on `manage_options` identically, so there is no
 *     privilege distinction to encode in two slugs.
 *   - The slug is tiered to its MOST-destructive outcome (`delete`): a deny
 *     enforces a block, which is the conservative tier for the verb regardless of
 *     which direction a given call takes. Tiering to the most-destructive outcome
 *     is the correct posture for a bidirectional verb (deny-when-unsure).
 * The clarification — `respond` answers a pending pause in EITHER direction — is
 * carried in the label/description below so a consumer reads the contract right.
 *
 * These COMPOSE atop scope + WordPress caps (PRINCIPLES 5): a grant can only
 * loosen an approval DEFER or enforce a DENY — it never widens scope (an
 * out-of-scope call is denied before the gate runs) and never bypasses the
 * ability's own capability/permission gate (that still fires inside execute()).
 *
 * Frozen the day they ship (PRINCIPLES 10). Class A discipline, ZERO schema-gate
 * tolerance: every array property carries `items`. WordPress-native field names
 * (`agent_slug`, `ability`, `decision` — no invented convention).
 *
 * NOTE — precondition rules are NOT given a CRUD ability surface here. 7b ships
 * the precondition MECHANISM (PreconditionStore) + one flagged example rule
 * installer; a rule-management ability set would invite the rule LIBRARY the brief
 * explicitly excludes. Operators install rules via the documented installer.
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

use WickedEvolutions\Mycelium\Core\Registrar;
use WickedEvolutions\Mycelium\Loop\GrantStore;

add_action(
	'wp_abilities_api_init',
	static function () {

		$args = array( 'capability' => 'manage_options' );
		if ( function_exists( 'mycelium_permission_gate' ) ) {
			$args['permission_gate'] = mycelium_permission_gate();
		}
		$reg = new Registrar( 'approvals', 'approvals', $args );

		// ── mycelium/approvals-list ───────────────────────────────────────────────────
		$reg->read(
			'mycelium/approvals-list',
			array(
				'label'        => 'List Approval Grants',
				'description'  => 'List remembered approval decisions (allow/deny) for an agent.',
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'agent_slug' ),
					'properties' => array(
						'agent_slug' => array( 'type' => 'string', 'description' => 'The agent whose remembered decisions to list.' ),
					),
				),
				// GrantStore::grants_for_agent()'s return shape verbatim
				// (GrantStore.php grants_for_agent() docblock + return array).
				'output_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'grants' => array(
							'type'        => 'array',
							'items'       => array(
								'type'       => 'object',
								'properties' => array(
									'agent_slug' => array( 'type' => 'string' ),
									'ability'    => array( 'type' => 'string', 'description' => 'Literal ability slug or category/* wildcard the decision covers.' ),
									'decision'   => array( 'type' => 'string', 'enum' => array( 'allow', 'deny' ) ),
								),
							),
							'description' => 'Remembered approval grants for the requested agent_slug (active only; revoked grants are archived and excluded).',
						),
					),
				),
				'callback'     => static function ( $input = null ) {
					$input = is_array( $input ) ? $input : array();
					$store = new GrantStore();
					$grants = $store->grants_for_agent( (string) ( $input['agent_slug'] ?? '' ) );
					if ( is_wp_error( $grants ) ) {
						return $grants;
					}
					return array( 'grants' => $grants );
				},
			)
		);

		// ── mycelium/approvals-grant ──────────────────────────────────────────────────
		$reg->write(
			'mycelium/approvals-grant',
			array(
				'label'        => 'Grant Approval',
				'description'  => 'Remember an allow or deny decision for an agent + ability pattern (literal slug or category/* wildcard). A remembered allow short-circuits the approval pause on future turns; a remembered deny is enforced. Deny wins over allow.',
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'agent_slug', 'ability', 'decision' ),
					'properties' => array(
						'agent_slug' => array( 'type' => 'string', 'description' => 'The agent the decision applies to.' ),
						'ability'    => array( 'type' => 'string', 'description' => 'Ability slug or category/* wildcard the decision covers.' ),
						'decision'   => array( 'type' => 'string', 'enum' => array( 'allow', 'deny' ), 'description' => 'allow | deny.' ),
						'note'       => array( 'type' => 'string', 'description' => 'Optional operator note.' ),
					),
				),
				'callback'     => static function ( $input ) {
					$input    = is_array( $input ) ? $input : array();
					$decision = $input['decision'] ?? null;
					if ( ! is_string( $decision ) || ! in_array( $decision, array( GrantStore::ALLOW, GrantStore::DENY ), true ) ) {
						return new \WP_Error( 'mycelium_invalid_approval_decision', 'Decision must be exactly "allow" or "deny".' );
					}
					$store = new GrantStore();
					$doc      = $store->grant(
						(string) ( $input['agent_slug'] ?? '' ),
						(string) ( $input['ability'] ?? '' ),
						$decision,
						array(
							'created_by' => get_current_user_id(),
							'note'       => (string) ( $input['note'] ?? '' ),
						)
					);
					if ( is_wp_error( $doc ) ) {
						return $doc;
					}
					if ( null === $doc ) {
						return new \WP_Error( 'mycelium_grant_unavailable', 'Approval grants are unavailable on this site (the Knowledge Layer is not migrated).' );
					}
					return array(
						'agent_slug' => (string) ( $input['agent_slug'] ?? '' ),
						'ability'    => (string) ( $input['ability'] ?? '' ),
						'decision'   => $decision,
						'id'         => isset( $doc->id ) ? (int) $doc->id : null,
					);
				},
			)
		);

		// ── mycelium/approvals-respond ──────────────────────────────────────────────────
		// Respond to a deferred/pending action: a `deny` records (or flips to) a
		// remembered deny; an `allow` records a remembered allow so the resumed run
		// proceeds. Same store as grant — `respond` is the operator's verb when
		// answering a specific pause (the engine's TurnResult.pending names the
		// ability + agent to pass here).
		$reg->delete(
			'mycelium/approvals-respond',
			array(
				'label'        => 'Respond to a Pending Approval',
				'description'  => "Answer a paused action: allow it (so re-running the agent's session proceeds) or deny it (enforced on future turns). Pass the agent_slug + ability from the run's pending action.",
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'agent_slug', 'ability', 'decision' ),
					'properties' => array(
						'agent_slug' => array( 'type' => 'string', 'description' => 'The agent from the run\'s pending action.' ),
						'ability'    => array( 'type' => 'string', 'description' => 'The ability slug from the run\'s pending action.' ),
						'decision'   => array( 'type' => 'string', 'enum' => array( 'allow', 'deny' ), 'description' => 'allow | deny.' ),
					),
				),
				'callback'     => static function ( $input ) {
					$input    = is_array( $input ) ? $input : array();
					$decision = $input['decision'] ?? null;
					if ( ! is_string( $decision ) || ! in_array( $decision, array( GrantStore::ALLOW, GrantStore::DENY ), true ) ) {
						return new \WP_Error( 'mycelium_invalid_approval_decision', 'Decision must be exactly "allow" or "deny".' );
					}
					$store = new GrantStore();
					$doc      = $store->grant(
						(string) ( $input['agent_slug'] ?? '' ),
						(string) ( $input['ability'] ?? '' ),
						$decision,
						array( 'created_by' => get_current_user_id() )
					);
					if ( is_wp_error( $doc ) ) {
						return $doc;
					}
					if ( null === $doc ) {
						return new \WP_Error( 'mycelium_grant_unavailable', 'Approval grants are unavailable on this site (the Knowledge Layer is not migrated).' );
					}
					return array(
						'agent_slug' => (string) ( $input['agent_slug'] ?? '' ),
						'ability'    => (string) ( $input['ability'] ?? '' ),
						'decision'   => $decision,
						'resumable'  => GrantStore::ALLOW === $decision,
					);
				},
			)
		);

		// ── mycelium/approvals-revoke ───────────────────────────────────────────────────
		$reg->delete(
			'mycelium/approvals-revoke',
			array(
				'label'        => 'Revoke Approval Grant',
				'description'  => 'Forget a remembered decision for an agent + ability pattern (soft-deletes the grant; the gate falls back to the agent\'s approval_policy).',
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'agent_slug', 'ability' ),
					'properties' => array(
						'agent_slug' => array( 'type' => 'string', 'description' => 'The agent the grant belongs to.' ),
						'ability'    => array( 'type' => 'string', 'description' => 'The ability slug or category/* wildcard the grant covers.' ),
					),
				),
				'callback'     => static function ( $input ) {
					$input   = is_array( $input ) ? $input : array();
					$store   = new GrantStore();
					$revoked = $store->revoke( (string) ( $input['agent_slug'] ?? '' ), (string) ( $input['ability'] ?? '' ) );
					if ( is_wp_error( $revoked ) ) {
						return $revoked;
					}
					if ( null === $revoked ) {
						return new \WP_Error( 'mycelium_grant_unavailable', 'Approval grants are unavailable on this site (the Knowledge Layer is not migrated).' );
					}
					return array(
						'agent_slug' => (string) ( $input['agent_slug'] ?? '' ),
						'ability'    => (string) ( $input['ability'] ?? '' ),
						'revoked'    => (bool) $revoked,
					);
				},
			)
		);
	}
);
