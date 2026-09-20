<?php
/**
 * Knowledge Layer — Sessions REST Controller.
 *
 * Thin REST layer over Session and Observation models.
 * Namespace: abilities-kl/v1/sessions
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\AbilitiesForAI\Knowledge\REST
 */

namespace WickedEvolutions\AbilitiesForAI\Knowledge\REST;

use WickedEvolutions\AbilitiesForAI\Knowledge\Session;
use WickedEvolutions\AbilitiesForAI\Knowledge\Observation;

defined( 'ABSPATH' ) || exit;

class SessionsController extends \WP_REST_Controller {

	protected $namespace = 'abilities-kl/v1';
	protected $rest_base = 'sessions';

	public function register_routes() {
		// GET /sessions
		register_rest_route( $this->namespace, '/' . $this->rest_base, array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'get_items' ),
			'permission_callback' => array( $this, 'admin_check' ),
			'args'                => $this->get_collection_params(),
		) );

		// GET /sessions/{id}
		register_rest_route( $this->namespace, '/' . $this->rest_base . '/(?P<id>[\d]+)', array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_item' ),
				'permission_callback' => array( $this, 'admin_check' ),
			),
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'update_item' ),
				'permission_callback' => array( $this, 'admin_check' ),
			),
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_item' ),
				'permission_callback' => array( $this, 'admin_check' ),
			),
		) );
	}

	public function admin_check() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * GET /sessions — paginated list with filters.
	 */
	public function get_items( $request ) {
		global $wpdb;

		$args = array(
			'per_page' => $request->get_param( 'per_page' ) ?? 20,
			'page'     => $request->get_param( 'page' ) ?? 1,
		);

		if ( $request->get_param( 'agent_type' ) ) {
			$args['agent_type'] = $request->get_param( 'agent_type' );
		}
		if ( $request->get_param( 'since' ) ) {
			$args['since'] = $request->get_param( 'since' );
		}
		if ( $request->get_param( 'document_id' ) ) {
			$args['document_id'] = (int) $request->get_param( 'document_id' );
		}

		$result = Session::list_sessions( $args );

		$session_ids = array_values( array_filter( array_map(
			static function ( $session ) {
				return $session->session_id ?? '';
			},
			$result['items']
		) ) );
		$counts      = array();
		if ( ! empty( $session_ids ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $session_ids ), '%s' ) );
			$rows         = $wpdb->get_results( $wpdb->prepare(
				"SELECT session_id, COUNT(*) AS observation_count FROM %i WHERE session_id IN ({$placeholders}) GROUP BY session_id",
				array_merge( array( Observation::table() ), $session_ids )
			) );
			foreach ( $rows ?: array() as $row ) {
				$counts[ $row->session_id ] = (int) $row->observation_count;
			}
		}
		foreach ( $result['items'] as $session ) {
			$session->observation_count = $counts[ $session->session_id ] ?? 0;
		}

		$response = rest_ensure_response( $result['items'] );
		$response->header( 'X-WP-Total', $result['total'] );
		$response->header( 'X-WP-TotalPages', ceil( $result['total'] / max( 1, $result['per_page'] ) ) );

		return $response;
	}

	/**
	 * GET /sessions/{id} — single session with its observations.
	 *
	 * Note: The route param is the DB `id`, but Session::find() uses `session_id` (string).
	 * We look up by numeric ID first, then attach observations by session_id.
	 */
	public function get_item( $request ) {
		global $wpdb;

		$id  = (int) $request->get_param( 'id' );
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i WHERE id = %d",
			Session::table(),
			$id
		) );

		if ( ! $row ) {
			return new \WP_Error( 'not_found', 'Session not found.', array( 'status' => 404 ) );
		}

		// Decode JSON columns.
		$row->id      = (int) $row->id;
		$row->user_id = (int) $row->user_id;
		foreach ( array( 'protocols_run', 'documents_modified', 'findings' ) as $col ) {
			if ( isset( $row->$col ) && is_string( $row->$col ) ) {
				$row->$col = json_decode( $row->$col, true );
			}
		}
		$row->documents_modified = Session::normalize_documents_modified( $row->documents_modified ?? array() );

		$data = (array) $row;

		// Attach observations for this session.
		$obs = Observation::list_observations( array(
			'session_id' => $row->session_id,
			'status'     => 'all',
			'per_page'   => 100,
		) );
		$data['observations'] = $obs['items'];

		return rest_ensure_response( $data );
	}

	/**
	 * PUT /sessions/{id} — update a session.
	 */
	public function update_item( $request ) {
		global $wpdb;

		$id  = (int) $request->get_param( 'id' );
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT session_id FROM %i WHERE id = %d",
			Session::table(),
			$id
		) );

		if ( ! $row ) {
			return new \WP_Error( 'not_found', 'Session not found.', array( 'status' => 404 ) );
		}

		$data = $request->get_json_params();
		$data = is_array( $data ) ? $data : array();
		if ( array_key_exists( 'documents_modified', $data ) ) {
			$data['documents_modified'] = Session::normalize_documents_modified( $data['documents_modified'] );
		}
		$result = Session::update( $row->session_id, $data );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( (array) $result );
	}

	/**
	 * DELETE /sessions/{id} — delete a session.
	 */
	public function delete_item( $request ) {
		global $wpdb;

		$id  = (int) $request->get_param( 'id' );
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT session_id FROM %i WHERE id = %d",
			Session::table(),
			$id
		) );

		if ( ! $row ) {
			return new \WP_Error( 'not_found', 'Session not found.', array( 'status' => 404 ) );
		}

		$result = Session::delete( $row->session_id );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( array( 'deleted' => true, 'session_id' => $row->session_id ) );
	}

	public function get_collection_params() {
		return array(
			'per_page'   => array( 'type' => 'integer', 'default' => 20, 'minimum' => 1, 'maximum' => 300 ),
			'page'       => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
				'agent_type' => array( 'type' => 'string' ),
				'since'      => array( 'type' => 'string', 'description' => 'ISO date — sessions started after this.' ),
				'document_id' => array( 'type' => 'integer', 'minimum' => 1 ),
		);
	}
}
