<?php
/**
 * Agent-jobs management abilities (Stage 7c — issue #23).
 *
 * The operator surface for scheduled autonomous runs (AgentJob + JobRunner).
 * Agent jobs are managed THROUGH registered abilities (Registry First —
 * PRINCIPLES). Six slugs in the Mycelium-native `jobs` namespace:
 *
 *   mycelium/jobs-list      read   — list stored agent-job definitions
 *   mycelium/jobs-get       read   — get one job by id
 *   mycelium/jobs-create    write  — create a job (agent + objective + schedule + delivery)
 *   mycelium/jobs-update    write  — update an existing job (partial; re-normalized)
 *   mycelium/jobs-delete    delete — soft-delete a job (status -> archived)
 *   mycelium/jobs-run-now   write  — run a job once immediately (the same non-interactive
 *                           posture the cron fire uses), returns the run outcome +
 *                           the delivery record
 *
 * Frozen the day they ship (PRINCIPLES 10). Class A discipline, ZERO schema-gate
 * tolerance: every array property carries `items`; no-arg shapes are full object
 * schemas. WordPress-native field names (`id`, `agent_slug` — reusing the
 * kl_documents identifiers, no invented convention; PRINCIPLES 4).
 *
 * These COMPOSE the engine: mycelium/jobs-run-now runs the agent through the SAME
 * TurnEngine + gates an interactive run uses, with the binding difference that a
 * scheduled/non-interactive run gets a STRICTER posture (a DEFER becomes a DENY —
 * the NonInteractiveApprovalGate; no human to pause for). A job never widens an
 * agent's scope and never bypasses an ability's own permission check.
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

use WickedEvolutions\Mycelium\Core\Registrar;
use WickedEvolutions\Mycelium\Loop\Jobs\AgentJob;
use WickedEvolutions\Mycelium\Loop\Jobs\JobRunner;

add_action(
	'wp_abilities_api_init',
	static function () {

		$args = array( 'capability' => 'manage_options' );
		if ( function_exists( 'mycelium_permission_gate' ) ) {
			$args['permission_gate'] = mycelium_permission_gate();
		}
		$reg = new Registrar( 'jobs', 'jobs', $args );
		$sync_schedule = static function ( $document_id ) {
			$result = ( new JobRunner() )->sync_schedule();
			if ( is_wp_error( $result ) ) {
				$data = (array) $result->get_error_data();
				$data['operation'] = 'schedule_sync';
				$data['document_id'] = (int) $document_id;
				$data['persistence_state'] = 'persisted';
				return new \WP_Error( $result->get_error_code(), $result->get_error_message(), $data );
			}
			return true;
		};

		// ── mycelium/jobs-list ──────────────────────────────────────────────────────────
		$reg->read(
			'mycelium/jobs-list',
			array(
				'label'        => 'List Agent Jobs',
				'description'  => 'List stored agent-job definitions (scheduled autonomous runs).',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'enabled_only' => array( 'type' => 'boolean', 'description' => 'When true, return only enabled jobs.' ),
					),
				),
				// AgentJob::all()'s per-item shape verbatim (AgentJob.php all() docblock
				// + normalize()'s field set, plus the id/slug it merges in).
				'output_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'jobs' => array(
							'type'        => 'array',
							'items'       => array(
								'type'       => 'object',
								'properties' => array(
									'id'         => array( 'type' => 'integer', 'description' => 'Agent-job document ID.' ),
									'slug'       => array( 'type' => 'string' ),
									'agent_slug' => array( 'type' => 'string', 'description' => 'The stored agent that runs.' ),
									'objective'  => array( 'type' => 'string' ),
									'schedule'   => array(
										'type'       => 'object',
										'properties' => array(
											'interval' => array( 'type' => 'string', 'enum' => array( 'hourly', 'twicedaily', 'daily', 'weekly' ) ),
										),
									),
									'delivery'   => array(
										'type'       => 'object',
										'properties' => array(
											'target'  => array( 'type' => 'string', 'enum' => array( 'knowledge', 'email', 'crm-note', 'webhook' ) ),
											'options' => array( 'type' => 'object', 'description' => 'Delivery-specific options (e.g. { to } for email, { url } for webhook) — free-form.' ),
										),
									),
									'budget'     => array(
										'type'        => 'object',
										'description' => 'Optional per-job budget override; keys present only when set.',
										'properties'  => array(
											'max_turns'        => array( 'type' => 'integer' ),
											'max_cost'         => array( 'type' => 'integer' ),
											'max_tool_calls'   => array( 'type' => 'integer' ),
											'max_wall_seconds' => array( 'type' => 'number' ),
										),
									),
									'enabled'    => array( 'type' => 'boolean' ),
								),
							),
							'description' => 'Stored agent-job definitions (optionally filtered to enabled_only).',
						),
					),
				),
				'callback'     => static function ( $input = null ) {
					$input = is_array( $input ) ? $input : array();
					$jobs  = AgentJob::all();
					if ( is_wp_error( $jobs ) ) {
						return $jobs;
					}
					if ( ! empty( $input['enabled_only'] ) ) {
						$jobs = array_values( array_filter(
							$jobs,
							static function ( $j ) {
								return ! empty( $j['enabled'] );
							}
						) );
					}
					return array( 'jobs' => $jobs );
				},
			)
		);

		// ── mycelium/jobs-get ───────────────────────────────────────────────────────────
		$reg->read(
			'mycelium/jobs-get',
			array(
				'label'        => 'Get Agent Job',
				'description'  => 'Get a single agent-job definition by id.',
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'id' ),
					'properties' => array(
						'id' => array( 'type' => 'integer', 'description' => 'Agent-job document ID.' ),
					),
				),
				// The full Document row (Document::find(), decoded), cast to array by
				// the callback below — same projection as mycelium/agents-get and
				// mycelium/skills-get. metadata carries the AgentJob contract (see
				// AgentJob::normalize(); typed precisely on mycelium/jobs-list, where
				// the callback flattens it into named fields instead of a raw row).
				'output_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'id'         => array( 'type' => 'integer', 'description' => 'Agent-job document ID.' ),
						'slug'       => array( 'type' => 'string' ),
						'doc_type'   => array( 'type' => 'string', 'description' => 'Always "agent-job".' ),
						'title'      => array( 'type' => 'string' ),
						'content'    => array( 'type' => 'string', 'description' => 'Rendered summary body (AgentJob::render_body()).' ),
						'excerpt'    => array( 'type' => 'string' ),
						'status'     => array( 'type' => 'string', 'description' => 'active | archived.' ),
						'source'     => array( 'type' => 'string', 'description' => 'Always "operator" for jobs.' ),
						'version'    => array( 'type' => 'integer' ),
						'locked'     => array( 'type' => 'boolean' ),
						'metadata'   => array(
							'type'        => 'object',
							'description' => 'The agent-job contract — agent_slug, objective, schedule { interval }, delivery { target, options }, budget { max_turns?, max_cost?, max_tool_calls?, max_wall_seconds? }, enabled (see AgentJob::normalize()). Free-form; not exhaustively typed here.',
						),
						'author_id'  => array( 'type' => 'integer' ),
						'parent_id'  => array( 'type' => array( 'integer', 'null' ) ),
						'wp_post_id' => array( 'type' => array( 'integer', 'null' ) ),
						'created_at' => array( 'type' => 'string', 'description' => 'MySQL datetime (UTC).' ),
						'updated_at' => array( 'type' => 'string', 'description' => 'MySQL datetime (UTC).' ),
					),
				),
				'callback'     => static function ( $input ) {
					$input = is_array( $input ) ? $input : array();
					$doc   = AgentJob::find( (int) ( $input['id'] ?? 0 ) );
					if ( ! $doc ) {
						return new \WP_Error( 'mycelium_job_not_found', 'Agent job not found.' );
					}
					return (array) $doc;
				},
			)
		);

		// ── mycelium/jobs-create ──────────────────────────────────────────────────────────
		$reg->write(
			'mycelium/jobs-create',
			array(
				'label'        => 'Create Agent Job',
				'description'  => 'Create a scheduled autonomous run: an agent + objective + schedule interval + delivery target. The job runs under a non-interactive approval posture (a deferred write is denied-and-recorded, never an indefinite pause).',
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'agent_slug', 'objective' ),
					'properties' => array(
						'agent_slug' => array( 'type' => 'string', 'description' => 'Slug of the stored agent that runs.' ),
						'objective'  => array( 'type' => 'string', 'description' => 'The objective the engine pursues each fire.' ),
						'interval'   => array( 'type' => 'string', 'description' => 'Schedule recurrence: hourly | twicedaily | daily | weekly. Default: daily.' ),
						'target'     => array( 'type' => 'string', 'description' => 'Delivery target: knowledge | email | crm-note | webhook. Default: knowledge.' ),
						'options'    => array( 'type' => 'object', 'description' => 'Delivery options (e.g. { to } for email, { url } for webhook).' ),
						'max_turns'        => array( 'type' => 'integer', 'description' => 'Optional per-job turn budget override.' ),
						'max_cost'         => array( 'type' => 'integer', 'description' => 'Optional per-job token budget override.' ),
						'max_tool_calls'   => array( 'type' => 'integer', 'description' => 'Optional per-job dispatched tool-call budget override.' ),
						'max_wall_seconds' => array( 'type' => 'number', 'description' => 'Optional per-job wall-clock budget override.' ),
						'enabled'    => array( 'type' => 'boolean', 'description' => 'Whether the job runs on schedule. Default: true.' ),
					),
				),
				'callback'     => static function ( $input ) use ( $sync_schedule ) {
					$input   = is_array( $input ) ? $input : array();
					$payload = array(
						'agent_slug' => (string) ( $input['agent_slug'] ?? '' ),
						'objective'  => (string) ( $input['objective'] ?? '' ),
						'interval'   => (string) ( $input['interval'] ?? 'daily' ),
						'delivery'   => array(
							'target'  => (string) ( $input['target'] ?? 'knowledge' ),
							'options' => is_array( $input['options'] ?? null ) ? $input['options'] : array(),
						),
						'budget'     => array(
							'max_turns'        => $input['max_turns'] ?? null,
							'max_cost'         => $input['max_cost'] ?? null,
							'max_tool_calls'   => $input['max_tool_calls'] ?? null,
							'max_wall_seconds' => $input['max_wall_seconds'] ?? null,
						),
						'enabled'    => isset( $input['enabled'] ) ? (bool) $input['enabled'] : true,
					);
					$doc = AgentJob::create( $payload );
					if ( is_wp_error( $doc ) ) {
						return $doc;
					}
					$scheduled = $sync_schedule( (int) ( $doc->id ?? 0 ) );
					if ( is_wp_error( $scheduled ) ) {
						return $scheduled;
					}
					return (array) $doc;
				},
			)
		);

		// ── mycelium/jobs-update ──────────────────────────────────────────────────────────
		$reg->write(
			'mycelium/jobs-update',
			array(
				'label'        => 'Update Agent Job',
				'description'  => 'Update an existing agent-job definition. Partial fields are merged and re-normalized.',
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'id', 'expected_version' ),
					'properties' => array(
						'id'               => array( 'type' => 'integer', 'description' => 'Agent-job document ID.' ),
						'expected_version' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Document version read by the caller.' ),
						'objective'        => array( 'type' => 'string', 'description' => 'New objective.' ),
						'interval'         => array( 'type' => 'string', 'description' => 'New schedule interval.' ),
						'target'           => array( 'type' => 'string', 'description' => 'New delivery target.' ),
						'options'          => array( 'type' => 'object', 'description' => 'New delivery options.' ),
						'max_turns'        => array( 'type' => 'integer', 'description' => 'New turn budget.' ),
						'max_cost'         => array( 'type' => 'integer', 'description' => 'New token budget.' ),
						'max_tool_calls'   => array( 'type' => 'integer', 'description' => 'New dispatched tool-call budget.' ),
						'max_wall_seconds' => array( 'type' => 'number', 'description' => 'New wall-clock budget in seconds.' ),
						'enabled'          => array( 'type' => 'boolean', 'description' => 'Enable or disable the job.' ),
					),
				),
				'callback'     => static function ( $input ) use ( $sync_schedule ) {
					$input  = is_array( $input ) ? $input : array();
					$update = array();
					foreach ( array( 'objective', 'interval', 'enabled', 'max_turns', 'max_cost', 'max_tool_calls', 'max_wall_seconds' ) as $k ) {
						if ( array_key_exists( $k, $input ) ) {
							$update[ $k ] = $input[ $k ];
						}
					}
					if ( array_key_exists( 'target', $input ) || array_key_exists( 'options', $input ) ) {
						$update['delivery'] = array();
						if ( array_key_exists( 'target', $input ) ) {
							$update['delivery']['target'] = (string) $input['target'];
						}
						if ( array_key_exists( 'options', $input ) ) {
							$update['delivery']['options'] = is_array( $input['options'] ) ? $input['options'] : array();
						}
					}
					$doc = AgentJob::update( (int) ( $input['id'] ?? 0 ), $update, (int) ( $input['expected_version'] ?? 0 ) );
					if ( is_wp_error( $doc ) ) {
						return $doc;
					}
					$scheduled = $sync_schedule( (int) ( $doc->id ?? 0 ) );
					if ( is_wp_error( $scheduled ) ) {
						return $scheduled;
					}
					return (array) $doc;
				},
			)
		);

		// ── mycelium/jobs-delete ────────────────────────────────────────────────────────
		$reg->delete(
			'mycelium/jobs-delete',
			array(
				'label'        => 'Delete Agent Job',
				'description'  => 'Soft-delete an agent-job definition (status -> archived). The job stops running on schedule.',
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'id', 'expected_version' ),
					'properties' => array(
						'id'               => array( 'type' => 'integer', 'description' => 'Agent-job document ID to delete.' ),
						'expected_version' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Document version read by the caller.' ),
					),
				),
				'callback'     => static function ( $input ) use ( $sync_schedule ) {
					$input = is_array( $input ) ? $input : array();
					$res   = AgentJob::delete( (int) ( $input['id'] ?? 0 ), (int) ( $input['expected_version'] ?? 0 ) );
					if ( is_wp_error( $res ) ) {
						return $res;
					}
					$scheduled = $sync_schedule( (int) ( $input['id'] ?? 0 ) );
					if ( is_wp_error( $scheduled ) ) {
						return $scheduled;
					}
					return array( 'id' => (int) ( $input['id'] ?? 0 ), 'deleted' => (bool) $res );
				},
			)
		);

		// ── mycelium/jobs-run-now ──────────────────────────────────────────────────────────
		$reg->write(
			'mycelium/jobs-run-now',
			array(
				'label'        => 'Run Agent Job Now',
				'description'  => 'Run a stored agent job once immediately, under the same non-interactive posture the scheduled fire uses (a deferred write is denied-and-recorded, never paused). Returns the run outcome and the delivery record.',
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'id' ),
					'properties' => array(
						'id' => array( 'type' => 'integer', 'description' => 'Agent-job document ID to run now.' ),
					),
				),
				'callback'     => static function ( $input ) {
					$input = is_array( $input ) ? $input : array();
					$doc   = AgentJob::find( (int) ( $input['id'] ?? 0 ) );
					if ( ! $doc ) {
						return new \WP_Error( 'mycelium_job_not_found', 'Agent job not found.' );
					}
					$meta       = is_array( $doc->metadata ?? null ) ? $doc->metadata : array();
					$meta['id'] = (int) $doc->id;
					$meta['slug'] = (string) ( $doc->slug ?? '' );
					return ( new JobRunner() )->run_job( $meta );
				},
			)
		);
	}
);
