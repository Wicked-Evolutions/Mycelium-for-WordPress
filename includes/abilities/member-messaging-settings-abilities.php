<?php
/** Admin-only Abilities surface for the authenticated Fluent Messaging bridge. */

defined( 'ABSPATH' ) || exit;

use WickedEvolutions\Mycelium\Core\Registrar;
use WickedEvolutions\Mycelium\Loop\Chat\FluentMessagingBridge;
use WickedEvolutions\Mycelium\Settings\FluentMessagingAiSettings;

add_action(
	'wp_abilities_api_init',
	static function () {
		$args = array( 'capability' => 'manage_options' );
		if ( function_exists( 'mycelium_permission_gate' ) ) {
			$args['permission_gate'] = mycelium_permission_gate();
		}
		$reg = new Registrar( 'settings', 'settings', $args );

		$config_schema = array(
			'type'       => 'object',
			'properties' => array(
				'enabled'           => array( 'type' => 'boolean' ),
				'ai_sender_user_id' => array( 'type' => 'integer', 'minimum' => 0 ),
				'ai_sender_display_name' => array( 'type' => 'string' ),
				'agent_slug'        => array( 'type' => 'string' ),
				'configured'        => array( 'type' => 'boolean' ),
				'ready'             => array( 'type' => 'boolean' ),
				'issues'            => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
			),
		);

		$read = static function ( array $config ) {
			$readiness = ( new FluentMessagingBridge() )->readiness( $config );
			$user = $config['ai_sender_user_id'] > 0 && function_exists( 'get_userdata' ) ? get_userdata( $config['ai_sender_user_id'] ) : null;
			return array_merge( $config, $readiness, array(
				'ai_sender_display_name' => is_object( $user ) ? (string) ( $user->display_name ?? '' ) : '',
			) );
		};

		$reg->read( 'mycelium/settings-get-member-messaging', array(
			'label'         => 'Get Member Messaging Configuration',
			'description'   => 'Report the disabled-by-default authenticated Fluent Messaging AI bridge configuration and fail-closed readiness. Does not expose message text.',
			'input_schema'  => array( 'type' => 'object', 'additionalProperties' => false, 'properties' => new \stdClass() ),
			'output_schema' => $config_schema,
			'callback'      => static function () use ( $read ) { return $read( FluentMessagingAiSettings::get() ); },
		) );

		$reg->write( 'mycelium/settings-set-member-messaging', array(
			'label'       => 'Set Member Messaging Configuration',
			'description' => 'Configure the dedicated active Fluent AI sender and exact member-only read-only agent. Enabling fails closed unless every runtime dependency is ready.',
			'input_schema' => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'enabled'           => array( 'type' => 'boolean' ),
					'ai_sender_user_id' => array( 'type' => 'integer', 'minimum' => 0 ),
					'agent_slug'        => array( 'type' => 'string', 'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$' ),
				),
			),
			'output_schema' => $config_schema,
			'callback' => static function ( $input = null ) use ( $read ) {
				$input = is_array( $input ) ? $input : array();
				$candidate = FluentMessagingAiSettings::candidate( $input );
				if ( is_wp_error( $candidate ) ) { return $candidate; }
				if ( $candidate['enabled'] ) {
					$readiness = ( new FluentMessagingBridge() )->readiness( $candidate );
					if ( ! $readiness['ready'] ) {
						return new \WP_Error( 'mycelium_member_messaging_not_ready', 'Member messaging cannot be enabled until every readiness issue is resolved.', array( 'status' => 409, 'issues' => $readiness['issues'] ) );
					}
				}
				$stored = FluentMessagingAiSettings::set( $candidate );
				return is_wp_error( $stored ) ? $stored : $read( $stored );
			},
		) );

		$reg->write( 'mycelium/settings-retry-member-message', array(
			'label'       => 'Retry Member Message',
			'description' => 'Requeue one inbound message only when its durable bridge state is explicitly failed-retryable. Unknown outbound states cannot be retried.',
			'input_schema' => array(
				'type' => 'object', 'additionalProperties' => false,
				'required' => array( 'message_id' ),
				'properties' => array( 'message_id' => array( 'type' => 'integer', 'minimum' => 1 ) ),
			),
			'output_schema' => array(
				'type' => 'object',
				'properties' => array(
					'state' => array( 'type' => 'string' ),
					'inbound_message_id' => array( 'type' => 'integer' ),
					'attempts' => array( 'type' => 'integer' ),
				),
			),
			'callback' => static function ( $input ) {
				return ( new FluentMessagingBridge() )->retry( $input['message_id'] ?? null );
			},
		) );
	}
);
